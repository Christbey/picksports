<?php

use App\Actions\NBA\CalculateElo;
use App\Actions\NBA\GenerateCanonicalPrediction;
use App\Actions\NBA\GeneratePrediction;
use App\Application\Predictions\Data\CalculationReleaseData;
use App\Exceptions\EloAdmissionRefused;
use App\Models\CalculationRun;
use App\Models\CanonicalPrediction;
use App\Models\EventInputSnapshot;
use App\Models\NBA\Game;
use App\Models\NBA\Prediction;
use App\Models\NBA\Team;
use App\Models\NBA\TeamMetric;
use App\Models\SportEloWriterGate;
use App\Services\NBA\Predictions\NbaCalculationReleaseRegistrar;
use App\Services\NBA\Predictions\NbaInputSnapshotBuilder;
use App\Services\Sports\Elo\EloActivation;
use App\Services\Sports\Elo\EloAdmissionMode;
use App\Services\Sports\Elo\EloBaselineAdmission;
use App\Services\Sports\Elo\EloSportRegistry;
use App\Services\Sports\Elo\EloSqlClockPolicy;
use App\Services\Sports\Elo\EloSqlClockToken;
use App\Services\Sports\Elo\EloWriterProtocol;
use App\Services\Sports\Elo\EloWriteTargetIdentity;
use App\Services\Sports\SportEventIdentitySynchronizer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\StandaloneEloTestCase;
use Tests\Support\EloClockFixture;

uses(StandaloneEloTestCase::class);

beforeEach(function (): void {
    EloClockFixture::prepare();
    Http::preventStrayRequests();
    config(['elo_integrity.enabled' => false,
        'elo_integrity.enabled_sports' => array_fill_keys(SportEloWriterGate::SPORTS, false),
        'elo_integrity.write_target_fingerprints' => []]);
});

function scopedEloRows(): array
{
    $rows = [];
    foreach (['nba_games', 'nba_teams', 'nba_elo_ratings', 'model_runs', 'sport_elo_entity_heads',
        'sport_elo_season_initializations', 'sport_elo_applications', 'sport_elo_application_effects'] as $table) {
        $records = DB::table($table)->orderBy('id')->limit(101)->get();
        if ($records->count() > 100) {
            throw new RuntimeException('Scoped fixture exceeds its bounded cohort.');
        }
        $rows[$table] = $records->map(fn ($row): array => (array) $row)->all();
    }
    $rows['gates'] = DB::table('sport_elo_writer_gates')->orderBy('sport')->get()->map(fn ($row): array => (array) $row)->all();

    return $rows;
}

function admitScopedNbaFixture(): Game
{
    config(['elo_integrity.enabled_sports.nba' => true]);
    $teams = Team::factory()->count(2)->create(['elo_rating' => 1500]);
    $definition = app(EloSportRegistry::class)->resolve('nba', 'team');
    SportEloWriterGate::whereKey('nba')->update(['mode' => 'admitting', 'protocol_version' => 1,
        'calculation_version' => $definition['version'], 'configuration_hash' => $definition['configuration_hash'],
        'drain_reference' => 'synthetic-scoped-nba-drain', 'drain_verified_at' => now()->subMinute()]);
    $admission = app(EloBaselineAdmission::class);
    $report = $admission->inspect('nba', 2027, 'team', $teams->modelKeys());
    expect($report['apply_available'])->toBeTrue();
    $before = $teams->map(fn ($team) => $team->fresh()->getAttributes())->all();
    $admission->apply('nba', 2027, 'team', $teams->modelKeys(), $report['fingerprint'], 'synthetic-scoped-nba-review');
    expect($teams->map(fn ($team) => $team->fresh()->getAttributes())->all())->toBe($before);
    config(['elo_integrity.write_target_fingerprints.nba' => app(EloWriteTargetIdentity::class)->describe(DB::connection())['fingerprint']]);
    SportEloWriterGate::whereKey('nba')->update(['mode' => 'active']);

    return Game::factory()->create(['home_team_id' => $teams[0]->id, 'away_team_id' => $teams[1]->id,
        'season' => 2027, 'season_type' => 2, 'game_date' => '2026-12-01', 'game_time' => '12:00:00',
        'neutral_site' => false, 'status' => 'STATUS_FINAL', 'home_score' => 100, 'away_score' => 90]);
}

it('keeps pristine sports in legacy mode when all activation flags are off', function (): void {
    foreach (SportEloWriterGate::SPORTS as $sport) {
        expect(app(EloActivation::class)->enabled($sport))->toBeFalse()
            ->and(app(EloAdmissionMode::class)->managed($sport, DB::connection()))->toBeFalse();
    }
    expect(DB::table('sport_elo_season_initializations')->count())->toBe(0);
});

