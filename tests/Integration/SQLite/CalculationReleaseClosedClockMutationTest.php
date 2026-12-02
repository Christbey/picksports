<?php

use App\Models\CalculationRelease;
use App\Services\Predictions\CalculationReleaseManager;
use App\Services\Predictions\CanonicalPayloadHasher;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\StandaloneEloTestCase;

uses(StandaloneEloTestCase::class);
beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-09-02T12:00:00Z'));
});
afterEach(fn () => $this->travelBack());

function syntheticApprovedLifecycleRelease(): CalculationRelease
{
    $configuration = ['synthetic_monotonic_lifecycle_control' => true];
    $draft = CalculationRelease::factory()->create(['sport' => 'nfl', 'phase' => 'pregame',
        'calculator_name' => 'synthetic-monotonic-control', 'release_type' => 'rules', 'semantic_version' => '1.0.0',
        'code_revision' => str_repeat('a', 40), 'input_schema_version' => 'synthetic-v1',
        'configuration' => $configuration, 'configuration_hash' => app(CanonicalPayloadHasher::class)->hash($configuration),
        'status' => 'draft', 'effective_at' => null, 'approved_at' => null, 'retired_at' => null, 'invalidated_at' => null,
        'effective_at_utc' => null, 'approved_at_utc' => null, 'retired_at_utc' => null, 'invalidated_at_utc' => null,
        'approved_by' => null, 'approval_reason' => null, 'invalidation_reason' => null]);
    $manager = app(CalculationReleaseManager::class);
    $approved = $manager->approve($draft, 'synthetic-owner', 'Genuine synthetic lifecycle approval.');

    return $approved;
}

function syntheticClosedLifecycleRelease(): CalculationRelease
{
    return app(CalculationReleaseManager::class)->retire(syntheticApprovedLifecycleRelease());
}

it('refuses rewriting a genuinely closed retirement clock through the instance API', function (string $field): void {
    $retired = syntheticClosedLifecycleRelease();
    $before = (array) DB::table('calculation_releases')->where('id', $retired->id)->first();
    expect(fn () => $retired->update([$field => now()->addDay()]))->toThrow(LogicException::class);
    expect((array) DB::table('calculation_releases')->where('id', $retired->id)->first())->toBe($before)
        ->and(DB::connection()->transactionLevel())->toBe(0);
})->with(['retired_at', 'retired_at_utc']);

it('does not replace a known closed retirement with unknown or future invalidation through an instance save', function (bool $future): void {
    $retired = syntheticClosedLifecycleRelease();
    $before = (array) DB::table('calculation_releases')->where('id', $retired->id)->first();
    expect(fn () => $retired->update(['status' => 'invalidated', 'invalidated_at' => now(),
        'invalidated_at_utc' => $future ? now()->addDay() : null,
        'invalidation_reason' => 'Synthetic contradictory invalidation clock.']))->toThrow(LogicException::class);
    expect((array) DB::table('calculation_releases')->where('id', $retired->id)->first())->toBe($before)
        ->and(DB::connection()->transactionLevel())->toBe(0);
})->with([false, true]);

it('preserves ordinary manager invalidation and no-op touches of a retired release', function (): void {
    $retired = syntheticClosedLifecycleRelease();
    $retirement = $retired->getRawOriginal('retired_at_utc');
    $retired->retired_at_utc = $retired->retired_at_utc;
    expect($retired->save())->toBeTrue();
    $invalidated = app(CalculationReleaseManager::class)->invalidate($retired, 'Genuine synthetic invalidation.');
    expect($invalidated->status)->toBe('invalidated')->and($invalidated->getRawOriginal('retired_at_utc'))->toBe($retirement)
        ->and($invalidated->invalidated_at_utc->equalTo(now()->utc()))->toBeTrue()
        ->and(DB::connection()->transactionLevel())->toBe(0);
});

it('refuses unpaired invalidation clocks while retaining retired status', function (string $field): void {
    $retired = syntheticClosedLifecycleRelease();
    $before = (array) DB::table('calculation_releases')->where('id', $retired->id)->first();
    expect(fn () => $retired->update([$field => now()]))->toThrow(LogicException::class);
    expect((array) DB::table('calculation_releases')->where('id', $retired->id)->first())->toBe($before)
        ->and(DB::connection()->transactionLevel())->toBe(0);
})->with(['invalidated_at', 'invalidated_at_utc']);

it('uses the locked retired row when an honestly stale approved instance attempts a new retirement clock', function (): void {
    $approved = syntheticApprovedLifecycleRelease();
    $retired = app(CalculationReleaseManager::class)->retire($approved);
    $before = (array) DB::table('calculation_releases')->where('id', $retired->id)->first();
    expect($approved->status)->toBe('approved');
    expect(fn () => $approved->update(['status' => 'retired', 'retired_at' => now()->addDay(), 'retired_at_utc' => now()->addDay()]))
        ->toThrow(LogicException::class);
    expect((array) DB::table('calculation_releases')->where('id', $retired->id)->first())->toBe($before)
        ->and(DB::connection()->transactionLevel())->toBe(0);
});

it('retains initial scheduled retirement and permits genuine immediate manager invalidation', function (): void {
    $approved = syntheticApprovedLifecycleRelease();
    $manager = app(CalculationReleaseManager::class);
    $retired = $manager->retire($approved, now()->addDay()->toImmutable());
    $scheduled = $retired->getRawOriginal('retired_at_utc');
    $invalidated = $manager->invalidate($retired, 'Cancel the synthetic scheduled retirement.');
    expect($invalidated->status)->toBe('invalidated')->and($invalidated->getRawOriginal('retired_at_utc'))->toBe($scheduled)
        ->and($invalidated->invalidated_at_utc->equalTo(now()->utc()))->toBeTrue()
        ->and(DB::connection()->transactionLevel())->toBe(0);
});
