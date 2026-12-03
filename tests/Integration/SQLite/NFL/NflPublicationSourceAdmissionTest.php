<?php

use App\Actions\NFL\GeneratePredictionFromHistoricalElo;
use App\Exceptions\Predictions\PredictionLifecycleException;
use App\Models\CalculationRelease;
use App\Models\FeatureSchema;
use App\Models\NFL\Game;
use App\Models\NFL\Team;
use App\Models\PredictionPublicationEffect;
use App\Models\SportEvent;
use App\Services\Infrastructure\OwnedMlRuntimeRelease;
use App\Services\ML\LiveShadowEvidenceEvaluator;
use App\Services\NFL\NflCanonicalTrainingLineage;
use App\Services\NFL\NflTabularModelInferenceService;
use App\Services\NFL\Predictions\NflBaselineRecoveryRegistrar;
use App\Services\NFL\Predictions\NflCalculationReleaseRegistrar;
use App\Services\NFL\Predictions\NflCalculator;
use App\Services\NFL\Predictions\NflInputSnapshotBuilder;
use App\Services\NFL\Predictions\NflPregameMarketSnapshot;
use App\Services\NFL\Predictions\NflRecommendationInputBuilder;
use App\Services\NFL\Predictions\NflShadowCapacity;
use App\Services\NFL\Predictions\NflTabularReleaseRegistrar;
use App\Services\NFL\Predictions\NflTabularReleaseTransitions;
use App\Services\Predictions\CalculationReleaseSelector;
use App\Services\Predictions\CanonicalPayloadHasher;
use App\Services\Predictions\ModelRunRecorder;
use App\Services\Predictions\PredictionLifecycleOrchestrator;
use App\Services\Predictions\PredictionPublisher;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\StandaloneEloTestCase;
use Tests\Support\NflActivationLiveWitnessFixture;
use Tests\Support\NflCanonicalTrainingLineageFixture;

uses(StandaloneEloTestCase::class, NflCanonicalTrainingLineageFixture::class, NflActivationLiveWitnessFixture::class);

