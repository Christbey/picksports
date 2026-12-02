<?php

use App\Services\NFL\Predictions\NflShadowCapacity;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\StandaloneTrainingTestCase;

uses(StandaloneTrainingTestCase::class);

beforeEach(function () {
    $this->resetStandaloneTrainingDatabase();
    if (DB::connection()->getDriverName() !== 'mysql') {
        throw new RuntimeException('Native capacity controls require the explicitly authorized disposable MySQL service.');
    }
    DB::table(NflShadowCapacity::TABLE)->insertOrIgnore(['slot_key' => NflShadowCapacity::KEY]);
});

test('native independent process cannot acquire a slot held by another connection', function () {
    $owner = new NflShadowCapacity;
    expect($owner->claim())->toBeTrue();
    $code = <<<'PHP'
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$guard = new App\Services\NFL\Predictions\NflShadowCapacity;
if ($guard->claim()) { $guard->release(); throw new RuntimeException('Another process incorrectly acquired held capacity.'); }
echo 'busy';
PHP;
    $child = privateCapacityNativeProcess($code);
    try {
        $child->mustRun();
        expect($child->getOutput())->toBe('busy');
        $owner->assertHeld();
    } finally {
        $child->stop(0);
        $owner->release();
    }
});

test('native process exit retains capacity rather than silently admitting a successor', function () {
    $code = <<<'PHP'
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$guard = new App\Services\NFL\Predictions\NflShadowCapacity;
if (!$guard->claim()) throw new RuntimeException('Expected fresh fixture capacity.');
echo 'claimed-without-release';
PHP;
    $child = privateCapacityNativeProcess($code);
    try {
        $child->mustRun();
        expect($child->getOutput())->toBe('claimed-without-release')
            ->and($child->isRunning())->toBeFalse()
            ->and(DB::table(NflShadowCapacity::TABLE)->value('owner_token'))->not->toBeNull()
            ->and((new NflShadowCapacity)->claim())->toBeFalse();
    } finally {
        $child->stop(0);
    }
});

function privateCapacityNativeProcess(string $code): Process
{
    $configuration = DB::connection()->getConfig();
    $child = new Process([PHP_BINARY, '-r', $code], base_path(), [
        'APP_ENV' => 'testing', 'CACHE_STORE' => 'array', 'DB_CONNECTION' => 'mysql',
        'DB_HOST' => $configuration['host'], 'DB_DATABASE' => $configuration['database'],
        'DB_USERNAME' => $configuration['username'], 'DB_PASSWORD' => $configuration['password'],
        'DB_SOCKET' => $configuration['unix_socket'], 'DB_URL' => false,
        'PICKSPORTS_TEST_MYSQL_DATABASE' => $configuration['database'],
        'PICKSPORTS_TEST_MYSQL_SOCKET' => $configuration['unix_socket'],
    ]);
    $child->setTimeout(20);

    return $child;
}
