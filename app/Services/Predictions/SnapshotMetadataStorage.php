<?php

namespace App\Services\Predictions;

use App\Models\SnapshotMetadataPayload;
use RuntimeException;

class SnapshotMetadataStorage
{
    public const REFERENCE_PREFIX = 'picksports:snapshot-metadata:gzip-v1:';

    private const MAXIMUM_JSON_BYTES = 8388608;

    /**
     * @param  array<array-key, mixed>|null  $metadata
     * @return array<array-key, mixed>|string|null
     */
    public function prepare(?array $metadata, string $sport): array|string|null
    {
        if ($metadata === null || ! config('snapshot-storage.share_metadata')
            || ! in_array($sport, config('snapshot-storage.sports', []), true)) {
            return $metadata;
        }

        $bytes = strlen(json_encode($metadata, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
        if ($bytes < (int) config('snapshot-storage.minimum_json_bytes') || $bytes > $this->limit()) {
            return $metadata;
        }

        return $this->store($metadata);
    }

    /**
     * @param  array<array-key, mixed>  $metadata
     */
    public function store(array $metadata): string
    {
        return $this->storeJson($this->encode($metadata));
    }

    public function storeJson(string $json): string
    {
        if (strlen($json) > $this->limit()) {
            throw new RuntimeException('Snapshot metadata exceeds the size limit.');
        }
        $this->jsonSignature($json);
        $compressed = gzencode($json, 6);
        if ($compressed === false) {
            throw new RuntimeException('Snapshot metadata compression failed.');
        }

        $hash = hash('sha256', $json);
        $payload = SnapshotMetadataPayload::query()->select($this->boundedColumns(strlen($json)))->firstOrCreate(['sha256' => $hash], [
            'compressed_sha256' => hash('sha256', $compressed),
            'json_bytes' => strlen($json),
            'compressed_bytes' => strlen($compressed),
            'payload' => base64_encode($compressed),
        ]);
        $this->assertBoundedMarker($payload);
        $payload = $this->boundedPayload($hash, strlen($json));
        if ($payload === null || $this->decodeJson($payload, strlen($json)) !== $json) {
            throw new RuntimeException('Snapshot metadata failed exact read-back verification.');
        }

        return self::REFERENCE_PREFIX.$hash;
    }

    /**
     * @return array<array-key, mixed>|null
     */
    public function resolve(?string $raw, ?SnapshotMetadataPayload $loaded = null): ?array
    {
        if ($raw === null) {
            return null;
        }

        $value = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        if ($value === null || is_array($value)) {
            return $value;
        }

        if (! is_string($value) || ! $this->isReference($value)) {
            throw new RuntimeException('Unsupported snapshot metadata value.');
        }

        return json_decode($this->originalJson($value, $loaded), true, 512, JSON_THROW_ON_ERROR);
    }

    public function originalJson(string $reference, ?SnapshotMetadataPayload $loaded = null, ?int $maximumBytes = null): string
    {
        if (! $this->isReference($reference)) {
            throw new RuntimeException('Unsupported snapshot metadata reference.');
        }
        $hash = substr($reference, strlen(self::REFERENCE_PREFIX));
        $payload = $loaded !== null && hash_equals($hash, $loaded->sha256)
            ? $loaded : $this->boundedPayload($hash, $maximumBytes);
        if ($payload === null) {
            throw new RuntimeException('Referenced snapshot metadata is missing.');
        }

        return $this->decodeJson($payload, $maximumBytes);
    }

    public function jsonSignature(string $json): string
    {
        $value = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
        if (! is_array($value) && ! is_object($value)) {
            throw new RuntimeException('Snapshot metadata must contain an array or object.');
        }

        return hash('sha256', json_encode($this->canonicalValue($value), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
    }

    private function canonicalValue(mixed $value): mixed
    {
        if (is_object($value)) {
            $fields = get_object_vars($value);
            ksort($fields);

            return (object) array_map($this->canonicalValue(...), $fields);
        }

        return is_array($value) ? array_map($this->canonicalValue(...), $value) : $value;
    }

    public function isReference(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A'.preg_quote(self::REFERENCE_PREFIX, '/').'[a-f0-9]{64}\z/', $value) === 1;
    }

    /**
     * @param  array<array-key, mixed>  $metadata
     */
    public function encode(array $metadata): string
    {
        $json = json_encode($metadata, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        if (strlen($json) > $this->limit()) {
            throw new RuntimeException('Snapshot metadata exceeds the size limit.');
        }

        return $json;
    }

    /** Guard the payload in the final SQL SELECT, not only with an earlier byte probe. */
    private function boundedColumns(?int $maximumBytes): array
    {
        $limit = $this->decodeLimit($maximumBytes);
        $base64 = (int) ceil(($limit + 65536) / 3) * 4;
        $connection = (new SnapshotMetadataPayload)->getConnection();
        $grammar = $connection->getQueryGrammar();
        $length = $connection->getDriverName() === 'sqlite' ? 'LENGTH(CAST(%s AS BLOB))' : 'OCTET_LENGTH(%s)';
        $bounds = ['sha256' => 64, 'compressed_sha256' => 64, 'json_bytes' => 32, 'compressed_bytes' => 32, 'payload' => $base64];
        $conditions = [];
        foreach ($bounds as $field => $bytes) {
            $column = $grammar->wrap($field);
            $conditions[] = '('.$column.' IS NOT NULL AND '.sprintf($length, $column).' <= '.$bytes.')';
        }
        $conditions[] = $grammar->wrap('json_bytes').' BETWEEN 1 AND '.$limit;
        $conditions[] = $grammar->wrap('compressed_bytes').' BETWEEN 1 AND '.($limit + 65536);
        $valid = implode(' AND ', $conditions);
        $columns = [];
        foreach ($bounds as $field => $bytes) {
            $column = $grammar->wrap($field);
            $columns[] = $connection->raw('CASE WHEN '.$valid.' THEN '.$column.' ELSE NULL END AS '.$column);
        }
        $columns[] = $connection->raw('CASE WHEN '.$valid.' THEN 0 ELSE 1 END AS __metadata_payload_oversized');

        return $columns;
    }

    private function boundedPayload(string $hash, ?int $maximumBytes): ?SnapshotMetadataPayload
    {
        $prototype = new SnapshotMetadataPayload;
        $connection = $prototype->getConnection();
        $pdo = $connection->getPdo();
        $row = $connection->table($prototype->getTable())->useWritePdo()->where('sha256', $hash)
            ->first($this->boundedColumns($maximumBytes));
        if ($connection->getPdo() !== $pdo) {
            throw new RuntimeException('Snapshot metadata owner PDO changed.');
        }
        if ($row === null) {
            return null;
        }
        $prototype->setRawAttributes((array) $row, true);
        $this->assertBoundedMarker($prototype);

        return $prototype;
    }

    private function assertBoundedMarker(SnapshotMetadataPayload $payload): void
    {
        $raw = $payload->getAttributes();
        // Newly created instances have no SQL marker; the following bounded raw read verifies their stored bytes.
        if (array_key_exists('__metadata_payload_oversized', $raw)
            && ! in_array($raw['__metadata_payload_oversized'], [0, '0'], true)) {
            throw new RuntimeException('Snapshot metadata stored payload exceeds its byte budget.');
        }
    }

    private function decodeLimit(?int $maximumBytes): int
    {
        if ($maximumBytes !== null && $maximumBytes < 1) {
            throw new RuntimeException('Snapshot metadata decode ceiling is invalid.');
        }

        return min($this->limit(), $maximumBytes ?? self::MAXIMUM_JSON_BYTES);
    }

    private function decodeJson(SnapshotMetadataPayload $payload, ?int $maximumBytes = null): string
    {
        if ($maximumBytes !== null && $maximumBytes < 1) {
            throw new RuntimeException('Snapshot metadata decode ceiling is invalid.');
        }
        $this->assertBoundedMarker($payload);
        $limit = $this->decodeLimit($maximumBytes);
        if ($payload->json_bytes < 1 || $payload->json_bytes > $limit
            || $payload->compressed_bytes < 1 || $payload->compressed_bytes > $limit + 65536
            || strlen($payload->payload) > (int) ceil(($limit + 65536) / 3) * 4) {
            throw new RuntimeException('Snapshot metadata size is invalid.');
        }

        $compressed = base64_decode($payload->payload, true);
        if ($compressed === false || strlen($compressed) !== $payload->compressed_bytes
            || ! hash_equals($payload->compressed_sha256, hash('sha256', $compressed))) {
            throw new RuntimeException('Snapshot metadata compressed checksum mismatch.');
        }

        $json = @gzdecode($compressed, $limit + 1);
        if ($json === false || strlen($json) !== $payload->json_bytes
            || ! hash_equals($payload->sha256, hash('sha256', $json))) {
            throw new RuntimeException('Snapshot metadata JSON checksum mismatch.');
        }

        $this->jsonSignature($json);

        return $json;
    }

    private function limit(): int
    {
        return min(self::MAXIMUM_JSON_BYTES, max(1, (int) config('snapshot-storage.maximum_json_bytes', self::MAXIMUM_JSON_BYTES)));
    }
}
