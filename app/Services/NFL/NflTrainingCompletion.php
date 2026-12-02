<?php

namespace App\Services\NFL;

use App\Models\ModelArtifact;
use App\Models\ModelRun;
use App\Models\ModelTrainingAttempt;
use App\Models\ModelTrainingWorker;
use App\Services\ML\FrozenTrainingFingerprint;
use App\Services\ML\LiveShadowEvidenceEvaluator;
use App\Services\ML\ModelPromotionEvaluator;
use App\Services\ML\RemoteTrainingPreparation;
use App\Services\ML\TrainingAttemptService;
use App\Services\Predictions\CanonicalPayloadHasher;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use WeakMap;

/** Instance-owned NFL preparation -> fresh credential/cycle/attempt -> DB-only pointer/receipt publication. */
final class NflTrainingCompletion
{
    private WeakMap $owned;

    public function __construct(
        private readonly NflTabularModelRunRegistrar $registrar,
        private readonly TrainingAttemptService $attempts,
        private readonly ModelPromotionEvaluator $promotion,
        private readonly LiveShadowEvidenceEvaluator $liveEvidence,
        private readonly CanonicalPayloadHasher $hashes,
    ) {
        $this->owned = new WeakMap;
    }

    /** Read-only bounded snapshot, not completion authority; every binding is rechecked at commit. */
    public function remoteSnapshot(ModelTrainingWorker $credential, string $cycleId, int $attemptId, string $owner, string $expectedHash): array
    {
        $connection = (new ModelRun)->getConnection();
        $this->standalone($connection);
        $worker = NflTrainingCompletionState::worker($connection, $credential->id);
        $abilities = NflTrainingCompletionState::decode($worker, 'abilities', 65536);
        $sports = NflTrainingCompletionState::decode($worker, 'sports', 65536);
        foreach ([$abilities, $sports] as $permissionList) {
            if (! array_is_list($permissionList) || count($permissionList) > 64) {
                throw new RuntimeException('NFL worker permission list shape is invalid.');
            }
            foreach ($permissionList as $permission) {
                if (! is_string($permission) || strlen($permission) > 128) {
                    throw new RuntimeException('NFL worker permission scalar is invalid.');
                }
            }
        }
        $this->assertWorker($credential, $worker, $abilities, $sports);
        $cycle = NflTrainingCompletionState::cycle($connection, $cycleId);
        $metadata = NflTrainingCompletionState::decode($cycle, 'metadata');
        NflTrainingCompletionState::decode($cycle, 'parameters', 65536);
        $this->specification($metadata);
        $this->remoteInputs($metadata);
        abort_unless(($metadata['remote_worker_id'] ?? null) === $worker->id, 404);
        $attempt = NflTrainingCompletionState::attempt($connection, $cycleId);
        $this->assertAttempt($attempt, $attemptId, $owner, true);
        NflTrainingCompletionState::decode($attempt, 'result');
        $uploads = NflTrainingCompletionState::uploads($connection, (int) $attempt->id);
        abort_unless(hash_equals($expectedHash, $this->outputHash($uploads)), 409, 'Conflicting training completion.');

        return compact('cycle', 'attempt', 'uploads', 'worker', 'abilities', 'sports', 'metadata');
    }

