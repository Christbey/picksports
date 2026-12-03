<?php

namespace App\Services\NFL;

use App\Models\DatasetExportManifest;
use App\Models\FeatureSchema;
use App\Models\ModelArtifact;
use App\Models\ModelRun;
use App\Services\ML\MlArtifactStorage;
use App\Services\ML\MlStoredObject;
use App\Services\ML\ModelArtifactRegistry;
use App\Services\ML\RemoteTrainingPreparation;
use App\Services\Predictions\CanonicalPayloadHasher;
use App\Services\Predictions\PredictionPersistenceChecks;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use stdClass;

/** Append-only canonical lineage, never model approval or a historical availability attestation. */
final class NflCanonicalTrainingLineage
{
    public const VERSION = 'nfl-canonical-training-lineage-v1';

    public const DATASET = 'nfl_verified_training_archive';

    public function __construct(
        private readonly ModelArtifactRegistry $artifacts,
        private readonly NflTabularModelBundle $bundles,
        private readonly NflCanonicalLineageEvidence $evidence,
        private readonly NflTabularFeatureSchema $schemas,
        private readonly MlArtifactStorage $storage,
        private readonly RemoteTrainingPreparation $sources,
        private readonly CanonicalPayloadHasher $hasher,
    ) {}

    public function inspect(string $artifactId): array
    {
        $state = $this->prepare($artifactId);

        return ['status' => 'inspection_only', 'plan' => $state['plan'], 'plan_sha256' => $state['plan_hash'],
            'existing_schema_id' => $state['schema']?->id, 'existing_dataset_manifest_id' => $state['dataset']?->id];
    }

    public function apply(string $artifactId, string $expectedPlanHash): array
    {
        if (preg_match('/\A[a-f0-9]{64}\z/D', $expectedPlanHash) !== 1) {
            throw new RuntimeException('Canonical NFL lineage requires an exact inspected plan hash.');
        }
        $state = $this->prepare($artifactId);
        if (! hash_equals($state['plan_hash'], $expectedPlanHash)) {
            throw new RuntimeException('Canonical NFL lineage inspected source changed.');
        }
        $archive = $state['dataset'] === null ? $this->archive($state) : null;
        $this->assertSources($state);
        $checks = $state['checks'];

        return $checks->transaction(function (int $depth) use ($state, $archive, $checks): array {
            $this->assertTarget($state['target']);
            $training = $this->row(new ModelRun, $state['training']->id, $checks, true);
            $artifact = $this->row(new ModelArtifact, $state['artifact']->id, $checks, true);
            $this->admit($artifact, $training);
            if ($this->sourceHash($artifact, $training) !== $state['source_hash']) {
                throw new RuntimeException('Canonical NFL lineage artifact or training source changed.');
            }
            [$schema, $dataset] = $this->registryRows($state['evidence'], $checks, true);
            if ($this->registryHash($schema, $dataset) !== $state['registry_hash']) {
                throw new RuntimeException('Canonical NFL lineage target changed; inspect again without overwriting it.');
            }
            foreach ([$training, $artifact] as $source) {
                $checks->watch($checks->planExisting($source), $source, $depth);
            }
            if ($schema === null) {
                $attributes = $this->schemaValues($state['evidence']);
                $schema = new FeatureSchema;
                $schema->setConnection($state['target']['name']);
                $frame = $checks->plan($schema, $attributes);
                $schema->fill($attributes);
                $schema->save();
                $checks->watch($frame, $schema, $depth);
            } else {
                $checks->watch($checks->planExisting($schema), $schema, $depth);
            }
            if ($dataset === null) {
                if ($archive === null) {
                    throw new RuntimeException('Canonical NFL lineage archive acknowledgement is missing.');
                }
                $attributes = [...$this->datasetValues($state['evidence']), ...$archive];
                $dataset = new DatasetExportManifest;
                $dataset->setConnection($state['target']['name']);
                $frame = $checks->plan($dataset, $attributes);
                $dataset->fill($attributes);
                $dataset->save();
                $checks->watch($frame, $dataset, $depth);
            } else {
                $checks->watch($checks->planExisting($dataset), $dataset, $depth);
            }
            $this->assertTarget($state['target']);

            return ['status' => $archive === null ? 'retained' : 'registered', 'artifact_id' => $artifact->id,
                'feature_schema_id' => $schema->id, 'dataset_export_manifest_id' => $dataset->id,
                'plan_sha256' => $state['plan_hash'], 'historical_availability_attested' => false, 'model_approval_changed' => false];
        });
    }

