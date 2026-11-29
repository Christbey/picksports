<?php

namespace App\Services\Sports\Elo;

use App\Exceptions\EloAdmissionRefused;
use App\Services\Predictions\CanonicalPayloadHasher;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use PDO;
use Throwable;

/** Acknowledges one caller-owned SQL cohort, including earlier rows changed by later callbacks. */
final class EloPersistenceBatch
{
    public const LIMITS = ['writes' => 60000, 'normalized_bytes' => 33554432, 'json_field_bytes' => 2097152, 'scalar_bytes' => 4096];

    private readonly PDO $pdo;

    private array $records = [];

    private int $bytes = 0;

    public function __construct(private readonly Connection $connection)
    {
        $this->pdo = $connection->getPdo();
        try {
            $this->assertTransaction();
        } catch (Throwable $error) {
            $this->rollbackOwnedTransaction();

            throw $error;
        }
    }

    /** @param class-string<Model> $class */
    public function create(string $class, array $attributes): Model
    {
        $row = new $class;
        $row->setConnection($this->connection->getName());

        return $this->save($row, $attributes);
    }

    public function save(Model $row, array $attributes): Model
    {
        try {
            return $this->saveRow($row, $attributes);
        } catch (Throwable $error) {
            $this->rollbackOwnedTransaction();

            throw $error;
        }
    }

    private function saveRow(Model $row, array $attributes): Model
    {
        $this->assertTransaction();
        if ($row->getConnection() !== $this->connection || count($this->records) >= self::LIMITS['writes']) {
            $this->refuse('managed_persistence_target_or_budget');
        }
        $table = $row->getTable();
        $keyName = $row->getKeyName();
        $key = $row->getKey();
        $row->forceFill($attributes);
        $raw = $row->getAttributes();
        $fields = array_unique([...array_keys($attributes), ...array_intersect(
            [$keyName, 'sport', 'entity_type', 'entity_id', 'game_id', 'team_id', 'player_id', 'application_id', 'initialization_id',
                'season', 'calculation_version', 'configuration_hash', 'receipt_hash'],
            array_keys($raw),
        )]);
        $expected = [];
        $types = [];
        foreach ($fields as $field) {
            if (! array_key_exists($field, $raw)) {
                $this->refuse('managed_persistence_assignment_missing');
            }
            $types[$field] = $this->type($row, $field, $raw[$field]);
            $expected[$field] = $this->normalize($raw[$field], $types[$field]);
        }
        if ($row->save() !== true || ! $row->exists || $row->getKey() === null) {
            $this->refuse('managed_persistence_canceled');
        }
        if ($row->getConnection() !== $this->connection || $row->getTable() !== $table || $row->getKeyName() !== $keyName
            || ($key !== null && $row->getKey() !== $key)) {
            $this->refuse('managed_persistence_target_changed');
        }
        $this->assertTransaction();
        $types[$keyName] = 'number';
        $expected[$keyName] = $this->normalize($row->getKey(), 'number');
        $size = strlen(json_encode([$table, $keyName, $expected, $types], JSON_THROW_ON_ERROR));
        if ($this->bytes + $size > self::LIMITS['normalized_bytes']) {
            $this->refuse('managed_persistence_byte_budget');
        }
        $record = ['row' => $row, 'table' => $table, 'key_name' => $keyName, 'key' => $row->getKey(),
            'expected' => $expected, 'types' => $types];
        $this->verifyRecord($record);
        $this->records[] = $record;
        $this->bytes += $size;

        return $row;
    }

    /** Run after the final model callback and before returning from the owned transaction. */
    public function verify(): void
    {
        try {
            foreach ($this->records as $record) {
                $this->verifyRecord($record);
            }
            $this->assertTransaction();
        } catch (Throwable $error) {
            $this->rollbackOwnedTransaction();

            throw $error;
        }
    }

