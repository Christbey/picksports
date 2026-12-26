<?php

use App\Actions\CBB\GeneratePrediction;
use App\Models\CBB\Game;
use App\Models\CBB\Team;

it('freezes the selected CBB quote and never borrows evidence from a later game or book', function () {
    config(['elo_integrity.enabled' => false]);
    $game = Game::factory()->create(['season' => 2027, 'season_type' => '2', 'status' => 'STATUS_SCHEDULED', 'game_date' => today()->addDay(),
        'home_team_id' => Team::factory()->create(['school' => 'Gonzaga', 'elo_rating' => 1550])->id,
        'away_team_id' => Team::factory()->create(['school' => 'Baylor', 'elo_rating' => 1500])->id,
        'home_score' => null, 'away_score' => null, 'odds_updated_at' => now()]);
    $book = ['key' => 'draftkings', 'markets' => [['key' => 'spreads', 'outcomes' => [
        ['name' => 'Gonzaga', 'point' => -4.5], ['name' => 'Baylor', 'point' => 4.5],
    ]]]];
    $odds = ['home_team' => 'Gonzaga', 'away_team' => 'Baylor', 'bookmakers' => [$book]];
    $game->odds_data = $odds;
    $generator = app(GeneratePrediction::class);
    $data = $generator->preview($game);
    expect(data_get($data, 'model_metadata.market_context.bookmaker_spread.home_line'))->toEqual(-4.5);
    $odds['bookmakers'][0]['markets'][0]['outcomes'][1]['point'] = 5;
    $odds['bookmakers'][] = array_replace($book, ['key' => 'another']);
    $game->odds_data = $odds;
    expect(data_get($generator->preview($game), 'model_metadata.market_context.bookmaker_spread'))->toBeNull();
    $game->odds_updated_at = now()->subHours(40);
    expect(data_get($generator->preview($game), 'vegas_spread'))->toBeNull();
});
