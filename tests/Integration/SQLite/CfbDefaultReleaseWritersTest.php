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
function defaultCfbWriterFixture(bool $approve = true): array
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
    if ($approve) {
        $release = app(CalculationReleaseManager::class)->approve($release, 'synthetic-writer', 'Synthetic writer scope only.');
    }
    $expected = ['release_public_id' => $release->public_id, 'configuration_hash' => $release->configuration_hash,
        'code_revision' => $release->code_revision, 'write_target_fingerprint' => $target['fingerprint'],
        'ledger_configuration_hash' => $ledger];

    return [$game->fresh(), $home->fresh(), $away->fresh(), $profile, $expected, $release];
}

it('dispatches the actual default calculator through the current release without mutating its historical default profile', function (): void {
    [$game, $home, $away] = defaultCfbWriterFixture();
    $calculator = app(CalculateElo::class);
    expect($calculator->execute($game)['skipped'])->toBeFalse()
        ->and(EloRating::query()->pluck('model_version')->unique()->values()->all())->toBe(['cfb-elo-2.0.3']);
    $before = DB::table('cfb_elo_ratings')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
    expect($calculator->execute($game->fresh())['skipped'])->toBeTrue()
        ->and(DB::table('cfb_elo_ratings')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all())->toBe($before)
        ->and($calculator->executionProfile()->modelVersion)->toBe(CalculateElo::MODEL_VERSION)
        ->and((float) $home->fresh()->elo_rating + (float) $away->fresh()->elo_rating)->toBe(3000.0)
        ->and(DB::connection()->transactionLevel())->toBe(0);
});

it('dispatches actual default rebuild build activation history check and calculator follow-through coherently', function (): void {
    [$game, $home, $away] = defaultCfbWriterFixture();
    $service = app(EloRebuildService::class);
    $candidate = $service->build();
    expect(DB::table('cfb_elo_rebuilds')->where('id', $candidate['id'])->value('model_version'))->toBe('cfb-elo-2.0.3')
        ->and(EloRating::query()->count())->toBe(0)->and((float) $home->fresh()->elo_rating)->toBe(1500.0);
    expect($service->activate($candidate['id'])['status'])->toBe('active');
    $service->assertActiveHistoryCurrent();
    $before = DB::table('cfb_elo_ratings')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
    expect(app(CalculateElo::class)->execute($game)['skipped'])->toBeTrue()
        ->and(DB::table('cfb_elo_ratings')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all())->toBe($before)
        ->and(EloRating::query()->count())->toBe(2)
        ->and((float) $home->fresh()->elo_rating + (float) $away->fresh()->elo_rating)->toBe(3000.0)
        ->and(DB::connection()->transactionLevel())->toBe(0);
});

it('refuses explicit old calculator and rebuild entry points after current prospective cutover', function (): void {
    [$game] = defaultCfbWriterFixture();
    $calculator = app(CalculateElo::class)->withExecutionProfile(CfbEloExecutionProfile::source147());
    $service = app(EloRebuildService::class)->withExecutionProfile(CfbEloExecutionProfile::source147());
    $before = defaultWriterRows();
    foreach ([fn () => $calculator->execute($game), fn () => $service->build(),
        fn () => $service->activate(999), fn () => $service->assertActiveHistoryCurrent()] as $operation) {
        expect($operation)->toThrow(EloAdmissionRefused::class, 'cfb_prospective_cutover_cannot_resume_legacy');
    }
    expect(defaultWriterRows())->toBe($before)->and(DB::connection()->transactionLevel())->toBe(0);
});

it('never dispatches the default writers back to legacy after closing the prospective release', function (string $closed): void {
    [$game, , , , , $release] = defaultCfbWriterFixture();
    $manager = app(CalculationReleaseManager::class);
    $closed === 'retired' ? $manager->retire($release) : $manager->invalidate($release, 'Synthetic default sticky control.');
    $before = defaultWriterRows();
    foreach ([fn () => app(CalculateElo::class)->execute($game), fn () => app(EloRebuildService::class)->build(),
        fn () => app(EloRebuildService::class)->activate(999), fn () => app(EloRebuildService::class)->assertActiveHistoryCurrent()] as $operation) {
        expect($operation)->toThrow(EloAdmissionRefused::class);
    }
    expect(defaultWriterRows())->toBe($before)->and(DB::connection()->transactionLevel())->toBe(0);
})->with(['retired', 'invalidated']);

it('rolls back actual legacy Elo and Manager approval when a rating callback starts cutover', function (): void {
    [$unused, , , , , $draft] = defaultCfbWriterFixture(false);
    $home = Team::factory()->create(['division' => 'FBS', 'elo_rating' => 1500]);
    $away = Team::factory()->create(['division' => 'FBS', 'elo_rating' => 1500]);
    foreach ([$home, $away] as $team) {
        TeamSeasonAffiliation::create(['team_id' => $team->id, 'season' => 2026,
            'subdivision' => 'FBS', 'conference' => 'Synthetic', 'source' => 'synthetic_default_callback']);
    }
    $game = Game::factory()->create(['home_team_id' => $home->id, 'away_team_id' => $away->id,
        'season' => 2026, 'week' => 1, 'season_type' => 'regular', 'neutral_site' => false,
        'status' => 'STATUS_SCHEDULED', 'home_score' => 42, 'away_score' => 7]);
    $game = ObservedCfbGameFixture::observe($game, '2026-09-01T12:00:00Z');
    $game->update(['status' => 'STATUS_FINAL']);
    $before = defaultWriterRows();
    $dispatcher = EloRating::getEventDispatcher();
    EloRating::setEventDispatcher(clone $dispatcher);
    $calls = 0;
    EloRating::created(function () use (&$calls, $draft): void {
        if (++$calls === 1) {
            app(CalculationReleaseManager::class)->approve($draft, 'synthetic-callback', 'Actual old writer callback cutover.');
        }
    });
    try {
        expect(fn () => app(CalculateElo::class)->execute($game))->toThrow(EloAdmissionRefused::class);
        expect($calls)->toBeGreaterThan(0)->and(defaultWriterRows())->toBe($before)
            ->and($draft->fresh()->status)->toBe('draft')->and(DB::connection()->transactionLevel())->toBe(0);
    } finally {
        EloRating::setEventDispatcher($dispatcher);
    }
});

it('preserves a foreign transaction when default routing refuses its entry', function (): void {
    [$game, $home] = defaultCfbWriterFixture();
    $connection = DB::connection();
    $connection->beginTransaction();
    try {
        DB::table('cfb_teams')->where('id', $home->id)->update(['elo_rating' => 1501]);
        expect(fn () => app(CalculateElo::class)->execute($game))->toThrow(EloAdmissionRefused::class);
        expect(fn () => app(EloRebuildService::class)->build())->toThrow(EloAdmissionRefused::class);
        expect($connection->transactionLevel())->toBe(1)->and($connection->getPdo()->inTransaction())->toBeTrue()
            ->and((float) $home->fresh()->elo_rating)->toBe(1501.0);
    } finally {
        $connection->rollBack();
    }
    expect((float) $home->fresh()->elo_rating)->toBe(1500.0);
});

function defaultWriterRows(): array
{
    $result = [];
    foreach (['calculation_releases', 'cfb_games', 'cfb_teams', 'cfb_elo_ratings', 'cfb_elo_season_initializations', 'cfb_elo_rebuilds'] as $table) {
        $result[$table] = DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    }

    return $result;
}
