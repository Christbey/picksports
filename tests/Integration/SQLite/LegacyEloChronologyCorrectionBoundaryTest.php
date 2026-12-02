<?php

use App\Actions\NFL\CalculateElo;
use App\Exceptions\EloAdmissionRefused;
use App\Models\NFL\EloRating;
use App\Models\NFL\Game;
use App\Models\NFL\Team;
use App\Services\Sports\SportsPipelineRegistry;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\StandaloneEloTestCase;

uses(StandaloneEloTestCase::class);

beforeEach(function (): void {
    config(['elo_integrity.enabled' => false]);
    Http::preventStrayRequests();
});

function chronology139Game(Team $home, Team $away, ?string $time): Game
{
    return Game::factory()->create(['home_team_id' => $home->id, 'away_team_id' => $away->id,
        'season' => 2026, 'season_type' => 2, 'game_date' => '2026-09-13', 'game_time' => $time,
        'neutral_site' => false, 'status' => 'STATUS_FINAL', 'home_score' => 0, 'away_score' => 3]);
}

function chronology139Rows(): array
{
    $rows = [];
    foreach (['nfl_teams', 'nfl_games', 'nfl_elo_ratings'] as $table) {
        $rows[$table] = DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    }

    return $rows;
}

it('refuses an earlier same-day result after a later result has affected a participant', function (): void {
    $home = Team::factory()->create(['elo_rating' => 1500]);
    $away = Team::factory()->create(['elo_rating' => 1500]);
    $earlier = chronology139Game($home, $away, '12:00:00');
    $earlier->update(['status' => 'STATUS_SCHEDULED']);
    $later = chronology139Game($home, $away, '18:00:00');
    $action = new CalculateElo;
    $action->execute($later);
    $earlier->update(['status' => 'STATUS_FINAL']);
    $before = chronology139Rows();
    $refused = false;
    try {
        $action->execute($earlier);
    } catch (EloAdmissionRefused) {
        $refused = true;
    }
    expect($refused)->toBeTrue();
    expect(chronology139Rows())->toBe($before);
});

it('refuses unknown current ordering when a participant already has same-day history', function (): void {
    $home = Team::factory()->create(['elo_rating' => 1500]);
    $away = Team::factory()->create(['elo_rating' => 1500]);
    $prior = chronology139Game($home, $away, '12:00:00');
    $unknown = chronology139Game($home, $away, null);
    $unknown->update(['status' => 'STATUS_SCHEDULED']);
    $action = new CalculateElo;
    $action->execute($prior);
    $unknown->update(['status' => 'STATUS_FINAL']);
    $before = chronology139Rows();
    $refused = false;
    try {
        $action->execute($unknown);
    } catch (EloAdmissionRefused) {
        $refused = true;
    }
    expect($refused)->toBeTrue();
    expect(chronology139Rows())->toBe($before);
});

it('refuses a corrected result instead of silently treating its complete pair as source-valid replay', function (): void {
    $home = Team::factory()->create(['elo_rating' => 1500]);
    $away = Team::factory()->create(['elo_rating' => 1500]);
    $game = chronology139Game($home, $away, '12:00:00');
    $action = new CalculateElo;
    $action->execute($game);
    $game->update(['home_score' => 7, 'away_score' => 0]);
    $before = chronology139Rows();
    $refused = false;
    try {
        $action->execute($game);
    } catch (EloAdmissionRefused) {
        $refused = true;
    }
    expect($refused)->toBeTrue();
    expect(chronology139Rows())->toBe($before);
});

it('preserves a no-write preview but refuses unreceipted complete-pair mutation admission', function (): void {
    $home = Team::factory()->create(['elo_rating' => 1500]);
    $away = Team::factory()->create(['elo_rating' => 1500]);
    $game = chronology139Game($home, $away, '12:00:00');
    $action = new CalculateElo;
    $action->execute($game);
    $before = chronology139Rows();
    $preview = $action->previewChanges($game, 1500, 1500);
    expect($preview['home_change'])->toBeLessThan(0);
    expect(chronology139Rows())->toBe($before);
    expect(fn () => $action->execute($game))->toThrow(EloAdmissionRefused::class);
    expect(chronology139Rows())->toBe($before);
    expect(EloRating::where('game_id', $game->id)->count())->toBe(2);
});

