<?php

namespace App\Services\CFB\Elo;

use App\Services\Predictions\CanonicalPayloadHasher;
use RuntimeException;
use Throwable;

/** Exclusive local review artifact, never an apply instruction or public storage object. */
final class CfbFinalStartRecoveryPlanFile
{
    public function __construct(private readonly CanonicalPayloadHasher $hasher) {}

    public function write(array $plan, string $directory): array
    {
        $this->bounded($plan);
        if (($plan['schema'] ?? null) !== 'cfb-final-start-recovery-plan-v1'
            || ($plan['apply_available'] ?? null) !== false || ! is_string($plan['plan_hash'] ?? null)
            || ! hash_equals($plan['plan_hash'], $this->hasher->hash(array_diff_key($plan, ['plan_hash' => true])))) {
            throw new RuntimeException('Recovery review plan integrity refused.');
        }
        $body = $this->hasher->encode($plan)."\n";
        if (strlen($body) > 65536) {
            throw new RuntimeException('Recovery review plan exceeds 64 KiB.');
        }
        $directory = $this->validateDirectory($directory);
        $path = $directory.'/cfb-final-start-plan-'.bin2hex(random_bytes(16)).'.json';
        $handle = @fopen($path, 'x+b');
        if (! is_resource($handle)) {
            throw new RuntimeException('Exclusive recovery review artifact creation failed.');
        }
        try {
            if (! chmod($path, 0600)) {
                throw new RuntimeException('Recovery review artifact permissions failed.');
            }
            $opened = fstat($handle);
            if ($opened === false || ($opened['mode'] & 0170000) !== 0100000 || $opened['nlink'] !== 1
                || $opened['uid'] !== posix_geteuid() || ($opened['mode'] & 0777) !== 0600) {
                throw new RuntimeException('Recovery review artifact ownership refused.');
            }
            for ($written = 0, $length = strlen($body); $written < $length;) {
                $count = fwrite($handle, substr($body, $written));
                if ($count === false || $count === 0) {
                    throw new RuntimeException('Recovery review artifact write failed.');
                }
                $written += $count;
            }
            if (! fflush($handle) || ! fsync($handle)) {
                throw new RuntimeException('Recovery review artifact durable flush failed.');
            }
            if (fseek($handle, 0) !== 0) {
                throw new RuntimeException('Recovery review artifact readback seek failed.');
            }
            $readback = stream_get_contents($handle, 65537);
            if (! is_string($readback) || ! hash_equals(hash('sha256', $body), hash('sha256', $readback))) {
                throw new RuntimeException('Recovery review artifact readback mismatch.');
            }
            clearstatcache(true, $path);
            $stored = lstat($path);
            if ($stored === false || is_link($path) || $stored['dev'] !== $opened['dev'] || $stored['ino'] !== $opened['ino']
                || $stored['nlink'] !== 1 || $stored['uid'] !== $opened['uid'] || ($stored['mode'] & 0777) !== 0600 || $stored['size'] !== strlen($body)) {
                throw new RuntimeException('Recovery review artifact final identity refused.');
            }
        } catch (Throwable $error) {
            $owned = fstat($handle);
            fclose($handle);
            clearstatcache(true, $path);
            $actual = @lstat($path);
            if ($owned !== false && $actual !== false && ! is_link($path)
                && $actual['dev'] === $owned['dev'] && $actual['ino'] === $owned['ino']
                && ($actual['mode'] & 0170000) === 0100000 && $actual['nlink'] === 1) {
                @unlink($path);
            }
            throw $error;
        }
        fclose($handle);

        return ['path' => $path, 'bytes' => strlen($body), 'sha256' => hash('sha256', $body), 'plan_hash' => $plan['plan_hash']];
    }

    /** Validate before any explicit provider acquisition as well as immediately before file creation. */
    public function validateDirectory(string $directory): string
    {
        if (! function_exists('posix_geteuid') || ! function_exists('fsync') || $directory === ''
            || $directory[0] !== '/' || str_contains($directory, "\0") || strlen($directory) > 4096) {
            throw new RuntimeException('Recovery private directory capability refused.');
        }
        $directory = rtrim($directory, '/');
        clearstatcache(true, $directory);
        $stat = is_dir($directory) ? @lstat($directory) : false;
        if ($stat === false || is_link($directory) || realpath($directory) !== $directory
            || ($stat['mode'] & 0170000) !== 0040000 || ($stat['mode'] & 0777) !== 0700
            || $stat['uid'] !== posix_geteuid()) {
            throw new RuntimeException('Recovery plans require an existing owned nonsymlink 0700 directory.');
        }

        return $directory;
    }

    private function bounded(array $plan): void
    {
        $stack = [[$plan, 0]];
        $nodes = 0;
        $bytes = 0;
        while ($stack !== []) {
            [$value, $depth] = array_pop($stack);
            if ($depth > 16 || ++$nodes > 4096) {
                throw new RuntimeException('Recovery review plan structure exceeds its bound.');
            }
            if (is_array($value)) {
                foreach ($value as $key => $child) {
                    if (is_string($key)) {
                        $bytes += strlen($key);
                        if (strlen($key) > 128) {
                            throw new RuntimeException('Recovery review plan key exceeds its bound.');
                        }
                    }
                    if (count($stack) >= 4096) {
                        throw new RuntimeException('Recovery review plan structure exceeds its bound.');
                    }
                    $stack[] = [$child, $depth + 1];
                }
            } elseif (is_string($value)) {
                $bytes += strlen($value);
                if (strlen($value) > 4096) {
                    throw new RuntimeException('Recovery review plan scalar exceeds its bound.');
                }
            } elseif (! is_null($value) && ! is_bool($value) && ! is_int($value)
                && (! is_float($value) || ! is_finite($value))) {
                throw new RuntimeException('Recovery review plan scalar type refused.');
            }
            if ($bytes > 65536) {
                throw new RuntimeException('Recovery review plan scalar bytes exceed its bound.');
            }
        }
    }
}
