<?php

use App\Services\NFL\Predictions\NflShadowDecisionPolicy;

function privateShadowQuotes(string $market = 'spread'): array
{
    return ['home' => ['side' => 'home', 'market_key' => $market === 'spread' ? 'spreads' : 'h2h',
        'line' => $market === 'spread' ? -3.5 : null, 'price' => -110, 'bookmaker_key' => 'fixture-book'],
        'away' => ['side' => 'away', 'market_key' => $market === 'spread' ? 'spreads' : 'h2h',
            'line' => $market === 'spread' ? 3.5 : null, 'price' => -110, 'bookmaker_key' => 'fixture-book']];
}

test('private spread tracking follows the predicted margin without inventing cover probability', function (float $margin, string $side, float $line, float $homeHandicap = -3.5) {
    $output = ['expected_home_margin' => $margin, 'home_cover_probability' => null];
    $quotes = privateShadowQuotes();
    $quotes['home']['line'] = $homeHandicap;
    $quotes['away']['line'] = -$homeHandicap;
    $decision = (new NflShadowDecisionPolicy)->project('spread', $output, $quotes);
    expect($decision['side'])->toBe($side)->and($decision['line'])->toBe($line)
        ->and($decision['model_probability'])->toBeNull()->and($decision['edge'])->toBeNull()
        ->and($decision['is_bet'])->toBeFalse()->and($decision['is_public'])->toBeFalse()
        ->and($decision['is_tracking_only'])->toBeTrue();
})->with([[6.0, 'home', -3.5], [1.0, 'away', 3.5], [-7.0, 'away', 3.5],
    [-1.0, 'home', 3.5, 3.5], [-7.0, 'away', -3.5, 3.5]]);

test('private winner tracking retains the chosen side model probability and stays a no bet', function (float $probability, string $side, float $chosen) {
    $decision = (new NflShadowDecisionPolicy)->project('win_probability', ['home_win_probability' => $probability], privateShadowQuotes('winner'));
    expect($decision['side'])->toBe($side)->and($decision['model_probability'])->toEqualWithDelta($chosen, 1e-12)
        ->and($decision['market_type'])->toBe('moneyline')->and($decision['line'])->toBeNull()
        ->and($decision['status'])->toBe('shadow_candidate')->and($decision['is_bet'])->toBeFalse();
})->with([[0.7, 'home', 0.7], [0.2, 'away', 0.8]]);

test('an exactly tied projection creates no arbitrary directional decision', function () {
    $policy = new NflShadowDecisionPolicy;
    expect($policy->project('spread', ['expected_home_margin' => 3.5], privateShadowQuotes()))->toBeNull()
        ->and($policy->project('win_probability', ['home_win_probability' => 0.5], privateShadowQuotes('winner')))->toBeNull();
});

test('private decision direction refuses inconsistent pairs and invalid numeric data', function (string $variant) {
    $quotes = privateShadowQuotes();
    $output = ['expected_home_margin' => 2.0];
    match ($variant) {
        'book' => $quotes['away']['bookmaker_key'] = 'other-book',
        'line' => $quotes['away']['line'] = 4.5,
        'price' => $quotes['home']['price'] = 0,
        'side' => $quotes['away']['side'] = 'home',
        'nonfinite' => $output['expected_home_margin'] = NAN,
        'missing' => $output = [],
    };
    expect(fn () => (new NflShadowDecisionPolicy)->project('spread', $output, $quotes))->toThrow(RuntimeException::class);
})->with(['book', 'line', 'price', 'side', 'nonfinite', 'missing']);

test('private decision direction cannot activate total or accept an invalid winner probability', function () {
    $policy = new NflShadowDecisionPolicy;
    expect(fn () => $policy->project('total', ['expected_total' => 44.0], privateShadowQuotes()))->toThrow(RuntimeException::class)
        ->and(fn () => $policy->project('win_probability', ['home_win_probability' => 1.1], privateShadowQuotes('winner')))->toThrow(RuntimeException::class);
});
