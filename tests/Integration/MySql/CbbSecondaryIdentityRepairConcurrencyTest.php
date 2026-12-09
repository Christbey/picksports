<?php

use App\Models\CBB\Game;
use App\Models\CBB\Team;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\StandaloneEloTestCase;

require_once __DIR__.'/../../Fixtures/cbb-secondary-identity-fixture.php';

uses(StandaloneEloTestCase::class);

beforeEach(function () {
    expect(DB::getDriverName())->toBe('mysql')->and(DB::transactionLevel())->toBe(0);
    $this->repair = cbbSecondaryFixture();
    config(['database.connections.cbb_secondary_peer' => DB::connection()->getConfig()]);
    DB::purge('cbb_secondary_peer');
    $this->peer = DB::connection('cbb_secondary_peer');
    expect($this->peer->getPdo())->not->toBe(DB::connection()->getPdo())
        ->and($this->peer->selectOne('SELECT DATABASE() db')->db)->toBe(DB::getDatabaseName())
        ->and($this->peer->selectOne('SELECT CONNECTION_ID() id')->id)->not->toBe(DB::selectOne('SELECT CONNECTION_ID() id')->id);
    $this->peer->statement('SET SESSION innodb_lock_wait_timeout=1');
});

afterEach(function () {
    DB::purge('cbb_secondary_peer');
});

it('retains native JSON and every timestamp across actual committed apply and exact retained-snapshot restore', function () {
    $before = (array) $this->peer->table('cbb_games')->find(8363);
    $plan = $this->repair->inspect();
    expect($this->repair->apply($plan, $plan['fingerprint'])['outcome'])->toBe('applied')
        ->and($this->peer->table('cbb_games')->find(8363)->odds_data)->toBeNull()
        ->and((int) $this->peer->table('sport_event_provider_mappings')->find(32073)->sport_event_id)->toBe(16383);
    $undo = $this->repair->inspect();
    expect($this->repair->restore($undo, $undo['fingerprint'])['outcome'])->toBe('restored')
        ->and((array) $this->peer->table('cbb_games')->find(8363))->toBe($before);
});

it('holds actual game and mapping locks against a second PDO while applying the reviewed correction', function () {
    $plan = $this->repair->inspect();
    $connection = DB::connection();
    $original = $connection->getEventDispatcher();
    $dispatcher = clone $original;
    $blocked = [];
    $dispatcher->listen(QueryExecuted::class, function (QueryExecuted $event) use (&$blocked) {
        $sql = strtolower($event->sql);
        if ($event->connection !== DB::connection() || ! str_contains($sql, 'for update')) {
            return;
        }
        foreach (['cbb_games' => [8363, ['venue_name' => 'Peer mutation']], 'sport_event_provider_mappings' => [32073, ['provider_uid' => 'peer-owner']]] as $table => [$id, $delta]) {
            if (isset($blocked[$table]) || ! str_contains($sql, 'from `'.$table.'`')) {
                continue;
            }
            $blocked[$table] = false;
            try {
                $this->peer->table($table)->where('id', $id)->update($delta);
            } catch (QueryException $error) {
                $blocked[$table] = (int) ($error->errorInfo[1] ?? 0) === 1205;
            }
        }
    });
    $connection->setEventDispatcher($dispatcher);
    try {
        $result = $this->repair->apply($plan, $plan['fingerprint']);
    } finally {
        $connection->setEventDispatcher($original);
    }
    expect($blocked)->toBe(['cbb_games' => true, 'sport_event_provider_mappings' => true])->and($result['outcome'])->toBe('applied');
    expect($this->peer->table('cbb_games')->where('id', 8363)->update(['venue_name' => 'After lock release']))->toBe(1);
    expect(fn () => $this->repair->inspect())->toThrow(RuntimeException::class, 'postimage drifted');
});