    private function verifyRecord(array $record): void
    {
        $this->assertTransaction();
        $row = $record['row'];
        if ($row->getConnection() !== $this->connection || $row->getTable() !== $record['table']
            || $row->getKeyName() !== $record['key_name'] || $row->getKey() !== $record['key']) {
            $this->refuse('managed_persistence_target_changed');
        }
        // Admit scalar byte lengths under the same row lock before transferring any postimage bodies.
        $expressions = [];
        $boundedFields = [];
        $fields = array_keys($record['expected']);
        $grammar = $this->connection->getQueryGrammar();
        foreach ($fields as $index => $field) {
            $column = $grammar->wrap($field);
            $length = $this->connection->getDriverName() === 'sqlite'
                ? 'length(CAST('.$column.' AS BLOB))'
                : 'LENGTH('.$column.')';
            $expressions[] = $this->connection->raw($length.' AS '.$grammar->wrap('elo_size_'.$index));
            $limit = self::LIMITS[$record['types'][$field] === 'json' ? 'json_field_bytes' : 'scalar_bytes'];
            $boundedFields[] = $this->connection->raw('CASE WHEN '.$length.' <= '.$limit.' THEN '.$column.' ELSE NULL END AS '.$column);
            $boundedFields[] = $this->connection->raw($length.' AS '.$grammar->wrap('elo_size_'.$index));
        }
        $lengths = $this->connection->table($record['table'])->useWritePdo()
            ->where($record['key_name'], $record['key'])->lockForUpdate()->first($expressions);
        if ($lengths === null) {
            $this->refuse('managed_persistence_row_missing');
        }
        foreach ($fields as $index => $field) {
            $size = $lengths->{'elo_size_'.$index};
            $limit = self::LIMITS[$record['types'][$field] === 'json' ? 'json_field_bytes' : 'scalar_bytes'];
            if ($size !== null && ((! is_int($size) && ! ctype_digit((string) $size)) || (int) $size > $limit)) {
                $this->refuse('managed_persistence_postimage_byte_budget');
            }
        }
        $this->assertTransaction();
        // A raw bounded read avoids retrieval callbacks and unrelated eager relations.
        $stored = $this->connection->table($record['table'])->useWritePdo()
            ->where($record['key_name'], $record['key'])->lockForUpdate()->first($boundedFields);
        if ($stored === null) {
            $this->refuse('managed_persistence_row_missing');
        }
        foreach ($fields as $index => $field) {
            $size = $stored->{'elo_size_'.$index};
            $limit = self::LIMITS[$record['types'][$field] === 'json' ? 'json_field_bytes' : 'scalar_bytes'];
            if ($size !== null && ((! is_int($size) && ! ctype_digit((string) $size)) || (int) $size > $limit)) {
                $this->refuse('managed_persistence_postimage_byte_budget');
            }
        }
        foreach ($record['expected'] as $field => $expected) {
            if (! property_exists($stored, $field) || $this->normalize($stored->{$field}, $record['types'][$field]) !== $expected) {
                $this->refuse('managed_persistence_value_changed');
            }
        }
        $this->assertTransaction();
    }

    private function type(Model $row, string $field, mixed $value): string
    {
        $cast = strtolower((string) ($row->getCasts()[$field] ?? ''));
        if (in_array($cast, ['array', 'json', 'object', 'collection'], true)) {
            return 'json';
        }
        if (str_contains($cast, 'datetime') || $cast === 'timestamp') {
            return 'datetime';
        }
        if (in_array($field, ['date', 'game_date'], true) || $cast === 'date') {
            return 'date';
        }
        if (in_array($cast, ['bool', 'boolean'], true) || is_bool($value)) {
            return 'boolean';
        }
        if (str_starts_with($cast, 'decimal:') || in_array($cast, ['int', 'integer', 'real', 'float', 'double'], true)
            || is_int($value) || is_float($value)) {
            return 'number';
        }

        return 'string';
    }

    private function normalize(mixed $value, string $type): ?string
    {
        if ($value === null) {
            return null;
        }
        if ($type === 'json') {
            if (! is_string($value) || strlen($value) > self::LIMITS['json_field_bytes']) {
                $this->refuse('managed_persistence_json_budget');
            }

            return app(CanonicalPayloadHasher::class)->hash(json_decode($value, true, 64, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING));
        }
        if ($type === 'number') {
            return app(EloLegacyPersistence::class)->decimal($value);
        }
        if ($type === 'boolean') {
            if (! in_array($value, [true, false, 1, 0, '1', '0'], true)) {
                $this->refuse('managed_persistence_boolean_invalid');
            }

            return in_array($value, [true, 1, '1'], true) ? '1' : '0';
        }
        if (! is_string($value) || strlen($value) > self::LIMITS['scalar_bytes']) {
            $this->refuse('managed_persistence_scalar_invalid');
        }
        if ($type === 'date') {
            return app(EloLegacyPersistence::class)->scalar('date', $value);
        }
        if ($type === 'datetime') {
            if (preg_match('/\A([0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2})(?:\.([0-9]{1,6}))?\z/', $value, $parts) !== 1) {
                $this->refuse('managed_persistence_datetime_invalid');
            }
            $fraction = rtrim($parts[2] ?? '', '0');

            return $parts[1].($fraction === '' ? '' : '.'.$fraction);
        }

        return $value;
    }

    private function assertTransaction(): void
    {
        if ($this->connection->getPdo() !== $this->pdo || $this->connection->transactionLevel() !== 1 || ! $this->pdo->inTransaction()) {
            $this->refuse('managed_persistence_transaction_changed');
        }
    }

    /** Public owners entered from depth zero; a callback's leaked savepoint belongs to this failed cohort. */
    private function rollbackOwnedTransaction(): void
    {
        if ($this->connection->getPdo() === $this->pdo) {
            if ($this->connection->transactionLevel() > 0) {
                $this->connection->rollBack(0);
            } elseif ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        } elseif ($this->pdo->inTransaction()) {
            // Never roll back a replacement connection's transaction.
            $this->pdo->rollBack();
            $this->connection->disconnect();
        } else {
            $this->connection->disconnect();
        }
    }

    private function refuse(string $reason): never
    {
        throw new EloAdmissionRefused($reason, ['writes' => count($this->records), 'normalized_bytes' => $this->bytes], self::LIMITS);
    }
}
