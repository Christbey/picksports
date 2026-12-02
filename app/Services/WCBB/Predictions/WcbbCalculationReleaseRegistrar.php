<?php

namespace App\Services\WCBB\Predictions;

use App\Exceptions\Predictions\PredictionLifecycleException;
use App\Models\CalculationRelease;
use App\Services\Predictions\Basketball\NeutralAwareBasketballCandidateRegistrar;
use App\Services\Predictions\CanonicalRulesReleaseRegistrar;
use Carbon\CarbonImmutable;

class WcbbCalculationReleaseRegistrar
{
    public function __construct(
        private readonly WcbbCalculationReleaseDefinition $definition,
        private readonly CanonicalRulesReleaseRegistrar $registrar,
    ) {}

    public function register(
        string $semanticVersion = WcbbCalculationReleaseDefinition::SEMANTIC_VERSION,
        bool $approve = true,
        string $actor = 'artisan',
        string $reason = 'WCBB canonical rules release registration.',
        ?CarbonImmutable $effectiveAt = null,
    ): CalculationRelease {
        if (! in_array($semanticVersion, ['1.0.0', '1.1.0', '1.1.1', WcbbSeasonMetricReleaseDefinition::SEMANTIC_VERSION], true)) {
            throw new PredictionLifecycleException('Unsupported WCBB calculation release version.');
        }

        return $this->registrar->register(
            $semanticVersion === WcbbSeasonMetricReleaseDefinition::SEMANTIC_VERSION ? new WcbbSeasonMetricReleaseDefinition : (in_array($semanticVersion, [WcbbFullModelReleaseDefinition::SEMANTIC_VERSION, WcbbFullModelReleaseDefinition::METRIC_RECOVERY_VERSION], true)
                ? new WcbbFullModelReleaseDefinition($semanticVersion) : $this->definition),
            WcbbCalculator::class,
            WcbbInputSnapshotBuilder::class,
            $semanticVersion,
            $approve,
            $actor,
            $reason,
            $effectiveAt,
        );
    }

    public function registerNeutralAwareDraft(string $actor = 'artisan', string $reason = 'Opt-in neutral-aware draft candidate.'): CalculationRelease
    {
        return app(NeutralAwareBasketballCandidateRegistrar::class)->registerDraft(
            $this->definition, WcbbCalculator::class, $actor, $reason,
        );
    }
}
