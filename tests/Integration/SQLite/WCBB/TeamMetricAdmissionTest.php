<?php

use App\Actions\WCBB\GenerateCanonicalPrediction;
use App\Actions\WCBB\GeneratePrediction;
use App\Application\Predictions\Data\CalculationReleaseData;
use App\Application\Predictions\Data\EventInputSnapshotData;
use App\Exceptions\Predictions\PredictionLifecycleException;
use App\Models\CanonicalPrediction;
use App\Models\EventInputSnapshot;
use App\Models\SportEvent;
use App\Models\WCBB\Game;
use App\Models\WCBB\Prediction;
use App\Models\WCBB\Team;
use App\Models\WCBB\TeamMetric;
use App\Services\WCBB\Predictions\WcbbCalculationReleaseRegistrar;
use App\Services\WCBB\Predictions\WcbbCalculator;
use App\Services\WCBB\Predictions\WcbbInputSnapshotBuilder;
use Carbon\CarbonImmutable;
use Tests\StandaloneEloTestCase;

uses(StandaloneEloTestCase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-29 05:00:00', 'America/Chicago'));
    $this->home = Team::factory()->create(['school' => 'Kansas City', 'elo_rating' => 1442]);
    $this->away = Team::factory()->create(['school' => 'Park (MO)', 'elo_rating' => 1500, 'division' => null]);
    $this->event = SportEvent::factory()->create([
        'sport' => 'wcbb', 'season' => 2027, 'season_type' => '2',
        'starts_at' => now()->addHours(8), 'status' => 'STATUS_SCHEDULED',
    ]);
    $tip = $this->event->fresh()->starts_at->utc();
    $this->game = Game::factory()->create([
        'sport_event_id' => $this->event->id, 'home_team_id' => $this->home->id, 'away_team_id' => $this->away->id,
        'season' => 2027, 'season_type' => 2, 'status' => 'STATUS_SCHEDULED',
        'game_date' => $tip->toDateString(), 'game_time' => $tip->toTimeString(), 'home_score' => null, 'away_score' => null,
    ]);
    $this->metric = function (Team $team, int $season = 2027, array $overrides = []): TeamMetric {
        $metric = TeamMetric::query()->create([
            'team_id' => $team->id, 'season' => $season, 'wins' => 3, 'losses' => 3,
            'offensive_efficiency' => 101, 'defensive_efficiency' => 87, 'net_rating' => 14,
            'tempo' => 76.6, 'strength_of_schedule' => 1487.8, 'recent_form_rating' => 0,
            'rest_travel_fatigue' => 0, 'calculation_date' => '2026-11-21', ...$overrides,
        ]);
        if (isset($overrides['updated_at'])) {
            $metric->forceFill(['updated_at' => $overrides['updated_at']])->save();
        }

        return $metric;
    };
});

it('selects game-season metrics before a later prior-season recalculation in both writers', function () {
    ($this->metric)($this->home);
    ($this->metric)($this->away, overrides: ['offensive_efficiency' => 90, 'defensive_efficiency' => 100, 'net_rating' => -10]);
    ($this->metric)($this->home, 2026, [
        'wins' => 0, 'losses' => 6, 'net_rating' => -22.4, 'calculation_date' => '2026-11-28',
        'offensive_efficiency' => 87.9, 'defensive_efficiency' => 110.3,
    ]);
    // Neither a global season default nor previous-season recency selects inputs.
    config()->set('wcbb.season.default', 2026);
    config()->set('wcbb.prediction.use_previous_season_metrics_fallback', true);
    app(WcbbCalculationReleaseRegistrar::class)->register('1.2.0', effectiveAt: now()->subMinute()->toImmutable());
    $prediction = app(GenerateCanonicalPrediction::class)->execute($this->game);
    $inputs = $prediction->calculationRun->inputSnapshot->inputs;
    expect(data_get($inputs, 'home.metrics.record_season'))->toBe(2027)
        ->and(data_get($inputs, 'home.metrics.net_rating'))->toEqual(14)
        ->and(data_get($inputs, 'home.metrics.wins'))->toBe(3);
    $legacy = app(GeneratePrediction::class)->execute($this->game, false);
    expect($legacy)->not->toBeNull()->and((float) $legacy->home_off_eff)->toBe(101.0);
});

it('refuses to publish an average-default opponent with no usable data on either side', function (string $missing, bool $emptySample) {
    $known = $missing === 'away' ? $this->home : $this->away;
    $unknown = $missing === 'away' ? $this->away : $this->home;
    ($this->metric)($known);
    if ($emptySample) {
        ($this->metric)($unknown, overrides: ['wins' => 0, 'losses' => 0]);
    }
    app(WcbbCalculationReleaseRegistrar::class)->register('1.2.0', effectiveAt: now()->subMinute()->toImmutable());
    expect(fn () => app(GenerateCanonicalPrediction::class)->execute($this->game))
        ->toThrow(PredictionLifecycleException::class, "WCBB insufficient team data: {$missing}");
    expect(app(GeneratePrediction::class)->execute($this->game, false))->toBeNull()
        ->and(CanonicalPrediction::query()->count())->toBe(0)
        ->and(EventInputSnapshot::query()->count())->toBe(0)
        ->and(Prediction::query()->count())->toBe(0);
})->with(['away missing' => ['away', false], 'home missing' => ['home', false], 'away empty' => ['away', true], 'home empty' => ['home', true]]);

