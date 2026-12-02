<?php

use App\Actions\Sports\CalculateBettingValue;
use App\Models\CFB\Game;
use App\Models\CFB\Prediction;
use App\Models\CFB\Team;

it('suppresses cfb betting value when both elo ratings are still default', function () {
    $home = Team::factory()->create(['school' => 'Home', 'mascot' => 'Hawks', 'abbreviation' => 'HOM', 'elo_rating' => 1500]);
    $away = Team::factory()->create(['school' => 'Away', 'mascot' => 'Bears', 'abbreviation' => 'AWY', 'elo_rating' => 1500]);
    $game = Game::factory()->create([
        'home_team_id' => $home->id,
        'away_team_id' => $away->id,
        'status' => 'STATUS_SCHEDULED',
        'odds_data' => cfbBettingValueOdds(),
    ]);
    Prediction::factory()->create([
        'game_id' => $game->id,
        'home_elo' => 1500,
        'away_elo' => 1500,
        'home_fpi' => 5,
        'away_fpi' => -5,
        'predicted_spread' => 3.5,
        'predicted_total' => 52,
        'win_probability' => 0.62,
        'confidence_score' => 62,
    ]);

    $recommendations = app(CalculateBettingValue::class)
        ->execute($game->fresh(['prediction', 'homeTeam', 'awayTeam']), 'cfb');

    expect($recommendations)->toBeNull();
});

it('keeps cfb betting value available when elo inputs are differentiated', function () {
    $home = Team::factory()->create(['school' => 'Home', 'mascot' => 'Hawks', 'abbreviation' => 'HOM', 'elo_rating' => 1550]);
    $away = Team::factory()->create(['school' => 'Away', 'mascot' => 'Bears', 'abbreviation' => 'AWY', 'elo_rating' => 1450]);
    $game = Game::factory()->create([
        'home_team_id' => $home->id,
        'away_team_id' => $away->id,
        'status' => 'STATUS_SCHEDULED',
        'odds_data' => cfbBettingValueOdds(),
    ]);
    Prediction::factory()->create([
        'game_id' => $game->id,
        'home_elo' => 1550,
        'away_elo' => 1450,
        'home_fpi' => null,
        'away_fpi' => null,
        'predicted_spread' => 3.5,
        'predicted_total' => 52,
        'win_probability' => 0.62,
        'confidence_score' => 62,
    ]);

    $recommendations = app(CalculateBettingValue::class)
        ->execute($game->fresh(['prediction', 'homeTeam', 'awayTeam']), 'cfb');

    expect(collect($recommendations)->firstWhere('type', 'spread'))
        ->not->toBeNull()
        ->and(collect($recommendations)->firstWhere('type', 'spread')['recommendation'])
        ->toBe('Bet Away Bears +10.0');
});

/** @return array<string, mixed> */
function cfbBettingValueOdds(): array
{
    return [
        'bookmakers' => [[
            'markets' => [[
                'key' => 'spreads',
                'outcomes' => [
                    ['name' => 'Home Hawks', 'point' => -10, 'price' => -110],
                    ['name' => 'Away Bears', 'point' => 10, 'price' => -110],
                ],
            ]],
        ]],
    ];
}

function cfbPairedQuoteGame(string $abbreviation = 'BEA', ?array $odds = null): Game
{
    $home = Team::factory()->create(['school' => 'Home', 'mascot' => 'Hawks', 'abbreviation' => $abbreviation, 'elo_rating' => 1550]);
    $away = Team::factory()->create(['school' => 'Away', 'mascot' => 'Bears', 'abbreviation' => 'AWY', 'elo_rating' => 1450]);
    $game = Game::factory()->create(['home_team_id' => $home->id, 'away_team_id' => $away->id,
        'status' => 'STATUS_SCHEDULED', 'odds_data' => $odds ?? cfbBettingValueOdds()]);
    Prediction::factory()->create(['game_id' => $game->id, 'home_elo' => 1550, 'away_elo' => 1450,
        'predicted_spread' => 3.5, 'predicted_total' => 52, 'win_probability' => 0.8, 'confidence_score' => 62]);

    return $game->fresh(['prediction', 'homeTeam', 'awayTeam']);
}

it('keeps CFB spread quotes with their team despite abbreviation substrings', function (string $abbreviation) {
    $game = cfbPairedQuoteGame($abbreviation);
    $before = $game->getRawOriginal();
    $recommendations = app(CalculateBettingValue::class)->execute($game, 'cfb');
    $spread = collect($recommendations)->firstWhere('type', 'spread');
    expect($spread)->not->toBeNull()
        ->and($spread['recommendation'])->toBe('Bet Away Bears +10.0')
        ->and($spread['market_home_line'])->toBe(-10.0)
        ->and($game->fresh()->getRawOriginal())->toBe($before);
})->with(['BEA', 'EAR', 'ARS', 'AWA', 'WAY']);

it('keeps CFB moneyline prices with their team despite abbreviation substrings', function (string $abbreviation) {
    $game = cfbPairedQuoteGame($abbreviation, ['bookmakers' => [['markets' => [[
        'key' => 'h2h', 'outcomes' => [['name' => 'Home Hawks', 'price' => -150], ['name' => 'Away Bears', 'price' => 180]],
    ]]]]]);
    $moneyline = collect(app(CalculateBettingValue::class)->execute($game, 'cfb'))->firstWhere('type', 'moneyline');
    expect($moneyline)->not->toBeNull()
        ->and($moneyline['recommendation'])->toBe('Bet Home Hawks ML')
        ->and($moneyline['odds'])->toBe(-150.0);
})->with(['BEA', 'EAR', 'ARS', 'AWA', 'WAY']);

it('declines incomplete or contradictory CFB paired spread markets', function (array $outcomes) {
    $game = cfbPairedQuoteGame('HOM', ['bookmakers' => [['markets' => [['key' => 'spreads', 'outcomes' => $outcomes]]]]]);
    expect(app(CalculateBettingValue::class)->execute($game, 'cfb'))->toBeNull();
})->with([
    'unknown opponent' => [[['name' => 'Home Hawks', 'point' => -10, 'price' => -110], ['name' => 'Other Team', 'point' => 10, 'price' => -110]]],
    'duplicate home' => [[['name' => 'Home Hawks', 'point' => -10, 'price' => -110], ['name' => 'Home Hawks', 'point' => 10, 'price' => -110]]],
    'missing home price' => [[['name' => 'Home Hawks', 'point' => -10], ['name' => 'Away Bears', 'point' => 10, 'price' => -110]]],
    'contradictory lines' => [[['name' => 'Home Hawks', 'point' => -10, 'price' => -110], ['name' => 'Away Bears', 'point' => 9, 'price' => -110]]],
]);
