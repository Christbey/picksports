<?php

use App\Actions\NFL\GeneratePredictionFromHistoricalElo;
use App\Application\Predictions\Data\CalculationReleaseData;
use App\Exceptions\Predictions\PredictionLifecycleException;
use App\Models\CalculationRelease;
use App\Models\EventInputSnapshot;
use App\Models\NFL\Game;
use App\Models\NFL\Team;
use App\Models\SportEvent;
use App\Services\Infrastructure\OwnedMlRuntimeRelease;
use App\Services\NFL\NflCanonicalTrainingLineage;
use App\Services\NFL\NflTabularModelInferenceService;
use App\Services\NFL\Predictions\NflBaselineRecoveryRegistrar;
use App\Services\NFL\Predictions\NflCalculationReleaseRegistrar;
use App\Services\NFL\Predictions\NflCalculator;
use App\Services\NFL\Predictions\NflFrozenInputSnapshot;
use App\Services\NFL\Predictions\NflInputSnapshotBuilder;
use App\Services\NFL\Predictions\NflPregameMarketSnapshot;
use App\Services\NFL\Predictions\NflRecommendationInputBuilder;
use App\Services\NFL\Predictions\NflShadowCapacity;
use App\Services\NFL\Predictions\NflTabularInferencePreparation;
use App\Services\NFL\Predictions\NflTabularReleaseRegistrar;
use App\Services\OddsApi\GameOddsSnapshotRecorder;
use App\Services\Predictions\CalculationReleaseManager;
use App\Services\Predictions\CalculationReleaseSelector;
use App\Services\Predictions\CanonicalPayloadHasher;
use App\Services\Predictions\ModelRunRecorder;
use App\Services\Predictions\PredictionLifecycleOrchestrator;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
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
    $this->qbFormOverrides = [];
    $preview = Mockery::mock(GeneratePredictionFromHistoricalElo::class);
    $preview->shouldReceive('previewTrainingInputs')->andReturnUsing(fn () => ['historical_profile' => 'full-historical',
        'feature_version' => 'nfl-pregame-ml-v3', 'model_version' => 'synthetic-profile',
        'profile_configuration_hash' => str_repeat('b', 64), 'tabular_features' => ['feature_home_elo' => $this->featureValue],
        'outputs' => ['win_probability' => 0.5], 'model_metadata' => ['qb_form' => array_replace_recursive([
            'home' => ['qb_id' => 101, 'depth_chart_game_link' => ['snapshot_id' => 11,
                'snapshot_uuid' => 'synthetic-home-snapshot', 'observed_at' => '2026-12-03T03:00:00+00:00',
                'as_of' => now()->toIso8601String(), 'source' => 'append_only_snapshot'],
                'depth_chart_updated_at' => '2026-12-03 02:00:00', 'availability_exclusions' => []],
            'away' => ['qb_id' => 102, 'depth_chart_game_link' => ['snapshot_id' => 12,
                'snapshot_uuid' => 'synthetic-away-snapshot', 'observed_at' => '2026-12-03T03:00:00+00:00',
                'as_of' => now()->toIso8601String(), 'source' => 'append_only_snapshot'],
                'depth_chart_updated_at' => '2026-12-03 02:00:00', 'availability_exclusions' => []],
        ], $this->qbFormOverrides)]]);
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
    $this->canonicalInputs = function () {
        $event = SportEvent::factory()->create(['sport' => 'nfl', 'season' => 2026, 'season_type' => '2',
            'week' => 14, 'starts_at' => CarbonImmutable::parse('2026-12-04T01:15:00Z')->setTimezone(config('app.timezone')), 'status' => 'STATUS_SCHEDULED']);
        $this->game->update(['sport_event_id' => $event->id]);
        $recommendation = Mockery::mock(NflRecommendationInputBuilder::class);
        $recommendation->shouldReceive('capture')->andReturnUsing(function ($game) {
            return ['version' => NflRecommendationInputBuilder::VERSION, 'numeric_contract' => NflRecommendationInputBuilder::NUMERIC_CONTRACT,
                'model_version' => 'synthetic-public-baseline', 'runtime_configuration_hash' => app(ModelRunRecorder::class)->configHash('nfl'), 'market_input_payload_hash' => app(CanonicalPayloadHasher::class)->hash($game->odds_data),
                'market_input_selection' => [], 'outputs' => ['predicted_spread' => 1.0, 'predicted_total' => 46.0,
                    'win_probability' => 0.55, 'confidence_score' => 70], 'model_metadata' => [], 'captured_at' => now()->toIso8601String()];
        });
        app()->instance(NflRecommendationInputBuilder::class, $recommendation);
        $market = Mockery::mock(NflPregameMarketSnapshot::class);
        $market->shouldReceive('capture')->andReturnUsing(fn ($game, $capturedAt) => ['available' => true,
            'captured_at' => $capturedAt->toIso8601String(), 'model_input_payload_hash' => app(CanonicalPayloadHasher::class)->hash($game->odds_data),
            'quotes' => []]);
        app()->instance(NflPregameMarketSnapshot::class, $market);

        return $event;
    };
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
        ->and(data_get($result, 'frozen_forecast.capture.qb_form_context.home.depth_chart_game_link.as_of'))->toBe('2026-12-02T22:00:00-06:00')
        ->and(data_get($result, 'frozen_forecast.capture.qb_form_context.away.depth_chart_game_link.observed_at'))->toBe('2026-12-03T03:00:00+00:00')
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

