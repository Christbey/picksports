<?php

use App\Models\CFB\GameDataCheck;
use App\Models\ProviderSourceFile;
use App\Services\CFB\Data\CfbFinalTeamRepair;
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
    config(['database.connections.team_repair_peer' => $connection->getConfig()]);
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
