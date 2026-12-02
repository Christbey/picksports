<?php

namespace App\Console\Commands;

use App\Services\Infrastructure\OwnedMlRuntimeInstaller;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

class InstallOwnedMlRuntimeCommand extends Command
{
    protected $signature = 'ml:install-owned-runtime {--for-build : Install the reviewed release before configuration caching without persisting runtime selection}';

    protected $description = 'Install only the reviewed pinned owned ML runtime during a release build';

    public function handle(OwnedMlRuntimeInstaller $installer): int
    {
        $build = (bool) $this->option('for-build');
        $original = config('ml.runtime.owned.enabled');
        try {
            if ($build) {
                if (app()->configurationIsCached()) {
                    throw new RuntimeException('Build-only runtime installation requires uncached release configuration.');
                }
                config(['ml.runtime.owned.enabled' => true]);
            }
            $result = $installer->install();
            if ($build && (! in_array($result['status'] ?? null, ['installed_metadata_admitted_not_activated', 'existing_runtime_metadata_admitted_not_activated'], true)
                || ($result['activation_performed'] ?? null) !== false)) {
                throw new RuntimeException('Build-only runtime installation requires an admitted unactivated prefix.');
            }
            $this->line(json_encode($result, JSON_THROW_ON_ERROR));
        } catch (Throwable $error) {
            $this->error($error::class === RuntimeException::class ? $error->getMessage()
                : 'Owned runtime installation refused; review the release pin and private build phase receipts.');

            return self::FAILURE;
        } finally {
            if ($build) {
                config(['ml.runtime.owned.enabled' => $original]);
            }
        }

        return self::SUCCESS;
    }
}
