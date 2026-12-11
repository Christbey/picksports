<?php

use App\Application\Sports\ReadModels\GameSummaryMapper;
use App\Http\Resources\Api\V2\SportGameResource;
use App\Http\Resources\NFL\GameResource;
use App\Models\NFL\Game;
use App\Models\NFL\Team;
use App\Services\Api\V2\SportContextResolver;
use App\Services\NFL\NflGameQuarterbackIdentitySync;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

function qbPlayRoleFixture(): Game
{
    $home = Team::factory()->create(['abbreviation' => 'SEA']);
    $away = Team::factory()->create(['abbreviation' => 'ARI']);
    $game = Game::factory()->create(['home_team_id' => $home->id, 'away_team_id' => $away->id,
        'season' => 2026, 'season_type' => '2', 'week' => 9, 'game_date' => '2026-11-08',
        'status' => 'STATUS_FINAL', 'home_score' => 20, 'away_score' => 10,
        'nflverse_game_id' => '2026_09_ARI_SEA', 'home_qb_id' => '00-0000001', 'home_qb_name' => 'Opening QB',
        'away_qb_id' => '00-0000003', 'away_qb_name' => 'Away QB',
        'quarterback_identity_evidence' => ['home' => ['provider' => 'schedule', 'qb_name' => 'Opening QB']]]);
    foreach ([['SEA', '00-0000001', 'Opening QB'], ['SEA', '00-0000002', 'Closing QB'], ['ARI', '00-0000003', 'Away QB']] as [$team, $id, $name]) {
        DB::table('nflverse_rosters')->insert(['nflverse_roster_key' => $id, 'season' => 2026,
            'team' => $team, 'gsis_id' => $id, 'full_name' => $name, 'position' => 'QB']);
    }
    for ($i = 1; $i <= 60; $i++) {
        $homePlay = $i % 2 === 1;
        $qb = $homePlay ? '00-0000001' : '00-0000003';
        DB::table('nflverse_pbp_plays')->insert(['nflverse_play_key' => 'roles-'.$i,
            'nfl_game_id' => $game->id, 'nflverse_game_id' => $game->nflverse_game_id,
            'play_id' => (string) $i, 'season' => 2026, 'week' => 9, 'season_type' => 'REG',
            'home_team' => 'SEA', 'away_team' => 'ARI', 'possession_team_id' => $homePlay ? $home->id : $away->id,
            'possession_team' => $homePlay ? 'SEA' : 'ARI',
            'quarter' => (int) ceil($i / 15), 'down' => 1, 'game_seconds_remaining' => 3600 - $i * 50,
            'play_type' => $i === 59 ? 'qb_kneel' : 'pass',
            'passer_player_id' => $i === 59 ? null : $qb, 'rusher_player_id' => $i === 59 ? '00-0000002' : null]);
    }
    DB::table('nflverse_pbp_plays')->insert(['nflverse_play_key' => 'roles-end',
        'nfl_game_id' => $game->id, 'nflverse_game_id' => $game->nflverse_game_id,
        'play_id' => '61', 'season' => 2026, 'week' => 9, 'season_type' => 'REG', 'home_team' => 'SEA',
        'away_team' => 'ARI', 'quarter' => 4, 'game_seconds_remaining' => 0, 'play_type' => 'game_end']);
    DB::table('nfl_plays')->insert(['game_id' => $game->id, 'espn_play_id' => 'end', 'sequence_number' => 200,
        'period' => 4, 'clock' => '0:00', 'play_text' => 'End of Game', 'home_score' => 20, 'away_score' => 10]);

    return $game;
}

it('stores separate opening and finishing quarterbacks and preserves source evidence', function () {
    $game = qbPlayRoleFixture();
    $sync = app(NflGameQuarterbackIdentitySync::class);
    $before = $game->fresh()->getAttributes();
    expect($sync->syncStoredPlays(2026, false, $game->id)['changed_games'])->toBe(1)
        ->and($game->fresh()->getAttributes())->toBe($before);
    $sync->syncStoredPlays(2026, true, $game->id);
    $roles = $game->fresh()->quarterbackRoles()['home'];
    expect($roles['starting']['qb_name'])->toBe('Opening QB')
        ->and($roles['finishing']['qb_name'])->toBe('Closing QB')
        ->and($roles['starting_status'])->toBe('observed_opening_qb_action')
        ->and($roles['prior_listed_starter']['evidence']['provider'])->toBe('schedule')
        ->and($game->fresh()->home_qb_name)->toBe('Opening QB')
        ->and($sync->syncStoredPlays(2026, true, $game->id)['changed_games'])->toBe(0);
});

