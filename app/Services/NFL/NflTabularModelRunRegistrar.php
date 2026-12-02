<?php

namespace App\Services\NFL;

use App\Models\ModelArtifact;
use App\Models\ModelRun;
use App\Services\ML\ModelArtifactRegistry;
use App\Services\Predictions\CanonicalPayloadHasher;
use App\Support\Sports\ExplicitOffsetInstant;
use App\Support\Sports\LegacyTimestampCarrier;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;
use WeakMap;

class NflTabularModelRunRegistrar
{
    private WeakMap $owned;

    public function __construct(private readonly NflTabularModelBundle $bundles, private readonly ModelArtifactRegistry $artifacts)
    {
        $this->owned = new WeakMap;
    }

    public function register(string $runDirectory, ?string $datasetPath = null): ModelArtifact
    {
        $prepared = $this->prepare($runDirectory, $datasetPath);

        return (new ModelRun)->getConnection()->transaction(fn (): ModelArtifact => $this->persistPrepared($prepared));
    }

    /** All bundle/JSON/hash/object work completes before SQL; no active row is published here. */
    public function prepare(string $runDirectory, ?string $datasetPath = null): PreparedNflModelRegistration
    {
        $connection = (new ModelRun)->getConnection();
        $originatingPdo = $connection->getPdo();
        if ($connection->transactionLevel() !== 0 || (new ModelArtifact)->getConnection() !== $connection) {
            throw new RuntimeException('NFL registration preparation requires a standalone coherent connection.');
        }
        $prepared = $this->bundles->create($runDirectory, $datasetPath);
        $datasetPath = $prepared['owned_dataset_path'];
        $manifest = $prepared['manifest'];
        $evaluation = $prepared['evaluation'];
        $artifactId = (string) $manifest['artifact_id'];
        $pythonModelRunId = (string) $manifest['model_run_id'];
        $modelRunId = Str::isUuid($pythonModelRunId) ? $pythonModelRunId : (string) Str::uuid();
        try {
            $reportedAt = ExplicitOffsetInstant::parse($manifest['generated_at'] ?? null);
            $startedAt = $reportedAt === null ? null : LegacyTimestampCarrier::forInstant($reportedAt);
            if ($startedAt === null) {
                throw new RuntimeException('NFL run generation requires an explicit real instant representable by its legacy timestamp carrier.');
            }
            if (ModelArtifact::query()->whereKey($artifactId)->exists() || ModelRun::query()->whereKey($modelRunId)->exists()) {
                throw new RuntimeException('This Python NFL tabular run is already registered.');
            }
            $attributes = [
                'id' => $modelRunId,
                'sport' => 'nfl',
                'run_type' => 'training',
                'model_version' => (string) $manifest['model_version'],
                'feature_version' => (string) $manifest['feature_schema_version'],
                'blend_version' => (string) ($manifest['blend_version'] ?? 'nfl-tabular-v1'),
                'config_hash' => (string) $manifest['config_hash'],
                'code_version' => filled($manifest['code_version'] ?? null)
                    ? substr((string) $manifest['code_version'], 0, 64)
                    : null,
                'parameters' => [
                    'seed' => $manifest['seed'] ?? null,
                    'source_hash' => $manifest['source_hash'] ?? null,
                    'feature_schema_hash' => $manifest['feature_schema_hash'],
                    'training_seasons' => $manifest['training_seasons'] ?? [],
                    'calibration_season' => $manifest['calibration_season'] ?? null,
                    'held_out_test_season' => $manifest['held_out_test_season'] ?? null,
                ],
                'status' => 'running',
                'started_at' => $startedAt,
                'metadata' => [
                    'python_model_run_id' => $pythonModelRunId,
                    'python_manifest' => $manifest,
                    'bundle_manifest' => $prepared['bundle'],
                ],
            ];
            $run = new ModelRun($attributes);
            $registration = $this->artifacts->prepareNflRegistration(
                id: $artifactId, trainingRun: $run, marketType: 'multi_market', modelType: 'nfl_tabular_bundle',
                modelVersion: (string) $manifest['model_version'], featureVersion: (string) $manifest['feature_schema_version'],
                datasetHash: (string) $manifest['dataset_hash'], artifactPath: $prepared['path'],
                metrics: ['champion_classifier' => $manifest['champion_classifier'] ?? null,
                    'final_holdout' => $evaluation['final_holdout'] ?? [], 'walk_forward' => data_get($evaluation, 'walk_forward.summary', [])],
                datasetPath: $datasetPath, evaluationReportPath: $prepared['owned_report_path'], storageExpectations: $prepared['storage_expectations'],
            );
            $carrier = new PreparedNflModelRegistration($registration, $attributes, $manifest, $evaluation);
            if ($connection->getPdo() !== $originatingPdo || $run->getConnection() !== $connection) {
                throw new RuntimeException('NFL registrar originating connection or PDO changed during preparation.');
            }
            $this->owned[$carrier] = ['connection' => $connection, 'pdo' => $originatingPdo,
                'payload_hash' => app(CanonicalPayloadHasher::class)->hash(get_object_vars($carrier))];

            return $carrier;
        } finally {
            // These are this call's local staging bytes only. Published immutable objects are never blindly deleted on SQL failure.
            File::deleteDirectory($prepared['temporary_directory']);
        }
    }

