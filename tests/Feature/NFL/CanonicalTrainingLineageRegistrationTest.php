<?php

use App\Models\DatasetExportManifest;
use App\Models\FeatureSchema;
use App\Models\ModelArtifact;
use App\Models\ModelRun;
use App\Services\ML\MlArtifactStorage;
use App\Services\ML\MlStoredObject;
use App\Services\ML\ModelArtifactRegistry;
use App\Services\ML\RemoteTrainingPreparation;
use App\Services\NFL\NflCanonicalTrainingLineage;
use App\Services\NFL\NflTabularModelBundle;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Yaml\Yaml;

uses()->group('ml', 'canonical-lineage');

beforeEach(function () {
    Storage::fake('lineage-archive');
    Storage::fake('lineage-cache');
    foreach (['lineage-archive', 'lineage-cache'] as $name) {
        $root = Storage::disk($name)->path('');
        chmod($root, 0700);
        config(['filesystems.disks.'.$name => ['driver' => 'local', 'root' => $root, 'visibility' => 'private']]);
    }
    config(['ml.storage.disk' => 'lineage-archive', 'ml.storage.cache_disk' => 'lineage-cache', 'ml.storage.prefix' => 'synthetic-lineage']);
    $this->root = sys_get_temp_dir().'/nfl-registration-control-'.Str::uuid();
    mkdir($this->root, 0700);
    mkdir($this->root.'/run', 0700);
    mkdir($this->root.'/dataset', 0700);
    $schema = Yaml::parseFile(config('nfl_ml.weekly_training.schema_path'), Yaml::PARSE_OBJECT_FOR_MAP);
    $schemaBytes = json_encode($schema, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
    file_put_contents($this->root.'/run/feature_schema.json', $schemaBytes);
    $configHash = hash('sha256', 'synthetic registration configuration');
    $pythonRun = (string) Str::uuid();
    $this->training = ModelRun::query()->create([
        'id' => (string) Str::uuid(), 'sport' => 'nfl', 'run_type' => 'training', 'status' => 'completed',
        'model_version' => 'nfl-tabular-v3', 'feature_version' => 'nfl-pregame-ml-v3', 'blend_version' => 'baseline-anchored-v2',
        'config_hash' => $configHash, 'code_version' => 'synthetic-registration-control',
        'parameters' => ['feature_schema_hash' => '75c2fdeb6940d7e3a6fd7da83ba536d47fec78a8fb129d971913874f98a9eab0'],
        'metadata' => ['python_model_run_id' => $pythonRun], 'started_at' => now()->subMinute(), 'completed_at' => now(),
    ]);
    $header = array_values(array_unique([...$schema->dataset->required_provenance_columns,
        ...array_keys(get_object_vars($schema->features)), ...array_values(get_object_vars($schema->targets))]));
    $file = fopen($this->root.'/dataset/training-data.csv', 'xb');
    fputcsv($file, $header, ',', '"', '');
    foreach ([2024, 2025] as $index => $season) {
        $row = array_fill_keys($header, 0);
        $row = [...$row, 'snapshot_run_id' => (string) Str::uuid(), 'model_run_id' => $this->training->id,
            'config_hash' => $configHash, 'code_version' => 'synthetic', 'game_id' => $index + 11,
            'season' => $season, 'game_start_at' => $season.'-10-01T18:00:00Z',
            'features_available_at' => $season.'-10-01T17:00:00Z', 'pregame_safe' => 1,
            'availability_status' => 'observed_pregame', 'historical_profile' => 'full-historical',
            'feature_version' => 'nfl-pregame-ml-v3', 'feature_hash' => hash('sha256', 'synthetic features'.$index),
            'target_hash' => hash('sha256', 'synthetic targets'.$index)];
        fputcsv($file, array_map(fn ($name) => $row[$name], $header), ',', '"', '');
    }
    fclose($file);
    file_put_contents($this->root.'/owned.zip', 'Synthetic inert transport; not a trained model bundle.');
    $dataset = $this->root.'/dataset/training-data.csv';
    $this->artifact = ModelArtifact::query()->create([
        'id' => (string) Str::uuid(), 'training_run_id' => $this->training->id, 'sport' => 'nfl',
        'market_type' => 'multi_market', 'model_type' => 'nfl_tabular_bundle', 'model_version' => 'nfl-tabular-v3',
        'feature_version' => 'nfl-pregame-ml-v3', 'dataset_hash' => hash_file('sha256', $dataset),
        'artifact_path' => $this->root.'/owned.zip', 'artifact_hash' => hash_file('sha256', $this->root.'/owned.zip'),
        'artifact_size' => filesize($this->root.'/owned.zip'), 'artifact_content_type' => 'application/zip',
        'status' => 'promotion_eligible', 'promoted_at' => null, 'evaluation_report_hash' => hash('sha256', 'synthetic evaluation'),
    ]);
    $manifest = [
        'artifact_id' => $this->artifact->id, 'model_run_id' => $pythonRun, 'execution_format' => 'picksports-nfl-tabular-numeric-v1',
        'feature_schema_version' => 'nfl-pregame-ml-v3', 'config_hash' => $configHash,
        'source_hash' => app(RemoteTrainingPreparation::class)->sourceHash('nfl', config('nfl_ml.weekly_training.package_directory')),
        'feature_schema_hash' => '75c2fdeb6940d7e3a6fd7da83ba536d47fec78a8fb129d971913874f98a9eab0',
        'ordered_feature_hash' => '2663220a04300e742f7cc9e01e1af20556d3e78eeddbbb92bcf1429d01455dde',
        'dataset_hash' => $this->artifact->dataset_hash,
        'artifacts' => ['feature_schema.json' => ['bytes' => strlen($schemaBytes), 'sha256' => hash('sha256', $schemaBytes)]],
        'deployment_refit' => ['row_count' => 2, 'seasons' => [2024, 2025], 'rows_by_season' => (object) ['2024' => 1, '2025' => 1]],
    ];
    file_put_contents($this->root.'/run/manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR));
    // Inert materialization/extraction seams isolate SQL/transport coordination; no native model execution is claimed.
    $registry = Mockery::mock(ModelArtifactRegistry::class);
    $registry->shouldReceive('materializeArtifact')->withArgs(fn ($artifact, $persist, $maximum) => $artifact->id === $this->artifact->id && $persist === false && $maximum === 205598720)
        ->andReturn($this->root.'/owned.zip');
    app()->instance(ModelArtifactRegistry::class, $registry);
    $bundle = Mockery::mock(NflTabularModelBundle::class);
    $bundle->shouldReceive('extractAndVerify')->andReturn($this->root.'/run');
    app()->instance(NflTabularModelBundle::class, $bundle);
});

afterEach(function () {
    foreach (['run/manifest.json', 'run/feature_schema.json', 'dataset/training-data.csv', 'owned.zip'] as $name) {
        if (is_file($this->root.'/'.$name)) {
            unlink($this->root.'/'.$name);
        }
    }
    rmdir($this->root.'/run');
    rmdir($this->root.'/dataset');
    rmdir($this->root);
});

it('previews actual content identities without writing registry records or archive objects', function () {
    $before = $this->artifact->fresh()->getRawOriginal();
    $preview = app(NflCanonicalTrainingLineage::class)->inspect($this->artifact->id);
    expect($preview['status'])->toBe('inspection_only')->and($preview['plan']['rows'])->toBe(2)
        ->and($preview['plan']['seasons'])->toBe([2024, 2025])->and($preview['plan']['source_max_id'])->toBeNull()
        ->and(FeatureSchema::query()->count())->toBe(0)->and(DatasetExportManifest::query()->count())->toBe(0)
        ->and(Storage::disk('lineage-archive')->allFiles())->toBe([])
        ->and($this->artifact->fresh()->getRawOriginal())->toBe($before);
});

it('registers and reuses immutable canonical lineage without promoting or renewing it', function () {
    $service = app(NflCanonicalTrainingLineage::class);
    $preview = $service->inspect($this->artifact->id);
    $before = $this->artifact->fresh()->getRawOriginal();
    $result = $service->apply($this->artifact->id, $preview['plan_sha256']);
    expect($result['status'])->toBe('registered')->and(FeatureSchema::query()->count())->toBe(1)
        ->and(DatasetExportManifest::query()->count())->toBe(1);
    $record = DatasetExportManifest::query()->sole()->getRawOriginal();
    $objects = Storage::disk('lineage-archive')->allFiles();
    $this->travel(5)->minutes();
    $again = $service->apply($this->artifact->id, $preview['plan_sha256']);
    expect($again['status'])->toBe('retained')->and($again['dataset_export_manifest_id'])->toBe($result['dataset_export_manifest_id'])
        ->and(DatasetExportManifest::query()->sole()->getRawOriginal())->toBe($record)
        ->and(Storage::disk('lineage-archive')->allFiles())->toBe($objects)
        ->and($this->artifact->fresh()->getRawOriginal())->toBe($before);
    $this->travelBack();
});

it('refuses a stale inspected source before archiving or changing registry rows', function () {
    $service = app(NflCanonicalTrainingLineage::class);
    $preview = $service->inspect($this->artifact->id);
    $this->artifact->update(['model_version' => 'changed-since-preview']);
    expect(fn () => $service->apply($this->artifact->id, $preview['plan_sha256']))->toThrow(RuntimeException::class);
    expect(FeatureSchema::query()->count())->toBe(0)->and(DatasetExportManifest::query()->count())->toBe(0)
        ->and(Storage::disk('lineage-archive')->allFiles())->toBe([]);
});

it('binds the inspected plan to its nonsecret durable storage route', function () {
    $service = app(NflCanonicalTrainingLineage::class);
    $preview = $service->inspect($this->artifact->id);
    config(['filesystems.disks.lineage-archive.root' => $this->root.'/different-archive']);
    expect(fn () => $service->apply($this->artifact->id, $preview['plan_sha256']))
        ->toThrow(RuntimeException::class, 'inspected source changed');
    expect(FeatureSchema::query()->count())->toBe(0)->and(DatasetExportManifest::query()->count())->toBe(0);
});

it('refuses an outer SQL transaction before preparing transport', function () {
    DB::beginTransaction();
    try {
        expect(fn () => app(NflCanonicalTrainingLineage::class)->inspect($this->artifact->id))
            ->toThrow(RuntimeException::class, 'standalone preparation');
    } finally {
        DB::rollBack();
    }
    expect(FeatureSchema::query()->count())->toBe(0)->and(DatasetExportManifest::query()->count())->toBe(0)
        ->and(Storage::disk('lineage-archive')->allFiles())->toBe([]);
});

it('defaults the operator command to inspection and requires an exact plan for apply', function () {
    $this->artisan('nfl:register-canonical-training-lineage', ['artifact' => $this->artifact->id])->assertSuccessful();
    expect(FeatureSchema::query()->count())->toBe(0)->and(DatasetExportManifest::query()->count())->toBe(0);
    $this->artisan('nfl:register-canonical-training-lineage', ['artifact' => $this->artifact->id, '--apply' => true])->assertFailed();
    expect(Storage::disk('lineage-archive')->allFiles())->toBe([]);
    $plan = app(NflCanonicalTrainingLineage::class)->inspect($this->artifact->id);
    $this->artisan('nfl:register-canonical-training-lineage', ['artifact' => $this->artifact->id,
        '--apply' => true, '--expected-plan-sha256' => $plan['plan_sha256']])->assertSuccessful();
    expect(DatasetExportManifest::query()->count())->toBe(1)->and($this->artifact->fresh()->status)->toBe('promotion_eligible')
        ->and($this->artifact->fresh()->promoted_at)->toBeNull();
});

it('rolls back both registry records when a schema callback changes prepared evidence', function () {
    $service = app(NflCanonicalTrainingLineage::class);
    $plan = $service->inspect($this->artifact->id);
    $dispatcher = FeatureSchema::getEventDispatcher();
    FeatureSchema::setEventDispatcher(clone $dispatcher);
    FeatureSchema::creating(function ($row) {
        $row->schema_hash = str_repeat('a', 64);
    });
    try {
        expect(fn () => $service->apply($this->artifact->id, $plan['plan_sha256']))->toThrow(RuntimeException::class);
    } finally {
        FeatureSchema::setEventDispatcher($dispatcher);
    }
    expect(FeatureSchema::query()->count())->toBe(0)->and(DatasetExportManifest::query()->count())->toBe(0)
        ->and($this->artifact->fresh()->status)->toBe('promotion_eligible');
});

it('refuses a storage policy change at the physical commit boundary', function () {
    $service = app(NflCanonicalTrainingLineage::class);
    $plan = $service->inspect($this->artifact->id);
    $connection = DB::connection();
    $dispatcher = $connection->getEventDispatcher();
    $connection->setEventDispatcher(clone $dispatcher);
    $connection->getEventDispatcher()->listen(TransactionCommitting::class, function ($event) use ($connection) {
        if ($event->connection === $connection && $connection->transactionLevel() === 1) {
            config(['ml.storage.prefix' => 'changed-at-commit']);
        }
    });
    try {
        expect(fn () => $service->apply($this->artifact->id, $plan['plan_sha256']))
            ->toThrow(RuntimeException::class, 'context changed');
    } finally {
        $connection->setEventDispatcher($dispatcher);
        config(['ml.storage.prefix' => 'synthetic-lineage']);
    }
    expect(FeatureSchema::query()->count())->toBe(0)->and(DatasetExportManifest::query()->count())->toBe(0)
        ->and($connection->transactionLevel())->toBe(0)->and($connection->getPdo()->inTransaction())->toBeFalse();
});

it('refuses a conflicting immutable schema without replacing it or archiving a dataset', function () {
    $schema = FeatureSchema::query()->create(['sport' => 'nfl', 'version' => 'nfl-pregame-ml-v3',
        'schema_hash' => str_repeat('a', 64), 'definition' => ['incomplete' => true], 'source' => 'conflict-control']);
    $original = $schema->fresh()->getRawOriginal();
    expect(fn () => app(NflCanonicalTrainingLineage::class)->inspect($this->artifact->id))
        ->toThrow(RuntimeException::class, 'schema lineage is incomplete');
    expect($schema->fresh()->getRawOriginal())->toBe($original)->and(DatasetExportManifest::query()->count())->toBe(0)
        ->and(Storage::disk('lineage-archive')->allFiles())->toBe([]);
});

it('refuses an incomplete same-content legacy manifest without rewriting its history', function () {
    $row = DatasetExportManifest::factory()->create(['sport' => 'nfl', 'sha256' => $this->artifact->dataset_hash]);
    $original = $row->fresh()->getRawOriginal();
    expect(fn () => app(NflCanonicalTrainingLineage::class)->inspect($this->artifact->id))->toThrow(RuntimeException::class);
    expect($row->fresh()->getRawOriginal())->toBe($original)->and(FeatureSchema::query()->count())->toBe(0)
        ->and(Storage::disk('lineage-archive')->allFiles())->toBe([]);
});

it('rejects a mismatched storage acknowledgement before opening registry SQL', function (string $field) {
    $storage = new class($field) extends MlArtifactStorage
    {
        public function __construct(private string $field) {}

        public function storeDataset(ModelRun $trainingRun, string $artifactId, string $sourcePath, ?string $contentType = null, ?int $expectedBytes = null, ?string $expectedSha256 = null): MlStoredObject
        {
            $object = parent::storeDataset($trainingRun, $artifactId, $sourcePath, $contentType, $expectedBytes, $expectedSha256);
            $values = get_object_vars($object);
            $values[$this->field] = match ($this->field) {
                'size' => $object->size + 1,
                'sha256' => str_repeat('a', 64),
                default => 'incorrect-acknowledgement',
            };

            return new MlStoredObject(...$values);
        }
    };
    app()->instance(MlArtifactStorage::class, $storage);
    $service = app(NflCanonicalTrainingLineage::class);
    $plan = $service->inspect($this->artifact->id);
    expect(fn () => $service->apply($this->artifact->id, $plan['plan_sha256']))
        ->toThrow(RuntimeException::class, 'archive acknowledgement differs');
    expect(FeatureSchema::query()->count())->toBe(0)->and(DatasetExportManifest::query()->count())->toBe(0)
        ->and($this->artifact->fresh()->status)->toBe('promotion_eligible');
})->with(['disk', 'objectKey', 'uri', 'sha256', 'size', 'contentType']);

it('stores the new archive clock as UTC across the repeated daylight-saving hour', function () {
    config(['app.timezone' => 'America/Chicago']);
    $this->travelTo(CarbonImmutable::parse('2026-11-01T07:30:00Z'));
    try {
        $service = app(NflCanonicalTrainingLineage::class);
        $plan = $service->inspect($this->artifact->id);
        $service->apply($this->artifact->id, $plan['plan_sha256']);
        $row = DatasetExportManifest::query()->sole();
        expect($row->getRawOriginal('exported_at_utc'))->toBe('2026-11-01 07:30:00.000000')
            ->and($row->exported_at_utc->format('Y-m-d\TH:i:s\Z'))->toBe('2026-11-01T07:30:00Z')
            ->and(data_get($row->metadata, 'archive_receipt.original_exported_at_utc'))->toBeNull();
        expect($service->apply($this->artifact->id, $plan['plan_sha256'])['status'])->toBe('retained');
    } finally {
        $this->travelBack();
    }
});

it('serializes independently contending native registrations without replacing the winning receipt', function () {
    if (DB::connection()->getDriverName() !== 'mysql' || ! function_exists('pcntl_fork') || ! function_exists('posix_kill')) {
        $this->markTestSkipped('Requires native MySQL and process controls.');
    }
    $barrier = $this->root.'/contending';
    mkdir($barrier, 0700);
    $storage = new class($barrier) extends MlArtifactStorage
    {
        public function __construct(private string $barrier) {}

        public function storeReport(ModelRun $trainingRun, string $artifactId, string $sourcePath, ?string $contentType = null, ?int $expectedBytes = null, ?string $expectedSha256 = null): MlStoredObject
        {
            $object = parent::storeReport($trainingRun, $artifactId, $sourcePath, $contentType, $expectedBytes, $expectedSha256);
            file_put_contents($this->barrier.'/ready-'.getmypid(), 'ready');
            $deadline = microtime(true) + 15;
            while (count(glob($this->barrier.'/ready-*')) < 2) {
                if (microtime(true) >= $deadline) {
                    throw new RuntimeException('Synthetic contender barrier timed out.');
                }
                usleep(10000);
            }

            return $object;
        }
    };
    app()->instance(MlArtifactStorage::class, $storage);
    $service = app(NflCanonicalTrainingLineage::class);
    $plan = $service->inspect($this->artifact->id);
    // Never fork an active PDO socket or a transaction; each process obtains its own connection.
    DB::disconnect();
    $child = pcntl_fork();
    if ($child === -1) {
        throw new RuntimeException('Could not start isolated test contender.');
    }
    if ($child === 0) {
        try {
            DB::reconnect();
            $result = $service->apply($this->artifact->id, $plan['plan_sha256']);
        } catch (Throwable $error) {
            $result = ['status' => 'refused', 'reason' => get_class($error), 'message' => $error->getMessage()];
        }
        file_put_contents($barrier.'/child-result.json', json_encode($result, JSON_THROW_ON_ERROR));
        exit(0);
    }
    try {
        DB::reconnect();
        try {
            $parent = $service->apply($this->artifact->id, $plan['plan_sha256']);
        } catch (RuntimeException $error) {
            $parent = ['status' => 'refused', 'message' => $error->getMessage()];
        }
        $deadline = microtime(true) + 20;
        while (pcntl_waitpid($child, $status, WNOHANG) === 0) {
            if (microtime(true) >= $deadline) {
                throw new RuntimeException('Synthetic contender did not terminate.');
            }
            usleep(10000);
        }
        $child = null;
        expect(pcntl_wifexited($status))->toBeTrue()->and(pcntl_wexitstatus($status))->toBe(0);
        $other = json_decode(file_get_contents($barrier.'/child-result.json'), true, 32, JSON_THROW_ON_ERROR);
        $states = [$parent['status'], $other['status']];
        sort($states);
        expect($states)->toBe(['refused', 'registered'])
            ->and(FeatureSchema::query()->count())->toBe(1)->and(DatasetExportManifest::query()->count())->toBe(1);
        $refused = $parent['status'] === 'refused' ? $parent : $other;
        expect($refused['message'])->toContain('target changed');
        $before = DatasetExportManifest::query()->sole()->getRawOriginal();
        expect($service->apply($this->artifact->id, $plan['plan_sha256'])['status'])->toBe('retained')
            ->and(DatasetExportManifest::query()->sole()->getRawOriginal())->toBe($before);
    } finally {
        if (is_int($child)) {
            posix_kill($child, SIGTERM);
            pcntl_waitpid($child, $status);
        }
        foreach (glob($barrier.'/*') as $file) {
            unlink($file);
        }
        rmdir($barrier);
    }
});

it('refuses immutable evidence changed by a transport callback before registry SQL', function () {
    $storage = new class($this->root.'/run/manifest.json') extends MlArtifactStorage
    {
        public function __construct(private string $manifest) {}

        public function storeDataset(ModelRun $trainingRun, string $artifactId, string $sourcePath, ?string $contentType = null, ?int $expectedBytes = null, ?string $expectedSha256 = null): MlStoredObject
        {
            $object = parent::storeDataset($trainingRun, $artifactId, $sourcePath, $contentType, $expectedBytes, $expectedSha256);
            file_put_contents($this->manifest, file_get_contents($this->manifest)."\n");

            return $object;
        }
    };
    app()->instance(MlArtifactStorage::class, $storage);
    $service = app(NflCanonicalTrainingLineage::class);
    $plan = $service->inspect($this->artifact->id);
    expect(fn () => $service->apply($this->artifact->id, $plan['plan_sha256']))
        ->toThrow(RuntimeException::class, 'immutable files changed');
    expect(FeatureSchema::query()->count())->toBe(0)->and(DatasetExportManifest::query()->count())->toBe(0);
});
