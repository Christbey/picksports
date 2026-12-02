<?php

use App\Services\Sports\Elo\EloWriteTargetIdentity;
use Illuminate\Support\Facades\DB;
use Tests\StandaloneEloTestCase;

uses(StandaloneEloTestCase::class);

it('preserves the normal physical identity while avoiding query callbacks on the captured PDO', function (bool $transaction): void {
    $connection = DB::connection();
    $pdo = $connection->getPdo();
    $identity = app(EloWriteTargetIdentity::class);
    $expected = $identity->describe($connection);
    if ($transaction) {
        $connection->beginTransaction();
    }
    $dispatcher = $connection->getEventDispatcher();
    $connection->setEventDispatcher(clone $dispatcher);
    $queries = 0;
    $connection->listen(function () use (&$queries): void {
        $queries++;
    });
    try {
        expect($identity->describeOwned($connection, $pdo))->toBe($expected)
            ->and($queries)->toBe(0)->and($connection->getRawPdo())->toBe($pdo)
            ->and($connection->transactionLevel())->toBe($transaction ? 1 : 0);
    } finally {
        $connection->setEventDispatcher($dispatcher);
        if ($transaction) {
            $connection->rollBack();
        }
    }
})->with([false, true]);

it('rejects a substituted PDO without changing either transaction', function (): void {
    $connection = DB::connection();
    $foreign = new PDO('sqlite::memory:');
    $foreign->beginTransaction();
    try {
        expect(fn () => app(EloWriteTargetIdentity::class)->describeOwned($connection, $foreign))
            ->toThrow(RuntimeException::class, 'Authoritative Elo write-target owner changed.');
        expect($foreign->inTransaction())->toBeTrue()->and($connection->transactionLevel())->toBe(0);
    } finally {
        $foreign->rollBack();
    }
});

it('rejects a nonempty table namespace before observing the target', function (): void {
    $connection = DB::connection();
    $pdo = $connection->getPdo();
    $connection->setTablePrefix('synthetic_');
    try {
        expect(fn () => app(EloWriteTargetIdentity::class)->describeOwned($connection, $pdo))
            ->toThrow(RuntimeException::class, 'Authoritative Elo write-target owner changed.');
    } finally {
        $connection->setTablePrefix('');
    }
    expect($connection->transactionLevel())->toBe(0);
});