it('rolls back tentative changes invisible to a second PDO when the strict same-transaction audit refuses', function () {
    $plan = $this->repair->inspect();
    $old = $this->peer->table('cbb_games')->find(8363)->odds_data;
    $armed = true;
    DB::connection()->beforeExecuting(function ($sql) use (&$armed, $old) {
        if (! $armed || ! str_contains(strtolower($sql), 'insert into `command_heartbeats`')) {
            return;
        }
        $armed = false;
        expect($this->peer->table('cbb_games')->find(8363)->odds_data)->toBe($old)
            ->and((int) $this->peer->table('sport_event_provider_mappings')->find(32073)->sport_event_id)->toBe(16372)
            ->and($this->peer->table('command_heartbeats')->count())->toBe(0);
        throw new RuntimeException('Synthetic audit refusal after tentative two-edge update');
    });
    expect(fn () => $this->repair->apply($plan, $plan['fingerprint']))->toThrow(RuntimeException::class, 'Synthetic audit refusal')
        ->and($this->peer->table('cbb_games')->find(8363)->odds_data)->toBe($old)
        ->and((int) $this->peer->table('sport_event_provider_mappings')->find(32073)->sport_event_id)->toBe(16372)
        ->and($this->peer->table('command_heartbeats')->count())->toBe(0);
    expect($this->repair->apply($plan, $plan['fingerprint'])['outcome'])->toBe('applied');
});

it('refuses a genuinely committed independent mapping preimage drift before any repair writes', function () {
    $plan = $this->repair->inspect();
    $this->peer->table('sport_event_provider_mappings')->where('id', 32073)->update(['provider_uid' => 'committed-peer-drift']);
    expect(fn () => $this->repair->apply($plan, $plan['fingerprint']))->toThrow(RuntimeException::class)
        ->and($this->peer->table('cbb_games')->find(8363)->odds_data)->not->toBeNull()
        ->and($this->peer->table('command_heartbeats')->count())->toBe(0);
});

it('overrides pending NEXT RC with its own RR and holds the real global secondary-alias index gap', function () {
    $other = Game::factory()->create(['id' => 90000, 'home_team_id' => 135, 'away_team_id' => 31, 'espn_event_id' => '401999997', 'odds_api_event_id' => null]);
    $plan = $this->repair->inspect();
    $connection = DB::connection();
    $pdo = $connection->getPdo();
    $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
    expect($connection->selectOne('SELECT @@session.transaction_isolation isolation_level')->isolation_level)->toBe('REPEATABLE-READ');
    $original = $connection->getEventDispatcher();
    $dispatcher = clone $original;
    $checked = false;
    $dispatcher->listen(QueryExecuted::class, function (QueryExecuted $event) use (&$checked, $pdo, $other) {
        if ($checked || $event->connection !== DB::connection() || ! str_contains(strtolower($event->sql), 'select id from cbb_games where odds_api_event_id=') || ! str_contains(strtolower($event->sql), 'for update')) {
            return;
        }
        $checked = true;
        $rows = $pdo->query("SELECT t.ISOLATION_LEVEL,t.AUTOCOMMIT FROM performance_schema.events_transactions_current t JOIN performance_schema.threads c ON c.THREAD_ID=t.THREAD_ID WHERE c.PROCESSLIST_ID=CONNECTION_ID() AND t.STATE='ACTIVE' AND t.END_EVENT_ID IS NULL")->fetchAll(PDO::FETCH_ASSOC);
        expect($rows)->toHaveCount(1)->and($rows[0]['ISOLATION_LEVEL'])->toBe('REPEATABLE READ')->and($rows[0]['AUTOCOMMIT'])->toBe('NO');
        $blocked = false;
        try {
            $this->peer->table('cbb_games')->where('id', $other->id)->update(['odds_api_event_id' => config('cbb_secondary_identity_repair.provider_event_id')]);
        } catch (QueryException $error) {
            $blocked = (int) ($error->errorInfo[1] ?? 0) === 1205;
        }
        expect($blocked)->toBeTrue();
    });
    $connection->setEventDispatcher($dispatcher);
    try {
        expect($this->repair->apply($plan, $plan['fingerprint'])['outcome'])->toBe('applied')->and($checked)->toBeTrue();
    } finally {
        $connection->setEventDispatcher($original);
    }
    expect($this->peer->table('cbb_games')->find(90000)->odds_api_event_id)->toBeNull();
});

