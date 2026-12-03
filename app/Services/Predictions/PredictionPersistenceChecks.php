<?php

namespace App\Services\Predictions;

use App\Models\SnapshotMetadataPayload;
use App\Support\Json\JsonAllocationBudget;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use PDO;
use RuntimeException;
use stdClass;
use Throwable;

/** Read-only postconditions for one forecast/snapshot SQL cohort; existing model guards still own writes. */
final class PredictionPersistenceChecks
{
    public const LIMITS = ['frames' => 8, 'contexts' => 16, 'fields' => 128, 'json_bytes' => 8388608, 'scalar_bytes' => 32768,
        'cohort_bytes' => 33554432, 'json_tokens' => 20000, 'json_depth' => 32];

    private readonly PDO $pdo;

    private array $records = [];

    private array $metadata = [];

    private stdClass $budget;

    private array $contexts = [];

    private self $root;

    private bool $finalRead = false;

    private ?CarbonImmutable $deadline = null;

    private array $contextGuards = [];

    private array $commitGuards = [];

    public function __construct(private readonly Connection $connection, ?PDO $expectedPdo = null)
    {
        $this->root = $this;
        $this->budget = (object) ['bytes' => 0, 'contexts' => 1];
        $this->pdo = $expectedPdo ?? $connection->getPdo();
        $this->assertOwner($connection);
    }

    /** Each component keeps eight frames, while the owning cohort shares one finite allocation budget. */
    public function context(): self
    {
        $this->assertOwner($this->connection);
        if ($this->budget->contexts >= self::LIMITS['contexts']) {
            throw new RuntimeException('Prediction persistence context budget exceeded.');
        }
        $context = new self($this->connection, $this->pdo);
        $context->budget = $this->budget;
        $context->root = $this->root;
        $this->budget->contexts++;
        $this->contexts[] = $context;

        return $context;
    }

    private function reserveBytes(int $bytes): void
    {
        if ($bytes < 0 || $bytes > self::LIMITS['cohort_bytes'] - $this->budget->bytes) {
            throw new RuntimeException('Prediction persistence prepared byte budget exceeded.');
        }
        $this->budget->bytes += $bytes;
    }

    public function assertOwner(Connection $connection): void
    {
        if ($connection !== $this->connection || $connection->getRawPdo() !== $this->pdo) {
            throw new RuntimeException('Prediction persistence requires one unchanged owner PDO.');
        }
    }

    /** Normal nested scopes retain their savepoints; the registered final boundary follows the physical owner. */
    public function transaction(callable $write): mixed
    {
        $this->assertOwner($this->connection);
        $this->assertContext();
        $entry = $this->connection->transactionLevel();
        if (($entry === 0 && $this->pdo->inTransaction()) || ($entry > 0 && ! $this->pdo->inTransaction())) {
            throw new RuntimeException('Prediction persistence transaction ownership is inconsistent.');
        }
        $boundary = PredictionCommitBoundary::prepare($this->connection, $this->pdo);
        try {
            return $this->connection->transaction(function () use ($write, $boundary, $entry): mixed {
                $depth = $this->connection->transactionLevel();
                try {
                    $this->assertDepth($depth);
                    $boundary->register($this, $depth);
                    $this->assertContext();
                    $result = $write($depth);
                    $this->verify($depth);
                    $this->assertDepth($depth);
                    $boundary->register($this, $depth);

                    return $result;
                } catch (Throwable $error) {
                    if ($this->connection->getRawPdo() !== $this->pdo) {
                        $boundary->failedScope($error, $entry);
                    }
                    throw $error;
                }
            });
        } catch (Throwable $error) {
            $boundary->failedScope($error, $entry);
            throw $error;
        } finally {
            $boundary->exitedScope();
        }
    }

    /** Opt-in trusted, synchronous context assertions; no transport or state mutation belongs in a guard. */
    public function guardContext(\Closure $assertion): void
    {
        if ($this->root !== $this) {
            $this->root->guardContext($assertion);

            return;
        }
        if (count($this->contextGuards) >= 8) {
            throw new RuntimeException('Prediction persistence context guard budget exceeded.');
        }
        $assertion();
        $this->contextGuards[] = $assertion;
    }

