<?php

namespace App\Services\ML;

use App\Models\ModelRun;
use App\Models\ModelTrainingAttempt;
use App\Models\ModelTrainingTransferSlot;
use App\Models\ModelTrainingUpload;
use App\Models\ModelTrainingWorker;
use App\Services\MLB\MlbArtifactCohortSerializer;
use App\Services\MLB\MlbTabularFeatureSchema;
use App\Services\MLB\MlbTabularFiles;
use App\Services\MLB\MlbTabularJsonBudget;
use App\Services\MLB\MlbTabularModelBundle;
use App\Services\MLB\MlbTrainingCompletion;
use App\Services\MLB\MlbTrainingCompletionState;
use App\Services\NFL\NflTabularFeatureSchema;
use App\Services\NFL\NflTabularFiles;
use App\Services\NFL\NflTabularJsonBudget;
use App\Services\NFL\NflTrainingCompletionState;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

class RemoteTrainingService
{
    public function __construct(
        private readonly TrainingAttemptService $attempts,
        private readonly MlArtifactStorage $storage,
        private readonly WeeklyChallengerTrainingService $training,
    ) {}

    /** @return list<array{cycle_id:string,sport:string}> */
    public function tasks(ModelTrainingWorker $worker): array
    {
        return ModelRun::query()->select(['id', 'sport'])->where('run_type', 'weekly_training_cycle')
            ->where('metadata->remote_worker_id', $worker->id)->whereIn('sport', $worker->sports)
            ->whereIn('status', ['running', 'failed'])
            ->whereDoesntHave('trainingAttempts', fn ($query) => $query
                ->where('attempt_number', '>=', max(1, (int) config('ml.training.maximum_attempts', 3)))
                ->whereIn('status', ['failed', 'abandoned']))->orderBy('started_at')->limit(50)
            ->get()->map(fn (ModelRun $cycle): array => ['cycle_id' => $cycle->id, 'sport' => $cycle->sport])->all();
    }

    /** @return array<string, mixed> */
    public function claim(ModelTrainingWorker $worker, string $cycleId): array
    {
        $result = $this->within($worker, $cycleId, null, null, function (ModelRun $cycle) use ($cycleId): array {
            $specification = (array) data_get($cycle->metadata, 'training_specification');
            $latest = $cycle->trainingAttempts()->orderByDesc('attempt_number')->lockForUpdate()->first();
            if ($latest?->status === 'succeeded') {
                return ['status' => 'completed', 'result' => $latest->result];
            }
            // Lost claim replies may be retried without allocating another attempt.
            try {
                $attempt = $latest?->status === 'running' && $latest->lease_expires_at->isFuture()
                ? $latest
                : $this->attempts->claim($cycleId, (int) $specification['timeout_seconds'] + 600);
            } catch (RuntimeException) {
                // Commit expired-attempt/exhaustion receipts before reporting refusal.
                return ['refused' => true];
            }

            return [
                'cycle_id' => $cycleId, 'sport' => $cycle->sport, 'attempt_id' => $attempt->id,
                'owner_token' => $attempt->owner_token, 'run_id' => $attempt->python_run_id,
                'lease_expires_at' => $attempt->lease_expires_at->toIso8601String(),
                'dataset' => $this->publicInput($cycle, 'dataset'),
                'schema' => $this->publicInput($cycle, 'schema'),
                'source_hash' => data_get($cycle->metadata, 'remote_source_hash'),
                'telemetry_sequence' => (int) (config('ml.monitoring.enabled', false) ? DB::table('model_training_progress')->where('attempt_id', $attempt->id)->value('sequence') : 0),
                'options' => [
                    'threads' => (int) $specification['threads'], 'timeout_seconds' => (int) $specification['timeout_seconds'],
                    'tune' => (bool) $specification['tune'], 'explain' => (bool) $specification['explain'],
                ],
            ];
        }, ability: 'claim');
        if (isset($result['refused'])) {
            throw new RuntimeException('Training claim refused.');
        }

        return $result;
    }

    public function input(ModelTrainingWorker $worker, string $cycleId, int $attemptId, string $owner, string $kind): string
    {
        abort_unless(in_array($kind, ['dataset', 'schema'], true), 404);
        $descriptor = $this->within($worker, $cycleId, $attemptId, $owner,
            fn (ModelRun $cycle): array => (array) data_get($cycle->metadata, 'remote_inputs.'.$kind), ability: 'read');

        abort_unless(is_int($descriptor['bytes'] ?? null) && $descriptor['bytes'] >= 0
            && $descriptor['bytes'] <= (int) config('ml.remote.maximum_input_bytes'), 413, 'Training input exceeds the configured transfer budget.');

        return $this->materialize($descriptor);
    }

