<?php

namespace App\Services\CFB\Data;

use Illuminate\Container\Attributes\Scoped;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/** A revision is an immutable per-game ESPN response, shared by all of its plays. */
#[Scoped]
final class CfbArchivedPlays
{
    public const POINTER = ['_cfb_s3_plays_v1' => 1];

    private ?string $loaded = null;

    private array $items = [];

    public function verify(int $game, string $revision): void
    {
        if ($game < 1 || ! preg_match('/\A[a-f0-9]{64}\z/', $revision) || config('cfb.data.source_disk') !== 's3') {
            throw new RuntimeException('Invalid CFB play archive identity.');
        }
        $key = "cfb/sources/$game/plays/$revision.json";
        if ($this->loaded === $key) {
            return;
        }
        $stream = Storage::disk('s3')->readStream($key);
        if (! is_resource($stream)) {
            throw new RuntimeException('CFB play archive unavailable.');
        }
        try {
            $raw = stream_get_contents($stream, 16777217);
        } finally {
            fclose($stream);
        }
        if (! is_string($raw) || strlen($raw) > 16777216 || ! hash_equals($revision, hash('sha256', $raw))) {
            throw new RuntimeException('CFB play archive integrity failure.');
        }
        $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        $items = [];
        foreach ($data['items'] ?? [] as $item) {
            $id = (string) ($item['id'] ?? '');
            if ($id === '' || isset($items[$id]) || $item === self::POINTER) {
                throw new RuntimeException('Ambiguous CFB archived play identity.');
            }
            $items[$id] = $item;
        }
        if (! $items || count($items) !== (int) ($data['count'] ?? -1)) {
            throw new RuntimeException('Incomplete CFB archived plays.');
        }
        $this->loaded = $key;
        $this->items = $items;
    }

    public function play(int $game, string $revision, string $id): array
    {
        $this->verify($game, $revision);

        return $this->items[$id] ?? throw new RuntimeException('CFB archived play missing.');
    }
}
