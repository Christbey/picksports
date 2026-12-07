<?php

use App\Actions\ESPN\CFB\SyncGameDetails;
use App\Actions\ESPN\CFB\SyncPlayerStats;
use App\Actions\ESPN\CFB\SyncPlays;
use App\Actions\ESPN\CFB\SyncTeamStats;
use App\Exceptions\EloAdmissionRefused;
use App\Models\CalculationRelease;
use App\Models\CanonicalPrediction;
use App\Models\CFB\Game;
use App\Models\CFB\GameDataCheck;
use App\Models\CFB\Team;
use App\Models\CfbFinalStartRecoveryRecord;
use App\Models\SportEvent;
use App\Services\CFB\Elo\CfbFinalStartLinkedReview;
use App\Services\CFB\Elo\CfbFinalStartMutationPreview;
use App\Services\CFB\Elo\CfbFinalStartObservation;
use App\Services\CFB\Elo\CfbFinalStartPlanAdmission;
use App\Services\CFB\Elo\CfbFinalStartRecoveryApply;
use App\Services\CFB\Elo\CfbFinalStartRecoveryAuthorizations;
use App\Services\CFB\Elo\CfbFinalStartRecoveryDocumentFile;
use App\Services\CFB\Elo\CfbFinalStartRecoveryPlanner;
use App\Services\CFB\Predictions\CfbCalculationReleaseRegistrar;
use App\Services\ESPN\CFB\EspnService;
use App\Services\Predictions\CalculationReleaseManager;
use App\Services\Predictions\CanonicalPayloadHasher;
use App\Services\Sports\Elo\EloSqlClockPolicy;
use App\Support\CFB\CfbGameStart;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\StandaloneEloTestCase;

uses(StandaloneEloTestCase::class);

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-09-02T14:00:00Z'));
    Http::preventStrayRequests();
    Queue::fake();
    $home = Team::factory()->create(['espn_id' => '100']);
    $away = Team::factory()->create(['espn_id' => '200']);
    $this->game = Game::factory()->create(['espn_event_id' => '9001', 'season' => 2026, 'status' => 'STATUS_FINAL',
        'home_team_id' => $home->id, 'away_team_id' => $away->id, 'home_score' => 0, 'away_score' => 3,
        'game_date' => '2026-09-01', 'game_time' => '12:00:00', 'kickoff_observation' => null]);
    $this->provider = Mockery::mock(EspnService::class)->makePartial();
    $hasher = new CanonicalPayloadHasher;
    $this->planner = new CfbFinalStartRecoveryPlanner($this->provider, new CfbFinalStartObservation($hasher), $hasher);
    $this->payload = ['header' => ['id' => '9001', 'season' => ['year' => 2026], 'competitions' => [[
        'date' => '2026-09-01T12:00:00Z', 'dateValid' => true, 'timeValid' => true,
        'status' => ['type' => ['name' => 'STATUS_FINAL', 'completed' => true]],
        'competitors' => [['homeAway' => 'home', 'team' => ['id' => '100'], 'score' => '0'],
            ['homeAway' => 'away', 'team' => ['id' => '200'], 'score' => '3']],
    ]]]];
    $this->rows = fn () => [
        'game' => (array) DB::table('cfb_games')->where('id', $this->game->id)->first(),
        'teams' => DB::table('cfb_teams')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
        'history' => DB::table('cfb_elo_ratings')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
    ];
});

it('inspects explicit missing-clock identities without provider acquisition or persisted changes', function (): void {
    $this->provider->shouldReceive('getGame')->never();
    $before = ($this->rows)();
    $inspection = $this->planner->inspect([$this->game->id]);
    expect($inspection['status'])->toBe('read_only_proposal_not_admitted')
        ->and($inspection['items'][0]['clock_status'])->toBe('legacy_clock_unverified')
        ->and($inspection['items'][0]['source']['home_provider_team_id'])->toBe('100')
        ->and(($this->rows)())->toBe($before);
    expect(fn () => $this->planner->fetchPlan([$this->game->id], false))->toThrow(EloAdmissionRefused::class)
        ->and(fn () => $this->planner->inspect([$this->game->id, $this->game->id]))->toThrow(EloAdmissionRefused::class);
});

it('constructs a hash-bound current mock-acquisition plan without applying clocks or manufacturing Elo history', function (): void {
    $this->provider->shouldReceive('getGame')->once()->with('9001')->andReturn($this->payload);
    $before = ($this->rows)();
    DB::connection()->enableQueryLog();
    try {
        $plan = $this->planner->fetchPlan([$this->game->id], true);
        $queries = DB::connection()->getQueryLog();
    } finally {
        DB::connection()->disableQueryLog();
        DB::connection()->flushQueryLog();
    }
    $writes = array_values(array_filter($queries, fn ($query) => preg_match('/\A\s*(?:INSERT|UPDATE|DELETE|REPLACE|ALTER|CREATE|DROP)\b/i', $query['query']) === 1));
    expect($plan['apply_available'])->toBeFalse()->and($plan['historical_pregame_availability'])->toBeFalse()
        ->and($plan['items'][0]['proposed_observation']['first_observed_at_utc'])->toBe('2026-09-02T14:00:00.000000Z')
        ->and($plan['items'][0]['operation'])->toBe('review_required')
        ->and($plan['plan_hash'])->toBe((new CanonicalPayloadHasher)->hash(array_diff_key($plan, ['plan_hash' => true])))
        ->and($writes)->toBe([])->and(($this->rows)())->toBe($before);
});

it('refuses incomplete local provider identity and foreign transactions before acquiring a summary', function (): void {
    $this->provider->shouldReceive('getGame')->never();
    Team::where('id', $this->game->home_team_id)->update(['espn_id' => '0']);
    $before = ($this->rows)();
    expect(fn () => $this->planner->fetchPlan([$this->game->id], true))->toThrow(EloAdmissionRefused::class)
        ->and(($this->rows)())->toBe($before);
    DB::beginTransaction();
    try {
        expect(fn () => $this->planner->inspect([$this->game->id]))->toThrow(EloAdmissionRefused::class)
            ->and(DB::transactionLevel())->toBe(1)->and(DB::connection()->getPdo()->inTransaction())->toBeTrue()
            ->and(($this->rows)())->toBe($before);
    } finally {
        DB::rollBack();
    }
});

