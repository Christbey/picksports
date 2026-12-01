<?php

namespace App\Services\CFB\Elo;

use RuntimeException;

/** Bounded private operator input; document admission remains the owning service's responsibility. */
final class CfbFinalStartRecoveryDocumentFile
{
    public function __construct(private readonly CfbFinalStartRecoveryPlanFile $files) {}

    public function read(string $path): array
    {
        if ($path === '' || strlen($path) > 4096 || $path[0] !== '/' || str_contains($path, "\0")) {
            throw new RuntimeException('Recovery document path refused.');
        }
        $directory = $this->files->validateDirectory(dirname($path));
        if ($directory.'/'.basename($path) !== $path) {
            throw new RuntimeException('Recovery document path is not canonical.');
        }
        clearstatcache(true, $path);
        $before = @lstat($path);
        $this->regular($before);
        if (is_link($path)) {
            throw new RuntimeException('Recovery document symlink refused.');
        }
        $handle = @fopen($path, 'rb');
        if (! is_resource($handle)) {
            throw new RuntimeException('Recovery document open failed.');
        }
        try {
            $opened = fstat($handle);
            $this->regular($opened);
            $this->same($before, $opened);
            $body = stream_get_contents($handle, 262145);
            if (! is_string($body) || strlen($body) > 262144 || ! feof($handle) || strlen($body) !== $opened['size']) {
                throw new RuntimeException('Recovery document read exceeds its bound or changed.');
            }
            $after = fstat($handle);
            $this->regular($after);
            $this->same($opened, $after);
            $this->files->validateDirectory($directory);
            clearstatcache(true, $path);
            $named = @lstat($path);
            $this->regular($named);
            $this->same($opened, $named);
            if (is_link($path) || ! str_starts_with(ltrim($body), '{')) {
                throw new RuntimeException('Recovery document identity or JSON object refused.');
            }
            $document = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
            if (! is_array($document)) {
                throw new RuntimeException('Recovery document must be a JSON object.');
            }

            return $document;
        } finally {
            fclose($handle);
        }
    }

    private function regular(array|false $stat): void
    {
        if ($stat === false || ($stat['mode'] & 0170000) !== 0100000 || ($stat['mode'] & 0777) !== 0600
            || $stat['uid'] !== posix_geteuid() || $stat['nlink'] !== 1 || $stat['size'] < 2 || $stat['size'] > 262144) {
            throw new RuntimeException('Recovery documents require an owned single-link 0600 regular file up to 256 KiB.');
        }
    }

    private function same(array $first, array $second): void
    {
        foreach (['dev', 'ino', 'size', 'mtime', 'ctime', 'uid', 'mode', 'nlink'] as $key) {
            if ($first[$key] !== $second[$key]) {
                throw new RuntimeException('Recovery document changed during read.');
            }
        }
    }
}