it('uses only the immediately previous season when explicitly allowed and records its season', function () {
    ($this->metric)($this->home, 2026);
    ($this->metric)($this->away);
    $release = app(WcbbCalculationReleaseRegistrar::class)->register('1.2.0', effectiveAt: now()->subMinute()->toImmutable());
    $snapshot = app(WcbbInputSnapshotBuilder::class)->build($this->event, CalculationReleaseData::fromModel($release));
    expect(data_get($snapshot->inputs, 'home.metrics.record_season'))->toBe(2026);
});

it('recovers an empty current row only through the explicitly frozen prior-season recovery policy', function () {
    ($this->metric)($this->home, overrides: ['wins' => 0, 'losses' => 0]);
    ($this->metric)($this->home, 2026);
    ($this->metric)($this->away);
    $release = app(WcbbCalculationReleaseRegistrar::class)->register('1.2.0', effectiveAt: now()->subMinute()->toImmutable());
    $snapshot = app(WcbbInputSnapshotBuilder::class)->build($this->event, CalculationReleaseData::fromModel($release));
    expect(data_get($snapshot->inputs, 'home.metrics.record_season'))->toBe(2026)
        ->and(data_get($release->configuration, 'inputs.recover_invalid_team_metrics'))->toBeTrue();
});

it('rejects disabled old future-observed and future-calculated fallbacks', function (int $season, array $overrides, bool $allowPrior) {
    config()->set('wcbb.prediction.canonical.use_previous_season_metrics_fallback', $allowPrior);
    ($this->metric)($this->home, $season, $overrides);
    ($this->metric)($this->away);
    $release = app(WcbbCalculationReleaseRegistrar::class)->register('1.2.0', effectiveAt: now()->subMinute()->toImmutable());
    expect(fn () => app(WcbbInputSnapshotBuilder::class)->build($this->event, CalculationReleaseData::fromModel($release)))
        ->toThrow(PredictionLifecycleException::class, 'home requires usable season metrics');
})->with([
    'disabled' => [2026, [], false],
    'too old' => [2025, [], true],
    'future season' => [2028, [], true],
    'future observation' => [2027, ['updated_at' => '2026-11-30 05:00:00'], true],
    'future calculation' => [2027, ['calculation_date' => '2026-11-30'], true],
    'invalid prior sample' => [2026, ['wins' => 0, 'losses' => 0], true],
    'invalid current efficiency' => [2027, ['offensive_efficiency' => 0], true],
]);

it('refuses missing metrics even if the calculator is called directly with a previously valid snapshot', function () {
    ($this->metric)($this->home);
    ($this->metric)($this->away);
    $release = CalculationReleaseData::fromModel(app(WcbbCalculationReleaseRegistrar::class)->register('1.2.0', effectiveAt: now()->subMinute()->toImmutable()));
    $snapshot = app(WcbbInputSnapshotBuilder::class)->build($this->event, $release);
    $inputs = $snapshot->inputs;
    $inputs['away']['metrics'] = null;
    $bad = new EventInputSnapshotData(
        schemaVersion: $snapshot->schemaVersion, inputs: $inputs, capturedAt: $snapshot->capturedAt,
        cutoffAt: $snapshot->cutoffAt, latestSourceAvailableAt: $snapshot->latestSourceAvailableAt,
        sourceTimestamps: $snapshot->sourceTimestamps, pregameSafetyStatus: 'verified',
    );
    expect(fn () => app(WcbbCalculator::class)->calculate($bad, $release))
        ->toThrow(PredictionLifecycleException::class, 'away requires usable season metrics');
});

it('keeps stored forecasts unchanged and rechecks inputs when the same generator is reused', function () {
    ($this->metric)($this->home);
    $away = ($this->metric)($this->away);
    app(WcbbCalculationReleaseRegistrar::class)->register('1.2.0', effectiveAt: now()->subMinute()->toImmutable());
    $canonicalGenerator = app(GenerateCanonicalPrediction::class);
    $legacyGenerator = app(GeneratePrediction::class);
    $canonical = $canonicalGenerator->execute($this->game);
    $legacy = $legacyGenerator->execute($this->game, false);
    $canonicalBefore = $canonical->fresh()->getAttributes();
    $legacyBefore = $legacy->fresh()->getAttributes();
    $snapshotCount = EventInputSnapshot::query()->count();
    $away->delete();

    expect(fn () => $canonicalGenerator->execute($this->game))
        ->toThrow(PredictionLifecycleException::class, 'away requires usable season metrics');
    expect($legacyGenerator->execute($this->game, false))->toBeNull()
        ->and($canonical->fresh()->getAttributes())->toBe($canonicalBefore)
        ->and($legacy->fresh()->getAttributes())->toBe($legacyBefore)
        ->and(CanonicalPrediction::query()->count())->toBe(1)
        ->and(EventInputSnapshot::query()->count())->toBe($snapshotCount);
});
