<?php

use App\Actions\MLB\CalculateElo;
use App\Exceptions\EloAdmissionRefused;
use App\Models\MLB\EloRating;
use App\Models\MLB\Game;
use App\Models\MLB\PitcherEloRating;
use App\Models\MLB\Player;
use App\Models\MLB\PlayerStat;
use App\Models\MLB\Team;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\StandaloneEloTestCase;
use Tests\Support\ObservedMlbGameFixture;

uses(StandaloneEloTestCase::class);

function mlbFirstCompatibilityGame(): Game
{
    config(['elo_integrity.enabled' => false]);
    Http::preventStrayRequests();
    $teams = Team::factory()->count(2)->create(['elo_rating' => 1500]);
    $game = Game::factory()->create(['home_team_id' => $teams[0]->id, 'away_team_id' => $teams[1]->id,
        'season' => 2026, 'season_type' => config('mlb.season.types.regular'), 'week' => 12,
        'status' => 'STATUS_SCHEDULED', 'home_score' => 0, 'away_score' => 3,
        'game_date' => '2026-06-15', 'game_time' => '18:00:00']);
    $game = ObservedMlbGameFixture::observe($game, CarbonImmutable::parse('2026-06-15T18:00:00Z'));
    $game->update(['status' => 'STATUS_FINAL']);

    return $game->fresh();
}

function mlbFirstCompatibilityState(): array
{
    $out = [];
    foreach ([new Game, new PlayerStat, new Team, new Player, new EloRating, new PitcherEloRating] as $model) {
        $out[$model->getTable()] = DB::table($model->getTable())->orderBy('id')->limit(101)->get()->map(fn ($row) => (array) $row)->all();
        if (count($out[$model->getTable()]) > 100) {
            throw new RuntimeException('Synthetic compatibility state bound exceeded.');
        }
    }

    return $out;
}

it('preserves initial MLB team-only writes without a complete selected pitcher pair', function (bool $oneSide): void {
    $game = mlbFirstCompatibilityGame();
    $pitcher = Player::factory()->pitcher()->create(['team_id' => $game->home_team_id, 'elo_rating' => 1500]);
    if ($oneSide) {
        PlayerStat::factory()->pitching()->create(['game_id' => $game->id, 'team_id' => $game->home_team_id,
            'player_id' => $pitcher->id, 'innings_pitched' => 6.0]);
    }
    $result = (new CalculateElo)->execute($game);
    expect($result['skipped'])->toBeFalse()->and($result['home_team_change'])->toBeLessThan(0)
        ->and($result['home_pitcher_change'])->toBe(0)->and($result['away_pitcher_change'])->toBe(0)
        ->and(EloRating::count())->toBe(2)->and(PitcherEloRating::count())->toBe(0)
        ->and((float) $pitcher->fresh()->elo_rating)->toBe(1500.0)
        ->and(DB::connection()->transactionLevel())->toBe(0)->and(DB::connection()->getPdo()->inTransaction())->toBeFalse();
})->with(['no pitching rows' => false, 'only home selected pitcher' => true]);

it('keeps persisted nonfinal and missing-score MLB targets as no-write results', function (bool $nonfinal): void {
    $game = mlbFirstCompatibilityGame();
    $game->update($nonfinal ? ['status' => 'STATUS_SCHEDULED'] : ['away_score' => null]);
    $before = mlbFirstCompatibilityState();
    $result = (new CalculateElo)->execute($game->fresh());
    expect(mlbFirstCompatibilityState())->toBe($before)->and(EloRating::count())->toBe(0)
        ->and(PitcherEloRating::count())->toBe(0)->and($result['home_team_change'])->toBe(0)
        ->and($result['home_pitcher_change'])->toBe(0)->and(DB::connection()->transactionLevel())->toBe(0)
        ->and(DB::connection()->getPdo()->inTransaction())->toBeFalse();
})->with(['persisted scheduled target' => true, 'persisted final missing score' => false]);

it('does not promote an unadmitted MLB no-write target through a retrieved callback', function (): void {
    $game = mlbFirstCompatibilityGame();
    $game->update(['status' => 'STATUS_SCHEDULED']);
    $before = mlbFirstCompatibilityState();
    $dispatcher = Game::getEventDispatcher();
    Game::setEventDispatcher(clone $dispatcher);
    $hits = 0;
    Game::retrieved(function (Game $retrieved) use ($game, &$hits): void {
        if ($retrieved->id === $game->id) {
            $hits++;
            $retrieved->forceFill(['status' => 'STATUS_FINAL']);
        }
    });
    $caught = null;
    try {
        try {
            (new CalculateElo)->execute($game);
        } catch (EloAdmissionRefused $error) {
            $caught = $error;
        }
    } finally {
        Game::setEventDispatcher($dispatcher);
    }
    expect($hits)->toBeGreaterThan(0)->and($caught)->toBeInstanceOf(EloAdmissionRefused::class)
        ->and(mlbFirstCompatibilityState())->toBe($before)->and(DB::connection()->transactionLevel())->toBe(0)
        ->and(DB::connection()->getPdo()->inTransaction())->toBeFalse();
});

it('retains the existing max-innings SQL selector when two same-side pitching rows tie', function (): void {
    $game = mlbFirstCompatibilityGame();
    $home = Player::factory()->pitcher()->count(2)->create(['team_id' => $game->home_team_id, 'elo_rating' => 1500]);
    $away = Player::factory()->pitcher()->create(['team_id' => $game->away_team_id, 'elo_rating' => 1500]);
    foreach ($home as $pitcher) {
        PlayerStat::factory()->pitching()->create(['game_id' => $game->id, 'team_id' => $game->home_team_id,
            'player_id' => $pitcher->id, 'innings_pitched' => 6.0]);
    }
    PlayerStat::factory()->pitching()->create(['game_id' => $game->id, 'team_id' => $game->away_team_id,
        'player_id' => $away->id, 'innings_pitched' => 5.0]);
    $selected = PlayerStat::where('game_id', $game->id)->where('team_id', $game->home_team_id)
        ->where('stat_type', 'pitching')->whereNotNull('innings_pitched')->orderByDesc('innings_pitched')->first(['id', 'player_id']);
    $result = (new CalculateElo)->execute($game);
    expect($result['skipped'])->toBeFalse()->and(PitcherEloRating::count())->toBe(2)
        ->and(PitcherEloRating::where('team_id', $game->home_team_id)->sole()->player_id)->toBe($selected->player_id)
        ->and(PitcherEloRating::where('player_id', $home->firstWhere('id', '!=', $selected->player_id)->id)->count())->toBe(0)
        ->and(DB::connection()->transactionLevel())->toBe(0)->and(DB::connection()->getPdo()->inTransaction())->toBeFalse();
});