    private function prepare(string $artifactId): array
    {
        if (! Str::isUuid($artifactId)) {
            throw new RuntimeException('Canonical NFL lineage requires an artifact UUID.');
        }
        $connection = DB::connection();
        if ($connection->transactionLevel() !== 0 || $connection->getPdo()->inTransaction()) {
            throw new RuntimeException('Canonical NFL lineage requires standalone preparation before SQL locks.');
        }
        $target = ['connection' => $connection, 'pdo' => $connection->getPdo(), 'name' => $connection->getName(),
            'default' => DB::getDefaultConnection(), 'configuration' => $connection->getConfig(),
            'prefix' => $connection->getTablePrefix(), 'policy' => $this->policy()];
        $checks = new PredictionPersistenceChecks($connection);
        $checks->guardContext(fn () => $this->assertTarget($target));
        $artifact = $this->row(new ModelArtifact, $artifactId, $checks);
        $training = $this->row(new ModelRun, $artifact->training_run_id, $checks);
        $this->admit($artifact, $training);
        $sourceHash = $this->sourceHash($artifact, $training);
        $artifact->setRelation('trainingRun', $training);
        $bundle = $this->artifacts->materializeArtifact($artifact, persistCachePath: false, maximumBytes: 205598720);
        $directory = $this->bundles->extractAndVerify($artifact, $bundle);
        $evidence = $this->evidence->inspect($directory);
        $schemaPath = (string) config('nfl_ml.weekly_training.schema_path');
        $returned = $directory.'/feature_schema.json';
        $this->schemas->assertMatches($schemaPath, ['bytes' => filesize($schemaPath), 'sha256' => hash_file('sha256', $schemaPath)],
            $returned, ['bytes' => filesize($returned), 'sha256' => hash_file('sha256', $returned)], $artifact->feature_version);
        $packageHash = $this->sources->sourceHash('nfl', (string) config('nfl_ml.weekly_training.package_directory'));
        if ($evidence['artifact_id'] !== $artifact->id || $evidence['dataset_sha256'] !== $artifact->dataset_hash
            || $evidence['model_run_id'] !== data_get($training->metadata, 'python_model_run_id')
            || $evidence['config_hash'] !== $training->config_hash || $evidence['source_hash'] !== $packageHash
            || $evidence['schema_version'] !== $artifact->feature_version) {
            throw new RuntimeException('Canonical NFL lineage package differs from its registered source.');
        }
        [$schema, $dataset] = $this->registryRows($evidence, $checks);
        if ($schema !== null) {
            $this->validateSchema($schema, $evidence);
        }
        if ($dataset !== null) {
            $this->validateDataset($dataset, $evidence);
        }
        $plan = ['version' => self::VERSION, 'artifact_id' => $artifact->id, 'training_run_id' => $training->id,
            'source_fingerprint' => $sourceHash, 'package_source_hash' => $packageHash,
            'requested_schema_sha256' => hash_file('sha256', $schemaPath),
            'manifest_sha256' => $evidence['manifest_sha256'], 'schema_hash' => $evidence['schema_hash'],
            'ordered_feature_hash' => $evidence['ordered_feature_hash'], 'dataset_identity_hash' => $this->identity($evidence),
            'dataset_sha256' => $evidence['dataset_sha256'], 'dataset_bytes' => $evidence['dataset_bytes'],
            'rows' => $evidence['row_count'], 'seasons' => $evidence['seasons'], 'source_max_id' => null,
            'source_identifier_digest' => $evidence['source_identifier_digest'], 'historical_availability_attested' => false,
            'storage_disk' => $target['policy']['disk'], 'storage_prefix' => $target['policy']['prefix'],
            'storage_route_sha256' => $this->hasher->hash($this->publicStorageRoute($target['policy'])),
            'database_target' => [$connection->getDriverName(), $connection->getDatabaseName(), $target['prefix']]];
        $state = compact('target', 'checks', 'artifact', 'training', 'evidence', 'schema', 'dataset', 'directory');
        $state += ['source_hash' => $sourceHash, 'registry_hash' => $this->registryHash($schema, $dataset),
            'plan' => $plan, 'plan_hash' => $this->hasher->hash($plan)];
        $this->assertSources($state);

        return $state;
    }

