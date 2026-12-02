<?php

use App\Actions\CFB\CalculateElo;
use App\Exceptions\EloAdmissionRefused;
use App\Models\CFB\Game;
use App\Models\CFB\Team;
use App\Models\CFB\TeamSeasonAffiliation;
use App\Services\CFB\Elo\CfbEloSourceFence;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\StandaloneEloTestCase;

uses(StandaloneEloTestCase::class);

beforeEach(function (): void {
    expect(DB::connection()->getDriverName())->toBe('mysql');
    $this->fencePeerName = 'cfb_fence_peer';
    config(['database.connections.'.$this->fencePeerName => config('database.connections.'.DB::getDefaultConnection())]);
    DB::purge($this->fencePeerName);
    $this->fencePeer = DB::connection($this->fencePeerName);
    expect($this->fencePeer->getPdo())->not->toBe(DB::connection()->getPdo());
    expect($this->fencePeer->getDatabaseName())->toBe(DB::connection()->getDatabaseName());
    $this->fencePeer->statement('SET SESSION innodb_lock_wait_timeout = 1');
    DB::statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
});

afterEach(function (): void {
    while (DB::connection()->transactionLevel() > 0) {
        DB::rollBack();
    }
    DB::statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    DB::purge($this->fencePeerName);
});

function cfbFenceExpectBlocked(Closure $operation): void
{
    $error = null;
    try {
        $operation();
    } catch (QueryException $caught) {
        $error = $caught;
    }
    expect($error)->toBeInstanceOf(QueryException::class);
    expect((int) ($error?->errorInfo[1] ?? 0))->toBe(1205);
}

it('refuses read committed without changing the configured session isolation', function (): void {
    DB::statement('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
    DB::beginTransaction();
    try {
        expect(fn () => app(CfbEloSourceFence::class)->lock(DB::connection()))
            ->toThrow(EloAdmissionRefused::class, 'cfb_source_fence_requires_repeatable_read');
        expect(DB::selectOne('SELECT @@transaction_isolation AS level')->level)->toBe('READ-COMMITTED');
    } finally {
        DB::rollBack();
    }
});

it('reads current source payload and affiliations after an earlier repeatable read snapshot', function (): void {
    [$home, $away] = Team::factory()->count(2)->create()->all();
    $affiliation = TeamSeasonAffiliation::create(['team_id' => $home->id, 'season' => 2026,
        'subdivision' => 'FBS', 'conference' => 'Synthetic', 'source' => 'synthetic_fence']);
    $game = Game::factory()->create(['home_team_id' => $home->id, 'away_team_id' => $away->id,
        'season' => 2026, 'status' => 'STATUS_SCHEDULED', 'home_score' => 0, 'away_score' => 3]);
    DB::beginTransaction();
    try {
        expect(Game::findOrFail($game->id)->away_score)->toBe(3);
        expect(TeamSeasonAffiliation::findOrFail($affiliation->id)->subdivision)->toBe('FBS');
        expect($this->fencePeer->table('cfb_games')->where('id', $game->id)->update(['away_score' => 7]))->toBe(1);
        expect($this->fencePeer->table('cfb_team_season_affiliations')->where('id', $affiliation->id)->update(['subdivision' => 'FCS']))->toBe(1);
        [$current, , , $teams] = app(CalculateElo::class)->lockLineageSources((int) $game->id);
        expect($current->away_score)->toBe(7);
        expect($teams->get($home->id)->seasonAffiliation(2026)->subdivision)->toBe('FCS');
    } finally {
        DB::rollBack();
    }
});

it('blocks an unrecorded game insert across the complete primary index range', function (): void {
    [$home, $away] = Team::factory()->count(2)->create()->all();
    $pending = Game::factory()->make(['home_team_id' => $home->id, 'away_team_id' => $away->id,
        'season' => 2026, 'status' => 'STATUS_FINAL', 'home_score' => 0, 'away_score' => 3])->getAttributes();
    $before = Game::count();
    $connection = DB::connection();
    $originalDispatcher = $connection->getEventDispatcher();
    expect($originalDispatcher)->not->toBeNull();
    $dispatcher = clone $originalDispatcher;
    $hits = 0;
    $teamLockSeen = false;
    $dispatcher->listen(QueryExecuted::class, function ($event) use ($connection, $pending, &$hits, &$teamLockSeen): void {
        if ($event->connection !== $connection) {
            return;
        }
        if (str_contains($event->sql, '`cfb_teams`') && str_contains($event->sql, 'for update')) {
            $teamLockSeen = true;
        }
        if ($event->sql === 'select `id` from `cfb_games` FORCE INDEX (`PRIMARY`) order by `id` asc limit 10001 for update') {
            expect($event->bindings)->toBe([]);
            expect($teamLockSeen)->toBeFalse();
            expect(++$hits)->toBe(1);
            // At this exact point no Team lock has been acquired: FK parent locking cannot explain the refusal.
            cfbFenceExpectBlocked(fn () => $this->fencePeer->table('cfb_games')->insert($pending));
        }
    });
    $connection->setEventDispatcher($dispatcher);
    DB::beginTransaction();
    try {
        app(CfbEloSourceFence::class)->lock($connection);
        expect($hits)->toBe(1);
        expect(Game::count())->toBe($before);
    } finally {
        $connection->setEventDispatcher($originalDispatcher);
        DB::rollBack();
    }
    expect($this->fencePeer->table('cfb_games')->insert($pending))->toBeTrue();
    expect(Game::count())->toBe($before + 1);
});

it('blocks affiliation correction for both a game participant and an unused team', function (bool $participant): void {
    [$home, $away, $unused] = Team::factory()->count(3)->create()->all();
    Game::factory()->create(['home_team_id' => $home->id, 'away_team_id' => $away->id, 'status' => 'STATUS_SCHEDULED']);
    $team = $participant ? $home : $unused;
    $affiliation = TeamSeasonAffiliation::create(['team_id' => $team->id, 'season' => 2026,
        'subdivision' => 'FBS', 'conference' => 'Synthetic', 'source' => 'synthetic_fence']);
    DB::beginTransaction();
    try {
        $world = app(CfbEloSourceFence::class)->lock(DB::connection());
        cfbFenceExpectBlocked(fn () => $this->fencePeer->table('cfb_team_season_affiliations')->where('id', $affiliation->id)->update(['subdivision' => 'FCS']));
        expect($world['teams']->get($team->id)->seasonAffiliation(2026)->subdivision)->toBe('FBS');
        expect(TeamSeasonAffiliation::findOrFail($affiliation->id)->subdivision)->toBe('FBS');
    } finally {
        DB::rollBack();
    }
    expect($this->fencePeer->table('cfb_team_season_affiliations')->where('id', $affiliation->id)->update(['subdivision' => 'FCS']))->toBe(1);
    expect(TeamSeasonAffiliation::findOrFail($affiliation->id)->subdivision)->toBe('FCS');
})->with([true, false]);