it('plans old-receipt carrier repair separately from a genuine unchanged poll without resampling first observation', function (): void {
    $hash = new CanonicalPayloadHasher;
    $source = $this->planner->inspect([$this->game->id])['items'][0]['source'];
    $receipt = (new CfbFinalStartObservation($hash))->propose($source, $this->payload);
    DB::table('cfb_games')->where('id', $this->game->id)->update([
        'kickoff_observation' => $hash->encode($receipt), 'game_date' => '2026-08-31', 'game_time' => '11:00:00',
    ]);
    $storedReceipt = json_decode(DB::table('cfb_games')->where('id', $this->game->id)->value('kickoff_observation'), true, 8, JSON_THROW_ON_ERROR);
    expect($hash->encode($storedReceipt))->toBe($hash->encode($receipt))
        ->and($storedReceipt['receipt_hash'])->toBe($receipt['receipt_hash']);
    $this->travelTo(CarbonImmutable::parse('2026-09-03T14:00:00Z'));
    $this->provider->shouldReceive('getGame')->twice()->with('9001')->andReturn($this->payload);
    $before = ($this->rows)();
    $repair = $this->planner->fetchPlan([$this->game->id], true);
    $admission = new CfbFinalStartPlanAdmission($hash, new CfbFinalStartObservation($hash));
    expect($repair['items'][0]['operation'])->toBe('review_required')
        ->and($repair['items'][0]['proposed_observation'])->toBe($storedReceipt)
        ->and($admission->validate($repair, $repair['plan_hash']))->toBe($repair)
        ->and(($this->rows)())->toBe($before);
    DB::table('cfb_games')->where('id', $this->game->id)->update(['game_date' => '2026-09-01', 'game_time' => '12:00:00']);
    $before = ($this->rows)();
    $unchanged = $this->planner->fetchPlan([$this->game->id], true);
    expect($unchanged['items'][0]['operation'])->toBe('unchanged')
        ->and($unchanged['items'][0]['proposed_observation'])->toBe($storedReceipt)
        ->and($admission->validate($unchanged, $unchanged['plan_hash']))->toBe($unchanged)
        ->and($unchanged['items'][0]['proposed_observation']['first_observed_at_utc'])->toBe('2026-09-02T14:00:00.000000Z')
        ->and(($this->rows)())->toBe($before);
});

it('captures physical linked Event preimages without changing v1 review authority or expiry', function (): void {
    $event = SportEvent::factory()->create(['sport' => 'cfb', 'starts_at' => '2026-08-31 11:00:00']);
    $this->game->update(['sport_event_id' => $event->id]);
    $this->provider->shouldReceive('getGame')->once()->with('9001')->andReturn($this->payload);
    $plan = $this->planner->fetchPlan([$this->game->id], true);
    $before = ($this->rows)();
    $eventBefore = (array) DB::table('sport_events')->where('id', $event->id)->first();
    $review = app(CfbFinalStartLinkedReview::class)->capture($plan, $plan['plan_hash']);
    expect($review['event_sources'][0]['event_source'])->toBe($eventBefore)
        ->and($review['event_sources'][0]['event_source_hash'])->toBe(app(CanonicalPayloadHasher::class)->hash($eventBefore))
        ->and($review['original_plan'])->toBe($plan)
        ->and($review['review_expires_at_utc'])->toBe($plan['review_expires_at_utc'])
        ->and($review['apply_available'])->toBeFalse()
        ->and($review['historical_pregame_availability'])->toBeFalse()
        ->and(($this->rows)())->toBe($before)
        ->and((array) DB::table('sport_events')->where('id', $event->id)->first())->toBe($eventBefore);
});

it('refuses a changed Game preimage and caller-owned transaction before linked review capture', function (): void {
    $this->provider->shouldReceive('getGame')->once()->with('9001')->andReturn($this->payload);
    $plan = $this->planner->fetchPlan([$this->game->id], true);
    $service = app(CfbFinalStartLinkedReview::class);
    $this->game->update(['home_score' => 1]);
    expect(fn () => $service->capture($plan, $plan['plan_hash']))->toThrow(EloAdmissionRefused::class, 'linked_review_game_changed');
    DB::beginTransaction();
    try {
        expect(fn () => $service->capture($plan, $plan['plan_hash']))->toThrow(EloAdmissionRefused::class, 'linked_review_requires_fresh_owner')
            ->and(DB::transactionLevel())->toBe(1);
    } finally {
        DB::rollBack();
    }
});

it('retains an explicit unlinked Event disposition rather than inventing a linked target', function (): void {
    $this->game->update(['sport_event_id' => null]);
    $this->provider->shouldReceive('getGame')->once()->with('9001')->andReturn($this->payload);
    $plan = $this->planner->fetchPlan([$this->game->id], true);
    $review = app(CfbFinalStartLinkedReview::class)->capture($plan, $plan['plan_hash']);
    expect($review['event_sources'])->toBe([['game_id' => $this->game->id, 'event_source' => null,
        'event_source_hash' => app(CanonicalPayloadHasher::class)->hash(null)]])
        ->and($review['apply_available'])->toBeFalse();
});

it('refuses review expiry during source capture without extending the original lifetime', function (): void {
    $this->provider->shouldReceive('getGame')->once()->with('9001')->andReturn($this->payload);
    $plan = $this->planner->fetchPlan([$this->game->id], true);
    $dispatcher = Game::getEventDispatcher();
    Game::setEventDispatcher(clone $dispatcher);
    Game::retrieved(function (Game $game): void {
        if ($game->id === $this->game->id) {
            $this->travel(11)->minutes();
        }
    });
    try {
        expect(fn () => app(CfbFinalStartLinkedReview::class)->capture($plan, $plan['plan_hash']))
            ->toThrow(EloAdmissionRefused::class, 'cfb_final_start_review_document_stale_or_future');
    } finally {
        Game::setEventDispatcher($dispatcher);
    }
});