    private function archive(array $state): array
    {
        $this->assertTarget($state['target']);
        $e = $state['evidence'];
        $storage = $this->storage->forOwnedPreparation();
        $copy = $storage->storeDataset($state['training'], $state['artifact']->id, $e['dataset_path'], 'text/csv', $e['dataset_bytes'], $e['dataset_sha256']);
        $this->assertStoredObject($copy, $storage, $state, 'datasets', basename($e['dataset_path']), 'text/csv', $e['dataset_bytes'], $e['dataset_sha256']);
        $this->assertSources($state);
        $acknowledged = CarbonImmutable::now('UTC')->startOfSecond();
        $receipt = ['version' => self::VERSION, 'kind' => 'verified_copy_of_existing_training_dataset',
            'archived_at_utc' => $acknowledged->format('Y-m-d\TH:i:s.u\Z'), 'original_exported_at_utc' => null,
            'dataset' => $this->datasetValues($e), 'source_artifact_id' => $state['artifact']->id,
            'training_run_id' => $state['training']->id, 'source_manifest_sha256' => $e['manifest_sha256'],
            'copy' => ['disk' => $copy->disk, 'object_key' => $copy->objectKey, 'uri' => $copy->uri,
                'sha256' => $copy->sha256, 'bytes' => $copy->size]];
        $json = $this->hasher->encode($receipt);
        NflTabularJsonBudget::inspect($json, 65536, 10000, 24);
        $temporary = tmpfile();
        if ($temporary === false) {
            throw new RuntimeException('Canonical NFL lineage receipt staging failed.');
        }
        try {
            if (fwrite($temporary, $json) !== strlen($json) || ! fflush($temporary)) {
                throw new RuntimeException('Canonical NFL lineage receipt staging changed.');
            }
            $manifest = $storage->storeReport($state['training'], $state['artifact']->id, stream_get_meta_data($temporary)['uri'],
                'application/json', strlen($json), hash('sha256', $json));
            $this->assertStoredObject($manifest, $storage, $state, 'reports', basename(stream_get_meta_data($temporary)['uri']), 'application/json', strlen($json), hash('sha256', $json));
        } finally {
            fclose($temporary);
        }
        $this->assertSources($state);

        return ['public_id' => (string) Str::ulid(), 'disk' => $copy->disk, 'object_key' => $copy->objectKey,
            'manifest_key' => $manifest->objectKey, 'uri' => $copy->uri, 'manifest_sha256' => $manifest->sha256,
            'exported_at' => $acknowledged->setTimezone((string) config('app.timezone')),
            'exported_at_utc' => $acknowledged, 'metadata' => ['registration_version' => self::VERSION,
                'receipt_bytes' => strlen($json), 'archive_receipt' => $receipt]];
    }

