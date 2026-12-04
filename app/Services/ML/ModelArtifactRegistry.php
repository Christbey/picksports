<?php

namespace App\Services\ML;

use App\Models\ModelArtifact;
use App\Models\ModelRun;
use App\Services\MLB\MlbArtifactCohortSerializer;
use App\Services\MLB\MlbArtifactCohortState;
use App\Services\MLB\MlbModelRunAdmissionGuard;
use App\Services\MLB\MlbTabularDatasetAdmission;
use App\Services\MLB\MlbTabularDatasetProjector;
use App\Services\MLB\MlbTabularFiles;
use App\Services\MLB\MlbTabularJsonBudget;
use App\Services\MLB\MlbTabularSourceFence;
use App\Services\MLB\ValidatedMlbTabularBundle;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

class ModelArtifactRegistry
{
    private ?\WeakMap $preparedMlb = null;

    public function __construct(
        private readonly MlArtifactStorage $storage,
    ) {}

    public function newId(): string
    {
        return (string) Str::uuid();
    }

    /**
     * @param  array<string, mixed>  $metrics
     * @param  array<string, array{bytes: int, sha256: string}>|null  $storageExpectations
     */
    public function register(
        string $id,
        ModelRun $trainingRun,
        string $marketType,
        string $modelType,
        string $modelVersion,
        string $featureVersion,
        string $datasetHash,
        string $artifactPath,
        array $metrics,
        ?string $datasetPath = null,
        ?string $evaluationReportPath = null,
        ?array $storageExpectations = null,
    ): ModelArtifact {
        if ($modelType === 'mlb_tabular_bundle' && strtolower(trim((string) $trainingRun->sport)) === 'mlb') {
            throw new \RuntimeException('MLB tabular artifacts require the typed staged registrar and exact dataset evidence; direct generic registration is unsupported.');
        }
        if ($storageExpectations !== null) {
            if (count($storageExpectations) > 3) {
                throw new \RuntimeException('Bounded registration accepts at most three object descriptors.');
            }
            $expectedKinds = ['artifact'];
            if ($datasetPath !== null) {
                $expectedKinds[] = 'dataset';
            }
            if ($evaluationReportPath !== null) {
                $expectedKinds[] = 'report';
            }
            $actualKinds = array_keys($storageExpectations);
            sort($expectedKinds);
            sort($actualKinds);
            if ($actualKinds !== $expectedKinds) {
                throw new \RuntimeException('Bounded artifact registration requires exact expectations for every supplied path.');
            }
            foreach ($storageExpectations as $expected) {
                if (! is_array($expected) || count($expected) !== 2 || ! is_int($expected['bytes'] ?? null) || $expected['bytes'] < 0 || $expected['bytes'] > 1073741824
                    || ! is_string($expected['sha256'] ?? null) || preg_match('/^[a-f0-9]{64}$/D', $expected['sha256']) !== 1) {
                    throw new \RuntimeException('Bounded registration descriptor must contain exact bytes and SHA-256.');
                }
            }
            if ($datasetPath !== null && ! hash_equals($datasetHash, $storageExpectations['dataset']['sha256'])) {
                throw new \RuntimeException('Bounded dataset descriptor differs from its registered lineage.');
            }
        } elseif ($datasetPath !== null) {
            $this->assertSourceHash($datasetPath, $datasetHash, 'dataset');
        }

        $storedArtifact = $this->storage->storeArtifact($trainingRun, $id, $artifactPath, expectedBytes: $storageExpectations['artifact']['bytes'] ?? null, expectedSha256: $storageExpectations['artifact']['sha256'] ?? null);
        $storedDataset = $datasetPath !== null
            ? $this->storage->storeDataset($trainingRun, $id, $datasetPath, expectedBytes: $storageExpectations['dataset']['bytes'] ?? null, expectedSha256: $storageExpectations['dataset']['sha256'] ?? null)
            : null;
        $storedReport = $evaluationReportPath !== null
            ? $this->storage->storeReport($trainingRun, $id, $evaluationReportPath, expectedBytes: $storageExpectations['report']['bytes'] ?? null, expectedSha256: $storageExpectations['report']['sha256'] ?? null)
            : null;

        $artifact = ModelArtifact::query()->create([
            'id' => $id,
            'training_run_id' => $trainingRun->id,
            'sport' => $trainingRun->sport,
            'market_type' => $marketType,
            'model_type' => $modelType,
            'model_version' => $modelVersion,
            'feature_version' => $featureVersion,
            'dataset_hash' => $datasetHash,
            ...$this->datasetAttributes($storedDataset),
            ...$this->artifactAttributes($storedArtifact),
            'status' => 'challenger',
            'metrics' => $metrics,
            ...$this->reportAttributes($storedReport),
        ]);

        $trainingRun->forceFill([
            'artifact_path' => $storedArtifact->localPath,
            'artifact_hash' => $storedArtifact->sha256,
            'status' => 'completed',
            'completed_at' => now(),
            'metadata' => [
                ...(array) $trainingRun->metadata,
                'model_artifact_id' => $artifact->id,
                'inference_alias_path' => $this->absolutePath($artifactPath),
                'artifact_storage' => $this->storageMetadata($storedArtifact),
                'dataset_storage' => $storedDataset
                    ? $this->storageMetadata($storedDataset)
                    : null,
                'evaluation_report_storage' => $storedReport
                    ? $this->storageMetadata($storedReport)
                    : null,
            ],
        ])->save();

        return $artifact;
    }