it('scopes activation and writer capability to NBA without enabling other sports', function (): void {
    config(['elo_integrity.enabled_sports.nba' => true]);
    foreach (SportEloWriterGate::SPORTS as $sport) {
        expect(app(EloActivation::class)->enabled($sport))->toBe($sport === 'nba')
            ->and(app(EloAdmissionMode::class)->managed($sport, DB::connection()))->toBe($sport === 'nba');
        if ($sport !== 'nba') {
            expect(fn () => app(EloWriterProtocol::class)->requireCapability($sport))->toThrow(RuntimeException::class);
        }
    }
    app(EloWriterProtocol::class)->requireCapability('nba');
    expect(DB::table('sport_elo_writer_gates')->where('mode', '!=', 'disabled')->count())->toBe(0);
});

it('retains the existing global activation switch without enabling unsupported sports', function (): void {
    config(['elo_integrity.enabled' => true]);
    foreach (SportEloWriterGate::SPORTS as $sport) {
        expect(app(EloActivation::class)->enabled($sport))->toBeTrue()
            ->and(app(EloAdmissionMode::class)->managed($sport, DB::connection()))->toBeTrue();
    }
    expect(app(EloActivation::class)->enabled('cfb'))->toBeFalse()
        ->and(app(EloActivation::class)->enabled('unknown'))->toBeFalse();
});

it('refuses malformed activation flags without interpreting them as enabled', function (mixed $value): void {
    config(['elo_integrity.enabled_sports.nba' => $value]);
    expect(fn () => app(EloActivation::class)->enabled('nba'))->toThrow(RuntimeException::class)
        ->and(app(EloActivation::class)->enabled('nfl'))->toBeFalse();
})->with(['string' => ['true'], 'integer' => [1], 'null' => [null], 'array' => [[]]]);

it('admits and applies the real NBA adapter with only the NBA flag enabled', function (): void {
    $other = App\Models\NFL\Team::factory()->create(['elo_rating' => 1575]);
    $otherBefore = $other->fresh()->getAttributes();
    $otherGates = DB::table('sport_elo_writer_gates')->where('sport', '!=', 'nba')->orderBy('sport')->get()->map(fn ($row) => (array) $row)->all();
    $game = admitScopedNbaFixture();
    expect((new CalculateElo)->execute($game)['skipped'])->toBeFalse()
        ->and(DB::table('sport_elo_applications')->pluck('sport')->all())->toBe(['nba'])
        ->and(DB::table('nba_elo_ratings')->count())->toBe(2)
        ->and($other->fresh()->getAttributes())->toBe($otherBefore)
        ->and(DB::table('sport_elo_writer_gates')->where('sport', '!=', 'nba')->orderBy('sport')->get()->map(fn ($row) => (array) $row)->all())->toBe($otherGates);
});

it('cannot fall back to legacy after disabling a durably admitted NBA scope', function (): void {
    $game = admitScopedNbaFixture();
    config(['elo_integrity.enabled_sports.nba' => false]);
    $before = scopedEloRows();
    expect(fn () => (new CalculateElo)->execute($game))->toThrow(EloAdmissionRefused::class, 'durable_elo_admission_disabled');
    expect(scopedEloRows())->toBe($before)
        ->and(DB::connection()->transactionLevel())->toBe(0)
        ->and(DB::connection()->getPdo()->inTransaction())->toBeFalse();
});

it('still refuses a missing mismatching or malformed target pin under scoped activation', function (mixed $pin): void {
    $game = admitScopedNbaFixture();
    config(['elo_integrity.write_target_fingerprints.nba' => $pin]);
    $before = scopedEloRows();
    expect(fn () => (new CalculateElo)->execute($game))->toThrow(RuntimeException::class);
    expect(scopedEloRows())->toBe($before)
        ->and(DB::connection()->transactionLevel())->toBe(0)
        ->and(DB::connection()->getPdo()->inTransaction())->toBeFalse();
})->with(['unset' => [null], 'empty' => [''], 'wrong target' => [str_repeat('0', 64)], 'uppercase' => [str_repeat('A', 64)],
    'wrong length' => [str_repeat('a', 63)], 'nonstring' => [false]]);

