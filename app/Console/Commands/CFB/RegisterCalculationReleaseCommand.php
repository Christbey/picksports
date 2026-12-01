<?php

namespace App\Console\Commands\CFB;

use App\Console\Commands\Sports\Canonical\AbstractRegisterCalculationReleaseCommand;
use App\Services\CFB\Elo\CfbEloExecutionProfile;
use App\Services\CFB\Predictions\CfbCalculationReleaseDefinition;
use App\Services\CFB\Predictions\CfbCalculationReleaseRegistrar;
use Carbon\CarbonImmutable;

class RegisterCalculationReleaseCommand extends AbstractRegisterCalculationReleaseCommand
{
    protected $signature = 'cfb:register-calculation-release {--release-version=1.11.1} {--draft} {--approve : Explicitly approve the reviewed candidate} {--release-public-id= : Stable lower-case ULID required by explicit prospective registration} {--recovery-origin= : Closed independently approved prospective origin public ID} {--effective-at=} {--actor=artisan} {--reason=CFB canonical rules release registration.}';

    protected $description = 'Register the frozen canonical CFB pregame calculation release';

    public function handle(): int
    {
        $version = (string) $this->option('release-version');
        if ($version !== CfbCalculationReleaseDefinition::SEMANTIC_VERSION
            && ! CfbEloExecutionProfile::prospectiveFinalRecovery()->supportsReleaseVersion($version)) {
            $this->error('Choose 1.11.1, explicit prospective 1.11.2, or 1.11.2+recovery.<own lower-case ULID>; historical releases remain immutable.');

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
            publicId: filled($this->option('release-public-id')) ? (string) $this->option('release-public-id') : null,
            recoveryOrigin: filled($this->option('recovery-origin')) ? (string) $this->option('recovery-origin') : null,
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
