<?php

use App\Exceptions\Predictions\PredictionLifecycleException;
use App\Models\CalculationRelease;
use App\Models\FeatureSchema;
use App\Services\ML\LiveShadowEvidenceEvaluator;
use App\Services\NFL\NflCanonicalTrainingLineage;
use App\Services\NFL\Predictions\NflBaselineRecoveryRegistrar;
use App\Services\NFL\Predictions\NflCalculationReleaseRegistrar;
use App\Services\NFL\Predictions\NflTabularActivationPlan;
use App\Services\NFL\Predictions\NflTabularReleaseReadiness;
use App\Services\NFL\Predictions\NflTabularReleaseRegistrar;
use App\Services\NFL\Predictions\NflTabularReleaseTransitions;
use App\Services\Predictions\CalculationReleaseManager;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\StandaloneEloTestCase;
use Tests\Support\NflActivationLiveWitnessFixture;
use Tests\Support\NflCanonicalTrainingLineageFixture;

uses(StandaloneEloTestCase::class, NflCanonicalTrainingLineageFixture::class, NflActivationLiveWitnessFixture::class);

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

it('registers a neutral separately identified full-model recovery draft without approving or promoting anything', function () {
    $candidate = ($this->registerDraft)(['spread']);
    $service = app(NflBaselineRecoveryRegistrar::class);
    $preview = $service->inspect($candidate->id);
    $artifact = $this->artifact->fresh()->getRawOriginal();
    $result = $service->register($candidate->id, $preview['plan_sha256']);
    $recovery = CalculationRelease::query()->findOrFail($result['release_id']);
    expect($result['approved'])->toBeFalse()->and($result['selected'])->toBeFalse()
        ->and($recovery->status)->toBe('draft')->and($recovery->public_id)->not->toBe($this->baseline->public_id)
        ->and($recovery->configuration)->toBe($this->baseline->configuration)
        ->and($recovery->configuration_hash)->toBe($this->baseline->configuration_hash)
        ->and($recovery->approved_at_utc)->toBeNull()->and($recovery->effective_at_utc)->toBeNull()
        ->and($recovery->components()->count())->toBe(0)
        ->and(data_get($recovery->metadata, 'recovery.candidate_public_id'))->toBe($candidate->public_id)
        ->and($candidate->fresh()->status)->toBe('draft')->and($this->baseline->fresh()->status)->toBe('approved')
        ->and($this->artifact->fresh()->getRawOriginal())->toBe($artifact);
});

it('retains the exact recovery draft and operator annotations across a later qualified source revision', function () {
    $candidate = ($this->registerDraft)(['spread']);
    $service = app(NflBaselineRecoveryRegistrar::class);
    $preview = $service->inspect($candidate->id);
    $created = $service->register($candidate->id, $preview['plan_sha256']);
    $recovery = CalculationRelease::query()->findOrFail($created['release_id']);
    $recovery->update(['metadata' => [...$recovery->metadata, 'operator_note' => 'Synthetic review annotation']]);
    $before = $recovery->fresh()->getRawOriginal();
    config(['app.code_version' => str_repeat('b', 40)]);
    $again = $service->inspect($candidate->id);
    $result = $service->register($candidate->id, $again['plan_sha256']);
    expect($result['status'])->toBe('retained')->and($result['release_id'])->toBe($recovery->id)
        ->and($recovery->fresh()->getRawOriginal())->toBe($before);
});

it('refuses a stale recovery plan after runtime configuration changes', function () {
    $candidate = ($this->registerDraft)(['spread']);
    $service = app(NflBaselineRecoveryRegistrar::class);
    $preview = $service->inspect($candidate->id);
    config(['nfl.elo.default_rating' => config('nfl.elo.default_rating') + 1]);
    expect(fn () => $service->register($candidate->id, $preview['plan_sha256']))->toThrow(RuntimeException::class, 'inspected source changed');
    expect(CalculationRelease::query()->count())->toBe(2);
});

