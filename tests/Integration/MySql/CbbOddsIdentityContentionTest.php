<?php

use App\Models\CBB\Game;
use App\Models\CBB\Team;
use App\Models\GameOddsSnapshot;
use App\Models\MarketQuote;
use App\Models\SportEvent;
use App\Services\CBB\CbbOddsWriteGuard;
use App\Services\Sports\Exceptions\SportEventIdentityConflict;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function () {
    expect(DB::connection()->getDriverName())->toBe('mysql');
    $this->artisan('migrate:fresh', ['--force' => true])->assertSuccessful();
    config(['database.connections.cbb_odds_peer' => config('database.connections.mysql')]);
    $this->event = SportEvent::factory()->create(['sport' => 'cbb']);
    $this->game = Game::factory()->create(['sport_event_id' => $this->event->id, 'espn_uid' => null,
        'home_team_id' => Team::factory(), 'away_team_id' => Team::factory(),
        'odds_api_event_id' => null, 'odds_data' => null, 'odds_updated_at' => null])->fresh();
});

afterEach(function () {
    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }
    DB::purge('cbb_odds_peer');
});

it('holds canonical and Game locks across its real local writer callback', function (string $table) {
    $main = DB::connection();
    $peer = DB::connection('cbb_odds_peer');
    expect($main->getPdo())->not->toBe($peer->getPdo());
    $peer->statement('SET SESSION innodb_lock_wait_timeout=1');
    $blocked = false;
    $id = $table === 'sport_events' ? $this->event->id : $this->game->id;
    app(CbbOddsWriteGuard::class)->persist($this->game, 'native-alias', function (Game $locked) use ($peer, $table, $id, &$blocked): array {
        try {
            $peer->transaction(fn () => $peer->table($table)->where('id', $id)->update(['updated_at' => now()->addMinute()]));
        } catch (QueryException $error) {
            $blocked = (int) ($error->errorInfo[1] ?? 0) === 1205;
        }
        $projection = ['odds_api_event_id' => 'native-alias', 'odds_data' => [], 'odds_updated_at' => now()->toImmutable()];
        $locked->update($projection);

        return $projection;
    });
    expect($blocked)->toBeTrue()->and($this->game->fresh()->odds_api_event_id)->toBe('native-alias');
})->with(['sport_events', 'cbb_games']);

