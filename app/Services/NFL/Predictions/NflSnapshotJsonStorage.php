<?php

namespace App\Services\NFL\Predictions;

use App\Application\Predictions\Data\EventInputSnapshotData;
use App\Exceptions\Predictions\PredictionLifecycleException;
use App\Services\Predictions\CanonicalPayloadHasher;
use Illuminate\Database\Connection;
use PDO;

/** New NFL capture representation only; immutable stored hashes are never repaired. */
final class NflSnapshotJsonStorage
{
    public const VERSION = 'nfl-native-json-capture-v1';

    private const MAX_BYTES = 2097152;

    public function __construct(private readonly CanonicalPayloadHasher $hasher) {}

    public function normalize(array $value, Connection $connection): array
    {
        $driver = $connection->getDriverName();
        $this->need(in_array($driver, ['mysql', 'sqlite'], true), 'Unsupported NFL JSON storage driver.');
        $pdo = $connection->getPdo();
        $read = $connection->getRawReadPdo();
        $depth = $connection->transactionLevel();
        $active = $pdo->inTransaction();
        $this->need($connection->getConfig('read') === null && $connection->getConfig('write') === null
            && ($read === null || $read === $pdo) && $pdo->getAttribute(PDO::ATTR_ERRMODE) === PDO::ERRMODE_EXCEPTION,
            'NFL JSON storage requires one exception-mode PDO.');
        $owner = function () use ($connection, $pdo, $read, $depth, $active): void {
            $this->need($connection->getRawPdo() === $pdo && $connection->getRawReadPdo() === $read
                && $connection->transactionLevel() === $depth && $pdo->inTransaction() === $active,
                'NFL JSON storage owner changed.');
        };
        $roundTrip = function (array $input) use ($pdo, $driver, $owner): array {
            $json = json_encode($input, JSON_THROW_ON_ERROR);
            $this->need(strlen($json) <= self::MAX_BYTES, 'NFL JSON capture exceeds storage bound.');
            $owner();
            if ($driver === 'mysql') {
                // Read-only: use the same native conversion as the destination JSON column.
                $statement = $pdo->prepare('SELECT CAST(? AS JSON) AS payload');
                $this->need($statement !== false && $statement->execute([$json]), 'NFL native JSON conversion failed.');
                $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
                $this->need(count($rows) === 1 && is_string($rows[0]['payload']), 'NFL native JSON result differs.');
                $json = $rows[0]['payload'];
                $statement->closeCursor();
            }
            $owner();
            $this->need(strlen($json) <= self::MAX_BYTES, 'NFL native JSON exceeds storage bound.');
            $decoded = json_decode($json, true, 128, JSON_THROW_ON_ERROR);
            $this->need(is_array($decoded), 'NFL JSON object/array required.');
            $this->need($this->jsonRepresentation(json_decode($json, false, 128, JSON_THROW_ON_ERROR))
                === $this->jsonRepresentation($decoded), 'NFL JSON object/list conversion refused.');

            return $decoded;
        };
        $normalized = $roundTrip($value);
        $again = $roundTrip($normalized);
        $this->need($this->hasher->hash($normalized) === $this->hasher->hash($again)
            && $this->jsonRepresentation($normalized) === $this->jsonRepresentation($again),
            'NFL native JSON conversion is not a fixed point.');
        $owner();

        return $normalized;
    }

