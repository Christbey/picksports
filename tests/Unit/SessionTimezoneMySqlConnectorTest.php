<?php

use App\Database\Connectors\SessionTimezoneMySqlConnector;
use Illuminate\Database\Connectors\MySqlConnector;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

uses(TestCase::class);

it('binds the strict connector for MySQL connections', function () {
    expect(app('db.connector.mysql'))->toBeInstanceOf(SessionTimezoneMySqlConnector::class);
});

it('rejects unsupported timezone configuration before attempting PDO creation', function (mixed $timezone) {
    $connector = new class extends SessionTimezoneMySqlConnector
    {
        public bool $attempted = false;

        public function createConnection($dsn, array $config, array $options)
        {
            $this->attempted = true;
            throw new RuntimeException('Connection must not be attempted.');
        }
    };

    expect(fn () => $connector->connect(['timezone' => $timezone]))
        ->toThrow(InvalidArgumentException::class, 'unset or exactly +00:00');
    expect($connector->attempted)->toBeFalse();
})->with(['empty' => [''], 'system' => ['SYSTEM'], 'named UTC' => ['UTC'], 'nonzero' => ['-06:00'],
    'whitespace' => [' +00:00'], 'boolean false' => [false], 'boolean true' => [true],
    'integer' => [0], 'array' => [[]], 'SQL fragment' => ["+00:00'; SELECT 1; --"]]);

it('preserves the framework connector statements when timezone is unset', function (array $extra) {
    $statements = [];
    $pdo = Mockery::mock(PDO::class);
    $pdo->shouldReceive('exec')->andReturnUsing(function (string $sql) use (&$statements): int {
        $statements[] = $sql;

        return 0;
    });
    $connector = new class($pdo) extends SessionTimezoneMySqlConnector
    {
        public function __construct(private PDO $owner) {}

        public function createConnection($dsn, array $config, array $options)
        {
            return $this->owner;
        }
    };
    $config = ['host' => '127.0.0.1', 'database' => '', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'strict' => false, ...$extra];
    expect($connector->connect($config))->toBe($pdo);
    $observed = $statements;
    $stock = new class($pdo) extends MySqlConnector
    {
        public function __construct(private PDO $owner) {}

        public function createConnection($dsn, array $config, array $options)
        {
            return $this->owner;
        }
    };
    $statements = [];
    $stock->connect($config);
    expect($observed)->toBe($statements)->not->toBeEmpty();
    foreach ($observed as $sql) {
        expect($sql)->not->toContain('time_zone');
    }
})->with(['missing' => [[]], 'null default' => [['timezone' => null]]]);

it('rejects a URL timezone override before opening its connection', function () {
    config(['database.connections.rejected_clock_url' => [
        'driver' => 'mysql', 'host' => '127.0.0.1', 'database' => 'unused', 'timezone' => '+00:00',
        'url' => 'mysql://unused:unused@127.0.0.1:1/unused?timezone=SYSTEM',
    ]]);

    try {
        expect(fn () => DB::connection('rejected_clock_url')->getPdo())
            ->toThrow(InvalidArgumentException::class, 'unset or exactly +00:00');
    } finally {
        DB::purge('rejected_clock_url');
    }
});
