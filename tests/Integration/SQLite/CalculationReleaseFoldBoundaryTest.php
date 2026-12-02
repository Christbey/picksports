<?php

use App\Exceptions\Predictions\PredictionLifecycleException;
use App\Models\CalculationRelease;
use App\Models\SportEvent;
use App\Services\Predictions\CalculationReleaseManager;
use App\Services\Predictions\CalculationReleaseSelector;
use Carbon\CarbonImmutable;
use Tests\StandaloneEloTestCase;

uses(StandaloneEloTestCase::class);

afterEach(fn () => $this->travelBack());

it('selects release windows by the actual instant across the repeated Chicago hour', function (string $scenario, bool $expectsCurrent): void {
    config()->set('app.timezone', 'America/Chicago');
    $this->travelTo(CarbonImmutable::parse('2026-11-01T05:00:00Z'));
    $event = SportEvent::factory()->create(['sport' => 'nfl']);
    $manager = app(CalculationReleaseManager::class);
    $retirement = str_contains($scenario, 'retirement');
    $ambiguousInstant = CarbonImmutable::parse(str_starts_with($scenario, 'past_')
        ? '2026-11-01T06:30:00Z' : '2026-11-01T07:30:00Z');
    $queryAt = CarbonImmutable::parse(str_starts_with($scenario, 'past_')
        ? '2026-11-01T07:15:00Z' : '2026-11-01T06:45:00Z');
    $release = $manager->approve(CalculationRelease::factory()->create(['sport' => 'nfl', 'phase' => 'pregame']),
        'synthetic-clock-owner', 'Synthetic exact-instant window control.',
        $retirement ? CarbonImmutable::parse('2026-11-01T05:00:00Z') : $ambiguousInstant);
    if ($retirement) {
        $release = $manager->retire($release, $ambiguousInstant);
    }
    $clockField = $retirement ? 'retired_at' : 'effective_at';
    expect($release->getRawOriginal($clockField))->toBe('2026-11-01 01:30:00')
        ->and($queryAt->setTimezone('America/Chicago')->format('H:i'))->toBe(str_starts_with($scenario, 'past_') ? '01:15' : '01:45')
        ->and(CalculationRelease::query()->count())->toBe(1);
    $before = $release->fresh()->getAttributes();
    $this->travelTo($queryAt);
    foreach ([$queryAt, null] as $asOf) {
        $selected = null;
        try {
            $selected = app(CalculationReleaseSelector::class)->select($event, 'pregame', $asOf);
        } catch (PredictionLifecycleException $error) {
            if (! str_contains($error->getMessage(), 'found 0')) {
                throw $error;
            }
        }
        expect($selected?->id === $release->id)->toBe($expectsCurrent)
            ->and($release->fresh()->getAttributes())->toBe($before);
    }
})->with([
    'past activation remains current' => ['past_activation', true],
    'future activation stays unavailable' => ['future_activation', false],
    'past retirement stays unavailable' => ['past_retirement', false],
    'future retirement remains current' => ['future_retirement', true],
]);