    public function complete(ModelRun $cycle, ModelTrainingAttempt $attempt, string $directory, string $datasetPath,
        string $outputHash, ?ModelTrainingWorker $credential = null, ?array $uploads = null): array
    {
        $connection = (new ModelRun)->getConnection();
        $this->standalone($connection);
        if ($cycle->id !== $attempt->cycle_run_id) {
            throw new RuntimeException('Training completion cycle does not match its attempt.');
        }
        if ($credential !== null) {
            $snapshot = $this->remoteSnapshot($credential, $cycle->id, (int) $attempt->id, $attempt->owner_token, $outputHash);
            $current = $snapshot['attempt'];
        } else {
            $persisted = NflTrainingCompletionState::cycle($connection, $cycle->id);
            $metadata = NflTrainingCompletionState::decode($persisted, 'metadata');
            if (($metadata['remote_worker_id'] ?? null) !== null) {
                throw new RuntimeException('NFL completion must bind its actual remote credential and uploads.');
            }
            $current = NflTrainingCompletionState::attempt($connection, $cycle->id);
            $this->assertAttempt($current, (int) $attempt->id, $attempt->owner_token, true);
        }
        if ($current->status === 'succeeded') {
            if (! hash_equals((string) $current->output_hash, $outputHash)) {
                throw new RuntimeException('Conflicting training completion.');
            }

            return NflTrainingCompletionState::decode($current, 'result');
        }
        $prepared = $this->prepare($cycle, $attempt, $directory, $datasetPath, $outputHash, $credential, $uploads);

        return $this->commit($prepared, $credential);
    }

    /** All file, JSON, fingerprint, bundle, report and object storage work is outside SQL. */
    public function prepare(ModelRun $input, ModelTrainingAttempt $attempt, string $directory, string $datasetPath,
        string $outputHash, ?ModelTrainingWorker $credential = null, ?array $uploads = null): PreparedNflTrainingCompletion
    {
        $connection = (new ModelRun)->getConnection();
        $this->standalone($connection);
        $originatingPdo = $connection->getPdo();
        if ($input->getConnection() !== $connection || $attempt->getConnection() !== $connection
            || $input->id !== $attempt->cycle_run_id || preg_match('/\A[a-f0-9]{64}\z/D', $outputHash) !== 1) {
            throw new RuntimeException('NFL completion cycle, attempt, digest or connection is invalid.');
        }
        $remote = $credential === null ? null : $this->remoteSnapshot($credential, $input->id, (int) $attempt->id, $attempt->owner_token, $outputHash);
        $cycle = $remote['cycle'] ?? NflTrainingCompletionState::cycle($connection, $input->id);
        $current = $remote['attempt'] ?? NflTrainingCompletionState::attempt($connection, $input->id);
        $metadata = $remote['metadata'] ?? NflTrainingCompletionState::decode($cycle, 'metadata');
        NflTrainingCompletionState::decode($cycle, 'parameters', 65536);
        if (($credential === null) !== (($metadata['remote_worker_id'] ?? null) === null)
            || ($credential !== null && ($uploads === null || $this->hashes->hash($uploads) !== $this->hashes->hash($remote['uploads'])))) {
            throw new RuntimeException('NFL completion must bind its actual remote credential and uploads.');
        }
        $this->assertAttempt($current, (int) $attempt->id, $attempt->owner_token, false);
        $specification = $this->specification($metadata);
        $callerMetadata = NflTrainingCompletionState::decode($input, 'metadata');
        foreach (['dataset_hash', 'training_fingerprint', 'training_specification', 'remote_worker_id', 'remote_inputs', 'remote_source_hash'] as $field) {
            if (($callerMetadata[$field] ?? null) !== ($metadata[$field] ?? null)) {
                throw new RuntimeException('NFL completion frozen caller binding changed.');
            }
        }
        $datasetHash = (string) ($metadata['dataset_hash'] ?? '');
        $fingerprint = (string) ($metadata['training_fingerprint'] ?? '');
        if (($specification['model_type'] ?? null) !== 'nfl_tabular_bundle'
            || $cycle->model_version !== ($specification['model_version'] ?? null)
            || $cycle->feature_version !== ($specification['feature_version'] ?? null)
            || preg_match('/\A[a-f0-9]{64}\z/D', $datasetHash) !== 1
            || ! hash_equals($fingerprint, FrozenTrainingFingerprint::capture($datasetHash, $specification))) {
            throw new RuntimeException('Frozen training completion inputs changed.');
        }
        $registration = $this->registrar->prepare($directory, $datasetPath);
        $manifest = $registration->manifest;
        if ($registration->registration->trainingRunId !== $current->python_run_id
            || ($manifest['dataset_hash'] ?? null) !== $datasetHash
            || ($manifest['model_version'] ?? null) !== $specification['model_version']
            || ($manifest['feature_schema_version'] ?? null) !== $specification['feature_version']
            || ($manifest['source_hash'] ?? null) !== app(RemoteTrainingPreparation::class)->sourceHash('nfl', (string) $specification['package_directory'])) {
            throw new RuntimeException('NFL prepared artifact differs from its frozen requested lineage.');
        }
        $cohort = $this->cohort($connection, false, true);
        $prototype = new ModelArtifact(['market_type' => 'multi_market', 'model_type' => 'nfl_tabular_bundle']);
        $decision = $this->promotion->evaluateReport($prototype, $registration->evaluation);
        $prepared = new PreparedNflTrainingCompletion($registration, $cycle->id, (int) $current->id,
            $current->owner_token, $current->python_run_id, $outputHash, $datasetHash, $fingerprint, $specification, $decision);
        $this->assertConnection($connection, $originatingPdo);
        $this->owned[$prepared] = ['connection' => $connection, 'pdo' => $originatingPdo,
            'payload_hash' => $this->hashes->hash(get_object_vars($prepared)),
            'cycle_raw' => $this->cycleBinding($cycle), 'frozen_cycle' => $this->frozenCycle($cycle, $metadata),
            'dataset_path' => $datasetPath, 'metadata' => $metadata, 'cohort' => $cohort,
            'worker_raw' => $remote === null ? null : $this->workerBinding($remote['worker']),
            'abilities' => $remote['abilities'] ?? null, 'sports' => $remote['sports'] ?? null,
            'uploads_hash' => $uploads === null ? null : $this->hashes->hash($uploads),
            'token_hash' => $credential?->getRawOriginal('token_hash')];

        return $prepared;
    }

