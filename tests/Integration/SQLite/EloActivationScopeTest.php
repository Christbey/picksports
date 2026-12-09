<?php

use App\Actions\NBA\CalculateElo;
use App\Actions\NBA\GenerateCanonicalPrediction;
use App\Actions\NBA\GeneratePrediction;
use App\Application\Predictions\Data\CalculationReleaseData;
use App\Application\Predictions\Data\EventInputSnapshotData;
use App\Exceptions\EloAdmissionRefused;
use App\Exceptions\Predictions\PredictionLifecycleException;
use App\Models\CalculationRun;
use App\Models\CalculationRunAttempt;
use App\Models\CanonicalPrediction;
use App\Models\EventInputSnapshot;
use App\Models\NBA\Game;
use App\Models\NBA\Prediction;
use App\Models\NBA\Team;
use App\Models\NBA\TeamMetric;
use App\Models\SportEloWriterGate;
use App\Models\SportEvent;
use App\Services\CBB\Predictions\CbbFullModelReleaseDefinition;
use App\Services\MLB\Predictions\MlbFullModelReleaseDefinition;
use App\Services\NBA\Predictions\NbaCalculationReleaseRegistrar;
use App\Services\NBA\Predictions\NbaCalculator;
use App\Services\NBA\Predictions\NbaFullModelReleaseDefinition;
use App\Services\NBA\Predictions\NbaInputSnapshotBuilder;
use App\Services\NFL\Predictions\NflFullModelReleaseDefinition;
use App\Services\Predictions\Basketball\EstablishedBasketballSnapshotClock;
use App\Services\Predictions\CanonicalPayloadHasher;
use App\Services\Predictions\EstablishedModelTransport;
use App\Services\Sports\Elo\EloActivation;
use App\Services\Sports\Elo\EloAdmissionMode;
use App\Services\Sports\Elo\EloBaselineAdmission;
use App\Services\Sports\Elo\EloSportRegistry;
use App\Services\Sports\Elo\EloSqlClockPolicy;
use App\Services\Sports\Elo\EloSqlClockToken;
use App\Services\Sports\Elo\EloWriterProtocol;
use App\Services\Sports\Elo\EloWriteTargetIdentity;
use App\Services\Sports\SportEventIdentitySynchronizer;
use App\Services\WCBB\Predictions\WcbbFullModelReleaseDefinition;
use App\Services\WNBA\Predictions\WnbaFullModelReleaseDefinition;
use Carbon\CarbonImmutable;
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

it('round trips the actual unfrozen managed NBA full-model hash without losing source clock precision', function (): void {
    Carbon\Carbon::setTestNow();
    CarbonImmutable::setTestNow();
    [$game] = scopedNbaFullModelCaptureFixture();
    $builder = new class extends NbaInputSnapshotBuilder
    {
        public ?EventInputSnapshotData $original = null;

        public function build(SportEvent $event, CalculationReleaseData $release): EventInputSnapshotData
        {
            return $this->original = parent::build($event, $release);
        }
    };
    app()->instance(NbaInputSnapshotBuilder::class, $builder);
    $prediction = app(GenerateCanonicalPrediction::class)->execute($game, publish: false);
    $snapshot = $prediction->calculationRun->inputSnapshot->fresh();
    $original = $builder->original;
    expect($original)->not->toBeNull()
        ->and($original->latestSourceAvailableAt->format('u'))->not->toBe('000000')
        ->and($snapshot->latest_source_available_at->format('u'))->toBe('000000');
    $evidence = data_get($snapshot->metadata, 'elo_input_admission');
    unset($evidence['admitted_at_utc']);
    $reconstructed = app(CanonicalPayloadHasher::class)->hash([
        'schema_version' => $snapshot->schema_version, 'phase' => $snapshot->phase,
        'inputs' => $snapshot->inlineInputs(), 'source_timestamps' => $snapshot->source_timestamps,
        'cutoff_at' => $snapshot->cutoff_at, 'latest_source_available_at' => $snapshot->latest_source_available_at,
        'managed_input_provenance' => ['version' => 'managed-snapshot-provenance-v1',
            'elo_input_admission' => $evidence, 'sql_clock_policy' => EloSqlClockPolicy::policy()],
    ]);
    $originalClockHash = app(CanonicalPayloadHasher::class)->hash([
        'schema_version' => $snapshot->schema_version, 'phase' => $snapshot->phase,
        'inputs' => $snapshot->inlineInputs(), 'source_timestamps' => $snapshot->source_timestamps,
        'cutoff_at' => $original->cutoffAt, 'latest_source_available_at' => $original->latestSourceAvailableAt,
        'managed_input_provenance' => ['version' => 'managed-snapshot-provenance-v1',
            'elo_input_admission' => $evidence, 'sql_clock_policy' => EloSqlClockPolicy::policy()],
    ]);
    expect($originalClockHash)->toBe($snapshot->content_hash);
    // The second carriers alone still cannot reconstruct the original instant.
    expect($reconstructed)->not->toBe($snapshot->content_hash);
    $restored = app(EstablishedBasketballSnapshotClock::class)->restore($snapshot);
    foreach (['capturedAt', 'cutoffAt', 'latestSourceAvailableAt'] as $field) {
        expect($restored->$field->utc()->format('Y-m-d\TH:i:s.u\Z'))
            ->toBe($original->$field->utc()->format('Y-m-d\TH:i:s.u\Z'));
    }
    expect($restored->inputs)->toBe($snapshot->inlineInputs())
        ->and(establishedBasketballJsonOrder($restored->sourceTimestamps))->toBe(establishedBasketballJsonOrder($original->sourceTimestamps))
        ->and(establishedBasketballJsonOrder($restored->metadata))->toBe(establishedBasketballJsonOrder($original->metadata))
        ->and($restored->sqlClockToken)->toBeNull()
        ->and($original->sqlClockToken)->toBeInstanceOf(EloSqlClockToken::class)
        ->and($snapshot->fresh()->content_hash)->toBe($originalClockHash);
});

