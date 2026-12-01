<?php

use App\Exceptions\EloAdmissionRefused;
use App\Models\CFB\Game;
use App\Models\CFB\Team;
use App\Models\SportEvent;
use App\Services\CFB\Elo\CfbFinalStartMutationPreview;
use App\Services\CFB\Elo\CfbFinalStartObservation;
use App\Services\CFB\Elo\CfbFinalStartRecoveryApply;
use App\Services\CFB\Elo\CfbFinalStartRecoveryAuthorizations;
use App\Services\CFB\Elo\CfbFinalStartRecoveryPlanner;
use App\Services\CFB\Predictions\CfbCalculationReleaseRegistrar;
use App\Services\ESPN\CFB\EspnService;
use App\Services\Predictions\CanonicalPayloadHasher;
use Carbon\CarbonImmutable;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\StandaloneEloTestCase;

uses(StandaloneEloTestCase::class);

beforeEach(function (): void {
    expect(DB::connection()->getDriverName())->toBe('mysql');
    $this->travelTo(CarbonImmutable::parse('2026-09-02T14:00:00Z'));
    Http::preventStrayRequests();
    Queue::fake();
    $home = Team::factory()->create(['espn_id' => '100']);
    $away = Team::factory()->create(['espn_id' => '200']);
    $this->game = Game::factory()->create(['espn_event_id' => '9001', 'season' => 2026, 'status' => 'STATUS_FINAL',
        'home_team_id' => $home->id, 'away_team_id' => $away->id, 'home_score' => 0, 'away_score' => 3,
        'game_date' => '2026-09-01', 'game_time' => '12:00:00', 'kickoff_observation' => null]);
    $this->provider = Mockery::mock(EspnService::class)->makePartial();
    $hasher = new CanonicalPayloadHasher;
    $this->planner = new CfbFinalStartRecoveryPlanner($this->provider, new CfbFinalStartObservation($hasher), $hasher);
    $this->payload = ['header' => ['id' => '9001', 'season' => ['year' => 2026], 'competitions' => [[
        'date' => '2026-09-01T12:00:00Z', 'dateValid' => true, 'timeValid' => true,
        'status' => ['type' => ['name' => 'STATUS_FINAL', 'completed' => true]],
        'competitors' => [['homeAway' => 'home', 'team' => ['id' => '100'], 'score' => '0'],
            ['homeAway' => 'away', 'team' => ['id' => '200'], 'score' => '3']],
    ]]]];
    $this->rows = fn () => [
        'game' => (array) DB::table('cfb_games')->where('id', $this->game->id)->first(),
        'teams' => DB::table('cfb_teams')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
        'history' => DB::table('cfb_elo_ratings')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
    ];
});

function contentionAuthorizationExpectation(): array
{
    config(['app.code_version' => str_repeat('a', 40)]);
    $release = app(CfbCalculationReleaseRegistrar::class)->register('1.11.2', true,
        'synthetic-existing-release-owner', 'Synthetic existing prospective release.', publicId: strtolower((string) Str::ulid()));

    return ['release_public_id' => $release->public_id, 'configuration_hash' => $release->configuration_hash,
        'code_revision' => $release->code_revision,
        'write_target_fingerprint' => $release->metadata['cfb_elo_execution']['write_target_fingerprint'],
        'ledger_configuration_hash' => $release->metadata['cfb_elo_execution']['ledger_configuration_hash']];
}

function contentionAuthorizedFixture(object $test): array
{
    $expected = contentionAuthorizationExpectation();
    $event = SportEvent::factory()->create(['sport' => 'cfb', 'starts_at' => '2026-08-31 11:00:00']);
    $test->game->update(['sport_event_id' => $event->id, 'game_date' => '2026-08-31', 'game_time' => '11:00:00']);
    $test->provider->shouldReceive('getGame')->once()->with('9001')->andReturn($test->payload);
    $plan = $test->planner->fetchPlan([$test->game->id], true);
    $preview = app(CfbFinalStartMutationPreview::class)->build($plan, $plan['plan_hash']);
    $auth = app(CfbFinalStartRecoveryAuthorizations::class)->authorize($preview,
        $preview['preview_hash'], $expected, 'synthetic-independent-reviewer', 'Reviewed synthetic source clocks.');

    return [$auth, $event, $preview];
}

