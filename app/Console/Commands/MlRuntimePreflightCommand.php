<?php

namespace App\Console\Commands;

use App\Services\Infrastructure\MlRuntimePreflight;
use Illuminate\Console\Command;

class MlRuntimePreflightCommand extends Command
{
    protected $signature = 'ml:runtime-preflight';

    protected $description = 'Read-only admission of enabled release-matched ML runtime roles';

    public function handle(MlRuntimePreflight $preflight): int
    {
        $preflight->verify();
        $this->info('Enabled ML runtime roles passed metadata admission (all disabled roles are a no-op).');

        return self::SUCCESS;
    }
}