    /** The caller supplies a raw request stream. No client filenames become storage paths. */
    public function upload(ModelTrainingWorker $worker, string $cycleId, int $attemptId, string $owner, string $path, string $expectedHash, mixed $stream, int $expectedBytes): array
    {
        abort_unless(strlen($path) <= 191 && preg_match('~\A(?:[A-Za-z0-9_-][A-Za-z0-9_.-]*|(?:models|calibrators|explanations|tuning)/[A-Za-z0-9_-][A-Za-z0-9_.-]*)\z~', $path) === 1
            && preg_match('/\A[a-f0-9]{64}\z/', $expectedHash) === 1, 422);
        abort_unless($expectedBytes >= 0 && $expectedBytes <= $this->fileLimit($path), 413);
        $sport = $this->uploadSport($cycleId);
        $mlb = $sport === 'mlb';
        $connection = DB::connection();
        $pdo = $connection->getPdo();
        if ($connection->transactionLevel() !== 0 || $worker->getConnection() !== $connection
            || (new ModelRun)->getConnection() !== $connection) {
            throw new RuntimeException('Upload staging requires a standalone coherent connection.');
        }
        $slot = $this->reserve($worker, $cycleId, $attemptId, $owner, $path, $expectedHash, $expectedBytes, $mlb, ! $mlb);
        $temporary = rtrim((string) config('ml.remote.staging_directory'), '/').'/'.$slot->owner_token;
        File::ensureDirectoryExists($temporary, 0700, true);
        try {
            $local = $temporary.'/upload';
            $output = fopen($local, 'xb');
            if (! is_resource($output) || ! is_resource($stream)) {
                throw new RuntimeException('Unable to read artifact transfer.');
            }
            $bytes = 0;
            $hash = hash_init('sha256');
            try {
                while (! feof($stream)) {
                    $chunk = fread($stream, 1_048_576);
                    if ($chunk === false) {
                        throw new RuntimeException('Unable to read artifact transfer.');
                    }
                    $bytes += strlen($chunk);
                    abort_if($bytes > $expectedBytes, 413);
                    // A replaced/expired transfer cannot keep consuming staging space.
                    abort_unless(ModelTrainingTransferSlot::query()->whereKey($worker->id)
                        ->where('owner_token', $slot->owner_token)->where('expires_at', '>', now())->exists(), 409);
                    hash_update($hash, $chunk);
                    if (fwrite($output, $chunk) !== strlen($chunk)) {
                        throw new RuntimeException('Unable to stage artifact transfer.');
                    }
                }
            } finally {
                fclose($output);
            }
            chmod($local, 0600);
            abort_unless($bytes === $expectedBytes && hash_equals($expectedHash, hash_final($hash)), 422, 'Artifact hash or size mismatch.');

            // Check the current owner/slot and exact receipt BEFORE any new object write.
            $existing = $this->within($worker, $cycleId, $attemptId, $owner, function (ModelRun $cycle) use ($sport, $slot, $attemptId, $path, $bytes, $expectedHash): ?array {
                abort_unless($cycle->sport === $sport, 409, 'Upload sport binding changed.');
                $this->assertUploadSlot($slot, $attemptId);

                return $this->existingUpload($attemptId, $path, $expectedHash, $bytes);
            }, ability: 'upload', boundedMlb: $mlb, boundedNfl: ! $mlb);
            if ($existing !== null) {
                return $existing;
            }
            if ($connection !== DB::connection() || $connection->getPdo() !== $pdo || $connection->transactionLevel() !== 0) {
                throw new RuntimeException('Upload staging original connection or PDO changed.');
            }
            $staged = $this->stageUpload($local, $attemptId, $expectedHash, $slot->owner_token);

            return $this->within($worker, $cycleId, $attemptId, $owner, function (ModelRun $cycle, ModelTrainingAttempt $attempt) use ($worker, $cycleId, $owner, $mlb, $sport, $connection, $pdo, $attemptId, $path, $bytes, $expectedHash, $staged, $slot): array {
                abort_unless($cycle->sport === $sport, 409, 'Upload sport binding changed.');
                if (DB::connection() !== $connection || $connection->getPdo() !== $pdo) {
                    throw new RuntimeException('Upload publication original PDO changed.');
                }
                $this->assertUploadSlot($slot, $attemptId);
                $existing = $this->existingUpload($attemptId, $path, $expectedHash, $bytes);
                if ($existing !== null) {
                    return $existing;
                }
                $uploads = ModelTrainingUpload::query()->where('attempt_id', $attemptId);
                abort_if((clone $uploads)->count() >= (int) config('ml.remote.maximum_files')
                    || (clone $uploads)->sum('bytes') + $bytes > (int) config('ml.remote.maximum_total_bytes'), 413);
                abort_unless($attempt->lease_expires_at->isFuture(), 409, 'Training attempt expired during transfer.');
                $attributes = ['attempt_id' => $attemptId, 'path' => $path, 'disk' => $staged['disk'],
                    'object_key' => $staged['key'], 'sha256' => $expectedHash, 'bytes' => $bytes];
                $created = ModelTrainingUpload::query()->create($attributes);
                if (! $created->exists || $created->getKey() === null) {
                    throw new RuntimeException('Upload pointer publication was cancelled.');
                }
                $actual = ModelTrainingUpload::query()->whereKey($created->getKey())->select(['id', ...array_keys($attributes)]);
                foreach ($attributes as $field => $value) {
                    $actual->where($field, $value);
                    if (is_string($value)) {
                        $column = $connection->getQueryGrammar()->wrap($field);
                        $length = $connection->getDriverName() === 'mysql' ? 'OCTET_LENGTH('.$column.')' : 'length(CAST('.$column.' AS BLOB))';
                        $actual->whereRaw($length.' <= ?', [strlen($value)]);
                    }
                }
                $persisted = $actual->lockForUpdate()->first();
                if ($persisted === null) {
                    throw new RuntimeException('Upload pointer acknowledgement changed.');
                }
                foreach ($attributes as $field => $value) {
                    if ($persisted->getAttribute($field) !== $value) {
                        throw new RuntimeException('Upload persisted pointer differs from its owned bytes.');
                    }
                }
                $this->assertUploadSlot($slot, $attemptId);
                abort_unless($attempt->lease_expires_at->isFuture(), 409, 'Training attempt expired before upload acknowledgement.');
                if (DB::connection() !== $connection || $connection->getPdo() !== $pdo) {
                    throw new RuntimeException('Upload final acknowledgement PDO changed.');
                }

                return $this->within($worker, $cycleId, $attemptId, $owner, function (ModelRun $freshCycle) use ($sport, $connection, $pdo, $slot, $attemptId, $path, $expectedHash, $bytes): array {
                    abort_unless($freshCycle->sport === $sport, 409, 'Upload sport binding changed before acknowledgement.');
                    $this->assertUploadSlot($slot, $attemptId);
                    if (DB::connection() !== $connection || $connection->getPdo() !== $pdo) {
                        throw new RuntimeException('Upload final fresh credential fence changed its PDO.');
                    }

                    return ['path' => $path, 'sha256' => $expectedHash, 'bytes' => $bytes];
                }, ability: 'upload', boundedMlb: $mlb, boundedNfl: ! $mlb);
            }, ability: 'upload', boundedMlb: $mlb, boundedNfl: ! $mlb);
        } finally {
            File::deleteDirectory($temporary);
            DB::transaction(function () use ($slot): void {
                DB::table('model_training_transfer_budgets')->where('id', 1)->lockForUpdate()->first();
                ModelTrainingTransferSlot::query()->whereKey($slot->worker_id)->where('owner_token', $slot->owner_token)
                    ->update(['reserved_bytes' => 0, 'expires_at' => now()]);
            });
        }
    }

