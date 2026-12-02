<?php

namespace App\Services\ML;

use Illuminate\Support\Str;
use RuntimeException;

class RemoteTrainingRouting
{
    public function workerFor(string $sport): ?string
    {
        $worker = config("ml.remote.workers.{$sport}");
        if ($worker === null || $worker === '') {
            return null;
        }
        if (! is_string($worker) || ! Str::isUuid($worker)) {
            throw new RuntimeException('Configured remote training worker must be a UUID.');
        }
        if (! config('ml.remote.enabled', false)) {
            throw new RuntimeException('Configured remote training worker requires remote admission to be enabled.');
        }

        return $worker;
    }
}
