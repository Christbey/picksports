<?php

use App\Services\Predictions\PredictionPersistenceChecks;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\StandaloneEloTestCase;

uses(StandaloneEloTestCase::class);

it('rejects a committing listener replacing the PDO before an unrelated transaction can be committed', function (): void {
    $connection = DB::connection();
    expect($connection->getDriverName())->toBe('sqlite')->and($connection->getDatabaseName())->toBe(':memory:');
    $owner = $connection->getPdo();
    $readOwner = $connection->getRawReadPdo();
    $dispatcher = $connection->getEventDispatcher();
    $ownedDispatcher = clone $dispatcher;
    $connection->setEventDispatcher($ownedDispatcher);
    $owner->exec('CREATE TABLE prepared_commit_owner_probe (value INTEGER NOT NULL)');
    $owner->exec('INSERT INTO prepared_commit_owner_probe VALUES (0)');
    $replacement = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $replacement->exec('CREATE TABLE prepared_commit_replacement_probe (value INTEGER NOT NULL)');
    $replacement->exec('INSERT INTO prepared_commit_replacement_probe VALUES (0)');
    $state = static fn (PDO $pdo, string $table): array => ['in_transaction' => $pdo->inTransaction(),
        'value' => (int) $pdo->query('SELECT value FROM '.$table)->fetchColumn()];
    $trace = ['owner_before' => $state($owner, 'prepared_commit_owner_probe'),
        'replacement_before' => $state($replacement, 'prepared_commit_replacement_probe')];
    $hits = 0;
    $dispatches = 0;
    $ownedDispatcher->listen(TransactionCommitting::class, function ($event) use ($connection, $owner, $replacement, $state, &$trace, &$hits): void {
        if ($event->connection !== $connection || $hits > 0) {
            return;
        }
        $hits++;
        $connection->setPdo($replacement);
        $connection->beginTransaction();
        $replacement->exec('UPDATE prepared_commit_replacement_probe SET value = 2');
        $trace['owner_at_commit_handoff'] = $state($owner, 'prepared_commit_owner_probe');
        $trace['replacement_at_commit_handoff'] = $state($replacement, 'prepared_commit_replacement_probe');
    });
    $failure = null;
    $result = null;
    try {
        try {
            $result = (new PredictionPersistenceChecks($connection, $owner))->transaction(function () use ($connection, $owner, &$dispatches): string {
                $owner->exec('UPDATE prepared_commit_owner_probe SET value = 1');
                $connection->afterCommit(function () use (&$dispatches): void {
                    $dispatches++;
                });

                return 'accepted';
            });
        } catch (Throwable $error) {
            $failure = $error;
        }
        $trace['owner_after_guard'] = $state($owner, 'prepared_commit_owner_probe');
        $trace['replacement_after_guard'] = $state($replacement, 'prepared_commit_replacement_probe');
        $trace['callback_hits'] = $hits;
        $trace['after_commit_dispatches'] = $dispatches;
        $trace['result'] = $result;
        $trace['exception'] = $failure === null ? null : ['class' => $failure::class, 'message' => $failure->getMessage()];
        $path = getenv('REVIEW_PREDICTION_COMMIT_TRACE');
        if ($path !== false && $path !== '') {
            $json = json_encode($trace, JSON_THROW_ON_ERROR)."\n";
            if (is_link($path) || strlen($json) + (is_file($path) ? filesize($path) : 0) > 4194304
                || file_put_contents($path, $json, FILE_APPEND | LOCK_EX) !== strlen($json)) {
                throw new RuntimeException('Owned committing-event trace refused.');
            }
        }
        if ($failure instanceof PDOException || $failure instanceof QueryException) {
            throw $failure;
        }
        expect($hits)->toBe(1)->and($failure)->toBeInstanceOf(RuntimeException::class)
            ->and($trace['owner_after_guard'])->toBe(['in_transaction' => false, 'value' => 0])
            ->and($trace['replacement_after_guard'])->toBe($trace['replacement_at_commit_handoff'])
            ->and($dispatches)->toBe(0);
    } finally {
        $connection->setEventDispatcher($dispatcher);
        if ($replacement->inTransaction()) {
            $replacement->rollBack();
        }
        if ($owner->inTransaction()) {
            $owner->rollBack();
        }
        $connection->setPdo($owner);
        $connection->setReadPdo($readOwner);
    }
});

/** Primitive row fixture, not a bypass of any production prediction admission owner. */
class PredictionCommitProbe extends Model
{
    protected $table = 'prediction_commit_probe';

    protected $guarded = [];

    public $timestamps = false;

    protected function casts(): array
    {
        return ['value' => 'integer'];
    }
}

