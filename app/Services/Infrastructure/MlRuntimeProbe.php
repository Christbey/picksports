<?php

namespace App\Services\Infrastructure;

use App\Support\Processes\InferenceProcessEnvironment;
use Closure;
use RuntimeException;
use Symfony\Component\Process\Process;

class MlRuntimeProbe
{
    protected function timeoutSeconds(): float
    {
        return 20;
    }

    protected function verifyOwnedEnvelope(array $selected, ?Closure $beforeStart = null): void
    {
        $bootstrap = (string) config('ml.runtime.owned.bootstrap_python', '/usr/bin/python3');
        if (! str_starts_with($bootstrap, '/') || ! is_file($bootstrap) || ! is_executable($bootstrap)) {
            throw new RuntimeException('Owned runtime requires an absolute trusted bootstrap interpreter.');
        }
        $environment = InferenceProcessEnvironment::forPython('');
        $process = new Process([$bootstrap, '-I', '-B', '-S', base_path('scripts/check-owned-runtime-envelope.py'),
            '--source', $selected['source'], '--prefix', $selected['root'].'/python',
            '--receipt', $selected['root'].'/runtime-receipt.json',
            '--receipt-sha256', $selected['manifest']['receipt_sha256']], base_path(), $environment, null, 20);
        $output = '';
        $bytes = 0;
        try {
            $beforeStart?->__invoke($process);
            $process->run(function (string $type, string $buffer) use ($process, &$output, &$bytes): void {
                $bytes += strlen($buffer);
                if ($bytes > 32768) {
                    $process->stop(0);
                    throw new RuntimeException('Owned runtime envelope output exceeded its budget.');
                }
                if ($type === Process::OUT) {
                    $output .= $buffer;
                }
                $process->clearOutput();
                $process->clearErrorOutput();
            });
            $result = json_decode($output, true, 8, JSON_THROW_ON_ERROR);
            if (! $process->isSuccessful() || ($result['status'] ?? null) !== 'envelope_verified_without_runtime_execution'
                || ($result['receipt_sha256'] ?? null) !== $selected['manifest']['receipt_sha256']) {
                throw new RuntimeException('Owned runtime envelope refused before interpreter execution.');
            }
        } catch (\Throwable) {
            throw new RuntimeException('Owned runtime envelope refused before interpreter execution.');
        } finally {
            $process->stop(0);
        }
    }

    public function verify(string $binary, array $sports, ?Closure $beforeStart = null): void
    {
        if (! str_starts_with($binary, '/') || ! is_file($binary) || ! is_executable($binary)) {
            throw new RuntimeException('ML runtime preflight: configured interpreter must be an existing absolute executable.');
        }

        $owned = app(OwnedMlRuntimeRelease::class)->admission($binary);
        if ($owned !== null) {
            $this->verifyOwnedEnvelope($owned['selection'], $beforeStart);
        }
        $command = [$binary, '-I', '-B', base_path('scripts/check-ml-runtime.py'), '--source', base_path(),
            ...($owned['arguments'] ?? [])];
        foreach ($sports as $sport) {
            $command[] = '--sport';
            $command[] = $sport;
        }
        $environment = array_fill_keys(array_unique(array_merge(array_keys($_SERVER), array_keys($_ENV), array_keys(getenv()))), false);
        $environment = array_merge($environment, ['PATH' => '/usr/bin:/bin', 'LANG' => 'C.UTF-8', 'PYTHONDONTWRITEBYTECODE' => '1', 'PYTHONNOUSERSITE' => '1']);
        foreach (['OMP_NUM_THREADS', 'OPENBLAS_NUM_THREADS', 'MKL_NUM_THREADS', 'NUMEXPR_NUM_THREADS', 'VECLIB_MAXIMUM_THREADS', 'NUMBA_NUM_THREADS'] as $key) {
            $environment[$key] = '1';
        }
        $process = new Process($command, base_path(), $environment, null, $this->timeoutSeconds());
        $bytes = 0;
        $output = '';
        try {
            $beforeStart?->__invoke($process);
            $process->run(function (string $type, string $buffer) use (&$bytes, &$output, $process): void {
                $bytes += strlen($buffer);
                if ($bytes > 32768) {
                    $process->stop(0);
                    throw new RuntimeException('output_budget');
                }
                if ($type === Process::OUT) {
                    $output .= $buffer;
                }
                $process->clearOutput();
                $process->clearErrorOutput();
            });
            $result = json_decode($output, true, 8, JSON_THROW_ON_ERROR);
            if (! $process->isSuccessful() || ($result['status'] ?? null) !== 'ready' || ($result['sports'] ?? null) !== $sports) {
                throw new RuntimeException('runtime_refused');
            }
        } catch (\Throwable) {
            throw new RuntimeException('ML runtime preflight refused; provision and qualify the release-matched runtime before migrations.');
        } finally {
            $process->stop(0);
        }
    }
}