it('quarantines an unproved starter conflict instead of promoting the first passer', function () {
    $game = qbPlayRoleFixture();
    DB::table('nflverse_pbp_plays')->where('nfl_game_id', $game->id)->where('possession_team_id', $game->home_team_id)
        ->update(['passer_player_id' => '00-0000002']);
    DB::table('nflverse_pbp_plays')->where('nfl_game_id', $game->id)->where('play_id', '1')
        ->update(['play_type' => 'run', 'passer_player_id' => null, 'rusher_player_id' => 'running-back']);
    $sync = app(NflGameQuarterbackIdentitySync::class);
    $sync->syncStoredPlays(2026, true, $game->id);
    $game->refresh();
    expect($game->home_qb_id)->toBeNull()->and($game->home_qb_name)->toBeNull()
        ->and($game->quarterback_identity_evidence['home']['status'])->toBe('unresolved_conflicting_sources')
        ->and($game->quarterback_identity_evidence['home']['qb_name'])->toBeNull()
        ->and($game->quarterbackRoles()['home']['starting'])->toBeNull()
        ->and($game->quarterbackRoles()['home']['first_observed']['qb_name'])->toBe('Closing QB')
        ->and($game->quarterbackRoles()['home']['prior_listed_starter']['qb_name'])->toBe('Opening QB')
        ->and($sync->syncStoredPlays(2026, true, $game->id)['changed_games'])->toBe(0);
});

it('corrects a listed starter only when the opening snap identifies a roster QB', function () {
    $game = qbPlayRoleFixture();
    $game->update(['home_qb_id' => '00-0000002', 'home_qb_name' => 'Closing QB']);
    app(NflGameQuarterbackIdentitySync::class)->syncStoredPlays(2026, true, $game->id);
    expect($game->fresh()->home_qb_name)->toBe('Opening QB')
        ->and($game->fresh()->quarterback_identity_evidence['home']['qb_name'])->toBe('Opening QB')
        ->and($game->fresh()->quarterbackRoles()['home']['prior_listed_starter']['qb_name'])->toBe('Closing QB')
        ->and(app(NflGameQuarterbackIdentitySync::class)->syncStoredPlays(2026, true, $game->id)['changed_games'])->toBe(0);
});

it('does not call a late running back or trick passer the finishing quarterback', function () {
    $game = qbPlayRoleFixture();
    DB::table('nflverse_pbp_plays')->where('nfl_game_id', $game->id)->where('play_id', '59')
        ->update(['play_type' => 'run', 'rusher_player_id' => 'non-qb', 'passer_player_id' => null]);
    app(NflGameQuarterbackIdentitySync::class)->syncStoredPlays(2026, true, $game->id);
    $roles = $game->fresh()->quarterbackRoles()['home'];
    expect($roles['finishing'])->toBeNull()->and($roles['finishing_status'])->toBe('unresolved')
        ->and($roles['last_observed']['qb_name'])->toBe('Opening QB');
});

it('refuses incomplete or mismatched play evidence without changing the game', function (string $case) {
    $game = qbPlayRoleFixture();
    if ($case === 'terminal-score') {
        DB::table('nfl_plays')->where('game_id', $game->id)->update(['home_score' => 99]);
    } else {
        $updates = match ($case) {
            'season' => ['season' => 2027], 'team' => ['home_team' => 'KC'],
            'incomplete' => ['game_seconds_remaining' => 600], 'duplicate-order' => ['play_id' => '1'],
        };
        DB::table('nflverse_pbp_plays')->where('nfl_game_id', $game->id)->update($updates);
    }
    $before = $game->fresh()->getAttributes();
    $r = app(NflGameQuarterbackIdentitySync::class)->syncStoredPlays(2026, true, $game->id);
    expect($r['unresolved_games'])->toBe(1)->and($r['changed_games'])->toBe(0)
        ->and($game->fresh()->getAttributes())->toBe($before);
})->with(['terminal-score', 'season', 'team', 'incomplete', 'duplicate-order']);

it('audits stored roles without requesting a provider', function () {
    $game = qbPlayRoleFixture();
    Http::preventStrayRequests();
    $this->artisan('nfl:sync-game-quarterbacks', ['--season' => 2026, '--stored-plays' => true, '--game' => $game->id])->assertSuccessful();
    expect($game->fresh()->quarterback_identity_evidence)->not->toHaveKey('play_observations');
    Http::assertNothingSent();
});