    private function assertContext(): void
    {
        if ($this->root !== $this) {
            $this->root->assertContext();

            return;
        }
        foreach ($this->contextGuards as $assertion) {
            $assertion();
        }
    }

    /** Trusted bounded final predicates use the original PDO directly; no framework callbacks, object transport or writes. */
    public function guardCommit(\Closure $assertion): void
    {
        if ($this->root !== $this) {
            $this->root->guardCommit($assertion);

            return;
        }
        if (count($this->commitGuards) >= 8) {
            throw new RuntimeException('Prediction persistence commit guard budget exceeded.');
        }
        $this->commitGuards[] = $assertion;
    }

    private function assertCommit(): void
    {
        foreach ($this->commitGuards as $assertion) {
            $assertion($this->pdo);
            $this->assertOwner($this->connection);
        }
    }

    /** A declared cutoff can only tighten, and is checked again by the physical commit boundary. */
    public function mustCommitBefore(DateTimeInterface $deadline): void
    {
        $candidate = CarbonImmutable::instance($deadline)->utc();
        if ($this->deadline === null || $candidate->lt($this->deadline)) {
            $this->deadline = $candidate;
        }
        $this->assertBeforeDeadline();
    }

    private function assertBeforeDeadline(): void
    {
        if ($this->deadline !== null && ! CarbonImmutable::now()->lt($this->deadline)) {
            throw new RuntimeException('Prediction persistence deadline reached; refuse late evidence commit.');
        }
    }

    /** @internal One registered root owns all its child contexts. */
    public function rootOwner(): self
    {
        return $this->root;
    }

    /** @internal Count a shared budget once, not 32 MiB for every root in an inherited physical transaction. */
    public function adoptCommitBudget(stdClass $budget): void
    {
        if ($this->root !== $this) {
            $this->root->adoptCommitBudget($budget);

            return;
        }
        if ($this->budget === $budget) {
            return;
        }
        if (isset($this->budget->guard) || $this->budget->bytes > self::LIMITS['cohort_bytes'] - $budget->bytes
            || $this->budget->contexts > self::LIMITS['contexts'] - $budget->contexts) {
            throw new PredictionPersistenceRefused('commit_shared_budget_exceeded_or_reused');
        }
        $budget->bytes += $this->budget->bytes;
        $budget->contexts += $this->budget->contexts;
        $this->replaceBudget($budget);
    }

    private function replaceBudget(stdClass $budget): void
    {
        $this->budget = $budget;
        foreach ($this->contexts as $context) {
            $context->replaceBudget($budget);
        }
    }

    public function assertDepth(int $depth): void
    {
        if ($depth < 1 || $this->connection->getRawPdo() !== $this->pdo
            || $this->connection->transactionLevel() !== $depth || ! $this->pdo->inTransaction()) {
            throw new RuntimeException('Prediction persistence transaction or PDO changed.');
        }
    }

    /** Freeze actual fill/cast-ready write values before any creating/saving callback. */
    public function plan(Model $prototype, array $attributes): array
    {
        $this->sameOwner($prototype);
        $planned = $prototype->newInstance();
        $planned->setConnection($this->connection->getName());
        $planned->fill($attributes);

        return $this->freeze($planned, $planned->getAttributes());
    }

    /** Reuse preserves the cached run's existing fields; it does not request a new metadata write. */
    public function planExisting(Model $row): array
    {
        $this->sameOwner($row);

        return $this->freeze($row, $row->getRawOriginal());
    }

    private function freeze(Model $planned, array $raw): array
    {
        if ($raw === [] || count($raw) > self::LIMITS['fields']) {
            throw new RuntimeException('Prediction persistence field budget exceeded.');
        }
        $expected = $storedExpected = $types = [];
        foreach ($raw as $field => $value) {
            if (preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $field) !== 1) {
                throw new RuntimeException('Prediction persistence field is unsupported.');
            }
            $this->reserveBytes(is_string($value) ? strlen($value) : 16);
            $types[$field] = $this->type($planned, $field, $value);
            $expected[$field] = $this->normalize($value, $types[$field]);
            $storedExpected[$field] = $types[$field] === 'json' && $value !== null && $this->connection->getDriverName() === 'mysql'
                ? $this->nativeJsonExpectation($value) : $expected[$field];
        }

