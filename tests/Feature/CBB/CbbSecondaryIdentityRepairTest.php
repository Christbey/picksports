<?php

use App\Models\CBB\Game;
use App\Models\CBB\Team;
use App\Models\SportEvent;
use App\Models\SportEventProviderMapping;
use App\Services\CBB\Data\CbbSecondaryIdentityRepair;
use App\Services\Predictions\CanonicalPayloadHasher;
use App\Support\SportsViewCache;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

require_once __DIR__.'/../../Fixtures/cbb-secondary-identity-fixture.php';

/** Explicit synthetic-caller reconciliation, never evidence that SQLite attests native logical ownership. */
function cbbRepairReconcileSyntheticOwner(PDO $expected): void
{
    if (DB::getDriverName() === 'sqlite' && $expected->inTransaction()) {
        expect(DB::connection()->getRawPdo())->toBe($expected)->and(DB::transactionLevel())->toBe(1);
        DB::rollBack();
    }
}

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
    $captured = DB::connection()->getPdo();
    $armed = true;
    DB::connection()->beforeExecuting(function ($sql) use ($needle, &$armed) {
        if ($armed && preg_match('/\A\s*(?:update|insert)\b/i', $sql) && str_contains(strtolower($sql), $needle)) {
            $armed = false;
            throw new RuntimeException('Synthetic mutation boundary refusal');
        }
    });
    expect(fn () => $this->repair->apply($plan, $plan['fingerprint']))->toThrow(RuntimeException::class);
    cbbRepairReconcileSyntheticOwner($captured);
    expect((array) DB::table('cbb_games')->find(8363))->toBe($before)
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

it('reports uncertainty and rolls back only captured work after a committing listener changes an unowned field', function () {
    $plan = $this->repair->inspect();
    $connection = DB::connection();
    $pdo = $connection->getPdo();
    $original = $connection->getEventDispatcher();
    $dispatcher = clone $original;
    $dispatcher->listen(TransactionCommitting::class, function () {
        DB::table('cbb_games')->where('id', 8374)->update(['venue_name' => 'Late unowned drift']);
    });
    $connection->setEventDispatcher($dispatcher);
    try {
        expect(fn () => $this->repair->apply($plan, $plan['fingerprint']))->toThrow(RuntimeException::class, 'Commit acknowledgement uncertain');
        if (DB::getDriverName() === 'sqlite') {
            expect($pdo->inTransaction())->toBeTrue();
            // SQLite has no native transaction-identity witness; the caller reconciles its synthetic frame.
            $pdo->rollBack();
        }
        expect($pdo->inTransaction())->toBeFalse()
            ->and($pdo->query('SELECT odds_data FROM cbb_games WHERE id=8363')->fetchColumn())->not->toBeNull()
            ->and((int) $pdo->query('SELECT sport_event_id FROM sport_event_provider_mappings WHERE id=32073')->fetchColumn())->toBe(16372)
            ->and((int) $pdo->query('SELECT COUNT(*) FROM command_heartbeats')->fetchColumn())->toBe(0);
    } finally {
        $connection->setEventDispatcher($original);
        // Reattach the verified closed synthetic PDO only for test teardown, never an operator retry.
        $connection->setPdo($pdo);
    }
});

it('rejects a stale or invented native restore source without treating absent values as a replacement quote', function () {
    DB::table('game_odds_snapshots')->where('id', 104125)->update(['odds_data' => json_encode(['event_id' => config('cbb_secondary_identity_repair.provider_event_id'), 'commence_time' => '2026-12-09T02:00:00Z'])]);
    expect(fn () => $this->repair->inspect())->toThrow(RuntimeException::class)
        ->and(DB::table('command_heartbeats')->count())->toBe(0);
});

