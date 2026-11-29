<?php

namespace App\Services\WCBB\Predictions;

use App\Application\Predictions\Data\CalculationReleaseData;
use App\Exceptions\Predictions\WcbbUnusableMetricsException;

/** Admission evidence only; missing teams never receive average model inputs. */
final class WcbbTeamMetricPolicy
{
    public const VERSION = 'wcbb-season-metrics-v1';

    /** Pure frozen binding validation; old stored releases retain their historical calculator path. */
    public function strictRelease(CalculationReleaseData $release): bool
    {
        $policy = data_get($release->configuration, 'inputs.team_metric_policy');
        $prospective = $release->semanticVersion === WcbbSeasonMetricReleaseDefinition::SEMANTIC_VERSION;
        if ($policy === null && ! $prospective) {
            return false;
        }
        $fallback = data_get($release->configuration, 'inputs.use_previous_season_metrics_fallback');
        $frozen = $release->configuration['forecast']['configuration']['wcbb.prediction'] ?? null;
        if (! $prospective || $policy !== self::VERSION || $release->sport !== 'wcbb' || $release->phase !== 'pregame'
            || $release->calculatorName !== WcbbCalculationReleaseDefinition::CALCULATOR_NAME
            || $release->inputSchemaVersion !== WcbbFullModelReleaseDefinition::INPUT_SCHEMA_VERSION
            || data_get($release->configuration, 'forecast.source') !== WcbbFullModelReleaseDefinition::FORECAST_SOURCE
            || ! is_array($frozen) || ($frozen['team_metric_policy'] ?? null) !== self::VERSION) {
            throw new WcbbUnusableMetricsException('Unsupported WCBB team metric policy or frozen release binding.');
        }
        if (! is_bool($fallback) || ($frozen['use_previous_season_metrics_fallback'] ?? null) !== $fallback
            || data_get($release->configuration, 'inputs.recover_invalid_team_metrics') !== true
            || ($frozen['recover_invalid_team_metrics'] ?? null) !== true) {
            throw new WcbbUnusableMetricsException('WCBB team metric policy has inconsistent frozen fallback or recovery settings.');
        }

        return true;
    }

    public function usable(array $metrics): bool
    {
        return $this->unusableFields($metrics) === [];
    }

    /** @return list<string> */
    public function unusableFields(array $metrics): array
    {
        $invalid = [];
        foreach (['offensive_efficiency', 'defensive_efficiency', 'tempo'] as $field) {
            if (! $this->finite($metrics[$field] ?? null) || (float) $metrics[$field] <= 0) {
                $invalid[] = $field;
            }
        }
        if (! $this->finite($metrics['net_rating'] ?? null)) {
            $invalid[] = 'net_rating';
        }
        $sample = 0.0;
        foreach (['wins', 'losses'] as $field) {
            $value = $metrics[$field] ?? null;
            if (! $this->finite($value) || (float) $value < 0 || floor((float) $value) !== (float) $value) {
                $invalid[] = 'completed_game_sample';
                break;
            }
            $sample += (float) $value;
        }
        if ($sample <= 0 && ! in_array('completed_game_sample', $invalid, true)) {
            $invalid[] = 'completed_game_sample';
        }

        return $invalid;
    }

    public function assertMetrics(mixed $metrics, string $side): void
    {
        if (! is_array($metrics) || ! $this->usable($metrics)) {
            throw new WcbbUnusableMetricsException("WCBB insufficient team data: {$side} requires usable season metrics; unusable or missing inputs cannot use average defaults.");
        }
    }

    public function assertSnapshot(array $inputs, bool $allowPriorSeason, bool $strictSeason = true): void
    {
        $season = data_get($inputs, 'event.season');
        foreach (['home', 'away'] as $side) {
            $metrics = data_get($inputs, $side.'.metrics');
            $this->assertMetrics($metrics, $side);
            if (! $strictSeason) {
                continue;
            }
            $recordSeason = $metrics['record_season'] ?? null;
            if (! is_int($season) || $season <= 0 || ! is_int($recordSeason)
                || ($recordSeason !== $season && ! ($allowPriorSeason && $recordSeason === $season - 1))) {
                throw new WcbbUnusableMetricsException("WCBB insufficient team data: {$side} requires usable season metrics with explicit season provenance; unusable records cannot be substituted.");
            }
        }
    }

    private function finite(mixed $value): bool
    {
        return is_numeric($value) && is_finite((float) $value);
    }
}