    public function commit(PreparedNflTrainingCompletion $prepared, ?ModelTrainingWorker $credential = null): array
    {
        $owner = $this->owned[$prepared] ?? null;
        $connection = (new ModelRun)->getConnection();
        $this->standalone($connection);
        if ($owner === null || $owner['connection'] !== $connection || $owner['pdo'] !== $connection->getPdo()
            || ! hash_equals($owner['payload_hash'], $this->hashes->hash(get_object_vars($prepared)))) {
            throw new RuntimeException('NFL completion requires its exact owned prepared carrier and PDO.');
        }

        return $connection->transaction(function () use ($prepared, $credential, $owner, $connection): array {
            $this->assertConnection($connection, $owner['pdo']);
            $worker = $this->currentWorker($credential, $owner, $connection);
            $cycle = NflTrainingCompletionState::cycle($connection, $prepared->cycleId, true);
            $current = NflTrainingCompletionState::attempt($connection, $prepared->cycleId, true);
            $this->assertAttempt($current, $prepared->attemptId, $prepared->ownerToken, true);
            if ($current->status === 'succeeded') {
                if (! hash_equals((string) $current->output_hash, $prepared->outputHash)) {
                    throw new RuntimeException('Conflicting training completion.');
                }

                return NflTrainingCompletionState::decode($current, 'result');
            }
            if ($this->cycleBinding($cycle) !== $owner['cycle_raw'] || $current->python_run_id !== $prepared->pythonRunId) {
                throw new RuntimeException('NFL completion frozen cycle or latest attempt changed.');
            }
            if ($credential !== null && $this->hashes->hash(NflTrainingCompletionState::uploads($connection, $prepared->attemptId)) !== $owner['uploads_hash']) {
                throw new RuntimeException('NFL completion upload receipts changed after preparation.');
            }
            $cohort = $this->cohort($connection, true, false);
            if ($this->hashes->hash($cohort['raw']) !== $this->hashes->hash($owner['cohort']['raw'])) {
                throw new RuntimeException('NFL completion artifact cohort changed after preparation.');
            }
            $originalLease = $current->lease_expires_at?->toImmutable();
            $selected = $owner['cohort']['active_id'];
            $publishedChanges = null;
            $result = $this->attempts->completePreparedNfl($current, $prepared->outputHash, function () use ($prepared, $selected, $owner, $cycle, &$publishedChanges): array {
                $artifact = $this->registrar->persistPrepared($prepared->registration);
                $metrics = (array) $prepared->registration->registration->artifactAttributes['metrics'];
                $metrics['automation'] = ['weekly_training' => true, 'cycle_run_id' => $prepared->cycleId,
                    'training_fingerprint' => $prepared->fingerprint, 'dataset_hash' => $prepared->datasetHash,
                    'trained_at' => now()->toIso8601String()];
                $decision = $this->withLiveEvidence($artifact, $prepared->decision);
                $status = $decision['eligible'] ? 'promotion_eligible' : 'challenger';
                if ($selected === null && $status === 'promotion_eligible' && data_get($cycle->metadata, 'remote_worker_id') === null) {
                    $metrics['shadow_selection'] = ['active' => true, 'activated_at' => now()->toIso8601String(),
                        'deactivated_at' => null, 'deactivation_reason' => null,
                        'metadata' => ['reason' => 'offline_gates_passed', 'cycle_run_id' => $prepared->cycleId,
                            'training_fingerprint' => $prepared->fingerprint]];
                    $selected = $artifact->id;
                }
                $publishedChanges = ['metrics' => $metrics, 'status' => $status, 'promotion_criteria' => $decision['criteria'],
                    'promotion_decision' => $decision, 'promoted_at' => null];
                if ($artifact->forceFill($publishedChanges)->save() !== true) {
                    throw new RuntimeException('NFL prepared artifact decision persistence was cancelled.');
                }

                $this->registrar->assertArtifactCallback($prepared->registration, $artifact, $publishedChanges);

                // Preserve the actual verified remote input/cache path without restoring stale frozen metadata.
                $cycleMetadata = [...$owner['metadata'], 'dataset_path' => $owner['dataset_path'],
                    'artifact_id' => $artifact->id, 'model_run_id' => $prepared->pythonRunId, 'stage' => 'offline_promotion_evaluation'];
                NflTabularJsonBudget::inspect(json_encode($cycleMetadata, JSON_THROW_ON_ERROR), 2097152, 50000);
                if ($cycle->forceFill(['metadata' => $cycleMetadata])->save() !== true) {
                    throw new RuntimeException('NFL completion cycle metadata persistence was cancelled.');
                }

                return ['status' => 'completed', 'message' => 'NFL weekly challenger trained, registered, and evaluated.',
                    'cycle_run_id' => $prepared->cycleId, 'model_run_id' => $prepared->pythonRunId,
                    'artifact_id' => $artifact->id, 'dataset_hash' => $prepared->datasetHash,
                    'training_fingerprint' => $prepared->fingerprint, 'shadow_artifact_id' => $selected, 'artifact_status' => $status];
            });
            $this->currentWorker($credential, $owner, $connection);
            $finalCycle = NflTrainingCompletionState::cycle($connection, $prepared->cycleId, true);
            $finalMetadata = NflTrainingCompletionState::decode($finalCycle, 'metadata');
            $expectedFinalMetadata = [...$owner['metadata'], 'dataset_path' => $owner['dataset_path'], ...$result, 'stage' => 'completed'];
            if ($this->frozenCycle($finalCycle, $finalMetadata) !== $owner['frozen_cycle']
                || $this->hashes->hash($finalMetadata) !== $this->hashes->hash($expectedFinalMetadata)) {
                throw new RuntimeException('NFL completion frozen cycle changed before its final commit.');
            }
            if ($originalLease === null || ! $originalLease->isFuture()) {
                throw new RuntimeException('NFL completion running lease expired before final commit.');
            }
            $finalAttempt = NflTrainingCompletionState::attempt($connection, $prepared->cycleId, true);
            if ((int) $finalAttempt->id !== $prepared->attemptId || $finalAttempt->owner_token !== $prepared->ownerToken
                || $finalAttempt->python_run_id !== $prepared->pythonRunId || $finalAttempt->status !== 'succeeded'
                || $finalAttempt->completed_at === null || $finalCycle->status !== 'completed' || $finalCycle->completed_at === null
                || ! hash_equals((string) $finalAttempt->output_hash, $prepared->outputHash)
                || $this->hashes->hash(NflTrainingCompletionState::decode($finalAttempt, 'result')) !== $this->hashes->hash($result)
                || ! ModelArtifact::query()->whereKey($prepared->registration->registration->artifactId)
                    ->where('training_run_id', $prepared->pythonRunId)->where('sport', 'nfl')->where('model_type', 'nfl_tabular_bundle')
                    ->where('dataset_hash', $prepared->datasetHash)->where('status', $result['artifact_status'])->exists()) {
                throw new RuntimeException('NFL completion final receipt or artifact pointer changed.');
            }
            if ($publishedChanges === null) {
                throw new RuntimeException('NFL final acknowledgement is missing its actual persisted decision.');
            }
            $this->registrar->assertPersisted($prepared->registration, $publishedChanges);
            if (! $originalLease->isFuture() || ! hash_equals($owner['payload_hash'], $this->hashes->hash(get_object_vars($prepared)))) {
                throw new RuntimeException('NFL final completion lease or prepared payload changed before acknowledgement.');
            }
            $this->assertConnection($connection, $owner['pdo']);

            return $result;
        });
    }