// Synthetic local protocol controls only: no real promotion evidence or fitted-model qualification.
beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-03T04:00:00.125000Z'));
    config(['app.code_version' => str_repeat('a', 40)]);
    $this->lineageFixtureSeasons = range(2017, 2026);
    $this->setUpCanonicalTrainingLineageFixture();
    $this->report = ['artifact_id' => $this->artifact->id, 'model_run_id' => $this->training->metadata['python_model_run_id'],
        'dataset' => ['sha256' => $this->artifact->dataset_hash, 'rows' => 10, 'seasons' => range(2017, 2026)],
        'feature_schema' => ['version' => 'nfl-pregame-ml-v3', 'sha256' => '75c2fdeb6940d7e3a6fd7da83ba536d47fec78a8fb129d971913874f98a9eab0'],
        'promotion_summary' => ['offline_challenger_gate_passed' => true, 'baseline_comparisons' => ['current_picksports' => ['latest_window_win' => true]]],
        'walk_forward' => ['summary' => ['window_count' => 3], 'windows' => []]];
    foreach ([2023, 2024, 2025] as $season) {
        $this->report['walk_forward']['windows'][] = ['train_seasons' => range($season - 5, $season - 2), 'calibration_season' => $season - 1,
            'test_season' => $season, 'champion_classifier' => 'synthetic',
            'classifiers' => ['synthetic' => ['test_calibrated' => ['brier' => 0.20, 'log_loss' => 0.60]]],
            'regressors' => ['home_margin' => ['mae' => 9.0]],
            'baselines' => ['classifiers' => ['current_picksports' => ['brier' => 0.24, 'log_loss' => 0.65]],
                'regressors' => ['current_picksports_home_margin' => ['mae' => 9.5]]]];
    }
    // Synthetic report and controlled live evaluator exercise the approval boundary, not real live evidence or model fitting.
    $this->artifact->update(['status' => 'promoted', 'promoted_at' => now(), 'promotion_decision' => ['promoted_markets' => ['win_probability', 'spread']]]);
    $lineage = app(NflCanonicalTrainingLineage::class);
    $preview = $lineage->inspect($this->artifact->id);
    $lineage->apply($this->artifact->id, $preview['plan_sha256']);
    $this->report['feature_schema']['features'] = FeatureSchema::query()->sole()->metadata['ordered_features'];
    $this->saveReport = function () {
        $json = json_encode($this->report, JSON_THROW_ON_ERROR);
        Storage::disk('lineage-archive')->put('synthetic-evaluation.json', $json);
        $this->artifact->update(['evaluation_report_disk' => 'lineage-archive', 'evaluation_report_object_key' => 'synthetic-evaluation.json',
            'evaluation_report_hash' => hash('sha256', $json), 'evaluation_report_size' => strlen($json), 'evaluation_report_content_type' => 'application/json']);
    };
    ($this->saveReport)();
    $this->baseline = app(NflCalculationReleaseRegistrar::class)->register('1.3.2', effectiveAt: now()->subMinute()->toImmutable());
    $this->registerDraft = function (array $markets = ['win_probability', 'spread']) {
        $service = app(NflTabularReleaseRegistrar::class);
        $preview = $service->inspect($this->artifact->id, $this->baseline->public_id, $markets);
        $result = $service->register($this->artifact->id, $this->baseline->public_id, $markets, $preview['plan_sha256']);

        return CalculationRelease::query()->findOrFail($result['release_id']);
    };
    $this->liveObservations = 25;
    $this->settledDecisions = 10;
    $live = Mockery::mock(LiveShadowEvidenceEvaluator::class);
    $live->shouldReceive('evaluate')->andReturnUsing(function ($artifact, $markets, $criteria) {
        $values = [];
        foreach ($markets as $market) {
            $values[$market] = ['passed' => $this->liveObservations >= $criteria['minimum_live_shadow_observations'] && $this->settledDecisions >= $criteria['minimum_settled_shadow_decisions'],
                'live_pregame_safe_observations' => $this->liveObservations, 'settled_pregame_safe_decisions' => $this->settledDecisions,
                'minimum_live_pregame_safe_observations' => $criteria['minimum_live_shadow_observations'],
                'minimum_settled_pregame_safe_decisions' => $criteria['minimum_settled_shadow_decisions']];
        }

        return ['markets' => $values];
    });
    app()->instance(LiveShadowEvidenceEvaluator::class, $live);
    config(['nfl_ml.process.command' => ['/synthetic/owned/python', '-m', 'picksports_nfl_ml']]);
    DB::table(NflShadowCapacity::TABLE)->insertOrIgnore(['slot_key' => NflShadowCapacity::KEY]);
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
    config(['nfl_ml.canonical_activation.enabled' => true, 'nfl_ml.canonical_activation.qualified_code_revision' => config('app.code_version')]);
    $this->release = ($this->registerDraft)(['win_probability', 'spread']);
    $recovery = app(NflBaselineRecoveryRegistrar::class);
    $plan = $recovery->inspect($this->release->id);
    $result = $recovery->register($this->release->id, $plan['plan_sha256']);
    $this->recoveryRelease = CalculationRelease::query()->findOrFail($result['release_id']);
    $this->seedNflActivationLiveWitnesses(['win_probability', 'spread']);
    $transitions = app(NflTabularReleaseTransitions::class);
    $plan = $transitions->inspectActivation($this->release->id, $this->recoveryRelease->id);
    $transitions->activate($this->release->id, $this->recoveryRelease->id, $plan['plan_sha256'], 'synthetic-operator', 'Synthetic local protocol test', 'synthetic-local-approval');
    $this->release->refresh();
    $this->generateDraft = function ($release = null) {
        $event = $this->publicationEvent ??= ($this->canonicalInputs)();
        $selector = Mockery::mock(CalculationReleaseSelector::class);
        $selector->shouldReceive('select')->once()->andReturn($release ?? $this->release);
        app()->instance(CalculationReleaseSelector::class, $selector);

        return app(PredictionLifecycleOrchestrator::class)->generate($event, app(NflInputSnapshotBuilder::class), app(NflCalculator::class));
    };

});

