<?php

use App\Exceptions\Predictions\PredictionLifecycleException;
use App\Models\CalculationRelease;
use App\Models\SportEvent;
use App\Services\Predictions\CalculationReleaseManager;
use App\Services\Predictions\CalculationReleaseSelector;
use App\Services\Predictions\CalculationReleaseWindow;
use App\Services\Predictions\CanonicalSportCutoverReadinessService;
use App\Services\Predictions\LegacyCalculationReleaseClock;
use Carbon\CarbonImmutable;
use Tests\StandaloneEloTestCase;

uses(StandaloneEloTestCase::class);

afterEach(fn () => $this->travelBack());

it('preserves the exact inclusive start and exclusive end to six fractional digits', function (): void {
    config()->set('app.timezone', 'America/Chicago');
    $this->travelTo(CarbonImmutable::parse('2026-11-01T05:00:00.123456Z'));
    $event = SportEvent::factory()->create(['sport' => 'nfl']);
    $start = CarbonImmutable::parse('2026-11-01T06:30:00.500001Z');
    $end = CarbonImmutable::parse('2026-11-01T07:30:00.500002Z');
    $manager = app(CalculationReleaseManager::class);
    $release = $manager->approve(CalculationRelease::factory()->create(['sport' => 'nfl']),
        'synthetic-clock-owner', 'Synthetic precision control.', $start);
    $release = $manager->retire($release, $end);
    expect($release->getRawOriginal('effective_at_utc'))->toBe('2026-11-01 06:30:00.500001')
        ->and($release->getRawOriginal('approved_at_utc'))->toBe('2026-11-01 05:00:00.123456')
        ->and($release->getRawOriginal('retired_at_utc'))->toBe('2026-11-01 07:30:00.500002');
    $before = $release->fresh()->getAttributes();
    foreach ([[$start->subMicrosecond(), false], [$start, true], [$end->subMicrosecond(), true], [$end, false]] as [$at, $current]) {
        $selected = null;
        try {
            $selected = app(CalculationReleaseSelector::class)->select($event, 'pregame', $at);
        } catch (PredictionLifecycleException $error) {
            if (! str_contains($error->getMessage(), 'found 0')) {
                throw $error;
            }
        }
        expect($selected?->id === $release->id)->toBe($current);
    }
    expect($release->fresh()->getAttributes())->toBe($before)
        ->and(CalculationReleaseWindow::earliest(CalculationRelease::query())->utc()->format('Y-m-d H:i:s.u'))
        ->toBe('2026-11-01 06:30:00.500001');
});

it('refuses ambiguous legacy windows without rewriting historical clocks', function (string $field, string $at): void {
    config()->set('app.timezone', 'America/Chicago');
    $event = SportEvent::factory()->create(['sport' => 'nfl']);
    $release = CalculationRelease::factory()->approved()->create([
        'sport' => 'nfl',
        'status' => $field === 'retired_at' ? 'retired' : 'approved',
        'effective_at' => '2026-11-01 00:00:00',
        $field => '2026-11-01 01:30:00',
    ]);
    $before = $release->fresh()->getAttributes();
    expect(fn () => app(CalculationReleaseSelector::class)->select($event, 'pregame', CarbonImmutable::parse($at)))
        ->toThrow(PredictionLifecycleException::class, 'ambiguous historical instant');
    expect($release->fresh()->getAttributes())->toBe($before)
        ->and($release->getRawOriginal($field.'_utc'))->toBeNull();
})->with([
    'start first hour' => ['effective_at', '2026-11-01T06:45:00Z'],
    'start second hour' => ['effective_at', '2026-11-01T07:15:00Z'],
    'end first hour' => ['retired_at', '2026-11-01T06:45:00Z'],
    'end second hour' => ['retired_at', '2026-11-01T07:15:00Z'],
]);

it('keeps unambiguous legacy selection outside the uncertain interval', function (string $at, bool $current): void {
    config()->set('app.timezone', 'America/Chicago');
    $event = SportEvent::factory()->create(['sport' => 'nfl']);
    $release = CalculationRelease::factory()->approved()->create(['sport' => 'nfl', 'effective_at' => '2026-11-01 01:30:00']);
    $selected = null;
    try {
        $selected = app(CalculationReleaseSelector::class)->select($event, 'pregame', CarbonImmutable::parse($at));
    } catch (PredictionLifecycleException $error) {
        if (! str_contains($error->getMessage(), 'found 0')) {
            throw $error;
        }
    }
    expect($selected?->id === $release->id)->toBe($current);
})->with([
    'both possible starts future' => ['2026-11-01T06:15:00Z', false],
    'both possible starts past' => ['2026-11-01T07:45:00Z', true],
]);

it('does not guess a legacy fold or nonexistent spring instant for archive starts', function (string $wall): void {
    config()->set('app.timezone', 'America/Chicago');
    expect(fn () => LegacyCalculationReleaseClock::uniqueInstant($wall))
        ->toThrow(PredictionLifecycleException::class, 'does not identify one historical instant');
})->with(['2026-11-01 01:30:00', '2026-03-08 02:30:00']);

it('resolves a legacy instant only when the configured zone identifies one candidate', function (string $zone, string $wall, string $utc): void {
    config()->set('app.timezone', $zone);
    expect(LegacyCalculationReleaseClock::uniqueInstant($wall)->toIso8601String())->toBe($utc);
})->with([
    ['America/Chicago', '2026-11-01 03:00:00', '2026-11-01T09:00:00+00:00'],
    ['+05:30', '2026-11-01 03:00:00', '2026-10-31T21:30:00+00:00'],
]);

it('refuses ambiguous legacy event-wall comparisons even when the release instant is known', function (): void {
    config()->set('app.timezone', 'America/Chicago');
    expect(fn () => CalculationReleaseWindow::wallComparisonBoundary(CarbonImmutable::parse('2026-11-01T06:30:00Z')))
        ->toThrow(PredictionLifecycleException::class, 'does not identify one historical instant');
    expect(CalculationReleaseWindow::wallComparisonBoundary(CarbonImmutable::parse('2026-11-01T09:00:00.000001Z')))
        ->toBe('2026-11-01 03:00:00.000001')
        ->and(CalculationReleaseWindow::wallComparisonBoundary(CarbonImmutable::parse('2026-11-01T09:00:00Z')))
        ->toBe('2026-11-01 03:00:00');
});

it('refuses to report a safe cutover when existing event wall clocks cannot distinguish the release instant', function (): void {
    config()->set('app.timezone', 'America/Chicago');
    $release = app(CalculationReleaseManager::class)->approve(
        CalculationRelease::factory()->create(['sport' => 'nfl']),
        'synthetic-readiness-owner', 'Synthetic ambiguous event-clock control.',
        CarbonImmutable::parse('2026-11-01T06:30:00Z'),
    );
    $before = $release->fresh()->getAttributes();
    expect(fn () => app(CanonicalSportCutoverReadinessService::class)->report('nfl'))
        ->toThrow(PredictionLifecycleException::class, 'does not identify one historical instant');
    expect($release->fresh()->getAttributes())->toBe($before);
});