it('refuses SQL clock policy changes during linked source capture', function (): void {
    $this->provider->shouldReceive('getGame')->once()->with('9001')->andReturn($this->payload);
    $plan = $this->planner->fetchPlan([$this->game->id], true);
    $dispatcher = Game::getEventDispatcher();
    $zone = config('app.timezone');
    Game::setEventDispatcher(clone $dispatcher);
    Game::retrieved(fn () => config(['app.timezone' => 'Asia/Tokyo']));
    try {
        expect(fn () => app(CfbFinalStartLinkedReview::class)->capture($plan, $plan['plan_hash']))
            ->toThrow(EloAdmissionRefused::class, 'sql_clock_policy_changed_requires_fresh_admission');
    } finally {
        Game::setEventDispatcher($dispatcher);
        config(['app.timezone' => $zone]);
    }
});

it('captures the physical Event without invoking model hydration callbacks', function (): void {
    $event = SportEvent::factory()->create(['sport' => 'cfb', 'starts_at' => '2026-08-31 11:00:00']);
    $this->game->update(['sport_event_id' => $event->id]);
    $this->provider->shouldReceive('getGame')->once()->with('9001')->andReturn($this->payload);
    $plan = $this->planner->fetchPlan([$this->game->id], true);
    $before = (array) DB::table('sport_events')->where('id', $event->id)->first();
    $dispatcher = SportEvent::getEventDispatcher();
    SportEvent::setEventDispatcher(clone $dispatcher);
    $calls = 0;
    SportEvent::retrieved(function ($event) use (&$calls): void {
        $calls++;
        $event->starts_at = '2100-01-01 00:00:00';
    });
    try {
        $review = app(CfbFinalStartLinkedReview::class)->capture($plan, $plan['plan_hash']);
        expect($calls)->toBe(0)->and($review['event_sources'][0]['event_source'])->toBe($before)
            ->and($review['sql_clock_policy'])->toBe(EloSqlClockPolicy::policy());
    } finally {
        SportEvent::setEventDispatcher($dispatcher);
    }
});

it('refuses a linked Event from another sport', function (): void {
    $event = SportEvent::factory()->create(['sport' => 'nba']);
    $this->game->update(['sport_event_id' => $event->id]);
    $this->provider->shouldReceive('getGame')->once()->with('9001')->andReturn($this->payload);
    $plan = $this->planner->fetchPlan([$this->game->id], true);
    expect(fn () => app(CfbFinalStartLinkedReview::class)->capture($plan, $plan['plan_hash']))
        ->toThrow(EloAdmissionRefused::class, 'cfb_final_start_linked_review_event_unavailable');
});

it('previews exact UTC Game and application-wall Event changes without writing either source', function (): void {
    config(['app.timezone' => 'America/Chicago']);
    $event = SportEvent::factory()->create(['sport' => 'cfb', 'starts_at' => '2026-08-31 11:00:00']);
    $this->game->update(['sport_event_id' => $event->id, 'game_date' => '2026-08-31', 'game_time' => '11:00:00']);
    $this->provider->shouldReceive('getGame')->once()->with('9001')->andReturn($this->payload);
    $plan = $this->planner->fetchPlan([$this->game->id], true);
    $before = ($this->rows)();
    $eventBefore = (array) DB::table('sport_events')->where('id', $event->id)->first();
    $preview = app(CfbFinalStartMutationPreview::class)->build($plan, $plan['plan_hash']);
    $change = $preview['changes'][0];
    expect($change['game']['patch']['game_date'])->toBe('2026-09-01')
        ->and($change['game']['patch']['game_time'])->toBe('12:00:00')
        ->and(json_decode($change['game']['patch']['kickoff_observation'], true)['kind'])->toBe('late_final_summary')
        ->and($change['event']['before'])->toBe($eventBefore)
        ->and($change['event']['patch'])->toBe(['starts_at' => '2026-09-01 07:00:00'])
        ->and($preview['apply_available'])->toBeFalse()
        ->and($preview['historical_pregame_availability'])->toBeFalse()
        ->and($preview['review_expires_at_utc'])->toBe($plan['review_expires_at_utc'])
        ->and($preview['preview_hash'])->toBe(app(CanonicalPayloadHasher::class)->hash(array_diff_key($preview, ['preview_hash' => true])))
        ->and(($this->rows)())->toBe($before)
        ->and((array) DB::table('sport_events')->where('id', $event->id)->first())->toBe($eventBefore);
});

it('does not propose creating an Event for an unlinked final Game', function (): void {
    $this->game->update(['sport_event_id' => null]);
    $this->provider->shouldReceive('getGame')->once()->with('9001')->andReturn($this->payload);
    $plan = $this->planner->fetchPlan([$this->game->id], true);
    $preview = app(CfbFinalStartMutationPreview::class)->build($plan, $plan['plan_hash']);
    expect($preview['changes'][0]['event'])->toBe(['before' => null, 'after' => null, 'patch' => [],
        'postimage_hash' => app(CanonicalPayloadHasher::class)->hash(null)]);
});

it('retains the exact UTC fold while showing repeated-hour Event wall carriers', function (string $utc, string $clock): void {
    config(['app.timezone' => 'America/Chicago']);
    $this->travelTo(CarbonImmutable::parse('2026-11-02T14:00:00Z'));
    $event = SportEvent::factory()->create(['sport' => 'cfb', 'starts_at' => '2026-11-01 00:00:00']);
    $this->game->update(['sport_event_id' => $event->id]);
    $this->payload['header']['competitions'][0]['date'] = $utc;
    $this->provider->shouldReceive('getGame')->once()->with('9001')->andReturn($this->payload);
    $plan = $this->planner->fetchPlan([$this->game->id], true);
    $preview = app(CfbFinalStartMutationPreview::class)->build($plan, $plan['plan_hash']);
    expect($preview['changes'][0]['kickoff_utc'])->toBe($utc)
        ->and($preview['changes'][0]['game']['after']['game_time'])->toBe($clock)
        ->and($preview['changes'][0]['event']['after']['starts_at'])->toBe('2026-11-01 01:30:00')
        ->and(json_decode($preview['changes'][0]['game']['after']['kickoff_observation'], true)['facts']['kickoff_utc'])->toBe($utc);
})->with([['2026-11-01T06:30:00Z', '06:30:00'], ['2026-11-01T07:30:00Z', '07:30:00']]);

