<?php

namespace App\Services\NFL;

use App\Models\ModelRun;
use App\Models\ModelTrainingAttempt;
use App\Models\ModelTrainingWorker;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

/** Bounded write-PDO snapshots. Untrusted JSON shape is admitted before any cast is used. */
final class NflTrainingCompletionState
{
    private static function bounded(Connection $expected, $query, array $jsonColumns, bool $lock, array $scalars = []): ?Model
    {
        $connection = $query->getQuery()->getConnection();
        $pdo = $expected->getPdo();
        if ($connection !== $expected || $query->getModel()->getConnection() !== $expected) {
            throw new RuntimeException('NFL completion named connection resolved to a different object.');
        }
        $driver = $connection->getDriverName();
        if (! in_array($driver, ['mysql', 'sqlite'], true)) {
            throw new RuntimeException('NFL staged completion does not support this SQL engine.');
        }
        foreach ([...$jsonColumns, ...$scalars] as $name => $bytes) {
            $column = $connection->getQueryGrammar()->wrap($name);
            $length = $driver === 'mysql' ? "COALESCE(OCTET_LENGTH($column), 0)" : "COALESCE(length(CAST($column AS BLOB)), 0)";
            $query->whereRaw($length.' <= ?', [$bytes]);
        }
        if ($lock) {
            $query->lockForUpdate();
        }

        $row = $query->useWritePdo()->first();
        if ($expected->getPdo() !== $pdo || ($row !== null && $row->getConnection() !== $expected)) {
            throw new RuntimeException('NFL completion snapshot changed its original PDO or connection.');
        }

        return $row;
    }

    public static function cycle(Connection $connection, string $id, bool $lock = false): ModelRun
    {
        $row = self::bounded($connection, ModelRun::on($connection->getName())->select(['id', 'sport', 'run_type', 'model_version', 'feature_version', 'blend_version', 'config_hash', 'code_version', 'status', 'started_at', 'completed_at', 'parameters', 'metadata'])->whereKey($id), ['metadata' => 2097152, 'parameters' => 65536], $lock, ['id' => 36, 'sport' => 16, 'run_type' => 64, 'model_version' => 255, 'feature_version' => 255, 'blend_version' => 255, 'config_hash' => 64, 'code_version' => 64, 'status' => 32, 'started_at' => 64, 'completed_at' => 64]);
        if (! $row instanceof ModelRun || $row->sport !== 'nfl' || $row->run_type !== 'weekly_training_cycle') {
            throw new RuntimeException('NFL cycle is absent, unsupported or exceeds its metadata bound.');
        }

        return $row;
    }

    public static function attempt(Connection $connection, string $cycleId, bool $lock = false): ModelTrainingAttempt
    {
        // Choose the actual latest scalar identity before applying result-body admission; never fall back to an older owner.
        $latestQuery = $connection->table('model_training_attempts')->useWritePdo()->where('cycle_run_id', $cycleId)->orderByDesc('attempt_number')->orderByDesc('id');
        if ($lock) {
            $latestQuery->lockForUpdate();
        }
        $latest = $latestQuery->value('id');
        $row = $latest === null ? null : self::bounded($connection, ModelTrainingAttempt::on($connection->getName())->select(['id', 'cycle_run_id', 'attempt_number', 'owner_token', 'python_run_id', 'status', 'started_at', 'lease_expires_at', 'completed_at', 'output_hash', 'result'])->whereKey($latest), ['result' => 2097152], $lock, ['cycle_run_id' => 36, 'owner_token' => 36, 'python_run_id' => 36, 'status' => 32, 'started_at' => 64, 'lease_expires_at' => 64, 'completed_at' => 64, 'output_hash' => 64]);
        if (! $row instanceof ModelTrainingAttempt) {
            throw new RuntimeException('NFL latest attempt is absent or exceeds its result bound.');
        }

        return $row;
    }

    public static function worker(Connection $connection, string $id, bool $lock = false): ModelTrainingWorker
    {
        $row = self::bounded($connection, ModelTrainingWorker::on($connection->getName())->select(['id', 'token_hash', 'abilities', 'sports', 'expires_at', 'revoked_at'])->whereKey($id), ['abilities' => 65536, 'sports' => 65536], $lock, ['id' => 36, 'token_hash' => 64, 'expires_at' => 64, 'revoked_at' => 64]);
        if (! $row instanceof ModelTrainingWorker) {
            throw new RuntimeException('NFL worker is absent or exceeds its permission bound.');
        }

        return $row;
    }

    public static function decode(Model $model, string $field, int $maximum = 2097152): array
    {
        $raw = $model->getRawOriginal($field);
        if ($raw === null) {
            return [];
        }
        $decoded = NflTabularJsonBudget::decode((string) $raw, $maximum, 50000);
        if (! is_array($decoded)) {
            throw new RuntimeException('NFL completion JSON field has the wrong shape.');
        }

        return $decoded;
    }

    public static function uploads(Connection $connection, int $attemptId): array
    {
        $driver = $connection->getDriverName();
        if (! in_array($driver, ['mysql', 'sqlite'], true)) {
            throw new RuntimeException('NFL upload snapshot SQL engine is unsupported.');
        }
        $query = $connection->table('model_training_uploads')->useWritePdo()->select(['id', 'attempt_id'])->where('attempt_id', $attemptId);
        foreach (['path' => 512, 'disk' => 255, 'object_key' => 4096, 'sha256' => 64, 'bytes' => 10] as $field => $maximum) {
            $column = $connection->getQueryGrammar()->wrap($field);
            $length = $driver === 'mysql' ? "OCTET_LENGTH($column)" : "length(CAST($column AS BLOB))";
            $query->selectRaw("CASE WHEN $length <= $maximum THEN $column ELSE NULL END AS $column");
        }
        $rows = $query->orderBy('path')->limit(65)->get();
        if ($rows->count() > min(64, (int) config('ml.remote.maximum_files'))) {
            throw new RuntimeException('NFL upload inventory exceeds its fixed count bound.');
        }
        $uploads = [];
        $total = 0;
        $fileMaximum = min(67108864, max(0, (int) config('ml.remote.maximum_file_bytes')));
        $totalMaximum = min(268435456, max(0, (int) config('ml.remote.maximum_total_bytes')));
        foreach ($rows as $row) {
            foreach (['path' => 512, 'disk' => 255, 'object_key' => 4096, 'sha256' => 64] as $field => $limit) {
                if (! is_string($row->$field) || $row->$field === '' || strlen($row->$field) > $limit) {
                    throw new RuntimeException('NFL upload descriptor scalar is invalid.');
                }
            }
            if (preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9_.-]*(?:\/[a-zA-Z0-9][a-zA-Z0-9_.-]*)*\z/D', $row->path) !== 1
                || preg_match('/\A[a-f0-9]{64}\z/D', $row->sha256) !== 1
                || ! (is_int($row->bytes) || is_string($row->bytes) && preg_match('/\A[0-9]{1,10}\z/D', $row->bytes) === 1)) {
                throw new RuntimeException('NFL upload descriptor shape is invalid.');
            }
            $bytes = (int) $row->bytes;
            if ($bytes < 0 || $bytes > $fileMaximum || $bytes > $totalMaximum - $total) {
                throw new RuntimeException('NFL upload byte inventory exceeds its bound.');
            }
            $total += $bytes;
            $uploads[] = ['id' => (int) $row->id, 'attempt_id' => (int) $row->attempt_id, 'path' => $row->path,
                'disk' => $row->disk, 'object_key' => $row->object_key, 'sha256' => $row->sha256, 'bytes' => $bytes];
        }

        return $uploads;
    }
}
