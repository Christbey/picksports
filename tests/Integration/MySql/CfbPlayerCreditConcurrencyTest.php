<?php

use App\Models\CFB\GameDataCheck;
use App\Models\CFB\Player;
use App\Models\CFB\SourceAssessmentRevision;
use App\Models\ProviderSourceFile;
use App\Services\CFB\Data\CfbOfficialPlayerCreditRepair;
use App\Services\CFB\Data\CfbSourceRevision;
use App\Services\CFB\Data\PlayerCredit\Inspection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\DB;
use Tests\StandaloneEloTestCase;
use Tests\Support\TestDatabaseSafety;

uses(StandaloneEloTestCase::class);
require_once __DIR__.'/../../Support/CfbPlayerCreditFixtures.php';

it('qualifies owned native outer commit rollback contention exact retry and stale preimage refusal', function () {
    $connection = DB::connection();
    TestDatabaseSafety::assertSafe(config()->all(), app()->configurationIsCached(), Env::get('PICKSPORTS_TEST_MYSQL_DATABASE'), Env::get('PICKSPORTS_TEST_MYSQL_SOCKET'));
    expect(app()->environment())->toBe('testing')->and($connection->getDriverName())->toBe('mysql')
        ->and($connection->transactionLevel())->toBe(0)->and($connection->getPdo()->inTransaction())->toBeFalse();
    $physical = (array) $connection->selectOne('SELECT @@server_uuid AS uuid,DATABASE() AS db,CURRENT_USER() AS account,@@transaction_isolation AS isolation_level');
    expect($physical['db'])->toBe($connection->getDatabaseName())->and($physical['isolation_level'])->toBe('REPEATABLE-READ');
    config(['cfb_player_credit_corrections.synthetic_native_target' => ['database' => $physical['db'], 'uuid' => $physical['uuid'], 'account' => $physical['account'], 'port' => $connection->getConfig('port')]]);
    [$game,$proposal] = creditInspectionFixture('cfb7045');
    config(['cfb_player_credit_corrections.cases.'.$game->espn_event_id.'.official_sha256' => $proposal['official_sha256'],
        'cfb_player_credit_corrections.cases.'.$game->espn_event_id.'.packet_sha256' => $proposal['packet_sha256']]);
    config(['database.connections.credit_peer' => config('database.connections.mysql')]);
    $peer = DB::connection('credit_peer');
    expect($peer->getPdo())->not->toBe($connection->getPdo());
    $repair = app(CfbOfficialPlayerCreditRepair::class);
    $plan = $repair->inspect($game, $proposal);
    $before = app(Inspection::class)->cohort($game);
    $files = ProviderSourceFile::count();
    // A genuinely independent connection owns the cooperating Game fence and the source row.
    $peer->beginTransaction();
    $peer->table('cfb_games')->where('id', $game->id)->lockForUpdate()->first();
    $peer->table('cfb_game_data_checks')->where('id', $proposal['raw_check_id'])->lockForUpdate()->first();
    $connection->statement('SET SESSION innodb_lock_wait_timeout=1');
    try {
        expect(fn () => $repair->qualifySyntheticApply($game, $proposal, $plan['fingerprint']))->toThrow(QueryException::class);
        expect(app(Inspection::class)->cohort($game))->toBe($before)->and(ProviderSourceFile::count())->toBe($files);
    } finally {
        $peer->rollBack();
    }
    // An accepted-receipt insertion failure rolls back all field and provenance SQL.
    $original = $connection->getEventDispatcher();
    $dispatcher = clone $original;
    $dispatcher->listen(QueryExecuted::class, function ($event) {
        if (str_starts_with(strtolower($event->sql), 'insert into `cfb_source_assessment_revisions`') && in_array('acceptance_transition', $event->bindings, true)) {
            throw new RuntimeException('Native acceptance failure');
        }
    });
    $connection->setEventDispatcher($dispatcher);
    try {
        expect(fn () => $repair->qualifySyntheticApply($game, $proposal, $plan['fingerprint']))->toThrow(RuntimeException::class, 'Native acceptance failure');
    } finally {
        $connection->setEventDispatcher($original);
    }
    expect($peer->table('cfb_player_stats')->where('game_id', $game->id)->value('passing_yards'))->toBe(3)
        ->and($peer->table('cfb_game_data_checks')->where('component', 'player_credit')->count())->toBe(0);
    $dispatcher = clone $original;
    $drifted = false;
    $dispatcher->listen(QueryExecuted::class, function ($event) use (&$drifted, $connection, $game) {
        if (! $drifted && str_starts_with(strtolower($event->sql), 'update `cfb_player_stats`')) {
            $drifted = true;
            $connection->table('cfb_player_stats')->where('game_id', $game->id)->update(['rushing_yards' => 9]);
        }
    });
    $connection->setEventDispatcher($dispatcher);
    try {
        expect(fn () => $repair->qualifySyntheticApply($game, $proposal, $plan['fingerprint']))->toThrow(RuntimeException::class, 'Whole-cohort postimage drift');
    } finally {
        $connection->setEventDispatcher($original);
    }
    expect($drifted)->toBeTrue()->and($peer->table('cfb_player_stats')->where('game_id', $game->id)->value('rushing_yards'))->toBeNull();
    $modelOriginal = Player::getEventDispatcher();
    $modelDispatcher = clone $modelOriginal;
    $lateReads = 0;
    $lateDrift = false;
    $modelDispatcher->listen('eloquent.retrieved: '.Player::class, function ($player) use ($game, &$lateReads, &$lateDrift) {
        if (! $lateDrift && $player->id === 12842 && GameDataCheck::where('component', 'player_credit')->whereNotNull('accepted_at')->exists()) {
            if (++$lateReads <= 5) {
                return;
            }
            $lateDrift = true;
            DB::table('cfb_player_stats')->where('game_id', $game->id)->update(['rushing_yards' => 99]);
        }
    });
    Player::setEventDispatcher($modelDispatcher);
    try {
        expect(fn () => $repair->qualifySyntheticApply($game, $proposal, $plan['fingerprint']))->toThrow(RuntimeException::class, 'Atomic effective receipt did not qualify');
    } finally {
        Player::setEventDispatcher($modelOriginal);
    }
    expect($lateDrift)->toBeTrue()->and($peer->table('cfb_player_stats')->where('game_id', $game->id)->value('rushing_yards'))->toBeNull();
    // Committed peer drift is not masked by a previously inspected fingerprint.
    $peer->table('cfb_player_stats')->where('game_id', $game->id)->update(['rushing_yards' => 8]);
    expect(fn () => $repair->qualifySyntheticApply($game, $proposal, $plan['fingerprint']))->toThrow(RuntimeException::class, 'preimage differs');
    $peer->table('cfb_player_stats')->where('game_id', $game->id)->update(['rushing_yards' => null]);
    expect($repair->qualifySyntheticApply($game, $proposal, $plan['fingerprint'])['outcome'])->toBe('applied');
    expect($connection->transactionLevel())->toBe(0)->and($connection->getPdo()->inTransaction())->toBeFalse()
        ->and($peer->table('cfb_player_stats')->where('game_id', $game->id)->value('passing_yards'))->toBeNull()
        ->and($peer->table('cfb_source_assessment_revisions')->where('evidence_kind', 'acceptance_transition')->count())->toBe(1);
    $receipts = SourceAssessmentRevision::count();
    $files = ProviderSourceFile::count();
    expect($repair->qualifySyntheticApply($game, $proposal, $plan['fingerprint'])['outcome'])->toBe('qualified_retained')
        ->and(SourceAssessmentRevision::count())->toBe($receipts)->and(ProviderSourceFile::count())->toBe($files);
    $connection->beginTransaction();
    try {
        expect(fn () => $repair->qualifySyntheticApply($game, $proposal, $plan['fingerprint']))->toThrow(RuntimeException::class, 'own the outer transaction');
    } finally {
        $connection->rollBack();
    }
    app(CfbSourceRevision::class)->record($game, 'boxscore', ['new_unknown_family' => true],
        ['state' => 'partial', 'discrepancies' => ['unknown'], 'evidence' => []], validatorVersion: 'next-family');
    expect($repair->currentProof($game))->toBeNull();
    DB::purge('credit_peer');
});
