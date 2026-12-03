<?php

namespace App\Services\NFL\Predictions;

use App\Application\Predictions\Data\CalculationReleaseData;
use App\Exceptions\Predictions\PredictionLifecycleException;
use App\Services\Predictions\CanonicalPayloadHasher;
use App\Services\Predictions\ModelRunRecorder;

/** Qualify baseline recomputation; never reinterpret a recovery version as a different forecast model. */
final class NflBaselineRecoveryRuntime
{
    public function assertCurrent(CalculationReleaseData $release, ?array $context = null): void
    {
        $marked = data_get($release->metadata, 'registration_authority') === NflBaselineRecoveryReleaseDefinition::AUTHORITY
            || ($release->sport === 'nfl' && preg_match('/\Av?1\.5(?:\.|\z)/iD', $release->semanticVersion) === 1);
        if (! $marked) {
            return;
        }
        $hashes = new CanonicalPayloadHasher;
        if ($release->sport !== 'nfl' || $release->phase !== 'pregame' || $release->releaseType !== 'rules'
            || ! NflBaselineRecoveryReleaseDefinition::supports($release->semanticVersion)
            || $release->calculatorName !== NflCalculationReleaseDefinition::CALCULATOR_NAME
            || $release->inputSchemaVersion !== NflCalculationReleaseDefinition::INPUT_SCHEMA_VERSION
            || data_get($release->metadata, 'registration_authority') !== NflBaselineRecoveryReleaseDefinition::AUTHORITY
            || data_get($release->metadata, 'recovery.version') !== 1
            || data_get($release->configuration, 'forecast.source') !== NflFullModelReleaseDefinition::FORECAST_SOURCE
            || $release->configurationHash !== $hashes->hash($release->configuration)
            || data_get($release->metadata, 'recovery.baseline_configuration_sha256') !== $release->configurationHash
            || data_get($release->metadata, 'recovery.runtime_configuration_sha256') !== app(ModelRunRecorder::class)->configHash('nfl')
            || data_get($release->metadata, 'recovery.producer_sha256') !== NflPrivateShadowCollector::producerHash()) {
            throw new PredictionLifecycleException('NFL full-model recovery runtime differs from its bound configuration and producer.');
        }
        foreach (['candidate_public_id', 'baseline_public_id'] as $key) {
            $value = data_get($release->metadata, 'recovery.'.$key);
            if (! is_string($value) || preg_match('/\A[0-7][0-9a-hjkmnp-tv-z]{25}\z/iD', $value) !== 1) {
                throw new PredictionLifecycleException('NFL full-model recovery source identity is missing.');
            }
        }
        if ($context !== null && ($context['runtime_configuration_hash'] ?? null) !== data_get($release->metadata, 'recovery.runtime_configuration_sha256')) {
            throw new PredictionLifecycleException('NFL full-model recovery captured context differs from its qualified runtime configuration.');
        }
    }
}
