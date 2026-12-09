<?php

use Illuminate\Database\Events\QueryExecuted;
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
