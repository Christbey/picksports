<?php

use App\Actions\MLB\CalculateElo;
use App\Exceptions\EloAdmissionRefused;
use App\Models\MLB\PitcherEloRating;
use App\Models\MLB\Player;
use App\Models\MLB\PlayerStat;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

require_once dirname(__DIR__, 2).'/Support/LegacyEloTrace.php';

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['elo_integrity.enabled' => false]);
    Http::preventStrayRequests();
});

dataset('cancelled legacy shared writes', [
    ['NFL', 'team'], ['NFL', 'history'], ['NBA', 'team'], ['NBA', 'history'],
    ['CBB', 'team'], ['CBB', 'history'], ['WCBB', 'team'], ['WCBB', 'history'],
    ['MLB', 'team'], ['MLB', 'history'],
]);

function cancelledLegacyFixture(string $sport): array
{
    $teamClass = 'App\\Models\\'.$sport.'\\Team';
    $gameClass = 'App\\Models\\'.$sport.'\\Game';
    $home = $teamClass::factory()->create(['elo_rating' => 1700]);
    $away = $teamClass::factory()->create(['elo_rating' => 1300]);
    $factory = $gameClass::factory();
    if ($sport === 'MLB') {
        $factory = $factory->withSyntheticWallStart('UTC');
    }
    $game = $factory->create(['home_team_id' => $home->id, 'away_team_id' => $away->id,
        'status' => 'STATUS_FINAL', 'home_score' => 0, 'away_score' => 3,
        'season' => 2026, 'season_type' => 2, 'game_date' => '2026-06-15', 'game_time' => '18:00:00']);

    return [$home, $away, $game];
}

