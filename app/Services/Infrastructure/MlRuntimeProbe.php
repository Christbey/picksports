<?php

namespace App\Services\Infrastructure;

use RuntimeException;
use Symfony\Component\Process\Process;

class MlRuntimeProbe
{
    protected function timeoutSeconds(): float
    {
        return 20;
    }

    public function verify(string $binary, array $sports): void
    {
        if (! str_starts_with($binary, '/') || ! is_file($binary) || ! is_executable($binary)) {
            throw new RuntimeException('ML runtime preflight: configured interpreter must be an existing absolute executable.');
        }

        $command = [$binary, '-I', '-B', base_path('scripts/check-ml-runtime.py'), '--source', base_path()];
        foreach ($sports as $sport) {
            $command[] = '--sport';
            $command[] = $sport;
        }
        $environment = array_fill_keys(array_unique(array_merge(array_keys($_SERVER), array_keys($_ENV), array_keys(getenv()))), false);
        $environment = array_merge($environment, ['PATH' => '/usr/bin:/bin', 'LANG' => 'C.UTF-8', 'PYTHONDONTWRITEBYTECODE' => '1', 'PYTHONNOUSERSITE' => '1']);
        $process = new Process($command, base_path(), $environment, null, $this->timeoutSeconds());
        $bytes = 0;
        $output = '';
        try {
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
        } catch (\Throwable $error) {
            $process->stop(0);
            throw new RuntimeException('ML runtime preflight refused; provision and qualify the release-matched runtime before migrations.');
        }
    }
}