it('seals after wildcard committing listeners instead of trusting class listener order', function () {
    $plan = $this->repair->inspect();
    $connection = DB::connection();
    $pdo = $connection->getPdo();
    $original = $connection->getEventDispatcher();
    $dispatcher = clone $original;
    $wildcardRan = false;
    $dispatcher->listen('Illuminate\\Database\\Events\\Transaction*', function ($name, $payload) use (&$wildcardRan) {
        if ($name === TransactionCommitting::class) {
            $wildcardRan = true;
            DB::table('cbb_games')->where('id', 8374)->update(['venue_name' => 'Wildcard tamper']);
        }
    });
    $connection->setEventDispatcher($dispatcher);
    try {
        expect(fn () => $this->repair->apply($plan, $plan['fingerprint']))->toThrow(RuntimeException::class, 'Commit acknowledgement uncertain');
        expect($wildcardRan)->toBeTrue();
        if (DB::getDriverName() === 'sqlite') {
            expect($pdo->inTransaction())->toBeTrue();
            $pdo->rollBack();
        }
        expect((int) $pdo->query('SELECT COUNT(*) FROM command_heartbeats')->fetchColumn())->toBe(0);
    } finally {
        $connection->setEventDispatcher($original);
        $connection->setPdo($pdo);
    }
});

it('does not roll back a foreign PDO swapped by a committing callback', function () {
    $connection = DB::connection();
    $captured = $connection->getPdo();
    $defaultName = DB::getDefaultConnection();
    $peerName = 'cbb_secondary_foreign_owner_feature';
    if (DB::getDriverName() === 'mysql') {
        Team::factory()->create(['id' => 99999, 'espn_id' => '999999']);
        $foreign = DB::build([...$connection->getConfig(), 'name' => $peerName])->getPdo();
        expect(DB::getDefaultConnection())->toBe($defaultName)->and(DB::connection())->toBe($connection)
            ->and(DB::connection()->getRawPdo())->toBe($captured)->and($foreign)->not->toBe($captured);
        $foreign->beginTransaction();
        $foreign->exec("UPDATE cbb_teams SET mascot='foreign-marker' WHERE id=99999");
        $markerCountSql = "SELECT COUNT(*) FROM cbb_teams WHERE id=99999 AND mascot='foreign-marker'";
    } else {
        $foreign = new PDO('sqlite::memory:');
        $foreign->exec('CREATE TABLE marker(id INTEGER)');
        $foreign->beginTransaction();
        $foreign->exec('INSERT INTO marker VALUES(7)');
        $markerCountSql = 'SELECT COUNT(*) FROM marker';
    }
    $plan = $this->repair->inspect();
    $original = $connection->getEventDispatcher();
    $dispatcher = clone $original;
    $dispatcher->listen(TransactionCommitting::class, function () use ($connection, $foreign) {
        $connection->setPdo($foreign);
    });
    $connection->setEventDispatcher($dispatcher);
    try {
        expect(fn () => $this->repair->apply($plan, $plan['fingerprint']))->toThrow(RuntimeException::class, 'Commit acknowledgement uncertain');
        expect($foreign->inTransaction())->toBeTrue()->and((int) $foreign->query($markerCountSql)->fetchColumn())->toBe(1);
        if (DB::getDriverName() === 'sqlite') {
            expect($captured->inTransaction())->toBeTrue();
            $captured->rollBack();
        }
        expect($captured->inTransaction())->toBeFalse()
            ->and($captured->query('SELECT odds_data FROM cbb_games WHERE id=8363')->fetchColumn())->not->toBeNull();
    } finally {
        $connection->setEventDispatcher($original);
        $foreign->rollBack();
        $connection->setPdo($captured);
        DB::purge($peerName);
        expect(DB::getDefaultConnection())->toBe($defaultName)->and(DB::connection())->toBe($connection)
            ->and(DB::connection()->getRawPdo())->toBe($captured);
    }
});

