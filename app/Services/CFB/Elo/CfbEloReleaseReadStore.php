<?php

namespace App\Services\CFB\Elo;

use App\Exceptions\EloAdmissionRefused;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use PDO;

/** Bounded observations only. A returned row never confers release approval. */
final class CfbEloReleaseReadStore
{
    public const BYTE_LIMITS = ['configuration' => 1048576, 'metadata' => 65536, 'approval_reason' => 4096, 'invalidation_reason' => 4096];

    public function rows(Connection $connection, PDO $pdo, Closure $configure, bool $shared, int $depth): array
    {
        $this->assertOwner($connection, $pdo, $depth);
        if ($shared && $depth !== 1) {
            throw new EloAdmissionRefused('cfb_release_shared_read_requires_owned_transaction', [], []);
        }
        $fields = ['id', 'public_id', 'sport', 'phase', 'calculator_name', 'release_type', 'semantic_version',
            'code_revision', 'configuration_hash', 'input_schema_version', 'status', 'effective_at', 'approved_at',
            'retired_at', 'invalidated_at', 'effective_at_utc', 'approved_at_utc', 'retired_at_utc', 'invalidated_at_utc',
            'approved_by', 'created_at', 'updated_at'];
        $fields = array_map(static fn (string $field): string => 'calculation_releases.'.$field.' as '.$field, $fields);
        foreach (self::BYTE_LIMITS as $field => $cap) {
            $column = $connection->getQueryGrammar()->wrap('calculation_releases.'.$field);
            $alias = $connection->getQueryGrammar()->wrap($field);
            $length = $connection->getDriverName() === 'sqlite' ? 'length(CAST('.$column.' AS BLOB))' : 'LENGTH('.$column.')';
            $fields[] = $connection->raw('CASE WHEN '.$length.' <= '.$cap.' THEN '.$column.' ELSE NULL END AS '.$alias);
            $fields[] = $connection->raw($length.' AS '.$connection->getQueryGrammar()->wrap('guard_bytes_'.$field));
        }
        $query = $connection->table('calculation_releases')->useWritePdo()->select($fields);
        $projection = $query->columns;
        $configure($query);
        // A caller cannot accidentally turn an advisory read into an unbounded history export.
        if ($query->from !== 'calculation_releases' || $query->columns !== $projection
            || ! is_int($query->limit) || $query->limit < 1 || $query->limit > 3 || $query->offset !== null
            || $query->unions !== null || $query->joins !== null) {
            throw new EloAdmissionRefused('cfb_release_read_shape_unbounded', [], []);
        }
        if ($shared) {
            $query->sharedLock();
        }
        // The configurator is trusted code, but may have caused a callback/connection substitution.
        $this->assertOwner($connection, $pdo, $depth);
        $statement = $pdo->prepare($query->toSql());
        $statement->execute($connection->prepareBindings($query->getBindings()));
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        $this->assertOwner($connection, $pdo, $depth);

        return $rows;
    }

    private function assertOwner(Connection $connection, PDO $pdo, int $depth): void
    {
        if (! in_array($depth, [0, 1], true) || DB::connection() !== $connection
            || $connection->getTablePrefix() !== ''
            || $connection->getRawPdo() !== $pdo || $connection->transactionLevel() !== $depth
            || $pdo->inTransaction() !== ($depth === 1)) {
            throw new EloAdmissionRefused('cfb_release_read_owner_changed', [], []);
        }
    }
}