    private function standalone(Connection $connection): void
    {
        if ($connection->transactionLevel() !== 0) {
            throw new RuntimeException('NFL completion preparation/entry cannot inherit SQL transactions.');
        }
        $this->assertConnection($connection, $connection->getPdo());
    }

    private function assertConnection(Connection $connection, object $pdo): void
    {
        if (DB::connection() !== $connection) {
            throw new RuntimeException('NFL completion default attempt coordinator resolved a different connection.');
        }
        foreach ([new ModelRun, new ModelTrainingAttempt, new ModelArtifact, new ModelTrainingWorker] as $model) {
            if ($model->getConnection() !== $connection || $connection->getPdo() !== $pdo) {
                throw new RuntimeException('NFL completion target connection or PDO changed.');
            }
        }
    }

    private function assertAttempt(ModelTrainingAttempt $attempt, int $id, string $owner, bool $replay): void
    {
        abort_unless((int) $attempt->id === $id && hash_equals($attempt->owner_token, $owner), 409, 'Stale training attempt.');
        abort_unless($replay && $attempt->status === 'succeeded'
            || $attempt->status === 'running' && $attempt->lease_expires_at?->isFuture(), 409, 'Training attempt is no longer active.');
    }

    private function assertWorker(ModelTrainingWorker $credential, ModelTrainingWorker $worker, array $abilities, array $sports): void
    {
        abort_unless(hash_equals((string) $worker->token_hash, (string) $credential->getRawOriginal('token_hash'))
            && $worker->revoked_at === null && $worker->expires_at?->isFuture(), 401);
        abort_unless(in_array('training:complete', $abilities, true) && in_array('nfl', $sports, true), 403);
    }

