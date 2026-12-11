<?php

use App\Models\GameOddsSnapshot;
use App\Models\NFL\Game;
use App\Models\NFL\GameWeather;
use App\Models\NFL\Team;
use App\Models\SportEvent;
use App\Models\SportEventProviderMapping;
use App\Services\Sports\SportEventIdentitySynchronizer;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

use function Pest\Laravel\artisan;

uses()->group('nfl');

it('imports nflverse schedules with closing lines weather coaches and quarterbacks', function () {
    config(['app.timezone' => 'America/Chicago']);
    Team::factory()->create([
        'abbreviation' => 'KC',
        'location' => 'Kansas City',
        'name' => 'Chiefs',
    ]);
    Team::factory()->create([
        'abbreviation' => 'DEN',
        'location' => 'Denver',
        'name' => 'Broncos',
    ]);

    $path = sys_get_temp_dir().'/nflverse-schedules-test.csv';
    File::put($path, implode("\n", [
        'game_id,season,game_type,week,gameday,gametime,away_team,home_team,away_score,home_score,spread_line,total_line,away_spread_odds,home_spread_odds,over_odds,under_odds,away_qb_id,away_qb_name,home_qb_id,home_qb_name,away_coach,home_coach,stadium,stadium_id,roof,surface,temp,wind,away_rest,home_rest,div_game,location',
        '2026_01_DEN_KC,2026,REG,1,2026-09-13,20:20,DEN,KC,17,24,-2.5,44.5,-110,-108,-112,-108,00-0031234,Bo Nix,00-0033873,Patrick Mahomes,Sean Payton,Andy Reid,GEHA Field at Arrowhead Stadium,KAN00,outdoors,grass,72,8,7,7,1,Home',
    ]));

    artisan('nfl:import-nflverse-schedules', [
        'file' => $path,
        '--from-season' => 2026,
        '--to-season' => 2026,
    ])->assertExitCode(0);

    $game = Game::query()->where('nflverse_game_id', '2026_01_DEN_KC')->firstOrFail();

    expect($game->short_name)->toBe('DEN @ KC')
        ->and($game->game_date->toDateString())->toBe('2026-09-14')
        ->and($game->game_time)->toBe('00:20:00')
        ->and($game->sportEvent->starts_at->utc()->format('Y-m-d H:i:s'))->toBe('2026-09-14 00:20:00')
        ->and($game->season_type)->toBe('2')
        ->and($game->home_score)->toBe(24)
        ->and($game->away_score)->toBe(17)
        ->and($game->home_qb_name)->toBe('Patrick Mahomes')
        ->and($game->away_qb_name)->toBe('Bo Nix')
        ->and($game->home_coach)->toBe('Andy Reid')
        ->and($game->away_coach)->toBe('Sean Payton')
        ->and($game->roof)->toBe('outdoors')
        ->and($game->surface)->toBe('grass')
        ->and($game->division_game)->toBeTrue();

    $snapshot = GameOddsSnapshot::query()->where('game_id', $game->id)->firstOrFail();

    expect($snapshot->source)->toBe('nflverse')
        ->and(data_get($snapshot->market_context, 'line_type'))->toBe('closing')
        ->and(data_get($snapshot->odds_data, 'bookmakers.0.markets.0.outcomes.0.point'))->toBe(2.5)
        ->and(data_get($snapshot->odds_data, 'bookmakers.0.markets.0.outcomes.1.point'))->toBe(-2.5)
        ->and($snapshot->commence_time->utc()->format('Y-m-d H:i:s'))->toBe('2026-09-14 00:20:00')
        ->and(data_get($snapshot->market_context, 'capture_time_is_synthetic'))->toBeTrue()
        ->and(data_get($snapshot->market_context, 'normalization_version'))->toBe('nflverse_schedule_v2')
        ->and(data_get($snapshot->odds_data, 'bookmakers.0.markets.1.outcomes.0.point'))->toBe(44.5);

    $weather = GameWeather::query()->where('game_id', $game->id)->firstOrFail();

    expect($weather->provider)->toBe('nflverse')
        ->and((float) $weather->temperature_f)->toBe(72.0)
        ->and((float) $weather->wind_speed_mph)->toBe(8.0)
        ->and($weather->is_indoor)->toBeFalse();
});

