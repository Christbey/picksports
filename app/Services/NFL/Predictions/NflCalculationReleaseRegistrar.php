<?php

namespace App\Services\NFL\Predictions;

use App\Exceptions\Predictions\PredictionLifecycleException;
use App\Models\CalculationRelease;
use App\Services\Predictions\CanonicalRulesReleaseRegistrar;
use Carbon\CarbonImmutable;

class NflCalculationReleaseRegistrar
{
    public function __construct(private readonly NflCalculationReleaseDefinition $definition, private readonly CanonicalRulesReleaseRegistrar $registrar) {}

    public function register(string $semanticVersion = NflCalculationReleaseDefinition::SEMANTIC_VERSION, bool $approve = true, string $actor = 'artisan', string $reason = 'NFL canonical rules release registration.', ?CarbonImmutable $effectiveAt = null): CalculationRelease
    {
        if ($semanticVersion === NflTabularCanonicalForecast::SEMANTIC_VERSION) {
            throw new PredictionLifecycleException('NFL tabular release 1.4.0 requires explicit bound hybrid registration, not rules registration.');
        }

        return $this->registrar->register(in_array($semanticVersion, ['1.3.0', '1.3.2', NflFullModelReleaseDefinition::SEMANTIC_VERSION], true)
            ? new NflFullModelReleaseDefinition : $this->definition, NflCalculator::class, NflInputSnapshotBuilder::class, $semanticVersion, $approve, $actor, $reason, $effectiveAt);
    }
}