    private function currentWorker(?ModelTrainingWorker $credential, array $owner, Connection $connection): ?ModelTrainingWorker
    {
        if (($credential === null) !== ($owner['worker_raw'] === null)) {
            throw new RuntimeException('NFL completion credential identity changed.');
        }
        if ($credential === null) {
            return null;
        }
        $worker = NflTrainingCompletionState::worker($connection, $credential->id, true);
        abort_unless($this->workerBinding($worker) === $owner['worker_raw']
            && hash_equals((string) $credential->getRawOriginal('token_hash'), (string) $owner['token_hash']), 401);
        $this->assertWorker($credential, $worker, $owner['abilities'], $owner['sports']);

        return $worker;
    }

    private function workerBinding(ModelTrainingWorker $worker): array
    {
        return array_intersect_key($worker->getAttributes(), array_flip(['id', 'token_hash', 'abilities', 'sports', 'expires_at', 'revoked_at']));
    }

    private function cycleBinding(ModelRun $cycle): array
    {
        return array_intersect_key($cycle->getAttributes(), array_flip(['id', 'sport', 'run_type', 'model_version', 'feature_version', 'blend_version', 'config_hash', 'code_version', 'parameters', 'metadata', 'status']));
    }

    private function frozenCycle(ModelRun $cycle, array $metadata): string
    {
        $fields = $cycle->only(['id', 'sport', 'run_type', 'model_version', 'feature_version', 'blend_version', 'config_hash', 'code_version']);
        $fields['frozen_metadata'] = array_intersect_key($metadata, array_flip(['dataset_hash', 'training_fingerprint', 'training_specification', 'remote_worker_id', 'remote_inputs', 'remote_source_hash']));

        return $this->hashes->hash($fields);
    }