it('refuses changed QB source facts even when the query clock advances', function (string $side, string $path, mixed $changed) {
    $before = [$this->release->fresh()->getRawOriginal(), $this->artifact->fresh()->getRawOriginal(), $this->game->fresh()->getRawOriginal()];
    $this->duringInference = function () use ($side, $path, $changed) {
        $this->travel(1)->seconds();
        data_set($this->qbFormOverrides, $side.'.'.$path, $changed);
    };
    expect(fn () => app(NflTabularInferencePreparation::class)->prepare($this->game->id, CalculationReleaseData::fromModel($this->release)))
        ->toThrow(RuntimeException::class, 'source, runtime or pregame cutoff changed');
    expect([$this->release->fresh()->getRawOriginal(), $this->artifact->fresh()->getRawOriginal(), $this->game->fresh()->getRawOriginal()])->toBe($before)
        ->and(DB::table(NflShadowCapacity::TABLE)->value('owner_token'))->toBeNull();
})->with(['home', 'away'])->with([
    'QB identity' => ['qb_id', 103],
    'snapshot identity' => ['depth_chart_game_link.snapshot_id', 99],
    'snapshot UUID' => ['depth_chart_game_link.snapshot_uuid', 'different-source-snapshot'],
    'provider observation' => ['depth_chart_game_link.observed_at', '2026-12-03T03:30:00+00:00'],
    'source kind' => ['depth_chart_game_link.source', 'live_mutable_depth_chart'],
    'provider update' => ['depth_chart_updated_at', '2026-12-03 03:00:00'],
    'availability' => ['availability_exclusions', [101, 102]],
]);

it('refuses invalid or backwards QB query clocks instead of removing them unchecked', function (string $side, mixed $clock) {
    $this->duringInference = function () use ($side, $clock) {
        $this->travel(1)->seconds();
        data_set($this->qbFormOverrides, $side.'.depth_chart_game_link.as_of', $clock);
    };
    expect(fn () => app(NflTabularInferencePreparation::class)->prepare($this->game->id, CalculationReleaseData::fromModel($this->release)))
        ->toThrow(RuntimeException::class, 'source, runtime or pregame cutoff changed');
    expect($this->release->fresh()->status)->toBe('draft')
        ->and(DB::table(NflShadowCapacity::TABLE)->value('owner_token'))->toBeNull();
})->with(['home', 'away'])->with([
    'future query' => ['2026-12-03T04:01:00+00:00'],
    'backwards query' => ['2026-12-03T03:59:59+00:00'],
    'relative date' => ['now'],
    'invalid calendar date' => ['2026-11-33T04:00:00+00:00'],
    'null query' => [null],
]);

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

