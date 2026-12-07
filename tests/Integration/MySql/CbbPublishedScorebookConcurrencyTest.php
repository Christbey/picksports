<?php

use App\Models\CBB\Game;
use App\Models\CBB\Play;
use App\Models\ProviderImportManifest;
use App\Services\CBB\Data\CbbPublishedScorebook;
use App\Services\NBA\TrueEpaCalculator;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\StandaloneEloTestCase;

uses(StandaloneEloTestCase::class);

require_once __DIR__.'/../../Fixtures/cbb-period-fixture.php';
require_once __DIR__.'/../../Fixtures/cbb-scorebook-fixture.php';

beforeEach(function () {
    expect(DB::getDriverName())->toBe('mysql')->and(DB::transactionLevel())->toBe(0);
    cbbPeriodSeedFixture($this);
    ($this->applyPeriod)();
    $this->school = cbbScorebookSyntheticHtml();
    config()->set('cbb_scorebooks.401928625.sha256', hash('sha256', $this->school));
    config()->set('cbb_scorebooks.401928625.bytes', strlen($this->school));
    $this->scorebook = app(CbbPublishedScorebook::class);
    config(['database.connections.cbb_scorebook_peer' => config('database.connections.'.DB::getDefaultConnection())]);
    DB::purge('cbb_scorebook_peer');
    $this->peer = DB::connection('cbb_scorebook_peer');
    expect($this->peer->getPdo())->not->toBe(DB::connection()->getPdo())
        ->and($this->peer->selectOne('SELECT CONNECTION_ID() AS id')->id)->not->toBe(DB::selectOne('SELECT CONNECTION_ID() AS id')->id)
        ->and($this->peer->getDatabaseName())->toBe(DB::getDatabaseName());
    $this->peer->statement('SET SESSION innodb_lock_wait_timeout = 1');
    $this->applyScorebook = function (Game $game): array {
        $plan = $this->scorebook->inspect($game, $this->school, $this->pdf);

        return $this->scorebook->apply($game, $this->school, $this->pdf, $plan['fingerprint'], 'cbb7959-published-scorebook-20261207');
    };
});

afterEach(function () {
    Game::flushEventListeners();
    DB::purge('cbb_scorebook_peer');
});

it('blocks an independent Game lock owner during actual atomic import and hides tentative rows', function () {
    $connection = DB::connection();
    $original = $connection->getEventDispatcher();
    $dispatcher = clone $original;
    $blocked = false;
    $dispatcher->listen(QueryExecuted::class, function (QueryExecuted $event) use (&$blocked) {
        if ($blocked || ! str_contains(strtolower($event->sql), 'from `cbb_games`') || ! str_contains(strtolower($event->sql), 'for update')) {
            return;
        }
        try {
            $this->peer->transaction(fn () => $this->peer->table('cbb_games')->where('id', 7959)->lockForUpdate()->first());
        } catch (QueryException $error) {
            $blocked = (int) ($error->errorInfo[1] ?? 0) === 1205;
        }
    });
    $connection->setEventDispatcher($dispatcher);
    $hidden = false;
    ProviderImportManifest::created(function ($manifest) use (&$hidden) {
        if ($manifest->dataset === CbbPublishedScorebook::DATASET) {
            $hidden = $this->peer->table('cbb_plays')->where('game_id', 7959)->count() === 0;
        }
    });
    try {
        $result = ($this->applyScorebook)($this->game->fresh());
    } finally {
        $connection->setEventDispatcher($original);
        ProviderImportManifest::flushEventListeners();
    }
    expect($blocked)->toBeTrue()->and($hidden)->toBeTrue()->and($result['rows_written'])->toBe(542)
        ->and($this->peer->table('cbb_plays')->where('game_id', 7959)->count())->toBe(542);
    $this->peer->transaction(fn () => $this->peer->table('cbb_games')->where('id', 7959)->lockForUpdate()->first());
});

it('rechecks a real independent import committed after EPA selection before any calculator or stamp', function () {
    Play::factory()->create(['game_id' => 7959, 'espn_play_id' => 'synthetic-prior', 'epa_calculated_at' => null]);
    $calculator = Mockery::mock(TrueEpaCalculator::class);
    $calculator->shouldNotReceive('calculateForGame');
    app()->instance(TrueEpaCalculator::class, $calculator);
    $imported = false;
    Game::retrieved(function ($game) use (&$imported) {
        if ($imported || $game->getConnectionName() === 'cbb_scorebook_peer' || (int) $game->id !== 7959 || ! array_key_exists('home_team_id', $game->getAttributes()) || array_key_exists('espn_event_id', $game->getAttributes())) {
            return;
        }
        $imported = true;
        $this->peer->table('cbb_plays')->where('game_id', 7959)->delete();
        expect(($this->applyScorebook)(Game::on('cbb_scorebook_peer')->findOrFail(7959))['rows_written'])->toBe(542);
    });
    $this->artisan('cbb:calculate-play-epa', ['--game_id' => '07959'])->assertFailed();
    expect($imported)->toBeTrue()->and(Play::count())->toBe(542)
        ->and(Play::whereNotNull('epa_calculated_at')->count())->toBe(0)
        ->and($this->scorebook->qualified($this->game->fresh())['published_rows'])->toBe(542);
});

it('holds the per-game EPA processing fence against an independent import lock owner', function () {
    Play::factory()->create(['game_id' => 7959, 'espn_play_id' => 'synthetic-prior', 'epa_calculated_at' => null]);
    $blocked = false;
    $calculator = Mockery::mock(TrueEpaCalculator::class);
    $calculator->shouldReceive('calculateForGame')->once()->andReturnUsing(function () use (&$blocked): array {
        try {
            $this->peer->transaction(fn () => $this->peer->table('cbb_games')->where('id', 7959)->lockForUpdate()->first());
        } catch (QueryException $error) {
            $blocked = (int) ($error->errorInfo[1] ?? 0) === 1205;
        }

        return [];
    });
    app()->instance(TrueEpaCalculator::class, $calculator);
    $this->artisan('cbb:calculate-play-epa', ['--game_id' => 7959])->assertSuccessful();
    expect($blocked)->toBeTrue();
    $this->peer->transaction(fn () => $this->peer->table('cbb_games')->where('id', 7959)->lockForUpdate()->first());
});
