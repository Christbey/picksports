<?php

use App\Exceptions\Predictions\PredictionLifecycleException;
use App\Models\CalculationRelease;
use App\Models\CFB\Team;
use App\Services\Predictions\CalculationReleaseManager;
use Illuminate\Support\Facades\DB;
use Tests\StandaloneEloTestCase;

uses(StandaloneEloTestCase::class);

it('retains the caller transaction through a successful nested release approval', function (): void {
    $release = CalculationRelease::factory()->create(['release_type' => 'rules', 'status' => 'draft']);
    $original = $release->fresh()->getAttributes();
    $connection = DB::connection();
    $pdo = $connection->getPdo();
    $connection->beginTransaction();
    try {
        $caller = Team::factory()->create(['elo_rating' => 1501]);
        $approved = app(CalculationReleaseManager::class)->approve($release, 'synthetic-owner', 'Nested approval control.');
        expect($approved->status)->toBe('approved')->and($connection->transactionLevel())->toBe(1)
            ->and($connection->getRawPdo())->toBe($pdo)->and($pdo->inTransaction())->toBeTrue();
    } finally {
        $connection->rollBack(0);
    }
    expect($release->fresh()->getAttributes())->toBe($original)
        ->and(Team::query()->whereKey($caller->id)->exists())->toBeFalse();
});

it('unwinds only the failed release frame after a callback leaks a savepoint', function (): void {
    $release = CalculationRelease::factory()->create(['release_type' => 'rules', 'status' => 'draft']);
    $original = $release->fresh()->getAttributes();
    $connection = DB::connection();
    $pdo = $connection->getPdo();
    $dispatcher = CalculationRelease::getEventDispatcher();
    CalculationRelease::setEventDispatcher(clone $dispatcher);
    $connection->beginTransaction();
    $caller = Team::factory()->create(['elo_rating' => 1501]);
    $callerRow = DB::table('cfb_teams')->where('id', $caller->id)->first();
    $calls = 0;
    CalculationRelease::saved(function (CalculationRelease $row) use ($release, $connection, &$calls): void {
        if ($row->id === $release->id && $row->status === 'approved') {
            $calls++;
            $connection->beginTransaction();
        }
    });
    try {
        expect(fn () => app(CalculationReleaseManager::class)->approve($release, 'synthetic-owner', 'Leaked savepoint control.'))
            ->toThrow(PredictionLifecycleException::class, 'Calculation release transaction changed during persistence.');
        expect($calls)->toBe(1)->and($connection->transactionLevel())->toBe(1)
            ->and($connection->getRawPdo())->toBe($pdo)->and($pdo->inTransaction())->toBeTrue()
            ->and($release->fresh()->getAttributes())->toBe($original)
            ->and((array) DB::table('cfb_teams')->where('id', $caller->id)->first())->toBe((array) $callerRow);
        $connection->commit();
        expect((array) DB::table('cfb_teams')->where('id', $caller->id)->first())->toBe((array) $callerRow);
    } finally {
        CalculationRelease::setEventDispatcher($dispatcher);
        if ($connection->transactionLevel() > 0) {
            $connection->rollBack(0);
        }
    }
});