/** Native JSON object key order is immaterial; scalar types and list order remain exact. */
function establishedBasketballJsonOrder(mixed $value): mixed
{
    if (! is_array($value)) {
        return $value;
    }
    foreach ($value as $key => $item) {
        $value[$key] = establishedBasketballJsonOrder($item);
    }
    if (! array_is_list($value)) {
        ksort($value, SORT_STRING);
    }

    return $value;
}

/** Synthetic transport evidence only; full managed NBA admission is exercised separately above. */
function establishedBasketballClockTransport(string $sport, bool $managed = true): EventInputSnapshotData
{
    $definition = match ($sport) {
        'nba' => NbaFullModelReleaseDefinition::class,
        'cbb' => CbbFullModelReleaseDefinition::class,
        'wcbb' => WcbbFullModelReleaseDefinition::class,
    };
    $captured = CarbonImmutable::now('UTC')->subSecond();
    $cutoff = $captured->addDays(2)->setMicrosecond(246813);
    $evidence = ['policy' => 'guarded-team-input-closure-v2-utc-source', 'sport' => $sport,
        'game_id' => 7, 'calculation_version' => 'synthetic-reviewed-version',
        'configuration_hash' => str_repeat('b', 64), 'target_fingerprint' => str_repeat('c', 64),
        'dependency_plan_hash' => str_repeat('d', 64),
        'admitted_at_utc' => $captured->subMillisecond()->format('Y-m-d\TH:i:s.u\Z'),
        'cutoff_at_utc' => $cutoff->format('Y-m-d\TH:i:s.u\Z'),
        'heads' => [1 => ['rating' => '1500.0000'], 2 => ['rating' => '1490.0000']]];
    $metadata = $managed ? ['elo_input_admission' => $evidence, 'elo_sql_clock_policy' => EloSqlClockPolicy::policy()] : [];
    $input = new EventInputSnapshotData($definition::INPUT_SCHEMA_VERSION,
        ['event' => ['game_id' => 7], 'home' => ['team_id' => 1, 'elo' => 1500], 'away' => ['team_id' => 2, 'elo' => 1490]],
        $captured, $cutoff, $captured->subSecond(), ['metric' => $captured->subSecond()->toISOString()], 'verified',
        metadata: $metadata, sqlClockToken: $managed ? app(EloSqlClockPolicy::class)->capture(DB::connection()) : null);
    $keys = $definition::configurationKeys();
    $frozen = collect($keys)->mapWithKeys(fn (string $key): array => [$key => config($key)])->all();
    $release = new CalculationReleaseData('synthetic-clock-release', $sport, 'pregame', 'synthetic-calculator', 'rules',
        '1.1.1', str_repeat('a', 40), str_repeat('b', 64), $definition::INPUT_SCHEMA_VERSION,
        ['forecast' => ['source' => $definition::FORECAST_SOURCE, 'configuration' => $frozen]]);

    return app(EstablishedModelTransport::class)->capture($input, $release, $sport,
        $definition::INPUT_SCHEMA_VERSION, $definition::FORECAST_SOURCE, $keys,
        fn (): array => ['model_version' => 'synthetic-clock-preview', 'predicted_spread' => 2.5,
            'predicted_total' => 142.5, 'win_probability' => 0.625, 'confidence_score' => 60]);
}

