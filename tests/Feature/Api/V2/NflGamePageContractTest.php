<?php

use App\Models\NFL\Game;
use App\Models\NFL\Prediction;
use App\Models\NFL\Team;
use App\Models\NFL\TeamStat;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;

it('returns NFL page data using the same gated prediction contract', function () {
    config(['subscriptions.enforce_tiers' => false]);
    Sanctum::actingAs(User::factory()->create());
    $game = Game::factory()->for(Team::factory(), 'homeTeam')->for(Team::factory(), 'awayTeam')->create(['season' => 2026, 'season_type' => '2']);
    Prediction::factory()->create(['game_id' => $game->id]);
    TeamStat::create(['game_id' => $game->id, 'team_id' => $game->home_team_id, 'team_type' => 'home', 'rushing_yards' => 120]);
    $prediction = $this->getJson("/api/v2/sports/nfl/games/{$game->id}/prediction")->assertSuccessful()->json('data');
    $page = $this->getJson("/api/v2/sports/nfl/games/{$game->id}/page")->assertSuccessful()
        ->assertJsonPath('data.game.id', $game->id)
        ->assertJsonPath('data.team_stats.0.stats.rushing_yards', 120)
        ->assertJsonPath('meta.contract', 'sports.games.page.show')
        ->assertJsonMissingPath('data.prediction.model_metadata');
    expect($page->json('data.prediction'))->toBe($prediction);
});

it('allows a game without a prediction but rejects missing games and unauthenticated readers', function () {
    $this->getJson('/api/v2/sports/nfl/games/1/page')->assertUnauthorized();
    config(['subscriptions.enforce_tiers' => false]);
    Sanctum::actingAs(User::factory()->create());
    $game = Game::factory()->for(Team::factory(), 'homeTeam')->for(Team::factory(), 'awayTeam')->create();
    $this->getJson("/api/v2/sports/nfl/games/{$game->id}/page")->assertSuccessful()->assertJsonPath('data.prediction', null);
    $this->getJson('/api/v2/sports/nfl/games/999999/page')->assertNotFound();
});

it('does not bypass subscription access through the composite page', function () {
    config(['subscriptions.enforce_tiers' => true, 'subscriptions.tier_bypass_user_ids' => []]);
    Sanctum::actingAs(User::factory()->create());
    $game = Game::factory()->for(Team::factory(), 'homeTeam')->for(Team::factory(), 'awayTeam')->create();
    $this->getJson("/api/v2/sports/nfl/games/{$game->id}/page")->assertForbidden();
});

it('characterizes bounded sequential synthetic page reads without external services', function (): void {
    Http::preventStrayRequests();
    Queue::fake();
    Mail::fake();
    Notification::fake();
    config(['subscriptions.enforce_tiers' => false]);
    Sanctum::actingAs(User::factory()->create());
    $game = Game::factory()->for(Team::factory(), 'homeTeam')->for(Team::factory(), 'awayTeam')->create(['season' => 2026, 'season_type' => '2']);
    Prediction::factory()->create(['game_id' => $game->id]);
    $expected = $this->getJson("/api/v2/sports/nfl/games/{$game->id}/page")->assertSuccessful()->json('data');
    $baselineUsed = memory_get_usage(false);
    $baselinePeak = memory_get_peak_usage(true);
    $queries = 0;
    DB::listen(function () use (&$queries): void {
        $queries++;
    });
    $queryCounts = [];
    $usedMemory = [];
    $durations = [];
    for ($request = 0; $request < 16; $request++) {
        $queries = 0;
        $started = hrtime(true);
        $this->getJson("/api/v2/sports/nfl/games/{$game->id}/page")
            ->assertSuccessful()
            ->assertJsonPath('data.game.id', $game->id)
            ->assertJsonPath('meta.contract', 'sports.games.page.show')
            ->assertJsonPath('data', $expected);
        $queryCounts[] = $queries;
        $usedMemory[] = memory_get_usage(false);
        $durations[] = (hrtime(true) - $started) / 1_000_000;
    }
    sort($durations);
    Http::assertNothingSent();
    fwrite(STDERR, json_encode([
        'scope' => 'synthetic_sequential_in_process_no_production_capacity_claim',
        'requests' => count($durations),
        'warmup_requests' => 1,
        'query_counts' => $queryCounts,
        'used_memory_bytes' => $usedMemory,
        'baseline_used_memory_bytes' => $baselineUsed,
        'p50_nearest_rank_ms' => $durations[7],
        'p95_ms' => $durations[15],
        'max_ms' => max($durations),
        'php_process_peak_bytes' => memory_get_peak_usage(true),
        'incremental_peak_bytes' => max(0, memory_get_peak_usage(true) - $baselinePeak),
        'database_driver' => DB::connection()->getDriverName(),
        'external_http_requests' => 0,
    ], JSON_THROW_ON_ERROR)."\n");
});
