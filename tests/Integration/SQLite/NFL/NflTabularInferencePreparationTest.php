<?php

use App\Actions\NFL\GeneratePredictionFromHistoricalElo;
use App\Application\Predictions\Data\CalculationReleaseData;
use App\Models\CalculationRelease;
use App\Models\NFL\Game;
use App\Models\NFL\Team;
use App\Services\Infrastructure\OwnedMlRuntimeRelease;
use App\Services\NFL\NflCanonicalTrainingLineage;
use App\Services\NFL\NflTabularModelInferenceService;
use App\Services\NFL\Predictions\NflCalculationReleaseRegistrar;
use App\Services\NFL\Predictions\NflShadowCapacity;
use App\Services\NFL\Predictions\NflTabularInferencePreparation;
use App\Services\NFL\Predictions\NflTabularReleaseRegistrar;
use App\Services\Predictions\CalculationReleaseManager;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\StandaloneEloTestCase;
use Tests\Support\NflCanonicalTrainingLineageFixture;

uses(StandaloneEloTestCase::class, NflCanonicalTrainingLineageFixture::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-03T04:00:00Z'));
    config(['app.code_version' => str_repeat('a', 40), 'nfl_ml.process.command' => ['/synthetic/owned/python', '-m', 'picksports_nfl_ml']]);
    $this->setUpCanonicalTrainingLineageFixture();
    DB::table(NflShadowCapacity::TABLE)->insertOrIgnore(['slot_key' => NflShadowCapacity::KEY]);
    $lineage = app(NflCanonicalTrainingLineage::class);
    $plan = $lineage->inspect($this->artifact->id);
    $lineage->apply($this->artifact->id, $plan['plan_sha256']);
    $this->baseline = app(NflCalculationReleaseRegistrar::class)->register('1.3.2', effectiveAt: now()->subMinute()->toImmutable());
    $registrar = app(NflTabularReleaseRegistrar::class);
    $plan = $registrar->inspect($this->artifact->id, $this->baseline->public_id, ['spread']);
    $result = $registrar->register($this->artifact->id, $this->baseline->public_id, ['spread'], $plan['plan_sha256']);
    $this->release = CalculationRelease::query()->findOrFail($result['release_id']);
    $this->game = Game::factory()->create(['home_team_id' => Team::factory()->create()->id,
        'away_team_id' => Team::factory()->create()->id, 'season' => 2026, 'season_type' => '2', 'week' => 14,
        'game_date' => '2026-12-04', 'game_time' => '01:15:00', 'status' => 'STATUS_SCHEDULED',
        'home_score' => null, 'away_score' => null, 'odds_data' => ['bookmakers' => []]]);
    $this->featureValue = 1500;
    $preview = Mockery::mock(GeneratePredictionFromHistoricalElo::class);
    $preview->shouldReceive('previewTrainingInputs')->andReturnUsing(fn () => ['historical_profile' => 'full-historical',
        'feature_version' => 'nfl-pregame-ml-v3', 'model_version' => 'synthetic-profile',
        'profile_configuration_hash' => str_repeat('b', 64), 'tabular_features' => ['feature_home_elo' => $this->featureValue],
        'outputs' => ['win_probability' => 0.5], 'model_metadata' => []]);
    app()->instance(GeneratePredictionFromHistoricalElo::class, $preview);
    $this->runtimeIdentity = ['synthetic_test_admission' => true];
    $runtime = Mockery::mock(OwnedMlRuntimeRelease::class);
    $runtime->shouldReceive('admission')->with('/synthetic/owned/python')->andReturnUsing(fn () => $this->runtimeIdentity);
    app()->instance(OwnedMlRuntimeRelease::class, $runtime);
    $this->duringInference = fn () => null;
    $this->inferenceCalls = 0;
    $inference = Mockery::mock(NflTabularModelInferenceService::class);
    $inference->shouldReceive('predict')->andReturnUsing(function ($artifact, $features, $capacity) {
        // Controlled execution seam verifies real preparation/capacity coordination, not native runtime qualification.
        expect(DB::connection()->transactionLevel())->toBe(0)->and($features)->toBe(['feature_home_elo' => 1500]);
        $capacity->assertExecutionAllowed();
        $this->inferenceCalls++;
        ($this->duringInference)();

        return ['artifact_id' => $this->artifact->id, 'model_run_id' => $this->training->metadata['python_model_run_id'],
            'dataset_hash' => $this->artifact->dataset_hash, 'feature_hash' => str_repeat('c', 64),
            'home_win_probability' => 0.6, 'expected_home_margin' => 3.0, 'expected_total' => 44.0,
            'home_cover_probability' => null, 'over_probability' => null, 'uncertainty' => 0.7];
    });
    app()->instance(NflTabularModelInferenceService::class, $inference);
});

afterEach(function () {
    $this->travelBack();
    $this->tearDownCanonicalTrainingLineageFixture();
});

