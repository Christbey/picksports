<?php

namespace App\Services\Api\V2;

use App\Models\User;
use App\Support\PredictionFieldAccess;
use Illuminate\Http\Request;

class PredictionPayloadFieldAccess
{
    public function __construct(private readonly PredictionFieldAccess $access) {}

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    public function filter(array $payload, Request $request, bool $legacyMlb = false): array
    {
        $user = $request->user();
        $allowed = fn (string $field): bool => $user instanceof User && $this->access->canViewField($user, $field);

        $spreadAllowed = $allowed('spread');
        $probabilityAllowed = $allowed('win_probability');
        $confidenceAllowed = $allowed('confidence_score');
        if (! $spreadAllowed) {
            foreach (['predicted_spread', 'predicted_total', 'projection.predicted_spread', 'projection.predicted_total',
                'live_predicted_spread', 'live_predicted_total', 'total_result.predicted_total', 'total_result.predicted',
                'model_bet_context.model_home_spread', 'pro_signal_layer.market_context.model_spread',
                'pro_signal_layer.market_context.model_total'] as $path) {
                $this->withhold($payload, $path);
            }
        }
        if (! $probabilityAllowed) {
            foreach (['win_probability', 'home_win_probability', 'away_win_probability',
                'projection.home_win_probability', 'projection.away_win_probability', 'raw_home_win_probability',
                'live_win_probability', 'pro_signal_layer.market_context.win_probability'] as $path) {
                $this->withhold($payload, $path);
            }
            if (($payload['sport'] ?? null) === 'mlb') {
                foreach (['home_model_probability', 'away_model_probability', 'model_probability'] as $key) {
                    $this->withhold($payload, 'market_aware_projection.'.$key);
                }
                if (is_array($payload['recommendation'] ?? null)) {
                    $payload['recommendation'] = $this->filterMlbProbabilities($payload['recommendation'], $legacyMlb);
                }
            }
        }
        if (! $confidenceAllowed) {
            foreach (['confidence_score', 'projection.confidence_score'] as $path) {
                $this->withhold($payload, $path);
            }
        }

        $signalType = data_get($payload, 'value_signal.best.type');
        if (! $spreadAllowed && in_array($signalType, ['spread', 'total'], true)) {
            foreach (['model_line', 'model_home_line', 'reasoning', 'reason'] as $key) {
                $this->withhold($payload, 'value_signal.best.'.$key);
            }
        }
        if (! $probabilityAllowed && $signalType === 'moneyline') {
            foreach (['model_probability', 'reason', 'reasoning'] as $key) {
                $this->withhold($payload, 'value_signal.best.'.$key);
            }
        }
        if (! $confidenceAllowed) {
            $this->withhold($payload, 'value_signal.best.side_confidence');
        }
        if (! $spreadAllowed && data_get($payload, 'scoring_model.promoted') === true) {
            foreach (['total', 'home_margin', 'home_points', 'away_points'] as $key) {
                $this->withhold($payload, 'scoring_model.'.$key);
            }
        }

        return $payload;
    }

    /** Only replace existing keys; never create an object where the response has null. */
    private function withhold(array &$payload, string $path): void
    {
        $parts = explode('.', $path);
        $key = array_pop($parts);
        $target = &$payload;
        foreach ($parts as $part) {
            if (! isset($target[$part]) || ! is_array($target[$part])) {
                return;
            }
            $target = &$target[$part];
        }
        if (array_key_exists($key, $target)) {
            $target[$key] = null;
        }
    }

    /** @param array<string|int, mixed> $node @return array<string|int, mixed> */
    private function filterMlbProbabilities(array $node, bool $legacy): array
    {
        // Moneyline, live-monitor and no-play probabilities copy the original forecast.
        // Run-line/total candidates and canonical approval probabilities have separate contracts.
        $type = $node['market_type'] ?? null;
        if ((in_array($type, [null, 'live'], true) || ($legacy && $type === 'moneyline')) && array_key_exists('model_probability', $node)) {
            $node['model_probability'] = null;
        }
        foreach (['public', 'candidate', 'candidate_recommendation', 'pregame_recommendation'] as $key) {
            if (is_array($node[$key] ?? null)) {
                $node[$key] = $this->filterMlbProbabilities($node[$key], $legacy);
            }
        }
        foreach ($node['all_candidates'] ?? [] as $key => $candidate) {
            if (is_array($candidate)) {
                $node['all_candidates'][$key] = $this->filterMlbProbabilities($candidate, $legacy);
            }
        }

        return $node;
    }
}
