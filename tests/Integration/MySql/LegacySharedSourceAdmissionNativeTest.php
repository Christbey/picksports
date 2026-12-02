<?php

use App\Exceptions\EloAdmissionRefused;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\QueryException;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\StandaloneEloTestCase;
use Tests\Support\TestDatabaseSafety;

uses(StandaloneEloTestCase::class);

function sharedLegacyNativeFixture(string $sport): array
{
    TestDatabaseSafety::assertSafe(config()->all(), app()->configurationIsCached(), Env::get('PICKSPORTS_TEST_MYSQL_DATABASE'), Env::get('PICKSPORTS_TEST_MYSQL_SOCKET'));
    expect(DB::connection()->getDriverName())->toBe('mysql');
    Http::preventStrayRequests();
    config(['elo_integrity.enabled' => false]);
    $namespace = strtoupper($sport);
    $team = 'App\\Models\\'.$namespace.'\\Team';
    $game = 'App\\Models\\'.$namespace.'\\Game';
    $action = 'App\\Actions\\'.$namespace.'\\CalculateElo';
    // WNBA's intentional first-Team publication anchor is disjoint from both FK parents below.
    $anchor = $team::factory()->create(['elo_rating' => 1500]);
    $teams = $team::factory()->count(4)->create(['elo_rating' => 1500]);
    $target = $game::factory()->create(['home_team_id' => $teams[0]->id, 'away_team_id' => $teams[1]->id,
        'season' => 2026, 'season_type' => 2, 'status' => 'STATUS_FINAL',
        'game_date' => '2026-06-16', 'game_time' => '18:00:00', 'home_score' => 20, 'away_score' => 10]);
    $payload = $game::factory()->make(['home_team_id' => $teams[0]->id, 'away_team_id' => $teams[1]->id,
        'season' => 2026, 'season_type' => 2, 'status' => 'STATUS_FINAL',
        'game_date' => '2026-06-15', 'game_time' => '18:00:00', 'home_score' => 19, 'away_score' => 10])->getAttributes();
    unset($payload['id']);
    $connection = DB::connection();
    config(['database.connections.shared_legacy_peer' => config('database.connections.'.config('database.default'))]);
    $peer = DB::connection('shared_legacy_peer');
    expect($peer->getPdo())->not->toBe($connection->getPdo());
    $peer->statement('SET SESSION innodb_lock_wait_timeout = 1');
    $peer->statement('SET SESSION lock_wait_timeout = 2');

    return compact('connection', 'peer', 'anchor', 'teams', 'target', 'payload', 'team', 'game', 'action');
}

function sharedLegacyNativeRows(array $fixture): array
{
    $result = [];
    $result['target'] = (array) $fixture['connection']->table($fixture['target']->getTable())->where('id', $fixture['target']->id)->first();
    $sport = str_starts_with($fixture['target']->getTable(), 'wnba_') ? 'wnba' : 'nba';
    foreach ([$sport.'_teams', $sport.'_elo_ratings', 'sport_elo_entity_heads', 'sport_elo_season_initializations'] as $table) {
        $rows = $fixture['connection']->table($table)->orderBy('id')->limit(101)->get();
        if ($rows->count() > 100) {
            throw new RuntimeException('Synthetic shared-native state exceeded bound.');
        }
        $result[$table] = $rows->map(fn ($row) => (array) $row)->all();
    }

    return $result;
}

