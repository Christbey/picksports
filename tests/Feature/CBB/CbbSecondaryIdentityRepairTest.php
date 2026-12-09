<?php

use App\Services\CBB\Data\CbbSecondaryIdentityRepair;
use App\Support\SportsViewCache;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

require_once __DIR__.'/../../Fixtures/cbb-secondary-identity-fixture.php';

beforeEach(function () {
    Http::preventStrayRequests();
    $this->repair = cbbSecondaryFixture();
});

it('inspects without writes then repairs only the three projection fields and mapping owner with strict audit', function () {
    $before = (array) DB::table('cbb_games')->find(8363);
    DB::enableQueryLog();
    $plan = $this->repair->inspect();
    expect(collect(DB::getQueryLog())->filter(fn ($q) => preg_match('/\A\s*(insert|update|delete)\b/i', $q['query'])))->toHaveCount(0);
    DB::disableQueryLog();
    $result = $this->repair->apply($plan, $plan['fingerprint']);
    $after = (array) DB::table('cbb_games')->find(8363);
    expect($result['outcome'])->toBe('applied')->and($after['odds_api_event_id'])->toBeNull()->and($after['odds_data'])->toBeNull()->and($after['odds_updated_at'])->toBeNull()
        ->and(array_diff_key($after, array_flip(['odds_api_event_id', 'odds_data', 'odds_updated_at'])))->toBe(array_diff_key($before, array_flip(['odds_api_event_id', 'odds_data', 'odds_updated_at'])))
        ->and((int) DB::table('sport_event_provider_mappings')->find(32073)->sport_event_id)->toBe(16383)
        ->and(DB::table('command_heartbeats')->where('command', CbbSecondaryIdentityRepair::COMMAND)->count())->toBe(1);
    Http::assertNothingSent();
});

it('acknowledges repeats without any DML and restores the exact original native JSON from the retained snapshot', function () {
    $before = (array) DB::table('cbb_games')->find(8363);
    $plan = $this->repair->inspect();
    $this->repair->apply($plan, $plan['fingerprint']);
    $applied = $this->repair->inspect();
    DB::enableQueryLog();
    DB::flushQueryLog();
    expect($this->repair->apply($applied, $applied['fingerprint'])['rows_written'])->toBe(0);
    expect(collect(DB::getQueryLog())->filter(fn ($q) => preg_match('/\A\s*(insert|update|delete)\b/i', $q['query'])))->toHaveCount(0);
    DB::disableQueryLog();
    expect($this->repair->restore($applied, $applied['fingerprint'])['outcome'])->toBe('restored')
        ->and((array) DB::table('cbb_games')->find(8363))->toBe($before)
        ->and((int) DB::table('sport_event_provider_mappings')->find(32073)->sport_event_id)->toBe(16372)
        ->and(DB::table('command_heartbeats')->where('command', CbbSecondaryIdentityRepair::COMMAND)->count())->toBe(2);
});

it('refuses stale plans without changing any original edge', function () {
    $plan = $this->repair->inspect();
    DB::table('cbb_games')->where('id', 8374)->update(['venue_name' => 'Changed context']);
    expect(fn () => $this->repair->apply($plan, $plan['fingerprint']))->toThrow(RuntimeException::class)
        ->and(DB::table('cbb_games')->find(8363)->odds_data)->not->toBeNull()
        ->and((int) DB::table('sport_event_provider_mappings')->find(32073)->sport_event_id)->toBe(16372)
        ->and(DB::table('command_heartbeats')->count())->toBe(0);
});

it('rolls back both changes and audit on an interposed failure at each mutation boundary', function (string $needle) {
    $plan = $this->repair->inspect();
    $before = (array) DB::table('cbb_games')->find(8363);
    $armed = true;
    DB::connection()->beforeExecuting(function ($sql) use ($needle, &$armed) {
        if ($armed && preg_match('/\A\s*(?:update|insert)\b/i', $sql) && str_contains(strtolower($sql), $needle)) {
            $armed = false;
            throw new RuntimeException('Synthetic mutation boundary refusal');
        }
    });
    expect(fn () => $this->repair->apply($plan, $plan['fingerprint']))->toThrow(RuntimeException::class)
        ->and((array) DB::table('cbb_games')->find(8363))->toBe($before)
        ->and((int) DB::table('sport_event_provider_mappings')->find(32073)->sport_event_id)->toBe(16372)
        ->and(DB::table('command_heartbeats')->count())->toBe(0);
    expect($this->repair->apply($plan, $plan['fingerprint'])['outcome'])->toBe('applied');
})->with(['mapping write' => ['sport_event_provider_mappings'], 'audit write' => ['command_heartbeats']]);

it('refuses restoration after later source or projection drift instead of overwriting it', function () {
    $plan = $this->repair->inspect();
    $this->repair->apply($plan, $plan['fingerprint']);
    $undo = $this->repair->inspect();
    DB::table('cbb_games')->where('id', 8363)->update(['odds_updated_at' => '2026-12-09 04:00:00']);
    expect(fn () => $this->repair->restore($undo, $undo['fingerprint']))->toThrow(RuntimeException::class)
        ->and(DB::table('cbb_games')->find(8363)->odds_updated_at)->toBe('2026-12-09 04:00:00');
});