    /** @return array<string, mixed> */
    public function complete(ModelTrainingWorker $worker, string $cycleId, int $attemptId, string $owner, string $expectedHash): array
    {
        $connection = (new ModelRun)->getConnection();
        $length = $connection->getDriverName() === 'mysql' ? 'OCTET_LENGTH(sport)' : 'length(CAST(sport AS BLOB))';
        $routing = $connection->table('model_runs')->useWritePdo()->where('id', $cycleId)
            ->selectRaw('CASE WHEN '.$length.' <= 16 THEN sport ELSE NULL END AS sport')->first();
        abort_unless($routing !== null && $routing->sport !== null, 404);
        if ($routing->sport === 'mlb') {
            return $this->completeMlb($worker, $cycleId, $attemptId, $owner, $expectedHash);
        }

        return $this->completeNfl($worker, $cycleId, $attemptId, $owner, $expectedHash);
    }

    /** External object/JSON staging never inherits the credential/cycle SQL locks. */
    private function completeNfl(ModelTrainingWorker $worker, string $cycleId, int $attemptId, string $owner, string $expectedHash): array
    {
        $snapshot = $this->training->remoteNflCompletionSnapshot($worker, $cycleId, $attemptId, $owner, $expectedHash);
        $cycle = $snapshot['cycle'];
        $attempt = $snapshot['attempt'];
        if ($attempt->status === 'succeeded') {
            abort_unless(hash_equals((string) $attempt->output_hash, $expectedHash), 409, 'Conflicting training completion.');

            return NflTrainingCompletionState::decode($attempt, 'result');
        }

        return app(RemoteTrainingCompletionBudget::class)->run(
            fn (): array => $this->completeNflAdmitted($worker, $cycleId, $attemptId, $owner, $expectedHash, $snapshot),
        );
    }