function recoveryContentionWorker(string $operation, array $auth, bool $expectBlocked = false): Process
{
    $connection = config('database.connections.mysql');
    $worker = new Process([PHP_BINARY, base_path('tests/Fixtures/cfb-final-start-recovery-worker.php'), $operation, (string) $auth['id'], $auth['record_hash'], $expectBlocked ? 'expect-blocked' : 'complete'], base_path(), [
        'APP_ENV' => 'testing', 'APP_KEY' => config('app.key'), 'DB_CONNECTION' => 'mysql', 'DB_URL' => '',
        'DB_HOST' => $connection['host'], 'DB_PORT' => (string) $connection['port'], 'DB_SOCKET' => $connection['unix_socket'],
        'DB_DATABASE' => $connection['database'], 'DB_USERNAME' => $connection['username'], 'DB_PASSWORD' => $connection['password'],
        'PICKSPORTS_TEST_MYSQL_DATABASE' => Env::get('PICKSPORTS_TEST_MYSQL_DATABASE'),
        'PICKSPORTS_TEST_MYSQL_SOCKET' => Env::get('PICKSPORTS_TEST_MYSQL_SOCKET') ?? '',
        'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'sync', 'SESSION_DRIVER' => 'array', 'MAIL_MAILER' => 'array',
        'NIGHTWATCH_ENABLED' => 'false', 'PULSE_ENABLED' => 'false', 'TELESCOPE_ENABLED' => 'false',
    ]);
    $worker->setTimeout(20);
    $worker->start();

    return $worker;
}

function recoveryContentionTimeout(Closure $operation): void
{
    $caught = null;
    try {
        $operation();
    } catch (PDOException $error) {
        $caught = $error;
    }
    expect($caught)->toBeInstanceOf(PDOException::class);
    $pairs = [];
    for ($current = $caught, $depth = 0; $current !== null && $depth < 8; $current = $current->getPrevious(), $depth++) {
        if ($current instanceof PDOException && is_array($current->errorInfo)) {
            $pairs[] = array_slice($current->errorInfo, 0, 2);
        }
    }
    expect($pairs)->not->toBeEmpty();
    foreach ($pairs as $pair) {
        expect($pair[0])->toBe('HY000')->and((int) $pair[1])->toBe(1205);
    }
    expect(DB::connection()->transactionLevel())->toBe(0)->and(DB::connection()->getPdo()->inTransaction())->toBeFalse();
}

