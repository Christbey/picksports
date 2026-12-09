<?php

use App\Actions\NFL\GeneratePredictionFromHistoricalElo;
use App\Application\Predictions\Data\CalculationReleaseData;
use App\Application\Predictions\Data\EventInputSnapshotData;
use App\Exceptions\Predictions\PredictionLifecycleException;
use App\Models\CalculationRelease;
use App\Models\CalculationRun;
use App\Models\CanonicalPrediction;
use App\Models\EventInputSnapshot;
use App\Models\NFL\Game;
use App\Models\NFL\Team;
use App\Models\SportEvent;
use App\Services\NFL\NflTrueEpaReadinessService;
use App\Services\NFL\Predictions\NflCalculationReleaseDefinition;
use App\Services\NFL\Predictions\NflFrozenInputSnapshot;
use App\Services\NFL\Predictions\NflInputSnapshotBuilder;
use App\Services\NFL\Predictions\NflPersistedInputIntegrity;
use App\Services\NFL\Predictions\NflPregameMarketSnapshot;
use App\Services\NFL\Predictions\NflRecommendationInputBuilder;
use App\Services\NFL\Predictions\NflSnapshotJsonStorage;
use App\Services\Predictions\CanonicalPayloadHasher;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Tests\StandaloneEloTestCase;

uses(StandaloneEloTestCase::class);

