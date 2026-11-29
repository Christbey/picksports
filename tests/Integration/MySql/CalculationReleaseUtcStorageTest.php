<?php

use App\Models\CalculationRelease;
use App\Services\Predictions\CalculationReleaseManager;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\StandaloneEloTestCase;

uses(StandaloneEloTestCase::class);

it('retains six-digit UTC release facts independently of the native SQL session timezone', function (string $sessionZone): void {
    $connection = DB::connection();
    if ($connection->getDriverName() !== 'mysql') {
        throw new RuntimeException('Native UTC storage control requires owned disposable MySQL.');
    }
    $pdo = $connection->getPdo();
    $originalZone = $pdo->query('SELECT @@session.time_zone')->fetchColumn();
    $setZone = static function (string $zone) use ($pdo): void {
        $statement = $pdo->prepare('SET SESSION time_zone = ?');
        $statement->execute([$zone]);
    };
    try {
        config()->set('app.timezone', 'America/Chicago');
        $setZone($sessionZone);
        $this->travelTo(CarbonImmutable::parse('2026-11-01T05:00:00.123456Z'));
        $manager = app(CalculationReleaseManager::class);
        $release = $manager->approve(CalculationRelease::factory()->create(['sport' => 'nfl']),
            'synthetic-storage-owner', 'Synthetic native clock control.',
            CarbonImmutable::parse('2026-11-01T06:30:00.500001Z'));
        $release = $manager->retire($release, CarbonImmutable::parse('2026-11-01T07:30:00.500002Z'));
        $this->travelTo(CarbonImmutable::parse('2026-11-01T08:30:00.500003Z'));
        $release = $manager->invalidate($release, 'Synthetic native invalidation control.');
        $expected = [
            'effective_at_utc' => '2026-11-01 06:30:00.500001',
            'approved_at_utc' => '2026-11-01 05:00:00.123456',
            'retired_at_utc' => '2026-11-01 07:30:00.500002',
            'invalidated_at_utc' => '2026-11-01 08:30:00.500003',
        ];
        foreach ([$sessionZone, '+00:00', '+09:00'] as $zone) {
            $setZone($zone);
            $fresh = $release->fresh();
            foreach ($expected as $field => $value) {
                expect($fresh->getRawOriginal($field))->toBe($value)
                    ->and($fresh->{$field}->format('Y-m-d H:i:s.u'))->toBe($value)
                    ->and($fresh->{$field}->getOffset())->toBe(0);
            }
        }
        $statement = $pdo->prepare('SELECT COLUMN_NAME, DATA_TYPE, DATETIME_PRECISION, IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME IN (?, ?, ?, ?) ORDER BY COLUMN_NAME');
        $statement->execute(['calculation_releases', ...array_keys($expected)]);
        $columns = $statement->fetchAll(PDO::FETCH_ASSOC);
        expect(count($columns))->toBe(4);
        foreach ($columns as $column) {
            expect($column['DATA_TYPE'])->toBe('datetime')
                ->and((int) $column['DATETIME_PRECISION'])->toBe(6)
                ->and($column['IS_NULLABLE'])->toBe('YES');
        }
        expect($connection->getRawPdo())->toBe($pdo)
            ->and($connection->transactionLevel())->toBe(0)
            ->and($pdo->inTransaction())->toBeFalse();
    } finally {
        $this->travelBack();
        $setZone($originalZone);
    }
})->with(['UTC session' => ['+00:00'], 'offset session' => ['+09:00']]);