it('delivers the same observed QB roles through NFL legacy and API model and summary resources', function () {
    $game = qbPlayRoleFixture();
    app(NflGameQuarterbackIdentitySync::class)->syncStoredPlays(2026, true, $game->id);
    $game->refresh()->load(['homeTeam', 'awayTeam']);
    $context = app(SportContextResolver::class)->resolve('nfl');
    $request = Request::create('/');
    $legacy = (new GameResource($game))->resolve($request);
    $api = (new SportGameResource($game, $context))->resolve($request);
    $summary = app(GameSummaryMapper::class)->fromModel($context, $game);
    $mapped = (new SportGameResource($summary, $context))->resolve($request);
    expect($legacy['quarterback_roles'])->toBe($api['quarterback_roles'])
        ->and($mapped['quarterback_roles'])->toBe($api['quarterback_roles'])
        ->and($api['quarterback_roles']['home']['finishing']['qb_name'])->toBe('Closing QB');
});

it('prevents schedule and starter CSV refreshes from repopulating a quarantined QB', function () {
    $game = qbPlayRoleFixture();
    DB::table('nflverse_pbp_plays')->where('nfl_game_id', $game->id)->where('possession_team_id', $game->home_team_id)
        ->update(['passer_player_id' => '00-0000002']);
    DB::table('nflverse_pbp_plays')->where('nfl_game_id', $game->id)->where('play_id', '1')
        ->update(['play_type' => 'run', 'passer_player_id' => null, 'rusher_player_id' => 'running-back']);
    $sync = app(NflGameQuarterbackIdentitySync::class);
    $sync->syncStoredPlays(2026, true, $game->id);
    $evidence = $game->fresh()->quarterback_identity_evidence;
    $csv = "game_id,espn,season,game_type,week,gameday,gametime,home_team,away_team,home_score,away_score,home_qb_id,home_qb_name,away_qb_id,away_qb_name\n2026_09_ARI_SEA,{$game->espn_event_id},2026,REG,9,2026-11-08,13:00,SEA,ARI,20,10,00-0000001,Opening QB,00-0000003,Away QB\n";
    expect($sync->sync($csv, 2026, true)['changed_games'])->toBe(0);
    $path = tempnam(sys_get_temp_dir(), 'qb-protected-refresh-');
    file_put_contents($path, $csv);
    try {
        $this->artisan('nfl:import-nflverse-schedules', ['file' => $path])->assertSuccessful();
        expect($game->fresh()->home_qb_name)->toBeNull()
            ->and($game->fresh()->quarterback_identity_evidence)->toBe($evidence);
    } finally {
        unlink($path);
    }
});

it('refreshes observed QB roles after the existing daily play import passes coverage', function () {
    $this->travelTo('2026-11-20 12:00:00');
    $game = qbPlayRoleFixture();
    Storage::fake('provider-local');
    config(['provider-data.storage.disk' => 'provider-local']);
    $plays = DB::table('nflverse_pbp_plays')->where('nfl_game_id', $game->id)->get();
    $columns = ['game_id', 'play_id', 'season', 'week', 'season_type', 'home_team', 'away_team', 'posteam', 'defteam',
        'play_type', 'epa', 'yards_gained', 'qtr', 'down', 'game_seconds_remaining', 'passer_player_id', 'rusher_player_id'];
    $stream = fopen('php://temp', 'r+');
    fputcsv($stream, $columns, escape: '');
    foreach ($plays as $p) {
        $home = (int) $p->possession_team_id === (int) $game->home_team_id;
        fputcsv($stream, [$p->nflverse_game_id, $p->play_id === '61' ? '63' : $p->play_id,
            2026, 9, 'REG', 'SEA', 'ARI', $p->possession_team_id ? ($home ? 'SEA' : 'ARI') : '',
            $p->possession_team_id ? ($home ? 'ARI' : 'SEA') : '', $p->play_type, 0.1, 4,
            $p->quarter, $p->down, $p->game_seconds_remaining, $p->passer_player_id, $p->rusher_player_id], escape: '');
    }
    fputcsv($stream, [$game->nflverse_game_id, 61, 2026, 9, 'REG', 'SEA', 'ARI', 'SEA', 'ARI', 'pass', 0.1, 4, 4, 1, 5, '00-0000002', ''], escape: '');
    rewind($stream);
    $csv = stream_get_contents($stream);
    fclose($stream);
    DB::table('nflverse_pbp_plays')->where('nfl_game_id', $game->id)->delete();
    Http::fake(['*' => Http::response(gzencode($csv))]);
    $this->artisan('nfl:sync-nflverse-pbp', ['--season' => 2026])
        ->expectsOutputToContain('Postgame QB roles: 1 updated, 0 source-held games.')->assertSuccessful();
    expect($game->fresh()->quarterbackRoles()['home']['starting']['qb_name'])->toBe('Opening QB')
        ->and($game->fresh()->quarterbackRoles()['home']['finishing']['qb_name'])->toBe('Closing QB');
});
