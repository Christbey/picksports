<?php

use App\Actions\NFL\CalculateElo;
use App\Exceptions\EloAdmissionRefused;
use App\Models\MLB\PitcherEloRating;
use App\Models\MLB\Player;
use App\Models\MLB\PlayerStat;
use App\Models\NFL\EloRating;
use App\Models\NFL\Game;
use App\Models\NFL\Team;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\StandaloneEloTestCase;

uses(StandaloneEloTestCase::class);

require_once dirname(__DIR__, 2).'/Support/LegacyEloTrace.php';

beforeEach(function (): void {
    config(['elo_integrity.enabled' => false]);
    Http::preventStrayRequests();
});

function legacySourceGame(string $sport, $home, $away, string $date, string $status = 'STATUS_FINAL')
{
    $gameClass = 'App\\Models\\'.$sport.'\\Game';
    $factory = $gameClass::factory();
    if ($sport === 'MLB') {
        $factory = $factory->withSyntheticWallStart('UTC');
    }

    return $factory->create(['home_team_id' => $home->id, 'away_team_id' => $away->id,
        'season' => 2026, 'season_type' => 2, 'game_date' => $date, 'game_time' => '18:00:00',
        'status' => $status, 'home_score' => 0, 'away_score' => 3]);
}

function legacySourceRows(string $sport): array
{
    $classes = ['App\\Models\\'.$sport.'\\Team', 'App\\Models\\'.$sport.'\\Game', 'App\\Models\\'.$sport.'\\EloRating'];
    if ($sport === 'MLB') {
        $classes = [...$classes, Player::class, PlayerStat::class, PitcherEloRating::class];
    }
    $rows = [];
    foreach ($classes as $class) {
        $table = (new $class)->getTable();
        $rows[$table] = DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    }

    return $rows;
}

it('refuses a newly final older calendar game without changing later legacy Elo', function (string $sport): void {
    $teamClass = 'App\\Models\\'.$sport.'\\Team';
    $home = $teamClass::factory()->create(['elo_rating' => 1500]);
    $away = $teamClass::factory()->create(['elo_rating' => 1500]);
    $older = legacySourceGame($sport, $home, $away, '2026-09-01', 'STATUS_SCHEDULED');
    legacySourceGame($sport, $home, $away, '2026-09-10');
    expect(Artisan::call(strtolower($sport).':calculate-elo', ['--season' => 2026]))->toBe(0);
    $older->update(['status' => 'STATUS_FINAL']);
    $before = legacySourceRows($sport);
    $exit = Artisan::call(strtolower($sport).':calculate-elo', ['--season' => 2026]);
    $after = legacySourceRows($sport);
    legacyEloTrace('older-calendar-'.$sport, ['before' => $before, 'after' => $after, 'exit' => $exit]);
    expect($exit)->not->toBe(0);
    expect($after)->toBe($before);
})->with(['NFL', 'NBA', 'CBB', 'WCBB', 'MLB', 'WNBA']);

it('retains unpersisted no-write nonfinal and missing-score behavior', function (string $sport, bool $missingScore): void {
    $gameClass = 'App\\Models\\'.$sport.'\\Game';
    $actionClass = 'App\\Actions\\'.$sport.'\\CalculateElo';
    $game = $gameClass::factory()->make(['status' => $missingScore ? 'STATUS_FINAL' : 'STATUS_SCHEDULED',
        'home_score' => $missingScore ? null : 0, 'away_score' => 3]);
    $before = legacySourceRows($sport);
    $result = (new $actionClass)->execute($game);
    legacyEloTrace('unsaved-no-write-'.$sport.'-'.(int) $missingScore, ['before' => $before, 'after' => legacySourceRows($sport), 'result' => $result]);
    expect($result['skipped'])->toBe($missingScore);
    expect(legacySourceRows($sport))->toBe($before);
})->with([['NFL', false], ['NFL', true], ['MLB', false], ['MLB', true]]);

it('reloads a persisted cached nonfinal game before admitting its current final result', function (): void {
    $home = Team::factory()->create(['elo_rating' => 1500]);
    $away = Team::factory()->create(['elo_rating' => 1500]);
    $game = legacySourceGame('NFL', $home, $away, '2026-09-01', 'STATUS_SCHEDULED');
    $game->load(['homeTeam', 'awayTeam']);
    $game->newQuery()->whereKey($game->id)->update(['status' => 'STATUS_FINAL']);
    $result = (new CalculateElo)->execute($game);
    legacyEloTrace('current-final-stale-object', ['result' => $result, 'after' => legacySourceRows('NFL')]);
    expect($result['home_change'])->toBeLessThan(0);
    expect(EloRating::where('game_id', $game->id)->count())->toBe(2);
});

