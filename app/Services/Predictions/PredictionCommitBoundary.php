<?php

namespace App\Services\Predictions;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseTransactionRecord;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Database\Events\TransactionRolledBack;
use PDO;
use stdClass;
use Throwable;
use WeakMap;

/** One connection-local delegate, retained until its physical transaction ends. */
final class PredictionCommitBoundary implements Dispatcher
{
    private static ?WeakMap $active = null;

    private array $cohorts = [];

    private stdClass $budget;

    private ?DatabaseTransactionRecord $rootRecord = null;

    private bool $closed = false;

    private bool $recovering = false;

    private bool $aborted = false;

    private bool $validated = false;

    private bool $managerVerified = false;

    private bool $managerAttached = true;

    private int $scopes = 0;

    private int $managerProbes = 0;

    private function __construct(
        private readonly Connection $connection,
        private readonly PDO $pdo,
        private ?Dispatcher $delegate,
        private readonly DatabaseTransactionsManager $manager,
    ) {
        $this->budget = (object) ['bytes' => 0, 'contexts' => 0, 'guard' => $this];
    }

    public static function prepare(Connection $connection, PDO $pdo): self
    {
        self::$active ??= new WeakMap;
        $boundary = self::$active[$connection] ?? null;
        if ($boundary !== null) {
            $boundary->prune();
            if ($boundary->closed) {
                $boundary = null;
            }
        }
        if ($boundary === null) {
            $manager = app('db.transactions');
            if (! $manager instanceof DatabaseTransactionsManager || ! is_string($connection->getName()) || $connection->getName() === '') {
                throw new PredictionPersistenceRefused('commit_manager_binding_unsupported');
            }
            if ($connection->transactionLevel() === 0) {
                foreach ([$manager->getPendingTransactions(), $manager->getCommittedTransactions()] as $records) {
                    foreach ($records as $record) {
                        if ($record instanceof DatabaseTransactionRecord && $record->connection === $connection->getName()) {
                            throw new PredictionPersistenceRefused('commit_prior_connection_incarnation_requires_reconciliation');
                        }
                    }
                }
            }
            $boundary = new self($connection, $pdo, $connection->getEventDispatcher(), $manager);
            self::$active[$connection] = $boundary;
            $connection->setEventDispatcher($boundary);
        }
        $boundary->assertAttached();
        if ($boundary->recovering) {
            throw new PredictionPersistenceRefused('reentrant_checked_scope_during_recovery_unsupported');
        }
        if ($boundary->pdo !== $pdo) {
            throw new PredictionPersistenceRefused('commit_owner_changed');
        }
        $boundary->scopes++;

        return $boundary;
    }

    /** Verify the actual Connection manager through its public registration API, before writes. */
    public function register(PredictionPersistenceChecks $checks, int $depth): void
    {
        $this->assertAttached();
        $record = $this->currentRecord($depth);
        $root = $record;
        while ($root->level !== 1 && $root->parent instanceof DatabaseTransactionRecord) {
            $root = $root->parent;
        }
        if ($root->level !== 1 || $root->parent !== null || ($this->rootRecord !== null && $this->rootRecord !== $root)) {
            throw new PredictionPersistenceRefused('commit_transaction_lineage_changed');
        }
        $this->rootRecord = $root;
        $checks = $checks->rootOwner();
        $id = spl_object_id($checks);
        if (isset($this->cohorts[$id])) {
            $this->verifyManagerRegistration($record);

            return;
        }
        $this->cohorts[$id] = ['checks' => $checks, 'record' => $record];
        $committed = function () use ($id): void {
            if (! isset($this->cohorts[$id])) {
                return;
            }
            // Laravel's testing manager can deliver logical afterCommit at an inherited test transaction.
            if ($this->connection->getRawPdo() === $this->pdo && $this->pdo->inTransaction() && $this->rootIsLive()) {
                $this->cohorts[$id]['record'] = $this->rootRecord;
            } else {
                unset($this->cohorts[$id]);
                $this->closeIfEmpty();
            }
        };
        $rolledBack = function () use ($id): void {
            unset($this->cohorts[$id]);
            $this->closeIfEmpty();
        };
        $this->managerAttached = false;
        $this->connection->afterCommit($committed);
        $this->connection->afterRollBack($rolledBack);
        if (! in_array($committed, $record->getCallbacks(), true) || ! in_array($rolledBack, $record->getCallbacksForRollback(), true)) {
            unset($this->cohorts[$id]);
            throw new PredictionPersistenceRefused('commit_manager_registration_unverified');
        }
        $this->managerVerified = true;
        $this->managerAttached = true;
        $checks->adoptCommitBudget($this->budget);
    }

