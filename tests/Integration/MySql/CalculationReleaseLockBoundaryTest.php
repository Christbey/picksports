<?php

use App\Models\CalculationRelease;
use App\Services\Predictions\CalculationReleaseManager;
use Illuminate\Support\Facades\DB;
use Tests\StandaloneEloTestCase;

uses(StandaloneEloTestCase::class);

it('fences an actual peer approval on the release row and allows it after owner rollback', function (): void {
    $connection = DB::connection();
    if ($connection->getDriverName() !== 'mysql') {
        throw new RuntimeException('Native release-lock control requires owned disposable MySQL.');
    }
    $release = CalculationRelease::factory()->create(['release_type' => 'rules', 'status' => 'draft']);
    $original = $release->fresh()->getAttributes();
    $alias = 'release_lock_boundary_peer';
    $peerConfiguration = $connection->getConfig();
    unset($peerConfiguration['name']);
    config()->set('database.connections.'.$alias, $peerConfiguration);
    $peer = DB::connection($alias);
    $peerPdo = $peer->getPdo();
    $peerPdo->exec('SET SESSION innodb_lock_wait_timeout = 1');
    $identitySql = 'SELECT @@server_uuid AS server_uuid, DATABASE() AS database_name, CONNECTION_ID() AS session_id';
    $ownerIdentity = $connection->getPdo()->query($identitySql)->fetch(PDO::FETCH_ASSOC);
    $peerIdentity = $peerPdo->query($identitySql)->fetch(PDO::FETCH_ASSOC);
    $peerInput = CalculationRelease::on($alias)->findOrFail($release->id);
    $dispatcher = CalculationRelease::getEventDispatcher();
    CalculationRelease::setEventDispatcher(clone $dispatcher);
    $calls = 0;
    $blocked = null;
    CalculationRelease::retrieved(function (CalculationRelease $row) use ($release, $connection, $peerInput, &$calls, &$blocked): void {
        if ($row->getConnection() !== $connection || $row->id !== $release->id) {
            return;
        }
        $calls++;
        try {
            app(CalculationReleaseManager::class)->approve($peerInput, 'synthetic-peer', 'Actual peer approval lock control.');
        } catch (PDOException $error) {
            $blocked = $error;
        }
        throw new RuntimeException('synthetic-release-owner-rollback');
    });
    try {
        expect($peer->getName())->toBe($alias)
            ->and($peerIdentity['server_uuid'])->toBe($ownerIdentity['server_uuid'])
            ->and($peerIdentity['database_name'])->toBe($ownerIdentity['database_name'])
            ->and((int) $ownerIdentity['session_id'])->toBeGreaterThan(0)
            ->and((int) $peerIdentity['session_id'])->toBeGreaterThan(0)
            ->and((int) $peerIdentity['session_id'])->not->toBe((int) $ownerIdentity['session_id']);
        expect($peerPdo)->not->toBe($connection->getPdo());
        expect(fn () => app(CalculationReleaseManager::class)->approve($release, 'synthetic-owner', 'Hold the actual release row.'))
            ->toThrow(RuntimeException::class, 'synthetic-release-owner-rollback');
        CalculationRelease::setEventDispatcher($dispatcher);
        expect($calls)->toBe(1)->and($blocked)->toBeInstanceOf(PDOException::class)
            ->and($blocked->errorInfo[0] ?? null)->toBe('HY000')
            ->and((int) ($blocked->errorInfo[1] ?? 0))->toBe(1205)
            ->and($connection->transactionLevel())->toBe(0)
            ->and($peer->transactionLevel())->toBe(0)
            ->and($peerPdo->inTransaction())->toBeFalse()
            ->and($release->fresh()->getAttributes())->toBe($original);

        $approved = app(CalculationReleaseManager::class)->approve($peerInput, 'synthetic-peer', 'Same actual peer succeeds after rollback.');
        expect($approved->status)->toBe('approved')
            ->and($release->fresh()->status)->toBe('approved')
            ->and($peer->transactionLevel())->toBe(0)->and($peerPdo->inTransaction())->toBeFalse();
    } finally {
        CalculationRelease::setEventDispatcher($dispatcher);
        if ($peer->transactionLevel() > 0) {
            $peer->rollBack(0);
        }
        DB::purge($alias);
    }
});
