<?php

namespace App\Services\CFB\Predictions;

use App\Contracts\Predictions\CanonicalReleaseDefinition;
use App\Exceptions\Predictions\PredictionLifecycleException;
use App\Services\CFB\Elo\CfbEloExecutionProfile;
use App\Services\Predictions\CanonicalPayloadHasher;

/** Explicit frozen prospective capability; the published default definition remains unchanged. */
final readonly class CfbProspectiveCalculationReleaseDefinition implements CanonicalReleaseDefinition
{
    private function __construct(private string $version, private array $frozenConfiguration) {}

    public static function fromSource(CfbCalculationReleaseDefinition $source, string $version): self
    {
        $profile = CfbEloExecutionProfile::prospectiveFinalRecovery();
        if (! $profile->supportsReleaseVersion($version)) {
            throw new PredictionLifecycleException('Unsupported explicit prospective CFB release version.');
        }
        $configuration = $profile->releaseConfiguration($source->configuration());
        // Detach any reference cells owned by mutable configuration; never retain them in a frozen definition.
        $wire = json_encode($configuration, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        if (strlen($wire) > 1048576) {
            throw new PredictionLifecycleException('Prospective CFB frozen configuration exceeds its registration budget.');
        }
        $copy = json_decode($wire, true, 512, JSON_THROW_ON_ERROR);
        $hasher = app(CanonicalPayloadHasher::class);
        if (! is_array($copy) || ! hash_equals($hasher->hash($configuration), $hasher->hash($copy))) {
            throw new PredictionLifecycleException('Prospective CFB frozen configuration cannot change its JSON meaning.');
        }

        return new self($version, $copy);
    }

    public function sport(): string
    {
        return 'cfb';
    }

    public function calculatorName(): string
    {
        return CfbCalculationReleaseDefinition::CALCULATOR_NAME;
    }

    public function inputSchemaVersion(): string
    {
        return CfbCalculationReleaseDefinition::INPUT_SCHEMA_VERSION;
    }

    public function semanticVersion(): string
    {
        return $this->version;
    }

    public function configuration(): array
    {
        return $this->frozenConfiguration;
    }
}