function predictionCommitProbeSetup(): array
{
    $connection = DB::connection();
    expect($connection->getDriverName())->toBe('sqlite')->and($connection->getDatabaseName())->toBe(':memory:');
    $connection->statement('DROP TABLE IF EXISTS prediction_commit_probe');
    $connection->statement('CREATE TABLE prediction_commit_probe (id INTEGER PRIMARY KEY, value INTEGER NOT NULL)');

    return [$connection, $connection->getPdo(), $connection->getRawReadPdo(), $connection->getEventDispatcher()];
}

function predictionCommitEvidence(array $row): void
{
    $path = getenv('REVIEW_PREDICTION_COMMIT_TRACE');
    if ($path === false || $path === '') {
        return;
    }
    $json = json_encode($row, JSON_THROW_ON_ERROR)."\n";
    if (is_link($path) || strlen($json) + (is_file($path) ? filesize($path) : 0) > 4194304
        || file_put_contents($path, $json, FILE_APPEND | LOCK_EX) !== strlen($json)) {
        throw new RuntimeException('Owned commit-boundary evidence refused.');
    }
}

it('rechecks every frozen row at an inherited commit boundary after ordinary listeners', function (): void {
    [$connection, $owner, $readOwner, $dispatcher] = predictionCommitProbeSetup();
    $owned = clone $dispatcher;
    $connection->setEventDispatcher($owned);
    $hits = 0;
    $dispatches = 0;
    $owned->listen(TransactionCommitting::class, function ($event) use ($connection, $owner, &$hits): void {
        if ($event->connection === $connection && $hits === 0) {
            $hits++;
            $owner->exec('UPDATE prediction_commit_probe SET value = 2');
        }
    });
    $checks = new PredictionPersistenceChecks($connection, $owner);
    $failure = null;
    try {
        try {
            $connection->transaction(function () use ($checks, $connection, &$dispatches): void {
                $checks->transaction(function (int $depth) use ($checks, $connection, &$dispatches): void {
                    $frame = $checks->plan(new PredictionCommitProbe, ['value' => 1]);
                    $row = PredictionCommitProbe::query()->create(['value' => 1]);
                    $checks->watch($frame, $row, $depth);
                    $checks->verify($depth);
                    $connection->afterCommit(function () use (&$dispatches): void {
                        $dispatches++;
                    });
                });
            });
        } catch (Throwable $error) {
            $failure = $error;
        }
        $rows = $owner->query('SELECT id, value FROM prediction_commit_probe ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        predictionCommitEvidence(['case' => 'same-owner-inherited-final-mutation', 'callback_hits' => $hits,
            'exception' => $failure === null ? null : ['class' => $failure::class, 'message' => $failure->getMessage()],
            'rows_after_guard' => $rows, 'owner_active' => $owner->inTransaction(), 'after_commit_dispatches' => $dispatches]);
        if ($failure instanceof PDOException || $failure instanceof QueryException) {
            throw $failure;
        }
        expect($hits)->toBe(1)->and($failure)->toBeInstanceOf(RuntimeException::class)
            ->and($rows)->toBe([])->and($dispatches)->toBe(0)->and($owner->inTransaction())->toBeFalse();
    } finally {
        $connection->setEventDispatcher($dispatcher);
        if ($owner->inTransaction()) {
            $owner->rollBack();
        }
        $connection->setPdo($owner);
        $connection->setReadPdo($readOwner);
    }
});

