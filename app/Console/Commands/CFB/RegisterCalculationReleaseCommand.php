<?php

namespace App\Console\Commands\CFB;

use App\Console\Commands\Sports\Canonical\AbstractRegisterCalculationReleaseCommand;
use App\Services\CFB\Predictions\CfbCalculationReleaseDefinition;
use App\Services\CFB\Predictions\CfbCalculationReleaseRegistrar;
use Carbon\CarbonImmutable;

class RegisterCalculationReleaseCommand extends AbstractRegisterCalculationReleaseCommand
{
    protected $signature = 'cfb:register-calculation-release {--release-version=1.11.1} {--draft} {--approve : Explicitly approve the reviewed candidate} {--effective-at=} {--actor=artisan} {--reason=CFB canonical rules release registration.}';

    protected $description = 'Register the frozen canonical CFB pregame calculation release';

    public function handle(): int
    {
        if ($this->option('release-version') !== CfbCalculationReleaseDefinition::SEMANTIC_VERSION) {
            $this->error('New CFB policy requires exact candidate version 1.11.1; historical releases remain immutable.');

            return self::INVALID;
        }
        if ($this->option('draft') && $this->option('approve')) {
            $this->error('Choose draft registration or explicit approval, not both.');

            return self::INVALID;
        }
        if ($this->option('effective-at') && ! $this->option('approve')) {
            $this->error('An effective timestamp requires explicit --approve.');

            return self::INVALID;
        }
        $release = app(CfbCalculationReleaseRegistrar::class)->register(
            semanticVersion: (string) $this->option('release-version'),
            approve: (bool) $this->option('approve'),
            actor: (string) $this->option('actor'),
            reason: (string) $this->option('reason'),
            effectiveAt: filled($this->option('effective-at'))
                ? CarbonImmutable::parse((string) $this->option('effective-at')) : null,
        );
        $this->info("CFB calculation release {$release->semantic_version} is {$release->status}.");

        return self::SUCCESS;
    }

    protected function registrarClass(): string
    {
        return CfbCalculationReleaseRegistrar::class;
    }

    protected function sportLabel(): string
    {
        return 'CFB';
    }
}
