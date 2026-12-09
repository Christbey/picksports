<?php

use App\Models\ProviderImportManifest;
use App\Models\ProviderSourceFile;
use App\Services\CBB\Data\CbbOfficialPeriodCorrection;
use App\Services\Predictions\CanonicalPayloadHasher;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\StandaloneEloTestCase;

require_once __DIR__.'/../../Fixtures/cbb-period-fixture.php';

uses(StandaloneEloTestCase::class);

beforeEach(function () {
    expect(DB::getDriverName())->toBe('mysql')->and(DB::transactionLevel())->toBe(0);
    cbbPeriodSeedFixture($this, [
        ['period' => 1, 'displayValue' => '33', 'value' => 33, 'label' => 'first'],
        ['label' => 'second', 'value' => '51', 'displayValue' => '51', 'period' => 2],
    ]);
    config(['database.connections.cbb_period_peer' => config('database.connections.'.DB::getDefaultConnection())]);
    DB::purge('cbb_period_peer');
    $this->peer = DB::connection('cbb_period_peer');
    expect($this->peer->getPdo())->not->toBe(DB::connection()->getPdo());
    expect($this->peer->selectOne('SELECT DATABASE() AS db')->db)->toBe(DB::getDatabaseName());
    $this->peer->statement('SET SESSION innodb_lock_wait_timeout = 1');
});

afterEach(function () {
    DB::purge('cbb_period_peer');
});

it('preserves metadata and carrier types under native JSON CAS and acknowledges only the exact reviewed postimage', function () {
    $before = $this->game->fresh()->away_linescores;
    $plan = $this->correction->inspect($this->game->fresh(), $this->html);
    $result = $this->correction->apply($this->game->fresh(), $this->html, $plan['fingerprint'], config('cbb_period_corrections.401928625.review_reference'));
    $after = json_decode($this->peer->table('cbb_games')->where('id', 7959)->value('away_linescores'), true, flags: JSON_THROW_ON_ERROR);
    $expected = $before;
    $expected[0]['displayValue'] = '35';
    $expected[0]['value'] = 35;
    $expected[1]['displayValue'] = '49';
    $expected[1]['value'] = '49';
    expect($result['rows_written'])->toBe(1)
        ->and(app(CanonicalPayloadHasher::class)->hash($after))->toBe(app(CanonicalPayloadHasher::class)->hash($expected))
        ->and($after[0]['value'])->toBeInt()->and($after[1]['value'])->toBeString()
        ->and(($this->applyPeriod)()['rows_written'])->toBe(0);
    $after[0]['label'] = 'unreviewed';
    $this->peer->table('cbb_games')->where('id', 7959)->update(['away_linescores' => json_encode($after, JSON_THROW_ON_ERROR)]);
    expect(fn () => $this->correction->current($this->game->fresh()))->toThrow(RuntimeException::class);
});

it('blocks a second connection changing the game or reviewed core while the actual apply fence is held', function () {
    $connection = DB::connection();
    $original = $connection->getEventDispatcher();
    $dispatcher = clone $original;
    $blocked = [];
    $dispatcher->listen(QueryExecuted::class, function (QueryExecuted $event) use (&$blocked) {
        $sql = strtolower($event->sql);
        foreach (['cbb_games' => ['away_score' => 85], 'cbb_team_stats' => ['turnovers' => 100]] as $table => $change) {
            if (isset($blocked[$table]) || ! str_contains($sql, 'from `'.$table.'`') || ! str_contains($sql, 'for update')) {
                continue;
            }
            $blocked[$table] = false;
            try {
                $this->peer->table($table)->where($table === 'cbb_games' ? 'id' : 'game_id', 7959)->update($change);
            } catch (QueryException $error) {
                $blocked[$table] = (int) ($error->errorInfo[1] ?? 0) === 1205;
            }
        }
    });
    $connection->setEventDispatcher($dispatcher);
    try {
        $result = ($this->applyPeriod)();
    } finally {
        $connection->setEventDispatcher($original);
    }
    expect($blocked)->toBe(['cbb_games' => true, 'cbb_team_stats' => true])
        ->and($result['rows_written'])->toBe(1)
        ->and((int) $this->peer->table('cbb_games')->where('id', 7959)->value('away_score'))->toBe(84);
});

it('refuses a reviewed stale preimage committed by an independent connection', function () {
    $plan = $this->correction->inspect($this->game->fresh(), $this->html);
    $this->peer->table('cbb_games')->where('id', 7959)->update(['details_status' => 'pending']);
    expect(fn () => $this->correction->apply($this->game->fresh(), $this->html, $plan['fingerprint'], config('cbb_period_corrections.401928625.review_reference')))->toThrow(RuntimeException::class, 'plan/reference')
        ->and(ProviderSourceFile::where('dataset', CbbOfficialPeriodCorrection::DATASET)->count())->toBe(0)
        ->and($this->game->fresh()->details_status)->toBe('pending');
});