    /** MLB-only staged entry. No row is created and no object becomes active here. */
    public function prepareMlbRegistration(
        string $id,
        ModelRun $trainingRun,
        string $marketType,
        string $modelType,
        string $modelVersion,
        string $featureVersion,
        string $datasetHash,
        string $artifactPath,
        array $metrics,
        string $datasetPath,
        ?string $evaluationReportPath = null,
        ?ValidatedMlbTabularBundle $validatedBundle = null,
    ): MlPreparedArtifactRegistration {
        if ($validatedBundle === null) {
            throw new \RuntimeException('MLB staging requires an opaque inspected bundle context.');
        }
        $validatedBundle->assertOwned();
        app(MlbArtifactCohortSerializer::class)->assertSupported($trainingRun->getConnection());
        $rawMetadata = $trainingRun->getAttributes()['metadata'] ?? null;
        if (is_string($rawMetadata)) {
            MlbTabularJsonBudget::decode($rawMetadata, 2097152, 100000);
        }
        $manifest = $validatedBundle->bundle['manifest'];
        if ($id !== $manifest['artifact_id'] || $datasetHash !== $manifest['dataset_hash']
            || $modelVersion !== $manifest['model_version'] || $featureVersion !== $manifest['feature_schema_version']
            || $trainingRun->config_hash !== $manifest['config_hash'] || $trainingRun->model_version !== $modelVersion
            || $trainingRun->feature_version !== $featureVersion
            || data_get($trainingRun->metadata, 'python_model_run_id') !== $manifest['model_run_id']
            || realpath($artifactPath) === false || realpath($artifactPath) !== realpath($validatedBundle->bundle['path'])
            || $evaluationReportPath === null || realpath($evaluationReportPath) !== realpath($validatedBundle->bundle['report_source_path'])) {
            throw new \RuntimeException('MLB staging identity does not match its inspected bundle context.');
        }
        $connection = $trainingRun->getConnection();
        if ($trainingRun->sport !== 'mlb' || $modelType !== 'mlb_tabular_bundle' || ! Str::isUuid($id)
            || ! Str::isUuid((string) $trainingRun->getKey()) || $connection->transactionLevel() !== 0
            || (new ModelArtifact)->getConnection()->getName() !== $connection->getName()) {
            throw new \RuntimeException('MLB artifact preparation requires owned UUIDs, coherent connection and no inherited SQL transaction.');
        }
        $proof = app(MlbTabularDatasetAdmission::class)->inspect($this->absolutePath($datasetPath));
        if (! hash_equals($proof['dataset_sha256'], $datasetHash)
            || app(MlbTabularDatasetProjector::class)->stableHash($proof) !== app(MlbTabularDatasetProjector::class)->stableHash($validatedBundle->admission)) {
            throw new \RuntimeException('MLB artifact dataset hash does not match its admitted source evidence.');
        }
        if ($validatedBundle->bytes > 268435456) {
            throw new \RuntimeException('MLB prepared archive exceeds the bounded storage limit.');
        }
        $reportEntry = $validatedBundle->bundle['bundle']['files']['evaluation.json'];
        $storedArtifact = $this->storage->storeArtifact($trainingRun, $id, $artifactPath,
            expectedBytes: $validatedBundle->bytes, expectedSha256: $validatedBundle->sha256);
        $storedDataset = $this->storage->storeDataset($trainingRun, $id, $validatedBundle->bundle['dataset_path'],
            expectedBytes: $proof['dataset_bytes'], expectedSha256: $datasetHash);
        $storedReport = $evaluationReportPath === null ? null : $this->storage->storeReport($trainingRun, $id, $validatedBundle->bundle['report_path'],
            expectedBytes: $reportEntry['bytes'], expectedSha256: $reportEntry['sha256']);
        if (! hash_equals($storedDataset->sha256, $datasetHash) || $storedDataset->size !== $proof['dataset_bytes']
            || ! hash_equals($storedArtifact->sha256, $validatedBundle->sha256) || $storedArtifact->size !== $validatedBundle->bytes
            || $storedReport === null || $storedReport->sha256 !== $validatedBundle->bundle['bundle']['files']['evaluation.json']['sha256']) {
            throw new \RuntimeException('MLB staged dataset changed after admission; owned staged objects remain unregistered.');
        }
        $metadata = [
            ...(array) $trainingRun->metadata,
            'mlb_tabular_admission' => MlbModelRunAdmissionGuard::envelope($trainingRun, $id, $proof, ['artifact_hash' => $storedArtifact->sha256, 'artifact_bytes' => $storedArtifact->size, 'dataset_hash' => $datasetHash,
                'manifest_sha256' => app(MlbTabularDatasetProjector::class)->stableHash($manifest),
                'evaluation_sha256' => $storedReport->sha256, 'evaluation_bytes' => $storedReport->size,
                'python_model_run_id' => $manifest['model_run_id'], 'feature_schema_hash' => $manifest['feature_schema_hash'],
                'execution_format' => $manifest['execution_format'], 'market_type' => $marketType]),
            'model_artifact_id' => $id,
            'artifact_storage' => $this->storageMetadata($storedArtifact),
            'dataset_storage' => $this->storageMetadata($storedDataset),
            'evaluation_report_storage' => $storedReport ? $this->storageMetadata($storedReport) : null,
        ];

        MlbTabularJsonBudget::inspect(json_encode($metadata, JSON_THROW_ON_ERROR), 2097152, 100000);
        MlbTabularJsonBudget::inspect(json_encode($metrics, JSON_THROW_ON_ERROR), 2097152, 50000);
        $prepared = new MlPreparedArtifactRegistration(
            (string) $trainingRun->getKey(), $id, $this->mlbRunContext($trainingRun),
            ['id' => $id, 'training_run_id' => $trainingRun->getKey(), 'sport' => 'mlb', 'market_type' => $marketType,
                'model_type' => $modelType, 'model_version' => $modelVersion, 'feature_version' => $featureVersion,
                'dataset_hash' => $datasetHash, ...$this->datasetAttributes($storedDataset), ...$this->artifactAttributes($storedArtifact),
                'status' => 'challenger', 'metrics' => $metrics, ...$this->reportAttributes($storedReport)],
            ['artifact_path' => $storedArtifact->localPath, 'artifact_hash' => $storedArtifact->sha256,
                'status' => 'completed', 'completed_at' => now(), 'metadata' => $metadata], $proof,
        );
        $this->preparedMlb ??= new \WeakMap;
        $this->preparedMlb[$prepared] = true;

        return $prepared;
    }