    /** Public marker probes verify the Connection's actual manager, not only the container binding. */
    private function verifyManagerRegistration(DatabaseTransactionRecord $record): void
    {
        $this->managerAttached = false;
        if (++$this->managerProbes > 64) {
            throw new PredictionPersistenceRefused('commit_manager_probe_budget_exceeded');
        }
        $commitMarker = static function (): void {};
        $rollbackMarker = static function (): void {};
        $this->connection->afterCommit($commitMarker);
        $this->connection->afterRollBack($rollbackMarker);
        if (! in_array($commitMarker, $record->getCallbacks(), true)
            || ! in_array($rollbackMarker, $record->getCallbacksForRollback(), true)) {
            throw new PredictionPersistenceRefused('commit_manager_registration_changed');
        }
        $this->managerAttached = true;
    }

    private function currentRecord(int $depth): DatabaseTransactionRecord
    {
        $found = null;
        foreach ($this->manager->getPendingTransactions() as $record) {
            if ($record instanceof DatabaseTransactionRecord && $record->connection === $this->connection->getName() && $record->level === $depth) {
                $found = $record;
            }
        }
        if ($found === null) {
            throw new PredictionPersistenceRefused('commit_transaction_record_missing');
        }

        return $found;
    }

    private function liveRecords(): array
    {
        $live = [];
        foreach ([$this->manager->getPendingTransactions(), $this->manager->getCommittedTransactions()] as $records) {
            foreach ($records as $record) {
                if ($record instanceof DatabaseTransactionRecord && $record->connection === $this->connection->getName()) {
                    $live[spl_object_id($record)] = true;
                }
            }
        }

        return $live;
    }

    private function rootIsLive(): bool
    {
        return $this->rootRecord !== null && isset($this->liveRecords()[spl_object_id($this->rootRecord)]);
    }

    private function prune(): void
    {
        $live = $this->liveRecords();
        foreach ($this->cohorts as $id => $cohort) {
            if (! isset($live[spl_object_id($cohort['record'])])) {
                unset($this->cohorts[$id]);
            }
        }
        $this->closeIfEmpty();
    }

    private function assertAttached(): void
    {
        if ($this->closed || $this->connection->getEventDispatcher() !== $this
            || app('db.transactions') !== $this->manager || $this->connection->getRawPdo() !== $this->pdo) {
            throw new PredictionPersistenceRefused('commit_dispatcher_manager_or_pdo_changed');
        }
    }

    private function verifyFinal(): void
    {
        $this->assertAttached();
        if ($this->connection->transactionLevel() !== 1 || ! $this->pdo->inTransaction() || ! $this->rootIsLive()) {
            throw new PredictionPersistenceRefused('commit_physical_owner_changed');
        }
        $this->verifyManagerRegistration($this->currentRecord(1));
        foreach ($this->cohorts as $cohort) {
            $cohort['checks']->verify(1, true);
        }
        $this->assertAttached();
        if ($this->connection->transactionLevel() !== 1 || ! $this->pdo->inTransaction()) {
            throw new PredictionPersistenceRefused('commit_physical_owner_changed');
        }
        $this->validated = true;
    }

    /** Clean only a still-live captured scope, never an already committed callback's new transaction. */
    public function failedScope(Throwable $cause, int $entry): void
    {
        if ($this->aborted || ($this->rootRecord !== null && ! $this->rootIsLive())) {
            $this->prune();

            return;
        }
        if ($this->connection->getRawPdo() !== $this->pdo) {
            $this->abort($cause, true);
        } elseif ($entry === 0 && $this->rootIsLive()) {
            $this->abort($cause, $this->validated);
        } elseif ($this->connection->transactionLevel() > $entry) {
            $this->connection->rollBack($entry);
            $this->prune();
        } elseif ($this->connection->transactionLevel() < $entry || ! $this->pdo->inTransaction()) {
            $this->abort($cause, true);
        } else {
            $this->prune();
        }
    }