it('serializes actual competing clock actors and retains one terminal record', function (string $first, string $second): void {
    [$auth, $event] = contentionAuthorizedFixture($this);
    $before = ($this->rows)();
    $eventBefore = (array) DB::table('sport_events')->where('id', $event->id)->first();
    $pdo = DB::connection()->getPdo();
    $parentSession = (int) $pdo->query('SELECT CONNECTION_ID()')->fetchColumn();
    $originalTimeout = (int) $pdo->query('SELECT @@innodb_lock_wait_timeout')->fetchColumn();
    $pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');
    $suffix = bin2hex(random_bytes(8));
    $gate = 'cfb_recovery_gate_'.$suffix;
    $reached = 'cfb_recovery_reached_'.$suffix;
    expect((int) $pdo->query('SELECT GET_LOCK('.$pdo->quote($gate).', 0)')->fetchColumn())->toBe(1);
    $table = $first === 'apply' ? 'sport_events' : 'cfb_final_start_recovery_records';
    $action = $first === 'apply' ? 'UPDATE' : 'INSERT';
    $predicate = $first === 'apply' ? 'NEW.id = '.(int) $event->id : "NEW.record_kind = 'revocation'";
    $trigger = 'cfb_recovery_actor_barrier';
    $worker = null;
    $workerPid = null;
    try {
        DB::unprepared("CREATE TRIGGER {$trigger} BEFORE {$action} ON {$table} FOR EACH ROW BEGIN IF {$predicate} THEN IF GET_LOCK(".$pdo->quote($reached).", 0) <> 1 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'synthetic arrival barrier failed'; END IF; IF GET_LOCK(".$pdo->quote($gate).", 10) <> 1 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'synthetic gate timed out'; END IF; DO RELEASE_LOCK(".$pdo->quote($gate).'); END IF; END');
        $worker = recoveryContentionWorker($first, $auth);
        $workerPid = $worker->getPid();
        $deadline = microtime(true) + 10;
        $peerSession = null;
        do {
            $worker->checkTimeout();
            $peerSession = $pdo->query('SELECT IS_USED_LOCK('.$pdo->quote($reached).')')->fetchColumn();
            if ($peerSession !== null && $peerSession !== false) {
                break;
            }
            if (! $worker->isRunning() || microtime(true) > $deadline) {
                throw new RuntimeException('Synthetic recovery worker did not reach its database barrier. '.$worker->getErrorOutput());
            }
            usleep(20000);
        } while (true);
        expect((int) $peerSession)->toBeGreaterThan(0)->not->toBe($parentSession)
            ->and(($this->rows)())->toBe($before)
            ->and((array) DB::table('sport_events')->where('id', $event->id)->first())->toBe($eventBefore);
        $service = app(CfbFinalStartRecoveryApply::class);
        recoveryContentionTimeout(fn () => $service->{$second}($auth['id'], $auth['record_hash'], 'synthetic-contender', 'Contended native operation.'));
        expect(DB::table('cfb_final_start_recovery_records')->count())->toBe(1);
        expect((int) $pdo->query('SELECT RELEASE_LOCK('.$pdo->quote($gate).')')->fetchColumn())->toBe(1);
        $worker->wait();
        expect($worker->getExitCode())->toBe(0, $worker->getErrorOutput());
        $result = json_decode($worker->getOutput(), true, 8, JSON_THROW_ON_ERROR);
        expect($result['session_id'])->toBe((int) $peerSession)
            ->and($result['status'])->toBe($first === 'apply' ? 'applied' : 'revoked')
            ->and(DB::table('cfb_final_start_recovery_records')->count())->toBe(2);
        if ($first === 'revoke') {
            expect(fn () => $service->apply($auth['id'], $auth['record_hash'], 'synthetic-contender', 'After completed revocation.'))->toThrow(EloAdmissionRefused::class)
                ->and(($this->rows)())->toBe($before)
                ->and((array) DB::table('sport_events')->where('id', $event->id)->first())->toBe($eventBefore);
        } else {
            expect($service->apply($auth['id'], $auth['record_hash'], 'synthetic-contender', 'After completed apply.')['status'])->toBe('already_applied')
                ->and(fn () => $service->revoke($auth['id'], $auth['record_hash'], 'synthetic-contender', 'After completed apply.'))->toThrow(EloAdmissionRefused::class)
                ->and(DB::table('cfb_games')->where('id', $this->game->id)->value('game_time'))->toBe('12:00:00');
        }
        expect(DB::table('cfb_final_start_recovery_records')->count())->toBe(2);
        fwrite(STDOUT, 'RECOVERY_NATIVE_ACTORS '.json_encode(['first' => $first, 'second' => $second, 'parent_session' => $parentSession, 'worker_session' => (int) $peerSession, 'worker_pid' => $workerPid, 'worker_exit' => $worker->getExitCode()], JSON_THROW_ON_ERROR).PHP_EOL);
    } finally {
        $pdo->query('SELECT RELEASE_LOCK('.$pdo->quote($gate).')')->fetchColumn();
        if ($worker !== null && $worker->isRunning()) {
            $worker->stop(1);
        }
        DB::unprepared('DROP TRIGGER IF EXISTS '.$trigger);
        $pdo->exec('SET SESSION innodb_lock_wait_timeout = '.$originalTimeout);
    }
})->with(['apply excludes revoke' => ['apply', 'revoke'], 'revoke excludes apply' => ['revoke', 'apply'], 'apply excludes second apply' => ['apply', 'apply']]);
function recoverySourceMutation(object $test, SportEvent $event, string $source): array
{
    return match ($source) {
        'event' => ['sport_events', 'starts_at', $event->id, '2026-09-01 13:00:00'],
        'game' => ['cfb_games', 'home_score', $test->game->id, 7],
        'team' => ['cfb_teams', 'espn_id', $test->game->home_team_id, '101'],
    };
}

