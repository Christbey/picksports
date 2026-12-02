<?php

namespace App\Services\Billing;

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use PDO;

/** One synchronous business projection; no connection lifecycle interception. */
final class BillingProjectionChecks
{
    private array $records = [];

    private array $memberships = [];

    private int $bytes = 0;

    private readonly PDO $pdo;

    private readonly int $depth;

    public function __construct(private readonly Connection $connection)
    {
        $this->pdo = $connection->getPdo();
        $this->depth = $connection->transactionLevel();
        $this->owner();
    }

    public function saved(Model $planned, Model $saved, array $expected): void
    {
        $this->owner();
        if ($saved->getConnection() !== $this->connection || $saved->getKey() === null) {
            $this->refuse();
        }
        $planned = clone $planned;
        $planned->unsetRelations();
        $key = $saved->getKey();
        $id = $planned->getTable().'|'.$planned->getKeyName().'|'.(string) $key;
        $prior = $this->records[$id]['expected'] ?? [];
        $expected = array_replace($prior, $expected);
        $expected[$planned->getKeyName()] = $key;
        $this->budget($expected);
        $this->records[$id] = ['table' => $planned->getTable(), 'key_name' => $planned->getKeyName(),
            'key' => $key, 'model' => $planned, 'expected' => $expected];
        $this->count();
    }

    public function absent(string $table, string $keyName, mixed $key): void
    {
        $this->owner();
        $this->records[$table.'|'.$keyName.'|'.(string) $key] = [
            'table' => $table, 'key_name' => $keyName, 'key' => $key, 'model' => null, 'expected' => null,
        ];
        $this->count();
    }

    /** Expected primitive rows are derived from the original inventory plus intended operations. */
    public function membership(Builder $query, array $fields, array $expected): void
    {
        $this->owner();
        if ($query->getConnection() !== $this->connection || count($expected) > 100 || count($fields) > 32) {
            $this->refuse();
        }
        foreach ($expected as $row) {
            $this->budget($row);
        }
        $scope = hash('sha256', serialize([$query->toSql(), $query->getBindings(), $fields]));
        $this->memberships[$scope] = ['query' => clone $query, 'fields' => $fields, 'expected' => $expected];
        $this->count();
    }

    /** Derive membership only from immutable intended row descriptors, never from a final database snapshot. */
    public function trackedMembership(Builder $query, string $table, array $fields): void
    {
        $expected = [];
        foreach ($this->records as $record) {
            if ($record['table'] === $table && $record['expected'] !== null) {
                $row = array_intersect_key($record['expected'], array_flip($fields));
                if (count($row) !== count($fields)) {
                    $this->refuse();
                }
                $expected[] = $row;
            }
        }
        $this->membership($query, $fields, $expected);
    }

    public function verify(): void
    {
        $this->owner();
        $returned = 0;
        foreach ($this->records as $record) {
            $query = $this->connection->table($record['table'])->where($record['key_name'], $record['key']);
            $expected = $record['expected'];
            $fields = $expected === null ? [$record['key_name']] : array_keys($expected);
            $rows = $this->read($query, $fields, 2, $returned);
            if ($expected === null) {
                if ($rows !== []) {
                    $this->refuse();
                }

                continue;
            }
            if (count($rows) !== 1) {
                $this->refuse();
            }
            $comparison = clone $record['model'];
            $comparison->setRawAttributes($expected, true);
            $comparison->setRawAttributes($rows[0]);
            if ($comparison->isDirty(array_keys($expected))) {
                $this->refuse();
            }
        }
        foreach ($this->memberships as $membership) {
            $rows = $this->read($membership['query'], $membership['fields'], 101, $returned);
            if (count($rows) > 100 || $this->canonical($rows) !== $this->canonical($membership['expected'])) {
                $this->refuse();
            }
        }
        $this->owner();
    }

    private function read(Builder $query, array $fields, int $limit, int &$returned): array
    {
        $this->owner();
        // Reserve the maximum CASE-bounded transfer against the remaining cohort budget
        // before PDO can prepare or materialize another result set.
        if ($limit * count($fields) * 1024 > 1048576 - $returned) {
            $this->refuse();
        }
        $query = clone $query;
        $query->columns = null;
        $grammar = $this->connection->getQueryGrammar();
        $oversized = [];
        foreach ($fields as $field) {
            $wrapped = $grammar->wrap($field);
            $bytes = $this->connection->getDriverName() === 'sqlite'
                ? 'length(CAST('.$wrapped.' AS BLOB))' : 'OCTET_LENGTH('.$wrapped.')';
            $query->selectRaw('CASE WHEN '.$bytes.' <= 1024 THEN '.$wrapped.' ELSE NULL END AS '.$grammar->wrap($field));
            $oversized[] = 'COALESCE('.$bytes.', 0) > 1024';
        }
        $query->selectRaw('CASE WHEN '.implode(' OR ', $oversized).' THEN 1 ELSE 0 END AS __billing_oversized');
        $query->limit($limit);
        // Direct captured-PDO reads do not dispatch QueryExecuted or hydrate retrieved models.
        $statement = $this->pdo->prepare($query->toSql());
        $statement->execute($this->connection->prepareBindings($query->getBindings()));
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            if ((int) $row['__billing_oversized'] !== 0) {
                $this->refuse();
            }
            unset($row['__billing_oversized']);
            foreach ($row as $value) {
                $returned += $value === null ? 0 : strlen((string) $value);
            }
            if ($returned > 1048576) {
                $this->refuse();
            }
        }
        $this->owner();

        return $rows;
    }

    private function canonical(array $rows): array
    {
        $rows = array_map(static function (array $row): string {
            ksort($row, SORT_STRING);
            $row = array_map(static fn ($value) => $value === null ? null : (string) $value, $row);

            return json_encode($row, JSON_THROW_ON_ERROR);
        }, $rows);
        sort($rows, SORT_STRING);

        return $rows;
    }

    private function budget(array $expected): void
    {
        if (count($expected) > 32) {
            $this->refuse();
        }
        foreach ($expected as $value) {
            if (! is_null($value) && ! is_scalar($value)) {
                $this->refuse();
            }
            $size = $value === null ? 0 : strlen((string) $value);
            $this->bytes += $size;
            if ($size > 1024 || $this->bytes > 1048576) {
                $this->refuse();
            }
        }
    }

    private function count(): void
    {
        if (count($this->records) + count($this->memberships) > 512) {
            $this->refuse();
        }
    }

    private function owner(): void
    {
        if ($this->depth < 1 || $this->connection->transactionLevel() !== $this->depth
            || $this->connection->getRawPdo() !== $this->pdo || ! $this->pdo->inTransaction()) {
            $this->refuse();
        }
    }

    private function refuse(): never
    {
        throw new BillingProviderFailure('projection_persistence_mismatch');
    }
}
