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

it('previews QB roles after daily play coverage without applying unreviewed label changes', function (bool $conflicting) {
    $this->travelTo('2026-11-20 12:00:00');
    $game = qbPlayRoleFixture();
    if ($conflicting) {
        $game->update(['home_qb_id' => '00-0000002', 'home_qb_name' => 'Closing QB']);
        DB::table('nflverse_pbp_plays')->where('nfl_game_id', $game->id)->where('play_id', '1')
            ->update(['play_type' => 'run', 'passer_player_id' => null, 'rusher_player_id' => 'non-qb']);
    }
    $qbFields = ['home_qb_id', 'home_qb_name', 'away_qb_id', 'away_qb_name', 'quarterback_identity_evidence'];
    $before = $game->fresh()->only($qbFields);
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
        ->expectsOutputToContain('Postgame QB role preview: 1 would update, 0 source-held games.')->assertSuccessful();
    expect($game->fresh()->only($qbFields))->toBe($before);
})->with(['matching listed starter' => false, 'unproved conflicting starter' => true]);

function reviewedStarterFixture(): array
{
    $game = qbPlayRoleFixture();
    DB::table('nflverse_pbp_plays')->where('nfl_game_id', $game->id)->where('possession_team_id', $game->home_team_id)
        ->update(['passer_player_id' => '00-0000002']);
    DB::table('nflverse_pbp_plays')->where('nfl_game_id', $game->id)->where('play_id', '1')
        ->update(['play_type' => 'run', 'passer_player_id' => null, 'rusher_player_id' => 'running-back']);
    $source = DB::table('nfl_research_sources')->insertGetId(['key' => 'starter-review-fixture', 'team' => 'SEA',
        'url' => 'https://www.seahawks.com/rss/news', 'kind' => 'rss']);
    $quote = 'Closing QB is in the starting lineup with Opening QB backing him up.';
    $document = DB::table('nfl_research_documents')->insertGetId(['source_id' => $source, 'team' => 'SEA',
        'url' => 'https://www.seahawks.com/news/week-9-inactives', 'url_hash' => hash('sha256', 'fixture-url'),
        'title' => 'Week 9 Inactives', 'body' => $quote, 'content_hash' => hash('sha256', $quote),
        'published_at' => '2026-11-08 12:00:00', 'observed_at' => '2026-11-08 12:10:00']);
    $review = ['game_id' => $game->id, 'espn_event_id' => $game->espn_event_id, 'season' => 2026,
        'qb_id' => '00-0000002', 'document_id' => $document, 'content_hash' => hash('sha256', $quote),
        'excerpt' => $quote, 'review_reference' => 'synthetic-explicit-lineup-review'];

    return [$game, $review];
}

it('resolves an opening-handoff conflict with an explicitly reviewed official starter document', function () {
    [$game, $review] = reviewedStarterFixture();
    $sync = app(NflGameQuarterbackIdentitySync::class);
    $before = $game->fresh()->getAttributes();
    $preview = $sync->syncStoredPlays(2026, false, $game->id, ['home' => $review]);
    expect($preview['games'][0]['roles']['home']['starting_status'])->toBe('reviewed_official_starter')
        ->and($game->fresh()->getAttributes())->toBe($before);
    $sync->syncStoredPlays(2026, true, $game->id, ['home' => $review]);
    $game->refresh();
    expect($game->home_qb_name)->toBe('Closing QB')
        ->and($game->quarterbackRoles()['home']['reviewed_starter'])->toBe($review)
        ->and($game->quarterbackRoles()['home']['prior_listed_starter']['qb_name'])->toBe('Opening QB')
        ->and($game->quarterback_identity_evidence['home']['provider'])->toBe('reviewed_official_document_and_nflverse_pbp')
        ->and($game->quarterback_identity_evidence['home']['pregame_observed'])->toBeFalse()
        ->and($sync->syncStoredPlays(2026, true, $game->id)['changed_games'])->toBe(0);
});

it('refuses mismatched reviewed source assertions without changing the game', function (string $case) {
    [$game, $review] = reviewedStarterFixture();
    match ($case) {
        'hash' => $review['content_hash'] = str_repeat('0', 64),
        'event' => $review['espn_event_id'] = 'another-event',
        'player' => $review['qb_id'] = '00-0000001',
        'quote' => $review['excerpt'] = 'A sentence not retained in the source.',
        'team' => DB::table('nfl_research_documents')->where('id', $review['document_id'])->update(['team' => 'ARI']),
        'host' => DB::table('nfl_research_documents')->where('id', $review['document_id'])->update(['url' => 'https://example.test/news']),
        'date' => DB::table('nfl_research_documents')->where('id', $review['document_id'])->update(['published_at' => '2027-11-08 12:00:00']),
    };
    $before = $game->fresh()->getAttributes();
    $result = app(NflGameQuarterbackIdentitySync::class)->syncStoredPlays(2026, true, $game->id, ['home' => $review]);
    expect($result['unresolved_games'])->toBe(1)
        ->and($result['games'][0]['reason'])->toBe('invalid_reviewed_starter_evidence')
        ->and($game->fresh()->getAttributes())->toBe($before);
})->with(['hash', 'event', 'player', 'quote', 'team', 'host', 'date']);

