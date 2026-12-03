<?php

namespace App\Services\NFL\Predictions;

use App\Exceptions\Predictions\PredictionLifecycleException;
use App\Models\CanonicalPrediction;

/** Forecast promotion does not transfer the baseline's confidence or betting-policy approval. */
final class NflCanonicalForecastSources
{
    public const DECISION_AUTHORITY = 'nfl_canonical_selected_forecast';

    public const BETTING_HOLD = 'tabular_betting_policy_unqualified';

    public function forPrediction(CanonicalPrediction $prediction): ?array
    {
        $metadata = (array) $prediction->output_metadata;
        if ($prediction->sport !== 'nfl' || ($metadata['forecast_source'] ?? null) !== NflTabularCanonicalForecast::SOURCE) {
            return null;
        }
        $selected = $metadata['selected_tabular_markets'] ?? null;
        if (! is_array($selected) || ! array_is_list($selected) || $selected === []
            || count(array_unique($selected)) !== count($selected)
            || array_diff($selected, ['win_probability', 'spread']) !== []) {
            throw new PredictionLifecycleException('NFL selected forecast sources require the published per-market contract.');
        }
        $sources = [];
        foreach (['moneyline' => 'win_probability', 'spread' => 'spread', 'total' => 'total'] as $type => $key) {
            $tabular = in_array($key, $selected, true);
            $source = data_get($metadata, 'market_provenance.'.$type);
            if (! is_array($source) || ($source['source'] ?? null) !== ($tabular ? NflTabularCanonicalForecast::SOURCE : NflFullModelReleaseDefinition::FORECAST_SOURCE)) {
                throw new PredictionLifecycleException('NFL published market provenance differs from its selected forecast source.');
            }
            $sources[$type] = [
                ...array_intersect_key($source, array_flip(['source', 'artifact_id', 'artifact_sha256', 'python_model_run_id', 'release_public_id'])),
                'model_version' => $tabular ? $metadata['forecast_model_version'] : ($source['model_version'] ?? null),
                'betting_policy_status' => $tabular ? self::BETTING_HOLD : 'baseline_policy_retained',
                'confidence_status' => $tabular ? 'unavailable' : 'baseline_confidence_retained',
                ...($type === 'moneyline' && $tabular ? ['probability_status' => 'model_estimate'] : []),
            ];
        }

        return $sources;
    }
}