it('keeps a source writer out of an admitted apply then preserves its later committed correction', function (string $source): void {
    [$auth, $event] = contentionAuthorizedFixture($this);
    [$table, $field, $id, $value] = recoverySourceMutation($this, $event, $source);
    $pdo = DB::connection()->getPdo();
    $parentSession = (int) $pdo->query('SELECT CONNECTION_ID()')->fetchColumn();
    $originalTimeout = (int) $pdo->query('SELECT @@innodb_lock_wait_timeout')->fetchColumn();
    $pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');
    $suffix = bin2hex(random_bytes(8));
    $gate = 'cfb_source_gate_'.$suffix;
    $reached = 'cfb_source_reached_'.$suffix;
    $worker = null;
    expect((int) $pdo->query('SELECT GET_LOCK('.$pdo->quote($gate).', 0)')->fetchColumn())->toBe(1);
    try {
        DB::unprepared('CREATE TRIGGER cfb_recovery_source_barrier BEFORE UPDATE ON sport_events FOR EACH ROW BEGIN IF NEW.id = '.(int) $event->id.' THEN IF GET_LOCK('.$pdo->quote($reached).", 0) <> 1 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'source arrival failed'; END IF; IF GET_LOCK(".$pdo->quote($gate).", 10) <> 1 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'source gate timed out'; END IF; DO RELEASE_LOCK(".$pdo->quote($gate).'); END IF; END');
        $worker = recoveryContentionWorker('apply', $auth);
        $workerPid = $worker->getPid();
        $deadline = microtime(true) + 10;
        do {
            $worker->checkTimeout();
            $peerSession = $pdo->query('SELECT IS_USED_LOCK('.$pdo->quote($reached).')')->fetchColumn();
            if ($peerSession !== null && $peerSession !== false) {
                break;
            }
            if (! $worker->isRunning() || microtime(true) > $deadline) {
                throw new RuntimeException('Recovery source barrier not reached. '.$worker->getErrorOutput());
            }
            usleep(20000);
        } while (true);
        expect((int) $peerSession)->toBeGreaterThan(0)->not->toBe($parentSession);
        $before = (array) DB::table($table)->where('id', $id)->first();
        recoveryContentionTimeout(fn () => $pdo->prepare("UPDATE {$table} SET {$field} = ? WHERE id = ?")->execute([$value, $id]));
        expect((array) DB::table($table)->where('id', $id)->first())->toBe($before)
            ->and(DB::table('cfb_final_start_recovery_records')->count())->toBe(1);
        expect((int) $pdo->query('SELECT RELEASE_LOCK('.$pdo->quote($gate).')')->fetchColumn())->toBe(1);
        $worker->wait();
        expect($worker->getExitCode())->toBe(0, $worker->getErrorOutput());
        $result = json_decode($worker->getOutput(), true, 8, JSON_THROW_ON_ERROR);
        expect($result['session_id'])->toBe((int) $peerSession)->and($result['status'])->toBe('applied');
        DB::unprepared('DROP TRIGGER cfb_recovery_source_barrier');
        $receipt = (array) DB::table('cfb_final_start_recovery_records')->where('record_kind', 'applied')->first();
        $statement = $pdo->prepare("UPDATE {$table} SET {$field} = ? WHERE id = ?");
        expect($statement->execute([$value, $id]))->toBeTrue()->and($statement->rowCount())->toBe(1);
        $corrected = (array) DB::table($table)->where('id', $id)->first();
        expect($corrected[$field])->toBe($value)
            ->and(app(CfbFinalStartRecoveryApply::class)->apply($auth['id'], $auth['record_hash'], 'synthetic-retry', 'Historical receipt after newer correction.')['status'])->toBe('already_applied')
            ->and((array) DB::table($table)->where('id', $id)->first())->toBe($corrected)
            ->and((array) DB::table('cfb_final_start_recovery_records')->where('record_kind', 'applied')->first())->toBe($receipt)
            ->and(DB::table('cfb_final_start_recovery_records')->count())->toBe(2);
        fwrite(STDOUT, 'RECOVERY_SOURCE_ACTORS '.json_encode(['order' => 'apply-first', 'source' => $source, 'parent_session' => $parentSession, 'worker_session' => (int) $peerSession, 'worker_pid' => $workerPid, 'worker_exit' => $worker->getExitCode()], JSON_THROW_ON_ERROR).PHP_EOL);
    } finally {
        $pdo->query('SELECT RELEASE_LOCK('.$pdo->quote($gate).')')->fetchColumn();
        if ($worker !== null && $worker->isRunning()) {
            $worker->stop(1);
        }
        DB::unprepared('DROP TRIGGER IF EXISTS cfb_recovery_source_barrier');
        $pdo->exec('SET SESSION innodb_lock_wait_timeout = '.$originalTimeout);
    }
})->with(['event', 'game', 'team']);