afterEach(function () {
    $this->travelBack();
    $this->tearDownCanonicalTrainingLineageFixture();
});

it('publishes an activated candidate from its exact frozen source and transition receipt', function () {
    $draft = ($this->generateDraft)();
    $published = app(PredictionPublisher::class)->publish($draft);
    expect($published->publication_state)->toBe('published')
        ->and($published->calculationRun->calculation_release_id)->toBe($this->release->id)
        ->and($published->markets->firstWhere('market_type', 'spread')->projected_line)->toEqual(-3.0)
        ->and($this->inferenceCalls)->toBe(1);
});

it('publishes qualified recovery after candidate files and activation enablement are unavailable', function () {
    config(['nfl_ml.canonical_activation.enabled' => false, 'nfl_ml.canonical_activation.qualified_code_revision' => null]);
    rename($this->root.'/owned.zip', $this->root.'/unavailable.zip');
    try {
        $transitions = app(NflTabularReleaseTransitions::class);
        $plan = $transitions->inspectRecovery();
        $transitions->recover($plan['plan_sha256'], 'synthetic-operator', 'Synthetic local recovery test', 'synthetic-local-recovery');
        $draft = ($this->generateDraft)($this->recoveryRelease->fresh());
        $published = app(PredictionPublisher::class)->publish($draft);
        expect($published->publication_state)->toBe('published')
            ->and($published->markets->firstWhere('market_type', 'spread')->projected_line)->toEqual(-1.0)
            ->and($this->inferenceCalls)->toBe(0);
    } finally {
        rename($this->root.'/unavailable.zip', $this->root.'/owned.zip');
    }
});

it('rolls back candidate publication and preserves the visible revision when a late callback changes protected sources', function (string $mutation) {
    $published = app(PredictionPublisher::class)->publish(($this->generateDraft)());
    $this->travel(1)->seconds();
    $draft = ($this->generateDraft)();
    expect($draft->id)->not->toBe($published->id);
    $effects = PredictionPublicationEffect::query()->count();
    $changed = false;
    $dispatcher = DB::connection()->getEventDispatcher();
    DB::connection()->setEventDispatcher(clone $dispatcher);
    DB::connection()->getEventDispatcher()->listen(TransactionCommitting::class, function () use ($mutation, $draft, &$changed): void {
        if ($changed) {
            return;
        }
        $changed = true;
        switch ($mutation) {
            case 'artifact':
                DB::table('model_artifacts')->where('id', $this->artifact->id)->update(['status' => 'challenger']);
                break;
            case 'schema':
                DB::table('feature_schemas')->update(['metadata' => '{}']);
                break;
            case 'dataset':
                DB::table('dataset_export_manifests')->where('public_id', data_get($this->release->configuration, 'forecast.tabular.dataset_manifest_public_id'))->update(['metadata' => '{}']);
                break;
            case 'game':
                DB::table('nfl_games')->where('id', $this->game->id)->update(['home_score' => 99]);
                break;
            case 'snapshot':
                DB::table('event_input_snapshots')->where('id', $draft->calculationRun->event_input_snapshot_id)->update(['inputs' => '{}']);
                break;
            case 'training':
                DB::table('model_runs')->where('id', $this->training->id)->update(['metadata' => '{}']);
                break;
            case 'run':
                DB::table('calculation_runs')->where('id', $draft->calculation_run_id)->update(['output_hash' => str_repeat('0', 64)]);
                break;
            case 'receipt':
                DB::table(NflTabularReleaseTransitions::RECEIPTS)->update(['reason' => 'changed after admission']);
                break;
            case 'market':
                DB::table('prediction_markets')->where('prediction_id', $draft->id)->where('market_type', 'spread')->update(['projected_line' => -4]);
                break;
            case 'extra_market':
                $row = (array) DB::table('prediction_markets')->where('prediction_id', $draft->id)->first();
                unset($row['id']);
                DB::table('prediction_markets')->insert([...$row, 'public_id' => (string) Str::ulid(), 'selection' => 'source-control']);
                break;
            case 'component':
                DB::table('calculation_release_components')->where('calculation_release_id', $this->release->id)->where('market_type', 'spread')->delete();
                break;
            case 'extra_game':
                $row = (array) DB::table('nfl_games')->where('id', $this->game->id)->first();
                unset($row['id']);
                DB::table('nfl_games')->insert([...$row, 'espn_event_id' => 'synthetic-duplicate']);
                break;
        }
    });
    try {
        expect(fn () => app(PredictionPublisher::class)->publish($draft))->toThrow(RuntimeException::class);
    } finally {
        DB::connection()->setEventDispatcher($dispatcher);
    }
    expect($changed)->toBeTrue()->and($draft->fresh()->publication_state)->toBe('draft')
        ->and($published->fresh()->publication_state)->toBe('published')
        ->and(PredictionPublicationEffect::query()->count())->toBe($effects);
})->with(['artifact', 'schema', 'dataset', 'game', 'snapshot', 'training', 'run', 'receipt', 'market', 'extra_market', 'component', 'extra_game']);