    public function assertPreparedMlbOwned(MlPreparedArtifactRegistration $prepared): void
    {
        if (! ($this->preparedMlb[$prepared] ?? false)) {
            throw new \RuntimeException('MLB prepared artifact owner changed or its descriptor is not owned.');
        }
    }

    public function insertPreparedMlbRun(MlPreparedArtifactRegistration $prepared, ModelRun $run): void
    {
        MlbModelRunAdmissionGuard::insert($this, $prepared, $run);
    }

    /** Database-only; preparation and source admission must finish before entering SQL. */
    public function persistPreparedMlb(MlPreparedArtifactRegistration $prepared, ModelRun $trainingRun): ModelArtifact
    {
        $connection = $trainingRun->getConnection();
        MlbTabularSourceFence::assertOwned($connection, $prepared->admission);
        MlbArtifactCohortSerializer::assertOwned($connection);
        app(MlbArtifactCohortState::class)->assertAddition($connection, $prepared->artifactAttributes['metrics']);
        if (! ($this->preparedMlb[$prepared] ?? false) || ! $trainingRun->exists || (string) $trainingRun->getKey() !== $prepared->trainingRunId
            || $trainingRun->sport !== 'mlb' || ! hash_equals($prepared->runContextHash, $this->mlbRunContext($trainingRun))
            || (new ModelArtifact)->getConnection()->getName() !== $connection->getName()
            || ModelArtifact::query()->whereKey($prepared->artifactId)->lockForUpdate()->exists()) {
            throw new \RuntimeException('MLB prepared artifact owner changed or its target UUID is already registered.');
        }
        $artifact = ModelArtifact::query()->create($prepared->artifactAttributes);
        $trainingRun->forceFill($prepared->runUpdates)->save();

        return $artifact;
    }