        return ['class' => $planned::class, 'table' => $planned->getTable(), 'key_name' => $planned->getKeyName(),
            'key_type' => $planned->getKeyType() === 'int' ? 'number' : 'string', 'expected' => $expected, 'stored_expected' => $storedExpected, 'types' => $types];
    }

    /** Bound every selected existing attribute in SQL, retaining firstOrCreate recovery and returned fields. */
    public function existingSelection(Model $prototype): array
    {
        $this->sameOwner($prototype);
        $columns = $this->connection->getSchemaBuilder()->getColumnListing($prototype->getTable());
        if ($columns === [] || count($columns) > self::LIMITS['fields'] || in_array('__prediction_payload_oversized', $columns, true)) {
            throw new RuntimeException('Prediction persistence stored field budget exceeded.');
        }

        return $this->selection(array_fill_keys($columns, self::LIMITS['json_bytes']));
    }

    public function assertHydrated(Model $row): void
    {
        if ($row->wasRecentlyCreated) {
            return;
        }
        $raw = $row->getRawOriginal();
        if (! array_key_exists('__prediction_payload_oversized', $raw) || ! in_array($raw['__prediction_payload_oversized'], [0, '0'], true)) {
            throw new RuntimeException('Prediction persistence existing payload byte budget exceeded.');
        }
        unset($row->__prediction_payload_oversized);
        $row->syncOriginal();
    }

    public function watch(array $frame, Model $row, int $depth): void
    {
        if (count($this->records) + count($this->metadata) >= self::LIMITS['frames'] || ! $row->exists || $row->getKey() === null) {
            throw new RuntimeException('Prediction persistence was cancelled or its cohort budget exceeded.');
        }
        $key = $row->getKey();
        $normalizedKey = $this->normalize($key, $frame['key_type']);
        if (array_key_exists($frame['key_name'], $frame['expected']) && $frame['expected'][$frame['key_name']] !== $normalizedKey) {
            throw new RuntimeException('Prediction persistence key changed.');
        }
        $frame['expected'][$frame['key_name']] = $normalizedKey;
        $frame['types'][$frame['key_name']] = $frame['key_type'];
        $record = ['frame' => $frame, 'row' => $row, 'key' => $key, 'frozen_row' => clone $row];
        $this->verifyRecord($record, $depth);
        $this->records[] = $record;
    }

    /** The reference is derived from the original JSON, not a callback-mutated payload model. */
    public function watchMetadata(string $reference, string $expectedHash, int $expectedBytes, int $depth): SnapshotMetadataPayload
    {
        if (! app(SnapshotMetadataStorage::class)->isReference($reference)
            || $reference !== SnapshotMetadataStorage::REFERENCE_PREFIX.$expectedHash
            || $expectedBytes < 1 || $expectedBytes > self::LIMITS['json_bytes']
            || count($this->records) + count($this->metadata) >= self::LIMITS['frames']) {
            throw new RuntimeException('Prediction metadata prepared reference changed or exceeds its budget.');
        }
        $this->reserveBytes($expectedBytes);
        $record = ['reference' => $reference, 'hash' => $expectedHash, 'bytes' => $expectedBytes];
        $payload = $this->verifyMetadata($record, $depth);
        $this->metadata[] = $record;

        return $payload;
    }

    /** Recheck earlier rows after later model callbacks, before the owning scope can commit or queue narratives. */
    public function verify(int $depth, bool $directFinalRead = false): void
    {
        $this->assertContext();
        $this->assertBeforeDeadline();
        if ($directFinalRead && $this->root === $this) {
            $this->assertCommit();
        }
        $prior = $this->finalRead;
        $this->finalRead = $directFinalRead;
        try {
            foreach ($this->records as $record) {
                $this->verifyRecord($record, $depth);
            }
            foreach ($this->metadata as $record) {
                $this->verifyMetadata($record, $depth);
            }
            foreach ($this->contexts as $context) {
                $context->verify($depth, $directFinalRead);
            }
            $this->assertDepth($depth);
            $this->assertContext();
            $this->assertBeforeDeadline();
            if ($directFinalRead && $this->root === $this) {
                $this->assertCommit();
            }
        } finally {
            $this->finalRead = $prior;
        }
    }

    private function verifyRecord(array $record, int $depth): void
    {
        $this->assertDepth($depth);
        // Writer callbacks still check the live model; an inherited commit checks our private identity.
        // A caller may mutate its returned model without changing the original persisted forecast.
        $row = $this->finalRead ? $record['frozen_row'] : $record['row'];
        $frame = $record['frame'];
        $this->sameOwner($row);
        if ($row::class !== $frame['class'] || $row->getTable() !== $frame['table'] || $row->getKeyName() !== $frame['key_name']
            || $row->getKey() !== $record['key']) {
            throw new RuntimeException('Prediction persistence stored target changed.');
        }
        $raw = $row->getAttributes();
        foreach ($frame['expected'] as $field => $expected) {
            if (! array_key_exists($field, $raw) || $this->normalize($raw[$field], $frame['types'][$field]) !== $expected) {
                throw new RuntimeException('Prediction persistence callback changed prepared values.');
            }
        }
        $limits = [];
        foreach ($frame['types'] as $field => $type) {
            $limits[$field] = self::LIMITS[$type === 'json' ? 'json_bytes' : 'scalar_bytes'];
        }
        if (! $this->probe($frame['table'], [$frame['key_name'] => $record['key']], $limits, $depth)) {
            throw new RuntimeException('Prediction persistence stored row is missing.');
        }
        $stored = $this->boundedRow($frame['table'], [$frame['key_name'] => $record['key']], $limits, $depth);
        if ($stored === null) {
            throw new RuntimeException('Prediction persistence stored row is missing.');
        }
        foreach ($frame['stored_expected'] as $field => $expected) {
            if (! property_exists($stored, $field) || $this->normalize($stored->{$field}, $frame['types'][$field]) !== $expected) {
                throw new RuntimeException('Prediction persistence stored prepared values changed.');
            }
        }
        $this->assertDepth($depth);
    }

    private function verifyMetadata(array $record, int $depth): SnapshotMetadataPayload
    {
        $prototype = new SnapshotMetadataPayload;
        $this->sameOwner($prototype);
        // Keep the existing gzip-v1 codec/8 MiB JSON ceiling; compressed representation may legitimately differ.
        $maximum = $record['bytes'];
        $limits = ['sha256' => 64, 'compressed_sha256' => 64, 'json_bytes' => 20, 'compressed_bytes' => 20,
            'payload' => (int) ceil(($maximum + 65536) / 3) * 4];
        if (! $this->probe($prototype->getTable(), ['sha256' => $record['hash']], $limits, $depth)) {
            throw new RuntimeException('Prediction metadata stored payload is missing.');
        }
        $stored = $this->boundedRow($prototype->getTable(), ['sha256' => $record['hash']], $limits, $depth);
        if ($stored === null || (string) $stored->sha256 !== $record['hash'] || (int) $stored->json_bytes !== $record['bytes']) {
            throw new RuntimeException('Prediction metadata stored identity changed.');
        }
        $prototype->setRawAttributes((array) $stored, true);
        $json = app(SnapshotMetadataStorage::class)->originalJson($record['reference'], $prototype, $record['bytes']);
        if (strlen($json) !== $record['bytes'] || ! hash_equals($record['hash'], hash('sha256', $json))) {
            throw new RuntimeException('Prediction metadata stored original payload changed.');
        }
        $this->assertDepth($depth);

        return $prototype;
    }

    /** Probe byte lengths under the row lock before selecting any body, without retrieval callbacks/eager relations. */
    private function probe(string $table, array $identity, array $limits, int $depth): bool
    {
        $this->assertDepth($depth);
        if (! in_array($this->connection->getDriverName(), ['mysql', 'sqlite'], true)) {
            throw new RuntimeException('Prediction persistence SQL dialect is unsupported.');
        }
        $grammar = $this->connection->getQueryGrammar();
        $expressions = [];
        foreach (array_keys($limits) as $index => $field) {
            $column = $grammar->wrap($field);
            $cast = $this->connection->getDriverName() === 'mysql' ? 'BINARY' : 'BLOB';
            $expressions[] = $this->connection->raw('length(CAST('.$column.' AS '.$cast.')) AS '.$grammar->wrap('prediction_size_'.$index));
        }
        $sizes = $this->first($this->connection->table($table)->useWritePdo()->where($identity)->lockForUpdate(), $expressions);
        if ($sizes === null) {
            return false;
        }
        $total = 0;
        foreach (array_values($limits) as $index => $maximum) {
            $size = $sizes->{'prediction_size_'.$index};
            if ($size !== null && ((! is_int($size) && ! ctype_digit((string) $size)) || (int) $size > $maximum)) {
                throw new RuntimeException('Prediction persistence stored payload byte budget exceeded.');
            }
            $total += (int) $size;
        }
        if ($total > self::LIMITS['cohort_bytes']) {
            throw new RuntimeException('Prediction persistence stored row byte budget exceeded.');
        }
        $this->assertDepth($depth);

        return true;
    }

    /** The final SELECT independently guards bytes: growth after an earlier probe is never transferred. */
    private function boundedRow(string $table, array $identity, array $limits, int $depth): ?object
    {
        $this->assertDepth($depth);
        $row = $this->first($this->connection->table($table)->useWritePdo()->where($identity)->lockForUpdate(), $this->selection($limits));
        if ($row !== null && ! in_array($row->__prediction_payload_oversized, [0, '0'], true)) {
            throw new RuntimeException('Prediction persistence final payload byte budget exceeded.');
        }
        if ($row !== null) {
            unset($row->__prediction_payload_oversized);
        }
        $this->assertDepth($depth);

        return $row;
    }

    /** Final validation has no new QueryExecuted hook after an earlier row was checked. */
    private function first(Builder $query, array $columns): ?object
    {
        if (! $this->finalRead) {
            return $query->first($columns);
        }
        $query->select($columns)->limit(1);
        $statement = $this->pdo->prepare($query->toSql());
        foreach ($this->connection->prepareBindings($query->getBindings()) as $index => $value) {
            $type = $value === null ? PDO::PARAM_NULL : (is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
            $statement->bindValue($index + 1, $value, $type);
        }
        try {
            $statement->execute();
            $row = $statement->fetch(PDO::FETCH_OBJ);

            return $row === false ? null : $row;
        } finally {
            $statement->closeCursor();
        }
    }

    private function selection(array $limits): array
    {
        if (! in_array($this->connection->getDriverName(), ['mysql', 'sqlite'], true)) {
            throw new RuntimeException('Prediction persistence SQL dialect is unsupported.');
        }
        $grammar = $this->connection->getQueryGrammar();
        $cast = $this->connection->getDriverName() === 'mysql' ? 'BINARY' : 'BLOB';
        $checks = $sizes = [];
        foreach ($limits as $field => $maximum) {
            $column = $grammar->wrap($field);
            $length = 'length(CAST('.$column.' AS '.$cast.'))';
            $checks[] = '('.$column.' IS NULL OR '.$length.' <= '.(int) $maximum.')';
            $sizes[] = 'COALESCE('.$length.',0)';
        }
        $cohort = array_sum($limits) <= self::LIMITS['cohort_bytes'] ? '1=1' : '('.implode('+', $sizes).' <= '.self::LIMITS['cohort_bytes'].')';
        $valid = '('.implode(' AND ', $checks).') AND '.$cohort;
        $select = [$this->connection->raw('CASE WHEN '.$valid.' THEN 0 ELSE 1 END AS '.$grammar->wrap('__prediction_payload_oversized'))];
        foreach (array_keys($limits) as $index => $field) {
            $column = $grammar->wrap($field);
            $select[] = $this->connection->raw('CASE WHEN '.$checks[$index].' AND '.$cohort.' THEN '.$column.' ELSE NULL END AS '.$column);
        }

        return $select;
    }

    private function sameOwner(Model $row): void
    {
        if ($row->getConnection() !== $this->connection || $this->connection->getRawPdo() !== $this->pdo) {
            throw new RuntimeException('Prediction persistence requires one unchanged owner PDO.');
        }
    }

    private function type(Model $row, string $field, mixed $value): string
    {
        $cast = strtolower((string) ($row->getCasts()[$field] ?? ''));
        if (in_array($cast, ['array', 'json', 'object', 'collection'], true)) {
            return 'json';
        }
        if ($cast === 'string') {
            return 'string';
        }
        if (str_contains($cast, 'datetime') || $cast === 'timestamp') {
            return 'datetime';
        }
        if ($cast === 'date') {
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

    /** Freeze MySQL's exact JSON codec result before writer callbacks; memory keeps its original expectation. */
    private function nativeJsonExpectation(string $json): ?string
    {
        $this->assertOwner($this->connection);
        // Use the owned PDO so normalizing a constant cannot dispatch application query callbacks.
        $statement = $this->pdo->prepare('SELECT CAST(? AS JSON)');
        try {
            $statement->bindValue(1, $json, PDO::PARAM_STR);
            $statement->execute();
            $stored = $statement->fetchColumn();
            $this->assertOwner($this->connection);
            if (! is_string($stored)) {
                throw new RuntimeException('Prediction persistence native JSON normalization failed.');
            }

            return $this->normalize($stored, 'json');
        } finally {
            $statement->closeCursor();
        }
    }

    private function normalize(mixed $value, string $type): ?string
    {
        if ($value === null) {
            return null;
        }
        if ($type === 'json') {
            if (! is_string($value)) {
                throw new RuntimeException('Prediction persistence JSON storage value is invalid.');
            }
            JsonAllocationBudget::inspect($value, self::LIMITS['json_bytes'], self::LIMITS['json_tokens'], self::LIMITS['json_depth'], 'Prediction persistence JSON');
            if (! json_validate($value, 64)) {
                throw new RuntimeException('Prediction persistence JSON is invalid.');
            }
            // Tag strings and numbers before decode, preserving large numeric tokens and JSON scalar types.
            $tagged = preg_replace_callback('/"(?:[^"\\\\]++|\\\\.)*"|-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?(?:[eE][+-]?[0-9]+)?/s', function (array $match): string {
                return json_encode($match[0][0] === '"' ? 's:'.json_decode($match[0], flags: JSON_THROW_ON_ERROR) : 'n:'.$this->number($match[0]), JSON_THROW_ON_ERROR);
            }, $value);
            if ($tagged === null) {
                throw new RuntimeException('Prediction persistence JSON normalization failed.');
            }

            return hash('sha256', json_encode($this->sortJson(json_decode($tagged, false, 64, JSON_THROW_ON_ERROR)), JSON_THROW_ON_ERROR));
        }
        if ($type === 'number') {
            return $this->number($value);
        }
        if ($type === 'boolean') {
            if (! in_array($value, [true, false, 1, 0, '1', '0'], true)) {
                throw new RuntimeException('Prediction persistence boolean is invalid.');
            }

            return in_array($value, [true, 1, '1'], true) ? '1' : '0';
        }
        if (! is_scalar($value)) {
            throw new RuntimeException('Prediction persistence scalar has an unsupported type.');
        }
        $value = (string) $value;
        if (strlen($value) > self::LIMITS['scalar_bytes']) {
            throw new RuntimeException('Prediction persistence scalar exceeds its byte budget.');
        }
        if ($type === 'datetime' && preg_match('/\A([0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2})(?:\.([0-9]{1,6}))?\z/', $value, $parts) === 1) {
            $fraction = rtrim($parts[2] ?? '', '0');

            return $parts[1].($fraction === '' ? '' : '.'.$fraction);
        }
        if ($type === 'date' && preg_match('/\A([0-9]{4}-[0-9]{2}-[0-9]{2})(?: 00:00:00)?\z/', $value, $parts) === 1) {
            return $parts[1];
        }

        return $value;
    }

    private function number(mixed $value): string
    {
        if ((! is_int($value) && ! is_float($value) && ! is_string($value)) || (is_float($value) && ! is_finite($value))) {
            throw new RuntimeException('Prediction persistence number is invalid.');
        }
        $text = is_float($value) ? json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION) : (string) $value;
        if (strlen($text) > 128 || preg_match('/\A[+-]?[0-9]+(?:\.[0-9]+)?(?:[eE]([+-]?[0-9]{1,3}))?\z/', $text, $parts) !== 1 || abs((int) ($parts[1] ?? 0)) > 324) {
            throw new RuntimeException('Prediction persistence numeric representation exceeds its budget.');
        }

        return (string) BigDecimal::of($text)->strippedOfTrailingZeros();
    }

    private function sortJson(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            $fields = get_object_vars($value);
            ksort($fields, SORT_STRING);

            return (object) array_map($this->sortJson(...), $fields);
        }

        return is_array($value) ? array_map($this->sortJson(...), $value) : $value;
    }
}