    private function completeNflAdmitted(ModelTrainingWorker $worker, string $cycleId, int $attemptId, string $owner, string $expectedHash, array $snapshot): array
    {
        $cycle = $snapshot['cycle'];
        $attempt = $snapshot['attempt'];
        $metadata = $snapshot['metadata'];
        $this->assertInputBudget($metadata);
        $specification = $metadata['training_specification'];
        $uploads = collect(array_map(static fn (array $row): object => (object) $row, $snapshot['uploads']));
        foreach ($uploads as $upload) {
            abort_if($upload->bytes > $this->fileLimit($upload->path), 413);
        }
        $manifestUpload = $uploads->firstWhere('path', 'manifest.json');
        abort_unless($manifestUpload && $manifestUpload->bytes <= 2097152, 422, 'Missing or oversized artifact manifest.');
        $manifestPath = $this->storage->materialize($manifestUpload->disk, $manifestUpload->object_key, $manifestUpload->sha256, expectedBytes: $manifestUpload->bytes);
        $rawManifest = file_get_contents($manifestPath, false, null, 0, $manifestUpload->bytes + 1);
        abort_unless(is_string($rawManifest) && strlen($rawManifest) === $manifestUpload->bytes
            && hash_equals($manifestUpload->sha256, hash('sha256', $rawManifest)), 422, 'NFL manifest bytes changed.');
        $manifest = NflTabularJsonBudget::decode($rawManifest, 2097152, 50000);
        abort_unless(is_array($manifest) && ! array_is_list($manifest) && is_array($manifest['artifacts'] ?? null)
            && ! array_is_list($manifest['artifacts']) && count($manifest['artifacts']) <= (int) config('ml.remote.maximum_files') - 1, 422, 'Invalid artifact inventory.');
        $declared = array_keys($manifest['artifacts']);
        sort($declared);
        abort_unless($declared === $uploads->pluck('path')->reject(fn (string $path): bool => $path === 'manifest.json')->values()->all(), 422, 'Incomplete artifact inventory.');
        foreach ($uploads as $upload) {
            if ($upload->path !== 'manifest.json') {
                $entry = $manifest['artifacts'][$upload->path] ?? null;
                abort_unless(is_array($entry) && ($entry['sha256'] ?? null) === $upload->sha256
                    && ($entry['bytes'] ?? null) === $upload->bytes, 422, 'Artifact inventory mismatch.');
            }
        }
        $temporary = $this->temporaryDirectory();
        try {
            foreach ($uploads as $upload) {
                $source = $this->storage->materialize($upload->disk, $upload->object_key, $upload->sha256, expectedBytes: $upload->bytes);
                File::ensureDirectoryExists(dirname($temporary.'/'.$upload->path), 0700, true);
                // This is only the existing pure bounded byte helper, not MLB source authority.
                NflTabularFiles::copy($source, $temporary.'/'.$upload->path, $upload->bytes, $upload->sha256);
            }
            foreach (['model_run_id' => $attempt->python_run_id, 'dataset_hash' => $metadata['dataset_hash'],
                'model_type' => $specification['model_type'], 'model_version' => $specification['model_version'],
                'feature_schema_version' => $specification['feature_version'], 'source_hash' => $metadata['remote_source_hash']] as $field => $expected) {
                abort_unless(is_string($manifest[$field] ?? null) && is_string($expected) && hash_equals($expected, $manifest[$field]), 422, 'Artifact lineage mismatch.');
            }
            $schema = $metadata['remote_inputs']['schema'];
            $requested = $this->storage->materialize($schema['disk'], $schema['object_key'], $schema['sha256'], expectedBytes: $schema['bytes']);
            try {
                app(NflTabularFeatureSchema::class)->assertMatches($requested, ['bytes' => $schema['bytes'], 'sha256' => $schema['sha256']],
                    $temporary.'/feature_schema.json', (array) ($manifest['artifacts']['feature_schema.json'] ?? []), $specification['feature_version']);
            } catch (\Throwable) {
                abort(422, 'Artifact schema mismatch.');
            }
            $descriptor = $metadata['remote_inputs']['dataset'];
            $dataset = $this->storage->materialize($descriptor['disk'], $descriptor['object_key'], $descriptor['sha256'], expectedBytes: $descriptor['bytes']);

            return $this->training->completeNflAttempt($cycle, $attempt, $temporary, $expectedHash, $worker, $snapshot['uploads'], $dataset);
        } catch (RuntimeException $exception) {
            // Do not retry writes or remove candidate objects after an ambiguous completion.
            $current = $this->training->remoteNflCompletionSnapshot($worker, $cycleId, $attemptId, $owner, $expectedHash);
            if ($current['attempt']->status === 'succeeded' && hash_equals((string) $current['attempt']->output_hash, $expectedHash)) {
                return NflTrainingCompletionState::decode($current['attempt'], 'result');
            }
            throw $exception;
        } finally {
            File::deleteDirectory($temporary);
        }
    }

    /** Inspect/materialize outside SQL, then enter the server-owned source-first coordinator. */
    private function completeMlb(ModelTrainingWorker $worker, string $cycleId, int $attemptId, string $owner, string $expectedHash): array
    {
        $snapshot = $this->mlbCompletionSnapshot($worker, $cycleId, $attemptId, $owner, $expectedHash);
        if ($snapshot['attempt']->status === 'succeeded') {
            return $snapshot['attempt']->result;
        }

        return app(RemoteTrainingCompletionBudget::class)->run(
            fn (): array => $this->completeMlbAdmitted($worker, $cycleId, $attemptId, $owner, $expectedHash, $snapshot),
        );
    }

