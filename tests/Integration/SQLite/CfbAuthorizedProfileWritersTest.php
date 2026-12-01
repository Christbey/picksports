<?php

use App\Actions\CFB\CalculateElo;
use App\Exceptions\EloAdmissionRefused;
use App\Models\CalculationRelease;
use App\Models\CFB\EloRating;
use App\Models\CFB\Game;
use App\Models\CFB\Team;
use App\Models\CFB\TeamSeasonAffiliation;
use App\Services\CFB\Elo\CfbEloExecutionProfile;
use App\Services\CFB\Elo\CfbFinalStartObservation;
use App\Services\CFB\Elo\EloRebuildService;
use App\Services\CFB\Predictions\CfbCalculationReleaseDefinition;
use App\Services\Predictions\CalculationReleaseManager;
use App\Services\Predictions\CanonicalPayloadHasher;
use App\Services\Sports\Elo\EloWriteTargetIdentity;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\StandaloneEloTestCase;
use Tests\Support\ObservedCfbGameFixture;

uses(StandaloneEloTestCase::class);

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-09-02T14:00:00Z'));
    config()->set('app.code_version', str_repeat('a', 40));
    Http::preventStrayRequests();
});
afterEach(fn () => $this->travelBack());

/** Actual synthetic summary proposal and lifecycle approval, never the future operator apply workflow. */
function authorizedCfbWriterFixture(): array
{
    $home = Team::factory()->create(['espn_id' => '100', 'elo_rating' => 1500, 'division' => 'FBS']);
    $away = Team::factory()->create(['espn_id' => '200', 'elo_rating' => 1500, 'division' => 'FBS']);
    foreach ([$home, $away] as $team) {
        TeamSeasonAffiliation::create(['team_id' => $team->id, 'season' => 2026,
            'subdivision' => 'FBS', 'conference' => 'Synthetic', 'source' => 'synthetic_authorized_writer']);
    }
    $game = Game::factory()->create(['espn_event_id' => '9001', 'home_team_id' => $home->id, 'away_team_id' => $away->id,
        'season' => 2026, 'week' => 1, 'season_type' => '2', 'neutral_site' => false,
        'status' => 'STATUS_SCHEDULED', 'home_score' => 0, 'away_score' => 3]);
    $game = ObservedCfbGameFixture::observe($game, '2026-09-01T12:00:00Z');
    $game->update(['status' => 'STATUS_FINAL']);
    $summary = ['header' => ['id' => '9001', 'season' => ['year' => 2026], 'competitions' => [[
        'date' => '2026-09-01T12:00:00Z', 'dateValid' => true, 'timeValid' => true,
        'status' => ['type' => ['name' => 'STATUS_FINAL', 'completed' => true]],
        'competitors' => [['homeAway' => 'home', 'team' => ['id' => '100'], 'score' => '0'],
            ['homeAway' => 'away', 'team' => ['id' => '200'], 'score' => '3']],
    ]]]];
    $receipt = app(CfbFinalStartObservation::class)->propose([
        ...$game->fresh()->getAttributes(), 'home_provider_team_id' => '100', 'away_provider_team_id' => '200',
    ], $summary);
    DB::table('cfb_games')->where('id', $game->id)->update([
        'kickoff_observation' => app(CanonicalPayloadHasher::class)->encode($receipt),
    ]);
    $profile = CfbEloExecutionProfile::prospectiveFinalRecovery();
    $configuration = $profile->releaseConfiguration(app(CfbCalculationReleaseDefinition::class)->configuration());
    $target = app(EloWriteTargetIdentity::class)->describe(DB::connection());
    $ledger = hash('sha256', json_encode($profile->ledgerConfiguration(config('cfb.elo')), JSON_THROW_ON_ERROR));
    $release = CalculationRelease::factory()->create(['sport' => 'cfb', 'phase' => 'pregame',
        'calculator_name' => 'cfb-pregame-rules', 'release_type' => 'rules', 'semantic_version' => '1.11.2',
        'code_revision' => config('app.code_version'), 'configuration' => $configuration,
        'configuration_hash' => app(CanonicalPayloadHasher::class)->hash($configuration),
        'input_schema_version' => 'cfb-pregame-v1', 'status' => 'draft',
        'metadata' => ['cfb_elo_execution' => ['write_target_fingerprint' => $target['fingerprint'],
            'write_target_scope' => $target['scope'], 'ledger_configuration_hash' => $ledger,
            'execution_profile' => $profile->integrityConfiguration()]]]);
    $release = app(CalculationReleaseManager::class)->approve($release, 'synthetic-writer', 'Synthetic writer scope only.');
    $expected = ['release_public_id' => $release->public_id, 'configuration_hash' => $release->configuration_hash,
        'code_revision' => $release->code_revision, 'write_target_fingerprint' => $target['fingerprint'],
        'ledger_configuration_hash' => $ledger];

    return [$game->fresh(), $home->fresh(), $away->fresh(), $profile, $expected, $release];
}