it('allows at most one of two real RR writers to claim the same previously unmapped alias', function () {
    $otherEvent = SportEvent::factory()->create(['sport' => 'cbb']);
    $other = Game::factory()->create(['sport_event_id' => $otherEvent->id, 'espn_uid' => null,
        'home_team_id' => Team::factory(), 'away_team_id' => Team::factory(),
        'odds_api_event_id' => null, 'odds_data' => null, 'odds_updated_at' => null])->fresh();
    $ids = [$this->game->id, $other->id];
    $directory = sys_get_temp_dir().'/ps-cbb-odds-race-'.bin2hex(random_bytes(8));
    mkdir($directory, 0700);
    $processes = [];
    $template = <<<'CHILD'
<?php
require __AUTOLOAD__;
$app = require __BOOTSTRAP__;
$app->beforeBootstrapping(Illuminate\Foundation\Bootstrap\LoadConfiguration::class, function ($app) {
    if ($app->configurationIsCached()) throw new RuntimeException('cached config refused');
});
$app->afterBootstrapping(Illuminate\Foundation\Bootstrap\LoadConfiguration::class, function ($app) {
    Tests\Support\TestDatabaseSafety::assertSafe($app['config']->all(), false,
        Illuminate\Support\Env::get('PICKSPORTS_TEST_MYSQL_DATABASE'), Illuminate\Support\Env::get('PICKSPORTS_TEST_MYSQL_SOCKET'));
});
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
Illuminate\Support\Facades\Http::preventStrayRequests();
$directory = __DIRECTORY__;
$slot = __SLOT__;
$id = __GAME__;
$result = ['outcome' => 'refused'];
try {
    $connection = Illuminate\Support\Facades\DB::connection();
    if ($connection->getDriverName() !== 'mysql') throw new RuntimeException('native only');
    $connection->statement('SET SESSION innodb_lock_wait_timeout=5');
    // Standalone writer owns/pins its next transaction on the normal restricted account.
    $game = App\Models\CBB\Game::findOrFail($id);
    $result['connection_id'] = (int) $connection->selectOne('SELECT CONNECTION_ID() id')->id;
    file_put_contents($directory.'/started-'.$slot, '1');
    $deadline = microtime(true) + 10;
    while (! is_file($directory.'/started-'.(1 - $slot))) {
        if (microtime(true) > $deadline) throw new RuntimeException('peer did not start');
        usleep(10000);
    }
    app(App\Services\CBB\CbbOddsWriteGuard::class)->persist($game, 'concurrent-unmapped-alias', function ($locked) use ($directory, $slot) {
        file_put_contents($directory.'/admitted-'.$slot, '1');
        $deadline = microtime(true) + 10;
        while (! is_file($directory.'/release')) {
            if (microtime(true) > $deadline) throw new RuntimeException('release did not arrive');
            usleep(10000);
        }
        $event = ['id' => 'concurrent-unmapped-alias', 'home_team' => 'Home', 'away_team' => 'Away',
            'commence_time' => now('UTC')->addDay()->toIso8601String(),
            'bookmakers' => [['key' => 'synthetic', 'markets' => [['key' => 'spreads', 'outcomes' => [
                ['name' => 'Home', 'point' => -2.5, 'price' => -110], ['name' => 'Away', 'point' => 2.5, 'price' => -110],
            ]]]]]];
        $odds = app(App\Services\OddsApi\OddsApiService::class)->extractOddsData($event);
        app(App\Services\OddsApi\GameOddsSnapshotRecorder::class)->record('cbb', $locked, $event, $odds);
        $projection = ['odds_api_event_id' => $event['id'], 'odds_data' => $odds, 'odds_updated_at' => now()->toImmutable()];
        $locked->update($projection);
        return $projection;
    });
    $result['outcome'] = 'committed';
} catch (Throwable $error) {
    while (Illuminate\Support\Facades\DB::transactionLevel() > 0) Illuminate\Support\Facades\DB::rollBack();
    $result['exception_class'] = $error::class;
}
file_put_contents($directory.'/result-'.$slot, json_encode($result, JSON_THROW_ON_ERROR));
CHILD;
    try {
        foreach ($ids as $slot => $id) {
            $script = str_replace(['__AUTOLOAD__', '__BOOTSTRAP__', '__DIRECTORY__', '__SLOT__', '__GAME__'],
                [var_export(base_path('vendor/autoload.php'), true), var_export(base_path('bootstrap/app.php'), true), var_export($directory, true), (string) $slot, (string) $id], $template);
            $file = $directory.'/writer-'.$slot.'.php';
            file_put_contents($file, $script);
            chmod($file, 0600);
            $process = proc_open([PHP_BINARY, $file], [0 => ['pipe', 'r'], 1 => ['file', $directory.'/stdout-'.$slot, 'w'], 2 => ['file', $directory.'/stderr-'.$slot, 'w']], $pipes, base_path());
            expect(is_resource($process))->toBeTrue();
            fclose($pipes[0]);
            $processes[] = $process;
        }
        $deadline = microtime(true) + 10;
        while (! is_file($directory.'/started-0') || ! is_file($directory.'/started-1')
            || (! is_file($directory.'/admitted-0') && ! is_file($directory.'/admitted-1'))) {
            expect(microtime(true))->toBeLessThan($deadline);
            usleep(10000);
        }
        // Both independent standalone writers start before either write is released. A current
        // locking read may serialize the second writer; compatible gap locks may instead
        // meet at a deadlock. Either outcome must leave exactly one complete observation.
        usleep(200000);
        file_put_contents($directory.'/release', '1');
        foreach ($processes as $process) {
            expect(proc_close($process))->toBe(0);
        }
        $processes = [];
        $results = array_map(fn ($slot) => json_decode(file_get_contents($directory.'/result-'.$slot), true, 16, JSON_THROW_ON_ERROR), [0, 1]);
        $counts = array_count_values(array_column($results, 'outcome'));
        expect($results[0]['connection_id'])->not->toBe($results[1]['connection_id'])
            ->and($counts['committed'] ?? 0)->toBe(1)->and($counts['refused'] ?? 0)->toBe(1);
        expect(Game::whereIn('id', $ids)->where('odds_api_event_id', 'concurrent-unmapped-alias')->count())->toBe(1)
            ->and(GameOddsSnapshot::count())->toBe(1)->and(MarketQuote::count())->toBe(2)
            ->and(DB::table('sport_event_provider_mappings')->count())->toBe(0);
    } finally {
        file_put_contents($directory.'/release', '1');
        foreach ($processes as $process) {
            proc_close($process);
        }
        foreach (glob($directory.'/*') as $file) {
            unlink($file);
        }
        rmdir($directory);
    }
});

