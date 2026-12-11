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
            TeamStat::factory()->create(['game_id' => $game->id, 'team_id' => $team->id, 'points' => $team->is($home) ? 70 : 60]);
        }
    }
    $missingScores->update(['home_score' => null, 'away_score' => null]);
    $missingTeamStats->teamStats()->where('team_id', $away->id)->delete();
    $this->artisan('espn:sync-wcbb-game-details', ['--lookback-days' => 7])->assertSuccessful();
    Queue::assertPushed(FetchGameDetails::class, 2);
    Queue::assertNotPushed(FetchGameDetails::class, fn ($job) => $job->uniqueId() === $complete->espn_event_id);
});

it('only dispatches observed active or final WCBB detail gaps', function (string $status, bool $selected) {
    Queue::fake();
    Http::preventStrayRequests();
    $game = Game::factory()->for(Team::factory(), 'homeTeam')->for(Team::factory(), 'awayTeam')->create([
        'status' => $status,
        'game_date' => now()->toDateString(),
        'home_score' => null,
        'away_score' => null,
    ]);

    $this->artisan('espn:sync-wcbb-game-details', ['--lookback-days' => 7, '--days-forward' => 1])->assertSuccessful();

    Queue::assertPushed(FetchGameDetails::class, $selected ? 1 : 0);
    if ($selected) {
        Queue::assertPushed(FetchGameDetails::class, fn ($job) => $job->uniqueId() === $game->espn_event_id);
    }
})->with([
    'final' => ['STATUS_FINAL', true],
    'full time' => ['STATUS_FULL_TIME', true],
    'in progress' => ['STATUS_IN_PROGRESS', true],
    'halftime' => ['STATUS_HALFTIME', true],
    'end period' => ['STATUS_END_PERIOD', true],
    'scheduled' => ['STATUS_SCHEDULED', false],
    'postponed' => ['STATUS_POSTPONED', false],
    'canceled' => ['STATUS_CANCELED', false],
]);

it('does not let future WCBB fixtures consume the newest-first dispatch budget', function () {
    Queue::fake();
    Http::preventStrayRequests();
    Game::factory()->for(Team::factory(), 'homeTeam')->for(Team::factory(), 'awayTeam')->create(['status' => 'STATUS_SCHEDULED', 'game_date' => now()->addDay()]);
    Game::factory()->for(Team::factory(), 'homeTeam')->for(Team::factory(), 'awayTeam')->create(['status' => 'STATUS_POSTPONED', 'game_date' => now()->addDay()]);
    $final = Game::factory()->for(Team::factory(), 'homeTeam')->for(Team::factory(), 'awayTeam')->create(['status' => 'STATUS_FINAL', 'game_date' => now()->subDay(), 'home_score' => null, 'away_score' => null]);

    $this->artisan('espn:sync-wcbb-game-details', [
        '--lookback-days' => 7, '--days-forward' => 1, '--latest' => true, '--limit' => 1,
    ])->assertSuccessful();

    Queue::assertPushed(FetchGameDetails::class, 1);
    Queue::assertPushed(FetchGameDetails::class, fn ($job) => $job->uniqueId() === $final->espn_event_id);
});

it('keeps explicit WCBB event recovery independent of sweep eligibility', function () {
    Queue::fake();
    Http::preventStrayRequests();
    $game = Game::factory()->for(Team::factory(), 'homeTeam')->for(Team::factory(), 'awayTeam')->create(['status' => 'STATUS_POSTPONED', 'game_date' => now()->addDays(14)]);

    $this->artisan('espn:sync-wcbb-game-details', ['eventId' => $game->espn_event_id])->assertSuccessful();

    Queue::assertPushed(FetchGameDetails::class, 1);
    Queue::assertPushed(FetchGameDetails::class, fn ($job) => $job->uniqueId() === $game->espn_event_id);
});

it('recovers final WCBB box scores whose stored points disagree with the final', function (?int $homePoints, ?int $awayPoints) {
    Queue::fake();
    Http::preventStrayRequests();
    $home = Team::factory()->create();
    $away = Team::factory()->create();
    $game = Game::factory()->create(['home_team_id' => $home->id, 'away_team_id' => $away->id,
        'status' => 'STATUS_FINAL', 'game_date' => now()->subDay(), 'home_score' => 80, 'away_score' => 36]);
    $player = Player::factory()->create(['team_id' => $home->id, 'espn_id' => '987654', 'first_name' => 'Test', 'last_name' => 'Guard', 'full_name' => 'Test Guard']);
    PlayerStat::create(['game_id' => $game->id, 'team_id' => $home->id, 'player_id' => $player->id, 'points' => 10]);
    TeamStat::factory()->create(['game_id' => $game->id, 'team_id' => $home->id, 'points' => $homePoints]);
    TeamStat::factory()->create(['game_id' => $game->id, 'team_id' => $away->id, 'points' => $awayPoints]);

    $this->artisan('espn:sync-wcbb-game-details', ['--lookback-days' => 7])->assertSuccessful();

    Queue::assertPushed(FetchGameDetails::class, 1);
    Queue::assertPushed(FetchGameDetails::class, fn ($job) => $job->uniqueId() === $game->espn_event_id);
    expect($game->fresh()->home_score)->toBe(80)->and($game->fresh()->away_score)->toBe(36);
})->with(['partial pair' => [67, 24], 'home only' => [67, 36], 'away only' => [80, 24], 'missing home points' => [null, 36], 'missing away points' => [80, null]]);
