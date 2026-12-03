<?php

namespace App\Services\NFL\Predictions;

use App\Contracts\Predictions\TypedCanonicalReleaseDefinition;
use App\Exceptions\Predictions\PredictionLifecycleException;
use App\Services\Predictions\CanonicalPayloadHasher;

/** Explicit immutable hybrid definition. Registration and approval remain separate authorities. */
final readonly class NflTabularReleaseDefinition implements TypedCanonicalReleaseDefinition
{
    public function __construct(private array $binding, private array $baselineConfiguration, private string $version = NflTabularCanonicalForecast::SEMANTIC_VERSION)
    {
        (new NflTabularCanonicalForecast)->assertBinding($binding);
        if (! self::supportsSemanticVersion($version)) {
            throw new PredictionLifecycleException('NFL tabular definitions require an explicit supported 1.4.x release version.');
        }
        if (data_get($baselineConfiguration, 'forecast.source') !== NflFullModelReleaseDefinition::FORECAST_SOURCE) {
            throw new PredictionLifecycleException('NFL tabular releases require an explicit frozen full-model baseline.');
        }
    }

    public function sport(): string
    {
        return 'nfl';
    }

    public function calculatorName(): string
    {
        return NflTabularCanonicalForecast::CALCULATOR;
    }

    public function inputSchemaVersion(): string
    {
        return NflCalculationReleaseDefinition::INPUT_SCHEMA_VERSION;
    }

    public function semanticVersion(): string
    {
        return $this->version;
    }

    public static function supportsSemanticVersion(string $version): bool
    {
        return preg_match('/\A1\.4\.(?:0|[1-9][0-9]{0,5})\z/D', $version) === 1;
    }

    public function releaseType(): string
    {
        return 'hybrid';
    }

    public function configuration(): array
    {
        return [...$this->baselineConfiguration, 'forecast' => [
            'source' => NflTabularCanonicalForecast::SOURCE, 'tabular' => $this->binding,
            'baseline' => ['source' => NflFullModelReleaseDefinition::FORECAST_SOURCE,
                'release_public_id' => $this->binding['baseline_release_public_id'],
                'configuration_sha256' => (new CanonicalPayloadHasher)->hash($this->baselineConfiguration)],
        ]];
    }

    /** Exactly one primary authority per forecast market; never turn an unselected total into ML output. */
    public function componentSpecifications(): array
    {
        $hashes = new CanonicalPayloadHasher;
        $components = [];
        foreach (['win_probability', 'spread', 'total'] as $market) {
            $selected = in_array($market, $this->binding['markets'], true);
            $components[] = ['model_artifact_id' => $selected ? $this->binding['artifact_id'] : null,
                'component_type' => $selected ? 'ml' : 'rules', 'role' => 'primary', 'market_type' => $market, 'weight' => 1.0,
                'configuration' => $selected
                    ? ['source' => NflTabularCanonicalForecast::SOURCE, 'binding_sha256' => $hashes->hash($this->binding)]
                    : ['source' => NflFullModelReleaseDefinition::FORECAST_SOURCE,
                        'baseline_release_public_id' => $this->binding['baseline_release_public_id'],
                        'baseline_configuration_sha256' => $hashes->hash($this->baselineConfiguration)]];
        }

        return $components;
    }
}