it('executes the actual new-model calculator under live release authority and keeps repeated publication idempotent', function (): void {
    [$game, $home, $away, $profile, $expected, $release] = authorizedCfbWriterFixture();
    $calculator = app(CalculateElo::class)->withExecutionProfile($profile, $expected);
    expect($calculator->execute($game)['skipped'])->toBeFalse()
        ->and(EloRating::query()->count())->toBe(2)
        ->and(EloRating::query()->pluck('model_version')->unique()->values()->all())->toBe(['cfb-elo-2.0.3'])
        ->and(DB::table('cfb_elo_season_initializations')->count())->toBe(2);
    $before = DB::table('cfb_elo_ratings')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    expect(array_unique(array_column($before, 'recorded_at_utc')))->toBe(['2026-09-02 14:00:00.000000'])
        ->and($calculator->execute($game->fresh())['skipped'])->toBeTrue()
        ->and(DB::table('cfb_elo_ratings')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all())->toBe($before)
        ->and((float) $home->fresh()->elo_rating + (float) $away->fresh()->elo_rating)->toBe(3000.0)
        ->and($release->fresh()->status)->toBe('approved')
        ->and(DB::connection()->transactionLevel())->toBe(0);
});

it('rechecks actual approval when the calculator was constructed before retirement', function (): void {
    [$game, $home, $away, $profile, $expected, $release] = authorizedCfbWriterFixture();
    $calculator = app(CalculateElo::class)->withExecutionProfile($profile, $expected);
    app(CalculationReleaseManager::class)->retire($release);
    expect(fn () => $calculator->execute($game))->toThrow(EloAdmissionRefused::class, 'cfb_current_release_not_unique');
    expect(EloRating::query()->count())->toBe(0)->and((float) $home->fresh()->elo_rating)->toBe(1500.0)
        ->and((float) $away->fresh()->elo_rating)->toBe(1500.0)->and($release->fresh()->status)->toBe('retired');
});

it('owns calculator expectations independently of caller references before guard preparation', function (): void {
    [$game, $home, $away, $profile, $expected, $release] = authorizedCfbWriterFixture();
    $callerId = $release->public_id;
    $expected['release_public_id'] = &$callerId;
    $calculator = app(CalculateElo::class)->withExecutionProfile($profile, $expected);
    $manager = app(CalculationReleaseManager::class);
    $manager->retire($release);
    $id = strtolower((string) Str::ulid());
    $next = CalculationRelease::factory()->create([
        ...$release->only(['sport', 'phase', 'calculator_name', 'release_type', 'code_revision', 'configuration_hash', 'configuration', 'input_schema_version']),
        'public_id' => $id, 'semantic_version' => '1.11.2+recovery.'.$id, 'status' => 'draft',
        'metadata' => ['cfb_elo_execution' => $release->metadata['cfb_elo_execution'],
            'cfb_elo_recovery_origin_release_public_id' => $release->public_id],
    ]);
    $next = $manager->approve($next, 'synthetic-next', 'Independent synthetic writer rollover.');
    $callerId = $next->public_id;
    expect(fn () => $calculator->execute($game))->toThrow(EloAdmissionRefused::class, 'cfb_current_release_not_approved_for_runtime');
    expect(EloRating::query()->count())->toBe(0)->and((float) $home->fresh()->elo_rating)->toBe(1500.0);
});