    public function freeze(EventInputSnapshotData $data, Connection $connection, bool $freezeClock = false): EventInputSnapshotData
    {
        $this->need(! array_key_exists('nfl_json_storage', $data->metadata), 'NFL JSON capture provenance already exists.');
        $pdo = $connection->getPdo();
        $read = $connection->getRawReadPdo();
        $depth = $connection->transactionLevel();
        $active = $pdo->inTransaction();
        $originalHash = $this->hasher->hash($data->inputs);
        $this->need($connection->getRawPdo() === $pdo && $connection->getRawReadPdo() === $read, 'NFL JSON capture initial owner changed.');
        $inputs = $this->normalize($data->inputs, $connection);
        // These documents have independent source-owned hashes. Never silently rehash them here.
        foreach (['tabular_forecast', 'tabular_preparation', 'recommendation_context.training_capture'] as $path) {
            $before = data_get($data->inputs, $path);
            $after = data_get($inputs, $path);
            $this->need($this->hasher->hash($before) === $this->hasher->hash($after)
                && $this->jsonRepresentation($before) === $this->jsonRepresentation($after),
                'NFL source-owned capsule changes in native JSON storage.');
        }
        $configuration = data_get($inputs, 'recommendation_context.configuration');
        if (is_array($configuration)) {
            $this->need(data_get($inputs, 'recommendation_context.configuration_hash') === $this->hasher->hash($configuration),
                'NFL stored recommendation configuration hash differs.');
        }
        // Normalize business evidence before the owning UTC6 clock envelope is created.
        $frozen = new EventInputSnapshotData($data->schemaVersion, $inputs, $data->capturedAt, $data->cutoffAt,
            $data->latestSourceAvailableAt, $data->sourceTimestamps, $data->pregameSafetyStatus,
            $data->objectUri, $data->metadata, $data->sqlClockToken);
        if ($freezeClock) {
            $frozen = app(NflFrozenInputSnapshot::class)->record($frozen);
        }
        $final = $this->normalize($frozen->inputs, $connection);
        $this->need($this->hasher->hash($frozen->inputs) === $this->hasher->hash($final)
            && $this->jsonRepresentation($frozen->inputs) === $this->jsonRepresentation($final),
            'NFL owned clock envelope changed in native JSON storage.');
        $inputs = $frozen->inputs;
        $version = $pdo->getAttribute(PDO::ATTR_SERVER_VERSION);
        $code = config('app.code_version');
        $knownCode = is_string($code) && preg_match('/\A[a-f0-9]{40}\z/D', $code) === 1;
        $this->need($knownCode || app()->environment('testing'), 'NFL JSON capture code provenance unavailable.');
        $this->need($connection->getRawPdo() === $pdo && $connection->getRawReadPdo() === $read
            && $connection->transactionLevel() === $depth && $pdo->inTransaction() === $active
            && $this->hasher->hash($data->inputs) === $originalHash, 'NFL JSON capture source or physical owner changed.');

        return new EventInputSnapshotData($frozen->schemaVersion, $inputs, $frozen->capturedAt, $frozen->cutoffAt,
            $frozen->latestSourceAvailableAt, $frozen->sourceTimestamps, $frozen->pregameSafetyStatus, $frozen->objectUri,
            [...$data->metadata, 'nfl_json_storage' => ['version' => self::VERSION,
                'original_canonical_inputs_sha256' => $originalHash,
                'original_inputs_scope' => 'builder_inputs_before_optional_clock_overlay',
                'normalized_inputs_sha256' => $this->hasher->hash($inputs), 'driver' => $connection->getDriverName(),
                'storage_engine_version_sha256' => hash('sha256', (string) $version), 'code_revision' => $knownCode ? $code : null]],
            $data->sqlClockToken);
    }

    /** JSON object/list/scalar types and float bits; object key order is immaterial. */
    private function jsonRepresentation(mixed $value): array
    {
        $json = json_encode($value, JSON_THROW_ON_ERROR);
        $this->need(strlen($json) <= self::MAX_BYTES, 'NFL JSON representation exceeds storage bound.');
        $walk = function (mixed $item) use (&$walk): array {
            if ($item instanceof \stdClass) {
                $properties = get_object_vars($item);
                ksort($properties, SORT_STRING);

                return ['object', array_map($walk, $properties)];
            }
            if (is_array($item)) {
                return ['list', array_map($walk, $item)];
            }

            return [get_debug_type($item), is_float($item) ? bin2hex(pack('E', $item)) : $item];
        };

        return $walk(json_decode($json, false, 128, JSON_THROW_ON_ERROR));
    }

    private function need(bool $ok, string $reason): void
    {
        if (! $ok) {
            throw new PredictionLifecycleException($reason);
        }
    }
}
