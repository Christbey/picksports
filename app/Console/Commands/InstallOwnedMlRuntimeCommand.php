<?php

namespace App\Console\Commands;

use App\Services\Infrastructure\OwnedMlRuntimeInstaller;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

class InstallOwnedMlRuntimeCommand extends Command
{
    protected $signature = 'ml:install-owned-runtime';

    protected $description = 'Install only the reviewed pinned owned ML runtime during a release build';

    public function handle(OwnedMlRuntimeInstaller $installer): int
    {
        try {
            $result = $installer->install();
            $this->line(json_encode($result, JSON_THROW_ON_ERROR));
        } catch (Throwable $error) {
            $this->error($error::class === RuntimeException::class ? $error->getMessage()
                : 'Owned runtime installation refused; review the release pin and private build phase receipts.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
