<?php

use App\Exceptions\EloAdmissionRefused;
use App\Models\MLB\Game;
use App\Models\MLB\Player;
use App\Models\MLB\PlayerStat;
use App\Models\MLB\Team;
use App\Services\Sports\Elo\EloLegacySourceAdmission;
use App\Services\Sports\Elo\MlbLegacySourceAdmission;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\StandaloneEloTestCase;
use Tests\Support\ObservedMlbGameFixture;
use Tests\Support\TestDatabaseSafety;

uses(StandaloneEloTestCase::class);

it('holds MLB predecessor predicates before entity FK locks can mask a competing source insert', function (bool $pitching): void {
    TestDatabaseSafety::assertSafe(config()->all(), app()->configurationIsCached(), Env::get('PICKSPORTS_TEST_MYSQL_DATABASE'), Env::get('PICKSPORTS_TEST_MYSQL_SOCKET'));
    expect(DB::connection()->getDriverName())->toBe('mysql');
    config(['elo_integrity.enabled' => false]);
    Http::preventStrayRequests();
    $connection = DB::connection();
    $pdo = $connection->getPdo();
    $teams = Team::factory()->count(4)->create(['elo_rating' => 1500]);
    $players = collect([$teams[0], $teams[1]])->map(fn (Team $team) => Player::factory()->pitcher()->create(['team_id' => $team->id, 'elo_rating' => 1500]));
    $target = Game::factory()->create(['home_team_id' => $teams[0]->id, 'away_team_id' => $teams[1]->id,
        'season' => 2026, 'season_type' => config('mlb.season.types.regular'),
        'status' => 'STATUS_SCHEDULED', 'home_score' => 0, 'away_score' => 3,
        'game_date' => '2026-06-16', 'game_time' => '18:00:00']);
    $target = ObservedMlbGameFixture::observe($target, CarbonImmutable::parse('2026-06-16T18:00:00Z'));
    $target->update(['status' => 'STATUS_FINAL']);
    foreach ([$teams[0], $teams[1]] as $side => $team) {
        PlayerStat::factory()->pitching()->create(['game_id' => $target->id, 'team_id' => $team->id,
            'player_id' => $players[$side]->id, 'innings_pitched' => 6.0]);
    }
    // This earlier Game is deliberately outside both participating Team predicates and has no shared-player stat yet.
    $earlier = Game::factory()->create(['home_team_id' => $teams[2]->id, 'away_team_id' => $teams[3]->id,
        'season' => 2026, 'season_type' => config('mlb.season.types.regular'),
        'status' => 'STATUS_SCHEDULED', 'home_score' => 1, 'away_score' => 0,
        'game_date' => '2026-06-15', 'game_time' => '18:00:00']);
    $earlier = ObservedMlbGameFixture::observe($earlier, CarbonImmutable::parse('2026-06-15T18:00:00Z'));
    $earlier->update(['status' => 'STATUS_FINAL']);
    $payload = $pitching
        ? PlayerStat::factory()->pitching()->make(['game_id' => $earlier->id, 'team_id' => $teams[2]->id,
            'player_id' => $players[0]->id, 'innings_pitched' => 6.0])->getAttributes()
        : Game::factory()->make(['home_team_id' => $teams[0]->id, 'away_team_id' => $teams[1]->id,
            'season' => 2026, 'season_type' => config('mlb.season.types.regular'),
            'status' => 'STATUS_FINAL', 'home_score' => 1, 'away_score' => 0,
            'game_date' => '2026-06-15', 'game_time' => '18:00:00'])->getAttributes();
    unset($payload['id']);
    $table = $pitching ? (new PlayerStat)->getTable() : (new Game)->getTable();
    config(['database.connections.legacy_source_peer' => config('database.connections.'.config('database.default'))]);
    $peer = DB::connection('legacy_source_peer');
    $peer->statement('SET SESSION innodb_lock_wait_timeout = 1');
    $peer->statement('SET SESSION lock_wait_timeout = 2');
    expect($peer->getPdo())->not->toBe($pdo);
    $dispatcher = $connection->getEventDispatcher();
    $connection->setEventDispatcher(clone $dispatcher);
    $hits = 0;
    $entityLocked = false;
    $lockError = null;
    $stage = 'before-source-fence';
    $connection->listen(function (QueryExecuted $event) use ($connection, $pitching, $peer, $payload, $table, $earlier, $players, &$hits, &$entityLocked, &$lockError, &$stage): void {
        if ($event->connection !== $connection || ! str_contains(strtolower($event->sql), 'for update')) {
            return;
        }
        $sql = strtolower($event->sql);
        if (str_contains($sql, '`mlb_teams`') || str_contains($sql, '`mlb_players`')) {
            $entityLocked = true;
        }
        $match = $pitching
            ? str_contains($sql, 'from `mlb_player_stats`') && str_contains($sql, '`player_id` in')
            : str_contains($sql, 'from `mlb_games`') && str_contains($sql, '`home_team_id` in');
        if (! $match || $hits !== 0) {
            return;
        }
        $hits++;
        expect($entityLocked)->toBeFalse();
        $peer->beginTransaction();
        try {
            if ($pitching) {
                // Own both FK parents first: the challenged INSERT cannot be waiting on their owner locks.
                $stage = 'peer-game-parent-lock';
                $peer->table((new Game)->getTable())->where('id', $earlier->id)->lockForUpdate()->first(['id']);
                $stage = 'peer-player-parent-lock';
                $peer->table((new Player)->getTable())->where('id', $players[0]->id)->lockForUpdate()->first(['id']);
            }
            try {
                $stage = 'peer-insert';
                $peer->table($table)->insert($payload);
            } catch (QueryException $error) {
                $lockError = (int) ($error->errorInfo[1] ?? 0);
                $stage = 'peer-insert-query-exception';
            }
        } finally {
            $peer->rollBack();
        }
    });
    $sentinel = new RuntimeException('synthetic-owned-rollback-after-predicate-check');
    $caught = null;
    try {
        try {
            $entry = app(EloLegacySourceAdmission::class);
            $entry->runOwned($connection, $pdo, function () use ($entry, $connection, $pdo, $target, $sentinel): array {
                $entry->lockGate($target, 'mlb', $connection, $pdo);
                app(MlbLegacySourceAdmission::class)->lockCurrent($target, $connection, $pdo);
                throw $sentinel;
            });
        } catch (Throwable $error) {
            $caught = $error;
        } finally {
            $connection->setEventDispatcher($dispatcher);
        }
        fwrite(STDERR, json_encode(['case' => $pitching ? 'pitcher-stat-predicate' : 'participant-game-predicate',
            'stage' => $stage, 'hits' => $hits, 'entity_locked' => $entityLocked, 'insert_error' => $lockError,
            'caught_class' => $caught === null ? null : $caught::class,
            'caught_reason' => $caught instanceof EloAdmissionRefused ? $caught->reason : null,
            'caught_message' => $caught === null ? null : substr($caught->getMessage(), 0, 1024),
            'caught_sqlstate' => $caught instanceof QueryException ? (string) ($caught->errorInfo[0] ?? '') : null,
            'caught_driver_code' => $caught instanceof QueryException ? (int) ($caught->errorInfo[1] ?? 0) : null,
            'owner_depth' => $connection->transactionLevel(), 'owner_active' => $pdo->inTransaction()], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE).PHP_EOL);
        expect($caught)->toBe($sentinel)->and($hits)->toBe(1)->and($entityLocked)->toBeFalse()
            ->and($lockError)->toBe(1205)->and($connection->transactionLevel())->toBe(0)->and($pdo->inTransaction())->toBeFalse();
        expect($peer->table($table)->insert($payload))->toBeTrue();
    } finally {
        $connection->setEventDispatcher($dispatcher);
        while ($peer->transactionLevel() > 0) {
            $peer->rollBack();
        }
        DB::purge('legacy_source_peer');
    }
})->with(['participant Game insert before Team locks' => false, 'starter-stat insert in unlocked disjoint Game before Player locks' => true]);