it('refuses extending a rating whose immediately preceding result was corrected', function (): void {
    $home = Team::factory()->create(['elo_rating' => 1500]);
    $away = Team::factory()->create(['elo_rating' => 1500]);
    $prior = chronology139Game($home, $away, '12:00:00');
    $next = chronology139Game($home, $away, '18:00:00');
    $action = new CalculateElo;
    $action->execute($prior);
    $prior->update(['home_score' => 14, 'away_score' => 0]);
    $before = chronology139Rows();
    $refused = false;
    try {
        $action->execute($next);
    } catch (EloAdmissionRefused) {
        $refused = true;
    }
    expect($refused)->toBeTrue();
    expect(chronology139Rows())->toBe($before);
});

it('retains no-write later-game preview while requiring baseline cutover for unreceipted ancestry', function (): void {
    $home = Team::factory()->create(['elo_rating' => 1500]);
    $away = Team::factory()->create(['elo_rating' => 1500]);
    $prior = chronology139Game($home, $away, '12:00:00');
    $next = chronology139Game($home, $away, '18:00:00');
    $action = new CalculateElo;
    $action->execute($prior);
    $before = chronology139Rows();
    expect($action->previewChanges($next, 1500, 1500)['home_change'])->toBeLessThan(0);
    expect(chronology139Rows())->toBe($before);
    expect(fn () => $action->execute($next))->toThrow(EloAdmissionRefused::class);
    expect(chronology139Rows())->toBe($before);
    expect(EloRating::where('game_id', $next->id)->count())->toBe(0);
});

it('reports unreceipted legacy mutation attention as command failure instead of a successful skip', function (): void {
    $home = Team::factory()->create(['elo_rating' => 1500]);
    $away = Team::factory()->create(['elo_rating' => 1500]);
    $game = chronology139Game($home, $away, '12:00:00');
    (new CalculateElo)->execute($game);
    $before = chronology139Rows();
    $exit = Artisan::call('nfl:calculate-elo', ['--season' => 2026]);
    expect($exit)->not->toBe(0);
    expect(Artisan::output())->toContain('legacy_unreceipted_history_requires_cutover');
    expect(chronology139Rows())->toBe($before);
});

it('stops the real manual pipeline after Elo attention and does not run its next calculation', function (): void {
    $home = Team::factory()->create(['elo_rating' => 1500]);
    $away = Team::factory()->create(['elo_rating' => 1500]);
    (new CalculateElo)->execute(chronology139Game($home, $away, '12:00:00'));
    $nextCalls = 0;
    Artisan::command('source139:must-not-run', function () use (&$nextCalls): int {
        $nextCalls++;

        return 0;
    });
    $registry = test()->mock(SportsPipelineRegistry::class);
    $registry->shouldReceive('supportsSport')->with('nfl')->once()->andReturn(true);
    $registry->shouldReceive('supportsMode')->with('predict')->once()->andReturn(true);
    $registry->shouldReceive('context')->once()->andReturn([]);
    $registry->shouldReceive('pipelineSteps')->with('nfl', 'predict', [])->once()->andReturn([
        ['label' => 'Real Elo admission', 'command' => 'nfl:calculate-elo', 'arguments' => ['--season' => 2026]],
        ['label' => 'Dependent prediction', 'command' => 'source139:must-not-run', 'arguments' => []],
    ]);
    $before = chronology139Rows();
    expect(Artisan::call('sports:run-pipeline', ['sport' => 'nfl', '--mode' => 'predict']))->not->toBe(0);
    expect($nextCalls)->toBe(0);
    expect(chronology139Rows())->toBe($before);
});