it('rolls back actual calculator rows when a later rating callback retires the current release', function (): void {
    [$game, $home, $away, $profile, $expected, $release] = authorizedCfbWriterFixture();
    $dispatcher = EloRating::getEventDispatcher();
    EloRating::setEventDispatcher(clone $dispatcher);
    $calls = 0;
    EloRating::created(function () use (&$calls, $release): void {
        if ($calls++ === 0) {
            app(CalculationReleaseManager::class)->retire($release);
        }
    });
    try {
        expect(fn () => app(CalculateElo::class)->withExecutionProfile($profile, $expected)->execute($game))
            ->toThrow(EloAdmissionRefused::class);
        expect($calls)->toBeGreaterThan(0)->and(EloRating::query()->count())->toBe(0)
            ->and(DB::table('cfb_elo_season_initializations')->count())->toBe(0)
            ->and((float) $home->fresh()->elo_rating)->toBe(1500.0)->and((float) $away->fresh()->elo_rating)->toBe(1500.0)
            ->and($release->fresh()->status)->toBe('approved')->and(DB::connection()->transactionLevel())->toBe(0);
    } finally {
        EloRating::setEventDispatcher($dispatcher);
    }
});

it('activates the actual new-model rebuild while retaining unreceipted legacy rows without inventing their provenance', function (): void {
    [$game, $home, $away, $profile, $expected] = authorizedCfbWriterFixture();
    foreach ([[$home, 1900], [$away, 1100]] as [$team, $rating]) {
        DB::table('cfb_teams')->where('id', $team->id)->update(['elo_rating' => $rating]);
        DB::table('cfb_elo_ratings')->insert(['team_id' => $team->id, 'game_id' => $game->id, 'season' => 2026, 'week' => 1,
            'season_type' => '2', 'date' => '2026-09-01', 'elo_before' => 1500, 'elo_rating' => $rating,
            'elo_change' => $rating - 1500, 'model_version' => 'cfb-elo-2.0.1', 'active_slot' => 1,
            'result_fingerprint' => null, 'season_initialization_id' => null, 'recorded_at_utc' => null, 'receipt_hash' => null]);
    }
    $legacy = DB::table('cfb_elo_ratings')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    $service = app(EloRebuildService::class)->withExecutionProfile($profile, $expected);
    $candidate = $service->build();
    expect((float) $home->fresh()->elo_rating)->toBe(1900.0)->and((float) $away->fresh()->elo_rating)->toBe(1100.0)
        ->and(EloRating::query()->count())->toBe(2);
    expect($service->activate($candidate['id'])['status'])->toBe('active');
    foreach ($legacy as $row) {
        $stored = (array) DB::table('cfb_elo_ratings')->where('id', $row['id'])->first();
        expect($stored)->toBe([...$row, 'active_slot' => null])->and($stored['recorded_at_utc'])->toBeNull()
            ->and($stored['receipt_hash'])->toBeNull();
    }
    expect(EloRating::query()->count())->toBe(2)
        ->and(EloRating::query()->pluck('model_version')->unique()->values()->all())->toBe(['cfb-elo-2.0.3'])
        ->and(DB::table('cfb_elo_ratings')->count())->toBe(4)
        ->and((float) $home->fresh()->elo_rating + (float) $away->fresh()->elo_rating)->toBe(3000.0)
        ->and(DB::connection()->transactionLevel())->toBe(0);
});