it('previews a reviewed starter file for one explicit game without HTTP or writes', function () {
    [$game, $review] = reviewedStarterFixture();
    Http::preventStrayRequests();
    $path = tempnam(sys_get_temp_dir(), 'qb-reviewed-starter-');
    file_put_contents($path, json_encode(['home' => $review], JSON_THROW_ON_ERROR));
    $before = $game->fresh()->getAttributes();
    try {
        $this->artisan('nfl:sync-game-quarterbacks', ['--season' => 2026, '--stored-plays' => true,
            '--game' => $game->id, '--starter-evidence' => $path])->assertSuccessful();
        expect($game->fresh()->getAttributes())->toBe($before);
        $this->artisan('nfl:sync-game-quarterbacks', ['--season' => 2026, '--stored-plays' => true,
            '--starter-evidence' => $path])->assertFailed();
        Http::assertNothingSent();
    } finally {
        unlink($path);
    }
});

it('keeps reviewed opening-drive corroboration distinct from an explicit lineup confirmation', function () {
    [$game, $review] = reviewedStarterFixture();
    $review['conclusion_level'] = 'corroborated_opening_drive';
    $review['excerpt'] = "Closing QB was intercepted on the team's first possession.";
    $review['content_hash'] = hash('sha256', $review['excerpt']);
    DB::table('nfl_research_documents')->where('id', $review['document_id'])
        ->update(['body' => $review['excerpt'], 'content_hash' => $review['content_hash']]);
    DB::table('nflverse_pbp_plays')->where('nfl_game_id', $game->id)->where('possession_team_id', $game->home_team_id)
        ->update(['fixed_drive' => 2]);
    DB::table('nflverse_pbp_plays')->where('nfl_game_id', $game->id)->whereIn('play_id', ['1', '3', '5'])
        ->update(['fixed_drive' => 1]);
    $sync = app(NflGameQuarterbackIdentitySync::class);
    $sync->syncStoredPlays(2026, true, $game->id, ['home' => $review]);
    expect($game->fresh()->home_qb_name)->toBe('Closing QB')
        ->and($game->fresh()->quarterbackRoles()['home']['starting_status'])->toBe('reviewed_corroborated_starter')
        ->and($sync->syncStoredPlays(2026, true, $game->id)['changed_games'])->toBe(0);
});

it('holds an opening-drive assertion if the drive is missing ambiguous or belongs to a later QB', function (string $case) {
    [$game, $review] = reviewedStarterFixture();
    $review['conclusion_level'] = 'corroborated_opening_drive';
    if ($case !== 'missing-drive') {
        DB::table('nflverse_pbp_plays')->where('nfl_game_id', $game->id)->where('possession_team_id', $game->home_team_id)
            ->update(['fixed_drive' => 1]);
    }
    if ($case === 'two-qbs') {
        DB::table('nflverse_pbp_plays')->where('nfl_game_id', $game->id)->where('play_id', '5')
            ->update(['passer_player_id' => '00-0000001']);
    }
    if ($case === 'later-drive') {
        DB::table('nflverse_pbp_plays')->where('nfl_game_id', $game->id)->where('play_id', '!=', '1')
            ->where('possession_team_id', $game->home_team_id)->update(['fixed_drive' => 2]);
    }
    $before = $game->fresh()->getAttributes();
    $result = app(NflGameQuarterbackIdentitySync::class)->syncStoredPlays(2026, true, $game->id, ['home' => $review]);
    expect($result['unresolved_games'])->toBe(1)
        ->and($result['games'][0]['reason'])->toBe('ambiguous_opening_drive_starter')
        ->and($game->fresh()->getAttributes())->toBe($before);
})->with(['missing-drive', 'two-qbs', 'later-drive']);

