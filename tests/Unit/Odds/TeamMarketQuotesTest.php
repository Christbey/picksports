<?php

use App\Support\Odds\TeamMarketQuotes;

it('preserves complete normalized professional team aliases', function (string $location, string $name, string $providerAlias) {
    $game = (object) ['homeTeam' => (object) ['location' => $location, 'name' => $name],
        'awayTeam' => (object) ['location' => 'Visitor', 'name' => 'Team'], 'odds_data' => []];
    $quotes = (new TeamMarketQuotes)->teams($game, ['outcomes' => [
        ['name' => $providerAlias, 'point' => -4, 'price' => -110],
        ['name' => 'Visitor Team', 'point' => 4, 'price' => -105],
    ]], 'spreads');
    expect($quotes)->not->toBeNull()->and($quotes['home']['name'])->toBe($providerAlias)
        ->and($quotes['away']['name'])->toBe('Visitor Team');
})->with([
    ['Los Angeles', 'Lakers', 'LA Lakers'], ['Los Angeles', 'Clippers', 'LA Clippers'],
    ['New York', 'Knicks', 'NY Knicks'], ['Los Angeles', 'Sparks', 'LA Sparks'],
    ['New York', 'Liberty', 'NY Liberty'], ['Las Vegas', 'Aces', 'LV Aces'],
    ['Los Angeles', 'Rams', 'LA Rams'], ['Los Angeles', 'Chargers', 'LA Chargers'],
]);

it('rejects unresolvable or invalid paired team quotes', function (array $market) {
    $game = (object) ['homeTeam' => (object) ['location' => 'Shared City', 'name' => 'Home'],
        'awayTeam' => (object) ['location' => 'Shared City', 'name' => 'Away'], 'odds_data' => []];
    expect((new TeamMarketQuotes)->teams($game, $market, 'spreads'))->toBeNull();
})->with([
    'shared city alone' => [['outcomes' => [['name' => 'Shared City', 'point' => -4, 'price' => -110], ['name' => 'Shared City Away', 'point' => 4, 'price' => -110]]]],
    'scalar outcome' => [['outcomes' => ['Shared City Home', ['name' => 'Shared City Away', 'point' => 4, 'price' => -110]]]],
    'empty outcome name' => [['outcomes' => [['name' => '', 'point' => -4, 'price' => -110], ['name' => 'Shared City Away', 'point' => 4, 'price' => -110]]]],
    'nonfinite price' => [['outcomes' => [['name' => 'Shared City Home', 'point' => -4, 'price' => NAN], ['name' => 'Shared City Away', 'point' => 4, 'price' => -110]]]],
    'nonfinite line' => [['outcomes' => [['name' => 'Shared City Home', 'point' => INF, 'price' => -110], ['name' => 'Shared City Away', 'point' => 4, 'price' => -110]]]],
    'zero American price' => [['outcomes' => [['name' => 'Shared City Home', 'point' => -4, 'price' => 0], ['name' => 'Shared City Away', 'point' => 4, 'price' => -110]]]],
]);

it('uses provider team identities without falling back to contradicting local aliases', function () {
    $game = (object) ['homeTeam' => (object) ['school' => 'Local Home', 'mascot' => 'Hawks'],
        'awayTeam' => (object) ['school' => 'Local Away', 'mascot' => 'Bears'],
        'odds_data' => ['home_team' => 'Provider Home', 'away_team' => 'Provider Away']];
    $quotes = new TeamMarketQuotes;
    $valid = ['outcomes' => [['name' => 'Provider Home', 'price' => -150], ['name' => 'Provider Away', 'price' => 180]]];
    expect($quotes->teams($game, $valid, 'h2h')['home']['price'])->toBe(-150);
    $valid['outcomes'][0]['name'] = 'Local Home Hawks';
    expect($quotes->teams($game, $valid, 'h2h'))->toBeNull();
});

it('declines malformed market containers and unsupported paired market keys', function () {
    $game = (object) ['homeTeam' => (object) ['school' => 'Home'], 'awayTeam' => (object) ['school' => 'Away'],
        'odds_data' => ['bookmakers' => 'invalid']];
    $quotes = new TeamMarketQuotes;
    expect($quotes->firstTeamMarket($game, 'spreads'))->toBeNull();
    $game->odds_data = ['bookmakers' => ['invalid', ['markets' => ['invalid']]]];
    expect($quotes->firstTeamMarket($game, 'spreads'))->toBeNull()
        ->and($quotes->teams($game, ['outcomes' => [['name' => 'Home', 'price' => -110], ['name' => 'Away', 'price' => -110]]], 'unsupported'))->toBeNull();
});