it('preserves a genuine unchanged receipt and carrier preimage without normalization writes', function (): void {
    config(['app.timezone' => 'America/Chicago']);
    $event = SportEvent::factory()->create(['sport' => 'cfb', 'starts_at' => '2026-09-01 07:00:00']);
    $this->game->update(['sport_event_id' => $event->id]);
    $source = $this->planner->inspect([$this->game->id])['items'][0]['source'];
    $receipt = app(CfbFinalStartObservation::class)->propose($source, $this->payload);
    $raw = json_encode(array_reverse($receipt, true), JSON_THROW_ON_ERROR);
    DB::table('cfb_games')->where('id', $this->game->id)->update(['kickoff_observation' => $raw]);
    $storedRaw = DB::table('cfb_games')->where('id', $this->game->id)->value('kickoff_observation');
    $this->provider->shouldReceive('getGame')->once()->with('9001')->andReturn($this->payload);
    $plan = $this->planner->fetchPlan([$this->game->id], true);
    $preview = app(CfbFinalStartMutationPreview::class)->build($plan, $plan['plan_hash']);
    expect($preview['changes'][0]['operation'])->toBe('unchanged')
        ->and($preview['changes'][0]['game']['patch'])->toBe([])
        ->and($preview['changes'][0]['game']['after']['kickoff_observation'])->toBe($storedRaw)
        ->and($preview['changes'][0]['game']['source_postimage_hash_policy'])->toBe('cfb-final-start-receipt-semantic-json-v1')
        ->and($preview['changes'][0]['game']['source_postimage_hash'])->toBe(app(CanonicalPayloadHasher::class)->hash([
            'policy' => 'cfb-final-start-receipt-semantic-json-v1',
            'source' => array_replace($plan['items'][0]['source'], ['kickoff_observation' => $receipt]),
        ]))
        ->and($preview['changes'][0]['event']['patch'])->toBe([]);
});

function recoveryAuthorizationExpectation(): array
{
    config(['app.code_version' => str_repeat('a', 40)]);
    $release = app(CfbCalculationReleaseRegistrar::class)->register('1.11.2', true,
        'synthetic-existing-release-owner', 'Synthetic existing prospective release.', publicId: strtolower((string) Str::ulid()));

    return ['release_public_id' => $release->public_id, 'configuration_hash' => $release->configuration_hash,
        'code_revision' => $release->code_revision,
        'write_target_fingerprint' => $release->metadata['cfb_elo_execution']['write_target_fingerprint'],
        'ledger_configuration_hash' => $release->metadata['cfb_elo_execution']['ledger_configuration_hash']];
}

it('records independent exact-preview authorization without changing clocks or scientific approval', function (): void {
    $expected = recoveryAuthorizationExpectation();
    $this->provider->shouldReceive('getGame')->once()->with('9001')->andReturn($this->payload);
    $plan = $this->planner->fetchPlan([$this->game->id], true);
    $preview = app(CfbFinalStartMutationPreview::class)->build($plan, $plan['plan_hash']);
    $before = ($this->rows)();
    $releases = DB::table('calculation_releases')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    $service = app(CfbFinalStartRecoveryAuthorizations::class);
    $record = $service->authorize($preview, $preview['preview_hash'], $expected, 'synthetic-reviewer', 'Explicit synthetic clock review.');
    $row = (array) DB::table('cfb_final_start_recovery_records')->where('id', $record['id'])->first();
    expect($service->authorize($preview, $preview['preview_hash'], $expected, 'synthetic-reviewer', 'Explicit synthetic clock review.'))
        ->toBe($record)->and(DB::table('cfb_final_start_recovery_records')->count())->toBe(1)
        ->and((array) DB::table('cfb_final_start_recovery_records')->where('id', $record['id'])->first())->toBe($row)
        ->and(app(CanonicalPayloadHasher::class)->encode($record['payload']['release_expectation']))->toBe(app(CanonicalPayloadHasher::class)->encode($expected))
        ->and($record['payload']['preview']['preview_hash'])->toBe($preview['preview_hash'])
        ->and(($this->rows)())->toBe($before)
        ->and(DB::table('calculation_releases')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all())->toBe($releases);
});

it('rejects a rehashed arbitrary clock patch without persisting authorization', function (): void {
    $expected = recoveryAuthorizationExpectation();
    $this->provider->shouldReceive('getGame')->once()->with('9001')->andReturn($this->payload);
    $plan = $this->planner->fetchPlan([$this->game->id], true);
    $preview = app(CfbFinalStartMutationPreview::class)->build($plan, $plan['plan_hash']);
    $preview['changes'][0]['game']['after']['game_time'] = '00:00:00';
    $preview['preview_hash'] = app(CanonicalPayloadHasher::class)->hash(array_diff_key($preview, ['preview_hash' => true]));
    expect(fn () => app(CfbFinalStartRecoveryAuthorizations::class)->authorize($preview,
        $preview['preview_hash'], $expected, 'synthetic-reviewer', 'Must reject arbitrary patch.'))
        ->toThrow(EloAdmissionRefused::class)->and(DB::table('cfb_final_start_recovery_records')->count())->toBe(0);
});

it('requires current release authority and preserves append-only record instance APIs', function (): void {
    $expected = recoveryAuthorizationExpectation();
    $this->provider->shouldReceive('getGame')->once()->with('9001')->andReturn($this->payload);
    $plan = $this->planner->fetchPlan([$this->game->id], true);
    $preview = app(CfbFinalStartMutationPreview::class)->build($plan, $plan['plan_hash']);
    $service = app(CfbFinalStartRecoveryAuthorizations::class);
    $record = $service->authorize($preview, $preview['preview_hash'], $expected, 'synthetic-reviewer', 'Synthetic retained review.');
    $row = (array) DB::table('cfb_final_start_recovery_records')->where('id', $record['id'])->first();
    $model = CfbFinalStartRecoveryRecord::findOrFail($record['id']);
    expect(fn () => $model->forceFill(['record_kind' => 'applied'])->saveQuietly())->toThrow(LogicException::class)
        ->and(fn () => $model->deleteQuietly())->toThrow(LogicException::class)
        ->and(fn () => $model->incrementQuietly('id'))->toThrow(LogicException::class)
        ->and(fn () => (new CfbFinalStartRecoveryRecord)->saveQuietly())->toThrow(LogicException::class)
        ->and((array) DB::table('cfb_final_start_recovery_records')->where('id', $record['id'])->first())->toBe($row);
    app(CalculationReleaseManager::class)->retire(CalculationRelease::where('public_id', $expected['release_public_id'])->firstOrFail());
    expect(fn () => $service->authorize($preview, $preview['preview_hash'], $expected, 'synthetic-reviewer', 'Synthetic retained review.'))
        ->toThrow(EloAdmissionRefused::class)->and(DB::table('cfb_final_start_recovery_records')->count())->toBe(1);
});

