<?php

use App\Services\CFB\Elo\CfbFinalStartRecoveryApply;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\TestDatabaseSafety;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->beforeBootstrapping(LoadConfiguration::class, function (Application $app): void {
    if ($app->configurationIsCached()) {
        throw new RuntimeException('Refusing cached publication test worker configuration.');
    }
});
$app->afterBootstrapping(LoadConfiguration::class, function (Application $app): void {
    TestDatabaseSafety::assertSafe($app['config']->all(), false, Env::get('PICKSPORTS_TEST_MYSQL_DATABASE'), Env::get('PICKSPORTS_TEST_MYSQL_SOCKET'));
    if ($app['config']->get('database.default') !== 'mysql') {
        throw new RuntimeException('Publication snapshot workers require isolated MySQL.');
    }
});
$app->make(Kernel::class)->bootstrap();
Http::preventStrayRequests();
Queue::fake();
config(['app.code_version' => str_repeat('a', 40)]);
$instant = CarbonImmutable::parse('2026-09-02T14:00:00Z');
Carbon\Carbon::setTestNow($instant);
CarbonImmutable::setTestNow($instant);
[$script, $operation, $authorizationId, $hash] = $argv;
if (! in_array($operation, ['apply', 'revoke'], true) || ! ctype_digit($authorizationId) || preg_match('/\A[a-f0-9]{64}\z/D', $hash) !== 1) {
    throw new RuntimeException('Invalid synthetic recovery worker arguments.');
}
DB::statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
$session = (int) DB::connection()->getPdo()->query('SELECT CONNECTION_ID()')->fetchColumn();
$mode = $argv[4] ?? 'complete';
if (! in_array($mode, ['complete', 'expect-blocked'], true)) {
    throw new RuntimeException('Invalid synthetic worker completion mode.');
}
if ($mode === 'expect-blocked') {
    DB::statement('SET SESSION innodb_lock_wait_timeout = 1');
}
try {
    $result = app(CfbFinalStartRecoveryApply::class)->{$operation}((int) $authorizationId, $hash, 'synthetic-peer', 'Native contention control.');
} catch (PDOException $error) {
    if ($mode !== 'expect-blocked') {
        throw $error;
    }
    $pairs = [];
    for ($current = $error, $depth = 0; $current !== null && $depth < 8; $current = $current->getPrevious(), $depth++) {
        if ($current instanceof PDOException && is_array($current->errorInfo)) {
            $pairs[] = array_slice($current->errorInfo, 0, 2);
        }
    }
    if ($pairs === [] || DB::connection()->transactionLevel() !== 0 || DB::connection()->getPdo()->inTransaction()) {
        throw $error;
    }
    foreach ($pairs as $pair) {
        if ($pair[0] !== 'HY000' || (int) $pair[1] !== 1205) {
            throw $error;
        }
    }
    echo json_encode(['status' => 'blocked', 'session_id' => $session, 'native_pairs' => $pairs, 'clean_frame' => true], JSON_THROW_ON_ERROR);
    exit(0);
}
if ($mode === 'expect-blocked') {
    throw new RuntimeException('Expected source contention did not block the recovery actor.');
}
echo json_encode(['status' => $operation === 'apply' ? $result['status'] : 'revoked', 'session_id' => $session], JSON_THROW_ON_ERROR);
