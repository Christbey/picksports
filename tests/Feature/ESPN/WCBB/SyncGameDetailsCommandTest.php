<?php

use App\Jobs\ESPN\WCBB\FetchGameDetails;
use App\Models\WCBB\Game;
use App\Models\WCBB\Player;
use App\Models\WCBB\PlayerStat;
use App\Models\WCBB\Team;
use App\Models\WCBB\TeamStat;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

it('selects WCBB detail gaps without repeatedly requiring disabled play ingestion', function () {
    Queue::fake();
    Http::preventStrayRequests();
    $home = Team::factory()->create();
    $away = Team::factory()->create();
    $complete = Game::factory()->create(['home_team_id' => $home->id, 'away_team_id' => $away->id,
        'status' => 'STATUS_FINAL', 'game_date' => now()->subDay(), 'home_score' => 70, 'away_score' => 60]);
    $player = Player::factory()->create(['team_id' => $home->id, 'espn_id' => '123456', 'first_name' => 'Test', 'last_name' => 'Guard', 'full_name' => 'Test Guard']);
    foreach ([$complete, $missingScores = $complete->replicate(), $missingTeamStats = $complete->replicate()] as $game) {
        if (! $game->exists) {
            $game->espn_event_id = (string) fake()->unique()->numberBetween(100000000, 999999999);
            $game->save();
        }
        PlayerStat::create(['game_id' => $game->id, 'team_id' => $home->id, 'player_id' => $player->id, 'points' => 10]);
        foreach ([$home, $away] as $team) {
            TeamStat::factory()->create(['game_id' => $game->id, 'team_id' => $team->id]);
        }
    }
    $missingScores->update(['home_score' => null, 'away_score' => null]);
    $missingTeamStats->teamStats()->where('team_id', $away->id)->delete();
    $this->artisan('espn:sync-wcbb-game-details', ['--lookback-days' => 7])->assertSuccessful();
    Queue::assertPushed(FetchGameDetails::class, 2);
    Queue::assertNotPushed(FetchGameDetails::class, fn ($job) => $job->uniqueId() === $complete->espn_event_id);
});