it('rolls back a recovery draft when a late component appears before physical commit', function () {
    $candidate = ($this->registerDraft)(['spread']);
    $service = app(NflBaselineRecoveryRegistrar::class);
    $preview = $service->inspect($candidate->id);
    $connection = DB::connection();
    $dispatcher = $connection->getEventDispatcher();
    $connection->setEventDispatcher(clone $dispatcher);
    $connection->getEventDispatcher()->listen(TransactionCommitting::class, function ($event) use ($connection) {
        if ($event->connection === $connection && $connection->transactionLevel() === 1) {
            $id = DB::table('calculation_releases')->where('semantic_version', '1.5.0')->value('id');
            if ($id !== null) {
                DB::table('calculation_release_components')->insert(['calculation_release_id' => $id, 'component_type' => 'rules',
                    'role' => 'unexpected', 'market_type' => 'total', 'weight' => 1]);
            }
        }
    });
    try {
        expect(fn () => $service->register($candidate->id, $preview['plan_sha256']))->toThrow(RuntimeException::class, 'unexpected components');
    } finally {
        $connection->setEventDispatcher($dispatcher);
    }
    expect(CalculationRelease::query()->count())->toBe(2)->and($candidate->fresh()->status)->toBe('draft');
});

it('refuses generic version registration and ordinary recovery approval', function () {
    $candidate = ($this->registerDraft)(['spread']);
    expect(fn () => app(NflCalculationReleaseRegistrar::class)->register('1.5.0'))
        ->toThrow(PredictionLifecycleException::class, 'explicit frozen-baseline registration');
    $service = app(NflBaselineRecoveryRegistrar::class);
    $preview = $service->inspect($candidate->id);
    $result = $service->register($candidate->id, $preview['plan_sha256']);
    $recovery = CalculationRelease::query()->findOrFail($result['release_id']);
    expect(fn () => app(CalculationReleaseManager::class)->approve($recovery, 'synthetic-test', 'Synthetic refused recovery approval'))
        ->toThrow(PredictionLifecycleException::class, 'bound activation and recovery coordinator');
    expect($recovery->fresh()->status)->toBe('draft')->and($this->baseline->fresh()->status)->toBe('approved');
});

it('produces a stable concrete activation and recovery plan while retaining unmet live evidence holds', function () {
    $candidate = ($this->registerDraft)(['spread']);
    $recovery = app(NflBaselineRecoveryRegistrar::class);
    $preview = $recovery->inspect($candidate->id);
    $registered = $recovery->register($candidate->id, $preview['plan_sha256']);
    $this->liveObservations = 1;
    $this->settledDecisions = 0;
    $service = app(NflTabularActivationPlan::class);
    $first = $service->inspect($candidate->id, $registered['release_id']);
    $second = $service->inspect($candidate->id, $registered['release_id']);
    expect($first['plan_sha256'])->toBe($second['plan_sha256'])->and($first['eligible_for_activation_review'])->toBeFalse()
        ->and($first['plan']['activation']['approve'])->toBe($candidate->public_id)
        ->and($first['plan']['recovery']['approve'])->toBe($registered['release_public_id'])
        ->and($first['plan']['recovery']['retain_managed_authority'])->toBeTrue()
        ->and($first['plan']['requires_explicit_user_approval'])->toBeTrue()->and($first['plan']['approval_granted'])->toBeFalse()
        ->and($first['mutations'])->toBeFalse()->and($first['public_activation_performed'])->toBeFalse()
        ->and($candidate->fresh()->status)->toBe('draft');
});

it('retains registered candidate identity across a deployment while binding readiness to the current qualification revision', function () {
    $candidate = ($this->registerDraft)(['spread']);
    $before = $candidate->getRawOriginal();
    config(['app.code_version' => str_repeat('b', 40)]);
    $result = app(NflTabularReleaseReadiness::class)->assess($candidate->id);
    expect($result['eligible_for_activation_review'])->toBeTrue()->and($result['qualified_code_revision'])->toBe(str_repeat('b', 40))
        ->and($candidate->fresh()->getRawOriginal())->toBe($before)->and($candidate->fresh()->code_revision)->toBe(str_repeat('a', 40));
});

it('does not assess a registered candidate as ready once its pinned baseline window has closed', function () {
    $candidate = ($this->registerDraft)(['spread']);
    app(CalculationReleaseManager::class)->retire($this->baseline);
    expect(fn () => app(NflTabularReleaseReadiness::class)->assess($candidate->id))
        ->toThrow(RuntimeException::class, 'unique current release');
    expect($candidate->fresh()->status)->toBe('draft');
});

