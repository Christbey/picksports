<?php

use App\Actions\NBA\CalculateBettingValue;
use App\Actions\Sports\CalculateBettingValue as GenericBettingValue;
use App\Services\Api\V2\SportContextResolver;
use Illuminate\Support\Facades\Schema;

// Synthetic identities deliberately exercise shared cities, school prefixes and substring aliases.
dataset('pairedCalculatorSports', [
    'nba' => ['nba', ['location' => 'Los Angeles', 'name' => 'Lakers', 'abbreviation' => 'LAL'], ['location' => 'Los Angeles', 'name' => 'Clippers', 'abbreviation' => 'LAC'], 'Los Angeles Lakers', 'Los Angeles Clippers'],
    'nfl' => ['nfl', ['location' => 'New York', 'name' => 'Giants', 'abbreviation' => 'NYG'], ['location' => 'New York', 'name' => 'Jets', 'abbreviation' => 'NYJ'], 'New York Giants', 'New York Jets'],
    'cbb' => ['cbb', ['school' => 'Michigan', 'mascot' => 'Wolverines', 'abbreviation' => 'MICH'], ['school' => 'Michigan State', 'mascot' => 'Spartans', 'abbreviation' => 'MSU'], 'Michigan Wolverines', 'Michigan State Spartans'],
    'wnba' => ['wnba', ['location' => 'Las Vegas', 'name' => 'Aces', 'abbreviation' => 'ASH'], ['location' => 'Washington', 'name' => 'Mystics', 'abbreviation' => 'WAS'], 'Las Vegas Aces', 'Washington Mystics'],
    'cfb' => ['cfb', ['school' => 'Home', 'mascot' => 'Hawks', 'abbreviation' => 'BEA'], ['school' => 'Away', 'mascot' => 'Bears', 'abbreviation' => 'AWY'], 'Home Hawks', 'Away Bears'],
    'wcbb' => ['wcbb', ['school' => 'Michigan', 'mascot' => 'Wolverines', 'abbreviation' => 'MICH'], ['school' => 'Michigan State', 'mascot' => 'Spartans', 'abbreviation' => 'MSU'], 'Michigan Wolverines', 'Michigan State Spartans'],
    'mlb' => ['mlb', ['location' => 'New York', 'name' => 'Yankees', 'abbreviation' => 'NYY'], ['location' => 'New York', 'name' => 'Mets', 'abbreviation' => 'NYM'], 'New York Yankees', 'New York Mets'],
]);

function pairedCalculatorFixture(string $sport, array $homeAttributes, array $awayAttributes, string $homeName, string $awayName, string $market): array
{
    $context = app(SportContextResolver::class)->resolve($sport);
    $team = $context->models['team'];
    $gameClass = $context->models['game'];
    $predictionClass = $context->models['prediction'];
    $home = $team::factory()->create($homeAttributes);
    $away = $team::factory()->create($awayAttributes);
    $outcomes = $market === 'spreads'
        ? [['name' => $homeName, 'point' => -4, 'price' => -110], ['name' => $awayName, 'point' => 4, 'price' => -110]]
        : [['name' => $homeName, 'price' => -150], ['name' => $awayName, 'price' => 180]];
    $game = $gameClass::factory()->create(['home_team_id' => $home->id, 'away_team_id' => $away->id,
        'status' => 'STATUS_SCHEDULED', 'odds_updated_at' => now(),
        'odds_data' => ['bookmakers' => [['markets' => [['key' => $market, 'outcomes' => $outcomes]]]]]]);
    $attributes = array_intersect_key(['game_id' => $game->id, 'season' => 2026, 'season_type' => '2',
        'home_elo' => 1550, 'away_elo' => 1450, 'home_team_elo' => 1550, 'away_team_elo' => 1450,
        'predicted_spread' => 0, 'predicted_total' => 50, 'win_probability' => .8, 'confidence_score' => 70,
        'model_metadata' => ['statistical_inputs_available' => true, 'provisional' => false, 'analysis_layer' => ['trust_score' => 90]]],
        array_flip(Schema::getColumnListing((new $predictionClass)->getTable())));
    $predictionClass::query()->create($attributes);
    $calculator = match ($sport) {
        'nba' => app(CalculateBettingValue::class),
        'nfl' => app(App\Actions\NFL\CalculateBettingValue::class),
        'cbb' => app(App\Actions\CBB\CalculateBettingValue::class),
        'wnba' => app(App\Actions\WNBA\CalculateBettingValue::class),
        default => app(GenericBettingValue::class),
    };

    return [$game->fresh(['homeTeam', 'awayTeam', 'prediction']), $calculator];
}

it('binds spread recommendations to distinct paired team identities', function (string $sport, array $home, array $away, string $homeName, string $awayName) {
    [$game, $calculator] = pairedCalculatorFixture($sport, $home, $away, $homeName, $awayName, 'spreads');
    $before = $game->getRawOriginal();
    $result = $calculator instanceof GenericBettingValue ? $calculator->execute($game, $sport) : $calculator->execute($game);
    $spread = collect($result)->firstWhere('type', 'spread');
    expect($spread)->not->toBeNull()->and($spread['bet_team'])->toBe($sport === 'cbb' ? $away['school'] : $awayName)
        ->and((float) $spread['market_line'])->toBe(-4.0)->and((float) $spread['odds'])->toBe(-110.0)
        ->and($game->fresh()->getRawOriginal())->toBe($before);
})->with('pairedCalculatorSports');

it('binds moneyline recommendations to distinct paired team prices', function (string $sport, array $home, array $away, string $homeName, string $awayName) {
    [$game, $calculator] = pairedCalculatorFixture($sport, $home, $away, $homeName, $awayName, 'h2h');
    $result = $calculator instanceof GenericBettingValue ? $calculator->execute($game, $sport) : $calculator->execute($game);
    $moneyline = collect($result)->firstWhere('type', 'moneyline');
    expect($moneyline)->not->toBeNull()->and($moneyline['bet_team'])->toBe($sport === 'cbb' ? $home['school'] : $homeName)
        ->and((float) $moneyline['odds'])->toBe(-150.0);
})->with('pairedCalculatorSports');