    private function assertStoredObject(MlStoredObject $object, MlArtifactStorage $storage, array $state, string $kind, string $filename, string $type, int $bytes, string $hash): void
    {
        $scope = $storage->ownedPreparationScope();
        $disk = (string) config('ml.storage.disk');
        $route = (array) config('filesystems.disks.'.$disk, []);
        $key = implode('/', [trim((string) config('ml.storage.prefix', 'ml'), '/'), 'nfl', 'runs',
            strtolower($state['training']->id), $kind, strtolower($state['artifact']->id), 'preparations', $scope, $filename]);
        $uri = match ($route['driver'] ?? null) {
            'local' => 'file://'.Storage::disk($disk)->path($key),
            's3' => 's3://'.trim((string) ($route['bucket'] ?? ''), '/').'/'.$key,
            default => null,
        };
        if (! is_string($scope) || ! Str::isUuid($scope) || $uri === null
            || $object->disk !== $disk || $object->objectKey !== $key || $object->uri !== $uri
            || $object->contentType !== $type || $object->size !== $bytes || ! hash_equals($hash, $object->sha256)) {
            throw new RuntimeException('Canonical NFL archive acknowledgement differs from its owned destination or content.');
        }
    }

    private function validateDataset(DatasetExportManifest $row, array $e): void
    {
        foreach ($this->datasetValues($e) as $field => $value) {
            if ($row->getAttribute($field) !== $value) {
                throw new RuntimeException('Canonical NFL dataset lineage conflicts with immutable content.');
            }
        }
        $receipt = data_get($row->metadata, 'archive_receipt');
        $bytes = data_get($row->metadata, 'receipt_bytes');
        if (! is_array($receipt) || ! is_int($bytes) || $bytes < 1 || $bytes > 65536
            || data_get($row->metadata, 'registration_version') !== self::VERSION
            || $row->exported_at_utc === null || ($receipt['version'] ?? null) !== self::VERSION
            || ($receipt['kind'] ?? null) !== 'verified_copy_of_existing_training_dataset'
            || ! array_key_exists('original_exported_at_utc', $receipt)
            || $receipt['original_exported_at_utc'] !== null
            || $this->hasher->hash($receipt['dataset'] ?? null) !== $this->hasher->hash($this->datasetValues($e))
            || $this->hasher->hash($receipt) !== $row->manifest_sha256
            || $row->exported_at_utc->utc()->format('Y-m-d\TH:i:s.u\Z') !== ($receipt['archived_at_utc'] ?? null)
            || $row->exported_at_utc->isFuture()
            || $this->hasher->hash($receipt['copy'] ?? null) !== $this->hasher->hash(['disk' => $row->disk, 'object_key' => $row->object_key, 'uri' => $row->uri,
                'sha256' => $row->sha256, 'bytes' => $row->size_bytes])) {
            throw new RuntimeException('Canonical NFL dataset archive receipt is incomplete or changed.');
        }
        $path = $this->storage->materialize($row->disk, $row->manifest_key, $row->manifest_sha256, 'application/json', $bytes);
        $body = file_get_contents($path);
        if (! is_string($body) || strlen($body) !== $bytes || hash('sha256', $body) !== $row->manifest_sha256
            || $body !== $this->hasher->encode($receipt)) {
            throw new RuntimeException('Canonical NFL durable archive receipt differs.');
        }
        $this->storage->materialize($row->disk, $row->object_key, $row->sha256, 'text/csv', $row->size_bytes);
    }

    private function validateSchema(FeatureSchema $row, array $e): void
    {
        $definition = $row->getRawOriginal('definition');
        if ($row->schema_hash !== $e['schema_hash'] || ! is_string($definition)) {
            throw new RuntimeException('Canonical NFL feature schema lineage is incomplete.');
        }
        NflTabularJsonBudget::inspect($definition, 65536, 10000, 24);
        $stored = json_decode($definition, false, 24, JSON_THROW_ON_ERROR);
        if (! $this->sameJson($stored, $e['schema_definition'])
            || data_get($row->metadata, 'ordered_features') !== $e['ordered_features']
            || data_get($row->metadata, 'ordered_feature_hash') !== $e['ordered_feature_hash']) {
            throw new RuntimeException('Canonical NFL feature schema definition or order conflicts.');
        }
    }

    private function schemaValues(array $e): array
    {
        return ['public_id' => (string) Str::ulid(), 'sport' => 'nfl', 'version' => $e['schema_version'],
            'schema_hash' => $e['schema_hash'], 'definition' => $e['schema_definition'], 'source' => self::VERSION,
            'metadata' => ['registration_version' => self::VERSION, 'schema_file_sha256' => $e['schema_file_sha256'],
                'ordered_features' => $e['ordered_features'], 'ordered_feature_hash' => $e['ordered_feature_hash']]];
    }

