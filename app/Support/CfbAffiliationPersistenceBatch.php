<?php

namespace App\Support;

use App\Exceptions\EloAdmissionRefused;
use App\Models\CFB\Team;
use App\Models\CFB\TeamSeasonAffiliation;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use PDO;
use Throwable;

/** Scalar-only checked cohort for explicit CFB membership synchronization. */
final class CfbAffiliationPersistenceBatch
{
    private readonly PDO $pdo;

    private readonly int $depth;

    private array $records = [];

    private int $bytes = 0;

    public function __construct(private readonly Connection $connection)
    {
        $this->pdo = $connection->getPdo();
        $this->depth = $connection->transactionLevel();
        $this->assertTransaction();
    }

    public function save(Model $row, array $attributes, bool $quiet = false): Model
    {
        try {
            $this->assertTransaction();
            $targets = [Team::class => 'cfb_teams', TeamSeasonAffiliation::class => 'cfb_team_season_affiliations'];
            if (! isset($targets[$row::class]) || $row->getTable() !== $targets[$row::class] || $row->getKeyName() !== 'id'
                || $row->getConnection() !== $this->connection || count($this->records) >= 20000) {
                $this->refuse('target_or_budget');
            }
            $this->assertTransaction();
            $table = $row->getTable();
            $keyName = $row->getKeyName();
            $key = $row->getKey();
            $row->forceFill($attributes);
            $raw = $row->getAttributes();
            $expected = [];
            foreach (array_unique([...array_keys($attributes), ...($row instanceof Team
                ? ['cfbd_team_id', 'school', 'mascot', 'abbreviation']
                : ['team_id', 'season'])]) as $field) {
                $expected[$field] = $this->scalar($raw[$field] ?? null);
            }
            $size = strlen(json_encode([$table, $expected], JSON_THROW_ON_ERROR));
            if ($this->bytes + $size > 16777216) {
                $this->refuse('byte_budget');
            }
            if (($quiet ? $row->saveQuietly() : $row->save()) !== true || ! $row->exists || $row->getKey() === null) {
                $this->refuse('canceled');
            }
            if ($row->getConnection() !== $this->connection || $row->getTable() !== $table || $row->getKeyName() !== $keyName
                || ($key !== null && $row->getKey() !== $key)) {
                $this->refuse('target_changed');
            }
            $expected[$keyName] = $this->scalar($row->getKey());
            $record = ['row' => $row, 'table' => $table, 'key_name' => $keyName, 'key' => $row->getKey(), 'expected' => $expected];
            $this->verifyRecord($record);
            $this->records[] = $record;
            $this->bytes += $size;

            return $row;
        } catch (Throwable $error) {
            $this->unwind();
            throw $error;
        }
    }

    public function verify(): void
    {
        try {
            foreach ($this->records as $record) {
                $this->verifyRecord($record);
            }
            $this->assertTransaction();
        } catch (Throwable $error) {
            $this->unwind();
            throw $error;
        }
    }

    private function verifyRecord(array $record): void
    {
        $this->assertTransaction();
        $row = $record['row'];
        if ($row->getConnection() !== $this->connection || $row->getTable() !== $record['table']
            || $row->getKeyName() !== $record['key_name'] || $row->getKey() !== $record['key']) {
            $this->refuse('target_changed');
        }
        $grammar = $this->connection->getQueryGrammar();
        $sizes = [];
        foreach (array_keys($record['expected']) as $index => $field) {
            $column = $grammar->wrap($field);
            $expression = $this->connection->getDriverName() === 'sqlite' ? 'LENGTH(CAST('.$column.' AS BLOB))' : 'LENGTH('.$column.')';
            $sizes[] = $this->connection->raw($expression.' AS '.$grammar->wrap('affiliation_size_'.$index));
        }
        $query = fn () => $this->connection->table($record['table'])->useWritePdo()->where($record['key_name'], $record['key'])->lockForUpdate();
        $lengths = $query()->first($sizes);
        if ($lengths === null) {
            $this->refuse('row_missing');
        }
        foreach (array_keys($record['expected']) as $index => $field) {
            $length = $lengths->{'affiliation_size_'.$index};
            if ($length !== null && ((! is_int($length) && ! ctype_digit((string) $length)) || (int) $length > 8192)) {
                $this->refuse('postimage_byte_budget');
            }
        }
        $this->assertTransaction();
        $bounded = [];
        foreach (array_keys($record['expected']) as $index => $field) {
            $column = $grammar->wrap($field);
            $length = $this->connection->getDriverName() === 'sqlite' ? 'LENGTH(CAST('.$column.' AS BLOB))' : 'LENGTH('.$column.')';
            $bounded[] = $this->connection->raw('CASE WHEN '.$column.' IS NULL OR '.$length.' <= 8192 THEN '.$column.' ELSE NULL END AS '.$column);
            $bounded[] = $this->connection->raw('CASE WHEN '.$length.' > 8192 THEN 1 ELSE 0 END AS '.$grammar->wrap('affiliation_oversize_'.$index));
        }
        $stored = $query()->first($bounded);
        if ($stored === null) {
            $this->refuse('row_missing');
        }
        foreach (array_keys($record['expected']) as $index => $field) {
            if ((int) $stored->{'affiliation_oversize_'.$index} !== 0) {
                $this->refuse('postimage_byte_budget');
            }
        }
        foreach ($record['expected'] as $field => $expected) {
            if (! property_exists($stored, $field) || $this->scalar($stored->{$field}) !== $expected) {
                $this->refuse('value_changed');
            }
        }
        $this->assertTransaction();
    }

    private function scalar(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if ((! is_string($value) && ! is_int($value)) || strlen((string) $value) > 8192) {
            $this->refuse('scalar_invalid');
        }

        return (string) $value;
    }

    private function assertTransaction(): void
    {
        if ($this->connection->getPdo() !== $this->pdo || $this->depth < 1
            || $this->connection->transactionLevel() !== $this->depth || ! $this->pdo->inTransaction()) {
            $this->refuse('transaction_changed');
        }
    }

    private function unwind(): void
    {
        if ($this->connection->getPdo() === $this->pdo) {
            if ($this->connection->transactionLevel() > $this->depth) {
                $this->connection->rollBack($this->depth);
            }
        } else {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            $this->connection->disconnect();
        }
    }

    private function refuse(string $reason): never
    {
        throw new EloAdmissionRefused('cfb_affiliation_persistence_'.$reason, [], []);
    }
}