it('keeps tentative application invisible to a peer and rolls back both projection and links before a safe retry', function () {
    $old = $this->game->fresh()->away_linescores;
    $seen = false;
    ProviderImportManifest::created(function (ProviderImportManifest $manifest) use (&$seen, $old) {
        if ($manifest->dataset !== CbbOfficialPeriodCorrection::CURRENT) {
            return;
        }
        $seen = true;
        expect(json_decode($this->peer->table('cbb_games')->where('id', 7959)->value('away_linescores'), true, flags: JSON_THROW_ON_ERROR))->toBe($old)
            ->and($this->peer->table('provider_import_manifests')->where('dataset', CbbOfficialPeriodCorrection::CURRENT)->count())->toBe(0);
        throw new RuntimeException('Synthetic native application failure.');
    });
    try {
        expect(fn () => ($this->applyPeriod)())->toThrow(RuntimeException::class, 'Synthetic native application failure');
    } finally {
        ProviderImportManifest::flushEventListeners();
    }
    expect($seen)->toBeTrue()->and($this->game->fresh()->away_linescores)->toBe($old)
        ->and($this->peer->table('provider_source_files')->whereIn('dataset', [CbbOfficialPeriodCorrection::DATASET, CbbOfficialPeriodCorrection::CURRENT])->count())->toBe(0)
        ->and(($this->applyPeriod)()['rows_written'])->toBe(1)
        ->and($this->peer->table('provider_import_manifests')->where('dataset', CbbOfficialPeriodCorrection::CURRENT)->count())->toBe(1);
});

it('atomically commits derived NULL period and corrected halves with no peer-visible unregistered state and rolls both back on failure', function () {
    $this->game->update(['period' => null]);
    $before = $this->game->fresh()->getRawOriginal();
    $sources = ProviderSourceFile::count();
    $seen = false;
    $original = ProviderImportManifest::getEventDispatcher();
    $dispatcher = clone $original;
    $dispatcher->listen('eloquent.created: '.ProviderImportManifest::class, function ($manifest) use (&$seen) {
        if ($manifest->dataset !== CbbOfficialPeriodCorrection::CURRENT) {
            return;
        }
        $seen = true;
        expect($this->peer->table('cbb_games')->where('id', 7959)->value('period'))->toBeNull()
            ->and($this->peer->table('provider_import_manifests')->where('dataset', CbbOfficialPeriodCorrection::CURRENT)->count())->toBe(0);
        throw new RuntimeException('Native atomic derived-period failure.');
    });
    ProviderImportManifest::setEventDispatcher($dispatcher);
    try {
        expect(fn () => ($this->applyPeriod)())->toThrow(RuntimeException::class, 'Native atomic derived-period failure');
    } finally {
        ProviderImportManifest::setEventDispatcher($original);
    }
    expect($seen)->toBeTrue()->and($this->game->fresh()->getRawOriginal())->toBe($before)->and(ProviderSourceFile::count())->toBe($sources);
    $prepared = $this->correction->inspect($this->game->fresh(), $this->html);
    expect($prepared['plan']['period_change']['before'])->toBeNull();
    expect(($this->applyPeriod)()['rows_written'])->toBe(1)
        ->and($this->peer->table('cbb_games')->where('id', 7959)->value('period'))->toBe(2)
        ->and($this->correction->inspect($this->game->fresh(), $this->html)['plan']['period_change']['before'])->toBeNull()
        ->and(($this->applyPeriod)()['rows_written'])->toBe(0);
});

it('fences a competing NULL write while admitting derived final period and rejects a stale period plan', function () {
    $this->game->update(['period' => null]);
    $prepared = $this->correction->inspect($this->game->fresh(), $this->html);
    $this->peer->table('cbb_games')->where('id', 7959)->update(['period' => 2]);
    expect(fn () => $this->correction->apply($this->game->fresh(), $this->html, $prepared['fingerprint'], config('cbb_period_corrections.401928625.review_reference')))->toThrow(RuntimeException::class, 'plan/reference');
    $this->peer->table('cbb_games')->where('id', 7959)->update(['period' => null]);
    $connection = DB::connection();
    $original = $connection->getEventDispatcher();
    $dispatcher = clone $original;
    $blocked = false;
    $attempted = false;
    $dispatcher->listen(QueryExecuted::class, function ($event) use (&$blocked, &$attempted) {
        if ($attempted || ! str_contains(strtolower($event->sql), 'from `cbb_games`') || ! str_contains(strtolower($event->sql), 'for update')) {
            return;
        }
        $attempted = true;
        try {
            $this->peer->table('cbb_games')->where('id', 7959)->update(['period' => null]);
        } catch (QueryException $error) {
            $blocked = (int) ($error->errorInfo[1] ?? 0) === 1205;
        }
    });
    $connection->setEventDispatcher($dispatcher);
    try {
        expect(($this->applyPeriod)()['rows_written'])->toBe(1);
    } finally {
        $connection->setEventDispatcher($original);
    }
    expect($blocked)->toBeTrue()->and($this->game->fresh()->period)->toBe(2);
});
