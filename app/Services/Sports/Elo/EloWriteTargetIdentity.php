<?php

namespace App\Services\Sports\Elo;

use App\Services\Predictions\CanonicalPayloadHasher;
use Illuminate\Database\Connection;
use PDO;
use RuntimeException;
use Throwable;
use WeakMap;

/** Only nonsecret authoritative write-target facts are hashed; aliases and credentials are excluded. */
class EloWriteTargetIdentity
{
    private static ?WeakMap $memoryIdentities = null;

    private static ?string $processNonce = null;

    public function __construct(private readonly CanonicalPayloadHasher $hasher) {}

    public function describe(Connection $connection): array
    {
        return $this->describeTarget($connection);
    }

    /** Observe the captured owner without reconnecting or dispatching Laravel query callbacks. */
    public function describeOwned(Connection $connection, PDO $pdo): array
    {
        $depth = $connection->transactionLevel();
        $environment = config('app.env');
        $assertOwner = static function () use ($connection, $pdo, $depth, $environment): void {
            if ($connection->getRawPdo() !== $pdo || $connection->transactionLevel() !== $depth
                || $connection->getTablePrefix() !== '' || $pdo->inTransaction() !== ($depth > 0)
                || $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== $connection->getDriverName()
                || config('app.env') !== $environment) {
                throw new RuntimeException('Authoritative Elo write-target owner changed.');
            }
        };
        $assertOwner();
        $description = $this->describeTarget($connection, $pdo);
        $assertOwner();

        return $description;
    }

    private function describeTarget(Connection $connection, ?PDO $owned = null): array
    {
        try {
            $environment = config('app.env');
            if (! is_string($environment) || trim($environment) === ''
                || str_ends_with((string) $connection->getNameWithReadWriteType(), '::read')) {
                throw new RuntimeException('Missing environment or an explicit read-role connection.');
            }
            $driver = $connection->getDriverName();
            if ($driver === 'mysql') {
                $row = $owned === null ? $connection->selectOne('SELECT @@server_uuid AS server_uuid, DATABASE() AS database_name', [], false)
                    : $owned->query('SELECT @@server_uuid AS server_uuid, DATABASE() AS database_name')->fetch(PDO::FETCH_OBJ);
                if (! is_string($row?->server_uuid) || preg_match('/\A[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}\z/i', $row->server_uuid) !== 1
                    || ! is_string($row->database_name) || $row->database_name === '') {
                    throw new RuntimeException('Missing authoritative MySQL identity.');
                }
                $identity = ['driver' => $driver, 'server_uuid' => strtolower($row->server_uuid),
                    'database' => $row->database_name, 'environment' => $environment];
                $scope = 'physical_database';
            } elseif ($driver === 'sqlite') {
                $rows = $owned === null ? $connection->select('PRAGMA database_list', [], false)
                    : $owned->query('PRAGMA database_list')->fetchAll(PDO::FETCH_OBJ);
                $main = collect($rows)->first(fn ($row): bool => $row->name === 'main');
                if ($main === null || ! is_string($main->file)) {
                    throw new RuntimeException('Missing authoritative SQLite identity.');
                }
                if ($main->file === '') {
                    self::$memoryIdentities ??= new WeakMap;
                    self::$processNonce ??= bin2hex(random_bytes(16));
                    $pdo = $owned ?? $connection->getPdo();
                    self::$memoryIdentities[$pdo] ??= bin2hex(random_bytes(16));
                    $identity = ['driver' => $driver, 'environment' => $environment, 'process' => getmypid(),
                        'process_nonce' => self::$processNonce, 'pdo_nonce' => self::$memoryIdentities[$pdo]];
                    $scope = 'process_local_memory';
                } else {
                    $path = realpath($main->file);
                    if ($path === false || ! is_file($path)) {
                        throw new RuntimeException('Unavailable canonical SQLite file.');
                    }
                    $identity = ['driver' => $driver, 'environment' => $environment, 'canonical_database_path' => $path];
                    $scope = 'physical_database';
                }
            } else {
                throw new RuntimeException('Unsupported authoritative database identity.');
            }

            return ['fingerprint' => $this->hasher->hash($identity), 'scope' => $scope, 'portable_approval' => $scope !== 'process_local_memory'];
        } catch (Throwable) {
            throw new RuntimeException('Authoritative Elo write-target identity is unavailable.');
        }
    }
}