    public function assertPersisted(PreparedNflModelRegistration $prepared, array $artifactChanges): void
    {
        $owner = $this->owned[$prepared] ?? null;
        if ($owner === null || $owner['connection']->getPdo() !== $owner['pdo']
            || ! hash_equals($owner['payload_hash'], app(CanonicalPayloadHasher::class)->hash(get_object_vars($prepared)))) {
            throw new RuntimeException('NFL final registration acknowledgement lost its prepared owner.');
        }
        $this->artifacts->assertPreparedNflPersisted($prepared->registration, $artifactChanges);
    }

    public function assertArtifactCallback(PreparedNflModelRegistration $prepared, ModelArtifact $artifact, array $changes): void
    {
        $owner = $this->owned[$prepared] ?? null;
        if ($owner === null || $owner['connection']->getPdo() !== $owner['pdo']
            || ! hash_equals($owner['payload_hash'], app(CanonicalPayloadHasher::class)->hash(get_object_vars($prepared)))) {
            throw new RuntimeException('NFL artifact callback lost its prepared owner.');
        }
        $this->artifacts->assertPreparedNflArtifactCallback($prepared->registration, $artifact, $changes);
    }

    /** Current DB identity and unique target checks remain inside the caller-owned short transaction. */
    public function persistPrepared(PreparedNflModelRegistration $prepared): ModelArtifact
    {
        $owner = $this->owned[$prepared] ?? null;
        $connection = (new ModelRun)->getConnection();
        if ($owner === null || $connection !== $owner['connection'] || $connection->getPdo() !== $owner['pdo']
            || $connection->transactionLevel() < 1 || (new ModelArtifact)->getConnection() !== $connection
            || ! hash_equals($owner['payload_hash'], app(CanonicalPayloadHasher::class)->hash(get_object_vars($prepared)))
            || ModelRun::query()->whereKey($prepared->registration->trainingRunId)->lockForUpdate()->exists()
            || ModelArtifact::query()->whereKey($prepared->registration->artifactId)->lockForUpdate()->exists()) {
            throw new RuntimeException('NFL prepared registration identity changed or is already registered.');
        }
        $run = ModelRun::query()->create($prepared->trainingRunAttributes);
        if (! $run->exists || (string) $run->getKey() !== $prepared->registration->trainingRunId) {
            throw new RuntimeException('NFL training run creation was cancelled or reassigned.');
        }

        return $this->artifacts->persistPreparedNfl($prepared->registration, $run);
    }
}