it('prepares an exact fresh frozen forecast outside SQL without granting publication or changing model approval', function () {
    $before = $this->artifact->fresh()->getRawOriginal();
    $this->duringInference = fn () => $this->travel(1)->seconds();
    $result = app(NflTabularInferencePreparation::class)->prepare($this->game->id, CalculationReleaseData::fromModel($this->release));
    expect($result['preparation']['publication_authorized'])->toBeFalse()
        ->and($result['frozen_forecast']['capture']['observed_at_utc'])->toBe('2026-12-03T04:00:00.000000Z')
        ->and($result['frozen_forecast']['inferred_at_utc'])->toBe('2026-12-03T04:00:01.000000Z')
        ->and($result['frozen_forecast']['capture']['features'])->toBe(['feature_home_elo' => 1500])
        ->and($this->artifact->fresh()->getRawOriginal())->toBe($before)->and($this->release->fresh()->status)->toBe('draft')
        ->and(DB::table(NflShadowCapacity::TABLE)->value('owner_token'))->toBeNull();
});

it('verifies registered source after baseline retirement while fresh registration still requires the current baseline', function () {
    $this->baseline->update(['status' => 'retired', 'retired_at' => now(), 'retired_at_utc' => now('UTC')]);
    config(['app.code_version' => str_repeat('d', 40)]);
    $result = app(NflTabularInferencePreparation::class)->prepare($this->game->id, CalculationReleaseData::fromModel($this->release));
    expect($result['preparation']['publication_authorized'])->toBeFalse()
        ->and($this->release->fresh()->code_revision)->toBe(str_repeat('a', 40));
    expect(fn () => app(NflTabularReleaseRegistrar::class)->inspect($this->artifact->id, $this->baseline->public_id, ['spread']))
        ->toThrow(RuntimeException::class, 'unique current release');
});

it('refuses a changed frame, stored game, source artifact, runtime or cutoff during inference', function (string $mutation) {
    $this->duringInference = function () use ($mutation) {
        match ($mutation) {
            'frame' => $this->featureValue = 1510,
            'game' => $this->game->update(['odds_data' => ['bookmakers' => [], 'changed' => true]]),
            'artifact' => $this->artifact->update(['model_version' => 'changed']),
            'runtime' => $this->runtimeIdentity = ['synthetic_test_admission' => 'changed'],
            'cutoff' => $this->travelTo(CarbonImmutable::parse('2026-12-04T01:15:00Z')),
        };
    };
    expect(fn () => app(NflTabularInferencePreparation::class)->prepare($this->game->id, CalculationReleaseData::fromModel($this->release)))
        ->toThrow(RuntimeException::class);
    expect(DB::table(NflShadowCapacity::TABLE)->value('owner_token'))->toBeNull()
        ->and($this->release->fresh()->status)->toBe('draft');
})->with(['frame', 'game', 'artifact', 'runtime', 'cutoff']);

it('refuses busy capacity without starting inference or taking over the owner', function () {
    $owner = new NflShadowCapacity;
    $owner->claim();
    try {
        expect(fn () => app(NflTabularInferencePreparation::class)->prepare($this->game->id, CalculationReleaseData::fromModel($this->release)))
            ->toThrow(RuntimeException::class, 'capacity is busy');
        expect($this->inferenceCalls)->toBe(0);
        $owner->assertHeld();
    } finally {
        $owner->release();
    }
});

it('releases only its own capacity after inference failure and leaves the release unchanged', function () {
    $this->duringInference = fn () => throw new RuntimeException('synthetic process failure');
    expect(fn () => app(NflTabularInferencePreparation::class)->prepare($this->game->id, CalculationReleaseData::fromModel($this->release)))
        ->toThrow(RuntimeException::class, 'synthetic process failure');
    expect(DB::table(NflShadowCapacity::TABLE)->value('owner_token'))->toBeNull()
        ->and($this->release->fresh()->status)->toBe('draft');
});

it('refuses an invalidated retained baseline before executing a challenger', function () {
    app(CalculationReleaseManager::class)->invalidate($this->baseline, 'Synthetic retained baseline refusal control');
    expect(fn () => app(NflTabularInferencePreparation::class)->prepare($this->game->id, CalculationReleaseData::fromModel($this->release)))
        ->toThrow(RuntimeException::class, 'admitted frozen full-model baseline');
    expect($this->inferenceCalls)->toBe(0)->and(DB::table(NflShadowCapacity::TABLE)->value('owner_token'))->toBeNull();
});

it('refuses a caller-modified release instead of treating its configuration as stored authority', function () {
    $this->release->configuration_hash = str_repeat('f', 64);
    expect(fn () => app(NflTabularInferencePreparation::class)->prepare($this->game->id, CalculationReleaseData::fromModel($this->release)))
        ->toThrow(RuntimeException::class, 'admitted stored definition');
    expect($this->inferenceCalls)->toBe(0)->and(DB::table(NflShadowCapacity::TABLE)->value('owner_token'))->toBeNull();
});

it('refuses preparation inside an inherited transaction before starting inference', function () {
    DB::beginTransaction();
    try {
        expect(fn () => app(NflTabularInferencePreparation::class)->prepare($this->game->id, CalculationReleaseData::fromModel($this->release)))
            ->toThrow(RuntimeException::class, 'standalone execution');
        expect($this->inferenceCalls)->toBe(0);
    } finally {
        DB::rollBack();
    }
});