it('enriches existing espn games instead of duplicating them', function () {
    $home = Team::factory()->create([
        'abbreviation' => 'KC',
        'location' => 'Kansas City',
        'name' => 'Chiefs',
    ]);
    $away = Team::factory()->create([
        'abbreviation' => 'DEN',
        'location' => 'Denver',
        'name' => 'Broncos',
    ]);

    Game::factory()->create([
        'espn_event_id' => '401671789',
        'espn_uid' => 's:20~l:28~e:401671789',
        'season' => 2026,
        'season_type' => '2',
        'week' => 1,
        'game_date' => '2026-09-13',
        'game_time' => '20:20:00',
        'home_team_id' => $home->id,
        'away_team_id' => $away->id,
        'home_score' => null,
        'away_score' => null,
        'status' => 'STATUS_SCHEDULED',
    ]);

    $path = sys_get_temp_dir().'/nflverse-schedules-existing-test.csv';
    File::put($path, implode("\n", [
        'game_id,season,game_type,week,gameday,gametime,away_team,home_team,away_score,home_score,espn,spread_line,total_line,away_qb_id,away_qb_name,home_qb_id,home_qb_name,away_coach,home_coach,stadium,roof,surface',
        '2026_01_DEN_KC,2026,REG,1,2026-09-13,20:20,DEN,KC,,,401671789,-2.5,44.5,00-0031234,Bo Nix,00-0033873,Patrick Mahomes,Sean Payton,Andy Reid,GEHA Field,outdoors,grass',
    ]));

    artisan('nfl:import-nflverse-schedules', ['file' => $path])
        ->assertExitCode(0);

    expect(Game::query()->count())->toBe(1);

    $game = Game::query()->firstOrFail();

    expect($game->espn_event_id)->toBe('401671789')
        ->and($game->nflverse_game_id)->toBe('2026_01_DEN_KC')
        ->and($game->home_qb_name)->toBe('Patrick Mahomes')
        ->and($game->odds_data)->not->toBeNull();
});

it('does not reset a completed ESPN game when an unscored schedule is imported', function () {
    $home = Team::factory()->create(['abbreviation' => 'KC']);
    $away = Team::factory()->create(['abbreviation' => 'DEN']);
    $game = Game::factory()->create(['season' => 2026, 'espn_event_id' => '401999999', 'home_team_id' => $home->id, 'away_team_id' => $away->id, 'status' => 'STATUS_FINAL', 'home_score' => 24, 'away_score' => 17, 'period' => 4]);
    $path = tempnam(sys_get_temp_dir(), 'nfl-stale-');
    File::put($path, "game_id,season,game_type,week,gameday,gametime,away_team,home_team,away_score,home_score,espn,home_coach\n2026_01_DEN_KC,2026,REG,1,2026-09-13,13:00,DEN,KC,,,401999999,Andy Reid\n");
    try {
        artisan('nfl:import-nflverse-schedules', ['file' => $path])->assertExitCode(0);
        $game->refresh();
        expect($game->status)->toBe('STATUS_FINAL')->and($game->home_score)->toBe(24)->and($game->away_score)->toBe(17)->and($game->period)->toBe(4)->and($game->home_coach)->toBe('Andy Reid');
    } finally {
        unlink($path);
    }
});

it('preserves an existing quarterback identity when a schedule refresh is blank or conflicting', function (string $qbId, string $qbName) {
    $home = Team::factory()->create(['abbreviation' => 'SEA']);
    $away = Team::factory()->create(['abbreviation' => 'NE']);
    $game = Game::factory()->create(['espn_event_id' => '401872656', 'season' => 2026, 'season_type' => '2', 'week' => 1,
        'game_date' => '2026-09-11', 'home_team_id' => $home->id, 'away_team_id' => $away->id,
        'status' => 'STATUS_FINAL', 'home_score' => 20, 'away_score' => 13,
        'home_qb_id' => '00-0035228', 'home_qb_name' => 'Sam Darnold']);
    $path = sys_get_temp_dir().'/nfl-qb-preserve-'.uniqid().'.csv';
    File::put($path, "game_id,espn,season,game_type,week,gameday,gametime,home_team,away_team,home_score,away_score,home_qb_id,home_qb_name\n2026_01_NE_SEA,401872656,2026,REG,1,2026-09-10,20:00,SEA,NE,20,13,$qbId,$qbName\n");
    try {
        artisan('nfl:import-nflverse-schedules', ['file' => $path, '--from-season' => 2026, '--to-season' => 2026])->assertExitCode(0);
        expect($game->fresh()->home_qb_name)->toBe('Sam Darnold')->and($game->fresh()->home_qb_id)->toBe('00-0035228')
            ->and($game->fresh()->nflverse_game_id)->toBe('2026_01_NE_SEA')
            ->and($game->fresh()->sport_event_id)->not->toBeNull();
    } finally {
        File::delete($path);
    }
})->with([['', ''], ['00-0035704', 'Drew Lock']]);

