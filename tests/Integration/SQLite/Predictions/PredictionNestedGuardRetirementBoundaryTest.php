<?php

use App\Services\Predictions\PredictionPersistenceChecks;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Tests\StandaloneEloTestCase;

uses(StandaloneEloTestCase::class);

/** Synthetic persistence rows only; no prediction admission or scientific authority. */
class PredictionNestedRetirementProbe extends Model
{
    protected $table = 'prediction_nested_retirement_probe';

    protected $guarded = [];

    public $timestamps = false;

    protected function casts(): array
    {
        return ['value' => 'integer'];
    }
}

it('retires a committed child guard after ancestor savepoint rollback while preserving a successful sibling', function (): void {
    $connection = DB::connection();
    expect($connection->getDriverName())->toBe('sqlite')->and($connection->getDatabaseName())->toBe(':memory:');
    $pdo = $connection->getPdo();
    $dispatcher = $connection->getEventDispatcher();
    $ownedDispatcher = clone $dispatcher;
    $connection->setEventDispatcher($ownedDispatcher);
    $connection->statement('CREATE TABLE prediction_nested_retirement_probe (id INTEGER PRIMARY KEY, value INTEGER NOT NULL)');
    $callbacks = [];
    $states = [];
    $emitTrace = static function (array $states): void {
        if ($path = getenv('REVIEW_PREDICTION_NESTED_GUARD_TRACE')) {
            $json = json_encode($states, JSON_THROW_ON_ERROR)."\n";
            if (is_link($path) || strlen($json) > 16384 || strlen($json) + (is_file($path) ? filesize($path) : 0) > 4194304
                || file_put_contents($path, $json, FILE_APPEND | LOCK_EX) !== strlen($json)) {
                throw new RuntimeException('Nested guard trace refused.');
            }
        }
    };
    $write = function (int $id, int $value, string $callback) use ($connection, $pdo, &$callbacks): void {
        $checks = new PredictionPersistenceChecks($connection, $pdo);
        $checks->transaction(function (int $depth) use ($checks, $id, $value, $callback, $connection, &$callbacks): void {
            $prototype = new PredictionNestedRetirementProbe;
            $frame = $checks->plan($prototype, ['id' => $id, 'value' => $value]);
            $row = PredictionNestedRetirementProbe::create(['id' => $id, 'value' => $value]);
            $checks->watch($frame, $row, $depth);
            $checks->verify($depth);
            $connection->afterCommit(function () use (&$callbacks, $callback): void {
                $callbacks[] = $callback;
            });
        });
    };
    try {
        $connection->beginTransaction(); // Outer owner, depth 1.
        $write(1, 11, 'surviving-sibling'); // Successful guarded depth 2, retained until physical commit.
        $connection->beginTransaction(); // Enclosing savepoint, depth 2.
        $write(2, 22, 'aborted-child'); // Successful guarded depth 3, now staged in the manager.
        $states['before_ancestor_rollback'] = ['depth' => $connection->transactionLevel(),
            'rows' => $pdo->query('SELECT id, value FROM prediction_nested_retirement_probe ORDER BY id')->fetchAll(PDO::FETCH_ASSOC)];
        $connection->rollBack(1);
        $states['after_ancestor_rollback'] = ['depth' => $connection->transactionLevel(),
            'rows' => $pdo->query('SELECT id, value FROM prediction_nested_retirement_probe ORDER BY id')->fetchAll(PDO::FETCH_ASSOC)];
        $connection->table('prediction_nested_retirement_probe')->insert(['id' => 3, 'value' => 33]);
        $connection->afterCommit(function () use (&$callbacks): void {
            $callbacks[] = 'outer';
        });
        $connection->commit();
        $states['after_outer_commit'] = ['depth' => $connection->transactionLevel(), 'same_pdo' => $connection->getRawPdo() === $pdo,
            'pdo_active' => $pdo->inTransaction(), 'rows' => $pdo->query('SELECT id, value FROM prediction_nested_retirement_probe ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
            'callbacks' => $callbacks];
        $emitTrace($states);
        expect($states['before_ancestor_rollback']['depth'])->toBe(2)
            ->and($states['before_ancestor_rollback']['rows'])->toHaveCount(2)
            ->and($states['after_ancestor_rollback']['depth'])->toBe(1)
            ->and(array_map(fn ($row) => (int) $row['id'], $states['after_ancestor_rollback']['rows']))->toBe([1])
            ->and(array_map(fn ($row) => [(int) $row['id'], (int) $row['value']], $states['after_outer_commit']['rows']))->toBe([[1, 11], [3, 33]])
            ->and($callbacks)->toBe(['surviving-sibling', 'outer'])
            ->and($connection->transactionLevel())->toBe(0)->and($connection->getRawPdo())->toBe($pdo)->and($pdo->inTransaction())->toBeFalse()
            ->and($connection->getEventDispatcher())->toBe($ownedDispatcher);
    } catch (Throwable $error) {
        $states['failure_before_fixture_cleanup'] = ['class' => $error::class, 'message' => substr($error->getMessage(), 0, 512),
            'depth' => $connection->transactionLevel(), 'same_pdo' => $connection->getRawPdo() === $pdo,
            'pdo_active' => $pdo->inTransaction(), 'callbacks' => $callbacks,
            'rows' => $pdo->query('SELECT id, value FROM prediction_nested_retirement_probe ORDER BY id')->fetchAll(PDO::FETCH_ASSOC)];
        $emitTrace($states);
        throw $error;
    } finally {
        if ($connection->getRawPdo() === $pdo && $connection->transactionLevel() > 0) {
            $connection->rollBack(0);
        }
        $connection->setEventDispatcher($dispatcher);
    }
});