it('refuses a combined activation plan if market eligibility is withdrawn between readiness and recovery inspection', function () {
    $candidate = ($this->registerDraft)(['spread']);
    $recovery = app(NflBaselineRecoveryRegistrar::class);
    $preview = $recovery->inspect($candidate->id);
    $registered = $recovery->register($candidate->id, $preview['plan_sha256']);
    $dispatcher = CalculationRelease::getEventDispatcher();
    CalculationRelease::setEventDispatcher(clone $dispatcher);
    $changed = false;
    CalculationRelease::retrieved(function ($row) use ($registered, &$changed) {
        if (! $changed && $row->id === $registered['release_id']) {
            $changed = true;
            $this->artifact->update(['promotion_decision' => ['promoted_markets' => []]]);
        }
    });
    try {
        expect(fn () => app(NflTabularActivationPlan::class)->inspect($candidate->id, $registered['release_id']))
            ->toThrow(RuntimeException::class, 'registered bound definition');
    } finally {
        CalculationRelease::setEventDispatcher($dispatcher);
    }
    expect($changed)->toBeTrue()->and($candidate->fresh()->status)->toBe('draft')
        ->and(CalculationRelease::query()->findOrFail($registered['release_id'])->status)->toBe('draft');
});

it('refuses to review a recovery draft that acquired an unexpected model component', function () {
    $candidate = ($this->registerDraft)(['spread']);
    $service = app(NflBaselineRecoveryRegistrar::class);
    $preview = $service->inspect($candidate->id);
    $registered = $service->register($candidate->id, $preview['plan_sha256']);
    DB::table('calculation_release_components')->insert(['calculation_release_id' => $registered['release_id'],
        'model_artifact_id' => $this->artifact->id, 'component_type' => 'ml', 'role' => 'primary', 'market_type' => 'spread', 'weight' => 1]);
    expect(fn () => app(NflTabularActivationPlan::class)->inspect($candidate->id, $registered['release_id']))
        ->toThrow(RuntimeException::class, 'unexpected components');
    expect($candidate->fresh()->status)->toBe('draft')
        ->and(CalculationRelease::query()->findOrFail($registered['release_id'])->status)->toBe('draft');
});

function nflSyntheticTransitionTargets($test, array $markets = ['spread']): array
{
    config(['nfl_ml.canonical_activation.enabled' => true, 'nfl_ml.canonical_activation.qualified_code_revision' => config('app.code_version')]);
    $candidate = ($test->registerDraft)($markets);
    $recovery = app(NflBaselineRecoveryRegistrar::class);
    $plan = $recovery->inspect($candidate->id);
    $registered = $recovery->register($candidate->id, $plan['plan_sha256']);

    return [$candidate, CalculationRelease::query()->findOrFail($registered['release_id'])];
}

it('does not accept a positive live evaluator flag without actual distinct source-matched witness rows', function () {
    [$candidate, $recovery] = nflSyntheticTransitionTargets($this);
    expect(fn () => app(NflTabularReleaseTransitions::class)->inspectActivation($candidate->id, $recovery->id))
        ->toThrow(RuntimeException::class, 'actual source-matched live witnesses');
    expect($candidate->fresh()->status)->toBe('draft')->and($this->baseline->fresh()->status)->toBe('approved')
        ->and(DB::table(NflTabularReleaseTransitions::RECEIPTS)->count())->toBe(0);
});

it('atomically activates only an explicitly reviewed passing candidate with actual SQL witnesses and an immutable receipt', function () {
    [$candidate, $recovery] = nflSyntheticTransitionTargets($this);
    $this->seedNflActivationLiveWitnesses();
    $service = app(NflTabularReleaseTransitions::class);
    $view = $service->inspectActivation($candidate->id, $recovery->id);
    $artifact = $this->artifact->fresh()->getRawOriginal();
    $result = $service->activate($candidate->id, $recovery->id, $view['plan_sha256'], 'synthetic-operator', 'Synthetic protocol test', 'synthetic-local-approval-control');
    expect($result['status'])->toBe('applied_activation')->and($result['generation'])->toBe(1)
        ->and($candidate->fresh()->status)->toBe('approved')->and($this->baseline->fresh()->status)->toBe('retired')
        ->and($recovery->fresh()->status)->toBe('draft')->and(DB::table(NflTabularReleaseTransitions::RECEIPTS)->count())->toBe(1)
        ->and($this->artifact->fresh()->getRawOriginal())->toBe($artifact)->and($result['artifact_promotion_changed'])->toBeFalse();
});

