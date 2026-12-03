<?php

namespace App\Services\NFL\Predictions;

use App\Contracts\Predictions\TypedCanonicalReleaseDefinition;
use App\Exceptions\Predictions\PredictionLifecycleException;
use App\Models\CalculationRelease;

/** A separately identified copy of the admitted full-model configuration; never a rules fallback. */
final readonly class NflBaselineRecoveryReleaseDefinition implements TypedCanonicalReleaseDefinition
{
    public const AUTHORITY = 'nfl-bound-baseline-recovery-v1';

    public function __construct(private array $frozen, private string $version = '1.5.0')
    {
        if (! self::supports($version) || data_get($frozen, 'forecast.source') !== NflFullModelReleaseDefinition::FORECAST_SOURCE) {
            throw new PredictionLifecycleException('NFL recovery requires an explicit 1.5.x version and frozen full-model baseline.');
        }
    }

    public static function supports(string $version): bool
    {
        return preg_match('/\A1\.5\.(?:0|[1-9][0-9]{0,5})\z/D', $version) === 1;
    }

    public static function marked(CalculationRelease $release): bool
    {
        return data_get($release->metadata, 'registration_authority') === self::AUTHORITY
            || ($release->sport === 'nfl' && preg_match('/\Av?1\.5(?:\.|\z)/iD', $release->semantic_version) === 1);
    }

    public function sport(): string
    {
        return 'nfl';
    }

    public function calculatorName(): string
    {
        return NflCalculationReleaseDefinition::CALCULATOR_NAME;
    }

    public function inputSchemaVersion(): string
    {
        return NflCalculationReleaseDefinition::INPUT_SCHEMA_VERSION;
    }

    public function semanticVersion(): string
    {
        return $this->version;
    }

    public function releaseType(): string
    {
        return 'rules';
    }

    public function configuration(): array
    {
        return $this->frozen;
    }
}
