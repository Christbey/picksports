<?php

use App\Exceptions\EloAdmissionRefused;
use App\Models\CFB\Game;
use App\Models\CFB\Team;
use App\Models\SportEvent;
use App\Services\CFB\Elo\CfbFinalStartMutationPreview;
use App\Services\CFB\Elo\CfbFinalStartObservation;
use App\Services\CFB\Elo\CfbFinalStartRecoveryApply;
use App\Services\CFB\Elo\CfbFinalStartRecoveryAuthorizations;
use App\Services\CFB\Elo\CfbFinalStartRecoveryPlanner;
use App\Services\CFB\Predictions\CfbCalculationReleaseRegistrar;
use App\Services\ESPN\CFB\EspnService;
use App\Services\Predictions\CanonicalPayloadHasher;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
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

function idempotentAuthorizationExpectation(): array
{
    config(['app.code_version' => str_repeat('a', 40)]);
    $release = app(CfbCalculationReleaseRegistrar::class)->register('1.11.2', true,
        'synthetic-existing-release-owner', 'Synthetic existing prospective release.', publicId: strtolower((string) Str::ulid()));

    return ['release_public_id' => $release->public_id, 'configuration_hash' => $release->configuration_hash,
        'code_revision' => $release->code_revision,
        'write_target_fingerprint' => $release->metadata['cfb_elo_execution']['write_target_fingerprint'],
        'ledger_configuration_hash' => $release->metadata['cfb_elo_execution']['ledger_configuration_hash']];
}

function idempotentAuthorizedFixture(object $test): array
{
    $expected = idempotentAuthorizationExpectation();
    $event = SportEvent::factory()->create(['sport' => 'cfb', 'starts_at' => '2026-08-31 11:00:00']);
    $test->game->update(['sport_event_id' => $event->id, 'game_date' => '2026-08-31', 'game_time' => '11:00:00']);
    $test->provider->shouldReceive('getGame')->once()->with('9001')->andReturn($test->payload);
    $plan = $test->planner->fetchPlan([$test->game->id], true);
    $preview = app(CfbFinalStartMutationPreview::class)->build($plan, $plan['plan_hash']);
    $auth = app(CfbFinalStartRecoveryAuthorizations::class)->authorize($preview,
        $preview['preview_hash'], $expected, 'synthetic-independent-reviewer', 'Reviewed synthetic source clocks.');

    return [$auth, $event, $preview];
}

it('rechecks preview expiry after reading an idempotent applied receipt without rewriting newer state', function (): void {
    expect(DB::connection()->getDriverName())->toBe('sqlite');
    [$auth, $event] = idempotentAuthorizedFixture($this);
    $service = app(CfbFinalStartRecoveryApply::class);
    expect($service->apply($auth['id'], $auth['record_hash'], 'synthetic-executor', 'Initial reviewed clock apply.')['status'])->toBe('applied');
    $before = ($this->rows)();
    $eventBefore = (array) DB::table('sport_events')->where('id', $event->id)->first();
    $records = DB::table('cfb_final_start_recovery_records')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    $releases = DB::table('calculation_releases')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    $pdo = DB::connection()->getPdo();
    $hits = 0;
    // The record reader's byte-size expression executes only while fetching the physical payload.
    $pdo->sqliteCreateFunction('length', function ($value) use (&$hits): ?int {
        if ($value === null) {
            return null;
        }
        if (str_contains((string) $value, 'owned-final-start-clock-apply-v1') && $hits === 0) {
            $hits++;
            $this->travel(11)->minutes();
        }

        return strlen((string) $value);
    }, 1);
    try {
        expect(fn () => $service->apply($auth['id'], $auth['record_hash'], 'synthetic-retry', 'Expiry during physical receipt read.'))
            ->toThrow(EloAdmissionRefused::class);
        expect($hits)->toBe(1)->and(($this->rows)())->toBe($before)
            ->and((array) DB::table('sport_events')->where('id', $event->id)->first())->toBe($eventBefore)
            ->and(DB::table('cfb_final_start_recovery_records')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all())->toBe($records)
            ->and(DB::table('calculation_releases')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all())->toBe($releases)
            ->and(DB::transactionLevel())->toBe(0)->and($pdo->inTransaction())->toBeFalse();
    } finally {
        $this->travelBack();
    }
});
