<?php

use App\Exceptions\EloAdmissionRefused;
use App\Models\ModelRun;
use App\Models\NFL\Team;
use App\Services\ML\TrainingPersistenceBatch;
use App\Services\Sports\Elo\EloPersistenceBatch;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\StandaloneEloTestCase;

uses(StandaloneEloTestCase::class);

final class CheckedPostimageTransferStatement extends PDOStatement
{
    public static int $largestField = 0;

    protected function __construct() {}

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        $rows = parent::fetchAll($mode, ...$args);
        if (str_contains($this->queryString, 'training_size_') || str_contains($this->queryString, 'elo_size_')
            || str_contains($this->queryString, 'from "model_runs"') || str_contains($this->queryString, 'from "nfl_teams"')) {
            foreach ($rows as $row) {
                foreach ((array) $row as $value) {
                    if (is_string($value)) {
                        self::$largestField = max(self::$largestField, strlen($value));
                    }
                }
            }
        }

        return $rows;
    }
}

it('bounds actual PDO field transfer when a same-connection callback grows a postimage after its length probe', function (string $owner, bool $grow): void {
    $this->travelTo('2026-11-29T00:00:00Z');
    expect(DB::connection()->getDriverName())->toBe('sqlite');
    $connection = DB::connection();
    $pdo = $connection->getPdo();
    $originalStatementClass = $pdo->getAttribute(PDO::ATTR_STATEMENT_CLASS);
    $originalDispatcher = $connection->getEventDispatcher();
    $dispatcher = clone $originalDispatcher;
    $row = $owner === 'training'
        ? ModelRun::create(['id' => 'f8000000-0000-4000-8000-000000000001', 'sport' => 'nfl',
            'run_type' => 'synthetic_transfer_boundary', 'status' => 'running',
            'model_version' => 'synthetic-v1', 'feature_version' => 'synthetic-v1', 'blend_version' => 'synthetic-v1',
            'config_hash' => hash('sha256', 'synthetic-transfer'), 'started_at' => now(), 'metadata' => ['safe' => true]])
        : Team::factory()->create(['abbreviation' => 'SAFE']);
    $field = $owner === 'training' ? 'metadata' : 'abbreviation';
    $table = $row->getTable();
    $id = $row->getKey();
    $before = (array) $connection->table($table)->where('id', $id)->first();
    $limit = $owner === 'training' ? TrainingPersistenceBatch::LIMITS['json_field_bytes'] : EloPersistenceBatch::LIMITS['scalar_bytes'];
    $hits = 0;
    $dispatcher->listen(QueryExecuted::class, function (QueryExecuted $event) use ($connection, $owner, $grow, $table, $id, $field, $limit, &$hits): void {
        if ($event->connection !== $connection || ! str_contains($event->sql, $owner === 'training' ? 'training_size_' : 'elo_size_')
            || str_contains($event->sql, 'CASE WHEN') || $hits !== 0) {
            return;
        }
        $hits++;
        if ($grow) {
            $value = $owner === 'training' ? json_encode(['large' => str_repeat('x', $limit)], JSON_THROW_ON_ERROR) : str_repeat('x', $limit + 1);
            expect(strlen($value))->toBeGreaterThan($limit);
            expect($connection->table($table)->where('id', $id)->update([$field => $value]))->toBe(1);
        }
    });
    CheckedPostimageTransferStatement::$largestField = 0;
    $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [CheckedPostimageTransferStatement::class, []]);
    $connection->setEventDispatcher($dispatcher);
    $caught = null;
    try {
        try {
            $connection->transaction(function () use ($owner, $row, $field, $connection): void {
                $batch = $owner === 'training' ? new TrainingPersistenceBatch($connection) : new EloPersistenceBatch($connection);
                $batch->save($row, [$field => $owner === 'training' ? ['safe' => true] : 'SAFE']);
                $batch->verify();
            });
        } catch (EloAdmissionRefused $error) {
            if ($owner !== 'elo' || ! str_starts_with($error->reason, 'managed_persistence_')) {
                throw $error;
            }
            $caught = $error;
        } catch (RuntimeException $error) {
            if ($owner !== 'training' || ! str_starts_with($error->getMessage(), 'training_persistence_')) {
                throw $error;
            }
            $caught = $error;
        }
        $largest = CheckedPostimageTransferStatement::$largestField;
    } finally {
        $connection->setEventDispatcher($originalDispatcher);
        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, $originalStatementClass);
    }
    $after = (array) $connection->table($table)->where('id', $id)->first();
    if ($trace = getenv('PICKSPORTS_POSTIMAGE_TRANSFER_TRACE')) {
        file_put_contents($trace, json_encode(['owner' => $owner, 'grow' => $grow, 'hits' => $hits, 'largest_field' => $largest,
            'limit' => $limit, 'refusal' => $caught?->getMessage(), 'rows_unchanged' => $after === $before], JSON_THROW_ON_ERROR)."\n", FILE_APPEND | LOCK_EX);
    }
    expect($hits)->toBe(1);
    expect($largest)->toBeLessThanOrEqual($limit);
    expect($caught !== null)->toBe($grow);
    expect($after)->toBe($before);
    expect($connection->transactionLevel())->toBe(0);
    expect($pdo->inTransaction())->toBeFalse();
})->with([['training', true], ['training', false], ['elo', true], ['elo', false]]);