    private function specification(array $metadata): array
    {
        $specification = $metadata['training_specification'] ?? null;
        if (! is_array($specification) || array_is_list($specification) || count($specification) > 64) {
            throw new RuntimeException('NFL frozen training specification shape is invalid.');
        }
        foreach (['model_type', 'model_version', 'feature_version', 'schema_path', 'package_directory'] as $field) {
            $value = $specification[$field] ?? null;
            if (! is_string($value) || $value === '' || strlen($value) > 4096) {
                throw new RuntimeException('NFL frozen training specification scalar is invalid.');
            }
        }
        $command = $specification['python_command'] ?? null;
        if (! is_array($command) || ! array_is_list($command) || $command === [] || count($command) > 16
            || ! is_bool($specification['tune'] ?? null) || ! is_bool($specification['explain'] ?? null)) {
            throw new RuntimeException('NFL frozen training process specification is invalid.');
        }
        foreach ($command as $argument) {
            if (! is_string($argument) || $argument === '' || strlen($argument) > 4096) {
                throw new RuntimeException('NFL frozen training process scalar is invalid.');
            }
        }

        return $specification;
    }

    private function remoteInputs(array $metadata): void
    {
        $inputs = $metadata['remote_inputs'] ?? null;
        if (! is_array($inputs) || count($inputs) !== 2) {
            throw new RuntimeException('NFL remote input descriptor shape is invalid.');
        }
        foreach (['schema' => 65536, 'dataset' => 67108864] as $kind => $maximum) {
            $descriptor = $inputs[$kind] ?? null;
            if (! is_array($descriptor) || count($descriptor) !== 4 || ! is_int($descriptor['bytes'] ?? null)
                || $descriptor['bytes'] < 1 || $descriptor['bytes'] > $maximum) {
                throw new RuntimeException('NFL remote input byte descriptor is invalid.');
            }
            foreach (['disk' => 255, 'object_key' => 4096, 'sha256' => 64] as $field => $limit) {
                if (! is_string($descriptor[$field] ?? null) || $descriptor[$field] === '' || strlen($descriptor[$field]) > $limit) {
                    throw new RuntimeException('NFL remote input scalar descriptor is invalid.');
                }
            }
            if (preg_match('/\A[a-f0-9]{64}\z/D', $descriptor['sha256']) !== 1) {
                throw new RuntimeException('NFL remote input digest descriptor is invalid.');
            }
        }
        if (! is_string($metadata['remote_source_hash'] ?? null) || preg_match('/\A[a-f0-9]{64}\z/D', $metadata['remote_source_hash']) !== 1) {
            throw new RuntimeException('NFL remote source digest is invalid.');
        }
    }

    private function outputHash(array $uploads): string
    {
        $digest = hash_init('sha256');
        foreach ($uploads as $upload) {
            hash_update($digest, $upload['path']."\0".$upload['sha256']."\0".$upload['bytes']."\n");
        }

        return hash_final($digest);
    }

