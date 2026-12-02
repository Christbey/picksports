<?php

use App\Actions\MLB\CalculateElo;
use App\Exceptions\EloAdmissionRefused;
use App\Models\MLB\EloRating;
use App\Models\MLB\Game;
use App\Models\MLB\PitcherEloRating;
use App\Models\MLB\Player;
use App\Models\MLB\PlayerStat;
use App\Models\MLB\Team;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\StandaloneEloTestCase;

uses(StandaloneEloTestCase::class);

require_once dirname(__DIR__, 2).'/Support/LegacyEloTrace.php';

beforeEach(function (): void {
    config(['elo_integrity.enabled' => false]);
    Http::preventStrayRequests();
});

function legacyMlbFixture(): array
{
    $home = Team::factory()->create(['elo_rating' => 1500]);
    $away = Team::factory()->create(['elo_rating' => 1500]);
    $homePitcher = Player::factory()->pitcher()->create(['team_id' => $home->id, 'elo_rating' => 1500]);
    $awayPitcher = Player::factory()->pitcher()->create(['team_id' => $away->id, 'elo_rating' => 1500]);
    $game = Game::factory()->withSyntheticWallStart('UTC')->create([
        'home_team_id' => $home->id, 'away_team_id' => $away->id,
        'home_score' => 0, 'away_score' => 3, 'status' => 'STATUS_FINAL',
        'season' => 2026, 'season_type' => 2, 'game_date' => '2026-06-15', 'game_time' => '18:00:00',
    ]);
    PlayerStat::factory()->pitching()->create(['game_id' => $game->id, 'team_id' => $home->id, 'player_id' => $homePitcher->id, 'innings_pitched' => 6.0]);
    PlayerStat::factory()->pitching()->create(['game_id' => $game->id, 'team_id' => $away->id, 'player_id' => $awayPitcher->id, 'innings_pitched' => 5.0]);

    return [$home, $away, $homePitcher, $awayPitcher, $game];
}

function legacyMlbRows(): array
{
    $rows = [];
    foreach ([new Team, new Player, new PlayerStat, new EloRating, new PitcherEloRating] as $model) {
        $rows[$model->getTable()] = DB::table($model->getTable())->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    }

    return $rows;
}

it('rolls back MLB teams pitchers histories and source rows after the second pitcher history fails', function (): void {
    [$home, $away, $homePitcher, $awayPitcher, $game] = legacyMlbFixture();
    $before = legacyMlbRows();
    $event = 'eloquent.creating: '.PitcherEloRating::class;
    $originalDispatcher = Model::getEventDispatcher();
    $ownedDispatcher = clone $originalDispatcher;
    Model::setEventDispatcher($ownedDispatcher);
    $ownedDispatcher->listen($event, function ($history) use ($awayPitcher): void {
        if ((int) $history->player_id === (int) $awayPitcher->id) {
            throw new RuntimeException('Owned second-pitcher history failure');
        }
    });
    $caught = null;
    try {
        (new CalculateElo)->execute($game);
    } catch (RuntimeException $exception) {
        $caught = $exception;
    } finally {
        Model::setEventDispatcher($originalDispatcher);
    }
    legacyEloTrace('MLB-pitcher-history-failure', ['before' => $before, 'after' => legacyMlbRows(), 'error' => $caught?->getMessage()]);
    expect($caught?->getMessage())->toBe('Owned second-pitcher history failure');
    expect(legacyMlbRows())->toBe($before);
});

it('refuses MLB one-sided team history without silently skipping missing pitchers', function (): void {
    [$home, $away, $homePitcher, $awayPitcher, $game] = legacyMlbFixture();
    EloRating::create(['team_id' => $home->id, 'game_id' => $game->id, 'season' => 2026,
        'date' => $game->game_date, 'elo_rating' => 1490, 'elo_change' => -10]);
    $before = legacyMlbRows();
    $caught = null;
    try {
        (new CalculateElo)->execute($game);
    } catch (RuntimeException $exception) {
        $caught = $exception;
    }
    legacyEloTrace('MLB-partial-history', ['before' => $before, 'after' => legacyMlbRows(), 'error' => $caught?->getMessage()]);
    expect($caught)->toBeInstanceOf(RuntimeException::class);
    expect(legacyMlbRows())->toBe($before);
});

it('retains a legitimate zero-score MLB team and pitcher result then requires cutover before reuse', function (): void {
    [$home, $away, $homePitcher, $awayPitcher, $game] = legacyMlbFixture();
    $action = new CalculateElo;
    $result = $action->execute($game);
    legacyEloTrace('MLB-valid-zero', ['result' => $result, 'after' => legacyMlbRows()]);
    expect($result['home_team_change'])->toBeLessThan(0);
    expect($result['away_team_change'])->toBeGreaterThan(0);
    expect($result['home_pitcher_change'])->toBeLessThan(0);
    expect($result['away_pitcher_change'])->toBeGreaterThan(0);
    expect(EloRating::query()->where('game_id', $game->id)->count())->toBe(2);
    expect(PitcherEloRating::query()->where('game_id', $game->id)->count())->toBe(2);
    $once = legacyMlbRows();
    $replay = null;
    $refusal = null;
    try {
        $replay = $action->execute($game);
    } catch (EloAdmissionRefused $exception) {
        $refusal = $exception;
    }
    legacyEloTrace('MLB-complete-replay', ['before' => $once, 'result' => $replay,
        'refusal' => $refusal?->context(), 'after' => legacyMlbRows()]);
    expect($refusal)->toBeInstanceOf(EloAdmissionRefused::class)
        ->and($refusal?->reason)->toBe('legacy_unreceipted_history_requires_cutover')
        ->and($replay)->toBeNull()->and($game->getConnection()->transactionLevel())->toBe(0)
        ->and($game->getConnection()->getPdo()->inTransaction())->toBeFalse();
    expect(legacyMlbRows())->toBe($once);
});

it('rolls back an imperative MLB offseason application if a pitcher projection fails', function (): void {
    [$home, $away, $homePitcher, $awayPitcher, $game] = legacyMlbFixture();
    $home->update(['elo_rating' => 1700]);
    $away->update(['elo_rating' => 1300]);
    $homePitcher->update(['elo_rating' => 1800]);
    $awayPitcher->update(['elo_rating' => 1200]);
    $before = legacyMlbRows();
    $event = 'eloquent.updating: '.Player::class;
    $originalDispatcher = Model::getEventDispatcher();
    $ownedDispatcher = clone $originalDispatcher;
    Model::setEventDispatcher($ownedDispatcher);
    $ownedDispatcher->listen($event, function ($player) use ($awayPitcher): void {
        if ((int) $player->id === (int) $awayPitcher->id && $player->isDirty('elo_rating')) {
            throw new RuntimeException('Owned offseason pitcher write failure');
        }
    });
    $caught = null;
    try {
        $this->artisan('mlb:apply-offseason-regression', ['--team-factor' => '0.33', '--pitcher-factor' => '0.40'])->run();
    } catch (RuntimeException $exception) {
        $caught = $exception;
    } finally {
        Model::setEventDispatcher($originalDispatcher);
    }
    legacyEloTrace('MLB-offseason-failure', ['before' => $before, 'after' => legacyMlbRows(), 'error' => $caught?->getMessage()]);
    expect($caught?->getMessage())->toBe('Owned offseason pitcher write failure');
    expect(legacyMlbRows())->toBe($before);
});
