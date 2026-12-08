<?php

use App\Models\CFB\Game;
use App\Models\CFB\GameDataCheck;
use App\Models\ProviderSourceFile;
use App\Services\CFB\Data\CfbFinalTeamRepair;
use App\Services\CFB\Data\CfbSourceRevision;
use App\Services\CFB\Data\PlayerCredit\Inspection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\DB;
use Tests\StandaloneEloTestCase;
use Tests\Support\TestDatabaseSafety;

uses(StandaloneEloTestCase::class);
require_once __DIR__.'/../../Support/CfbTeamRepairFixtures.php';

it('qualifies native exact thirty-field outer commit contention rollback stale preimage and retry from an independent connection', function () {
    TestDatabaseSafety::assertSafe(config()->all(), app()->configurationIsCached(), Env::get('PICKSPORTS_TEST_MYSQL_DATABASE'), Env::get('PICKSPORTS_TEST_MYSQL_SOCKET'));
    $connection = DB::connection();
    expect($connection->getDriverName())->toBe('mysql')->and($connection->transactionLevel())->toBe(0);
    expect($connection->selectOne('SELECT @@transaction_isolation AS mode')->mode)->toBe('REPEATABLE-READ');
    [$game] = teamRepairFixture();
    config(['database.connections.team_repair_peer' => array_diff_key($connection->getConfig(), ['name' => true])]);
    $peer = DB::connection('team_repair_peer');
    expect($peer->getPdo())->not->toBe($connection->getPdo());
    $repair = app(CfbFinalTeamRepair::class);
    $reference = config('cfb_team_repairs.401874049.review_reference');
    $plan = $repair->inspect($game, $reference);
    $before = app(Inspection::class)->teamCohort($game);
    $files = ProviderSourceFile::count();
    $peer->beginTransaction();
    $peer->table('cfb_games')->where('id', 7045)->lockForUpdate()->first();
    $connection->statement('SET SESSION innodb_lock_wait_timeout=1');
    try {
        expect(fn () => $repair->applyForOperator($game, $plan, $plan['fingerprint']))->toThrow(QueryException::class)
            ->and(app(Inspection::class)->teamCohort($game))->toBe($before)->and(ProviderSourceFile::count())->toBe($files);
    } finally {
        $peer->rollBack();
    }
    $original = $connection->getEventDispatcher();
    $dispatcher = clone $original;
    $dispatcher->listen(QueryExecuted::class, function ($event) {
        if (str_starts_with(strtolower($event->sql), 'insert into `cfb_source_assessment_revisions`') && in_array('acceptance_transition', $event->bindings, true)) {
            throw new RuntimeException('Native team acceptance failure');
        }
    });
    $connection->setEventDispatcher($dispatcher);
    try {
        expect(fn () => $repair->applyForOperator($game, $plan, $plan['fingerprint']))->toThrow(RuntimeException::class, 'Native team acceptance failure');
    } finally {
        $connection->setEventDispatcher($original);
    }
    expect($peer->table('cfb_team_stats')->where('game_id', 7045)->where('team_id', 114)->value('total_yards'))->toBe(132)
        ->and($peer->table('cfb_game_data_checks')->where('component', 'team_repair')->count())->toBe(0)
        ->and(ProviderSourceFile::count())->toBe($files);
    // Committed peer drift in a field outside the30 operations invalidates the reviewed whole preimage.
    $peer->table('cfb_team_stats')->where('game_id', 7045)->where('team_id', 114)->update(['fumbles' => 0]);
    expect(fn () => $repair->applyForOperator($game, $plan, $plan['fingerprint']))->toThrow(RuntimeException::class);
    $peer->table('cfb_team_stats')->where('game_id', 7045)->where('team_id', 114)->update(['fumbles' => null]);
    expect($repair->applyForOperator($game, $plan, $plan['fingerprint'])['fields_written'])->toBe(30)
        ->and($peer->table('cfb_team_stats')->where('game_id', 7045)->where('team_id', 114)->value('total_yards'))->toBe(290)
        ->and($peer->table('cfb_team_stats')->where('game_id', 7045)->where('team_id', 547)->value('sacks_allowed'))->toBe(3)
        ->and($peer->table('cfb_player_stats')->where('game_id', 7045)->value('passing_yards'))->toBe(3);
    $count = ProviderSourceFile::count();
    expect($repair->applyForOperator($game, $plan, $plan['fingerprint'])['rows_written'])->toBe(0)
        ->and(ProviderSourceFile::count())->toBe($count)->and(GameDataCheck::where('component', 'team_repair')->count())->toBe(1)
        ->and($connection->transactionLevel())->toBe(0)->and($connection->getPdo()->inTransaction())->toBeFalse();
    $connection->beginTransaction();
    try {
        expect(fn () => $repair->applyForOperator($game, $plan, $plan['fingerprint']))->toThrow(RuntimeException::class, 'own outer transaction');
    } finally {
        $connection->rollBack();
        DB::purge('team_repair_peer');
    }
});

