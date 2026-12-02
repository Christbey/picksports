<?php

namespace App\Services\CFB\Elo;

use App\Exceptions\EloAdmissionRefused;
use App\Services\Predictions\CanonicalPayloadHasher;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Connection;
use PDO;

/** Bounded physical append/read primitives. Callers own transaction, target and lifecycle admission. */
final class CfbFinalStartRecoveryStore
{
    public function __construct(private readonly CanonicalPayloadHasher $hasher) {}

    public function read(Connection $connection, PDO $pdo, int $id, string $lock, Closure $owner): ?array
    {
        if ($id < 1) {
            $this->refuse();
        }

        return $this->select($connection, $pdo, ['id' => $id], $lock, $owner);
    }

    public function find(Connection $connection, PDO $pdo, string $hash, string $kind, string $lock, Closure $owner): ?array
    {
        return $this->select($connection, $pdo, ['preview_hash' => $hash, 'record_kind' => $kind], $lock, $owner);
    }

    private function select(Connection $connection, PDO $pdo, array $where, string $lock, Closure $owner): ?array
    {
        $owner();
        $bytes = $connection->getDriverName() === 'mysql' ? 'OCTET_LENGTH(payload)' : 'length(CAST(payload AS BLOB))';
        $query = $connection->table('cfb_final_start_recovery_records')->select(['id', 'preview_hash', 'record_kind', 'authorization_id', 'record_hash', 'created_at_utc'])
            ->selectRaw('CASE WHEN '.$bytes.' <= 524288 THEN payload ELSE NULL END AS payload')->where($where)->limit(2);
        if ($lock === 'shared') {
            $query->sharedLock();
        } elseif ($lock === 'exclusive') {
            $query->lockForUpdate();
        } elseif ($lock !== 'none') {
            $this->refuse();
        }
        $statement = $pdo->prepare($query->toSql());
        $statement->execute($connection->prepareBindings($query->getBindings()));
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        $owner();
        if (count($rows) > 1) {
            $this->refuse();
        }
        if ($rows === []) {
            return null;
        }
        $row = $rows[0];
        if (! is_string($row['payload']) || ! in_array($row['record_kind'], ['authorization', 'revocation', 'applied'], true)
            || preg_match('/\A[a-f0-9]{64}\z/D', $row['preview_hash']) !== 1) {
            $this->refuse();
        }
        $payload = json_decode($row['payload'], true, 32, JSON_THROW_ON_ERROR);
        $parent = $row['authorization_id'] === null ? null : (int) $row['authorization_id'];
        if (! is_array($payload) || ! is_string($payload['recorded_at_utc'] ?? null)
            || CarbonImmutable::parse($row['created_at_utc'], 'UTC')->format('Y-m-d\TH:i:s.u\Z') !== $payload['recorded_at_utc']
            || (($row['record_kind'] === 'authorization') !== ($parent === null))
            || ! hash_equals($row['record_hash'], $this->hash($row['record_kind'], $row['preview_hash'], $parent, $payload))) {
            $this->refuse();
        }

        return ['id' => (int) $row['id'], 'preview_hash' => $row['preview_hash'], 'record_kind' => $row['record_kind'],
            'authorization_id' => $parent, 'record_hash' => $row['record_hash'],
            'payload' => json_decode($this->hasher->encode($payload), true, 32, JSON_THROW_ON_ERROR)];
    }

    public function append(Connection $connection, PDO $pdo, string $kind, string $previewHash, int $authorizationId, array $payload, Closure $owner): array
    {
        $owner();
        if (! in_array($kind, ['revocation', 'applied'], true) || $authorizationId < 1 || array_key_exists('recorded_at_utc', $payload)) {
            $this->refuse();
        }
        $now = CarbonImmutable::now('UTC');
        $payload['recorded_at_utc'] = $now->format('Y-m-d\TH:i:s.u\Z');
        $encoded = $this->hasher->encode($payload);
        if (strlen($encoded) > 524288) {
            $this->refuse();
        }
        $hash = $this->hash($kind, $previewHash, $authorizationId, $payload);
        $statement = $pdo->prepare('INSERT INTO '.$connection->getQueryGrammar()->wrapTable('cfb_final_start_recovery_records')
            .' (preview_hash,record_kind,authorization_id,record_hash,payload,created_at_utc) VALUES (?,?,?,?,?,?)');
        if ($statement->execute([$previewHash, $kind, $authorizationId, $hash, $encoded, $now->format('Y-m-d H:i:s.u')]) !== true || $statement->rowCount() !== 1) {
            $this->refuse();
        }
        $id = (int) $pdo->lastInsertId();
        $owner();
        $row = $this->read($connection, $pdo, $id, 'shared', $owner);
        if ($row === null || $row['record_kind'] !== $kind || $row['preview_hash'] !== $previewHash
            || $row['authorization_id'] !== $authorizationId || $row['record_hash'] !== $hash
            || $this->hasher->encode($row['payload']) !== $encoded) {
            $this->refuse();
        }

        return $row;
    }

    private function hash(string $kind, string $previewHash, ?int $parent, array $payload): string
    {
        return $this->hasher->hash(['record_kind' => $kind, 'preview_hash' => $previewHash, 'authorization_id' => $parent, 'payload' => $payload]);
    }

    private function refuse(): never
    {
        throw new EloAdmissionRefused('cfb_final_start_recovery_record_invalid', [], []);
    }
}