    private function datasetValues(array $e): array
    {
        return ['identity_hash' => $this->identity($e), 'dataset' => self::DATASET, 'sport' => 'nfl',
            'season' => count($e['seasons']) === 1 ? $e['seasons'][0] : null, 'format' => 'csv', 'content_type' => 'text/csv',
            'sha256' => $e['dataset_sha256'], 'schema_hash' => $e['schema_hash'], 'row_count' => $e['row_count'],
            'size_bytes' => $e['dataset_bytes'], 'source_table' => 'prediction_feature_snapshots', 'source_max_id' => null];
    }

    private function identity(array $e): string
    {
        return $this->hasher->hash([self::VERSION, self::DATASET, 'nfl', 'csv', $e['dataset_sha256'], $e['schema_hash'],
            $e['ordered_feature_hash'], $e['seasons'], $e['source_identifier_digest']]);
    }

    private function registryRows(array $e, PredictionPersistenceChecks $checks, bool $lock = false): array
    {
        // Locking reads see a contender's completed registration under MySQL REPEATABLE READ,
        // even if an earlier boundary probe established a consistent-read snapshot.
        $schemaIds = FeatureSchema::query()->useWritePdo()->where('sport', 'nfl')->where('version', $e['schema_version'])
            ->when($lock, fn ($query) => $query->lockForUpdate())->orderBy('id')->limit(2)->pluck('id');
        $datasetIds = DatasetExportManifest::query()->useWritePdo()->where('sport', 'nfl')->where('sha256', $e['dataset_sha256'])
            ->when($lock, fn ($query) => $query->lockForUpdate())->orderBy('id')->limit(2)->pluck('id');
        if ($schemaIds->count() > 1 || $datasetIds->count() > 1) {
            throw new RuntimeException('Canonical NFL lineage source is ambiguous.');
        }

        return [$schemaIds->isEmpty() ? null : $this->row(new FeatureSchema, $schemaIds[0], $checks, $lock),
            $datasetIds->isEmpty() ? null : $this->row(new DatasetExportManifest, $datasetIds[0], $checks, $lock)];
    }

    private function row(Model $model, mixed $id, PredictionPersistenceChecks $checks, bool $lock = false): Model
    {
        $checks->assertOwner($model->getConnection());
        $query = $model->newQuery()->useWritePdo()->whereKey($id)->select($checks->existingSelection($model));
        $limits = match (true) {
            $model instanceof ModelArtifact => ['metrics' => 2097152, 'promotion_criteria' => 65536, 'promotion_decision' => 2097152],
            $model instanceof ModelRun => ['parameters' => 65536, 'metadata' => 2097152],
            $model instanceof FeatureSchema => ['definition' => 65536, 'metadata' => 65536],
            default => ['metadata' => 65536],
        };
        $length = $model->getConnection()->getDriverName() === 'mysql' ? 'OCTET_LENGTH' : 'length';
        foreach ($limits as $field => $maximum) {
            $query->where(fn ($q) => $q->whereNull($field)->orWhereRaw("$length($field) <= ?", [$maximum]));
        }
        if ($lock) {
            $query->lockForUpdate();
        }
        $row = $query->first();
        if ($row === null) {
            throw new RuntimeException('Canonical NFL lineage record is missing or oversized.');
        }
        $checks->assertHydrated($row);
        foreach ($limits as $field => $maximum) {
            $raw = $row->getRawOriginal($field);
            if (is_string($raw)) {
                NflTabularJsonBudget::inspect($raw, $maximum, 20000, 32);
            }
        }

        return $row;
    }

