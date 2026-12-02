<?php

use App\Models\CFB\Game;
use App\Models\CFB\Team;
use App\Models\CFB\TeamSeasonAffiliation;
use App\Services\CFB\Predictions\CfbEloInputCapture;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\StandaloneEloTestCase;
use Tests\Support\ObservedCfbGameFixture;

uses(StandaloneEloTestCase::class);

it('clears capture ownership after proof serialization refuses malformed stored source bytes', function (): void {
    Http::preventStrayRequests();
    $teams = Team::factory()->count(2)->create(['division' => 'FBS', 'elo_rating' => 1500]);
    foreach ($teams as $team) {
        TeamSeasonAffiliation::create(['team_id' => $team->id, 'season' => 2026,
            'subdivision' => 'FBS', 'conference' => 'Synthetic', 'source' => 'synthetic_cleanup_control']);
    }
    $game = Game::factory()->create(['home_team_id' => $teams[0]->id, 'away_team_id' => $teams[1]->id,
        'season' => 2026, 'week' => 1, 'season_type' => '2', 'status' => 'STATUS_SCHEDULED', 'venue_name' => 'Valid venue']);
    $game = ObservedCfbGameFixture::observe($game, '2026-09-03T12:00:00Z');
    $capture = app(CfbEloInputCapture::class);
    $calls = 0;
    $callback = function () use (&$calls): string {
        $calls++;

        return 'captured';
    };
    expect($capture->capture($game, $callback))->toBe('captured');
    DB::table('cfb_games')->where('id', $game->id)->update(['venue_name' => "invalid-\xff"]);
    expect(fn () => $capture->capture($game, $callback))->toThrow(JsonException::class);
    expect($calls)->toBe(1)->and(DB::connection()->transactionLevel())->toBe(0)
        ->and(DB::connection()->getPdo()->inTransaction())->toBeFalse();
    DB::table('cfb_games')->where('id', $game->id)->update(['venue_name' => 'Restored venue']);
    expect($capture->capture($game, $callback))->toBe('captured')->and($calls)->toBe(2)
        ->and(DB::connection()->transactionLevel())->toBe(0)->and(DB::connection()->getPdo()->inTransaction())->toBeFalse();
});
