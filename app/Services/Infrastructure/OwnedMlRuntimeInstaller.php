<?php

namespace App\Services\Infrastructure;

use App\Support\Processes\InferenceProcessEnvironment;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Process;

/** Build-time only: fresh versioned image path; never replaces an installed runtime or changes model flags. */
class OwnedMlRuntimeInstaller
{
    public function __construct(private readonly OwnedMlRuntimeRelease $release, private readonly MlRuntimeProbe $probe) {}

    public function install(): array
    {
        $selected = $this->release->selection();
        if ($selected === null) {
            return ['status' => 'disabled', 'activation_performed' => false];
        }
        $lock = $this->lock($selected['source']);
        try {
            return $this->installSelected($selected);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function lock(string $root): mixed
    {
        $path = $root.'/.ml-runtime-install.lock';
        if (is_link($path)) {
            throw new RuntimeException('Owned runtime install lock must be a private regular file.');
        }
        $new = ! file_exists($path);
        $stream = @fopen($path, $new ? 'x+b' : 'r+b');
        if (! is_resource($stream)) {
            throw new RuntimeException('Owned runtime install lock is unavailable.');
        }
        try {
            if ($new && ! chmod($path, 0600)) {
                throw new RuntimeException('Owned runtime install lock cannot be made private.');
            }
            clearstatcache(true, $path);
            $current = lstat($path);
            $opened = fstat($stream);
            if (! is_array($current) || ! is_array($opened) || ($current['mode'] & 0170000) !== 0100000
                || ($current['mode'] & 0777) !== 0600 || $current['nlink'] !== 1
                || $current['ino'] !== $opened['ino'] || $current['dev'] !== $opened['dev']
                || (function_exists('posix_geteuid') && $current['uid'] !== posix_geteuid())) {
                throw new RuntimeException('Owned runtime install lock identity is invalid.');
            }
            if (! flock($stream, LOCK_EX | LOCK_NB)) {
                throw new RuntimeException('Owned runtime installation is already running.');
            }
            clearstatcache(true, $path);
            $final = lstat($path);
            if (! is_array($final) || $final['ino'] !== $opened['ino'] || $final['dev'] !== $opened['dev']) {
                throw new RuntimeException('Owned runtime install lock owner changed.');
            }

            return $stream;
        } catch (\Throwable $error) {
            fclose($stream);
            throw $error;
        }
    }

    private function installSelected(array $selected): array
    {
        if (file_exists($selected['root']) || is_link($selected['root'])) {
            $this->release->admissionArguments($selected['binary']);
            $this->probe->verify($selected['binary'], ['mlb', 'nfl']);

            return ['status' => 'existing_runtime_metadata_admitted_not_activated', 'activation_performed' => false];
        }
        $manifest = $selected['manifest'];
        $scratch = $selected['source'].'/.ml-runtime-download-'.Str::uuid();
        if (disk_free_space($selected['source']) < 2 * $manifest['archive']['bytes'] + $manifest['archive']['expanded_file_bytes'] + 2684354560
            || ! mkdir($scratch, 0700)) {
            throw new RuntimeException('Owned runtime installation requires a fresh private staging path and free-space reserve.');
        }
        $archive = $scratch.'/runtime.tar.gz';
        try {
            $this->download($archive, $manifest['archive']);
            $result = $this->extract($selected, $archive);
            if (($result['status'] ?? null) !== 'extracted_hash_verified_not_activated'
                || ($result['archive_sha256'] ?? null) !== $manifest['archive']['sha256']
                || ($result['receipt_sha256'] ?? null) !== $manifest['receipt_sha256']
                || ($result['manifest_sha256'] ?? null) !== $selected['manifest_sha256']
                || ($result['interpreter'] ?? null) !== $selected['binary'] || ($result['activation_performed'] ?? null) !== false) {
                throw new RuntimeException('Owned runtime extraction result does not match its release pin.');
            }
            $this->release->admissionArguments($selected['binary']);
            $this->probe->verify($selected['binary'], ['mlb', 'nfl']);

            return ['status' => 'installed_metadata_admitted_not_activated', 'archive_sha256' => $manifest['archive']['sha256'],
                'receipt_sha256' => $manifest['receipt_sha256'], 'activation_performed' => false];
        } finally {
            if (is_file($archive) && ! is_link($archive)) {
                unlink($archive);
            }
            rmdir($scratch);
        }
    }

    protected function download(string $destination, array $expected): void
    {
        $prefix = trim((string) config('ml.storage.prefix', 'ml'), '/');
        if (preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_\/-]{0,127}$/D', $prefix) !== 1) {
            throw new RuntimeException('Owned runtime storage prefix is invalid.');
        }
        $disk = config('filesystems.disks.'.config('ml.storage.disk'));
        if (! is_array($disk) || ! in_array($disk['driver'] ?? null, ['s3', 'local'], true)) {
            throw new RuntimeException('Owned runtime requires the existing authorized object-storage disk.');
        }
        // Separate client settings bound this read without changing the application's shared disk.
        $storage = Storage::build([...$disk, 'throw' => true,
            'http' => [...(array) ($disk['http'] ?? []), 'timeout' => 120, 'connect_timeout' => 10, 'read_timeout' => 10, 'verify' => true]]);
        $input = $storage->readStream($prefix.'/runtimes/owned/'.$expected['sha256'].'.tar.gz');
        if (! is_resource($input)) {
            throw new RuntimeException('Pinned owned runtime archive is unavailable.');
        }
        $output = null;
        try {
            $output = fopen($destination, 'x+b');
            if (! is_resource($output) || ! chmod($destination, 0600)) {
                throw new RuntimeException('Owned runtime private download could not be created.');
            }
            $deadline = microtime(true) + 120;
            $bytes = 0;
            $hash = hash_init('sha256');
            while (! feof($input)) {
                $chunk = fread($input, 65536);
                if (! is_string($chunk) || ($chunk === '' && ! feof($input))) {
                    throw new RuntimeException('Owned runtime archive stream stopped unexpectedly.');
                }
                $bytes += strlen($chunk);
                if ($bytes > $expected['bytes'] || microtime(true) > $deadline || fwrite($output, $chunk) !== strlen($chunk)) {
                    throw new RuntimeException('Owned runtime archive download exceeded its byte/time boundary.');
                }
                hash_update($hash, $chunk);
            }
            if ($bytes !== $expected['bytes'] || ! hash_equals($expected['sha256'], hash_final($hash))) {
                throw new RuntimeException('Owned runtime archive does not match the reviewed bytes.');
            }
            fflush($output);
        } finally {
            fclose($input);
            if (is_resource($output)) {
                fclose($output);
            }
        }
    }

    protected function extract(array $selected, string $archive): array
    {
        $binary = (string) config('ml.runtime.owned.bootstrap_python', '/usr/bin/python3');
        if (! str_starts_with($binary, '/') || ! is_file($binary) || ! is_executable($binary)) {
            throw new RuntimeException('Owned runtime extraction requires an existing absolute bootstrap interpreter.');
        }
        $environment = InferenceProcessEnvironment::forPython('');
        foreach (['OMP_NUM_THREADS', 'OPENBLAS_NUM_THREADS', 'MKL_NUM_THREADS'] as $key) {
            $environment[$key] = '1';
        }
        $process = new Process([$binary, '-I', '-B', '-S', $selected['source'].'/scripts/extract-owned-ml-runtime.py',
            '--archive', $archive, '--manifest', $selected['manifest_path'], '--source', $selected['source'],
            '--destination', $selected['root']], $selected['source'], $environment, null, 240);
        $output = '';
        $bytes = 0;
        try {
            $process->run(function (string $type, string $buffer) use ($process, &$output, &$bytes): void {
                $bytes += strlen($buffer);
                if ($bytes > 32768) {
                    $process->stop(0);
                    throw new RuntimeException('Owned runtime extraction output exceeded its budget.');
                }
                if ($type === Process::OUT) {
                    $output .= $buffer;
                }
                $process->clearOutput();
                $process->clearErrorOutput();
            });
            if (! $process->isSuccessful()) {
                throw new RuntimeException('Owned runtime archive extraction refused; existing runtime remains unchanged.');
            }

            return json_decode($output, true, 8, JSON_THROW_ON_ERROR);
        } finally {
            $process->stop(0);
        }
    }
}