function recoveryAuthorizedApplyFixture(object $test): array
{
    $expected = recoveryAuthorizationExpectation();
    $event = SportEvent::factory()->create(['sport' => 'cfb', 'starts_at' => '2026-08-31 11:00:00']);
    $test->game->update(['sport_event_id' => $event->id, 'game_date' => '2026-08-31', 'game_time' => '11:00:00']);
    $test->provider->shouldReceive('getGame')->once()->with('9001')->andReturn($test->payload);
    $plan = $test->planner->fetchPlan([$test->game->id], true);
    $preview = app(CfbFinalStartMutationPreview::class)->build($plan, $plan['plan_hash']);
    $auth = app(CfbFinalStartRecoveryAuthorizations::class)->authorize($preview,
        $preview['preview_hash'], $expected, 'synthetic-independent-reviewer', 'Reviewed synthetic source clocks.');

    return [$auth, $event, $preview];
}

it('atomically applies an independently authorized Game and linked Event and retains durable evidence', function (): void {
    [$auth, $event, $preview] = recoveryAuthorizedApplyFixture($this);
    $before = ($this->rows)();
    $eventBefore = (array) DB::table('sport_events')->where('id', $event->id)->first();
    $releaseBefore = DB::table('calculation_releases')->get()->map(fn ($row) => (array) $row)->all();
    $service = app(CfbFinalStartRecoveryApply::class);
    $result = $service->apply($auth['id'], $auth['record_hash'], 'synthetic-executor', 'Execute approved synthetic clocks.');
    $game = (array) DB::table('cfb_games')->where('id', $this->game->id)->first();
    $eventAfter = (array) DB::table('sport_events')->where('id', $event->id)->first();
    expect($result['status'])->toBe('applied')->and($game['game_time'])->toBe('12:00:00')
        ->and(substr($game['game_date'], 0, 10))->toBe('2026-09-01')
        ->and($eventAfter['starts_at'])->toBe($preview['changes'][0]['event']['after']['starts_at'])
        ->and(json_decode($game['kickoff_observation'], true)['kind'])->toBe('late_final_summary')
        ->and(CfbGameStart::for($this->game->fresh()))->toBeNull()
        ->and($result['receipt']['payload']['historical_pregame_availability'])->toBeFalse()
        ->and($result['receipt']['payload']['before']['games'][$this->game->id]['kickoff_observation'])->toBe($before['game']['kickoff_observation'])
        ->and($result['receipt']['payload']['after']['games'][$this->game->id]['kickoff_observation'])->toBe($game['kickoff_observation'])
        ->and(app(CanonicalPayloadHasher::class)->encode($result['receipt']['payload']['before']['events'][$event->id]))->toBe(app(CanonicalPayloadHasher::class)->encode($eventBefore))
        ->and(app(CanonicalPayloadHasher::class)->encode($result['receipt']['payload']['after']['events'][$event->id]))->toBe(app(CanonicalPayloadHasher::class)->encode($eventAfter))
        ->and($game['updated_at'])->toBe($before['game']['updated_at'])
        ->and(($this->rows)()['history'])->toBe($before['history'])
        ->and(DB::table('calculation_releases')->get()->map(fn ($row) => (array) $row)->all())->toBe($releaseBefore);
    $records = DB::table('cfb_final_start_recovery_records')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    $this->travel(1)->minutes();
    $repeat = $service->apply($auth['id'], $auth['record_hash'], 'synthetic-executor', 'Execute approved synthetic clocks.');
    expect($repeat['status'])->toBe('already_applied')->and($repeat['receipt'])->toBe($result['receipt'])
        ->and(DB::table('cfb_final_start_recovery_records')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all())->toBe($records);
});

it('records revocation without source writes even after expiry and release closure', function (bool $closed): void {
    [$auth, $event] = recoveryAuthorizedApplyFixture($this);
    if ($closed) {
        app(CalculationReleaseManager::class)->retire(CalculationRelease::firstOrFail());
        $this->travel(11)->minutes();
    }
    $before = ($this->rows)();
    $eventBefore = (array) DB::table('sport_events')->where('id', $event->id)->first();
    $service = app(CfbFinalStartRecoveryApply::class);
    $revoked = $service->revoke($auth['id'], $auth['record_hash'], 'synthetic-reviewer', 'Withdraw the clock intent.');
    expect($revoked['record_kind'])->toBe('revocation')->and($revoked['authorization_id'])->toBe($auth['id'])
        ->and(fn () => $service->apply($auth['id'], $auth['record_hash'], 'synthetic-executor', 'Must refuse.'))->toThrow(EloAdmissionRefused::class)
        ->and(($this->rows)())->toBe($before)
        ->and((array) DB::table('sport_events')->where('id', $event->id)->first())->toBe($eventBefore)
        ->and(DB::table('cfb_final_start_recovery_records')->count())->toBe(2);
})->with([false, true]);

it('refuses changed source preimages or expired authority without overwriting newer evidence', function (string $change): void {
    [$auth, $event] = recoveryAuthorizedApplyFixture($this);
    match ($change) {
        'game' => $this->game->update(['home_score' => 1]),
        'event' => $event->update(['starts_at' => '2026-08-30 10:00:00']),
        'team' => Team::whereKey($this->game->home_team_id)->update(['espn_id' => '101']),
        'link' => $this->game->update(['sport_event_id' => null]),
        'expiry' => $this->travel(11)->minutes(),
    };
    $before = ($this->rows)();
    $eventBefore = (array) DB::table('sport_events')->where('id', $event->id)->first();
    expect(fn () => app(CfbFinalStartRecoveryApply::class)->apply($auth['id'], $auth['record_hash'], 'synthetic-executor', 'Must refuse changed evidence.'))
        ->toThrow(EloAdmissionRefused::class)->and(($this->rows)())->toBe($before)
        ->and((array) DB::table('sport_events')->where('id', $event->id)->first())->toBe($eventBefore)
        ->and(DB::table('cfb_final_start_recovery_records')->count())->toBe(1);
})->with(['game', 'event', 'team', 'link', 'expiry']);

