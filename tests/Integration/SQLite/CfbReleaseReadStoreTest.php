<?php

use App\Exceptions\EloAdmissionRefused;
use App\Services\CFB\Elo\CfbEloReleaseReadStore;
use Illuminate\Support\Facades\DB;
use Tests\StandaloneEloTestCase;

uses(StandaloneEloTestCase::class);

it('reads bounded advisory rows without opening a transaction or dispatching query events', function (): void {
    $connection = DB::connection();
    $pdo = $connection->getPdo();
    $events = 0;
    DB::listen(function () use (&$events): void {
        $events++;
    });
    expect(app(CfbEloReleaseReadStore::class)->rows($connection, $pdo, fn ($q) => $q->limit(3), false, 0))
        ->toBe([])->and($events)->toBe(0)->and($pdo->inTransaction())->toBeFalse()
        ->and($connection->transactionLevel())->toBe(0);
});

it('refuses unbounded or expanded release reads before executing them', function (string $shape): void {
    $connection = DB::connection();
    $configure = match ($shape) {
        'missing_limit' => fn ($q) => $q,
        'from_other' => fn ($q) => $q->from('cfb_teams')->limit(1),
        'projection' => fn ($q) => $q->select('id')->limit(1),
        'large_limit' => fn ($q) => $q->limit(4),
        'offset' => fn ($q) => $q->limit(1)->offset(1),
        'join' => fn ($q) => $q->limit(1)->join('cfb_teams', 'cfb_teams.id', '=', 'calculation_releases.id'),
    };
    expect(fn () => app(CfbEloReleaseReadStore::class)->rows($connection, $connection->getPdo(), $configure, false, 0))
        ->toThrow(EloAdmissionRefused::class, 'cfb_release_read_shape_unbounded');
})->with(['missing_limit', 'large_limit', 'offset', 'join', 'from_other', 'projection']);

it('refuses a shared read outside an owned transaction', function (): void {
    $connection = DB::connection();
    expect(fn () => app(CfbEloReleaseReadStore::class)->rows($connection, $connection->getPdo(), fn ($q) => $q->limit(1), true, 0))
        ->toThrow(EloAdmissionRefused::class, 'cfb_release_shared_read_requires_owned_transaction');
});

it('rechecks physical ownership after the query configurator', function (): void {
    $connection = DB::connection();
    $pdo = $connection->getPdo();
    try {
        expect(fn () => app(CfbEloReleaseReadStore::class)->rows($connection, $pdo, function ($q) use ($connection): void {
            $q->limit(1);
            $connection->beginTransaction();
        }, false, 0))->toThrow(EloAdmissionRefused::class, 'cfb_release_read_owner_changed');
        expect($connection->transactionLevel())->toBe(1)->and($pdo->inTransaction())->toBeTrue();
    } finally {
        $connection->rollBack();
    }
});

it('refuses a configurator namespace change before executing SQL in the redirected store', function (): void {
    $connection = DB::connection();
    $pdo = $connection->getPdo();
    $prefix = $connection->getTablePrefix();
    $events = 0;
    DB::listen(function () use (&$events): void {
        $events++;
    });
    try {
        expect(fn () => app(CfbEloReleaseReadStore::class)->rows($connection, $pdo, function ($query) use ($connection): void {
            $query->limit(1);
            $connection->setTablePrefix('synthetic_redirect_');
        }, false, 0))->toThrow(EloAdmissionRefused::class, 'cfb_release_read_owner_changed');
        expect($events)->toBe(0)->and($connection->transactionLevel())->toBe(0)->and($pdo->inTransaction())->toBeFalse();
    } finally {
        $connection->setTablePrefix($prefix);
    }
});