it('captures selected tabular projections through the real canonical builder without copying baseline confidence', function () {
    $event = ($this->canonicalInputs)();
    $this->duringInference = fn () => $this->travel(1)->seconds();
    $release = CalculationReleaseData::fromModel($this->release);
    $snapshot = app(NflInputSnapshotBuilder::class)->build($event, $release);
    expect(['captured' => $snapshot->capturedAt->utc()->format('Y-m-d\TH:i:s.u\Z'),
        'cutoff' => $snapshot->cutoffAt->utc()->format('Y-m-d\TH:i:s.u\Z'),
        'latest' => $snapshot->latestSourceAvailableAt->utc()->format('Y-m-d\TH:i:s.u\Z')])
        ->toBe(['captured' => '2026-12-03T04:00:01.000000Z', 'cutoff' => '2026-12-04T01:15:00.000000Z', 'latest' => '2026-12-03T04:00:01.000000Z']);
    $output = app(NflCalculator::class)->calculate($snapshot, $release);
    $markets = collect($output->markets)->keyBy(fn ($market) => $market->marketType.':'.$market->selection);
    expect($snapshot->sourceTimestamps['tabular_canonical_capture'])->toBe('2026-12-03T04:00:00.000000Z')
        ->and($snapshot->sourceTimestamps['tabular_inference'])->toBe('2026-12-03T04:00:01.000000Z')
        ->and($snapshot->inputs['tabular_preparation']['publication_authorized'])->toBeFalse()
        ->and($markets['spread:home']->projectedLine)->toBe(-3.0)->and($markets['spread:home']->confidenceScore)->toBeNull()
        ->and($markets['total:combined']->projectedLine)->toBe(46.0)->and($markets['total:combined']->confidenceScore)->toBe(70.0)
        ->and($markets['moneyline:home']->probability)->toBe(0.55);
});

it('stores a canonical draft with selected market values through the real orchestrator without publishing or approving it', function () {
    $event = ($this->canonicalInputs)();
    // Controlled draft selection exercises persistence; it grants no production selection or approval authority.
    $selector = Mockery::mock(CalculationReleaseSelector::class);
    $selector->shouldReceive('select')->once()->andReturn($this->release);
    app()->instance(CalculationReleaseSelector::class, $selector);
    $prediction = app(PredictionLifecycleOrchestrator::class)->generate($event, app(NflInputSnapshotBuilder::class), app(NflCalculator::class));
    $stored = $prediction->fresh(['markets', 'calculationRun.inputSnapshot']);
    expect($stored->publication_state)->toBe('draft')->and($stored->published_at)->toBeNull()
        ->and($stored->markets->firstWhere('market_type', 'spread')->projected_line)->toEqual(-3)
        ->and($stored->markets->firstWhere('market_type', 'spread')->confidence_score)->toBeNull()
        ->and($stored->markets->firstWhere('market_type', 'total')->projected_line)->toEqual(46)
        ->and(data_get($stored->calculationRun->inputSnapshot->inputs, 'tabular_forecast.inference.artifact_id'))->toBe($this->artifact->id)
        ->and($this->release->fresh()->status)->toBe('draft');
});

it('refuses a canonical kickoff that differs from the game capture before storing a snapshot', function () {
    $event = ($this->canonicalInputs)();
    $event->update(['starts_at' => $event->starts_at->addHours(6)]);
    expect(fn () => app(NflInputSnapshotBuilder::class)->build($event, CalculationReleaseData::fromModel($this->release)))
        ->toThrow(PredictionLifecycleException::class, 'canonical cutoff');
    expect(EventInputSnapshot::query()->count())->toBe(0);
});

