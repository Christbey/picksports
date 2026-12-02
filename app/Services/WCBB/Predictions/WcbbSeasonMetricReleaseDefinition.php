<?php

namespace App\Services\WCBB\Predictions;

/** Explicit prospective policy; historical definition hashes and registration defaults stay frozen. */
final class WcbbSeasonMetricReleaseDefinition extends WcbbFullModelReleaseDefinition
{
    public const SEMANTIC_VERSION = '1.2.0';

    public function __construct()
    {
        parent::__construct(parent::METRIC_RECOVERY_VERSION);
    }

    public function semanticVersion(): string
    {
        return self::SEMANTIC_VERSION;
    }

    public function configuration(): array
    {
        $configuration = parent::configuration();
        $fallback = (bool) config('wcbb.prediction.canonical.use_previous_season_metrics_fallback', true);
        $configuration['inputs']['use_previous_season_metrics_fallback'] = $fallback;
        $configuration['forecast']['configuration']['wcbb.prediction']['use_previous_season_metrics_fallback'] = $fallback;
        $configuration['inputs']['team_metric_policy'] = WcbbTeamMetricPolicy::VERSION;
        $configuration['forecast']['configuration']['wcbb.prediction']['team_metric_policy'] = WcbbTeamMetricPolicy::VERSION;

        return $configuration;
    }
}
