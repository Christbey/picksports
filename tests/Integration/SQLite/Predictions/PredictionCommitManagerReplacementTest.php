<?php

use App\Services\Predictions\PredictionPersistenceChecks;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\StandaloneEloTestCase;

uses(StandaloneEloTestCase::class);

it('refuses a committing manager replacement and retires only the captured connection callbacks in :mode mode', function (string $mode): void {
    $connection = DB::connection();
    expect($connection->getDriverName())->toBe('sqlite')->and($connection->getDatabaseName())->toBe(':memory:');
    $owner = $connection->getPdo();
    $readOwner = $connection->getRawReadPdo();
    $originalManager = app('db.transactions');
    $originalDispatcher = $connection->getEventDispatcher();
    $originalReconnector = (new ReflectionProperty($connection, 'reconnector'))->getValue($connection);
    $dispatcher = clone $originalDispatcher;
    $connection->setEventDispatcher($dispatcher);
    $owner->exec('DROP TABLE IF EXISTS manager_commit_probe');
    $owner->exec('CREATE TABLE manager_commit_probe (value INTEGER NOT NULL)');
    $owner->exec('INSERT INTO manager_commit_probe VALUES (0)');
    $replacementManager = new DatabaseTransactionsManager;
    $hits = $refused = $fresh = 0;
    $failure = null;
    $dispatcher->listen(TransactionCommitting::class, function ($event) use ($connection, $replacementManager, $mode, &$hits): void {
        if ($event->connection === $connection && $hits === 0) {
            $hits++;
            if ($mode === 'unset') {
                $connection->unsetTransactionManager();
            } else {
                $connection->setTransactionManager($replacementManager);
            }
        }
    });
    try {
        try {
            (new PredictionPersistenceChecks($connection, $owner))->transaction(function () use ($connection, $owner, &$refused): void {
                $owner->exec('UPDATE manager_commit_probe SET value = 1');
                $connection->afterCommit(function () use (&$refused): void {
                    $refused++;
                });
            });
        } catch (Throwable $error) {
            $failure = $error;
        }
        $after = ['active' => $owner->inTransaction(), 'value' => (int) $owner->query('SELECT value FROM manager_commit_probe')->fetchColumn(),
            'depth' => $connection->transactionLevel(), 'refused' => $refused];
        $stagePath = getenv('REVIEW_PREDICTION_MANAGER_TRACE');
        if ($stagePath !== false && $stagePath !== '') {
            $stageJson = json_encode(['stage' => 'after_guard_before_fixture_recovery', 'mode' => $mode, 'state' => $after,
                'exception' => $failure === null ? null : ['class' => $failure::class, 'message' => $failure->getMessage()]], JSON_THROW_ON_ERROR)."\n";
            if (is_link($stagePath) || strlen($stageJson) + (is_file($stagePath) ? filesize($stagePath) : 0) > 4194304
                || file_put_contents($stagePath, $stageJson, FILE_APPEND | LOCK_EX) !== strlen($stageJson)) {
                throw new RuntimeException('Manager replacement stage trace refused.');
            }
        }
        // Explicit fixture recovery, preserving the captured original manager records to expose stranded callbacks.
        if ($owner->inTransaction()) {
            $owner->rollBack();
        }
        $connection->setPdo($owner);
        $connection->setReadPdo($owner);
        $connection->setReconnector($originalReconnector);
        $connection->setTransactionManager($originalManager);
        $connection->setEventDispatcher($originalDispatcher);
        $connection->transaction(function () use ($connection, $owner, &$fresh): void {
            $owner->exec('UPDATE manager_commit_probe SET value = 3');
            $connection->afterCommit(function () use (&$fresh): void {
                $fresh++;
            });
        });
        $trace = ['case' => 'committing-manager-replacement', 'mode' => $mode, 'after_guard_before_fixture_recovery' => $after,
            'hits' => $hits, 'refused_after_fresh' => $refused, 'fresh' => $fresh,
            'exception' => $failure === null ? null : ['class' => $failure::class, 'message' => $failure->getMessage()]];
        $path = getenv('REVIEW_PREDICTION_MANAGER_TRACE');
        if ($path !== false && $path !== '') {
            $json = json_encode($trace, JSON_THROW_ON_ERROR)."\n";
            if (is_link($path) || strlen($json) + (is_file($path) ? filesize($path) : 0) > 4194304
                || file_put_contents($path, $json, FILE_APPEND | LOCK_EX) !== strlen($json)) {
                throw new RuntimeException('Manager replacement trace refused.');
            }
        }
        if ($failure instanceof PDOException || $failure instanceof QueryException) {
            throw $failure;
        }
        expect($hits)->toBe(1)->and($failure)->toBeInstanceOf(RuntimeException::class)
            ->and($after)->toBe(['active' => false, 'value' => 0, 'depth' => 0, 'refused' => 0])
            ->and($refused)->toBe(0)->and($fresh)->toBe(1);
    } finally {
        if ($owner->inTransaction()) {
            $owner->rollBack();
        }
        $connection->setPdo($owner);
        $connection->setReadPdo($readOwner);
        $connection->setReconnector($originalReconnector);
        $connection->setTransactionManager($originalManager);
        $connection->setEventDispatcher($originalDispatcher);
    }
})->with(['replace' => ['replace'], 'unset' => ['unset']]);
