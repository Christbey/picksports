<?php

use App\Services\Predictions\PredictionPersistenceChecks;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Support\Facades\DB;
use Tests\StandaloneEloTestCase;

uses(StandaloneEloTestCase::class);

class PredictionIncarnationFailingPdo extends PDO
{
    public function commit(): bool
    {
        throw new PDOException('Synthetic inherited commit failed before native commit.');
    }
}

it('refuses a fresh same-name connection while an inherited failed incarnation retains manager records', function (): void {
    $configured = DB::connection();
    expect($configured->getDriverName())->toBe('sqlite')->and($configured->getDatabaseName())->toBe(':memory:');
    $manager = app('db.transactions');
    $name = 'prediction_incarnation_fixture';
    $oldPdo = new PredictionIncarnationFailingPdo('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $newPdo = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    foreach ([$oldPdo, $newPdo] as $pdo) {
        $pdo->exec('CREATE TABLE incarnation_probe (value INTEGER NOT NULL)');
        $pdo->exec('INSERT INTO incarnation_probe VALUES (0)');
    }
    $make = function (PDO $pdo) use ($manager, $name, $configured): SQLiteConnection {
        $connection = new SQLiteConnection($pdo, ':memory:', '', ['name' => $name, 'driver' => 'sqlite', 'database' => ':memory:']);
        $connection->setTransactionManager($manager);
        $connection->setEventDispatcher(clone $configured->getEventDispatcher());

        return $connection;
    };
    $old = $make($oldPdo);
    $new = $make($newPdo);
    $oldCallbacks = $newCallbacks = $entered = 0;
    $first = $refusal = null;
    try {
        try {
            $old->transaction(function () use ($old, $oldPdo, &$oldCallbacks): void {
                (new PredictionPersistenceChecks($old, $oldPdo))->transaction(function () use ($old, $oldPdo, &$oldCallbacks): void {
                    $oldPdo->exec('UPDATE incarnation_probe SET value = 1');
                    $old->afterCommit(function () use (&$oldCallbacks): void {
                        $oldCallbacks++;
                    });
                });
            });
        } catch (Throwable $error) {
            $first = $error;
        }
        $before = ['active' => $oldPdo->inTransaction(), 'value' => (int) $oldPdo->query('SELECT value FROM incarnation_probe')->fetchColumn(),
            'pending' => $manager->getPendingTransactions()->count(), 'committed' => $manager->getCommittedTransactions()->count(), 'callbacks' => $oldCallbacks];
        try {
            (new PredictionPersistenceChecks($new, $newPdo))->transaction(function () use ($new, $newPdo, &$entered, &$newCallbacks): void {
                $entered++;
                $newPdo->exec('UPDATE incarnation_probe SET value = 2');
                $new->afterCommit(function () use (&$newCallbacks): void {
                    $newCallbacks++;
                });
            });
        } catch (Throwable $error) {
            $refusal = $error;
        }
        $after = ['active' => $oldPdo->inTransaction(), 'value' => (int) $oldPdo->query('SELECT value FROM incarnation_probe')->fetchColumn(),
            'pending' => $manager->getPendingTransactions()->count(), 'committed' => $manager->getCommittedTransactions()->count(), 'callbacks' => $oldCallbacks];
        $trace = ['case' => 'same-name-new-connection-after-inherited-failure', 'before_new_admission' => $before, 'after_new_admission' => $after,
            'new_entered' => $entered, 'new_value' => (int) $newPdo->query('SELECT value FROM incarnation_probe')->fetchColumn(), 'new_callbacks' => $newCallbacks,
            'original_exception' => $first === null ? null : ['class' => $first::class, 'message' => $first->getMessage()],
            'new_refusal' => $refusal === null ? null : ['class' => $refusal::class, 'message' => $refusal->getMessage()]];
        $path = getenv('REVIEW_PREDICTION_INCARNATION_TRACE');
        if ($path !== false && $path !== '') {
            $json = json_encode($trace, JSON_THROW_ON_ERROR)."\n";
            if (is_link($path) || strlen($json) + (is_file($path) ? filesize($path) : 0) > 4194304
                || file_put_contents($path, $json, FILE_APPEND | LOCK_EX) !== strlen($json)) {
                throw new RuntimeException('Incarnation trace refused.');
            }
        }
        expect($first)->toBeInstanceOf(PDOException::class)->and($before['active'])->toBeTrue()->and($before['value'])->toBe(1)
            ->and($refusal)->toBeInstanceOf(RuntimeException::class)->and($entered)->toBe(0)
            ->and($after)->toBe($before)->and($trace['new_value'])->toBe(0)->and($newCallbacks)->toBe(0);
    } finally {
        // Explicit fixture-owned cleanup of its unique name, never recovery by the new runtime connection.
        foreach ([$oldPdo, $newPdo] as $pdo) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
        $manager->rollback($name, 0);
    }
});