    private function mlbRunContext(ModelRun $run): string
    {
        return app(MlbTabularDatasetProjector::class)->stableHash([
            'id' => $run->getKey(), 'sport' => $run->sport, 'run_type' => $run->run_type,
            'model_version' => $run->model_version, 'feature_version' => $run->feature_version, 'blend_version' => $run->blend_version,
            'config_hash' => $run->config_hash, 'code_version' => $run->code_version, 'parameters' => $run->parameters,
        ]);
    }

    public function attachDataset(ModelArtifact $artifact, string $datasetPath): ModelArtifact
    {
        $this->assertSourceHash($datasetPath, $artifact->dataset_hash, 'dataset');

        if ($this->hasCanonicalObject($artifact->dataset_disk, $artifact->dataset_object_key)) {
            $this->materializeDataset($artifact);

            return $artifact->refresh();
        }

        $trainingRun = $this->trainingRun($artifact);
        $stored = $this->storage->storeDataset($trainingRun, $artifact->id, $datasetPath);

        $artifact->forceFill($this->datasetAttributes($stored))->save();
        $this->mergeRunStorageMetadata($trainingRun, 'dataset_storage', $stored);

        return $artifact->refresh();
    }

    public function attachEvaluationReport(ModelArtifact $artifact, string $reportPath): ModelArtifact
    {
        if (filled($artifact->evaluation_report_hash)) {
            $this->assertSourceHash(
                $reportPath,
                (string) $artifact->evaluation_report_hash,
                'evaluation report',
            );

            if ($this->hasCanonicalObject($artifact->evaluation_report_disk, $artifact->evaluation_report_object_key)) {
                $this->materializeEvaluationReport($artifact);

                return $artifact->refresh();
            }
        }

        $trainingRun = $this->trainingRun($artifact);
        $stored = $this->storage->storeReport($trainingRun, $artifact->id, $reportPath);

        $artifact->forceFill($this->reportAttributes($stored))->save();
        $this->mergeRunStorageMetadata($trainingRun, 'evaluation_report_storage', $stored);

        return $artifact->refresh();
    }