it('discards only the captured owner when BEGIN refuses after the owned NEXT pin', function () {
    $plan = $this->repair->inspect();
    $connection = DB::connection();
    $captured = $connection->getPdo();
    $connection->beforeStartingTransaction(function () {
        throw new RuntimeException('Synthetic BEGIN refusal');
    });
    try {
        expect(fn () => $this->repair->apply($plan, $plan['fingerprint']))->toThrow(RuntimeException::class)
            ->and($captured->inTransaction())->toBeFalse()->and($connection->getRawPdo())->toBeNull()
            ->and($captured->query('SELECT odds_data FROM cbb_games WHERE id=8363')->fetchColumn())->not->toBeNull()
            ->and((int) $captured->query('SELECT COUNT(*) FROM command_heartbeats')->fetchColumn())->toBe(0);
    } finally {
        // Explicit new test owner; no operator reconnect, rearm, reset, or data cleanup.
        DB::purge();
    }
});

it('refuses an actual RC transaction rearmed by a caller beforeStarting callback despite an RR session default', function () {
    $plan = $this->repair->inspect();
    $connection = DB::connection();
    $pdo = $connection->getPdo();
    $connection->beforeStartingTransaction(function () use ($pdo) {
        $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
    });
    try {
        expect(fn () => $this->repair->apply($plan, $plan['fingerprint']))->toThrow(RuntimeException::class, 'Actual active transaction is not owned repeatable read')
            ->and($pdo->inTransaction())->toBeFalse()
            ->and($connection->table('cbb_games')->find(8363)->odds_data)->not->toBeNull()
            ->and($connection->table('command_heartbeats')->count())->toBe(0);
    } finally {
        DB::purge();
    }
});

it('leaves a different logical RR transaction on the same physical PDO active and untouched after an unsupported early commit', function () {
    Team::factory()->create(['id' => 99999, 'espn_id' => '999999', 'mascot' => 'before-marker']);
    $plan = $this->repair->inspect();
    $connection = DB::connection();
    $pdo = $connection->getPdo();
    $original = $connection->getEventDispatcher();
    $dispatcher = clone $original;
    $dispatcher->listen(TransactionCommitting::class, function () use ($pdo) {
        $pdo->commit();
        $pdo->beginTransaction();
        $pdo->exec("UPDATE cbb_teams SET mascot='foreign-marker' WHERE id=99999");
    });
    $connection->setEventDispatcher($dispatcher);
    try {
        expect(fn () => $this->repair->apply($plan, $plan['fingerprint']))->toThrow(RuntimeException::class, 'Commit acknowledgement uncertain');
        expect($connection->getRawPdo())->toBe($pdo)->and($pdo->inTransaction())->toBeTrue()
            ->and($pdo->query('SELECT mascot FROM cbb_teams WHERE id=99999')->fetchColumn())->toBe('foreign-marker')
            ->and($this->peer->table('cbb_teams')->find(99999)->mascot)->toBe('before-marker')
            ->and($this->peer->table('cbb_games')->find(8363)->odds_data)->toBeNull()
            ->and((int) $this->peer->table('sport_event_provider_mappings')->find(32073)->sport_event_id)->toBe(16383)
            ->and($this->peer->table('command_heartbeats')->count())->toBe(1);
    } finally {
        $connection->setEventDispatcher($original);
        // This new logical transaction belongs to the test caller, not the repair operator.
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $connection->setPdo($pdo);
    }
});