    private function admit(ModelArtifact $artifact, ModelRun $training): void
    {
        if ($artifact->sport !== 'nfl' || $artifact->model_type !== 'nfl_tabular_bundle'
            || ! in_array($artifact->status, ['challenger', 'promotion_eligible', 'promoted'], true)
            || $artifact->feature_version !== 'nfl-pregame-ml-v3' || $training->sport !== 'nfl' || $training->status !== 'completed'
            || $artifact->training_run_id !== $training->id) {
            throw new RuntimeException('Canonical NFL lineage requires an admitted registered numeric artifact and completed training run.');
        }
    }

    private function assertSources(array $state): void
    {
        $this->assertTarget($state['target']);
        // Preparation and transport only: never hash files or perform object IO under SQL locks.
        if ($state['target']['connection']->transactionLevel() !== 0
            || $this->hasher->hash($this->evidence->inspect($state['directory'])) !== $this->hasher->hash($state['evidence'])
            || hash_file('sha256', $state['target']['policy']['schema_path']) !== $state['plan']['requested_schema_sha256']
            || $this->sources->sourceHash('nfl', $state['target']['policy']['package']) !== $state['plan']['package_source_hash']) {
            throw new RuntimeException('Canonical NFL lineage immutable files changed during preparation.');
        }
        $artifact = $this->row(new ModelArtifact, $state['artifact']->id, $state['checks']);
        $training = $this->row(new ModelRun, $state['training']->id, $state['checks']);
        if ($this->sourceHash($artifact, $training) !== $state['source_hash']) {
            throw new RuntimeException('Canonical NFL lineage source changed during preparation.');
        }
        $this->assertTarget($state['target']);
    }

    private function sourceHash(ModelArtifact $artifact, ModelRun $training): string
    {
        return $this->hasher->hash([$artifact->getRawOriginal(), $training->getRawOriginal()]);
    }

    private function registryHash(?FeatureSchema $schema, ?DatasetExportManifest $dataset): string
    {
        return $this->hasher->hash([$schema?->getRawOriginal(), $dataset?->getRawOriginal()]);
    }

    private function policy(): array
    {
        $disk = (string) config('ml.storage.disk');
        $cache = (string) config('ml.storage.cache_disk');

        return ['disk' => $disk, 'cache' => $cache, 'prefix' => config('ml.storage.prefix'), 'timezone' => config('app.timezone'),
            'schema_path' => config('nfl_ml.weekly_training.schema_path'), 'package' => config('nfl_ml.weekly_training.package_directory'),
            'disk_configuration' => config('filesystems.disks.'.$disk), 'cache_configuration' => config('filesystems.disks.'.$cache)];
    }

    private function publicStorageRoute(array $policy): array
    {
        $route = [];
        foreach (['disk_configuration', 'cache_configuration'] as $name) {
            $configuration = (array) $policy[$name];
            $route[$name] = array_intersect_key($configuration, array_flip(['driver', 'root', 'bucket', 'region', 'endpoint', 'use_path_style_endpoint', 'prefix']));
        }

        return $route;
    }

    private function assertTarget(array $target): void
    {
        $c = $target['connection'];
        if (DB::getDefaultConnection() !== $target['default'] || DB::connection($target['name']) !== $c
            || $c->getRawPdo() !== $target['pdo'] || $c->getConfig() !== $target['configuration']
            || $c->getTablePrefix() !== $target['prefix'] || $this->policy() !== $target['policy']) {
            throw new RuntimeException('Canonical NFL lineage database or storage context changed.');
        }
    }

    private function sameJson(mixed $left, mixed $right): bool
    {
        if ($left instanceof stdClass && $right instanceof stdClass) {
            $left = get_object_vars($left);
            $right = get_object_vars($right);
            ksort($left, SORT_STRING);
            ksort($right, SORT_STRING);
        } elseif (is_int($left) || is_float($left)) {
            return (is_int($right) || is_float($right)) && is_finite((float) $left) && is_finite((float) $right) && $left == $right;
        }
        if (is_array($left) && is_array($right)) {
            if (array_keys($left) !== array_keys($right)) {
                return false;
            }
            foreach ($left as $key => $value) {
                if (! $this->sameJson($value, $right[$key])) {
                    return false;
                }
            }

            return true;
        }

        return $left === $right;
    }
}