    private function completeMlbAdmitted(ModelTrainingWorker $worker, string $cycleId, int $attemptId, string $owner, string $expectedHash, array $snapshot): array
    {
        $cycle = $snapshot['cycle'];
        $this->assertInputBudget((array) $cycle->metadata);
        app(MlbArtifactCohortSerializer::class)->assertSupported($cycle->getConnection());
        if (data_get($cycle->metadata, 'mlb_remote_protocol') !== MlbTrainingCompletion::REMOTE_PROTOCOL
            || ! is_array(data_get($cycle->metadata, 'remote_inputs.dataset_proof'))) {
            throw new RuntimeException('MLB remote completion requires its server-owned inspected dataset proof.');
        }
        $uploads = $snapshot['uploads'];
        $paths = array_column($uploads, 'path');
        $required = [...MlbTabularModelBundle::requiredRunFiles(), 'manifest.json'];
        sort($paths, SORT_STRING);
        sort($required, SORT_STRING);
        abort_unless($paths === $required, 422, 'MLB artifact inventory differs from the fixed numeric format.');
        $temporary = $this->temporaryDirectory();
        $runDirectory = $temporary.'/run';
        $inputDirectory = $temporary.'/inputs';
        File::ensureDirectoryExists($runDirectory, 0700, true);
        File::ensureDirectoryExists($inputDirectory, 0700, true);
        try {
            $byPath = array_column($uploads, null, 'path');
            foreach ($uploads as $upload) {
                abort_if($upload['bytes'] > $this->fileLimit($upload['path']), 413);
                $source = $this->storage->materialize($upload['disk'], $upload['object_key'], $upload['sha256'], expectedBytes: $upload['bytes']);
                File::ensureDirectoryExists(dirname($runDirectory.'/'.$upload['path']), 0700, true);
                MlbTabularFiles::copy($source, $runDirectory.'/'.$upload['path'], $upload['bytes'], $upload['sha256']);
            }
            $manifestRaw = file_get_contents($runDirectory.'/manifest.json');
            MlbTabularJsonBudget::inspect($manifestRaw, 2097152, 50000, 24);
            $manifest = json_decode($manifestRaw, true, 24, JSON_THROW_ON_ERROR);
            abort_unless(is_array($manifest) && ($manifest['execution_format'] ?? null) === 'picksports-tabular-numeric-v1'
                && is_array($manifest['artifacts'] ?? null) && count($manifest['artifacts']) === count($required) - 1, 422, 'Invalid MLB numeric manifest.');
            foreach ($uploads as $upload) {
                if ($upload['path'] === 'manifest.json') {
                    continue;
                }
                $entry = $manifest['artifacts'][$upload['path']] ?? null;
                abort_unless(is_array($entry) && count($entry) === 2 && ($entry['sha256'] ?? null) === $upload['sha256']
                    && ($entry['bytes'] ?? null) === $upload['bytes'], 422, 'MLB artifact inventory mismatch.');
            }
            $specification = (array) data_get($cycle->metadata, 'training_specification');
            foreach (['model_run_id' => $snapshot['attempt']->python_run_id,
                'dataset_hash' => data_get($cycle->metadata, 'dataset_hash'), 'model_type' => $specification['model_type'],
                'model_version' => $specification['model_version'], 'feature_schema_version' => $specification['feature_version'],
                'source_hash' => data_get($cycle->metadata, 'remote_source_hash')] as $field => $expected) {
                abort_unless(is_string($manifest[$field] ?? null) && is_string($expected) && hash_equals($expected, $manifest[$field]), 422, 'MLB artifact lineage mismatch.');
            }
            $schema = (array) data_get($cycle->metadata, 'remote_inputs.schema');
            $schemaPath = $this->materializeMlbInput($schema, 65536);
            app(MlbTabularFeatureSchema::class)->assertMatches($schemaPath,
                ['bytes' => $schema['bytes'], 'sha256' => $schema['sha256']], $runDirectory.'/feature_schema.json',
                ['bytes' => $byPath['feature_schema.json']['bytes'], 'sha256' => $byPath['feature_schema.json']['sha256']],
                (string) $specification['feature_version']);
            foreach (['dataset' => ['maximum' => 67108864, 'target' => $inputDirectory.'/dataset.csv'],
                'dataset_proof' => ['maximum' => 2097152, 'target' => $inputDirectory.'/dataset.csv.manifest.json']] as $kind => $policy) {
                $descriptor = (array) data_get($cycle->metadata, 'remote_inputs.'.$kind);
                $source = $this->materializeMlbInput($descriptor, $policy['maximum']);
                MlbTabularFiles::copy($source, $policy['target'], $descriptor['bytes'], $descriptor['sha256']);
            }
            $prepared = $this->training->prepareMlbAttempt($cycle, $snapshot['attempt'], $runDirectory, $expectedHash,
                $worker, $uploads, $inputDirectory.'/dataset.csv');

            return $this->training->commitMlbAttempt($prepared, $worker);
        } catch (RuntimeException|\JsonException $exception) {
            // A concurrent identical completion may have committed while this request staged bytes.
            // Receipt replay revalidates the current credential/latest owner without acquiring sources.
            $current = $this->mlbCompletionSnapshot($worker, $cycleId, $attemptId, $owner, $expectedHash);
            if ($current['attempt']->status === 'succeeded') {
                return $current['attempt']->result;
            }
            throw $exception;
        } finally {
            File::deleteDirectory($temporary);
        }
    }

    private function mlbCompletionSnapshot(ModelTrainingWorker $worker, string $cycleId, int $attemptId, string $owner, string $expectedHash): array
    {
        return $this->within($worker, $cycleId, $attemptId, $owner, function (ModelRun $cycle, ModelTrainingAttempt $attempt) use ($expectedHash): array {
            $uploads = MlbTrainingCompletionState::uploads($cycle->getConnection(), (int) $attempt->id, false);
            $digest = hash_init('sha256');
            foreach ($uploads as $upload) {
                hash_update($digest, $upload['path']."\0".$upload['sha256']."\0".$upload['bytes']."\n");
            }
            abort_unless(hash_equals($expectedHash, hash_final($digest)), 409, 'Conflicting training completion.');

            return compact('cycle', 'attempt', 'uploads');
        }, allowCompleted: true, ability: 'complete', boundedMlb: true);
    }