function establishedBasketballClockHash(EventInputSnapshotData $data): string
{
    $admission = $data->metadata['elo_input_admission'];
    unset($admission['admitted_at_utc']);

    return app(CanonicalPayloadHasher::class)->hash([
        'schema_version' => $data->schemaVersion, 'phase' => 'pregame', 'inputs' => $data->inputs,
        'source_timestamps' => $data->sourceTimestamps, 'cutoff_at' => $data->cutoffAt,
        'latest_source_available_at' => $data->latestSourceAvailableAt,
        'managed_input_provenance' => ['version' => 'managed-snapshot-provenance-v1',
            'elo_input_admission' => $admission, 'sql_clock_policy' => EloSqlClockPolicy::policy()],
    ]);
}

function storedEstablishedBasketballClock(string $sport): array
{
    $data = establishedBasketballClockTransport($sport);
    $event = SportEvent::factory()->create(['sport' => $sport]);
    $stored = EventInputSnapshot::factory()->create(['sport_event_id' => $event->id, 'sport' => $sport,
        'phase' => 'pregame', 'schema_version' => $data->schemaVersion, 'inputs' => $data->inputs,
        'source_timestamps' => $data->sourceTimestamps, 'metadata' => $data->metadata,
        'content_hash' => establishedBasketballClockHash($data), 'captured_at' => $data->capturedAt,
        'cutoff_at' => $data->cutoffAt, 'latest_source_available_at' => $data->latestSourceAvailableAt,
        'pregame_safety_status' => 'verified', 'object_uri' => null])->fresh();

    return [$data, $stored];
}

it('preserves original established basketball transport instants through native storage in each application zone', function (string $sport, string $zone): void {
    config(['app.timezone' => $zone]);
    [$original, $stored] = storedEstablishedBasketballClock($sport);
    $before = $stored->getAttributes();
    $restored = app(EstablishedBasketballSnapshotClock::class)->restore($stored);
    expect($original->latestSourceAvailableAt->format('u'))->not->toBe('000000')
        ->and($original->cutoffAt->format('u'))->toBe('246813')
        ->and(establishedBasketballClockHash($restored))->toBe($stored->content_hash);
    foreach (['capturedAt', 'cutoffAt', 'latestSourceAvailableAt'] as $field) {
        expect($restored->$field->utc()->format('Y-m-d\TH:i:s.u\Z'))
            ->toBe($original->$field->utc()->format('Y-m-d\TH:i:s.u\Z'));
    }
    expect($stored->fresh()->getAttributes())->toBe($before)
        ->and(establishedBasketballJsonOrder($restored->inputs))->toBe(establishedBasketballJsonOrder($original->inputs))
        ->and(establishedBasketballJsonOrder($restored->metadata))->toBe(establishedBasketballJsonOrder($original->metadata))
        ->and($restored->sqlClockToken)->toBeNull();
    app(EloSqlClockPolicy::class)->assertUnchanged($original->sqlClockToken, DB::connection());
})->with([['nba', 'UTC'], ['nba', 'America/Chicago'], ['cbb', 'UTC'], ['cbb', 'America/Chicago'], ['wcbb', 'UTC'], ['wcbb', 'America/Chicago']]);

it('refuses missing or altered established basketball frozen facts without changing the original row', function (string $sport, string $change): void {
    [$original, $stored] = storedEstablishedBasketballClock($sport);
    $before = $stored->getAttributes();
    $corrupt = clone $stored;
    $inputs = $stored->inlineInputs();
    $metadata = $stored->metadata;
    if ($change === 'historical_missing_clock') {
        unset($inputs['established_basketball_snapshot_clock']);
        $corrupt->forceFill(['inputs' => $inputs]);
    } elseif ($change === 'fractional_fact') {
        $inputs['established_basketball_snapshot_clock']['captured_at_utc'] = $original->capturedAt->utc()->addMicrosecond()->format('Y-m-d\TH:i:s.u\Z');
        $corrupt->forceFill(['inputs' => $inputs]);
    } elseif ($change === 'admission') {
        $metadata['elo_input_admission']['admitted_at_utc'] = CarbonImmutable::parse($metadata['elo_input_admission']['admitted_at_utc'])->subMicrosecond()->format('Y-m-d\TH:i:s.u\Z');
        $corrupt->forceFill(['metadata' => $metadata]);
    } else {
        $corrupt->setRawAttributes([...$corrupt->getAttributes(), 'latest_source_available_at' => '2000-01-01 00:00:00'], true);
    }
    expect(fn () => app(EstablishedBasketballSnapshotClock::class)->restore($corrupt))
        ->toThrow(PredictionLifecycleException::class);
    expect($stored->fresh()->getAttributes())->toBe($before)
        ->and(DB::connection()->transactionLevel())->toBe(0);
})->with(['nba', 'cbb', 'wcbb'])->with(['historical_missing_clock', 'fractional_fact', 'admission', 'sql_wall']);

