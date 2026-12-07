<?php

use App\Database\Connectors\SessionTimezoneMySqlConnector;
use Illuminate\Database\Connectors\MySqlConnector;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\DB;
use Tests\Support\TestDatabaseSafety;
use Tests\TestCase;

// No migration/reset/database writes: these controls open isolated SQL sessions only.
uses(TestCase::class);

it('opens explicit UTC sessions while the null default retains stock connector behavior', function () {
    TestDatabaseSafety::assertSafe(config()->all(), app()->configurationIsCached(), Env::get('PICKSPORTS_TEST_MYSQL_DATABASE'), Env::get('PICKSPORTS_TEST_MYSQL_SOCKET'));
    $config = config('database.connections.mysql');
    expect(config('database.default'))->toBe('mysql')->and($config['driver'])->toBe('mysql');
    unset($config['url'], $config['timezone']);
    $connector = app('db.connector.mysql');
    expect($connector)->toBeInstanceOf(SessionTimezoneMySqlConnector::class);
    $stock = (new MySqlConnector)->connect($config);
    $legacy = $connector->connect([...$config, 'timezone' => null]);
    $utc = $connector->connect([...$config, 'timezone' => '+00:00']);
    $read = static fn (PDO $pdo): array => $pdo->query('SELECT CONNECTION_ID() AS id, @@session.time_zone AS timezone, @@global.time_zone AS global_timezone')->fetch(PDO::FETCH_ASSOC);
    $stockState = $read($stock);
    $legacyState = $read($legacy);
    $utcState = $read($utc);
    expect($legacyState['timezone'])->toBe($stockState['timezone'])->toBe($stockState['global_timezone'])
        ->and($utcState['timezone'])->toBe('+00:00')
        ->and($legacyState['id'])->not->toBe($utcState['id']);

    // A later opt-in belongs to a new connection. It cannot repair an existing owner.
    config(['database.connections.mysql.timezone' => '+00:00']);
    expect($read($legacy))->toBe($legacyState)->and($read($stock))->toBe($stockState);

    config(['database.connections.connector_utc_control' => [...$config, 'timezone' => '+00:00']]);
    try {
        $connection = DB::connection('connector_utc_control');
        $owner = $connection->getPdo();
        expect($connection->selectOne('SELECT @@session.time_zone AS timezone')->timezone)->toBe('+00:00');
        config(['database.connections.connector_utc_control.timezone' => null]);
        expect($connection->getPdo())->toBe($owner)
            ->and($connection->selectOne('SELECT @@session.time_zone AS timezone')->timezone)->toBe('+00:00');
    } finally {
        DB::purge('connector_utc_control');
    }
});