it('rejects a wrong league model even when both databases tables have colliding identities', function (): void {
    $nflHome = Team::factory()->create(['id' => 900000001, 'elo_rating' => 1500]);
    $nflAway = Team::factory()->create(['id' => 900000002, 'elo_rating' => 1500]);
    $nfl = Game::factory()->create(['id' => 900000001, 'home_team_id' => $nflHome->id, 'away_team_id' => $nflAway->id,
        'season' => 2026, 'season_type' => 2, 'game_date' => '2026-09-01', 'game_time' => '18:00:00',
        'status' => 'STATUS_SCHEDULED', 'home_score' => 0, 'away_score' => 3]);
    $nbaHome = App\Models\NBA\Team::factory()->create(['id' => 900000001, 'elo_rating' => 1500]);
    $nbaAway = App\Models\NBA\Team::factory()->create(['id' => 900000002, 'elo_rating' => 1500]);
    $nba = App\Models\NBA\Game::factory()->create(['id' => 900000001, 'home_team_id' => $nbaHome->id, 'away_team_id' => $nbaAway->id,
        'season' => 2026, 'season_type' => 2, 'game_date' => '2026-09-01', 'game_time' => '18:00:00',
        'status' => 'STATUS_FINAL', 'home_score' => 0, 'away_score' => 3]);
    expect([$nfl->id, $nflHome->id, $nflAway->id])->toBe([$nba->id, $nbaHome->id, $nbaAway->id]);
    $before = ['NFL' => legacySourceRows('NFL'), 'NBA' => legacySourceRows('NBA')];
    $refusal = null;
    try {
        (new CalculateElo)->execute($nba);
    } catch (EloAdmissionRefused $exception) {
        $refusal = $exception->context();
    }
    $after = ['NFL' => legacySourceRows('NFL'), 'NBA' => legacySourceRows('NBA')];
    legacyEloTrace('wrong-league-collision', ['before' => $before, 'after' => $after, 'refusal' => $refusal]);
    expect($refusal)->not->toBeNull();
    expect($after)->toBe($before);
});

function legacySourcePitcherGame(): array
{
    $home = App\Models\MLB\Team::factory()->create(['elo_rating' => 1500]);
    $away = App\Models\MLB\Team::factory()->create(['elo_rating' => 1500]);
    $game = legacySourceGame('MLB', $home, $away, '2026-06-15');
    $players = [];
    foreach ([[$home, 6], [$away, 5]] as [$team, $innings]) {
        $pitcher = Player::factory()->pitcher()->create(['team_id' => $team->id, 'elo_rating' => 1500]);
        PlayerStat::factory()->pitching()->create(['game_id' => $game->id, 'team_id' => $team->id,
            'player_id' => $pitcher->id, 'innings_pitched' => $innings]);
        $players[] = $pitcher;
    }

    return [$game, $players];
}

it('refuses a stored partial pitcher pair instead of silently replaying a full team pair', function (): void {
    [$game, $players] = legacySourcePitcherGame();
    $action = new App\Actions\MLB\CalculateElo;
    $action->execute($game);
    PitcherEloRating::where('game_id', $game->id)->where('player_id', $players[1]->id)->delete();
    $before = legacySourceRows('MLB');
    $refusal = null;
    try {
        $action->execute($game);
    } catch (EloAdmissionRefused $exception) {
        $refusal = $exception->context();
    }
    $after = legacySourceRows('MLB');
    legacyEloTrace('MLB-partial-pitcher-pair', ['before' => $before, 'after' => $after, 'refusal' => $refusal]);
    expect($refusal)->not->toBeNull();
    expect($after)->toBe($before);
});

it('refuses forced unreceipted MLB reuse without changing the first pitcher starts', function (): void {
    [$game, $players] = legacySourcePitcherGame();
    $action = new App\Actions\MLB\CalculateElo;
    $action->execute($game);
    $first = PitcherEloRating::where('game_id', $game->id)->orderBy('player_id')->get()->map(fn ($row) => ['id' => $row->id, 'player_id' => $row->player_id, 'games_started' => $row->games_started])->all();
    $beforeForce = legacySourceRows('MLB');
    $result = null;
    $refusal = null;
    try {
        $result = $action->execute($game, skipIfExists: false);
    } catch (EloAdmissionRefused $exception) {
        $refusal = $exception;
    }
    $after = PitcherEloRating::where('game_id', $game->id)->orderBy('player_id')->get()->map(fn ($row) => ['id' => $row->id, 'player_id' => $row->player_id, 'games_started' => $row->games_started])->all();
    $wholeAfter = legacySourceRows('MLB');
    legacyEloTrace('MLB-force-start-count', ['first' => $first, 'after' => $after, 'result' => $result,
        'refusal' => $refusal?->context(), 'before' => $beforeForce, 'whole_rows' => $wholeAfter]);
    expect($refusal)->toBeInstanceOf(EloAdmissionRefused::class)
        ->and($refusal?->reason)->toBe('legacy_unreceipted_history_requires_cutover')
        ->and($result)->toBeNull()->and($game->getConnection()->transactionLevel())->toBe(0)
        ->and($game->getConnection()->getPdo()->inTransaction())->toBeFalse();
    expect($after)->toBe($first)->and($wholeAfter)->toBe($beforeForce);
});