it('pins only its own next transaction while leaving the caller session default unchanged', function () {
    $connection = DB::connection();
    $pdo = $connection->getPdo();
    $original = $pdo->query('SELECT @@session.transaction_isolation')->fetchColumn();
    try {
        $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
        app(CbbOddsWriteGuard::class)->persist($this->game, 'own-rr', function (Game $game): array {
            $projection = ['odds_api_event_id' => 'own-rr', 'odds_data' => [], 'odds_updated_at' => now()->toImmutable()];
            $game->update($projection);

            return $projection;
        });
        expect($pdo->query('SELECT @@session.transaction_isolation')->fetchColumn())->toBe('READ-COMMITTED')
            ->and($connection->transactionLevel())->toBe(0)->and($pdo->inTransaction())->toBeFalse()
            ->and($this->game->fresh()->odds_api_event_id)->toBe('own-rr');
    } finally {
        $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL '.str_replace('-', ' ', $original));
    }
});

it('refuses inherited RC profile without touching the caller frame or observations', function (string $profile) {
    $connection = DB::connection();
    $pdo = $connection->getPdo();
    $original = $pdo->query('SELECT @@session.transaction_isolation')->fetchColumn();
    try {
        $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL '.($profile === 'RC' ? 'READ COMMITTED' : 'REPEATABLE READ'));
        if ($profile === 'pending-override') {
            $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        }
        $connection->beginTransaction();
        if ($profile !== 'unknown') {
            $connection->table('cbb_games')->where('id', $this->game->id)->lockForUpdate()->first();
        }
        expect(fn () => app(CbbOddsWriteGuard::class)->persist($this->game, 'not-written', fn () => throw new LogicException('writer must not run')))
            ->toThrow(SportEventIdentityConflict::class);
        expect($connection->transactionLevel())->toBe(1)->and($pdo->inTransaction())->toBeTrue()
            ->and(GameOddsSnapshot::count())->toBe(0)->and(MarketQuote::count())->toBe(0)
            ->and($connection->table('cbb_games')->where('id', $this->game->id)->value('odds_api_event_id'))->toBeNull();
        $connection->rollBack();
    } finally {
        if ($connection->transactionLevel() > 0) {
            $connection->rollBack();
        }
        $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL '.str_replace('-', ' ', $original));
    }
})->with(['RC', 'pending-override']);

it('attests an actual inherited RR transaction on the same normal CI writer PDO', function () {
    $connection = DB::connection();
    $pdo = $connection->getPdo();
    $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $connection->beginTransaction();
    $connection->table('cbb_games')->where('id', $this->game->id)->lockForUpdate()->first();
    app(CbbOddsWriteGuard::class)->persist($this->game, 'ambient-rr', function (Game $game): array {
        $projection = ['odds_api_event_id' => 'ambient-rr', 'odds_data' => [], 'odds_updated_at' => now()->toImmutable()];
        $game->update($projection);

        return $projection;
    });
    expect($connection->getPdo())->toBe($pdo)->and($connection->transactionLevel())->toBe(1)
        ->and($pdo->inTransaction())->toBeTrue()
        ->and($connection->table('cbb_games')->where('id', $this->game->id)->value('odds_api_event_id'))->toBe('ambient-rr');
    $connection->rollBack();
    expect($this->game->fresh()->odds_api_event_id)->toBeNull();
});

it('fails closed for an absent or inaccessible synthetic inherited witness without exposing its error', function (bool $denied) {
    // This tests only the refusal branch, not physical transaction attestation.
    $pdo = Mockery::mock(PDO::class);
    if ($denied) {
        $pdo->shouldReceive('query')->once()->andThrow(new PDOException('sensitive synthetic metadata denial'));
    } else {
        $statement = Mockery::mock(PDOStatement::class);
        $statement->shouldReceive('fetchAll')->once()->with(PDO::FETCH_ASSOC)->andReturn([]);
        $statement->shouldReceive('closeCursor')->once();
        $pdo->shouldReceive('query')->once()->andReturn($statement);
    }
    $method = new ReflectionMethod(CbbOddsWriteGuard::class, 'isolation');
    expect(fn () => $method->invoke(app(CbbOddsWriteGuard::class), DB::connection(), $pdo, 1))
        ->toThrow(SportEventIdentityConflict::class, $denied ? 'isolation_unavailable' : 'isolation_unsupported');
    expect(GameOddsSnapshot::count())->toBe(0)->and(MarketQuote::count())->toBe(0)->and(DB::transactionLevel())->toBe(0);
})->with([false, true]);