    public function materializeArtifact(ModelArtifact $artifact, bool $persistCachePath = true, ?int $maximumBytes = null): string
    {
        $expectedBytes = null;
        if ($maximumBytes !== null) {
            if (! is_int($artifact->artifact_size) || $artifact->artifact_size < 0 || $artifact->artifact_size > $maximumBytes || $maximumBytes < 0 || $maximumBytes > 1073741824) {
                throw new \RuntimeException('ML artifact lacks a supported bounded recorded byte length.');
            }
            $expectedBytes = $artifact->artifact_size;
        }
        if ($this->hasCanonicalObject($artifact->artifact_disk, $artifact->artifact_object_key)) {
            $path = $this->storage->materialize(
                disk: $artifact->artifact_disk,
                objectKey: $artifact->artifact_object_key,
                sha256: $artifact->artifact_hash,
                contentType: $artifact->artifact_content_type,
                expectedBytes: $expectedBytes,
            );

            if ($persistCachePath && $artifact->artifact_path !== $path) {
                $artifact->forceFill(['artifact_path' => $path])->save();
            }

            return $path;
        }

        if ($expectedBytes !== null) {
            $path = $this->absolutePath((string) $artifact->artifact_path);
            if (! hash_equals((string) $artifact->artifact_hash, MlbTabularFiles::hash($path, $expectedBytes))) {
                throw new \RuntimeException('Bounded legacy artifact hash does not match its registered content.');
            }

            return $path;
        }

        return $this->verifiedLegacyPath($artifact->artifact_path, $artifact->artifact_hash, 'artifact');
    }

    public function materializeDataset(ModelArtifact $artifact): string
    {
        if ($this->hasCanonicalObject($artifact->dataset_disk, $artifact->dataset_object_key)) {
            $path = $this->storage->materialize(
                disk: $artifact->dataset_disk,
                objectKey: $artifact->dataset_object_key,
                sha256: $artifact->dataset_hash,
                contentType: $artifact->dataset_content_type,
            );

            if ($artifact->dataset_path !== $path) {
                $artifact->forceFill(['dataset_path' => $path])->save();
            }

            return $path;
        }

        return $this->verifiedLegacyPath($artifact->dataset_path, $artifact->dataset_hash, 'dataset');
    }

    public function materializeEvaluationReport(ModelArtifact $artifact): string
    {
        if ($this->hasCanonicalObject($artifact->evaluation_report_disk, $artifact->evaluation_report_object_key)) {
            $path = $this->storage->materialize(
                disk: $artifact->evaluation_report_disk,
                objectKey: $artifact->evaluation_report_object_key,
                sha256: (string) $artifact->evaluation_report_hash,
                contentType: $artifact->evaluation_report_content_type,
            );

            if ($artifact->evaluation_report_path !== $path) {
                $artifact->forceFill(['evaluation_report_path' => $path])->save();
            }

            return $path;
        }

        return $this->verifiedLegacyPath(
            $artifact->evaluation_report_path,
            (string) $artifact->evaluation_report_hash,
            'evaluation report',
        );
    }

    public function archiveExisting(ModelArtifact $artifact): ModelArtifact
    {
        if ($this->hasCanonicalObject($artifact->artifact_disk, $artifact->artifact_object_key)) {
            $this->materializeArtifact($artifact);

            return $artifact->refresh();
        }

        $legacyPath = $this->verifiedLegacyPath($artifact->artifact_path, $artifact->artifact_hash, 'artifact');
        $trainingRun = $this->trainingRun($artifact);
        $stored = $this->storage->storeArtifact($trainingRun, $artifact->id, $legacyPath);

        $artifact->forceFill($this->artifactAttributes($stored))->save();
        $this->mergeRunStorageMetadata($trainingRun, 'artifact_storage', $stored);
        $trainingRun->forceFill([
            'artifact_path' => $stored->localPath,
            'artifact_hash' => $stored->sha256,
        ])->save();

        return $artifact->refresh();
    }

    public function forPath(string $path): ?ModelArtifact
    {
        $absolutePath = $this->absolutePath($path);
        $registeredPath = ModelArtifact::query()->where('artifact_path', $absolutePath)->first();

        if ($registeredPath instanceof ModelArtifact) {
            try {
                $this->materializeArtifact($registeredPath);
            } catch (\RuntimeException) {
                return null;
            }

            return $registeredPath->refresh();
        }

        if (! File::exists($absolutePath)) {
            $registeredAliasId = ModelArtifact::query()
                ->whereHas(
                    'trainingRun',
                    fn ($query) => $query->where('metadata->inference_alias_path', $absolutePath),
                )
                ->latest('created_at')
                ->value('id');

            $registeredAlias = $registeredAliasId === null
                ? null
                : ModelArtifact::query()->with('trainingRun')->find($registeredAliasId);

            if (! $registeredAlias instanceof ModelArtifact) {
                return null;
            }

            try {
                $this->materializeArtifact($registeredAlias);
            } catch (\RuntimeException) {
                return null;
            }

            return $registeredAlias->refresh();
        }

        return ModelArtifact::query()
            ->where('artifact_hash', hash_file('sha256', $absolutePath))
            ->first();
    }