it('recovers the distinct baseline release after activation is disabled and candidate files become unavailable', function () {
    [$candidate, $recovery] = nflSyntheticTransitionTargets($this);
    $this->seedNflActivationLiveWitnesses();
    $service = app(NflTabularReleaseTransitions::class);
    $view = $service->inspectActivation($candidate->id, $recovery->id);
    $service->activate($candidate->id, $recovery->id, $view['plan_sha256'], 'synthetic-operator', 'Synthetic activation', 'synthetic-local-approval-control');
    $original = $this->baseline->fresh()->getRawOriginal();
    config(['nfl_ml.canonical_activation.enabled' => false, 'nfl_ml.canonical_activation.qualified_code_revision' => null]);
    rename($this->root.'/owned.zip', $this->root.'/unavailable.zip');
    try {
        $rollback = $service->inspectRecovery();
        $result = $service->recover($rollback['plan_sha256'], 'synthetic-operator', 'Synthetic recovery', 'synthetic-local-recovery-control');
    } finally {
        rename($this->root.'/unavailable.zip', $this->root.'/owned.zip');
    }
    expect($result['status'])->toBe('applied_recovery')->and($result['generation'])->toBe(2)
        ->and($candidate->fresh()->status)->toBe('retired')->and($recovery->fresh()->status)->toBe('approved')
        ->and($this->baseline->fresh()->getRawOriginal())->toBe($original)
        ->and((int) DB::table('nfl_pregame_release_authority')->value('managed'))->toBe(1)
        ->and(DB::table(NflTabularReleaseTransitions::RECEIPTS)->count())->toBe(2);
});

it('rolls back every activation write if a committing callback withdraws a live witness or rewrites its receipt', function (string $mutation) {
    [$candidate, $recovery] = nflSyntheticTransitionTargets($this);
    $this->seedNflActivationLiveWitnesses();
    $service = app(NflTabularReleaseTransitions::class);
    $view = $service->inspectActivation($candidate->id, $recovery->id);
    $connection = DB::connection();
    $dispatcher = $connection->getEventDispatcher();
    $connection->setEventDispatcher(clone $dispatcher);
    $connection->getEventDispatcher()->listen(TransactionCommitting::class, function ($event) use ($connection, $mutation) {
        if ($event->connection === $connection && $connection->transactionLevel() === 1) {
            if ($mutation === 'witness') {
                DB::table('prediction_feature_snapshots')->where('game_id', 10000)->update(['pregame_safe' => false]);
            } elseif ($mutation === 'receipt') {
                DB::table(NflTabularReleaseTransitions::RECEIPTS)->update(['evidence' => '{}']);
            } else {
                $extra = $this->baseline->fresh()->getRawOriginal();
                unset($extra['id']);
                $extra = [...$extra, 'public_id' => (string) Str::ulid(), 'semantic_version' => '9.9.9',
                    'status' => 'approved', 'retired_at' => null, 'retired_at_utc' => null];
                DB::table('calculation_releases')->insert($extra);
            }
        }
    });
    try {
        expect(fn () => $service->activate($candidate->id, $recovery->id, $view['plan_sha256'], 'synthetic-operator', 'Synthetic refused transition', 'synthetic-local-approval-control'))
            ->toThrow(RuntimeException::class);
    } finally {
        $connection->setEventDispatcher($dispatcher);
    }
    expect($candidate->fresh()->status)->toBe('draft')->and($this->baseline->fresh()->status)->toBe('approved')
        ->and($recovery->fresh()->status)->toBe('draft')->and(DB::table(NflTabularReleaseTransitions::RECEIPTS)->count())->toBe(0)
        ->and((int) DB::table('nfl_pregame_release_authority')->value('generation'))->toBe(0);
})->with(['witness', 'receipt', 'extra_current_release']);

it('refuses an early physical lifecycle commit before authority and receipt are complete', function () {
    [$candidate, $recovery] = nflSyntheticTransitionTargets($this);
    $this->seedNflActivationLiveWitnesses();
    $service = app(NflTabularReleaseTransitions::class);
    $view = $service->inspectActivation($candidate->id, $recovery->id);
    $dispatcher = CalculationRelease::getEventDispatcher();
    CalculationRelease::setEventDispatcher(clone $dispatcher);
    CalculationRelease::updated(function ($row) use ($candidate) {
        if ($row->id === $candidate->id && $row->status === 'approved') {
            DB::commit();
        }
    });
    try {
        expect(fn () => $service->activate($candidate->id, $recovery->id, $view['plan_sha256'], 'synthetic-operator', 'Synthetic early commit refusal', 'synthetic-local-approval-control'))
            ->toThrow(RuntimeException::class);
    } finally {
        CalculationRelease::setEventDispatcher($dispatcher);
    }
    expect($candidate->fresh()->status)->toBe('draft')->and($this->baseline->fresh()->status)->toBe('approved')
        ->and(DB::table(NflTabularReleaseTransitions::RECEIPTS)->count())->toBe(0);
});