it('holds shared source fences at participant checkpoints while a peer owns both FK parents', function (string $sport, string $side): void {
    $fixture = sharedLegacyNativeFixture($sport);
    extract($fixture);
    // Disjoint other participant avoids direct same-key overlap. Earlier next-key locks may still contribute;
    // this tests combined held source fences at each checkpoint, not isolated optimizer-specific causality.
    $payload[$side === 'home' ? 'away_team_id' : 'home_team_id'] = $teams[2]->id;
    $pdo = $connection->getPdo();
    $dispatcher = $connection->getEventDispatcher();
    $connection->setEventDispatcher(clone $dispatcher);
    $hits = 0;
    $parents = 0;
    $lockError = null;
    $sentinel = new RuntimeException('synthetic-shared-predicate-complete');
    $connection->listen(function (QueryExecuted $event) use ($connection, $peer, $target, $team, $side, $payload, &$hits, &$parents, &$lockError, $sentinel): void {
        $sql = strtolower($event->sql);
        if ($event->connection !== $connection || $hits !== 0 || ! str_contains($sql, 'for update')
            || ! str_contains($sql, 'from `'.$target->getTable().'`') || ! str_contains($sql, '`'.$side.'_team_id` in')) {
            return;
        }
        $hits++;
        $peer->beginTransaction();
        try {
            // Successful parent locks prove the challenged INSERT is not merely blocked by FK parent locks.
            $parents = $peer->table((new $team)->getTable())->whereIn('id', [$payload['home_team_id'], $payload['away_team_id']])->orderBy('id')->lockForUpdate()->get(['id'])->count();
            try {
                $peer->table($target->getTable())->insert($payload);
            } catch (QueryException $error) {
                $lockError = (int) ($error->errorInfo[1] ?? 0);
            }
        } finally {
            $peer->rollBack();
        }
        expect($parents)->toBe(2)->and($lockError)->toBe(1205);
        // Abort from the real calculator source-lock phase before any publication.
        throw $sentinel;
    });
    $caught = null;
    try {
        try {
            app($action)->execute($target);
        } catch (Throwable $error) {
            $caught = $error;
        } finally {
            $connection->setEventDispatcher($dispatcher);
        }
        expect($caught)->toBe($sentinel)->and($hits)->toBe(1)->and($parents)->toBe(2)->and($lockError)->toBe(1205)
            ->and($connection->transactionLevel())->toBe(0)->and($pdo->inTransaction())->toBeFalse();
        expect($peer->table($target->getTable())->insert($payload))->toBeTrue();
    } finally {
        $connection->setEventDispatcher($dispatcher);
        while ($peer->transactionLevel() > 0) {
            $peer->rollBack();
        }
        DB::purge('shared_legacy_peer');
    }
})->with(['NBA home predicate' => ['nba', 'home'], 'NBA away predicate' => ['nba', 'away'],
    'WNBA home predicate' => ['wnba', 'home'], 'WNBA away predicate' => ['wnba', 'away']]);

it('discovers a predecessor committed after its owned repeatable read snapshot began', function (string $sport): void {
    $fixture = sharedLegacyNativeFixture($sport);
    extract($fixture);
    $before = sharedLegacyNativeRows($fixture);
    $pdo = $connection->getPdo();
    $dispatcher = $connection->getEventDispatcher();
    $owned = clone $dispatcher;
    $connection->setEventDispatcher($owned);
    $hits = 0;
    $inserted = null;
    $owned->listen(TransactionBeginning::class, function (TransactionBeginning $event) use ($connection, $pdo, $target, $peer, $payload, &$hits, &$inserted): void {
        if ($event->connection !== $connection || $hits !== 0) {
            return;
        }
        $hits++;
        expect($connection->transactionLevel())->toBe(1)->and($connection->getRawPdo())->toBe($pdo)->and($pdo->inTransaction())->toBeTrue();
        expect($connection->table($target->getTable())->where('id', $target->id)->value('id'))->toBe($target->id);
        $inserted = $peer->table($target->getTable())->insertGetId($payload);
        // Plain RR snapshot stays old; the following admission must use current predicate locks.
        expect($connection->table($target->getTable())->where('id', $inserted)->exists())->toBeFalse();
    });
    $caught = null;
    try {
        try {
            app($action)->execute($target);
        } catch (EloAdmissionRefused $error) {
            $caught = $error;
        } finally {
            $connection->setEventDispatcher($dispatcher);
        }
        expect($hits)->toBe(1)->and($inserted)->not->toBeNull()
            ->and($caught?->reason)->toBe('legacy_unrecorded_predecessor_requires_cutover')
            ->and(sharedLegacyNativeRows($fixture))->toBe($before)
            ->and($connection->transactionLevel())->toBe(0)->and($pdo->inTransaction())->toBeFalse()
            ->and($peer->table($target->getTable())->where('id', $inserted)->exists())->toBeTrue();
    } finally {
        $connection->setEventDispatcher($dispatcher);
        DB::purge('shared_legacy_peer');
    }
})->with(['NBA shared calculator' => 'nba', 'WNBA publication calculator' => 'wnba']);

it('refuses shared initial admission under unsupported read committed isolation before publishing', function (string $sport): void {
    $fixture = sharedLegacyNativeFixture($sport);
    extract($fixture);
    $before = sharedLegacyNativeRows($fixture);
    $pdo = $connection->getPdo();
    expect($connection->selectOne('SELECT @@transaction_isolation AS value', [], false)->value)->toBe('REPEATABLE-READ');
    $connection->statement('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
    $caught = null;
    try {
        try {
            app($action)->execute($target);
        } catch (EloAdmissionRefused $error) {
            $caught = $error;
        }
        expect($caught?->reason)->toBe('legacy_source_repeatable_read_required')
            ->and(sharedLegacyNativeRows($fixture))->toBe($before)
            ->and($connection->transactionLevel())->toBe(0)->and($pdo->inTransaction())->toBeFalse();
    } finally {
        if ($connection->transactionLevel() !== 0 || $pdo->inTransaction()) {
            throw new RuntimeException('Owned admission failed to release before restoring disposable isolation.');
        }
        $connection->statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        DB::purge('shared_legacy_peer');
    }
})->with(['NBA shared calculator' => 'nba', 'WNBA publication calculator' => 'wnba']);