it('identifies the real baseline builder training observation precision path', function (bool $training, bool $fractional) {
    config(['app.timezone' => 'America/Chicago']);
    $this->travelTo('2026-12-06T18:20:16.123456-06:00');
    $event = SportEvent::factory()->create(['sport' => 'nfl', 'starts_at' => now()->addDay()]);
    $game = Game::factory()->create(['sport_event_id' => $event->id, 'home_team_id' => Team::factory(),
        'away_team_id' => Team::factory(), 'season' => 2026, 'season_type' => 2, 'status' => 'STATUS_SCHEDULED',
        'game_date' => now()->addDay()->toDateString(), 'game_time' => now()->addDay()->format('H:i:s'), 'odds_data' => []]);
    foreach ([$event, $game, $game->homeTeam, $game->awayTeam] as $source) {
        $source->getConnection()->table($source->getTable())->where('id', $source->id)->update(['updated_at' => '2026-12-06 17:20:16']);
    }
    $event->refresh();
    $release = CalculationRelease::factory()->create(['sport' => 'nfl', 'input_schema_version' => NflCalculationReleaseDefinition::INPUT_SCHEMA_VERSION]);
    // Dependency payload matches NflTabularInputCapture::observe's original UTC6 contract.
    // All source selection, timestamp aggregation, and final DTO creation remain real.
    $context = ['version' => NflRecommendationInputBuilder::VERSION, 'outputs' => ['win_probability' => 0.6],
        'model_metadata' => ['true_epa' => ['applied' => false]],
        ...($training ? ['training_capture' => ['status' => 'captured', 'observed_at_utc' => now()->utc()->setMicrosecond($fractional ? 123456 : 0)->format('Y-m-d\TH:i:s.u\Z')]] : [])];
    $this->mock(NflRecommendationInputBuilder::class, fn ($m) => $m->shouldReceive('capture')->once()->andReturn($context));
    $this->mock(NflPregameMarketSnapshot::class, fn ($m) => $m->shouldReceive('capture')->once()->andReturn([
        'available' => true, 'captured_at' => now()->subMinute()->toIso8601String(), 'quotes' => [],
    ]));
    $dto = app(NflInputSnapshotBuilder::class)->build($event, CalculationReleaseData::fromModel($release));
    $hash = app(CanonicalPayloadHasher::class);
    $decoded = json_decode(json_encode($dto->inputs, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
    expect($hash->hash($dto->inputs))->toBe($hash->hash($decoded))
        ->and($dto->latestSourceAvailableAt->microsecond)->toBe($training && $fractional ? 123456 : 0)
        ->and(isset($dto->inputs['nfl_snapshot_clock']))->toBe($training);
    if ($training) {
        expect($dto->inputs['nfl_snapshot_clock']['latest_source_available_at_utc'])->toBe($fractional ? '2026-12-07T00:20:16.123456Z' : '2026-12-07T00:20:16.000000Z');
    }
    $sql = $dto->latestSourceAvailableAt->format('Y-m-d H:i:s');
    expect($hash->hash($dto->latestSourceAvailableAt) === $hash->hash(CarbonImmutable::parse($sql, config('app.timezone'))))->toBe(! ($training && $fractional));
})->with(['ordinary' => [false, false], 'whole UTC training clock' => [true, false], 'fractional UTC training clock' => [true, true]]);

it('normalizes the actual two calibration doubles before a real builder snapshot hash while preserving old evidence', function (string $clock) {
    config(['app.timezone' => 'America/Chicago', 'app.code_version' => str_repeat('a', 40)]);
    $this->travelTo('2026-12-08T16:20:40-06:00');
    $event = SportEvent::factory()->create(['sport' => 'nfl', 'starts_at' => now()->addDays(5)->setTime(19, 20)]);
    $game = Game::factory()->create(['sport_event_id' => $event->id, 'home_team_id' => Team::factory(), 'away_team_id' => Team::factory(),
        'season' => 2026, 'season_type' => 2, 'status' => 'STATUS_SCHEDULED', 'game_date' => $event->starts_at->toDateString(), 'game_time' => '19:20:00', 'odds_data' => []]);
    foreach ([$event, $game, $game->homeTeam, $game->awayTeam] as $source) {
        $source->getConnection()->table($source->getTable())->where('id', $source->id)->update(['updated_at' => '2026-12-08 14:10:20']);
    }
    $event->refresh();
    $release = CalculationRelease::factory()->create(['sport' => 'nfl', 'input_schema_version' => NflCalculationReleaseDefinition::INPUT_SCHEMA_VERSION]);
    // Exact IEEE754 patterns from the bounded real1912 component diagnostic; no forecast body/provider replay.
    $point = ['predicted_spread' => unpack('E', hex2bin('c0286a9cd1f12a8b'))[1],
        'predicted_total' => unpack('E', hex2bin('40473b851eb851eb'))[1]];
    $context = ['version' => NflRecommendationInputBuilder::VERSION, 'outputs' => ['win_probability' => 0.6, 'calibration_inputs' => ['point' => $point]],
        'configuration' => ['minimum_spread_edge' => 2.0], 'configuration_hash' => app(CanonicalPayloadHasher::class)->hash(['minimum_spread_edge' => 2.0]),
        ...($clock === 'ordinary' ? [] : ['training_capture' => ['status' => 'captured', 'observed_at_utc' => $clock === 'fractional' ? '2026-12-08T22:20:39.123456Z' : '2026-12-08T22:20:39.000000Z']])];
    $this->mock(NflRecommendationInputBuilder::class, fn ($m) => $m->shouldReceive('capture')->once()->andReturn($context));
    $this->mock(NflPregameMarketSnapshot::class, fn ($m) => $m->shouldReceive('capture')->once()->andReturn([
        'available' => true, 'captured_at' => '2026-12-08T14:10:20-06:00', 'quotes' => []]));
    $dto = app(NflInputSnapshotBuilder::class)->build($event, CalculationReleaseData::fromModel($release));
    $hasher = app(CanonicalPayloadHasher::class);
    $payload = fn (array $inputs) => ['schema_version' => $dto->schemaVersion, 'phase' => 'pregame', 'inputs' => $inputs,
        'source_timestamps' => $dto->sourceTimestamps, 'cutoff_at' => $dto->cutoffAt, 'latest_source_available_at' => $dto->latestSourceAvailableAt];
    $original = $dto->inputs;
    $original['recommendation_context']['outputs']['calibration_inputs']['point'] = $point;
    $legacy = EventInputSnapshot::create(['sport_event_id' => $event->id, 'sport' => 'nfl', 'phase' => 'pregame',
        'schema_version' => $dto->schemaVersion, 'inputs' => $original, 'source_timestamps' => $dto->sourceTimestamps,
        'captured_at' => $dto->capturedAt, 'cutoff_at' => $dto->cutoffAt, 'latest_source_available_at' => $dto->latestSourceAvailableAt,
        'content_hash' => $hasher->hash($payload($original)), 'pregame_safety_status' => 'verified', 'metadata' => []]);
    $legacy->refresh();
    $legacyRow = $legacy->getRawOriginal();
    $mysql = $event->getConnection()->getDriverName() === 'mysql';
    if ($mysql) {
        expect(fn () => app(NflPersistedInputIntegrity::class)->assert($legacy))
            ->toThrow($clock === 'ordinary' ? PredictionLifecycleException::class : RuntimeException::class);
        expect($dto->metadata['nfl_json_storage']['original_canonical_inputs_sha256'])
            ->not->toBe($dto->metadata['nfl_json_storage']['normalized_inputs_sha256']);
    } else {
        app(NflPersistedInputIntegrity::class)->assert($legacy);
    }
    $new = $mysql ? EventInputSnapshot::create(['sport_event_id' => $event->id, 'sport' => 'nfl', 'phase' => 'pregame',
        'schema_version' => $dto->schemaVersion, 'inputs' => $dto->inputs, 'source_timestamps' => $dto->sourceTimestamps,
        'captured_at' => $dto->capturedAt, 'cutoff_at' => $dto->cutoffAt, 'latest_source_available_at' => $dto->latestSourceAvailableAt,
        'content_hash' => $hasher->hash($payload($dto->inputs)), 'pregame_safety_status' => 'verified', 'metadata' => $dto->metadata]) : $legacy;
    $new->refresh();
    app(NflPersistedInputIntegrity::class)->assert($new);
    expect($legacy->fresh()->getRawOriginal())->toBe($legacyRow)
        ->and($new->content_hash)->toBe($hasher->hash($payload($new->inlineInputs())))
        ->and($dto->metadata['nfl_json_storage']['version'])->toBe(NflSnapshotJsonStorage::VERSION)
        ->and($dto->metadata['nfl_json_storage']['normalized_inputs_sha256'])->toBe($hasher->hash($new->inlineInputs()))
        ->and($dto->cutoffAt->toIso8601String())->toBe($event->starts_at->toIso8601String())
        ->and(CalculationRun::count())->toBe(0)->and(CanonicalPrediction::count())->toBe(0);
    if ($clock !== 'ordinary') {
        $restored = app(NflFrozenInputSnapshot::class)->restore($new);
        expect($restored->latestSourceAvailableAt->utc()->format('Y-m-d\\TH:i:s.u\\Z'))->toBe($context['training_capture']['observed_at_utc']);
    }
})->with(['ordinary', 'whole_utc', 'fractional']);

it('refuses source-owned capsule drift and mismatched nested configuration hashes without rewriting them', function () {
    $storage = app(NflSnapshotJsonStorage::class);
    $dto = new EventInputSnapshotData('nfl-pregame-v3',
        ['recommendation_context' => ['configuration' => ['minimum_spread_edge' => 2], 'configuration_hash' => str_repeat('b', 64)]], now()->toImmutable());
    expect(fn () => $storage->freeze($dto, DB::connection()))
        ->toThrow(PredictionLifecycleException::class, 'configuration hash differs');
    expect($dto->inputs['recommendation_context']['configuration_hash'])->toBe(str_repeat('b', 64));
});

it('refuses oversized or unsupported-driver JSON input before normalization with no domain writes', function () {
    $storage = app(NflSnapshotJsonStorage::class);
    expect(fn () => $storage->normalize(['empty_object' => (object) []], DB::connection()))
        ->toThrow(PredictionLifecycleException::class, 'object/list conversion refused');
    expect(fn () => $storage->normalize(['oversize' => str_repeat('x', 2097153)], DB::connection()))
        ->toThrow(PredictionLifecycleException::class, 'storage bound');
    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('getDriverName')->once()->andReturn('unsupported');
    $connection->shouldNotReceive('getPdo');
    expect(fn () => $storage->normalize(['safe' => 1], $connection))
        ->toThrow(PredictionLifecycleException::class, 'Unsupported');
});

it('refuses opaque capsule normalization and physical owner drift without repairing source evidence', function () {
    $storage = app(NflSnapshotJsonStorage::class);
    $capsule = (object) ['z' => 1, 'a' => 2];
    $dto = new EventInputSnapshotData('nfl-pregame-v3', ['tabular_forecast' => $capsule], now()->toImmutable());
    expect(fn () => $storage->freeze($dto, DB::connection()))
        ->toThrow(PredictionLifecycleException::class, 'source-owned capsule');
    expect($dto->inputs['tabular_forecast'])->toBe($capsule);
    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('getDriverName')->andReturn('sqlite');
    $connection->shouldReceive('getPdo')->andReturn(DB::connection()->getPdo());
    $connection->shouldReceive('getRawReadPdo')->andReturn(null);
    $connection->shouldReceive('transactionLevel')->andReturn(0);
    $connection->shouldReceive('getConfig')->with('read')->andReturn(null);
    $connection->shouldReceive('getConfig')->with('write')->andReturn(null);
    $connection->shouldReceive('getRawPdo')->andReturn(new PDO('sqlite::memory:'));
    expect(fn () => $storage->normalize(['safe' => 1], $connection))
        ->toThrow(PredictionLifecycleException::class, 'owner changed');
});

it('computes the owning recommendation configuration hash from its actual storage representation', function () {
    $minimum = unpack('E', hex2bin('40473b851eb851eb'))[1];
    config(['nfl.predictions.analysis_layer.min_spread_edge' => $minimum, 'nfl_ml.training_capture.enabled' => false]);
    $game = Game::factory()->create(['home_team_id' => Team::factory(), 'away_team_id' => Team::factory()]);
    $calculator = Mockery::mock(GeneratePredictionFromHistoricalElo::class);
    $calculator->shouldReceive('previewPregame')->once()->with($game)->andReturn([
        'model_metadata' => [], 'model_version' => 'synthetic-storage-only', 'outputs' => ['win_probability' => 0.6]]);
    $epa = Mockery::mock(NflTrueEpaReadinessService::class);
    $epa->shouldReceive('prepare')->once()->andReturn(['enabled' => false]);
    $hash = app(CanonicalPayloadHasher::class);
    $context = (new NflRecommendationInputBuilder($calculator, $epa, $hash))->capture($game);
    $decoded = app(NflSnapshotJsonStorage::class)
        ->normalize($context, $game->getConnection());
    expect($context['configuration_hash'])->toBe($hash->hash($decoded['configuration']))
        ->and($context['configuration'])->toBe($decoded['configuration']);
    if ($game->getConnection()->getDriverName() === 'mysql') {
        expect($context['configuration_hash'])->not->toBe($hash->hash([
            'minimum_spread_edge' => $minimum, 'moneyline_play_enabled' => (bool) config('nfl.betting.moneyline.play_enabled', false)]));
    }
});

it('preserves independent recovery and tabular capsules when the owned UTC6 envelope is required', function () {
    config(['app.timezone' => 'America/Chicago', 'app.code_version' => str_repeat('a', 40)]);
    $captured = CarbonImmutable::parse('2026-12-08T22:20:40.123456Z');
    $cutoff = CarbonImmutable::parse('2026-12-14T01:20:00.000000Z');
    $latest = CarbonImmutable::parse('2026-12-08T22:20:39.123456Z');
    $capsules = ['recovery_source' => ['game_id' => 1912, 'game_rows_sha256' => str_repeat('b', 64)],
        'tabular_forecast' => ['score' => 0.5, 'capture_sha256' => str_repeat('c', 64)],
        'tabular_preparation' => ['input_sha256' => str_repeat('d', 64)]];
    $inputs = [...$capsules, 'point' => ['predicted_spread' => unpack('E', hex2bin('c0286a9cd1f12a8b'))[1],
        'predicted_total' => unpack('E', hex2bin('40473b851eb851eb'))[1]]];
    $data = new EventInputSnapshotData(NflCalculationReleaseDefinition::INPUT_SCHEMA_VERSION,
        $inputs, $captured, $cutoff, $latest, ['source' => $latest->toIso8601String()], 'verified', null, ['source_proof' => 'synthetic-preserved']);
    $frozen = app(NflSnapshotJsonStorage::class)->freeze($data, DB::connection(), true);
    $hash = app(CanonicalPayloadHasher::class);
    foreach ($capsules as $key => $capsule) {
        expect($frozen->inputs[$key])->toBe($capsule);
    }
    expect($frozen->inputs['nfl_snapshot_clock']['captured_at_utc'])->toBe('2026-12-08T22:20:40.123456Z')
        ->and($frozen->inputs['nfl_snapshot_clock']['latest_source_available_at_utc'])->toBe('2026-12-08T22:20:39.123456Z')
        ->and($frozen->sourceTimestamps)->toBe($data->sourceTimestamps)
        ->and($frozen->metadata['source_proof'])->toBe('synthetic-preserved')
        ->and($frozen->metadata['nfl_json_storage']['original_canonical_inputs_sha256'])->toBe($hash->hash($inputs))
        ->and($frozen->metadata['nfl_json_storage']['normalized_inputs_sha256'])->toBe($hash->hash($frozen->inputs))
        ->and($frozen->metadata['nfl_json_storage']['original_inputs_scope'])->toBe('builder_inputs_before_optional_clock_overlay');
});