    /**
     * @return array<string, mixed>
     */
    private function artifactAttributes(MlStoredObject $stored): array
    {
        return [
            'artifact_path' => $stored->localPath,
            'artifact_disk' => $stored->disk,
            'artifact_object_key' => $stored->objectKey,
            'artifact_uri' => $stored->uri,
            'artifact_hash' => $stored->sha256,
            'artifact_size' => $stored->size,
            'artifact_content_type' => $stored->contentType,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function datasetAttributes(?MlStoredObject $stored): array
    {
        return [
            'dataset_path' => $stored?->localPath,
            'dataset_disk' => $stored?->disk,
            'dataset_object_key' => $stored?->objectKey,
            'dataset_uri' => $stored?->uri,
            'dataset_size' => $stored?->size,
            'dataset_content_type' => $stored?->contentType,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function reportAttributes(?MlStoredObject $stored): array
    {
        return [
            'evaluation_report_path' => $stored?->localPath,
            'evaluation_report_disk' => $stored?->disk,
            'evaluation_report_object_key' => $stored?->objectKey,
            'evaluation_report_uri' => $stored?->uri,
            'evaluation_report_hash' => $stored?->sha256,
            'evaluation_report_size' => $stored?->size,
            'evaluation_report_content_type' => $stored?->contentType,
        ];
    }

    /**
     * @return array<string, int|string>
     */
    private function storageMetadata(MlStoredObject $stored): array
    {
        return [
            'disk' => $stored->disk,
            'object_key' => $stored->objectKey,
            'uri' => $stored->uri,
            'sha256' => $stored->sha256,
            'size' => $stored->size,
            'content_type' => $stored->contentType,
        ];
    }

    private function mergeRunStorageMetadata(
        ModelRun $trainingRun,
        string $key,
        MlStoredObject $stored,
    ): void {
        $trainingRun->forceFill([
            'metadata' => [
                ...(array) $trainingRun->metadata,
                $key => $this->storageMetadata($stored),
            ],
        ])->save();
    }

    private function trainingRun(ModelArtifact $artifact): ModelRun
    {
        $trainingRun = $artifact->trainingRun;
        if (! $trainingRun instanceof ModelRun) {
            throw new \RuntimeException("Training run not found for model artifact [{$artifact->id}].");
        }

        return $trainingRun;
    }

    private function verifiedLegacyPath(?string $path, string $sha256, string $kind): string
    {
        $absolutePath = $path ? $this->absolutePath($path) : '';
        if ($absolutePath === '' || ! File::exists($absolutePath)) {
            throw new \RuntimeException("Registered ML {$kind} is missing from local storage.");
        }

        $actualHash = hash_file('sha256', $absolutePath);
        if (! is_string($actualHash) || ! hash_equals($sha256, $actualHash)) {
            throw new \RuntimeException("Registered ML {$kind} failed SHA-256 verification.");
        }

        return $absolutePath;
    }

    private function hasCanonicalObject(?string $disk, ?string $objectKey): bool
    {
        return filled($disk) && filled($objectKey);
    }

    private function assertSourceHash(string $path, string $expectedHash, string $kind): void
    {
        $absolutePath = $this->absolutePath($path);
        if (! File::exists($absolutePath)) {
            throw new \RuntimeException("ML {$kind} source file not found: {$absolutePath}");
        }

        $actualHash = hash_file('sha256', $absolutePath);
        if (! is_string($actualHash) || ! hash_equals($expectedHash, $actualHash)) {
            throw new \RuntimeException("The ML {$kind} does not match the registered SHA-256.");
        }
    }

    private function absolutePath(string $path): string
    {
        return str_starts_with($path, '/') ? $path : base_path($path);
    }
}