it('rolls source clocks back if durable applied evidence cannot be inserted', function (): void {
    [$auth, $event] = recoveryAuthorizedApplyFixture($this);
    $before = ($this->rows)();
    $eventBefore = (array) DB::table('sport_events')->where('id', $event->id)->first();
    $mysql = DB::connection()->getDriverName() === 'mysql';
    DB::unprepared($mysql
        ? "CREATE TRIGGER cfb_clock_audit_failure BEFORE INSERT ON cfb_final_start_recovery_records FOR EACH ROW BEGIN IF NEW.record_kind = 'applied' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'synthetic audit failure'; END IF; END"
        : "CREATE TRIGGER cfb_clock_audit_failure BEFORE INSERT ON cfb_final_start_recovery_records WHEN NEW.record_kind = 'applied' BEGIN SELECT RAISE(ABORT, 'synthetic audit failure'); END");
    try {
        expect(fn () => app(CfbFinalStartRecoveryApply::class)->apply($auth['id'], $auth['record_hash'], 'synthetic-executor', 'Injected audit failure.'))
            ->toThrow(PDOException::class)->and(($this->rows)())->toBe($before)
            ->and((array) DB::table('sport_events')->where('id', $event->id)->first())->toBe($eventBefore)
            ->and(DB::table('cfb_final_start_recovery_records')->count())->toBe(1);
    } finally {
        DB::unprepared('DROP TRIGGER cfb_clock_audit_failure');
    }
});

it('rechecks clocks after audit insertion and rolls back a trigger substitution', function (): void {
    [$auth, $event] = recoveryAuthorizedApplyFixture($this);
    $before = ($this->rows)();
    $eventBefore = (array) DB::table('sport_events')->where('id', $event->id)->first();
    $id = (int) $this->game->id;
    $mysql = DB::connection()->getDriverName() === 'mysql';
    DB::unprepared($mysql
        ? "CREATE TRIGGER cfb_clock_audit_substitution AFTER INSERT ON cfb_final_start_recovery_records FOR EACH ROW BEGIN IF NEW.record_kind = 'applied' THEN UPDATE cfb_games SET game_time = '00:00:00' WHERE id = {$id}; END IF; END"
        : "CREATE TRIGGER cfb_clock_audit_substitution AFTER INSERT ON cfb_final_start_recovery_records WHEN NEW.record_kind = 'applied' BEGIN UPDATE cfb_games SET game_time = '00:00:00' WHERE id = {$id}; END");
    try {
        expect(fn () => app(CfbFinalStartRecoveryApply::class)->apply($auth['id'], $auth['record_hash'], 'synthetic-executor', 'Injected audit-side substitution.'))
            ->toThrow(EloAdmissionRefused::class)->and(($this->rows)())->toBe($before)
            ->and((array) DB::table('sport_events')->where('id', $event->id)->first())->toBe($eventBefore)
            ->and(DB::table('cfb_final_start_recovery_records')->count())->toBe(1);
    } finally {
        DB::unprepared('DROP TRIGGER cfb_clock_audit_substitution');
    }
});

it('applies a reviewed batch atomically and does not retain the first Game if the second fails', function (): void {
    $expected = recoveryAuthorizationExpectation();
    $event1 = SportEvent::factory()->create(['sport' => 'cfb', 'starts_at' => '2026-08-31 11:00:00']);
    $event2 = SportEvent::factory()->create(['sport' => 'cfb', 'starts_at' => '2026-08-24 11:00:00']);
    $this->game->update(['sport_event_id' => $event1->id]);
    $second = Game::factory()->create(['espn_event_id' => '9002', 'season' => 2026, 'status' => 'STATUS_FINAL',
        'home_team_id' => $this->game->home_team_id, 'away_team_id' => $this->game->away_team_id, 'home_score' => 0, 'away_score' => 3,
        'game_date' => '2026-08-24', 'game_time' => '11:00:00', 'sport_event_id' => $event2->id, 'kickoff_observation' => null]);
    $payload2 = $this->payload;
    $payload2['header']['id'] = '9002';
    $payload2['header']['competitions'][0]['date'] = '2026-08-25T12:00:00Z';
    $this->provider->shouldReceive('getGame')->once()->with('9001')->andReturn($this->payload);
    $this->provider->shouldReceive('getGame')->once()->with('9002')->andReturn($payload2);
    $plan = $this->planner->fetchPlan([$this->game->id, $second->id], true);
    $preview = app(CfbFinalStartMutationPreview::class)->build($plan, $plan['plan_hash']);
    $auth = app(CfbFinalStartRecoveryAuthorizations::class)->authorize($preview, $preview['preview_hash'], $expected, 'synthetic-reviewer', 'Reviewed batch.');
    $before = DB::table('cfb_games')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    $events = DB::table('sport_events')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    $mysql = DB::connection()->getDriverName() === 'mysql';
    $id = (int) $second->id;
    DB::unprepared($mysql
        ? "CREATE TRIGGER cfb_clock_second_failure BEFORE UPDATE ON cfb_games FOR EACH ROW BEGIN IF NEW.id = {$id} THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'synthetic second Game failure'; END IF; END"
        : "CREATE TRIGGER cfb_clock_second_failure BEFORE UPDATE ON cfb_games WHEN NEW.id = {$id} BEGIN SELECT RAISE(ABORT, 'synthetic second Game failure'); END");
    $service = app(CfbFinalStartRecoveryApply::class);
    try {
        expect(fn () => $service->apply($auth['id'], $auth['record_hash'], 'synthetic-executor', 'Batch rollback control.'))
            ->toThrow(PDOException::class)
            ->and(DB::table('cfb_games')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all())->toBe($before)
            ->and(DB::table('sport_events')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all())->toBe($events)
            ->and(DB::table('cfb_final_start_recovery_records')->count())->toBe(1);
    } finally {
        DB::unprepared('DROP TRIGGER cfb_clock_second_failure');
    }
    expect($service->apply($auth['id'], $auth['record_hash'], 'synthetic-executor', 'Reviewed batch after control.')['status'])->toBe('applied')
        ->and(DB::table('cfb_final_start_recovery_records')->count())->toBe(2);
});