it('clears refused tabular state before the same builder captures a baseline forecast', function () {
    $event = ($this->canonicalInputs)();
    $builder = app(NflInputSnapshotBuilder::class);
    $this->duringInference = fn () => throw new RuntimeException('synthetic refused candidate');
    expect(fn () => $builder->build($event, CalculationReleaseData::fromModel($this->release)))
        ->toThrow(RuntimeException::class, 'synthetic refused candidate');
    $snapshot = $builder->build($event, CalculationReleaseData::fromModel($this->baseline));
    $output = app(NflCalculator::class)->calculate($snapshot, CalculationReleaseData::fromModel($this->baseline));
    expect($snapshot->inputs)->not->toHaveKey('tabular_forecast')->not->toHaveKey('tabular_preparation')
        ->and($snapshot->sourceTimestamps)->not->toHaveKey('tabular_canonical_capture')->not->toHaveKey('tabular_inference')
        ->and(collect($output->markets)->firstWhere('marketType', 'spread')->projectedLine)->toBe(-1.0)
        ->and($this->inferenceCalls)->toBe(1);
});

it('refuses a prepared candidate when recommendation and paired quotes were frozen from different market bytes', function () {
    $event = ($this->canonicalInputs)();
    $recommendation = Mockery::mock(NflRecommendationInputBuilder::class);
    $recommendation->shouldReceive('capture')->once()->andReturn(['version' => NflRecommendationInputBuilder::VERSION,
        'market_input_payload_hash' => str_repeat('0', 64), 'market_input_selection' => []]);
    app()->instance(NflRecommendationInputBuilder::class, $recommendation);
    expect(fn () => app(NflInputSnapshotBuilder::class)->build($event, CalculationReleaseData::fromModel($this->release)))
        ->toThrow(RuntimeException::class, 'frozen recommendation payload');
    expect(EventInputSnapshot::query()->count())->toBe(0)->and($this->inferenceCalls)->toBe(0);
});

it('freezes candidate and retained baseline markets against real stored two-sided quotes', function () {
    $event = ($this->canonicalInputs)();
    $odds = ['home_team' => 'Synthetic Home', 'away_team' => 'Synthetic Away', 'bookmakers' => [[
        'key' => 'synthetic-book', 'title' => 'Synthetic Book', 'markets' => [
            ['key' => 'h2h', 'outcomes' => [['name' => 'Synthetic Home', 'price' => -120], ['name' => 'Synthetic Away', 'price' => 100]]],
            ['key' => 'spreads', 'outcomes' => [['name' => 'Synthetic Home', 'point' => -2.5, 'price' => -110], ['name' => 'Synthetic Away', 'point' => 2.5, 'price' => -110]]],
            ['key' => 'totals', 'outcomes' => [['name' => 'Over', 'point' => 45.5, 'price' => -110], ['name' => 'Under', 'point' => 45.5, 'price' => -110]]],
        ],
    ]]];
    $this->game->update(['odds_data' => $odds, 'odds_updated_at' => now()->subMinute()]);
    $quotes = app(GameOddsSnapshotRecorder::class)->record('nfl', $this->game,
        ['id' => 'synthetic-canonical-training-control', 'commence_time' => $event->starts_at->toIso8601String()],
        $odds, Carbon::parse(now()->subMinute()), 'synthetic-test');
    app()->instance(NflPregameMarketSnapshot::class, new NflPregameMarketSnapshot);
    $snapshot = app(NflInputSnapshotBuilder::class)->build($event, CalculationReleaseData::fromModel($this->release));
    $output = app(NflCalculator::class)->calculate($snapshot, CalculationReleaseData::fromModel($this->release));
    expect($snapshot->inputs['pregame_market']['available'])->toBeTrue()
        ->and($snapshot->inputs['pregame_market']['game_odds_snapshot_id'])->toBe($quotes->id)
        ->and($snapshot->inputs['pregame_market']['quotes'])->toHaveCount(6)
        ->and($snapshot->inputs['pregame_market']['model_input_payload_hash'])->toBe($snapshot->inputs['tabular_forecast']['capture']['canonical_market_binding']['payload_sha256'])
        ->and(collect($output->markets)->firstWhere('marketType', 'spread')->projectedLine)->toBe(-3.0)
        ->and(collect($output->markets)->firstWhere('marketType', 'total')->projectedLine)->toBe(46.0);
});

