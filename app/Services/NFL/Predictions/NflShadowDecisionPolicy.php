<?php

namespace App\Services\NFL\Predictions;

use RuntimeException;

/** Pure direction only. The collector must separately admit current sources, clocks and paired quotes. */
final class NflShadowDecisionPolicy
{
    public const VERSION = 'nfl-private-shadow-direction-v1';

    public function project(string $market, array $output, array $quotes): ?array
    {
        if (! in_array($market, ['win_probability', 'spread'], true)) {
            throw new RuntimeException('Private NFL shadow directions support only the reviewed winner and spread markets.');
        }
        $key = $market === 'win_probability' ? 'home_win_probability' : 'expected_home_margin';
        $value = $output[$key] ?? null;
        if ((! is_int($value) && ! is_float($value)) || ! is_finite((float) $value)
            || ($market === 'win_probability' && ($value < 0 || $value > 1))) {
            throw new RuntimeException('Private NFL shadow direction requires a finite matching model output.');
        }
        $marketKey = $market === 'win_probability' ? 'h2h' : 'spreads';
        foreach (['home', 'away'] as $side) {
            $quote = $quotes[$side] ?? null;
            if (! is_array($quote) || ($quote['side'] ?? null) !== $side || ($quote['market_key'] ?? null) !== $marketKey
                || ! is_int($quote['price'] ?? null) || abs($quote['price']) < 100
                || ! is_string($quote['bookmaker_key'] ?? null) || $quote['bookmaker_key'] === '') {
                throw new RuntimeException('Private NFL shadow direction requires matching paired quote fields.');
            }
            $line = $quote['line'] ?? null;
            if (($market === 'win_probability' && $line !== null)
                || ($market === 'spread' && ((! is_int($line) && ! is_float($line)) || ! is_finite((float) $line)))) {
                throw new RuntimeException('Private NFL shadow quote line does not match its market.');
            }
        }
        if ($quotes['home']['bookmaker_key'] !== $quotes['away']['bookmaker_key']
            || ($market === 'spread' && abs($quotes['home']['line'] + $quotes['away']['line']) >= 0.001)) {
            throw new RuntimeException('Private NFL shadow quote pair is inconsistent.');
        }
        // Full-historical model features keep their original null market inputs.
        // Compare projections to the frozen quote here, without changing the fitted feature vector.
        $direction = $market === 'win_probability' ? (float) $value - 0.5 : (float) $value + $quotes['home']['line'];
        if ($direction == 0.0) {
            return null;
        }
        $side = $direction > 0 ? 'home' : 'away';
        $probability = $market === 'win_probability' ? ($side === 'home' ? (float) $value : 1.0 - $value) : null;

        return [
            'market_type' => $market === 'win_probability' ? 'moneyline' : 'spread',
            'market_key' => $marketKey, 'side' => $side,
            'line' => $quotes[$side]['line'] ?? null, 'price' => $quotes[$side]['price'],
            'bookmaker' => $quotes[$side]['bookmaker_key'],
            'model_probability' => $probability, 'blend_probability' => $probability,
            'edge' => null, 'projected_value' => null,
            'status' => 'shadow_candidate', 'recommendation_label' => 'no_bet',
            'is_public' => false, 'is_tracking_only' => true, 'is_bet' => false,
            'eligibility_reasons' => ['candidate_not_approved_for_customer_selection',
                ...($market === 'spread' ? ['spread_cover_probability_unvalidated'] : [])],
            'explanation' => ['policy' => self::VERSION, 'observation_market' => $market,
                'direction_basis' => $market === 'spread' ? 'predicted_home_margin_plus_frozen_home_handicap' : 'model_home_win_probability',
                'predicted_home_margin' => $market === 'spread' ? (float) $value : null,
                'projected_cover_margin' => $market === 'spread' ? abs($direction) : null,
                'source_admission_required' => true, 'public_output_changed' => false],
        ];
    }
}