it('keeps unmanaged established basketball captures on their existing representation', function (string $sport): void {
    $data = establishedBasketballClockTransport($sport, managed: false);
    expect(array_key_exists('established_basketball_snapshot_clock', $data->inputs))->toBeFalse()
        ->and($data->sqlClockToken)->toBeNull();
})->with(['nba', 'cbb', 'wcbb']);

it('rolls back real managed NBA persistence corruption before claiming a run or invoking the calculator', function (): void {
    [$game] = scopedNbaFullModelCaptureFixture();
    $before = scopedEloRows();
    $originalDispatcher = EventInputSnapshot::getEventDispatcher();
    EventInputSnapshot::setEventDispatcher(clone $originalDispatcher);
    EventInputSnapshot::created(function (EventInputSnapshot $snapshot): void {
        $inputs = $snapshot->inlineInputs();
        $inputs['established_model']['outputs']['predicted_total'] += 1;
        DB::table('event_input_snapshots')->where('id', $snapshot->id)->update(['inputs' => json_encode($inputs, JSON_THROW_ON_ERROR)]);
    });
    $calculator = Mockery::mock(NbaCalculator::class);
    $calculator->shouldNotReceive('calculate');
    app()->instance(NbaCalculator::class, $calculator);
    try {
        expect(fn () => app(GenerateCanonicalPrediction::class)->execute($game, publish: false))
            ->toThrow(PredictionLifecycleException::class, 'content hash differs');
    } finally {
        EventInputSnapshot::setEventDispatcher($originalDispatcher);
    }
    expect(EventInputSnapshot::count())->toBe(0)
        ->and(CalculationRun::count())->toBe(0)
        ->and(CanonicalPrediction::count())->toBe(0)
        ->and(scopedEloRows())->toBe($before);
});

it('does not impose the established basketball clock contract on other full-model transports', function (string $definition, string $sport): void {
    $base = establishedBasketballClockTransport('nba', managed: false);
    $token = app(EloSqlClockPolicy::class)->capture(DB::connection());
    $input = new EventInputSnapshotData($definition::INPUT_SCHEMA_VERSION,
        $base->inputs, $base->capturedAt, $base->cutoffAt, $base->latestSourceAvailableAt, $base->sourceTimestamps,
        $base->pregameSafetyStatus, metadata: $base->metadata, sqlClockToken: $token);
    $keys = $definition::configurationKeys();
    $frozen = collect($keys)->mapWithKeys(fn (string $key): array => [$key => config($key)])->all();
    $release = new CalculationReleaseData('synthetic-other-sport-release', $sport, 'pregame', 'synthetic-calculator', 'rules',
        '1.1.0', str_repeat('a', 40), str_repeat('b', 64), $definition::INPUT_SCHEMA_VERSION,
        ['forecast' => ['source' => $definition::FORECAST_SOURCE, 'configuration' => $frozen]]);
    $captured = app(EstablishedModelTransport::class)->capture($input, $release, $sport,
        $definition::INPUT_SCHEMA_VERSION, $definition::FORECAST_SOURCE, $keys,
        fn (): array => ['model_version' => 'synthetic-other-preview', 'predicted_spread' => 2.5,
            'predicted_total' => 142.5, 'win_probability' => 0.625]);
    expect(array_key_exists('established_basketball_snapshot_clock', $captured->inputs))->toBeFalse()
        ->and($captured->sqlClockToken)->toBe($token)
        ->and(data_get($captured->inputs, 'established_model.version'))->toBe($definition::FORECAST_SOURCE);
})->with([
    [MlbFullModelReleaseDefinition::class, 'mlb'],
    [WnbaFullModelReleaseDefinition::class, 'wnba'],
]);