it('does not admit another sport merely because the NBA scope is enabled', function (): void {
    config(['elo_integrity.enabled_sports.nba' => true]);
    $team = App\Models\NFL\Team::factory()->create(['elo_rating' => 1500]);
    $teamBefore = $team->fresh()->getAttributes();
    $definition = app(EloSportRegistry::class)->resolve('nfl', 'team');
    SportEloWriterGate::whereKey('nfl')->update(['mode' => 'admitting', 'protocol_version' => 1,
        'calculation_version' => $definition['version'], 'configuration_hash' => $definition['configuration_hash'],
        'drain_reference' => 'synthetic-nonenabled-nfl-drain', 'drain_verified_at' => now()->subMinute()]);
    $admission = app(EloBaselineAdmission::class);
    $report = $admission->inspect('nfl', 2027, 'team', [$team->id]);
    expect($report['apply_available'])->toBeFalse();
    $before = scopedEloRows();
    expect(fn () => $admission->apply('nfl', 2027, 'team', [$team->id], $report['fingerprint'], 'synthetic-not-authorized'))
        ->toThrow(RuntimeException::class);
    expect(scopedEloRows())->toBe($before)->and($team->fresh()->getAttributes())->toBe($teamBefore);
});

function scopedNbaFullModelCaptureFixture(): array
{
    $game = admitScopedNbaFixture();
    $game->forceFill([
        'status' => 'STATUS_SCHEDULED', 'game_date' => now()->addDays(2)->utc()->toDateString(),
        'game_time' => '18:00:00', 'home_score' => null, 'away_score' => null,
    ])->save();
    foreach ([$game->home_team_id, $game->away_team_id] as $teamId) {
        TeamMetric::query()->create([
            'team_id' => $teamId, 'season' => 2027, 'season_type' => 2,
            'wins' => 28, 'losses' => 12, 'offensive_efficiency' => 115,
            'defensive_efficiency' => 110, 'net_rating' => 5, 'tempo' => 100,
            'strength_of_schedule' => 0, 'recent_form_rating' => 0,
            'injury_adjusted_team_rating' => 1500, 'injury_total_adjustment' => 0,
            'rest_travel_fatigue' => 0, 'calculation_date' => now()->toDateString(),
        ]);
    }
    $event = app(SportEventIdentitySynchronizer::class)->sync('nba', $game->fresh());
    config(['prediction_lifecycle.canonical_pipeline.nba' => true, 'prediction_lifecycle.canonical_reads.nba' => true]);
    $release = app(NbaCalculationReleaseRegistrar::class)->register(
        '1.1.1', effectiveAt: now()->subMinute()->toImmutable(),
    );

    return [$game->fresh(), $event->fresh(), $release];
}

it('preserves managed NBA clock admission through the actual full-model capture transport', function (): void {
    [$game, $event, $release] = scopedNbaFullModelCaptureFixture();
    $input = app(NbaInputSnapshotBuilder::class)->build(
        $event, CalculationReleaseData::fromModel($release),
    );

    expect($input->sqlClockToken)->toBeInstanceOf(EloSqlClockToken::class)
        ->and(data_get($input->metadata, 'elo_input_admission.sport'))->toBe('nba')
        ->and(data_get($input->metadata, 'elo_sql_clock_policy.version'))->toBe('managed-source-sql-clock-v1')
        ->and(EventInputSnapshot::count())->toBe(0)
        ->and(CalculationRun::count())->toBe(0);
    app(EloSqlClockPolicy::class)->assertUnchanged($input->sqlClockToken, DB::connection());

    $prediction = app(GenerateCanonicalPrediction::class)->execute($game, publish: false);
    expect($prediction->sport)->toBe('nba')
        ->and($prediction->calculationRun->status)->toBe('succeeded')
        ->and(data_get($prediction->calculationRun->inputSnapshot->metadata, 'elo_input_admission.sport'))->toBe('nba')
        ->and(Prediction::count())->toBe(0);
});

it('still refuses a changed SQL read owner after real managed NBA full-model preview before snapshot persistence', function (): void {
    [$game] = scopedNbaFullModelCaptureFixture();
    $connection = DB::connection();
    $originalRead = $connection->getRawReadPdo();
    $foreignRead = new PDO('sqlite::memory:');
    $realPreview = new GeneratePrediction;
    $preview = Mockery::mock(GeneratePrediction::class)->makePartial();
    $preview->shouldReceive('preview')->once()->andReturnUsing(function ($game) use ($connection, $foreignRead, $realPreview): array {
        $result = $realPreview->preview($game);
        expect($result)->toBeArray();
        $connection->setReadPdo($foreignRead);

        return $result;
    });
    app()->instance(GeneratePrediction::class, $preview);

    try {
        expect(fn () => app(GenerateCanonicalPrediction::class)->execute($game, publish: false))
            ->toThrow(EloAdmissionRefused::class, 'sql_clock_connection_changed_requires_fresh_admission');
    } finally {
        $connection->setReadPdo($originalRead);
    }
    expect(EventInputSnapshot::count())->toBe(0)
        ->and(CalculationRun::count())->toBe(0)
        ->and(CanonicalPrediction::count())->toBe(0)
        ->and(Prediction::count())->toBe(0);
});
