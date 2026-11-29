<?php

use App\Services\Predictions\PredictionPersistenceChecks;
use Illuminate\Support\Facades\DB;
use Tests\StandaloneEloTestCase;

uses(StandaloneEloTestCase::class);

/** Known before-native-commit failure, not a model of an ambiguous network acknowledgment. */
class PredictionFailingCommitPdo extends PDO
{
    public bool $failCommit = true;

    public int $commitCalls = 0;

    public function commit(): bool
    {
        $this->commitCalls++;
        if ($this->failCommit) {
            throw new PDOException('Synthetic owned commit failed before native commit.');
        }

        return parent::commit();
    }
}

it('cleans a known owned native commit failure and suppresses refused callbacks after explicit fixture recovery', function (): void {
    $connection = DB::connection();
    expect($connection->getDriverName())->toBe('sqlite')->and($connection->getDatabaseName())->toBe(':memory:');
    $previousOwner = $connection->getPdo();
    $previousRead = $connection->getRawReadPdo();
    $reconnector = (new ReflectionProperty($connection, 'reconnector'))->getValue($connection);
    expect(is_callable($reconnector))->toBeTrue();
    $owner = new PredictionFailingCommitPdo('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $owner->exec('CREATE TABLE owned_commit_probe (value INTEGER NOT NULL)');
    $owner->exec('INSERT INTO owned_commit_probe VALUES (0)');
    $connection->setPdo($owner);
    $connection->setReadPdo($owner);
    $refused = 0;
    $fresh = 0;
    $failure = null;
    try {
        try {
            (new PredictionPersistenceChecks($connection, $owner))->transaction(function () use ($connection, $owner, &$refused): void {
                $owner->exec('UPDATE owned_commit_probe SET value = 1');
                $connection->afterCommit(function () use (&$refused): void {
                    $refused++;
                });
            });
        } catch (Throwable $error) {
            $failure = $error;
        }
        $after = ['active' => $owner->inTransaction(), 'value' => (int) $owner->query('SELECT value FROM owned_commit_probe')->fetchColumn(),
            'refused_dispatches' => $refused, 'logical_depth' => $connection->transactionLevel()];
        $fixtureRollback = $owner->inTransaction();
        if ($fixtureRollback) {
            $owner->rollBack();
        }
        // Explicit fixture-owned outage removal/rebinding, never an automatic production replay claim.
        $owner->failCommit = false;
        $connection->setPdo($owner);
        $connection->setReadPdo($owner);
        $connection->setReconnector($reconnector);
        $connection->transaction(function () use ($connection, $owner, &$fresh): void {
            $owner->exec('UPDATE owned_commit_probe SET value = 3');
            $connection->afterCommit(function () use (&$fresh): void {
                $fresh++;
            });
        });
        $trace = ['case' => 'owned-before-native-commit-error', 'after_guard_before_fixture_recovery' => $after,
            'fixture_rollback_needed' => $fixtureRollback, 'commit_calls' => $owner->commitCalls,
            'refused_dispatches_after_fresh' => $refused, 'fresh_dispatches' => $fresh,
            'fresh_value' => (int) $owner->query('SELECT value FROM owned_commit_probe')->fetchColumn(),
            'exception' => $failure === null ? null : ['class' => $failure::class, 'message' => $failure->getMessage()]];
        $path = getenv('REVIEW_PREDICTION_COMMIT_ERROR_TRACE');
        if ($path !== false && $path !== '') {
            $json = json_encode($trace, JSON_THROW_ON_ERROR)."\n";
            if (is_link($path) || strlen($json) + (is_file($path) ? filesize($path) : 0) > 4194304
                || file_put_contents($path, $json, FILE_APPEND | LOCK_EX) !== strlen($json)) {
                throw new RuntimeException('Owned native commit-error trace refused.');
            }
        }
        if (! $failure instanceof PDOException || $failure->getMessage() !== 'Synthetic owned commit failed before native commit.') {
            if ($failure !== null) {
                throw $failure;
            }
        }
        expect($failure)->toBeInstanceOf(PDOException::class)
            ->and($owner->commitCalls)->toBe(2)
            ->and($after)->toBe(['active' => false, 'value' => 0, 'refused_dispatches' => 0, 'logical_depth' => 0])
            ->and($refused)->toBe(0)->and($fresh)->toBe(1)
            ->and($trace['fresh_value'])->toBe(3);
    } finally {
        if ($owner->inTransaction()) {
            $owner->rollBack();
        }
        $connection->setPdo($previousOwner);
        $connection->setReadPdo($previousRead);
        $connection->setReconnector($reconnector);
    }
});