it('leaves the independent NFL capture and clock contract outside established basketball', function (): void {
    $base = establishedBasketballClockTransport('nba', managed: false);
    $input = new EventInputSnapshotData(NflFullModelReleaseDefinition::INPUT_SCHEMA_VERSION,
        ['established_model' => ['version' => NflFullModelReleaseDefinition::FORECAST_SOURCE]],
        $base->capturedAt, $base->cutoffAt, $base->latestSourceAvailableAt,
        sqlClockToken: app(EloSqlClockPolicy::class)->capture(DB::connection()));
    expect(EstablishedBasketballSnapshotClock::applies($input, 'nfl'))->toBeFalse();
});

it('refuses an entire stripped clock envelope from the actual managed NBA producer before claiming any run', function (): void {
    [$game] = scopedNbaFullModelCaptureFixture();
    $before = scopedEloRows();
    $builder = new class extends NbaInputSnapshotBuilder
    {
        public function build(SportEvent $event, CalculationReleaseData $release): EventInputSnapshotData
        {
            $data = parent::build($event, $release);
            $inputs = $data->inputs;
            unset($inputs['established_basketball_snapshot_clock']);

            return new EventInputSnapshotData($data->schemaVersion, $inputs, $data->capturedAt,
                $data->cutoffAt, $data->latestSourceAvailableAt, $data->sourceTimestamps,
                $data->pregameSafetyStatus, $data->objectUri, $data->metadata, $data->sqlClockToken);
        }
    };
    app()->instance(NbaInputSnapshotBuilder::class, $builder);
    expect(fn () => app(GenerateCanonicalPrediction::class)->execute($game, publish: false))
        ->toThrow(PredictionLifecycleException::class, 'requires its original UTC6 clock envelope');
    expect(EventInputSnapshot::count())->toBe(0)
        ->and(CalculationRun::count())->toBe(0)
        ->and(CalculationRunAttempt::count())->toBe(0)
        ->and(CanonicalPrediction::count())->toBe(0)
        ->and(scopedEloRows())->toBe($before);
});

it('preserves a genuinely pre-envelope fractional snapshot while refusing to infer its lost clock', function (string $sport): void {
    [$captured, $current] = storedEstablishedBasketballClock($sport);
    $inputs = $captured->inputs;
    unset($inputs['established_basketball_snapshot_clock']);
    // Synthetic old-producer fixture built from known original facts, not recovered production clocks.
    $oldData = new EventInputSnapshotData($captured->schemaVersion, $inputs, $captured->capturedAt,
        $captured->cutoffAt, $captured->latestSourceAvailableAt, $captured->sourceTimestamps,
        $captured->pregameSafetyStatus, $captured->objectUri, $captured->metadata, $captured->sqlClockToken);
    $legacy = EventInputSnapshot::factory()->create(['sport_event_id' => $current->sport_event_id, 'sport' => $sport,
        'phase' => 'pregame', 'schema_version' => $oldData->schemaVersion, 'inputs' => $inputs,
        'source_timestamps' => $oldData->sourceTimestamps, 'metadata' => $oldData->metadata,
        'content_hash' => establishedBasketballClockHash($oldData), 'captured_at' => $oldData->capturedAt,
        'cutoff_at' => $oldData->cutoffAt, 'latest_source_available_at' => $oldData->latestSourceAvailableAt,
        'pregame_safety_status' => 'verified', 'object_uri' => null])->fresh();
    $before = $legacy->getAttributes();
    expect($oldData->latestSourceAvailableAt->format('u'))->not->toBe('000000')
        ->and($legacy->latest_source_available_at->format('u'))->toBe('000000');
    expect(fn () => app(EstablishedBasketballSnapshotClock::class)->restore($legacy))
        ->toThrow(PredictionLifecycleException::class, 'requires its original UTC6 clock envelope');
    expect($legacy->fresh()->getAttributes())->toBe($before)
        ->and(EventInputSnapshot::count())->toBe(2);
})->with(['nba', 'cbb', 'wcbb']);

it('compares native JSON object order without coercing scalar types or reordering lists', function (): void {
    expect(establishedBasketballJsonOrder(['z' => ['b' => false, 'a' => null], 'a' => [1, '1']]))
        ->toBe(establishedBasketballJsonOrder(['a' => [1, '1'], 'z' => ['a' => null, 'b' => false]]));
    foreach ([[1, '1'], [1, 1.0], [false, 0], [null, 0], [[1, 2], [2, 1]]] as [$left, $right]) {
        expect(establishedBasketballJsonOrder(['value' => $left]))
            ->not->toBe(establishedBasketballJsonOrder(['value' => $right]));
    }
    expect(bin2hex(pack('E', establishedBasketballJsonOrder(['zero' => -0.0])['zero'])))
        ->toBe(bin2hex(pack('E', -0.0)));
});