it('recomputes the qualified recovery baseline without executing the challenger or using rules fallback projections', function () {
    $event = ($this->canonicalInputs)();
    $service = app(NflBaselineRecoveryRegistrar::class);
    $plan = $service->inspect($this->release->id);
    $registered = $service->register($this->release->id, $plan['plan_sha256']);
    $recovery = CalculationRelease::query()->findOrFail($registered['release_id']);
    $snapshot = app(NflInputSnapshotBuilder::class)->build($event, CalculationReleaseData::fromModel($recovery));
    $output = app(NflCalculator::class)->calculate($snapshot, CalculationReleaseData::fromModel($recovery));
    expect($output->metadata['forecast_model_version'])->toBe('synthetic-public-baseline')
        ->and(collect($output->markets)->firstWhere('marketType', 'spread')->projectedLine)->toBe(-1.0)
        ->and(collect($output->markets)->firstWhere('marketType', 'total')->projectedLine)->toBe(46.0)
        ->and($this->inferenceCalls)->toBe(0)->and($snapshot->inputs)->not->toHaveKey('tabular_forecast');
});

it('refuses recovery capture after its qualified runtime configuration drifts', function () {
    $event = ($this->canonicalInputs)();
    $service = app(NflBaselineRecoveryRegistrar::class);
    $plan = $service->inspect($this->release->id);
    $registered = $service->register($this->release->id, $plan['plan_sha256']);
    $recovery = CalculationRelease::query()->findOrFail($registered['release_id']);
    config(['nfl.elo.default_rating' => config('nfl.elo.default_rating') + 1]);
    expect(fn () => app(NflInputSnapshotBuilder::class)->build($event, CalculationReleaseData::fromModel($recovery)))
        ->toThrow(PredictionLifecycleException::class, 'bound configuration and producer');
    expect(EventInputSnapshot::query()->count())->toBe(0)->and($this->inferenceCalls)->toBe(0);
});

it('replays the exact microsecond capture from stored immutable inputs without inventing precision in SQL clocks', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-03T04:00:00.125000Z'));
    $event = ($this->canonicalInputs)();
    $this->duringInference = fn () => $this->travelTo(CarbonImmutable::parse('2026-12-03T04:00:00.875000Z'));
    $selector = Mockery::mock(CalculationReleaseSelector::class);
    $selector->shouldReceive('select')->once()->andReturn($this->release);
    app()->instance(CalculationReleaseSelector::class, $selector);
    $prediction = app(PredictionLifecycleOrchestrator::class)->generate($event, app(NflInputSnapshotBuilder::class), app(NflCalculator::class));
    $stored = $prediction->calculationRun->inputSnapshot->fresh();
    $restored = app(NflFrozenInputSnapshot::class)->restore($stored);
    $output = app(NflCalculator::class)->calculate($restored, CalculationReleaseData::fromModel($this->release));
    expect($stored->captured_at->micro)->toBe(0)->and($restored->capturedAt->micro)->toBe(875000)
        ->and(data_get($restored->inputs, 'tabular_forecast.capture.observed_at_utc'))->toBe('2026-12-03T04:00:00.125000Z')
        ->and(app(CanonicalPayloadHasher::class)->hash($output->hashablePayload()))->toBe($prediction->output_hash);
    $wrongWall = clone $stored;
    $wrongWall->setRawAttributes([...$stored->getRawOriginal(), 'captured_at' => '2026-12-03 04:00:01'], true);
    expect(fn () => app(NflFrozenInputSnapshot::class)->restore($wrongWall))->toThrow(RuntimeException::class, 'wall clock differs');
    $inputs = $stored->inlineInputs();
    $inputs['nfl_snapshot_clock']['captured_at_utc'] = '2026-12-03T04:00:00.975000Z';
    $wrongFact = clone $stored;
    $wrongFact->setRawAttributes([...$stored->getRawOriginal(), 'inputs' => json_encode($inputs, JSON_THROW_ON_ERROR)], true);
    expect(fn () => app(NflFrozenInputSnapshot::class)->restore($wrongFact))->toThrow(RuntimeException::class, 'content hash');
});