it('keeps all four frozen forecasts and inputs byte-identical and never creates a healthy scoreboard heartbeat', function () {
    $inputs = DB::table('event_input_snapshots')->orderBy('id')->get()->toJson();
    $runs = DB::table('calculation_runs')->orderBy('id')->get()->toJson();
    $predictions = DB::table('predictions')->orderBy('id')->get()->toJson();
    $quotes = DB::table('market_quotes')->orderBy('id')->get()->toJson();
    $plan = $this->repair->inspect();
    $this->repair->apply($plan, $plan['fingerprint']);
    expect(DB::table('event_input_snapshots')->orderBy('id')->get()->toJson())->toBe($inputs)
        ->and(DB::table('calculation_runs')->orderBy('id')->get()->toJson())->toBe($runs)
        ->and(DB::table('predictions')->orderBy('id')->get()->toJson())->toBe($predictions)
        ->and(DB::table('market_quotes')->orderBy('id')->get()->toJson())->toBe($quotes)
        ->and(DB::table('command_heartbeats')->where('command', 'like', 'espn:sync-cbb-games-scoreboard%')->count())->toBe(0);
});

it('retains a committed repair when cache invalidation fails and reports no repair retry', function () {
    $cache = Mockery::mock(SportsViewCache::class);
    $cache->shouldReceive('bustSegments')->once()->andThrow(new RuntimeException('Synthetic cache failure'));
    $repair = new CbbSecondaryIdentityRepair($cache);
    $plan = $repair->inspect();
    $result = $repair->apply($plan, $plan['fingerprint']);
    expect($result['outcome'])->toBe('applied')->and($result['commit_acknowledged'])->toBeTrue()
        ->and($result['cache_invalidation'])->toBe('failed_after_commit_no_repair_retry')
        ->and(DB::table('cbb_games')->find(8363)->odds_data)->toBeNull()
        ->and(DB::table('command_heartbeats')->count())->toBe(1);
});

it('refuses retained source tamper and orphan postimages before any audit or repair', function () {
    DB::table('game_odds_snapshots')->where('id', 104043)->update(['payload_hash' => str_repeat('f', 64)]);
    expect(fn () => $this->repair->inspect())->toThrow(RuntimeException::class)
        ->and(DB::table('cbb_games')->find(8363)->odds_data)->not->toBeNull()
        ->and(DB::table('command_heartbeats')->count())->toBe(0);
});

it('does not mistake an uncertain commit acknowledgement for a rollback or retry permission', function () {
    $plan = $this->repair->inspect();
    $connection = DB::connection();
    $original = $connection->getEventDispatcher();
    $dispatcher = clone $original;
    $dispatcher->listen(TransactionCommitted::class, function () {
        throw new RuntimeException('Synthetic lost acknowledgement');
    });
    $connection->setEventDispatcher($dispatcher);
    try {
        expect(fn () => $this->repair->apply($plan, $plan['fingerprint']))->toThrow(RuntimeException::class, 'Commit acknowledgement uncertain');
    } finally {
        $connection->setEventDispatcher($original);
    }
    expect(DB::table('cbb_games')->find(8363)->odds_data)->toBeNull()->and(DB::table('command_heartbeats')->count())->toBe(1);
    expect($this->repair->inspect()['state'])->toBe('applied');
});

it('defaults the actual command to inspect and refuses mutation options without a reviewed plan', function () {
    $this->app->instance(CbbSecondaryIdentityRepair::class, $this->repair);
    $this->artisan(CbbSecondaryIdentityRepair::COMMAND)->assertSuccessful();
    $this->artisan(CbbSecondaryIdentityRepair::COMMAND, ['--apply' => true])->assertFailed();
    expect(DB::table('command_heartbeats')->count())->toBe(0)->and(DB::table('cbb_games')->find(8363)->odds_data)->not->toBeNull();
});

it('rolls back a committing-listener drift after the framework postimage but before physical commit', function () {
    $plan = $this->repair->inspect();
    $connection = DB::connection();
    $original = $connection->getEventDispatcher();
    $dispatcher = clone $original;
    $dispatcher->listen(TransactionCommitting::class, function () {
        DB::table('cbb_games')->where('id', 8374)->update(['venue_name' => 'Late unowned drift']);
    });
    $connection->setEventDispatcher($dispatcher);
    try {
        expect(fn () => $this->repair->apply($plan, $plan['fingerprint']))->toThrow(RuntimeException::class, 'Final raw protected seal differs');
    } finally {
        $connection->setEventDispatcher($original);
    }
    expect(DB::table('cbb_games')->find(8363)->odds_data)->not->toBeNull()
        ->and((int) DB::table('sport_event_provider_mappings')->find(32073)->sport_event_id)->toBe(16372)
        ->and(DB::table('command_heartbeats')->count())->toBe(0);
});

it('rejects a stale or invented native restore source without treating absent values as a replacement quote', function () {
    DB::table('game_odds_snapshots')->where('id', 104125)->update(['odds_data' => json_encode(['event_id' => config('cbb_secondary_identity_repair.provider_event_id'), 'commence_time' => '2026-12-09T02:00:00Z'])]);
    expect(fn () => $this->repair->inspect())->toThrow(RuntimeException::class)
        ->and(DB::table('command_heartbeats')->count())->toBe(0);
});