it('refuses a caller-owned frame for apply and revocation without unwinding it', function (string $operation): void {
    [$auth] = recoveryAuthorizedApplyFixture($this);
    DB::beginTransaction();
    try {
        expect(fn () => app(CfbFinalStartRecoveryApply::class)->{$operation}($auth['id'], $auth['record_hash'], 'synthetic-executor', 'Caller frame control.'))
            ->toThrow(EloAdmissionRefused::class)->and(DB::transactionLevel())->toBe(1)
            ->and(DB::table('cfb_final_start_recovery_records')->count())->toBe(1);
    } finally {
        DB::rollBack();
    }
})->with(['apply', 'revoke']);

it('keeps apply on the owned primary when an unused read handle is different', function (): void {
    [$auth] = recoveryAuthorizedApplyFixture($this);
    $connection = DB::connection();
    $modified = $connection->hasModifiedRecords();
    $connection->forgetRecordModificationState();
    $original = $connection->getReadPdo();
    $alias = 'cfb_apply_read_handle_control';
    if ($connection->getDriverName() === 'mysql') {
        $configuration = $connection->getConfig();
        unset($configuration['name']);
        config(['database.connections.'.$alias => $configuration]);
        $other = DB::connection($alias)->getPdo();
    } else {
        // A wholly empty read store proves no source query is silently routed there.
        $other = new PDO('sqlite::memory:');
    }
    expect($other)->not->toBe($connection->getPdo());
    $connection->setReadPdo($other);
    try {
        expect($connection->getReadPdo())->toBe($other);
        $result = app(CfbFinalStartRecoveryApply::class)->apply($auth['id'], $auth['record_hash'], 'synthetic-executor', 'Owned primary read control.');
        expect($result['status'])->toBe('applied');
    } finally {
        $connection->setReadPdo($original);
        if ($modified) {
            $connection->recordsHaveBeenModified();
        } else {
            $connection->forgetRecordModificationState();
        }
        if ($connection->getDriverName() === 'mysql') {
            DB::purge($alias);
        }
    }
    expect(DB::table('cfb_final_start_recovery_records')->count())->toBe(2);
});
function recoveryOperatorDocuments(array $documents, Closure $operation): mixed
{
    $directory = realpath(sys_get_temp_dir()).'/cfb-operator-'.bin2hex(random_bytes(12));
    if (! mkdir($directory, 0700) || ! chmod($directory, 0700)) {
        throw new RuntimeException('Synthetic private directory unavailable.');
    }
    $paths = [];
    try {
        foreach ($documents as $name => $document) {
            $path = $directory.'/'.$name.'.json';
            file_put_contents($path, app(CanonicalPayloadHasher::class)->encode($document));
            chmod($path, 0600);
            $paths[$name] = $path;
        }

        return $operation($paths, $directory);
    } finally {
        foreach (glob($directory.'/*') as $path) {
            unlink($path);
        }
        rmdir($directory);
    }
}

it('executes explicit operator preview authorization and apply without downstream generation', function (): void {
    $expected = recoveryAuthorizationExpectation();
    $this->provider->shouldReceive('getGame')->once()->with('9001')->andReturn($this->payload);
    $plan = $this->planner->fetchPlan([$this->game->id], true);
    $preview = app(CfbFinalStartMutationPreview::class)->build($plan, $plan['plan_hash']);
    $before = ($this->rows)();
    recoveryOperatorDocuments(['plan' => $plan, 'preview' => $preview, 'release' => $expected], function (array $paths) use ($plan, $preview, $before): void {
        $this->artisan('cfb:final-start-recovery', ['operation' => 'preview', '--document' => $paths['plan'], '--document-hash' => $plan['plan_hash']])
            ->expectsOutput(app(CanonicalPayloadHasher::class)->encode($preview))->assertExitCode(0);
        expect(($this->rows)())->toBe($before)->and(CfbFinalStartRecoveryRecord::count())->toBe(0);
        $this->artisan('cfb:final-start-recovery', ['operation' => 'authorize', '--document' => $paths['preview'], '--document-hash' => $preview['preview_hash'],
            '--release-expectation' => $paths['release'], '--actor' => 'synthetic-independent-reviewer', '--reason' => 'CLI exact preview review.'])->assertExitCode(0);
        $auth = CfbFinalStartRecoveryRecord::firstOrFail();
        expect(($this->rows)())->toBe($before)->and($auth->record_kind)->toBe('authorization');
        $options = ['--authorization-id' => (string) $auth->id, '--authorization-hash' => $auth->record_hash,
            '--actor' => 'synthetic-executor', '--reason' => 'CLI authorized execution.'];
        $this->artisan('cfb:final-start-recovery', ['operation' => 'apply', ...$options])->assertExitCode(0);
        expect(json_decode(DB::table('cfb_games')->where('id', $this->game->id)->value('kickoff_observation'), true)['kind'])->toBe('late_final_summary')
            ->and(CfbGameStart::for($this->game->fresh()))->toBeNull()
            ->and(CfbFinalStartRecoveryRecord::count())->toBe(2)->and(($this->rows)()['history'])->toBe($before['history'])
            ->and(DB::table('calculation_runs')->count())->toBe(0)->and(CanonicalPrediction::count())->toBe(0);
        $rows = ($this->rows)();
        $this->artisan('cfb:final-start-recovery', ['operation' => 'apply', ...$options])->assertExitCode(0);
        $this->artisan('cfb:final-start-recovery', ['operation' => 'revoke', ...$options])->assertExitCode(1);
        expect(($this->rows)())->toBe($rows)->and(CfbFinalStartRecoveryRecord::count())->toBe(2);
    });
});

it('allows explicit operator revocation after expiry and release closure without source writes', function (): void {
    [$auth] = recoveryAuthorizedApplyFixture($this);
    app(CalculationReleaseManager::class)->retire(CalculationRelease::where('public_id', $auth['payload']['release_expectation']['release_public_id'])->firstOrFail());
    $this->travel(11)->minutes();
    $before = ($this->rows)();
    $options = ['--authorization-id' => (string) $auth['id'], '--authorization-hash' => $auth['record_hash'], '--actor' => 'synthetic-reviewer', '--reason' => 'Revoke an expired closed request.'];
    $this->artisan('cfb:final-start-recovery', ['operation' => 'revoke', ...$options])->assertExitCode(0);
    $this->artisan('cfb:final-start-recovery', ['operation' => 'apply', ...$options])->assertExitCode(1);
    expect(($this->rows)())->toBe($before)->and(CfbFinalStartRecoveryRecord::count())->toBe(2)
        ->and(CfbFinalStartRecoveryRecord::where('record_kind', 'revocation')->count())->toBe(1);
});