it('blocks the actual source head writer behind the repair game lock and separates later equivalent readback', function () {
    TestDatabaseSafety::assertSafe(config()->all(), app()->configurationIsCached(), Env::get('PICKSPORTS_TEST_MYSQL_DATABASE'), Env::get('PICKSPORTS_TEST_MYSQL_SOCKET'));
    [$game, $anchor, $payload] = teamRepairFixture();
    $connection = $game->getConnection();
    config(['database.connections.team_repair_peer' => array_diff_key($connection->getConfig(), ['name' => true])]);
    $peer = DB::connection('team_repair_peer');
    $peer->statement('SET SESSION innodb_lock_wait_timeout=1');
    $peerGame = Game::on('team_repair_peer')->findOrFail(7045);
    expect($peerGame->getConnection()->getPdo())->toBe($peer->getPdo())->not->toBe($connection->getPdo());
    $repair = app(CfbFinalTeamRepair::class);
    $plan = $repair->inspect($game, config('cfb_team_repairs.401874049.review_reference'));
    $original = $connection->getEventDispatcher();
    $dispatcher = clone $original;
    $attempted = false;
    $blocked = false;
    $dispatcher->listen(QueryExecuted::class, function ($event) use (&$attempted, &$blocked, $peerGame, $payload, $connection) {
        if (! $attempted && $event->connection === $connection && $connection->transactionLevel() === 1 && $connection->getPdo()->inTransaction() && str_contains(strtolower($event->sql), '`cfb_team_stats`') && str_contains(strtolower($event->sql), 'for update')) {
            $attempted = true;
            try {
                app(CfbSourceRevision::class)->record($peerGame, 'boxscore', [...$payload, 'synthetic_nonteam_revision' => 'peer blocked'], ['state' => 'complete', 'discrepancies' => [], 'evidence' => []]);
            } catch (QueryException $e) {
                $blocked = (int) ($e->errorInfo[1] ?? 0) === 1205;
            }
        }
    });
    $connection->setEventDispatcher($dispatcher);
    try {
        expect($repair->applyForOperator($game, $plan, $plan['fingerprint'])['fields_written'])->toBe(30);
    } finally {
        $connection->setEventDispatcher($original);
    }
    expect($attempted)->toBeTrue()->and($blocked)->toBeTrue()->and($peer->transactionLevel())->toBe(0);
    $executed = $repair->currentProof($game);
    $later = app(CfbSourceRevision::class)->record($peerGame, 'boxscore', [...$payload, 'synthetic_nonteam_revision' => 'peer after commit'], ['state' => 'complete', 'discrepancies' => [], 'evidence' => []]);
    $proof = $repair->currentProof($game);
    expect($proof)->not->toBeNull()->and($proof['execution_fingerprint'])->toBe($executed['execution_fingerprint'])
        ->and($proof['receipt_id'])->toBe($executed['receipt_id'])->and($proof['document'])->toBe($executed['document'])
        ->and($proof['current_equivalence']['current_observation']['check_id'])->toBe($later->id)
        ->and($proof['document']['source']['raw']['check_id'])->toBe($anchor->id);
    expect(fn () => $repair->applyForOperator($game, $plan, $plan['fingerprint']))->toThrow(RuntimeException::class);
    DB::purge('team_repair_peer');
});

it('refuses a replaced physical PDO after locked reads before any team CAS and rolls back the captured owner', function () {
    TestDatabaseSafety::assertSafe(config()->all(), app()->configurationIsCached(), Env::get('PICKSPORTS_TEST_MYSQL_DATABASE'), Env::get('PICKSPORTS_TEST_MYSQL_SOCKET'));
    [$game] = teamRepairFixture();
    $connection = $game->getConnection();
    $owner = $connection->getPdo();
    config(['database.connections.team_repair_peer' => array_diff_key($connection->getConfig(), ['name' => true])]);
    $peer = DB::connection('team_repair_peer');
    $other = $peer->getPdo();
    $before = $peer->table('cfb_team_stats')->where('game_id', 7045)->orderBy('id')->get()->toArray();
    $repair = app(CfbFinalTeamRepair::class);
    $plan = $repair->inspect($game, config('cfb_team_repairs.401874049.review_reference'));
    $original = $connection->getEventDispatcher();
    $dispatcher = clone $original;
    $swapped = false;
    $dispatcher->listen(QueryExecuted::class, function ($event) use ($connection, $other, &$swapped) {
        if (! $swapped && $event->connection === $connection && $connection->transactionLevel() === 1 && $connection->getPdo()->inTransaction() && str_contains(strtolower($event->sql), '`cfb_team_stats`') && str_contains(strtolower($event->sql), 'for update')) {
            $swapped = true;
            $connection->setPdo($other)->setReadPdo($other);
        }
    });
    $connection->setEventDispatcher($dispatcher);
    try {
        expect(fn () => $repair->applyForOperator($game, $plan, $plan['fingerprint']))->toThrow(RuntimeException::class);
        expect($swapped)->toBeTrue()->and($owner->inTransaction())->toBeFalse()
            ->and($connection->getRawPdo())->toBeNull()->and($connection->transactionLevel())->toBe(0)
            ->and($peer->table('cfb_team_stats')->where('game_id', 7045)->orderBy('id')->get()->toArray())->toEqual($before)
            ->and($peer->table('cfb_game_data_checks')->where('component', 'team_repair')->count())->toBe(0);
    } finally {
        $connection->setEventDispatcher($original);
        $connection->setPdo($owner)->setReadPdo($owner);
        DB::purge('team_repair_peer');
    }
});