it('refuses ambiguous or conflicting schedule identities without changing games', function (string $conflict) {
    $home = Team::factory()->create(['abbreviation' => 'KC']);
    $away = Team::factory()->create(['abbreviation' => 'DEN']);
    $attributes = ['season' => 2026, 'season_type' => '2', 'week' => 1,
        'game_date' => '2026-09-13', 'game_time' => '17:00:00',
        'home_team_id' => $home->id, 'away_team_id' => $away->id,
        'home_score' => 24, 'away_score' => 17];
    Game::factory()->create([...$attributes, 'espn_event_id' => '401000001',
        'nflverse_game_id' => $conflict === 'existing-provider' ? 'different-source-game' : null,
        'home_team_id' => $conflict === 'participants' ? $away->id : $home->id]);
    if (in_array($conflict, ['split-keys', 'fallback'], true)) {
        Game::factory()->create([...$attributes, 'espn_event_id' => '401000002',
            'nflverse_game_id' => $conflict === 'split-keys' ? '2026_01_DEN_KC' : null]);
    }
    if ($conflict === 'team-alias') {
        Team::factory()->create(['abbreviation' => 'OAK']);
        Team::factory()->create(['abbreviation' => 'LV']);
    }
    $before = Game::query()->orderBy('id')->get()->toArray();
    $path = tempnam(sys_get_temp_dir(), 'nfl-collision-');
    $espn = $conflict === 'fallback' ? '' : '401000001';
    File::put($path, "game_id,espn,season,game_type,week,gameday,gametime,home_team,away_team,home_score,away_score\n2026_01_DEN_KC,$espn,2026,REG,1,2026-09-13,13:00,KC,DEN,24,17\n");
    try {
        expect(fn () => artisan('nfl:import-nflverse-schedules', ['file' => $path])->run())->toThrow(RuntimeException::class);
        expect(Game::query()->orderBy('id')->get()->toArray())->toBe($before)
            ->and(GameOddsSnapshot::query()->count())->toBe(0)
            ->and(GameWeather::query()->count())->toBe(0);
    } finally {
        File::delete($path);
    }
})->with(['split-keys', 'fallback', 'participants', 'existing-provider', 'team-alias']);

it('rolls back a schedule row when canonical synchronization fails', function (bool $existing) {
    $home = Team::factory()->create(['abbreviation' => 'KC']);
    $away = Team::factory()->create(['abbreviation' => 'DEN']);
    if ($existing) {
        Game::factory()->create(['espn_event_id' => '401000001', 'season' => 2026,
            'home_team_id' => $home->id, 'away_team_id' => $away->id]);
    }
    $before = Game::query()->get()->toArray();
    $real = app(SportEventIdentitySynchronizer::class);
    $this->mock(SportEventIdentitySynchronizer::class)
        ->shouldReceive('sync')->once()->andReturnUsing(function ($sport, $game) use ($real) {
            $real->sync($sport, $game);
            throw new RuntimeException('Synthetic canonical failure after writes');
        });
    $path = tempnam(sys_get_temp_dir(), 'nfl-atomic-');
    File::put($path, "game_id,espn,season,game_type,week,gameday,gametime,home_team,away_team,home_score,away_score\n2026_01_DEN_KC,401000001,2026,REG,1,2026-09-13,13:00,KC,DEN,24,17\n");
    try {
        expect(fn () => artisan('nfl:import-nflverse-schedules', ['file' => $path])->run())->toThrow(RuntimeException::class, 'Synthetic canonical failure');
        expect(Game::query()->get()->toArray())->toBe($before)
            ->and(SportEvent::query()->count())->toBe(0)
            ->and(SportEventProviderMapping::query()->count())->toBe(0)
            ->and(GameOddsSnapshot::query()->count())->toBe(0)
            ->and(GameWeather::query()->count())->toBe(0);
    } finally {
        File::delete($path);
    }
})->with([true, false]);

it('rolls back game canonical and closing-line writes when weather storage fails', function () {
    Team::factory()->create(['abbreviation' => 'KC']);
    Team::factory()->create(['abbreviation' => 'DEN']);
    DB::statement("CREATE TRIGGER refuse_test_weather BEFORE INSERT ON nfl_game_weather BEGIN SELECT RAISE(ABORT, 'Synthetic weather failure'); END");
    $path = tempnam(sys_get_temp_dir(), 'nfl-weather-rollback-');
    File::put($path, "game_id,season,game_type,week,gameday,gametime,home_team,away_team,home_score,away_score,spread_line,total_line,temp,wind\n2026_01_DEN_KC,2026,REG,1,2026-09-13,13:00,KC,DEN,24,17,-2.5,44.5,72,8\n");
    try {
        expect(fn () => artisan('nfl:import-nflverse-schedules', ['file' => $path])->run())
            ->toThrow(QueryException::class, 'Synthetic weather failure');
        expect(Game::query()->count())->toBe(0)
            ->and(SportEvent::query()->count())->toBe(0)
            ->and(SportEventProviderMapping::query()->count())->toBe(0)
            ->and(GameOddsSnapshot::query()->count())->toBe(0)
            ->and(GameWeather::query()->count())->toBe(0);
    } finally {
        DB::statement('DROP TRIGGER refuse_test_weather');
        File::delete($path);
    }
});