    private function withLiveEvidence(ModelArtifact $artifact, array $decision): array
    {
        $live = $this->liveEvidence->evaluate($artifact, $decision['eligible_markets']);
        $decision['live_shadow_evidence'] = $live;
        $decision['criteria']['live_shadow'] = $live['criteria'];
        $decision['promoted_markets'] = $decision['requested_markets'] = [];
        foreach ($decision['markets'] as $market => $item) {
            $passed = (bool) data_get($live, "markets.{$market}.passed", false);
            $decision['markets'][$market]['checks']['live_shadow_evidence'] = $passed;
            $decision['markets'][$market]['promotion_ready'] = $item['eligible'] && $passed;
            $decision['markets'][$market]['promoted'] = false;
            $decision['checks'][$market.'.live_shadow_evidence'] = $passed;
        }

        return $decision;
    }

    private function cohort(Connection $connection, bool $lock, bool $decode): array
    {
        $driver = $connection->getDriverName();
        if ($driver === 'mysql' && $lock) {
            $isolation = $connection->selectOne('SELECT @@SESSION.transaction_isolation AS isolation_level');
            if (strtoupper((string) $isolation->isolation_level) !== 'REPEATABLE-READ') {
                throw new RuntimeException('NFL completion cohort locking requires MySQL repeatable read.');
            }
        } elseif ($driver !== 'sqlite' && $driver !== 'mysql') {
            throw new RuntimeException('NFL completion cohort SQL engine is unsupported.');
        }
        $length = $driver === 'mysql' ? 'COALESCE(OCTET_LENGTH(metrics), 0)' : 'COALESCE(length(CAST(metrics AS BLOB)), 0)';
        $query = $connection->table('model_artifacts')->useWritePdo()->where('sport', 'nfl')->where('model_type', 'nfl_tabular_bundle');
        $preflight = (clone $query)->select(['id', 'status', 'updated_at', 'created_at'])->selectRaw($length.' AS metrics_bytes')->orderByDesc('updated_at')->orderByDesc('created_at')->orderBy('id')->limit(1001);
        if ($lock) {
            $preflight->lockForUpdate();
        }
        $rows = $preflight->get();
        if ($rows->count() > 1000 || $rows->sum('metrics_bytes') > 2097152 || $rows->contains(fn ($row) => $row->metrics_bytes > 262144)) {
            throw new RuntimeException('NFL completion cohort exceeds its reviewed scalar/metadata capacity.');
        }
        $bodies = [];
        $total = 0;
        foreach ($rows->chunk(10) as $batch) {
            $selected = (clone $query)->select(['id', 'metrics'])->whereIn('id', $batch->pluck('id'))->whereRaw($length.' <= 262144')->get();
            if ($selected->count() !== $batch->count()) {
                throw new RuntimeException('NFL completion cohort changed during bounded metadata admission.');
            }
            foreach ($selected as $row) {
                $total += strlen((string) $row->metrics);
                if ($total > 2097152) {
                    throw new RuntimeException('NFL completion cohort grew beyond its metadata capacity.');
                }
                $bodies[$row->id] = $row->metrics;
            }
        }
        $raw = [];
        $active = null;
        foreach ($rows as $row) {
            $metrics = $bodies[$row->id];
            $raw[] = ['id' => $row->id, 'status' => $row->status, 'updated_at' => $row->updated_at, 'created_at' => $row->created_at, 'metrics' => $metrics];
            if ($decode) {
                $parsed = $metrics === null ? [] : NflTabularJsonBudget::decode($metrics, 262144, 50000);
                if ($active === null && in_array($row->status, ['challenger', 'promotion_eligible'], true) && data_get($parsed, 'shadow_selection.active') === true) {
                    $active = $row->id;
                }
            }
        }

        return ['raw' => $raw, 'active_id' => $active];
    }
}
