<?php

namespace App\Services\CFB\Elo;

use RuntimeException;

/**
 * Unwired private regular-file reader. No SQL/cache/provider access.
 * The caller supplies an already-open descriptor (future CLI STDIN redirection).
 * This class never opens a pathname; it rejects nonregular input before reading.
 * No OS O_NOFOLLOW or protection against hostile same-UID concurrent in-place writes is claimed.
 */
final class CfbFinalStartRecoveryPlanReader
{
    public function __construct(private readonly CfbFinalStartRecoveryPlanFile $files,
        private readonly CfbFinalStartPlanAdmission $admission) {}

    public function read(mixed $handle, string $path, string $expectedFileHash, string $expectedPlanHash): array
    {
        if ($path === '' || $path[0] !== '/' || str_contains($path, "\0") || strlen($path) > 4096
            || preg_match('/\A[a-f0-9]{64}\z/D', $expectedFileHash) !== 1
            || preg_match('/\A[a-f0-9]{64}\z/D', $expectedPlanHash) !== 1) {
            throw new RuntimeException('Recovery plan path/hash refused.');
        }
        $directory = $this->files->validateDirectory(dirname($path));
        if ($path !== $directory.'/'.basename($path)) {
            throw new RuntimeException('Recovery plan path must be canonical.');
        }
        clearstatcache(true, $path);
        $before = @lstat($path);
        $this->regular($before);
        if (is_link($path)) {
            throw new RuntimeException('Recovery plan symlink refused.');
        }
        if (! is_resource($handle) || get_resource_type($handle) !== 'stream') {
            throw new RuntimeException('Recovery plan requires an already-open stream descriptor.');
        }
        $opened = fstat($handle);
        $this->regular($opened); // Reject pipe/FIFO/TTY/socket before any read or seek.
        if (ftell($handle) !== 0) {
            throw new RuntimeException('Recovery plan descriptor must begin at byte zero.');
        }
        $opened = fstat($handle);
        $this->regular($opened);
        $this->same($before, $opened);
        $body = stream_get_contents($handle, CfbFinalStartPlanAdmission::MAX_BYTES + 1);
        if (! is_string($body) || strlen($body) !== $opened['size']
            || strlen($body) > CfbFinalStartPlanAdmission::MAX_BYTES
            || ! hash_equals($expectedFileHash, hash('sha256', $body))) {
            throw new RuntimeException('Recovery plan body/hash refused.');
        }
        $after = fstat($handle);
        $this->regular($after);
        $this->same($opened, $after);
        clearstatcache(true, $path);
        $pathAfter = @lstat($path);
        $this->regular($pathAfter);
        if (is_link($path)) {
            throw new RuntimeException('Recovery plan pathname replacement refused.');
        }
        $this->same($after, $pathAfter);
        $this->files->validateDirectory($directory);
        // Do not parse, expose or use the body before the final descriptor/path checks.
        $plan = json_decode($body, true, 17, JSON_THROW_ON_ERROR);
        if (! is_array($plan)) {
            throw new RuntimeException('Recovery plan JSON must be an object.');
        }

        return $this->admission->validate($plan, $expectedPlanHash);
    }

    private function regular(array|false $stat): void
    {
        if ($stat === false || ($stat['mode'] & 0170000) !== 0100000 || ($stat['mode'] & 0777) !== 0600
            || $stat['nlink'] !== 1 || $stat['uid'] !== posix_geteuid()
            || $stat['size'] < 1 || $stat['size'] > CfbFinalStartPlanAdmission::MAX_BYTES) {
            throw new RuntimeException('Recovery plan requires an owned0600 single-link bounded regular file.');
        }
    }

    private function same(array $left, array $right): void
    {
        foreach (['dev', 'ino', 'uid', 'mode', 'nlink', 'size', 'mtime', 'ctime'] as $key) {
            if ($left[$key] !== $right[$key]) {
                throw new RuntimeException('Recovery plan identity changed.');
            }
        }
    }
}
