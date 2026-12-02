<?php

use App\Services\NFL\Predictions\NflShadowCapacity;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\StandaloneTrainingTestCase;

uses(StandaloneTrainingTestCase::class);

beforeEach(function () {
    $this->resetStandaloneTrainingDatabase();
    // Native standalone truncation deliberately resets control rows between independent fixtures.
    DB::table(NflShadowCapacity::TABLE)->insertOrIgnore(['slot_key' => NflShadowCapacity::KEY]);
});

afterEach(function () {
    $this->travelBack();
});

test('private capacity stays held without expiry until the exact owner releases it', function () {
    $first = new NflShadowCapacity;
    $second = new NflShadowCapacity;
    expect($first->claim())->toBeTrue()->and($second->claim())->toBeFalse();
    $this->travel(2)->days();
    expect($second->claim())->toBeFalse();
    $first->assertHeld();
    $first->release();
    expect($second->claim())->toBeTrue();
    $second->release();
    expect(DB::table(NflShadowCapacity::TABLE)->value('owner_token'))->toBeNull();
});

test('stale ownership cannot clear another invocation or silently take it over', function () {
    $owner = new NflShadowCapacity;
    $owner->claim();
    $other = (string) Str::uuid();
    DB::table(NflShadowCapacity::TABLE)->update(['owner_token' => $other]);
    expect(fn () => $owner->release())->toThrow(RuntimeException::class, 'ownership changed')
        ->and(DB::table(NflShadowCapacity::TABLE)->value('owner_token'))->toBe($other)
        ->and((new NflShadowCapacity)->claim())->toBeFalse();
});

test('missing capacity state refuses automatic recreation', function () {
    DB::table(NflShadowCapacity::TABLE)->delete();
    expect(fn () => (new NflShadowCapacity)->claim())->toThrow(RuntimeException::class, 'singleton is missing')
        ->and(DB::table(NflShadowCapacity::TABLE)->count())->toBe(0);
});

test('private capacity cannot be claimed inside an inherited transaction', function () {
    DB::beginTransaction();
    try {
        expect(fn () => (new NflShadowCapacity)->claim())->toThrow(RuntimeException::class, 'standalone')
            ->and(DB::table(NflShadowCapacity::TABLE)->value('owner_token'))->toBeNull();
    } finally {
        DB::rollBack();
    }
});

test('lost PDO refuses release and preserves ownership until the original connection is restored', function () {
    $owner = new NflShadowCapacity;
    $owner->claim();
    $connection = DB::connection();
    $pdo = $connection->getPdo();
    $token = DB::table(NflShadowCapacity::TABLE)->value('owner_token');
    $connection->setPdo(null);
    try {
        expect(fn () => $owner->release())->toThrow(RuntimeException::class, 'unchanged connection and PDO');
    } finally {
        $connection->setPdo($pdo);
    }
    expect(DB::table(NflShadowCapacity::TABLE)->value('owner_token'))->toBe($token)
        ->and((new NflShadowCapacity)->claim())->toBeFalse();
    $owner->release();
});

test('capacity release stops only registered children before admitting another owner', function () {
    $owner = new NflShadowCapacity;
    $owner->claim();
    $owned = new Process([PHP_BINARY, '-r', 'usleep(5000000);']);
    $foreign = new Process([PHP_BINARY, '-r', 'usleep(5000000);']);
    $foreign->start();
    try {
        expect(fn () => $owner->watchProcess($foreign))->toThrow(RuntimeException::class, 'must start outside SQL transactions');
        $owner->watchProcess($owned);
        $owned->start();
        $owner->release();
        expect($owned->isRunning())->toBeFalse()->and($foreign->isRunning())->toBeTrue();
        $next = new NflShadowCapacity;
        expect($next->claim())->toBeTrue();
        $next->release();
    } finally {
        $owned->stop(0);
        $foreign->stop(0);
    }
});

test('child registration is refused while SQL locks could span scientific execution', function () {
    $owner = new NflShadowCapacity;
    $owner->claim();
    DB::beginTransaction();
    try {
        $owner->assertHeld(true);
        expect(fn () => $owner->watchProcess(new Process([PHP_BINARY, '-r', 'exit(0);'])))
            ->toThrow(RuntimeException::class, 'outside SQL transactions');
    } finally {
        DB::rollBack();
        $owner->release();
    }
});