    private function materializeMlbInput(array $descriptor, int $maximum): string
    {
        if (count($descriptor) !== 4 || ! is_int($descriptor['bytes'] ?? null) || $descriptor['bytes'] < 1 || $descriptor['bytes'] > $maximum) {
            throw new RuntimeException('MLB remote input exceeds its fixed descriptor bound.');
        }
        foreach (['disk' => 255, 'object_key' => 4096, 'sha256' => 64] as $field => $limit) {
            if (! is_string($descriptor[$field] ?? null) || $descriptor[$field] === '' || strlen($descriptor[$field]) > $limit) {
                throw new RuntimeException('MLB remote input scalar is invalid.');
            }
        }
        if (preg_match('/^[a-f0-9]{64}$/D', $descriptor['sha256']) !== 1) {
            throw new RuntimeException('MLB remote input digest is invalid.');
        }

        return $this->storage->materialize($descriptor['disk'], $descriptor['object_key'], $descriptor['sha256'], expectedBytes: $descriptor['bytes']);
    }

    public function fail(ModelTrainingWorker $worker, string $cycleId, int $attemptId, string $owner): void
    {
        $this->within($worker, $cycleId, $attemptId, $owner, function (ModelRun $cycle, ModelTrainingAttempt $attempt): void {
            $this->attempts->fail($attempt, new RuntimeException('Remote worker reported a training failure.'));
        }, ability: 'complete');
    }

    public function reportProgress(ModelTrainingWorker $worker, string $cycleId, int $attemptId, string $owner, array $payload, array $secrets): void
    {
        $this->within($worker, $cycleId, $attemptId, $owner, function (ModelRun $cycle, ModelTrainingAttempt $attempt) use ($payload, $secrets): void {
            app(TrainingMonitoringService::class)->progress($attempt, $payload['sequence'], $payload['stage'], (string) ($payload['log_tail'] ?? ''), $secrets);
        }, ability: 'report');
    }

    private function fileLimit(string $path): int
    {
        $binaryLimit = (int) config('ml.remote.maximum_file_bytes');
        if (in_array($path, [
            'preprocessor.json', 'models/logistic_classifier.json', 'models/xgboost_classifier.json',
            'models/xgboost_home_margin.json', 'models/xgboost_total_points.json',
            'calibrators/logistic_regression_platt.json', 'calibrators/logistic_regression_isotonic.json',
            'calibrators/xgboost_platt.json', 'calibrators/xgboost_isotonic.json',
        ], true)) {
            return min($binaryLimit, 8388608);
        }
        if ($path === 'manifest.json' || $path === 'feature_schema.yaml' || $path === 'feature_schema.json') {
            return min($binaryLimit, (int) config('ml.remote.maximum_manifest_bytes'));
        }

        return str_ends_with($path, '.json') ? min($binaryLimit, (int) config('ml.remote.maximum_report_bytes')) : $binaryLimit;
    }

    private function assertUploadSlot(ModelTrainingTransferSlot $slot, int $attemptId): void
    {
        $current = ModelTrainingTransferSlot::query()->whereKey($slot->worker_id)->where('attempt_id', $attemptId)
            ->where('owner_token', $slot->owner_token)->where('expires_at', '>', now())->select('worker_id')->lockForUpdate()->first();
        abort_unless($current !== null, 409, 'Upload staging ownership expired.');
    }

    private function existingUpload(int $attemptId, string $path, string $hash, int $bytes): ?array
    {
        $connection = DB::connection();
        $id = $connection->table('model_training_uploads')->useWritePdo()->where('attempt_id', $attemptId)->where('path', $path)->lockForUpdate()->value('id');
        if ($id === null) {
            return null;
        }
        $query = ModelTrainingUpload::query()->whereKey($id)->select(['id', 'path', 'sha256', 'bytes']);
        foreach (['path' => 191, 'sha256' => 64, 'bytes' => 10] as $field => $maximum) {
            $column = $connection->getQueryGrammar()->wrap($field);
            $length = $connection->getDriverName() === 'mysql' ? 'OCTET_LENGTH('.$column.')' : 'length(CAST('.$column.' AS BLOB))';
            $query->whereRaw($length.' <= ?', [$maximum]);
        }
        $existing = $query->lockForUpdate()->first();
        if ($existing === null) {
            throw new RuntimeException('Existing upload receipt exceeds its bounded scalar admission.');
        }
        abort_unless($existing->path === $path && hash_equals($existing->sha256, $hash) && $existing->bytes === $bytes, 409, 'Conflicting artifact upload.');

        return ['path' => $path, 'sha256' => $existing->sha256, 'bytes' => $existing->bytes];
    }

