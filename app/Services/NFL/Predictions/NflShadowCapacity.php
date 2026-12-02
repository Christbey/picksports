<?php

namespace App\Services\NFL\Predictions;

use App\Services\Predictions\PredictionPersistenceChecks;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PDO;
use RuntimeException;
use Symfony\Component\Process\Process;

/** Persistent single-process ownership. No expiry, cache eviction or automatic stale-owner takeover. */
final class NflShadowCapacity
{
    public const TABLE = 'nfl_shadow_execution_slots';

    public const KEY = 'canonical-shadow';

    private ?Connection $connection = null;

    private ?PDO $pdo = null;

    private ?string $owner = null;

    /** @var array<int, Process> */
    private array $processes = [];

    public function claim(): bool
    {
        if ($this->owner !== null) {
            throw new RuntimeException('Private NFL capacity is already owned by this invocation.');
        }
        $connection = DB::connection();
        $pdo = $connection->getPdo();
        if (! in_array($connection->getDriverName(), ['mysql', 'sqlite'], true)
            || $connection->transactionLevel() !== 0 || $pdo->inTransaction()) {
            throw new RuntimeException('Private NFL capacity requires a standalone supported primary connection.');
        }
        $owner = (string) Str::uuid();
        $context = json_encode(['pid' => getmypid(), 'host_sha256' => hash('sha256', (string) gethostname()),
            'caller_sha256' => hash_file('sha256', __FILE__)], JSON_THROW_ON_ERROR);
        $checks = new PredictionPersistenceChecks($connection, $pdo);
        $claimed = $checks->transaction(function () use ($connection, $pdo, $owner, $context): bool {
            $this->assertConnection($connection, $pdo);
            $row = $connection->table(self::TABLE)->useWritePdo()->where('slot_key', self::KEY)->lockForUpdate()->first(['owner_token']);
            if ($row === null) {
                throw new RuntimeException('Private NFL capacity singleton is missing; automatic recreation is forbidden.');
            }
            if ($row->owner_token !== null) {
                return false;
            }
            $changed = $connection->table(self::TABLE)->where('slot_key', self::KEY)->whereNull('owner_token')->update([
                'owner_token' => $owner, 'owner_context' => $context,
                'claimed_at_utc' => now()->utc()->format('Y-m-d H:i:s.u'), 'released_at_utc' => null,
            ]);
            $this->assertConnection($connection, $pdo);
            if ($changed !== 1) {
                throw new RuntimeException('Private NFL capacity claim changed unexpectedly.');
            }

            return true;
        });
        if (! $claimed) {
            return false;
        }
        $this->connection = $connection;
        $this->pdo = $pdo;
        $this->owner = $owner;
        $this->assertHeld();

        return true;
    }

    public function assertHeld(bool $lock = false): void
    {
        if ($this->connection === null || $this->pdo === null || $this->owner === null) {
            throw new RuntimeException('Private NFL inference requires current capacity ownership.');
        }
        $this->assertConnection($this->connection, $this->pdo);
        if ($lock && ($this->connection->transactionLevel() < 1 || ! $this->pdo->inTransaction())) {
            throw new RuntimeException('Locked private NFL capacity admission requires its current transaction.');
        }
        $query = $this->connection->table(self::TABLE)->useWritePdo()->where('slot_key', self::KEY);
        if ($lock) {
            $query->lockForUpdate();
        }
        $row = $query->first(['owner_token']);
        $this->assertConnection($this->connection, $this->pdo);
        if ($row === null || ! is_string($row->owner_token) || ! hash_equals($this->owner, $row->owner_token)) {
            throw new RuntimeException('Private NFL capacity ownership changed; no takeover or release permitted.');
        }
    }

    public function assertExecutionAllowed(): void
    {
        $this->assertHeld();
        if ($this->connection->transactionLevel() !== 0 || $this->pdo->inTransaction()) {
            throw new RuntimeException('Private NFL scientific execution requires capacity outside SQL transactions.');
        }
    }

    /** Register only this invocation's not-yet-started child; no SQL lock may span execution. */
    public function watchProcess(Process $process): void
    {
        $this->assertHeld();
        if ($this->connection->transactionLevel() !== 0 || $this->pdo->inTransaction() || $process->isStarted()) {
            throw new RuntimeException('Private NFL child must start outside SQL transactions under its own capacity.');
        }
        $this->processes[spl_object_id($process)] = $process;
    }

    public function release(): void
    {
        // Even after a lost DB connection, terminate only children this invocation registered before it started them.
        foreach ($this->processes as $process) {
            $process->stop(0);
            if ($process->isRunning()) {
                throw new RuntimeException('Private NFL capacity cannot be released while its child remains running.');
            }
        }
        $this->assertHeld();
        if ($this->connection->transactionLevel() !== 0 || $this->pdo->inTransaction()) {
            throw new RuntimeException('Private NFL capacity release requires its standalone owner.');
        }
        $changed = $this->connection->table(self::TABLE)->where('slot_key', self::KEY)->where('owner_token', $this->owner)->update([
            'owner_token' => null, 'released_at_utc' => now()->utc()->format('Y-m-d H:i:s.u'),
        ]);
        $this->assertConnection($this->connection, $this->pdo);
        if ($changed !== 1) {
            throw new RuntimeException('Private NFL capacity conditional release refused.');
        }
        $this->owner = null;
        $this->processes = [];
    }

    private function assertConnection(Connection $connection, PDO $pdo): void
    {
        if (DB::connection() !== $connection || $connection->getRawPdo() !== $pdo) {
            throw new RuntimeException('Private NFL capacity requires its unchanged connection and PDO; retain the slot for inspection.');
        }
    }
}