it('rejects ambiguous or incomplete operator requests before source writes', function (array $options): void {
    $this->provider->shouldReceive('getGame')->never();
    $before = ($this->rows)();
    $this->artisan('cfb:final-start-recovery', $options)->assertExitCode(1);
    expect(($this->rows)())->toBe($before)->and(CfbFinalStartRecoveryRecord::count())->toBe(0);
})->with([
    'unknown operation' => [['operation' => 'publish']],
    'missing required input' => [['operation' => 'preview']],
    'unused option' => [['operation' => 'preview', '--document' => '/unread', '--document-hash' => str_repeat('a', 64), '--actor' => 'unused']],
    'noncanonical ID' => [['operation' => 'apply', '--authorization-id' => '01', '--authorization-hash' => str_repeat('a', 64), '--actor' => 'synthetic', '--reason' => 'Reject ID.']],
]);

it('refuses unsafe or malformed private operator input files', function (string $failure): void {
    recoveryOperatorDocuments(['input' => ['value' => true]], function (array $paths, string $directory) use ($failure): void {
        $path = $paths['input'];
        if ($failure === 'permissions') {
            chmod($path, 0644);
        } elseif ($failure === 'symlink') {
            symlink($path, $directory.'/linked.json');
            $path = $directory.'/linked.json';
        } elseif ($failure === 'hardlink') {
            link($path, $directory.'/linked.json');
        } elseif ($failure === 'oversized') {
            file_put_contents($path, str_repeat('a', 262145));
        } elseif ($failure === 'malformed') {
            file_put_contents($path, '{bad');
        } elseif ($failure === 'list') {
            file_put_contents($path, '[]');
        } elseif ($failure === 'relative') {
            $path = 'relative.json';
        }
        expect(fn () => app(CfbFinalStartRecoveryDocumentFile::class)->read($path))->toThrow($failure === 'malformed' ? JsonException::class : RuntimeException::class)
            ->and(CfbFinalStartRecoveryRecord::count())->toBe(0);
    });
})->with(['permissions', 'symlink', 'hardlink', 'oversized', 'malformed', 'list', 'relative']);

it('requires the independently supplied preview hash before operator authorization', function (): void {
    $expected = recoveryAuthorizationExpectation();
    $this->provider->shouldReceive('getGame')->once()->with('9001')->andReturn($this->payload);
    $plan = $this->planner->fetchPlan([$this->game->id], true);
    $preview = app(CfbFinalStartMutationPreview::class)->build($plan, $plan['plan_hash']);
    $before = ($this->rows)();
    recoveryOperatorDocuments(['preview' => $preview, 'release' => $expected], function (array $paths): void {
        $this->artisan('cfb:final-start-recovery', ['operation' => 'authorize', '--document' => $paths['preview'], '--document-hash' => str_repeat('0', 64),
            '--release-expectation' => $paths['release'], '--actor' => 'synthetic-reviewer', '--reason' => 'Refuse a substituted hash.'])->assertExitCode(1);
    });
    expect(($this->rows)())->toBe($before)->and(CfbFinalStartRecoveryRecord::count())->toBe(0);
});

it('retains a recovered linked Event clock after an identical actual summary poll', function (string $timezone, string $date): void {
    config(['app.timezone' => $timezone]);
    $this->travelTo(CarbonImmutable::parse('2026-11-02T12:00:00Z'));
    $this->payload['header']['competitions'][0]['date'] = $date;
    [$auth, $event, $preview] = recoveryAuthorizedApplyFixture($this);
    $applied = app(CfbFinalStartRecoveryApply::class)->apply($auth['id'], $auth['record_hash'], 'synthetic-executor', 'Execute reviewed synthetic clocks.');
    $expected = $preview['changes'][0]['event']['after']['starts_at'];
    $before = DB::table('sport_events')->where('id', $event->id)->value('starts_at');
    expect($applied['status'])->toBe('applied')->and($before)->toBe($expected)
        ->and(CfbGameStart::for($this->game->fresh()))->toBeNull();
    $receipt = $this->game->fresh()->getRawOriginal('kickoff_observation');
    $espn = Mockery::mock(EspnService::class);
    $espn->shouldReceive('getGame')->once()->with('9001')->andReturn($this->payload);
    $players = Mockery::mock(SyncPlayerStats::class);
    $players->shouldNotReceive('execute');
    $teams = Mockery::mock(SyncTeamStats::class);
    $teams->shouldNotReceive('execute');
    Storage::fake('cfb-recovery-planner-plays');
    config(['cfb.data.source_disk' => 'cfb-recovery-planner-plays']);
    // A real incomplete observation preserves the clock exercise without inventing play coverage.
    $espn->shouldReceive('getPlays')->once()->with('9001', '9001')->andReturn(['items' => [], 'count' => 0]);
    $plays = new SyncPlays($espn);
    $updated = (new SyncGameDetails($espn, $players, $teams, $plays))->execute('9001');
    $after = DB::table('sport_events')->where('id', $event->id)->value('starts_at');
    $playCheck = GameDataCheck::where('game_id', $this->game->id)->where('component', 'plays')->sole();
    expect($updated['plays'])->toBe(0)->and($playCheck->state)->toBe('partial')->and($playCheck->accepted_at)->toBeNull()
        ->and(Storage::disk('cfb-recovery-planner-plays')->exists($playCheck->source_path))->toBeTrue()
        ->and($after)->toBe($expected)
        ->and($this->game->fresh()->getRawOriginal('kickoff_observation'))->toBe($receipt)
        ->and(CfbGameStart::for($this->game->fresh()))->toBeNull();
})->with([
    'Chicago' => ['America/Chicago', '2026-09-01T12:00:00Z'],
    'UTC' => ['UTC', '2026-09-01T12:00:00Z'],
    'first repeated hour' => ['America/Chicago', '2026-11-01T06:30:00Z'],
    'second repeated hour' => ['America/Chicago', '2026-11-01T07:30:00Z'],
]);