    /** @return array{disk:string,key:string} */
    private function stageUpload(string $local, int $attemptId, string $hash, string $token): array
    {
        if (DB::connection()->transactionLevel() !== 0) {
            throw new RuntimeException('Upload object staging cannot inherit SQL locks.');
        }
        $disk = (string) config('ml.storage.disk', 'ml-local');
        $key = trim((string) config('ml.storage.prefix', 'ml'), '/').'/remote-uploads/'.$attemptId.'/'.$token.'/'.$hash;
        $handle = fopen($local, 'rb');
        if (! is_resource($handle)) {
            throw new RuntimeException('Unable to open staged artifact transfer.');
        }
        try {
            if (! Storage::disk($disk)->put($key, $handle, ['visibility' => 'private'])) {
                throw new RuntimeException('Unable to store artifact transfer.');
            }
        } finally {
            fclose($handle);
        }

        // A later credential/lease conflict may leave this exact owned key orphaned; it is never activated by storage alone.
        return compact('disk', 'key');
    }

    private function uploadSport(string $cycleId): string
    {
        $connection = (new ModelRun)->getConnection();
        $length = $connection->getDriverName() === 'mysql' ? 'OCTET_LENGTH(sport)' : 'length(CAST(sport AS BLOB))';
        $row = $connection->table('model_runs')->useWritePdo()->where('id', $cycleId)
            ->selectRaw('CASE WHEN '.$length.' <= 16 THEN sport ELSE NULL END AS sport')->first();

        abort_unless($row !== null && in_array($row->sport, ['nfl', 'mlb'], true), 404);

        return $row->sport;
    }

    /** Reserve one slot per worker and a global count/byte budget before reading request bytes. */
    private function reserve(ModelTrainingWorker $worker, string $cycleId, int $attemptId, string $owner, string $path, string $hash, int $bytes, bool $boundedMlb = false, bool $boundedNfl = false): ModelTrainingTransferSlot
    {
        $expiredTokens = [];
        $reserved = $this->within($worker, $cycleId, $attemptId, $owner, function (ModelRun $cycle) use ($worker, $attemptId, $path, $hash, $bytes, $boundedMlb, $boundedNfl, &$expiredTokens): ModelTrainingTransferSlot {
            abort_unless($cycle->sport === ($boundedMlb ? 'mlb' : 'nfl'), 409, 'Upload sport binding changed.');
            DB::table('model_training_transfer_budgets')->where('id', 1)->lockForUpdate()->firstOrFail();
            $query = ModelTrainingTransferSlot::query()->lockForUpdate();
            if ($boundedMlb || $boundedNfl) {
                $connection = DB::connection();
                foreach (['worker_id' => 36, 'owner_token' => 36, 'expires_at' => 32] as $field => $maximum) {
                    $length = $connection->getDriverName() === 'mysql' ? 'OCTET_LENGTH('.$field.')' : 'length(CAST('.$field.' AS BLOB))';
                    $query->selectRaw('CASE WHEN '.$length.' <= '.$maximum.' THEN '.$field.' ELSE NULL END AS '.$field);
                }
                $integer = $connection->getDriverName() === 'sqlite' ? "typeof(reserved_bytes) = 'integer' AND " : '';
                $query->selectRaw('CASE WHEN '.$integer.'reserved_bytes BETWEEN 0 AND 536870912 THEN reserved_bytes ELSE NULL END AS reserved_bytes');
                $slots = $query->limit(1001)->get();
                abort_if($slots->count() > 1000 || ($slots->count() === 1000 && ! $slots->contains('worker_id', $worker->id)), 429, 'Upload reservation inventory exceeds its reviewed bound.');
                foreach ($slots as $existingSlot) {
                    if (! is_string($existingSlot->worker_id) || ! Str::isUuid($existingSlot->worker_id)
                        || ! is_string($existingSlot->owner_token) || ! Str::isUuid($existingSlot->owner_token)
                        || $existingSlot->getRawOriginal('expires_at') === null || $existingSlot->reserved_bytes === null) {
                        throw new RuntimeException('MLB transfer reservation exceeds its bounded scalar scope.');
                    }
                }
            } else {
                $slots = $query->get();
            }
            $active = $slots->filter(fn (ModelTrainingTransferSlot $slot): bool => $slot->expires_at->isFuture());
            abort_if($active->contains('worker_id', $worker->id)
                || $active->count() >= (int) config('ml.remote.maximum_concurrent_uploads')
                || $active->sum('reserved_bytes') + $bytes > (int) config('ml.remote.maximum_staging_bytes'), 429, 'Upload staging is busy.');
            $uploads = $boundedNfl
                ? collect(array_map(static fn (array $row): object => (object) $row, NflTrainingCompletionState::uploads(DB::connection(), $attemptId)))
                : ModelTrainingUpload::query()->where('attempt_id', $attemptId)->get();
            $existing = $uploads->firstWhere('path', $path);
            if ($existing) {
                abort_unless(hash_equals($existing->sha256, $hash) && $existing->bytes === $bytes, 409, 'Conflicting artifact upload.');
            } else {
                abort_if($uploads->count() >= (int) config('ml.remote.maximum_files')
                    || $uploads->sum('bytes') + $bytes > (int) config('ml.remote.maximum_total_bytes'), 413);
            }
            foreach ($slots->reject(fn (ModelTrainingTransferSlot $slot): bool => $slot->expires_at->isFuture()) as $expired) {
                if (! Str::isUuid($expired->owner_token)) {
                    throw new RuntimeException('Expired transfer has no owned cleanup identity.');
                }
                $expiredTokens[] = $expired->owner_token;
            }

            return ModelTrainingTransferSlot::query()->updateOrCreate(['worker_id' => $worker->id], [
                'attempt_id' => $attemptId, 'owner_token' => (string) Str::uuid(), 'reserved_bytes' => $bytes,
                'expires_at' => now()->addSeconds((int) config('ml.remote.upload_lease_seconds')),
            ]);
        }, ability: 'upload', boundedMlb: $boundedMlb, boundedNfl: $boundedNfl);
        foreach ($expiredTokens as $token) {
            File::deleteDirectory(rtrim((string) config('ml.remote.staging_directory'), '/').'/'.$token);
        }

        return $reserved;
    }