it('clears refused callbacks before a fresh safe commit boundary without clearing another connection', function (): void {
    [$connection, $owner, $readOwner, $dispatcher] = predictionCommitProbeSetup();
    $owner->exec('INSERT INTO prediction_commit_probe (value) VALUES (0)');
    $name = 'prediction_commit_control_other';
    expect(config('database.connections.'.$name))->toBeNull();
    config(['database.connections.'.$name => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true]]);
    $other = DB::connection($name);
    $other->statement('CREATE TABLE prediction_other_probe (value INTEGER NOT NULL)');
    $other->statement('INSERT INTO prediction_other_probe VALUES (0)');
    $other->beginTransaction();
    $other->statement('UPDATE prediction_other_probe SET value = 7');
    $otherDispatches = 0;
    $other->afterCommit(function () use (&$otherDispatches): void {
        $otherDispatches++;
    });
    $owned = clone $dispatcher;
    $connection->setEventDispatcher($owned);
    $hits = 0;
    $refusedDispatches = 0;
    $freshDispatches = 0;
    $owned->listen(TransactionCommitting::class, function ($event) use ($connection, &$hits): void {
        if ($event->connection === $connection && $hits === 0) {
            $hits++;
            throw new RuntimeException('Synthetic ordinary committing listener failure.');
        }
    });
    $failure = null;
    try {
        try {
            (new PredictionPersistenceChecks($connection, $owner))->transaction(function () use ($owner, $connection, &$refusedDispatches): void {
                $owner->exec('UPDATE prediction_commit_probe SET value = 1');
                $connection->afterCommit(function () use (&$refusedDispatches): void {
                    $refusedDispatches++;
                });
            });
        } catch (Throwable $error) {
            $failure = $error;
        }
        $afterRefusal = ['active' => $owner->inTransaction(), 'value' => (int) $owner->query('SELECT value FROM prediction_commit_probe')->fetchColumn(),
            'refused_dispatches' => $refusedDispatches];
        // Fixture-owned recovery is recorded, not treated as runtime success; no transaction-manager reset.
        $recoveryNeeded = $owner->inTransaction();
        if ($recoveryNeeded) {
            $owner->rollBack();
        }
        $connection->transaction(function () use ($owner, $connection, &$freshDispatches): void {
            $owner->exec('UPDATE prediction_commit_probe SET value = 3');
            $connection->afterCommit(function () use (&$freshDispatches): void {
                $freshDispatches++;
            });
        });
        $otherBeforeCommit = $otherDispatches;
        $other->commit();
        predictionCommitEvidence(['case' => 'ordinary-committing-throw-fresh-safe-transaction', 'callback_hits' => $hits,
            'exception' => $failure === null ? null : ['class' => $failure::class, 'message' => $failure->getMessage()],
            'after_refusal' => $afterRefusal, 'fixture_recovery_rollback_needed' => $recoveryNeeded,
            'refused_dispatches_after_fresh' => $refusedDispatches, 'fresh_dispatches' => $freshDispatches,
            'fresh_value' => (int) $owner->query('SELECT value FROM prediction_commit_probe')->fetchColumn(),
            'other_dispatches_before_its_commit' => $otherBeforeCommit, 'other_dispatches_after_its_commit' => $otherDispatches]);
        if ($failure instanceof PDOException || $failure instanceof QueryException) {
            throw $failure;
        }
        expect($failure)->toBeInstanceOf(RuntimeException::class)
            ->and($afterRefusal)->toBe(['active' => false, 'value' => 0, 'refused_dispatches' => 0])
            ->and($refusedDispatches)->toBe(0)->and($freshDispatches)->toBe(1)
            ->and((int) $owner->query('SELECT value FROM prediction_commit_probe')->fetchColumn())->toBe(3)
            ->and($otherBeforeCommit)->toBe(0)->and($otherDispatches)->toBe(1);
    } finally {
        $connection->setEventDispatcher($dispatcher);
        if ($other->getRawPdo() instanceof PDO && $other->getRawPdo()->inTransaction()) {
            $other->rollBack(0);
        }
        DB::purge($name);
        $connections = config('database.connections');
        unset($connections[$name]);
        config(['database.connections' => $connections]);
        if ($owner->inTransaction()) {
            $owner->rollBack();
        }
        $connection->setPdo($owner);
        $connection->setReadPdo($readOwner);
    }
});

it('preserves ordinary nested lifecycle ordering at the commit boundary', function (): void {
    [$connection, $owner, $readOwner, $dispatcher] = predictionCommitProbeSetup();
    $owned = clone $dispatcher;
    $connection->setEventDispatcher($owned);
    $events = [];
    foreach ([TransactionBeginning::class => 'begin', TransactionCommitting::class => 'committing', TransactionCommitted::class => 'committed'] as $eventClass => $label) {
        $owned->listen($eventClass, function ($event) use ($connection, $label, &$events): void {
            if ($event->connection === $connection) {
                $events[] = $label.':'.$connection->transactionLevel();
            }
        });
    }
    $checks = new PredictionPersistenceChecks($connection, $owner);
    try {
        $connection->transaction(function () use ($checks, $connection, &$events): void {
            $checks->transaction(function (int $depth) use ($checks, $connection, &$events): void {
                $frame = $checks->plan(new PredictionCommitProbe, ['value' => 1]);
                $row = PredictionCommitProbe::query()->create(['value' => 1]);
                $checks->watch($frame, $row, $depth);
                $checks->verify($depth);
                $connection->afterCommit(function () use ($connection, &$events): void {
                    $events[] = 'after:'.$connection->transactionLevel();
                });
            });
            expect($connection->transactionLevel())->toBe(1)->and(in_array('after:0', $events, true))->toBeFalse();
        });
        predictionCommitEvidence(['case' => 'ordinary-nested-lifecycle', 'events' => $events,
            'rows' => $owner->query('SELECT id, value FROM prediction_commit_probe ORDER BY id')->fetchAll(PDO::FETCH_ASSOC)]);
        expect($events)->toBe(['begin:1', 'begin:2', 'committed:1', 'committing:1', 'after:0', 'committed:0'])
            ->and((int) $owner->query('SELECT value FROM prediction_commit_probe')->fetchColumn())->toBe(1)
            ->and($owner->inTransaction())->toBeFalse()->and($connection->getEventDispatcher())->toBe($owned);
    } finally {
        $connection->setEventDispatcher($dispatcher);
        if ($owner->inTransaction()) {
            $owner->rollBack();
        }
        $connection->setPdo($owner);
        $connection->setReadPdo($readOwner);
    }
});
