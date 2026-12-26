<?php

namespace App\Services\ProviderData;

use Illuminate\Container\Attributes\Scoped;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/** Read immutable, content-addressed v1 packs. Cache one table and at most two packs per request. */
#[Scoped]
final class HistoricalJsonReader
{
    public const MARKER = '_picksports_history_v1';

    private const ROOT = 'providers/historical-staging/20261225-v1';

    private const CATALOG = '4a2c6d2615f5aa3bd54ade5ded3abf0e64dec5a26d89ec53aaa9538789ac9b01';

    private array $index = [];

    private array $packs = [];

    public function __construct(private readonly string $catalog = self::CATALOG) {}

    private function read(string $kind, string $hash): array
    {
        if (! preg_match('/\A[a-f0-9]{64}\z/', $hash)) {
            throw new RuntimeException('Invalid historical object hash.');
        }
        $stream = Storage::disk('s3')->readStream(self::ROOT."/$kind/$hash.json.gz");
        if (! is_resource($stream)) {
            throw new RuntimeException('Historical object unavailable.');
        }
        try {
            $bytes = stream_get_contents($stream, 16777217);
        } finally {
            fclose($stream);
        }
        if ($bytes === false || strlen($bytes) > 16777216 || ! hash_equals($hash, hash('sha256', $bytes))) {
            throw new RuntimeException('Historical object failed integrity check.');
        }
        $json = gzdecode($bytes, 33554433);
        if ($json === false || strlen($json) > 33554432) {
            throw new RuntimeException('Historical object exceeds decode limit.');
        }

        return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    }

    private function pack(string $table, int $number): array
    {
        if (($this->index['table'] ?? null) !== $table) {
            $catalog = $this->read('catalog', $this->catalog);
            if (($catalog['version'] ?? null) !== 1 || ! isset($catalog['indexes'][$table]) || ! preg_match('/\A[a-z_]+\z/', $table)) {
                throw new RuntimeException('Unknown historical table.');
            }
            $this->packs = [];
            $index = $this->read("$table/index", $catalog['indexes'][$table]);
            if (($index['table'] ?? null) !== $table || ($index['schema'] ?? null) !== 1 || ! ($index['done'] ?? false)) {
                throw new RuntimeException('Incomplete historical index.');
            }
            unset($index['owners']);
            $this->index = $index;
        }
        if (! isset($this->packs[$number])) {
            $entry = $this->index['packs'][$number] ?? throw new RuntimeException('Missing historical pack.');
            if (count($this->packs) >= 2) {
                unset($this->packs[array_key_first($this->packs)]);
            }
            $pack = $this->read("$table/packs", $entry[0]);
            if ($pack['table'] !== $table || $pack['sequence'] !== $number || $pack['fields'] !== $this->index['fields'] || count($pack['rows']) !== $entry[3] || count($pack['payloads']) !== $entry[4]) {
                throw new RuntimeException('Historical pack identity mismatch.');
            }
            $pack['rows'] = array_column($pack['rows'], null, 'id');
            if (count($pack['rows']) !== $entry[3]) {
                throw new RuntimeException('Duplicate historical row identity.');
            }
            $this->packs[$number] = $pack;
        }

        return $this->packs[$number];
    }

    /** @return array<string,string|null> Original MySQL JSON strings, including any nested references. */
    public function payload(string $table, int|string $id, int $number, array $identity = []): array
    {
        $row = $this->pack($table, $number)['rows'][$id] ?? throw new RuntimeException('Historical row missing.');
        foreach ($identity as $key => $value) {
            if (! isset($row[$key]) || $value === null || (string) $row[$key] !== (string) $value) {
                throw new RuntimeException('Historical row context changed.');
            }
        }
        $doc = $this->pack($table, $row['owner'])['payloads'][$row['digest']] ?? throw new RuntimeException('Historical payload missing.');
        $encoded = json_encode($doc, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        if (array_keys($doc) !== $this->index['fields'] || ! hash_equals($row['digest'], hash('sha256', $encoded))) {
            throw new RuntimeException('Historical payload digest mismatch.');
        }

        return $doc;
    }

    public function resolve(string $table, string $field, int|string $id, array $pointer, array $identity = []): array
    {
        $ref = $pointer[self::MARKER] ?? null;
        if (! is_int($ref['pack'] ?? null) || ! is_string($ref['sha256'] ?? null) || count($pointer) !== 1) {
            throw new RuntimeException('Invalid historical reference.');
        }
        $raw = $this->payload($table, $id, $ref['pack'], $identity)[$field] ?? throw new RuntimeException('Historical field missing.');
        if (! hash_equals($ref['sha256'], hash('sha256', $raw))) {
            throw new RuntimeException('Historical field checksum mismatch.');
        }

        return json_decode($raw,true,512,JSON_THROW_ON_ERROR);
    }
}