it('requires an explicitly qualified source enablement and preserves all source rows when activation is disabled', function () {
    [$candidate, $recovery] = nflSyntheticTransitionTargets($this);
    config(['nfl_ml.canonical_activation.enabled' => false]);
    expect(fn () => app(NflTabularReleaseTransitions::class)->activate($candidate->id, $recovery->id, str_repeat('a', 64), 'synthetic-operator', 'Synthetic disabled activation', 'synthetic-local-approval-control'))
        ->toThrow(RuntimeException::class, 'explicitly enabled');
    expect($candidate->fresh()->status)->toBe('draft')->and(DB::table(NflTabularReleaseTransitions::RECEIPTS)->count())->toBe(0);
});

it('requires independent live witnesses for both selected markets in a two-market atomic activation', function () {
    [$candidate, $recovery] = nflSyntheticTransitionTargets($this, ['win_probability', 'spread']);
    $this->seedNflActivationLiveWitnesses(['win_probability', 'spread']);
    $service = app(NflTabularReleaseTransitions::class);
    $view = $service->inspectActivation($candidate->id, $recovery->id);
    expect(array_keys($view['plan']['live_witnesses']))->toBe(['win_probability', 'spread']);
    $result = $service->activate($candidate->id, $recovery->id, $view['plan_sha256'], 'synthetic-operator', 'Synthetic two-market activation', 'synthetic-local-approval-control');
    expect($result['status'])->toBe('applied_activation')->and($candidate->fresh()->status)->toBe('approved');
    $stored = DB::table(NflTabularReleaseTransitions::RECEIPTS)->where('id', $result['receipt_id'])->first();
    $envelope = json_decode($stored->evidence, true, 32, JSON_THROW_ON_ERROR);
    expect(hash('sha256', $envelope['document_json']))->toBe($view['plan_sha256'])
        ->and(json_decode($envelope['document_json'], true, 32, JSON_THROW_ON_ERROR))->toEqual($view['plan']);
});

it('makes a passing promotion review concrete without promoting an artifact or allowing premature activation', function () {
    [$candidate, $recovery] = nflSyntheticTransitionTargets($this);
    $this->seedNflActivationLiveWitnesses();
    $this->artifact->update(['status' => 'promotion_eligible', 'promoted_at' => null, 'promotion_decision' => ['promoted_markets' => []]]);
    $before = $this->artifact->fresh()->getRawOriginal();
    $service = app(NflTabularReleaseTransitions::class);
    $view = $service->inspectActivation($candidate->id, $recovery->id);
    expect($view['eligible'])->toBeFalse()->and($view['plan']['eligible_for_promotion_review'])->toBeTrue()
        ->and($view['plan']['live_witnesses']['spread']['observations']['minimum'])->toBe(25);
    expect(fn () => $service->activate($candidate->id, $recovery->id, $view['plan_sha256'], 'synthetic-operator', 'Synthetic premature activation refusal', 'synthetic-local-approval-control'))
        ->toThrow(RuntimeException::class, 'unmet selected-market');
    expect($this->artifact->fresh()->getRawOriginal())->toBe($before)->and($candidate->fresh()->status)->toBe('draft')
        ->and(DB::table(NflTabularReleaseTransitions::RECEIPTS)->count())->toBe(0);
});

it('refuses transition mutation without an explicit user approval reference', function () {
    [$candidate, $recovery] = nflSyntheticTransitionTargets($this);
    expect(fn () => app(NflTabularReleaseTransitions::class)->activate($candidate->id, $recovery->id, str_repeat('a', 64),
        'synthetic-operator', 'Synthetic missing approval reference', ''))
        ->toThrow(RuntimeException::class, 'explicit user approval reference');
    expect($candidate->fresh()->status)->toBe('draft')->and(DB::table(NflTabularReleaseTransitions::RECEIPTS)->count())->toBe(0);
});
