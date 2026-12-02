<?php

use App\Services\Billing\BillingProjectionChecks;
use App\Services\Billing\BillingProviderFailure;
use Illuminate\Database\SQLiteConnection;
use Tests\TestCase;

uses(TestCase::class);

it('reserves remaining projection transfer capacity before preparing the next bounded query', function (bool $largeFirst): void {
    $pdo = new class('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]) extends PDO
    {
        public int $guardedPrepares = 0;

        public function prepare(string $query, array $options = []): PDOStatement|false
        {
            if (str_contains($query, '__billing_oversized')) {
                $this->guardedPrepares++;
            }

            return parent::prepare($query, $options);
        }
    };
    $connection = new SQLiteConnection($pdo, ':memory:', '', ['name' => 'synthetic_projection_transfer', 'driver' => 'sqlite']);
    $fields = ['a', 'b', 'c', 'd', 'e', 'f'];
    $pdo->exec('CREATE TABLE first_transfer (a TEXT, b TEXT, c TEXT, d TEXT, e TEXT, f TEXT)');
    $pdo->exec('CREATE TABLE second_transfer (a TEXT, b TEXT, c TEXT, d TEXT, e TEXT, f TEXT)');
    $first = array_fill(0, 100, array_fill_keys($fields, str_repeat('a', $largeFirst ? 1000 : 100)));
    $second = array_fill(0, 100, array_fill_keys($fields, str_repeat('b', 200)));
    $connection->table('first_transfer')->insert($first);
    $connection->table('second_transfer')->insert($second);
    $connection->beginTransaction();
    $error = null;
    try {
        $checks = new BillingProjectionChecks($connection);
        $checks->membership($connection->table('first_transfer'), $fields, $first);
        $checks->membership($connection->table('second_transfer'), $fields, $second);
        try {
            $checks->verify();
        } catch (BillingProviderFailure $caught) {
            $error = $caught;
        }
        // 600,000 bytes consumed leaves less than the second query's 620,544-byte maximum.
        // The smaller matched case has room and prepares both exact queries.
        expect($pdo->guardedPrepares)->toBe($largeFirst ? 1 : 2)
            ->and($connection->getRawPdo())->toBe($pdo)->and($connection->transactionLevel())->toBe(1)
            ->and($pdo->inTransaction())->toBeTrue();
        if ($largeFirst) {
            expect($error?->category)->toBe('projection_persistence_mismatch');
        } else {
            expect($error)->toBeNull();
        }
    } finally {
        $connection->rollBack();
    }
})->with(['remaining-budget-refusal' => true, 'ordinary-two-query-positive' => false])->group('sqlite-engine-only-contract');
