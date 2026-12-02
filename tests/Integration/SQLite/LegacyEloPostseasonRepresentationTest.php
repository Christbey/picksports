<?php

use App\Actions\MLB\CalculateElo;
use App\Models\MLB\Game;
use Illuminate\Support\Facades\Http;
use Tests\StandaloneEloTestCase;

uses(StandaloneEloTestCase::class);

it('preserves the configured MLB postseason multiplier for integer and persisted-text season types', function (int|string $seasonType): void {
    Http::preventStrayRequests();
    $game = new Game;
    $game->forceFill(['status' => 'STATUS_FINAL', 'season_type' => 3, 'season' => 2026,
        'week' => 2, 'game_date' => '2026-06-15', 'game_time' => '12:00:00',
        'home_score' => 5, 'away_score' => 3, 'neutral_site' => false]);
    $calculator = new CalculateElo;
    $integerTeam = $calculator->previewChanges($game, 1500, 1500);
    $integerPitcher = $calculator->previewPitcherChanges($game, 1500, 1500);
    $game->season_type = $seasonType;
    expect($calculator->previewChanges($game, 1500, 1500))->toBe($integerTeam)
        ->and($calculator->previewPitcherChanges($game, 1500, 1500))->toBe($integerPitcher);
    $game->season_type = 2;
    expect($integerTeam['home_change'])->toBeGreaterThan($calculator->previewChanges($game, 1500, 1500)['home_change'])
        ->and($integerPitcher['home_change'])->toBeGreaterThan($calculator->previewPitcherChanges($game, 1500, 1500)['home_change']);
})->with([3, '3']);