it('retains an honest uncertain outcome when a committing callback physically commits early', function () {
    $connection = DB::connection();
    $pdo = $connection->getPdo();
    $plan = $this->repair->inspect();
    $original = $connection->getEventDispatcher();
    $dispatcher = clone $original;
    $dispatcher->listen(TransactionCommitting::class, function () use ($pdo) {
        $pdo->commit();
    });
    $connection->setEventDispatcher($dispatcher);
    try {
        expect(fn () => $this->repair->apply($plan, $plan['fingerprint']))->toThrow(RuntimeException::class, 'Commit acknowledgement uncertain');
        expect($pdo->inTransaction())->toBeFalse()->and($pdo->query('SELECT odds_data FROM cbb_games WHERE id=8363')->fetchColumn())->toBeNull()
            ->and((int) $pdo->query('SELECT COUNT(*) FROM command_heartbeats')->fetchColumn())->toBe(1);
    } finally {
        $connection->setEventDispatcher($original);
        $connection->setPdo($pdo);
    }
});

it('refuses a third global Game claiming the reviewed secondary provider ID', function () {
    Game::factory()->create(['home_team_id' => 135, 'away_team_id' => 31, 'espn_event_id' => '401999999', 'odds_api_event_id' => config('cbb_secondary_identity_repair.provider_event_id')]);
    expect(fn () => $this->repair->inspect())->toThrow(RuntimeException::class, 'Global secondary alias claims differ')
        ->and(DB::table('command_heartbeats')->count())->toBe(0);
});

it('requires reviewed current Team provider IDs rather than accepting whichever Team rows are present', function () {
    DB::table('cbb_teams')->where('id', 72)->update(['espn_id' => '999']);
    expect(fn () => $this->repair->inspect())->toThrow(RuntimeException::class, 'Reviewed team provider identities differ')
        ->and(DB::table('command_heartbeats')->count())->toBe(0);
});

it('refuses an ESPN UID route to a foreign canonical event outside the two-event scope', function () {
    $uid = DB::table('cbb_games')->where('id', 8374)->value('espn_uid');
    DB::table('sport_event_provider_mappings')->where('provider', 'espn')->where('provider_event_id', '401906786')->update(['provider_uid' => null]);
    SportEvent::factory()->create(['id' => 20000, 'sport' => 'cbb', 'season' => 2027]);
    SportEventProviderMapping::create(['sport_event_id' => 20000, 'provider' => 'espn', 'provider_event_id' => '401999998', 'provider_uid' => $uid]);
    expect(fn () => $this->repair->inspect())->toThrow(RuntimeException::class, 'Unexpected ESPN UID route')
        ->and(DB::table('command_heartbeats')->count())->toBe(0);
});

it('requires restored native whole-row hashes to equal the original forward audit preimages', function () {
    $plan = $this->repair->inspect();
    $this->repair->apply($plan, $plan['fingerprint']);
    $row = DB::table('command_heartbeats')->latest('id')->first();
    $data = json_decode($row->metadata, true, flags: JSON_THROW_ON_ERROR);
    unset($data['receipt_hash']);
    $data['before_game_sha256'] = str_repeat('f', 64);
    $data['receipt_hash'] = app(CanonicalPayloadHasher::class)->hash($data);
    DB::table('command_heartbeats')->where('id', $row->id)->update(['metadata' => json_encode($data, JSON_THROW_ON_ERROR)]);
    $undo = $this->repair->inspect();
    $captured = DB::connection()->getPdo();
    try {
        $this->repair->restore($undo, $undo['fingerprint']);
        test()->fail('Restoration must refuse an invalid original native preimage.');
    } catch (RuntimeException $error) {
        expect($error->getPrevious()?->getMessage())->toBe('Restored native whole preimages differ from forward audit.');
    }
    cbbRepairReconcileSyntheticOwner($captured);
    expect(DB::table('cbb_games')->find(8363)->odds_data)->toBeNull()
        ->and((int) DB::table('sport_event_provider_mappings')->find(32073)->sport_event_id)->toBe(16383)
        ->and(DB::table('command_heartbeats')->count())->toBe(1);
});