it('refuses a source-first committed correction after a genuinely blocked apply', function (string $source): void {
    [$auth, $event] = contentionAuthorizedFixture($this);
    [$table, $field, $id, $value] = recoverySourceMutation($this, $event, $source);
    $pdo = DB::connection()->getPdo();
    $parentSession = (int) $pdo->query('SELECT CONNECTION_ID()')->fetchColumn();
    $worker = null;
    DB::beginTransaction();
    try {
        $statement = $pdo->prepare("UPDATE {$table} SET {$field} = ? WHERE id = ?");
        expect($statement->execute([$value, $id]))->toBeTrue()->and($statement->rowCount())->toBe(1);
        $corrected = (array) DB::table($table)->where('id', $id)->first();
        $worker = recoveryContentionWorker('apply', $auth, true);
        $workerPid = $worker->getPid();
        $worker->wait();
        expect($worker->getExitCode())->toBe(0, $worker->getErrorOutput());
        $result = json_decode($worker->getOutput(), true, 8, JSON_THROW_ON_ERROR);
        expect($result['status'])->toBe('blocked')->and($result['clean_frame'])->toBeTrue()
            ->and($result['session_id'])->toBeGreaterThan(0)->not->toBe($parentSession)
            ->and($result['native_pairs'])->not->toBeEmpty()
            ->and(DB::transactionLevel())->toBe(1)->and($pdo->inTransaction())->toBeTrue()
            ->and((array) DB::table($table)->where('id', $id)->first())->toBe($corrected)
            ->and(DB::table('cfb_final_start_recovery_records')->count())->toBe(1);
        foreach ($result['native_pairs'] as $pair) {
            expect($pair[0])->toBe('HY000')->and((int) $pair[1])->toBe(1205);
        }
        DB::commit();
        $before = ($this->rows)();
        $eventBefore = (array) DB::table('sport_events')->where('id', $event->id)->first();
        expect(fn () => app(CfbFinalStartRecoveryApply::class)->apply($auth['id'], $auth['record_hash'], 'synthetic-retry', 'Refuse newer committed source.'))->toThrow(EloAdmissionRefused::class)
            ->and(($this->rows)())->toBe($before)
            ->and((array) DB::table('sport_events')->where('id', $event->id)->first())->toBe($eventBefore)
            ->and((array) DB::table($table)->where('id', $id)->first())->toBe($corrected)
            ->and(DB::table('cfb_final_start_recovery_records')->count())->toBe(1);
        fwrite(STDOUT, 'RECOVERY_SOURCE_ACTORS '.json_encode(['order' => 'source-first', 'source' => $source, 'parent_session' => $parentSession, 'worker_session' => $result['session_id'], 'worker_pid' => $workerPid, 'worker_exit' => $worker->getExitCode()], JSON_THROW_ON_ERROR).PHP_EOL);
    } finally {
        if ($worker !== null && $worker->isRunning()) {
            $worker->stop(1);
        }
        if (DB::transactionLevel() > 0) {
            DB::rollBack(0);
        }
    }
})->with(['event', 'game', 'team']);
