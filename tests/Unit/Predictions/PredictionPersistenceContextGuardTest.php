<?php

use App\Services\Predictions\PredictionPersistenceChecks;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

uses(TestCase::class)->group('ml', 'prediction-persistence');

beforeEach(function () {
    $this->table = 'lineage_context_guard_'.bin2hex(random_bytes(5));
    Schema::create($this->table, fn (Blueprint $table) => $table->integer('value'));
});

afterEach(function () {
    Schema::dropIfExists($this->table);
});

it('commits a checked cohort when its opt-in context remains unchanged', function () {
    $checks = new PredictionPersistenceChecks(DB::connection());
    $state = (object) ['value' => 'expected'];
    $depths = [];
    $effects = 0;
    $checks->guardContext(function () use ($state, &$depths) {
        if ($state->value !== 'expected') {
            throw new RuntimeException('Synthetic context changed.');
        }
        $depths[] = DB::connection()->transactionLevel();
    });
    $checks->transaction(function () use (&$effects) {
        DB::table($this->table)->insert(['value' => 7]);
        DB::afterCommit(function () use (&$effects) {
            $effects++;
        });
    });
    expect(DB::table($this->table)->value('value'))->toBe(7)
        ->and($effects)->toBe(1)->and($depths)->toContain(0, 1);
});

it('refuses context drift before beginning the requested SQL write', function () {
    $checks = new PredictionPersistenceChecks(DB::connection());
    $state = (object) ['value' => true];
    $checks->guardContext(function () use ($state) {
        if (! $state->value) {
            throw new RuntimeException('Synthetic context changed.');
        }
    });
    $state->value = false;
    $ran = false;
    expect(fn () => $checks->transaction(function () use (&$ran) {
        $ran = true;
        DB::table($this->table)->insert(['value' => 7]);
    }))->toThrow(RuntimeException::class, 'Synthetic context changed');
    expect($ran)->toBeFalse()->and(DB::table($this->table)->count())->toBe(0)->and(DB::connection()->transactionLevel())->toBe(0);
});

it('rolls back writes and deferred effects after a committing listener changes context', function () {
    $connection = DB::connection();
    $original = $connection->getEventDispatcher();
    $dispatcher = clone $original;
    $connection->setEventDispatcher($dispatcher);
    $state = (object) ['value' => true];
    $effects = 0;
    $dispatcher->listen(TransactionCommitting::class, function ($event) use ($connection, $state) {
        if ($event->connection === $connection && $connection->transactionLevel() === 1) {
            $state->value = false;
        }
    });
    try {
        $checks = new PredictionPersistenceChecks($connection);
        $checks->guardContext(function () use ($state) {
            if (! $state->value) {
                throw new RuntimeException('Synthetic late context changed.');
            }
        });
        expect(fn () => $checks->transaction(function () use (&$effects) {
            DB::table($this->table)->insert(['value' => 9]);
            DB::afterCommit(function () use (&$effects) {
                $effects++;
            });
        }))->toThrow(RuntimeException::class, 'Synthetic late context changed');
        expect(DB::table($this->table)->count())->toBe(0)->and($effects)->toBe(0)
            ->and($connection->transactionLevel())->toBe(0)->and($connection->getPdo()->inTransaction())->toBeFalse();
    } finally {
        $connection->setEventDispatcher($original);
    }
});

it('bounds context guards across all child contexts of one checked cohort', function () {
    $checks = new PredictionPersistenceChecks(DB::connection());
    $child = $checks->context();
    for ($i = 0; $i < 4; $i++) {
        $checks->guardContext(static function () {});
        $child->guardContext(static function () {});
    }
    expect(fn () => $child->guardContext(static function () {}))->toThrow(RuntimeException::class, 'context guard budget');
});

it('allows nested checked writes while the logical cohort is unfinished and tests readiness only at physical commit', function () {
    $checks = new PredictionPersistenceChecks(DB::connection());
    $ready = false;
    $called = 0;
    $checks->guardCommit(function (PDO $pdo) use (&$ready, &$called) {
        $called++;
        if (! $ready || ! $pdo->inTransaction()) {
            throw new RuntimeException('Synthetic logical cohort is incomplete.');
        }
    });
    $checks->transaction(function () use ($checks, &$ready) {
        DB::table($this->table)->insert(['value' => 1]);
        $checks->context()->transaction(function () {
            DB::table($this->table)->insert(['value' => 2]);
        });
        $ready = true;
    });
    expect(DB::table($this->table)->count())->toBe(2)->and($called)->toBeGreaterThan(0);
});

it('refuses a callback physical commit before its logical cohort is ready', function () {
    $checks = new PredictionPersistenceChecks(DB::connection());
    $checks->guardCommit(function () {
        throw new RuntimeException('Synthetic logical cohort is incomplete.');
    });
    expect(fn () => $checks->transaction(function () {
        DB::table($this->table)->insert(['value' => 3]);
        DB::commit();
    }))->toThrow(RuntimeException::class, 'logical cohort is incomplete');
    expect(DB::table($this->table)->count())->toBe(0)->and(DB::transactionLevel())->toBe(0);
});

it('bounds physical commit predicates across child contexts', function () {
    $checks = new PredictionPersistenceChecks(DB::connection());
    $child = $checks->context();
    for ($i = 0; $i < 8; $i++) {
        $child->guardCommit(static function () {});
    }
    expect(fn () => $checks->guardCommit(static function () {}))->toThrow(RuntimeException::class, 'commit guard budget');
});
