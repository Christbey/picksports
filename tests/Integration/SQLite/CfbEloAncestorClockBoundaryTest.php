<?php

use App\Actions\CFB\CalculateElo;
use App\Exceptions\EloAdmissionRefused;
use App\Models\CFB\Game;
use App\Models\CFB\Team;
use App\Models\CFB\TeamSeasonAffiliation;
use App\Services\CFB\Elo\EloRebuildService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\StandaloneEloTestCase;
use Tests\Support\ObservedCfbGameFixture;

uses(StandaloneEloTestCase::class);

beforeEach(function (): void {
    Http::preventStrayRequests();
    Queue::fake();
});

function ancestor139Teams(): array
{
    $teams = Team::factory()->count(4)->create(['elo_rating' => 1500])->all();
    foreach ($teams as $team) {
        TeamSeasonAffiliation::create(['team_id' => $team->id, 'season' => 2026,
            'subdivision' => 'FBS', 'conference' => 'Test', 'source' => 'synthetic_qualification']);
    }

    return $teams;
}

function ancestor139Game(Team $home, Team $away, string $day, ?string $clock): Game
{
    $game = Game::factory()->create(['home_team_id' => $home->id, 'away_team_id' => $away->id,
        'season' => 2026, 'week' => 1, 'season_type' => 'regular', 'game_date' => $day, 'game_time' => $clock ?? '12:00:00',
        'home_score' => 0, 'away_score' => 3, 'neutral_site' => false, 'status' => $clock === null ? 'STATUS_FINAL' : 'STATUS_SCHEDULED']);

    if ($clock !== null) {
        $game = ObservedCfbGameFixture::observe($game, $day.'T'.$clock.'Z');
        $game->update(['status' => 'STATUS_FINAL']);
    }

    return $game;
}

function ancestor139Rows(): array
{
    $rows = [];
    foreach (['cfb_teams', 'cfb_elo_ratings', 'cfb_elo_season_initializations', 'cfb_elo_rebuilds'] as $table) {
        $rows[$table] = DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    }

    return $rows;
}

it('refuses corrected opponent ancestry before either descendant extension or replay', function (bool $replay): void {
    [$a, $b, $c, $d] = ancestor139Teams();
    $bc = ancestor139Game($b, $c, '2026-09-01', '12:00:00');
    $ab = ancestor139Game($a, $b, '2026-09-08', '12:00:00');
    $next = ancestor139Game($a, $d, '2026-09-15', '12:00:00');
    $calculator = new CalculateElo;
    $calculator->execute($bc);
    $calculator->execute($ab);
    $bc->update(['home_score' => 21]);
    $before = ancestor139Rows();
    expect(fn () => $calculator->execute($replay ? $ab : $next))->toThrow(EloAdmissionRefused::class, 'cfb_incomplete_or_corrected_ancestor_source_requires_reviewed_rebuild');
    expect(ancestor139Rows())->toBe($before);
})->with([false, true]);

it('refuses unknown clock and equal-clock participant order without inventing midnight or ID ordering', function (bool $equal): void {
    [$a, $b] = ancestor139Teams();
    $calculator = new CalculateElo;
    if ($equal) {
        $calculator->execute(ancestor139Game($a, $b, '2026-09-01', '12:00:00'));
    }
    $game = ancestor139Game($a, $b, '2026-09-01', $equal ? '12:00:00' : null);
    $before = ancestor139Rows();
    expect(fn () => $calculator->execute($game))->toThrow(RuntimeException::class, $equal ? 'Out-of-order CFB' : 'cfb_lineage_clock_requires_review');
    expect(ancestor139Rows())->toBe($before);
})->with([false, true]);

it('retains valid versioned same-day continuation and unchanged receipt replay', function (): void {
    [$a, $b] = ancestor139Teams();
    $calculator = new CalculateElo;
    $calculator->execute(ancestor139Game($a, $b, '2026-09-01', '12:00:00'));
    $next = ancestor139Game($a, $b, '2026-09-01', '18:00:00');
    expect($calculator->execute($next)['skipped'])->toBeFalse();
    $before = ancestor139Rows();
    expect($calculator->execute($next)['skipped'])->toBeTrue();
    expect(ancestor139Rows())->toBe($before);
});

it('does not create a reconstruction candidate from unknown or equal-clock order', function (bool $equal): void {
    [$a, $b] = ancestor139Teams();
    ancestor139Game($a, $b, '2026-09-01', $equal ? '12:00:00' : null);
    if ($equal) {
        ancestor139Game($a, $b, '2026-09-01', '12:00:00');
    }
    $before = ancestor139Rows();
    expect(fn () => app(EloRebuildService::class)->build())->toThrow($equal ? RuntimeException::class : EloAdmissionRefused::class,
        $equal ? 'CFB rebuild requires known strictly ordered participant clocks' : 'cfb_lineage_clock_requires_review');
    expect(ancestor139Rows())->toBe($before);
})->with([false, true]);

it('refuses a preexisting Game-first transaction before acquiring the CFB gate or any lineage lock', function (): void {
    [$a, $b] = ancestor139Teams();
    $game = ancestor139Game($a, $b, '2026-09-01', '12:00:00');
    $before = ancestor139Rows();
    DB::beginTransaction();
    try {
        Game::whereKey($game->id)->lockForUpdate()->firstOrFail();
        expect(fn () => (new CalculateElo)->execute($game))->toThrow(EloAdmissionRefused::class, 'cfb_release_context_requires_fresh_original_store');
        expect(ancestor139Rows())->toBe($before);
    } finally {
        DB::rollBack();
    }
});