    private function within(ModelTrainingWorker $credential, string $cycleId, ?int $attemptId, ?string $owner, Closure $callback, bool $allowCompleted = false, string $ability = 'read', bool $boundedMlb = false, bool $boundedNfl = false): mixed
    {
        $connection = DB::connection();
        if (($boundedMlb || $boundedNfl) && ($credential->getConnection() !== $connection || (new ModelRun)->getConnection() !== $connection)) {
            throw new RuntimeException('MLB remote completion requires one coherent connection.');
        }

        return $connection->transaction(function () use ($credential, $cycleId, $attemptId, $owner, $callback, $allowCompleted, $ability, $boundedMlb, $boundedNfl, $connection): mixed {
            $worker = $boundedMlb ? MlbTrainingCompletionState::worker($connection, $credential->id)
                : ($boundedNfl ? NflTrainingCompletionState::worker($connection, $credential->id, true) : ModelTrainingWorker::query()->lockForUpdate()->findOrFail($credential->id));
            $abilities = $boundedNfl ? NflTrainingCompletionState::decode($worker, 'abilities', 65536) : $worker->abilities;
            $sports = $boundedNfl ? NflTrainingCompletionState::decode($worker, 'sports', 65536) : $worker->sports;
            if ($boundedNfl) {
                foreach ([$abilities, $sports] as $permissions) {
                    if (! array_is_list($permissions) || count($permissions) > 64) {
                        throw new RuntimeException('NFL upload permission inventory exceeds its bounded shape.');
                    }
                    foreach ($permissions as $permission) {
                        if (! is_string($permission) || strlen($permission) > 128) {
                            throw new RuntimeException('NFL upload permission scalar is invalid.');
                        }
                    }
                }
            }
            abort_unless(hash_equals($worker->token_hash, $credential->token_hash)
                && $worker->revoked_at === null && $worker->expires_at?->isFuture(), 401);
            abort_unless(in_array('training:'.$ability, $abilities, true), 403);
            $cycle = $boundedMlb ? MlbTrainingCompletionState::cycle($connection, $cycleId)
                : ($boundedNfl ? NflTrainingCompletionState::cycle($connection, $cycleId, true) : ModelRun::query()->lockForUpdate()->findOrFail($cycleId));
            $metadata = $boundedNfl ? NflTrainingCompletionState::decode($cycle, 'metadata') : (array) $cycle->metadata;
            abort_unless($cycle->run_type === 'weekly_training_cycle'
                && ($metadata['remote_worker_id'] ?? null) === $worker->id
                && in_array($cycle->sport, $sports, true), 404);
            $attempt = null;
            if ($attemptId !== null) {
                $attempt = $boundedMlb ? MlbTrainingCompletionState::latestAttempt($connection, $cycleId)
                    : ($boundedNfl ? NflTrainingCompletionState::attempt($connection, $cycleId, true) : $cycle->trainingAttempts()->orderByDesc('attempt_number')->lockForUpdate()->first());
                abort_unless($attempt?->id === $attemptId && is_string($owner) && hash_equals($attempt->owner_token, $owner), 409, 'Stale training attempt.');
                abort_unless(($allowCompleted && $attempt->status === 'succeeded')
                    || ($attempt->status === 'running' && $attempt->lease_expires_at->isFuture()), 409, 'Training attempt is no longer active.');
            }

            return $callback($cycle, $attempt);
        });
    }

    private function materialize(array $descriptor): string
    {
        return $this->storage->materialize($descriptor['disk'], $descriptor['object_key'], $descriptor['sha256']);
    }

    /** @return array{sha256:string,bytes:int} */
    private function publicInput(ModelRun $cycle, string $kind): array
    {
        return [
            'sha256' => (string) data_get($cycle->metadata, 'remote_inputs.'.$kind.'.sha256'),
            'bytes' => (int) data_get($cycle->metadata, 'remote_inputs.'.$kind.'.bytes'),
        ];
    }

    private function assertInputBudget(array $metadata): void
    {
        foreach ((array) ($metadata['remote_inputs'] ?? []) as $descriptor) {
            abort_unless(is_array($descriptor) && is_int($descriptor['bytes'] ?? null) && $descriptor['bytes'] >= 0
                && $descriptor['bytes'] <= (int) config('ml.remote.maximum_input_bytes'), 413, 'Training input exceeds the configured completion budget.');
        }
    }

    private function temporaryDirectory(): string
    {
        $path = rtrim((string) config('ml.remote.staging_directory'), '/').'/'.Str::uuid();
        File::ensureDirectoryExists($path, 0700, true);

        return $path;
    }
}