function cancelledLegacyRows(string $sport): array
{
    $classes = ['App\\Models\\'.$sport.'\\Team', 'App\\Models\\'.$sport.'\\EloRating'];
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

function withCancelledLegacyWrite(string $event, Closure $filter, Closure $call): array
{
    $original = Model::getEventDispatcher();
    $owned = clone $original;
    $hits = 0;
    $owned->listen($event, function ($model) use ($filter, &$hits) {
        if ($filter($model)) {
            $hits++;

            return false;
        }

        return null;
    });
    Model::setEventDispatcher($owned);
    $result = null;
    $refusal = null;
    try {
        $result = $call();
    } catch (EloAdmissionRefused $exception) {
        $refusal = $exception->context();
    } finally {
        Model::setEventDispatcher($original);
    }

    return ['callback_hits' => $hits, 'result' => $result, 'refusal' => $refusal];
}

it('refuses and rolls back a cancelled legacy team or history write', function (string $sport, string $kind): void {
    [$home, $away, $game] = cancelledLegacyFixture($sport);
    $teamClass = 'App\\Models\\'.$sport.'\\Team';
    $historyClass = 'App\\Models\\'.$sport.'\\EloRating';
    $actionClass = 'App\\Actions\\'.$sport.'\\CalculateElo';
    $before = cancelledLegacyRows($sport);
    $event = $kind === 'team' ? 'eloquent.updating: '.$teamClass : 'eloquent.creating: '.$historyClass;
    $observation = withCancelledLegacyWrite($event,
        fn ($model): bool => $kind === 'team' ? (int) $model->id === (int) $away->id && $model->isDirty('elo_rating') : (int) $model->team_id === (int) $away->id,
        fn () => (new $actionClass)->execute($game));
    $after = cancelledLegacyRows($sport);
    legacyEloTrace('shared-cancel-'.$sport.'-'.$kind, ['before' => $before, 'after' => $after, 'observation' => $observation]);
    expect($observation['callback_hits'])->toBeGreaterThan(0);
    expect($observation['refusal'])->not->toBeNull();
    expect($after)->toBe($before);
})->with('cancelled legacy shared writes');

function cancelledMlbPitchers($home, $away, $game): array
{
    $homePitcher = Player::factory()->pitcher()->create(['team_id' => $home->id, 'elo_rating' => 1800]);
    $awayPitcher = Player::factory()->pitcher()->create(['team_id' => $away->id, 'elo_rating' => 1200]);
    foreach ([[$home, $homePitcher, 6], [$away, $awayPitcher, 5]] as [$team, $player, $innings]) {
        PlayerStat::factory()->pitching()->create(['game_id' => $game->id, 'team_id' => $team->id,
            'player_id' => $player->id, 'innings_pitched' => $innings]);
    }

    return [$homePitcher, $awayPitcher];
}

it('refuses and rolls back a cancelled MLB pitcher projection or history write', function (string $kind): void {
    [$home, $away, $game] = cancelledLegacyFixture('MLB');
    [$homePitcher, $awayPitcher] = cancelledMlbPitchers($home, $away, $game);
    $before = cancelledLegacyRows('MLB');
    $event = $kind === 'player' ? 'eloquent.updating: '.Player::class : 'eloquent.creating: '.PitcherEloRating::class;
    $observation = withCancelledLegacyWrite($event,
        fn ($model): bool => $kind === 'player' ? (int) $model->id === (int) $awayPitcher->id && $model->isDirty('elo_rating') : (int) $model->player_id === (int) $awayPitcher->id,
        fn () => (new CalculateElo)->execute($game));
    $after = cancelledLegacyRows('MLB');
    legacyEloTrace('MLB-cancel-'.$kind, ['before' => $before, 'after' => $after, 'observation' => $observation]);
    expect($observation['callback_hits'])->toBeGreaterThan(0);
    expect($observation['refusal'])->not->toBeNull();
    expect($after)->toBe($before);
})->with(['player', 'history']);

it('reports failure and rolls back a cancelled imperative MLB offseason write', function (): void {
    [$home, $away, $game] = cancelledLegacyFixture('MLB');
    [$homePitcher, $awayPitcher] = cancelledMlbPitchers($home, $away, $game);
    $before = cancelledLegacyRows('MLB');
    $observation = withCancelledLegacyWrite('eloquent.updating: '.Player::class,
        fn ($player): bool => (int) $player->id === (int) $awayPitcher->id && $player->isDirty('elo_rating'),
        fn () => Artisan::call('mlb:apply-offseason-regression', ['--team-factor' => '0.33', '--pitcher-factor' => '0.40']));
    $after = cancelledLegacyRows('MLB');
    legacyEloTrace('MLB-cancel-imperative', ['before' => $before, 'after' => $after, 'observation' => $observation]);
    expect($observation['callback_hits'])->toBeGreaterThan(0);
    expect($observation['refusal'] !== null || $observation['result'] !== 0)->toBeTrue();
    expect($after)->toBe($before);
});

it('reports failure and rolls back a cancelled legacy season rollover write', function (string $sport): void {
    $teamClass = 'App\\Models\\'.$sport.'\\Team';
    $historyClass = 'App\\Models\\'.$sport.'\\EloRating';
    $teamClass::factory()->create(['elo_rating' => 1700]);
    $last = $teamClass::factory()->create(['elo_rating' => 1300]);
    $before = cancelledLegacyRows($sport);
    $event = $sport === 'NFL' ? 'eloquent.creating: '.$historyClass : 'eloquent.updating: '.$teamClass;
    $observation = withCancelledLegacyWrite($event,
        fn ($model): bool => $sport === 'NFL' ? (int) $model->team_id === (int) $last->id : (int) $model->id === (int) $last->id && $model->isDirty('elo_rating'),
        fn () => Artisan::call(strtolower($sport).':calculate-elo', ['--season' => 2026, '--regress' => true]));
    $after = cancelledLegacyRows($sport);
    legacyEloTrace('rollover-cancel-'.$sport, ['before' => $before, 'after' => $after, 'observation' => $observation]);
    expect($observation['callback_hits'])->toBeGreaterThan(0);
    expect($observation['refusal'] !== null || $observation['result'] !== 0)->toBeTrue();
    expect($after)->toBe($before);
})->with(['CBB', 'NFL']);