it('refuses activation after approval was retired following candidate creation', function (): void {
    [$game, $home, $away, $profile, $expected, $release] = authorizedCfbWriterFixture();
    $service = app(EloRebuildService::class)->withExecutionProfile($profile, $expected);
    $candidate = $service->build();
    app(CalculationReleaseManager::class)->retire($release);
    expect(fn () => $service->activate($candidate['id']))->toThrow(EloAdmissionRefused::class);
    expect(DB::table('cfb_elo_rebuilds')->where('id', $candidate['id'])->value('status'))->toBe('candidate')
        ->and(EloRating::query()->count())->toBe(0)->and((float) $home->fresh()->elo_rating)->toBe(1500.0)
        ->and((float) $away->fresh()->elo_rating)->toBe(1500.0)->and($release->fresh()->status)->toBe('retired');
});

it('rolls back actual activation when a later Team callback invalidates its current release', function (): void {
    [$game, $home, $away, $profile, $expected, $release] = authorizedCfbWriterFixture();
    $service = app(EloRebuildService::class)->withExecutionProfile($profile, $expected);
    $candidate = $service->build();
    $dispatcher = Team::getEventDispatcher();
    Team::setEventDispatcher(clone $dispatcher);
    $calls = 0;
    Team::updated(function () use (&$calls, $release): void {
        if ($calls++ === 0) {
            app(CalculationReleaseManager::class)->invalidate($release, 'Synthetic later activation callback.');
        }
    });
    try {
        expect(fn () => $service->activate($candidate['id']))->toThrow(EloAdmissionRefused::class);
        expect($calls)->toBeGreaterThan(0)->and(EloRating::query()->count())->toBe(0)
            ->and(DB::table('cfb_elo_season_initializations')->count())->toBe(0)
            ->and(DB::table('cfb_elo_rebuilds')->where('id', $candidate['id'])->value('status'))->toBe('candidate')
            ->and((float) $home->fresh()->elo_rating)->toBe(1500.0)->and((float) $away->fresh()->elo_rating)->toBe(1500.0)
            ->and($release->fresh()->status)->toBe('approved')->and(DB::connection()->transactionLevel())->toBe(0);
    } finally {
        Team::setEventDispatcher($dispatcher);
    }
});

it('does not retain prior expectations when a fresh execution profile is requested without them', function (): void {
    [$game, $home, $away, $profile, $expected] = authorizedCfbWriterFixture();
    $calculator = app(CalculateElo::class)->withExecutionProfile($profile, $expected)->withExecutionProfile($profile);
    $service = app(EloRebuildService::class)->withExecutionProfile($profile, $expected)->withExecutionProfile($profile);
    $connection = DB::connection();
    $dispatcher = $connection->getEventDispatcher();
    $connection->setEventDispatcher(clone $dispatcher);
    $queries = 0;
    $connection->listen(function () use (&$queries): void {
        $queries++;
    });
    try {
        expect(fn () => $calculator->execute($game))->toThrow(EloAdmissionRefused::class);
        expect(fn () => $service->activate(999))->toThrow(EloAdmissionRefused::class);
        expect($queries)->toBe(0);
    } finally {
        $connection->setEventDispatcher($dispatcher);
    }
});

it('refuses a foreign physical transaction without consuming or rolling back its caller-owned write', function (): void {
    [$game, $home, $away, $profile, $expected] = authorizedCfbWriterFixture();
    $connection = DB::connection();
    $connection->beginTransaction();
    try {
        DB::table('cfb_teams')->where('id', $home->id)->update(['elo_rating' => 1501]);
        expect(fn () => app(CalculateElo::class)->withExecutionProfile($profile, $expected)->execute($game))
            ->toThrow(EloAdmissionRefused::class);
        expect(fn () => app(EloRebuildService::class)->withExecutionProfile($profile, $expected)->activate(999))
            ->toThrow(EloAdmissionRefused::class);
        expect($connection->transactionLevel())->toBe(1)->and($connection->getPdo()->inTransaction())->toBeTrue()
            ->and((float) $home->fresh()->elo_rating)->toBe(1501.0);
    } finally {
        $connection->rollBack();
    }
    expect((float) $home->fresh()->elo_rating)->toBe(1500.0);
});
