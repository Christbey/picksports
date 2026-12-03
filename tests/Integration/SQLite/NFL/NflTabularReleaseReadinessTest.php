<?php

use App\Exceptions\Predictions\PredictionLifecycleException;
use App\Models\CalculationRelease;
use App\Models\FeatureSchema;
use App\Services\ML\LiveShadowEvidenceEvaluator;
use App\Services\NFL\NflCanonicalTrainingLineage;
use App\Services\NFL\Predictions\NflCalculationReleaseRegistrar;
use App\Services\NFL\Predictions\NflTabularReleaseReadiness;
use App\Services\NFL\Predictions\NflTabularReleaseRegistrar;
use App\Services\Predictions\CalculationReleaseManager;
use Illuminate\Support\Facades\Storage;
use Tests\StandaloneEloTestCase;
use Tests\Support\NflCanonicalTrainingLineageFixture;

uses(StandaloneEloTestCase::class, NflCanonicalTrainingLineageFixture::class);

beforeEach(function () {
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
});

afterEach(function () {
    $this->tearDownCanonicalTrainingLineageFixture();
});

it('assesses each selected market using exact report lineage while leaving all approval and source rows unchanged', function () {
    $release = ($this->registerDraft)();
    $before = $release->getRawOriginal();
    $artifact = $this->artifact->fresh()->getRawOriginal();
    $result = app(NflTabularReleaseReadiness::class)->assess($release->id);
    expect($result['eligible_for_activation_review'])->toBeTrue()->and($result['approved'])->toBeFalse()
        ->and($result['mutations'])->toBeFalse()->and($result['markets']['win_probability']['passed'])->toBeTrue()
        ->and($result['markets']['spread']['passed'])->toBeTrue()->and($result['criteria']['minimum_windows'])->toBe(3)
        ->and($release->fresh()->getRawOriginal())->toBe($before)->and($this->artifact->fresh()->getRawOriginal())->toBe($artifact);
});

it('retains live evidence holds without treating an offline pass as approval', function () {
    $release = ($this->registerDraft)(['spread']);
    $this->liveObservations = 1;
    $this->settledDecisions = 0;
    $result = app(NflTabularReleaseReadiness::class)->assess($release->id);
    expect($result['eligible_for_activation_review'])->toBeFalse()->and($result['markets']['spread']['checks']['offline_improvement'])->toBeTrue()
        ->and($result['markets']['spread']['checks']['real_live_evidence'])->toBeFalse()
        ->and($release->fresh()->status)->toBe('draft');
});

it('requires actual promotion of every selected market instead of a global promoted status', function () {
    $this->artifact->update(['promotion_decision' => ['promoted_markets' => ['win_probability']]]);
    $release = ($this->registerDraft)();
    $result = app(NflTabularReleaseReadiness::class)->assess($release->id);
    expect($result['markets']['win_probability']['passed'])->toBeTrue()->and($result['markets']['spread']['passed'])->toBeFalse()
        ->and($result['markets']['spread']['checks']['artifact_promoted_for_market'])->toBeFalse()
        ->and($result['eligible_for_activation_review'])->toBeFalse();
});

it('uses the real live evaluator to hold an artifact without genuine observations or settled decisions', function () {
    app()->instance(LiveShadowEvidenceEvaluator::class, new LiveShadowEvidenceEvaluator);
    $release = ($this->registerDraft)(['spread']);
    $result = app(NflTabularReleaseReadiness::class)->assess($release->id);
    expect($result['eligible_for_activation_review'])->toBeFalse()
        ->and($result['markets']['spread']['live']['live_pregame_safe_observations'])->toBe(0)
        ->and($result['markets']['spread']['live']['settled_pregame_safe_decisions'])->toBe(0)
        ->and($release->fresh()->status)->toBe('draft');
});

it('retains stricter numeric stored count thresholds when using the real live evaluator', function () {
    $this->artifact->update(['promotion_criteria' => ['minimum_live_shadow_observations' => '30', 'minimum_settled_shadow_decisions' => '12']]);
    app()->instance(LiveShadowEvidenceEvaluator::class, new LiveShadowEvidenceEvaluator);
    $release = ($this->registerDraft)(['spread']);
    $result = app(NflTabularReleaseReadiness::class)->assess($release->id);
    expect($result['criteria']['minimum_live_shadow_observations'])->toBe(30)
        ->and($result['criteria']['minimum_settled_shadow_decisions'])->toBe(12)
        ->and($result['markets']['spread']['live']['minimum_live_pregame_safe_observations'])->toBe(30)
        ->and($result['eligible_for_activation_review'])->toBeFalse();
});

it('refuses weakened configured live evidence requirements', function () {
    config(['ml.promotion.live_shadow.minimum_observations' => 24]);
    $release = ($this->registerDraft)(['spread']);
    expect(fn () => app(NflTabularReleaseReadiness::class)->assess($release->id))
        ->toThrow(RuntimeException::class, 'weakened or invalid configured thresholds');
});

it('refuses an internally hashed report whose chronological partitions overlap', function () {
    $this->report['walk_forward']['windows'][0]['train_seasons'][] = 2023;
    ($this->saveReport)();
    $release = ($this->registerDraft)(['spread']);
    expect(fn () => app(NflTabularReleaseReadiness::class)->assess($release->id))->toThrow(RuntimeException::class, 'chronological cutoff');
    expect($release->fresh()->status)->toBe('draft');
});

it('refuses changed report bytes despite an unchanged registered descriptor', function () {
    $release = ($this->registerDraft)(['spread']);
    Storage::disk('lineage-archive')->put('synthetic-evaluation.json', 'changed bytes');
    expect(fn () => app(NflTabularReleaseReadiness::class)->assess($release->id))->toThrow(RuntimeException::class);
    expect($release->fresh()->status)->toBe('draft');
});

it('does not let ordinary approval bypass the unfinished serialized activation authority', function (string $type) {
    $release = ($this->registerDraft)(['spread']);
    if ($type === 'rules') {
        $release->update(['release_type' => 'rules']);
    }
    expect(fn () => app(CalculationReleaseManager::class)->approve($release, 'synthetic-operator', 'synthetic boundary control'))
        ->toThrow(PredictionLifecycleException::class, 'bound activation and publication authority');
    expect($release->fresh()->status)->toBe('draft')->and($release->fresh()->approved_at_utc)->toBeNull();
})->with(['hybrid', 'rules']);