it('refuses a before-starting callback replacing its next-transaction RR pin with RC', function () {
    $connection = DB::connection();
    $pdo = $connection->getPdo();
    $callbacks = new ReflectionProperty($connection, 'beforeStartingTransaction');
    $original = $callbacks->getValue($connection);
    $session = $pdo->query('SELECT @@session.transaction_isolation')->fetchColumn();
    $connection->beforeStartingTransaction(function ($owner) use ($pdo) {
        if ($owner->transactionLevel() === 0) {
            $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        }
    });
    try {
        expect(fn () => app(CbbOddsWriteGuard::class)->persist($this->game, 'never-written', fn () => throw new LogicException('writer must not run')))
            ->toThrow(SportEventIdentityConflict::class, 'isolation_unsupported');
        expect($connection->getPdo())->toBe($pdo)->and($connection->transactionLevel())->toBe(0)
            ->and($pdo->inTransaction())->toBeFalse()
            ->and($pdo->query('SELECT @@session.transaction_isolation')->fetchColumn())->toBe($session)
            ->and($this->game->fresh()->odds_api_event_id)->toBeNull()
            ->and(GameOddsSnapshot::count())->toBe(0)->and(MarketQuote::count())->toBe(0);
    } finally {
        $callbacks->setValue($connection, $original);
    }
});

it('quarantines only the captured pending-pin owner when before-BEGIN fails', function () {
    $connection = DB::connection();
    $pdo = $connection->getPdo();
    $callbacks = new ReflectionProperty($connection, 'beforeStartingTransaction');
    $original = $callbacks->getValue($connection);
    $connection->beforeStartingTransaction(fn () => throw new RuntimeException('synthetic pre-BEGIN veto'));
    try {
        expect(fn () => app(CbbOddsWriteGuard::class)->persist($this->game, 'never-written', fn () => throw new LogicException('writer must not run')))
            ->toThrow(RuntimeException::class, 'synthetic pre-BEGIN veto');
        expect($connection->getRawPdo())->toBeNull()->and($pdo->inTransaction())->toBeFalse()
            ->and($connection->transactionLevel())->toBe(0);
        expect(fn () => $connection->select('SELECT 1'))->toThrow(SportEventIdentityConflict::class, 'owner_quarantined');
    } finally {
        $callbacks->setValue($connection, $original);
        // Explicitly acquire a new synthetic test owner; never pretend the old
        // possibly pending one-shot profile has been reset or rearmed.
        DB::purge();
    }
    expect(GameOddsSnapshot::count())->toBe(0)->and(MarketQuote::count())->toBe(0)
        ->and($this->game->fresh()->odds_api_event_id)->toBeNull();
});

it('never commits or rolls back a new logical transaction opened on the same physical PDO', function () {
    $connection = DB::connection();
    $pdo = $connection->getPdo();
    $peer = DB::connection('cbb_odds_peer');
    $id = $this->game->id;
    try {
        expect(fn () => app(CbbOddsWriteGuard::class)->persist($this->game, 'early-commit-unknown', function (Game $game) use ($pdo, $id): array {
            $projection = ['odds_api_event_id' => 'early-commit-unknown', 'odds_data' => [], 'odds_updated_at' => now()->toImmutable()];
            $game->update($projection);
            // Unsupported early physical commit: its original effects cannot
            // be undone. The new frame is explicitly a different logical owner.
            $pdo->commit();
            $pdo->beginTransaction();
            $q = $pdo->prepare("UPDATE cbb_games SET odds_data=JSON_OBJECT('foreign',TRUE) WHERE id=?");
            $q->execute([$id]);
            $q->closeCursor();

            return $projection;
        }))->toThrow(SportEventIdentityConflict::class, 'owner_lineage_changed');
        expect($pdo->inTransaction())->toBeTrue()->and($connection->getRawPdo())->toBe($pdo);
        $q = $pdo->prepare('SELECT odds_data FROM cbb_games WHERE id=?');
        $q->execute([$id]);
        expect(json_decode($q->fetchColumn(), true))->toHaveKey('foreign');
        $q->closeCursor();
        // Independent owner sees only the original unsupported early commit,
        // proving the callback's new frame was neither committed nor rolled back.
        $row = $peer->table('cbb_games')->where('id', $id)->first();
        expect($row->odds_api_event_id)->toBe('early-commit-unknown')
            ->and(json_decode($row->odds_data, true))->toBe([]);
    } finally {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        DB::purge();
    }
    expect(json_decode($peer->table('cbb_games')->where('id', $id)->value('odds_data'), true))->toBe([]);
});