it('keeps an explicitly documented starter distinct from another QB taking an early short-yardage run', function () {
    [$game, $review] = reviewedStarterFixture();
    // Opening handoff, another roster QB's run, then the documented starter's first pass.
    DB::table('nflverse_pbp_plays')->where('nfl_game_id', $game->id)->where('possession_team_id', $game->home_team_id)
        ->update(['fixed_drive' => 1]);
    DB::table('nflverse_pbp_plays')->where('nfl_game_id', $game->id)->where('play_id', '3')
        ->update(['play_type' => 'run', 'passer_player_id' => null, 'rusher_player_id' => '00-0000001']);
    $game->update(['home_qb_id' => '00-0000002', 'home_qb_name' => 'Closing QB']);
    $sync = app(NflGameQuarterbackIdentitySync::class);
    $before = $game->fresh()->getAttributes();
    $preview = $sync->syncStoredPlays(2026, false, $game->id, ['home' => $review]);
    expect($preview['games'][0]['status'])->toBe('would_update')
        ->and($game->fresh()->getAttributes())->toBe($before);
    $sync->syncStoredPlays(2026, true, $game->id, ['home' => $review]);
    $roles = $game->fresh()->quarterbackRoles()['home'];
    expect($game->fresh()->home_qb_name)->toBe('Closing QB')
        ->and($roles['starting_status'])->toBe('reviewed_official_starter')
        ->and($roles['first_observed']['qb_name'])->toBe('Opening QB')
        ->and($roles['starting']['play_id'])->toBe('5')
        ->and($roles['starter_conflict'])->toBeFalse()
        ->and($roles['participants'])->toHaveCount(2)
        ->and($sync->syncStoredPlays(2026, true, $game->id)['changed_games'])->toBe(0);
});

it('holds a different-first-QB lineup review without compatible opening-drive participation', function (string $case) {
    [$game, $review] = reviewedStarterFixture();
    DB::table('nflverse_pbp_plays')->where('nfl_game_id', $game->id)->where('possession_team_id', $game->home_team_id)
        ->update(['fixed_drive' => $case === 'missing-drive' ? null : 1]);
    DB::table('nflverse_pbp_plays')->where('nfl_game_id', $game->id)->where('play_id', '3')
        ->update(['play_type' => 'run', 'passer_player_id' => null, 'rusher_player_id' => '00-0000001']);
    if ($case === 'later-drive') {
        DB::table('nflverse_pbp_plays')->where('nfl_game_id', $game->id)->where('possession_team_id', $game->home_team_id)
            ->whereNotIn('play_id', ['1', '3'])->update(['fixed_drive' => 2]);
    }
    if ($case === 'conflicting-opening-action') {
        DB::table('nflverse_pbp_plays')->where('nfl_game_id', $game->id)->where('play_id', '1')
            ->update(['play_type' => 'run', 'rusher_player_id' => '00-0000001']);
    }
    if ($case === 'corroboration-only') {
        $review['conclusion_level'] = 'corroborated_opening_drive';
    }
    $before = $game->fresh()->getAttributes();
    $result = app(NflGameQuarterbackIdentitySync::class)->syncStoredPlays(2026, true, $game->id, ['home' => $review]);
    expect($result['games'][0]['status'])->toBe('held')
        ->and($game->fresh()->getAttributes())->toBe($before);
})->with(['missing-drive', 'later-drive', 'conflicting-opening-action', 'corroboration-only']);

it('compares persisted role JSON independently of object key order while preserving types and list order', function (string $change, int $expectedChanges) {
    [$game, $review] = reviewedStarterFixture();
    DB::table('nflverse_pbp_plays')->where('nfl_game_id', $game->id)->where('possession_team_id', $game->home_team_id)
        ->update(['fixed_drive' => 1]);
    DB::table('nflverse_pbp_plays')->where('nfl_game_id', $game->id)->where('play_id', '3')
        ->update(['play_type' => 'run', 'passer_player_id' => null, 'rusher_player_id' => '00-0000001']);
    $sync = app(NflGameQuarterbackIdentitySync::class);
    $sync->syncStoredPlays(2026, true, $game->id, ['home' => $review]);
    $evidence = $game->fresh()->quarterback_identity_evidence;
    if ($change === 'object-order') {
        $reorder = function (array $value) use (&$reorder): array {
            foreach ($value as $key => $child) {
                if (is_array($child)) {
                    $value[$key] = $reorder($child);
                }
            }

            return array_is_list($value) ? $value : array_reverse($value, true);
        };
        $evidence = $reorder($evidence);
    } elseif ($change === 'scalar-type') {
        $evidence['play_observations']['home']['first_observed']['quarter'] = '1';
    } else {
        $evidence['play_observations']['home']['participants'] = array_reverse($evidence['play_observations']['home']['participants']);
    }
    DB::table('nfl_games')->where('id', $game->id)->update([
        'quarterback_identity_evidence' => json_encode($evidence, JSON_THROW_ON_ERROR),
    ]);
    $before = $game->fresh()->getAttributes();
    expect($sync->syncStoredPlays(2026, false, $game->id)['changed_games'])->toBe($expectedChanges)
        ->and($game->fresh()->getAttributes())->toBe($before)
        ->and($sync->syncStoredPlays(2026, true, $game->id)['changed_games'])->toBe($expectedChanges);
    if ($expectedChanges === 0) {
        expect($game->fresh()->getAttributes())->toBe($before);
    }
})->with(['object order' => ['object-order', 0], 'scalar type' => ['scalar-type', 1], 'participant sequence' => ['list-change', 1]]);
