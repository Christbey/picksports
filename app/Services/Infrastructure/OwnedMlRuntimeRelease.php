<?php

namespace App\Services\Infrastructure;

use RuntimeException;

/** Select only a reviewed release pin, never a mutable latest artifact or a pin read from the runtime. */
class OwnedMlRuntimeRelease
{
    public function selection(): ?array
    {
        if (! config('ml.runtime.owned.enabled', false)) {
            return null;
        }
        $source = $this->sourceRoot();
        $path = $source.'/ml/runtime/production-runtime.json';
        $raw = $this->read($path, 65536);
        $manifest = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        $archive = is_array($manifest) ? ($manifest['archive'] ?? null) : null;
        $target = is_array($manifest['target'] ?? null) ? $manifest['target'] : [];
        ksort($target);
        if (! is_array($manifest) || ! is_array($archive)
            || ($manifest['schema'] ?? null) !== 1 || ($manifest['kind'] ?? null) !== 'complete_owned_pbs_runtime_archive_v1'
            || ($manifest['activation_performed'] ?? null) !== false
            || $target !== ['implementation' => 'cpython', 'machine' => 'aarch64', 'system' => 'Linux', 'version' => '3.12.16']
            || ! $this->digest($archive['sha256'] ?? null) || ! $this->digest($manifest['receipt_sha256'] ?? null)
            || ! $this->digest($manifest['packager_sha256'] ?? null) || ! $this->digest($manifest['qualification_result_sha256'] ?? null)
            || ! is_int($archive['bytes'] ?? null) || $archive['bytes'] < 1 || $archive['bytes'] > 536870912
            || ! is_int($archive['expanded_file_bytes'] ?? null) || $archive['expanded_file_bytes'] < 1 || $archive['expanded_file_bytes'] > 2164260864
            || ! is_int($archive['entries'] ?? null) || $archive['entries'] < 3 || $archive['entries'] > 40002) {
            throw new RuntimeException('Owned runtime release pin is invalid.');
        }

        return ['source' => $source, 'manifest_path' => $path, 'manifest_sha256' => hash('sha256', $raw), 'manifest' => $manifest,
            'root' => $source.'/.ml-runtime', 'binary' => $source.'/.ml-runtime/python/bin/python3.12'];
    }

    public function admission(string $binary): ?array
    {
        $selected = $this->selection();
        if ($selected === null || $binary !== $selected['binary']) {
            if ($binary === $this->sourceRoot().'/.ml-runtime/python/bin/python3.12') {
                throw new RuntimeException('Owned runtime has no enabled reviewed release selection.');
            }

            return null;
        }
        if (is_link($selected['root']) || is_link($selected['root'].'/python') || ! is_dir($selected['root'].'/python')) {
            throw new RuntimeException('Owned runtime root must be a regular owned image directory.');
        }
        $result = json_decode($this->read($selected['root'].'/extraction-result.json', 4096), true, 8, JSON_THROW_ON_ERROR);
        if (($result['status'] ?? null) !== 'extracted_hash_verified_not_activated'
            || ($result['manifest_sha256'] ?? null) !== $selected['manifest_sha256']
            || ($result['archive_sha256'] ?? null) !== $selected['manifest']['archive']['sha256']
            || ($result['receipt_sha256'] ?? null) !== $selected['manifest']['receipt_sha256']
            || ($result['interpreter'] ?? null) !== $selected['binary'] || ($result['activation_performed'] ?? null) !== false) {
            throw new RuntimeException('Owned runtime extraction does not match the reviewed release pin.');
        }

        return ['selection' => $selected, 'arguments' => ['--owned-prefix-receipt', $selected['root'].'/runtime-receipt.json',
            '--owned-prefix-receipt-sha256', $selected['manifest']['receipt_sha256']]];
    }

    public function admissionArguments(string $binary): array
    {
        return $this->admission($binary)['arguments'] ?? [];
    }

    protected function sourceRoot(): string
    {
        return base_path();
    }

    private function digest(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[a-f0-9]{64}$/D', $value) === 1;
    }

    private function read(string $path, int $maximum): string
    {
        if (is_link($path) || ! is_file($path) || filesize($path) > $maximum) {
            throw new RuntimeException('Owned runtime requires a bounded regular release pin and extraction receipt.');
        }
        $raw = file_get_contents($path, false, null, 0, $maximum + 1);
        if (! is_string($raw) || strlen($raw) > $maximum) {
            throw new RuntimeException('Owned runtime pin changed or exceeded its byte budget.');
        }

        return $raw;
    }
}