    /** No reconnect and no global manager reset. Recovery callbacks may not start another checked cohort or transaction. */
    private function abort(Throwable $cause, bool $uncertain = false): void
    {
        if ($this->aborted) {
            return;
        }
        $this->aborted = true;
        $this->recovering = true;
        try {
            if (! $uncertain && $this->managerAttached && $this->connection->getEventDispatcher() === $this
                && $this->connection->getRawPdo() === $this->pdo
                && $this->connection->transactionLevel() > 0 && $this->pdo->inTransaction()) {
                $this->connection->rollBack(0);
            } else {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                $this->quarantine();
                if (! $this->managerVerified) {
                    throw new PredictionPersistenceRefused('commit_manager_cleanup_unverified_restart_application', $cause);
                }
                $this->manager->rollback($this->connection->getName(), 0);
            }
        } catch (Throwable $cleanupError) {
            // Recovery failure must retain the original operation's cause, even if the driver also rejects rollback.
            try {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
            } catch (Throwable) {
                // The connection is quarantined below; recovery now requires operator reconciliation.
            }
            try {
                $this->quarantine();
            } catch (Throwable) {
                // Preserve the typed restart requirement and original cause.
            }
            throw new PredictionPersistenceRefused('commit_recovery_failed_restart_application', $cause);
        } finally {
            $this->recovering = false;
            $this->cohorts = [];
            $this->close();
        }
    }

    private function quarantine(): void
    {
        $this->connection->disconnect();
        $this->connection->setReconnector(static function (): never {
            throw new PredictionPersistenceRefused('commit_owner_requires_reconciliation_and_restart');
        });
    }

    public function exitedScope(): void
    {
        $this->scopes = max(0, $this->scopes - 1);
        $this->closeIfEmpty();
    }

    private function closeIfEmpty(): void
    {
        if (! $this->recovering && $this->cohorts === []
            && ($this->scopes === 0 || ($this->rootRecord !== null && ! $this->rootIsLive()))) {
            $this->close();
        }
    }

    private function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        if ($this->connection->getEventDispatcher() === $this) {
            if ($this->delegate === null) {
                $this->connection->unsetEventDispatcher();
            } else {
                $this->connection->setEventDispatcher($this->delegate);
            }
        }
        if ((self::$active[$this->connection] ?? null) === $this) {
            unset(self::$active[$this->connection]);
        }
    }

    public function dispatch($event, $payload = [], $halt = false)
    {
        $ours = is_object($event) && property_exists($event, 'connection') && $event->connection === $this->connection;
        if (! $this->closed && $ours && $event instanceof TransactionBeginning && $this->recovering) {
            throw new PredictionPersistenceRefused('reentrant_transaction_during_recovery_unsupported');
        }
        if (! $this->closed && $ours && ($event instanceof TransactionRolledBack || $event instanceof TransactionCommitted || $event instanceof TransactionBeginning)) {
            $this->prune();
        }
        try {
            $response = $this->delegate?->dispatch($event, $payload, $halt);
            if (! $this->closed && $ours && $event instanceof TransactionCommitting) {
                $this->verifyFinal();
            }

            return $response;
        } catch (Throwable $cause) {
            if (! $this->closed && $ours && ($event instanceof TransactionCommitting || $event instanceof TransactionCommitted)) {
                $this->abort($cause);
            }
            throw $cause;
        }
    }

    public function listen($events, $listener = null)
    {
        return $this->delegate?->listen($events, $listener);
    }

    public function hasListeners($eventName)
    {
        return $this->delegate?->hasListeners($eventName) ?? false;
    }

    public function subscribe($subscriber)
    {
        return $this->delegate?->subscribe($subscriber);
    }

    public function until($event, $payload = [])
    {
        return $this->dispatch($event, $payload, true);
    }

    public function push($event, $payload = [])
    {
        return $this->delegate?->push($event, $payload);
    }

    public function flush($event)
    {
        return $this->delegate?->flush($event);
    }

    public function forget($event)
    {
        return $this->delegate?->forget($event);
    }

    public function forgetPushed()
    {
        return $this->delegate?->forgetPushed();
    }

    public function __call(string $method, array $arguments): mixed
    {
        if ($this->delegate === null) {
            throw new PredictionPersistenceRefused('original_dispatcher_method_unavailable');
        }

        return $this->delegate->{$method}(...$arguments);
    }

    public function __clone()
    {
        if ($this->delegate !== null) {
            $this->delegate = clone $this->delegate;
        }
        $this->closed = true;
        $this->cohorts = [];
    }
}