it('retains idempotent published candidate history after recovery without loading unavailable candidate files', function () {
    $published = app(PredictionPublisher::class)->publish(($this->generateDraft)());
    $transitions = app(NflTabularReleaseTransitions::class);
    $plan = $transitions->inspectRecovery();
    $transitions->recover($plan['plan_sha256'], 'synthetic-operator', 'Synthetic history recovery test', 'synthetic-local-recovery');
    config(['nfl_ml.canonical_activation.enabled' => false, 'nfl_ml.canonical_activation.qualified_code_revision' => null]);
    rename($this->root.'/owned.zip', $this->root.'/unavailable.zip');
    try {
        expect(app(PredictionPublisher::class)->publish($published)->id)->toBe($published->id)
            ->and($published->fresh()->publication_state)->toBe('published')->and($this->inferenceCalls)->toBe(1);
    } finally {
        rename($this->root.'/unavailable.zip', $this->root.'/owned.zip');
    }
});

it('refuses an early physical commit before managed candidate publication has completed', function () {
    $draft = ($this->generateDraft)();
    $connection = DB::connection();
    $dispatcher = $connection->getEventDispatcher();
    $connection->setEventDispatcher(clone $dispatcher);
    $attempted = false;
    $connection->getEventDispatcher()->listen(QueryExecuted::class, function ($event) use ($connection, &$attempted): void {
        if (! $attempted && $event->connection === $connection && $connection->transactionLevel() === 1
            && str_contains($event->sql, 'nfl_pregame_release_authority')) {
            $attempted = true;
            $connection->commit();
        }
    });
    try {
        expect(fn () => app(PredictionPublisher::class)->publish($draft))->toThrow(PredictionLifecycleException::class, 'before its owning operation completes');
    } finally {
        $connection->setEventDispatcher($dispatcher);
    }
    expect($attempted)->toBeTrue()->and($draft->fresh()->publication_state)->toBe('draft')
        ->and(PredictionPublicationEffect::query()->count())->toBe(0);
});

it('refuses new managed publication from an inherited transaction before materializing source files', function () {
    $draft = ($this->generateDraft)();
    DB::transaction(function () use ($draft): void {
        expect(fn () => app(PredictionPublisher::class)->publish($draft))->toThrow(RuntimeException::class, 'standalone source preparation');
    });
    expect($draft->fresh()->publication_state)->toBe('draft')->and(PredictionPublicationEffect::query()->count())->toBe(0);
});
