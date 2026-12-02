<?php

use App\Models\ModelArtifact;
use App\Models\ModelRun;
use App\Models\ModelTrainingAttempt;
use App\Models\NFL\Game;
use App\Models\NFL\Team;
use App\Models\PredictionFeatureSnapshot;
use App\Models\ShadowModelOutput;
use App\Services\Infrastructure\MlRuntimeProbe;
use App\Services\Infrastructure\OwnedMlRuntimeRelease;
use App\Services\ML\ModelArtifactRegistry;
use App\Services\ML\ShadowArtifactSelector;
use App\Services\ML\ShadowModelOutputRecorder;
use App\Services\NFL\NflFullHistoricalShadowInferenceService;
use App\Services\NFL\NflTabularModelBundle;
use App\Services\NFL\NflTabularModelInferenceService;
use App\Services\NFL\NflTabularModelRunRegistrar;
use App\Services\NFL\Predictions\NflShadowCapacity;
use App\Services\Predictions\ModelRunRecorder;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\StandaloneTrainingTestCase;
use Tests\Support\EloClockFixture;
use Tests\Support\TestDatabaseSafety;

uses(StandaloneTrainingTestCase::class);

beforeEach(function () {
    $this->originalNflRegistrationDispatcher = ModelRun::getEventDispatcher();
    ModelRun::setEventDispatcher(clone $this->originalNflRegistrationDispatcher);
    $connection = DB::connection();
    TestDatabaseSafety::assertSafe(config()->all(), app()->configurationIsCached(),
        Env::get('PICKSPORTS_TEST_MYSQL_DATABASE'), Env::get('PICKSPORTS_TEST_MYSQL_SOCKET'));
    if ($connection->transactionLevel() !== 0) {
        throw new RuntimeException('NFL registration fixture requires a standalone disposable test connection.');
    }
    $this->resetStandaloneTrainingDatabase();
    EloClockFixture::prepare();
    Storage::fake('nfl-tabular-artifacts');
    Storage::fake('nfl-tabular-cache');

    config()->set('ml.storage.disk', 'nfl-tabular-artifacts');
    config()->set('ml.storage.cache_disk', 'nfl-tabular-cache');
    config()->set('ml.storage.prefix', 'ml');
    config()->set('filesystems.disks.nfl-tabular-artifacts.driver', 'local');

    $this->nflMlTestRoot = storage_path('framework/testing/nfl-tabular-'.Str::uuid());
    config()->set('nfl_ml.bundle.staging_directory', $this->nflMlTestRoot.'/staging');
    config()->set('nfl_ml.bundle.extraction_directory', $this->nflMlTestRoot.'/extracted');
    config()->set('nfl_ml.bundle.input_directory', $this->nflMlTestRoot.'/inputs');
});

afterEach(function () {
    ModelRun::setEventDispatcher($this->originalNflRegistrationDispatcher);
    File::deleteDirectory($this->nflMlTestRoot);
    if (DB::connection()->getDriverName() === 'sqlite') {
        RefreshDatabaseState::$migrated = false;
    }
    DB::disconnect();
});

it('registers a verified completed Python run as one immutable bundle with the exact dataset', function () {
    $fixture = nflTabularRunFixture($this->nflMlTestRoot.'/run');

    $this->artisan('nfl:register-tabular-model-run', [
        'run-directory' => $fixture['run_directory'],
        '--dataset' => $fixture['dataset_path'],
    ])
        ->expectsOutputToContain('NFL tabular model run registered.')
        ->expectsOutputToContain('Model run: '.$fixture['model_run_id'])
        ->expectsOutputToContain('Artifact: '.$fixture['artifact_id'])
        ->assertSuccessful();

    $artifact = ModelArtifact::query()->findOrFail($fixture['artifact_id']);
    $run = ModelRun::query()->findOrFail($fixture['model_run_id']);

    expect($artifact->model_type)->toBe('nfl_tabular_bundle')
        ->and($artifact->market_type)->toBe('multi_market')
        ->and($artifact->dataset_hash)->toBe($fixture['dataset_hash'])
        ->and($artifact->artifact_hash)->toMatch('/^[a-f0-9]{64}$/')
        ->and($artifact->artifact_content_type)->toBe('application/zip')
        ->and($artifact->dataset_hash)->toBe(hash_file('sha256', $artifact->dataset_path))
        ->and($run->status)->toBe('completed')
        ->and($run->config_hash)->toBe($fixture['config_hash'])
        ->and(data_get($run->metadata, 'bundle_manifest.dataset_entry'))->toBe('dataset/training-data.csv')
        ->and(data_get($run->metadata, 'artifact_storage.sha256'))->toBe($artifact->artifact_hash)
        ->and(data_get($run->metadata, 'inference_alias_path'))->toBeNull();

    $bundlePath = app(ModelArtifactRegistry::class)->materializeArtifact($artifact);
    $zip = new ZipArchive;
    expect($zip->open($bundlePath, ZipArchive::RDONLY))->toBeTrue()
        ->and($zip->locateName('manifest.json'))->not->toBeFalse()
        ->and($zip->locateName('evaluation.json'))->not->toBeFalse()
        ->and($zip->locateName('preprocessor.json'))->not->toBeFalse()
        ->and($zip->locateName('models/xgboost_classifier.json'))->not->toBeFalse()
        ->and($zip->locateName('calibrators/xgboost_platt.json'))->not->toBeFalse()
        ->and($zip->locateName('dataset/training-data.csv'))->not->toBeFalse();
    $zip->close();
});

it('refuses to register a run whose declared artifact bytes were changed', function () {
    $fixture = nflTabularRunFixture($this->nflMlTestRoot.'/tampered-run');
    File::append($fixture['run_directory'].'/preprocessor.json', '-changed');

    $this->artisan('nfl:register-tabular-model-run', [
        'run-directory' => $fixture['run_directory'],
        '--dataset' => $fixture['dataset_path'],
    ])
        ->expectsOutputToContain('failed size verification')
        ->assertFailed();

    expect(ModelRun::query()->count())->toBe(0)
        ->and(ModelArtifact::query()->count())->toBe(0);
});

it('materializes and verifies a registered bundle before invoking the predict CLI without a shell', function () {
    $fixture = nflTabularRunFixture(
        $this->nflMlTestRoot.'/inference-run',
        'real-export-final-verification',
    );
    $artifact = app(NflTabularModelRunRegistrar::class)->register(
        $fixture['run_directory'],
        $fixture['dataset_path'],
    );
    $cli = nflTabularFakeCli($this->nflMlTestRoot.'/fake-cli.php');
    config()->set('nfl_ml.process.command', [PHP_BINARY, $cli]);

    $output = app(NflTabularModelInferenceService::class)->predict($artifact, [
        'feature_market_total' => 44.5,
        'feature_home_elo' => 1532,
        'feature_market_home_spread' => -2.5,
    ]);

    expect($output)->toHaveKeys([
        'home_win_probability',
        'expected_home_margin',
        'expected_total',
        'home_cover_probability',
        'over_probability',
        'uncertainty',
        'model_run_id',
        'artifact_id',
        'dataset_hash',
        'feature_hash',
    ])
        ->and($output['home_win_probability'])->toBe(0.614)
        ->and($output['expected_home_margin'])->toBe(3.8)
        ->and($output['expected_total'])->toBe(44.7)
        ->and($output['model_run_id'])->toBe($fixture['model_run_id'])
        ->and($output['artifact_id'])->toBe($fixture['artifact_id'])
        ->and($output['dataset_hash'])->toBe($fixture['dataset_hash'])
        ->and($output['feature_hash'])->toMatch('/^[a-f0-9]{64}$/');

    $extractedRun = config('nfl_ml.bundle.extraction_directory')
        .'/'.$artifact->id.'/'.$artifact->artifact_hash;
    expect(File::exists($extractedRun.'/run/manifest.json'))->toBeTrue()
        ->and(File::exists($extractedRun.'/run/models/xgboost_classifier.json'))->toBeTrue()
        ->and(File::exists($extractedRun.'/dataset/training-data.csv'))->toBeTrue()
        ->and(File::glob(config('nfl_ml.bundle.input_directory').'/*.json'))->toBe([]);

    File::append($extractedRun.'/run/preprocessor.json', '-tampered');
    expect(fn () => app(NflTabularModelInferenceService::class)->predict($artifact, [
        'feature_home_elo' => 1532,
    ]))->toThrow(RuntimeException::class, 'failed size verification');
});

it('isolates a registered NFL fake inference child from ambient environment and Python paths', function () {
    $fixture = nflTabularRunFixture($this->nflMlTestRoot.'/environment-run');
    $artifact = app(NflTabularModelRunRegistrar::class)->register($fixture['run_directory'], $fixture['dataset_path']);
    $cli = nflTabularFakeCli($this->nflMlTestRoot.'/environment-cli.php');
    config()->set('nfl_ml.process.command', [PHP_BINARY, $cli]);
    $prior = [];
    foreach (['PICKSPORTS_TEST_NFL_ENV_SENTINEL' => 'synthetic-private-sentinel', 'PYTHONPATH' => '/synthetic-poison-not-a-package'] as $name => $value) {
        $prior[$name] = ['process' => getenv($name), 'env_exists' => array_key_exists($name, $_ENV), 'env' => $_ENV[$name] ?? null,
            'server_exists' => array_key_exists($name, $_SERVER), 'server' => $_SERVER[$name] ?? null];
        putenv($name.'='.$value);
        $_ENV[$name] = $value;
        $_SERVER[$name] = $value;
    }
    try {
        $output = app(NflTabularModelInferenceService::class)->predict($artifact, ['feature_home_elo' => 1532]);
        expect($output['home_win_probability'])->toBe(0.614)
            ->and($output['artifact_id'])->toBe($artifact->id)
            ->and($output['dataset_hash'])->toBe($fixture['dataset_hash'])
            ->and(File::glob(config('nfl_ml.bundle.input_directory').'/*.json'))->toBe([]);
    } finally {
        foreach ($prior as $name => $saved) {
            putenv($saved['process'] === false ? $name : $name.'='.$saved['process']);
            if ($saved['env_exists']) {
                $_ENV[$name] = $saved['env'];
            } else {
                unset($_ENV[$name]);
            }
            if ($saved['server_exists']) {
                $_SERVER[$name] = $saved['server'];
            } else {
                unset($_SERVER[$name]);
            }
        }
    }
});

it('bounds combined subprocess output and cleans the owned inference input', function (string $stream) {
    $fixture = nflTabularRunFixture($this->nflMlTestRoot.'/output-budget-run');
    $artifact = app(NflTabularModelRunRegistrar::class)->register($fixture['run_directory'], $fixture['dataset_path']);
    $cli = $this->nflMlTestRoot.'/output-budget-cli.php';
    File::put($cli, '<?php fwrite('.$stream.', str_repeat("x", 70000));');
    config(['nfl_ml.process.command' => [PHP_BINARY, $cli]]);
    expect(fn () => app(NflTabularModelInferenceService::class)->predict($artifact, ['feature_home_elo' => 1532]))
        ->toThrow(RuntimeException::class, 'output exceeded its byte budget')
        ->and(File::glob(config('nfl_ml.bundle.input_directory').'/*.json'))->toBe([]);
})->with(['STDOUT', 'STDERR']);

it('passes isolated arguments and fixed thread limits through the owned inference process boundary', function () {
    $fixture = nflTabularRunFixture($this->nflMlTestRoot.'/owned-process-run');
    $artifact = app(NflTabularModelRunRegistrar::class)->register($fixture['run_directory'], $fixture['dataset_path']);
    $cli = nflTabularFakeCli($this->nflMlTestRoot.'/owned-process-cli.php');
    $binary = $this->nflMlTestRoot.'/inert-owned-python';
    File::put($binary, '#!/bin/sh'."\n".'[ "$1" = "-I" ] && [ "$2" = "-B" ] || exit 9'."\n"
        .'[ "$OMP_NUM_THREADS" = "1" ] && [ "$OPENBLAS_NUM_THREADS" = "1" ] && [ "$NUMBA_NUM_THREADS" = "1" ] || exit 8'."\n"
        .'shift 2'."\n".'exec '.escapeshellarg(PHP_BINARY).' '.escapeshellarg($cli).' "$@"'."\n");
    chmod($binary, 0700);
    // Inert process-contract fixture only; real envelope/metadata refusal and ARM execution have separate controls.
    $release = Mockery::mock(OwnedMlRuntimeRelease::class);
    $release->shouldReceive('admission')->once()->with($binary)->andReturn(['selection' => []]);
    app()->instance(OwnedMlRuntimeRelease::class, $release);
    $probe = Mockery::mock(MlRuntimeProbe::class);
    $probe->shouldReceive('verify')->once()->with($binary, ['nfl']);
    app()->instance(MlRuntimeProbe::class, $probe);
    config(['nfl_ml.process.command' => [$binary]]);
    $before = getenv('OMP_NUM_THREADS');
    putenv('OMP_NUM_THREADS=99');
    try {
        $output = app(NflTabularModelInferenceService::class)->predict($artifact, ['feature_home_elo' => 1532]);
        expect($output['artifact_id'])->toBe($artifact->id)
            ->and(File::glob(config('nfl_ml.bundle.input_directory').'/*.json'))->toBe([]);
    } finally {
        putenv($before === false ? 'OMP_NUM_THREADS' : 'OMP_NUM_THREADS='.$before);
    }
});

it('requires owned standalone capacity before private inference can touch artifact transport', function () {
    $registry = Mockery::mock(ModelArtifactRegistry::class);
    $registry->shouldNotReceive('materializeArtifact');
    $service = new NflTabularModelInferenceService($registry, app(NflTabularModelBundle::class));
    $capacity = new NflShadowCapacity;
    DB::table(NflShadowCapacity::TABLE)->insertOrIgnore(['slot_key' => NflShadowCapacity::KEY]);
    expect(fn () => $service->predict(new ModelArtifact, ['x' => 1], $capacity))
        ->toThrow(RuntimeException::class, 'current capacity ownership');
    $capacity->claim();
    DB::beginTransaction();
    try {
        expect(fn () => $service->predict(new ModelArtifact, ['x' => 1], $capacity))
            ->toThrow(RuntimeException::class, 'outside SQL transactions');
    } finally {
        DB::rollBack();
        $capacity->release();
    }
});

it('keeps private capacity through real inference and cleanup without releasing the caller slot', function () {
    $fixture = nflTabularRunFixture($this->nflMlTestRoot.'/capacity-process-run');
    $artifact = app(NflTabularModelRunRegistrar::class)->register($fixture['run_directory'], $fixture['dataset_path']);
    $cli = nflTabularFakeCli($this->nflMlTestRoot.'/capacity-process-cli.php');
    config(['nfl_ml.process.command' => [PHP_BINARY, $cli]]);
    DB::table(NflShadowCapacity::TABLE)->insertOrIgnore(['slot_key' => NflShadowCapacity::KEY]);
    $capacity = new NflShadowCapacity;
    $capacity->claim();
    try {
        $output = app(NflTabularModelInferenceService::class)->predict($artifact, ['feature_home_elo' => 1532], $capacity);
        expect($output['artifact_id'])->toBe($artifact->id)
            ->and((new NflShadowCapacity)->claim())->toBeFalse()
            ->and(File::glob(config('nfl_ml.bundle.input_directory').'/*.json'))->toBe([]);
        $children = (new ReflectionProperty($capacity, 'processes'))->getValue($capacity);
        expect($children)->toHaveCount(1);
        foreach ($children as $child) {
            expect($child->isStarted())->toBeTrue()->and($child->isRunning())->toBeFalse();
        }
    } finally {
        $capacity->release();
    }
    expect(DB::table(NflShadowCapacity::TABLE)->value('owner_token'))->toBeNull();
});

it('refuses an otherwise valid private result if capacity changes during final artifact admission', function () {
    $fixture = nflTabularRunFixture($this->nflMlTestRoot.'/capacity-final-run');
    $artifact = app(NflTabularModelRunRegistrar::class)->register($fixture['run_directory'], $fixture['dataset_path']);
    $cli = nflTabularFakeCli($this->nflMlTestRoot.'/capacity-final-cli.php');
    $marker = $this->nflMlTestRoot.'/child-executed';
    File::put($cli, str_replace('<?php', '<?php '.'file_put_contents('.var_export($marker, true).", 'executed');", File::get($cli)));
    config(['nfl_ml.process.command' => [PHP_BINARY, $cli]]);
    DB::table(NflShadowCapacity::TABLE)->insertOrIgnore(['slot_key' => NflShadowCapacity::KEY]);
    $capacity = new NflShadowCapacity;
    $capacity->claim();
    $token = DB::table(NflShadowCapacity::TABLE)->value('owner_token');
    $replacement = (string) Str::uuid();
    $original = ModelArtifact::getEventDispatcher();
    ModelArtifact::setEventDispatcher(clone $original);
    ModelArtifact::retrieved(function (ModelArtifact $current) use ($artifact, $marker, $replacement): void {
        if ($current->id === $artifact->id && is_file($marker)) {
            DB::table(NflShadowCapacity::TABLE)->update(['owner_token' => $replacement]);
        }
    });
    try {
        expect(fn () => app(NflTabularModelInferenceService::class)->predict($artifact, ['feature_home_elo' => 1532], $capacity))
            ->toThrow(RuntimeException::class, 'ownership changed');
        expect(is_file($marker))->toBeTrue()
            ->and(DB::table(NflShadowCapacity::TABLE)->value('owner_token'))->toBe($replacement)
            ->and(File::glob(config('nfl_ml.bundle.input_directory').'/*.json'))->toBe([]);
        expect(fn () => $capacity->release())->toThrow(RuntimeException::class, 'ownership changed');
    } finally {
        ModelArtifact::setEventDispatcher($original);
        // Synthetic corruption fixture only: restore the original token for teardown, never a production recovery path.
        DB::table(NflShadowCapacity::TABLE)->update(['owner_token' => $token]);
        $capacity->release();
    }
});

it('rejects a subprocess response whose artifact lineage does not match Laravel', function () {
    $fixture = nflTabularRunFixture($this->nflMlTestRoot.'/lineage-run');
    $artifact = app(NflTabularModelRunRegistrar::class)->register($fixture['run_directory']);
    $cli = nflTabularFakeCli($this->nflMlTestRoot.'/wrong-lineage-cli.php', [
        'artifact_id' => (string) Str::uuid(),
    ]);
    config()->set('nfl_ml.process.command', [PHP_BINARY, $cli]);

    expect(fn () => app(NflTabularModelInferenceService::class)->predict($artifact, [
        'feature_home_elo' => 1532,
    ]))->toThrow(RuntimeException::class, 'failed lineage verification');
});

it('maps a registered tabular model into tracking-only NFL shadow outputs', function () {
    $fixture = nflTabularRunFixture($this->nflMlTestRoot.'/shadow-run');
    $artifact = app(NflTabularModelRunRegistrar::class)->register($fixture['run_directory']);
    $cli = nflTabularFakeCli($this->nflMlTestRoot.'/shadow-cli.php');
    config()->set('nfl_ml.process.command', [PHP_BINARY, $cli]);
    config()->set('nfl_ml.shadow.enabled', true);
    config()->set('nfl_ml.shadow.artifact_id', $artifact->id);

    $game = Game::factory()->create([
        'home_team_id' => Team::factory()->create()->id,
        'away_team_id' => Team::factory()->create()->id,
        'status' => 'STATUS_SCHEDULED',
    ]);
    $shadow = app(NflFullHistoricalShadowInferenceService::class)->evaluate(
        $game,
        [
            'predicted_spread' => 2.1,
            'predicted_total' => 43.9,
            'win_probability' => 0.55,
            'confidence_score' => 55.0,
        ],
        [
            'feature_home_elo' => 1532,
            'feature_market_home_spread' => -2.5,
            'feature_market_total' => 44.5,
        ],
    );

    expect($shadow)
        ->not->toBeNull()
        ->and($shadow['profile'])->toBe('python-tabular')
        ->and($shadow['challenger_output'])->toBe(0.614)
        ->and(data_get($shadow, 'challenger_outputs.predicted_spread'))->toBe(3.8)
        ->and(data_get($shadow, 'challenger_outputs.predicted_total'))->toBe(44.7)
        ->and($shadow['active_source'])->toBe('baseline')
        ->and($shadow['apply_to_live_output'])->toBeFalse()
        ->and($shadow['public_output_changed'])->toBeFalse()
        ->and($shadow['cohort'])->toHaveCount(1);
});

it('evaluates the active NFL challenger and promoted champion as one private cohort', function () {
    $challengerFixture = nflTabularRunFixture($this->nflMlTestRoot.'/cohort-challenger');
    $challenger = app(NflTabularModelRunRegistrar::class)->register(
        $challengerFixture['run_directory'],
    );
    $championFixture = nflTabularRunFixture($this->nflMlTestRoot.'/cohort-champion');
    $champion = app(NflTabularModelRunRegistrar::class)->register(
        $championFixture['run_directory'],
    );
    $champion->update([
        'status' => 'promoted',
        'promotion_decision' => [
            'promoted_markets' => ['win_probability', 'spread', 'total'],
        ],
        'promoted_at' => now()->subHour(),
    ]);
    app(ShadowArtifactSelector::class)->activateChallenger($challenger, [
        'source' => 'weekly_training',
    ]);

    config()->set('nfl_ml.process.command', [
        PHP_BINARY,
        nflTabularFakeCli($this->nflMlTestRoot.'/cohort-cli.php'),
    ]);
    config()->set('nfl_ml.shadow.enabled', true);
    config()->set('nfl_ml.shadow.artifact_id', '');
    $game = Game::factory()->create([
        'home_team_id' => Team::factory()->create()->id,
        'away_team_id' => Team::factory()->create()->id,
        'status' => 'STATUS_SCHEDULED',
    ]);

    $shadow = app(NflFullHistoricalShadowInferenceService::class)->evaluate(
        $game,
        [
            'predicted_spread' => 2.1,
            'predicted_total' => 43.9,
            'win_probability' => 0.55,
            'confidence_score' => 55.0,
        ],
        [
            'feature_home_elo' => 1532,
            'feature_market_home_spread' => -2.5,
            'feature_market_total' => 44.5,
        ],
    );
    $snapshotRun = app(ModelRunRecorder::class)->create(
        sport: 'nfl',
        runType: 'pregame_prediction',
        modelVersion: 'rules-v1',
        featureVersion: 'nfl-pregame-ml-v3',
        blendVersion: 'baseline-v1',
        status: 'completed',
        completedAt: now(),
    );
    $snapshot = PredictionFeatureSnapshot::query()->create([
        'sport' => 'nfl',
        'prediction_table' => 'nfl_predictions',
        'prediction_id' => $game->id,
        'game_id' => $game->id,
        'snapshot_run_id' => (string) Str::uuid(),
        'model_run_id' => $snapshotRun->id,
        'model_version' => 'rules-v1',
        'feature_version' => 'nfl-pregame-ml-v3',
        'blend_version' => 'baseline-v1',
        'features' => ['home_elo' => 1532],
        'outputs' => ['active_source' => 'baseline'],
        'model_metadata' => ['shadow_inference' => $shadow],
        'feature_hash' => hash('sha256', 'nfl-cohort-snapshot'),
        'generated_at' => now(),
        'game_start_at' => now()->addDay(),
        'features_available_at' => now(),
        'pregame_safe' => true,
        'availability_status' => 'observed_pregame',
    ]);
    app(ShadowModelOutputRecorder::class)->record($snapshot);

    expect($shadow)->not->toBeNull()
        ->and(collect($shadow['cohort'])->pluck('artifact_id')->all())
        ->toBe([$challenger->id, $champion->id])
        ->and(collect($shadow['cohort'])->every(
            fn (array $context): bool => $context['active_source'] === 'baseline'
                && $context['apply_to_live_output'] === false
                && $context['public_output_changed'] === false,
        ))->toBeTrue()
        ->and($shadow['artifact_id'])->toBe($challenger->id)
        ->and(ShadowModelOutput::query()
            ->where('prediction_feature_snapshot_id', $snapshot->id)
            ->count())->toBe(6)
        ->and(ShadowModelOutput::query()
            ->where('prediction_feature_snapshot_id', $snapshot->id)
            ->get()
            ->every(fn (ShadowModelOutput $output): bool => data_get(
                $output->explanation,
                'public_output_changed',
            ) === false))->toBeTrue();
});

/**
 * @return array{
 *     run_directory: string,
 *     dataset_path: string,
 *     dataset_hash: string,
 *     model_run_id: string,
 *     artifact_id: string,
 *     config_hash: string
 * }
 */
function nflTabularRunFixture(string $runDirectory, ?string $modelRunId = null): array
{
    File::ensureDirectoryExists($runDirectory.'/models');
    File::ensureDirectoryExists($runDirectory.'/calibrators');
    File::ensureDirectoryExists($runDirectory.'/explanations');
    File::ensureDirectoryExists($runDirectory.'/tuning');

    $files = [
        'calibrators/logistic_regression_isotonic.json' => 'logistic-isotonic',
        'calibrators/logistic_regression_platt.json' => 'logistic-platt',
        'calibrators/xgboost_isotonic.json' => 'xgboost-isotonic',
        'calibrators/xgboost_platt.json' => 'xgboost-platt',
        'feature_schema.json' => "schema_version: nfl-pregame-ml-v1\n",
        'models/logistic_classifier.json' => 'logistic-model',
        'models/xgboost_classifier.json' => 'xgboost-classifier',
        'models/xgboost_home_margin.json' => 'xgboost-margin',
        'models/xgboost_total_points.json' => 'xgboost-total',
        'tuning/optuna_provenance.json' => '{}',
        'explanations/global_shap_importance.json' => '{}',
        'explanations/xgboost_feature_importance.json' => '{}',
        'explanations/shap_values.parquet' => 'synthetic-non-executable-evidence',
        'prediction_example.json' => "{}\n",
        'preprocessor.json' => 'preprocessor',
    ];
    $modelRunId ??= (string) Str::uuid();
    $artifactId = (string) Str::uuid();
    $datasetPath = dirname($runDirectory).'/training-data.csv';
    File::put($datasetPath, "game_id,feature_home_elo,target_home_win\n1,1532,1\n");
    $datasetHash = hash_file('sha256', $datasetPath);
    $featureSchemaHash = hash('sha256', 'feature-schema');
    $configHash = hash('sha256', 'training-config');

    $evaluation = [
        'report_type' => 'nfl_tabular_walk_forward_evaluation',
        'model_run_id' => $modelRunId,
        'artifact_id' => $artifactId,
        'dataset' => ['sha256' => $datasetHash],
        'feature_schema' => ['sha256' => $featureSchemaHash],
        'final_holdout' => [
            'test_season' => 2025,
            'classifiers' => ['xgboost' => ['test_calibrated' => ['brier' => 0.21]]],
        ],
        'walk_forward' => ['summary' => ['window_count' => 11]],
    ];
    $files['evaluation.json'] = json_encode(
        $evaluation,
        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
    ).PHP_EOL;

    foreach ($files as $relativePath => $contents) {
        File::put($runDirectory.'/'.$relativePath, $contents);
    }

    $inventory = [];
    foreach (array_keys($files) as $relativePath) {
        $path = $runDirectory.'/'.$relativePath;
        $inventory[$relativePath] = [
            'sha256' => hash_file('sha256', $path),
            'bytes' => filesize($path),
        ];
    }
    ksort($inventory);

    $manifest = [
        'manifest_version' => 2,
        'execution_format' => 'picksports-nfl-tabular-numeric-v1',
        'model_type' => 'nfl_tabular_bundle',
        'blend_version' => 'baseline-anchored-v2',
        'model_version' => 'nfl-tabular-v3',
        'model_run_id' => $modelRunId,
        'artifact_id' => $artifactId,
        'generated_at' => '2026-07-26T12:00:00+00:00',
        'dataset_hash' => $datasetHash,
        'feature_schema_version' => 'nfl-pregame-ml-v1',
        'feature_schema_hash' => $featureSchemaHash,
        'config_hash' => $configHash,
        'code_version' => str_repeat('a', 40),
        'source_hash' => hash('sha256', 'source'),
        'seed' => 20260726,
        'champion_classifier' => 'xgboost',
        'selected_calibrators' => [
            'logistic_regression' => 'platt',
            'xgboost' => 'platt',
        ],
        'training_seasons' => range(2009, 2023),
        'calibration_season' => 2024,
        'held_out_test_season' => 2025,
        'artifacts' => $inventory,
    ];
    File::put(
        $runDirectory.'/manifest.json',
        json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).PHP_EOL,
    );

    return [
        'run_directory' => $runDirectory,
        'dataset_path' => $datasetPath,
        'dataset_hash' => $datasetHash,
        'model_run_id' => $modelRunId,
        'artifact_id' => $artifactId,
        'config_hash' => $configHash,
    ];
}

/**
 * @param  array<string, mixed>  $overrides
 */
function nflTabularFakeCli(string $path, array $overrides = []): string
{
    $overrideCode = var_export($overrides, true);
    File::put($path, <<<'PHP'
<?php

if (getenv('PICKSPORTS_TEST_NFL_ENV_SENTINEL') !== false) {
    fwrite(STDERR, 'Unexpected synthetic inherited environment sentinel.');
    exit(23);
}
if (getenv('PYTHONPATH') !== __EXPECTED_NFL_SOURCE_PATH__) {
    fwrite(STDERR, 'Controlled NFL source path was not preserved.');
    exit(24);
}
$arguments = array_slice($argv, 1);
if (($arguments[0] ?? null) !== 'predict') {
    fwrite(STDERR, "expected predict command\n");
    exit(2);
}
$runDirectory = $arguments[array_search('--run-dir', $arguments, true) + 1] ?? null;
$inputPath = $arguments[array_search('--input', $arguments, true) + 1] ?? null;
$manifest = json_decode((string) file_get_contents($runDirectory.'/manifest.json'), true);
$features = json_decode((string) file_get_contents($inputPath), true);
$output = [
    'home_win_probability' => 0.614,
    'expected_home_margin' => 3.8,
    'expected_total' => 44.7,
    'home_cover_probability' => 0.558,
    'over_probability' => 0.472,
    'uncertainty' => 0.081,
    'model_run_id' => $manifest['model_run_id'],
    'artifact_id' => $manifest['artifact_id'],
    'dataset_hash' => $manifest['dataset_hash'],
    'feature_hash' => hash('sha256', json_encode($features)),
];
$output = array_replace($output, __OVERRIDES__);
echo json_encode([$output], JSON_THROW_ON_ERROR);
PHP);
    File::put($path, str_replace(['__OVERRIDES__', '__EXPECTED_NFL_SOURCE_PATH__'],
        [$overrideCode, var_export(rtrim((string) config('nfl_ml.process.package_directory', base_path('ml/nfl')), '/').'/src', true)], File::get($path)));

    return $path;
}

// Optional bounded synthetic raw-state evidence; captured before desired assertions.
$captureNflFinalFenceState = static function (string $control, array $outcome, bool $callbackFired): void {
    $path = getenv('OPS_NFL_FINAL_FENCE_STATE_TRACE');
    if (! is_string($path) || $path === '') {
        return;
    }
    $rows = [];
    foreach (['runs' => ModelRun::class, 'artifacts' => ModelArtifact::class,
        'attempts' => ModelTrainingAttempt::class] as $kind => $model) {
        $records = $model::query()->orderBy('id')->limit(5)->get();
        if ($records->count() > 4) {
            throw new RuntimeException('Synthetic final-fence row trace exceeds its bounded fixture inventory.');
        }
        $rows[$kind] = $records->map(static fn ($record): array => $record->getRawOriginal())->all();
    }
    $record = ['control' => $control, 'outcome' => $outcome, 'callback_fired' => $callbackFired,
        'whole_synthetic_raw_rows_before_desired_assertions' => $rows];
    $line = json_encode($record, JSON_THROW_ON_ERROR)."\n";
    if (strlen($line) > 4194304 || file_put_contents($path, $line, FILE_APPEND | LOCK_EX) !== strlen($line)) {
        throw new RuntimeException('Unable to persist bounded synthetic final-fence state.');
    }
    chmod($path, 0600);
};

it('refuses a direct NFL registration acknowledgement whose training run observer rewrites its artifact', function () use ($captureNflFinalFenceState) {
    $fixture = nflTabularRunFixture($this->nflMlTestRoot.'/late-artifact-rewrite');
    $event = 'eloquent.updated: '.ModelRun::class;
    $changed = false;
    ModelRun::updated(function (ModelRun $run) use (&$changed): void {
        if ($run->sport === 'nfl' && $run->run_type === 'training' && $run->status === 'completed') {
            $changed = ModelArtifact::query()->where('training_run_id', $run->id)->update(['dataset_hash' => str_repeat('f', 64)]) === 1;
        }
    });
    try {
        $refusal = null;
        $returned = null;
        try {
            $returned = app(NflTabularModelRunRegistrar::class)->register($fixture['run_directory'], $fixture['dataset_path']);
        } catch (RuntimeException $exception) {
            $refusal = ['class' => $exception::class, 'message' => $exception->getMessage()];
        }
        $captureNflFinalFenceState(basename($fixture['run_directory']),
            ['refusal' => $refusal, 'returned_artifact_id' => $returned?->id], $changed);
        expect($refusal['class'] ?? null)->toBe(RuntimeException::class);
        expect($changed)->toBeTrue()->and(ModelArtifact::query()->count())->toBe(0)->and(ModelRun::query()->count())->toBe(0);
    } finally {
        ModelRun::setEventDispatcher($this->originalNflRegistrationDispatcher);
    }
})->group('nfl-completion-final-fence-control');

it('refuses a direct NFL registration acknowledgement whose persisted run differs after its observer', function () use ($captureNflFinalFenceState) {
    $fixture = nflTabularRunFixture($this->nflMlTestRoot.'/late-run-rewrite');
    $event = 'eloquent.updated: '.ModelRun::class;
    $changed = false;
    ModelRun::updated(function (ModelRun $run) use (&$changed): void {
        if ($run->sport === 'nfl' && $run->run_type === 'training' && $run->status === 'completed') {
            $changed = ModelRun::query()->whereKey($run->id)->update(['code_version' => 'synthetic-observer-rewrite']) === 1;
        }
    });
    try {
        $refusal = null;
        $returned = null;
        try {
            $returned = app(NflTabularModelRunRegistrar::class)->register($fixture['run_directory'], $fixture['dataset_path']);
        } catch (RuntimeException $exception) {
            $refusal = ['class' => $exception::class, 'message' => $exception->getMessage()];
        }
        $captureNflFinalFenceState(basename($fixture['run_directory']),
            ['refusal' => $refusal, 'returned_artifact_id' => $returned?->id], $changed);
        expect($refusal['class'] ?? null)->toBe(RuntimeException::class);
        expect($changed)->toBeTrue()->and(ModelArtifact::query()->count())->toBe(0)->and(ModelRun::query()->count())->toBe(0);
    } finally {
        ModelRun::setEventDispatcher($this->originalNflRegistrationDispatcher);
    }
})->group('nfl-completion-final-fence-control');

it('retains a published NFL artifact when an independent preparation resumes a stale absence check and its put fails', function () use ($captureNflFinalFenceState) {
    $runId = (string) Str::uuid();
    $fixture = nflTabularRunFixture($this->nflMlTestRoot.'/interleaved-owned-store', $runId);
    expect(Str::isUuid($fixture['model_run_id']))->toBeTrue()->and(Str::isUuid($fixture['artifact_id']))->toBeTrue();
    $real = Storage::disk('nfl-tabular-artifacts');
    $cache = Storage::disk('nfl-tabular-cache');
    $proxy = Mockery::mock(FilesystemAdapter::class);
    $interruptedKey = null;
    $published = null;
    $publishedBefore = null;
    $hashBefore = null;
    $bytesBefore = null;
    $absenceObserved = null;
    $interrupted = false;
    foreach (['size', 'readStream', 'setVisibility', 'path'] as $method) {
        $proxy->shouldReceive($method)->andReturnUsing(fn (...$args) => $real->$method(...$args));
    }
    $proxy->shouldReceive('exists')->andReturnUsing(function (string $key) use ($real, $fixture, &$interruptedKey, &$published, &$publishedBefore, &$hashBefore, &$bytesBefore, &$absenceObserved): bool {
        $observed = $real->exists($key);
        if ($interruptedKey === null && str_contains($key, '/artifacts/')) {
            $interruptedKey = $key;
            $absenceObserved = $observed;
            // The competing registrar really stages and publishes AFTER the other reader observed absence.
            $published = app(NflTabularModelRunRegistrar::class)->register($fixture['run_directory'], $fixture['dataset_path']);
            $publishedBefore = $published->fresh()->getAttributes();
            $hashBefore = hash('sha256', $real->get($published->artifact_object_key));
            $bytesBefore = $real->size($published->artifact_object_key);
        }

        return $observed;
    });
    $proxy->shouldReceive('put')->andReturnUsing(function (string $key, $contents, array $options = []) use ($real, &$interruptedKey, &$published, &$interrupted): bool {
        if ($published !== null && $key === $interruptedKey) {
            $interrupted = true;
            $real->put($key, 'synthetic interrupted private staging bytes', $options);
            throw new RuntimeException('Synthetic unpublished staging failure.');
        }

        return $real->put($key, $contents, $options);
    });
    Storage::partialMock()->shouldReceive('disk')->with('nfl-tabular-artifacts')->andReturn($proxy);
    Storage::shouldReceive('disk')->with('nfl-tabular-cache')->andReturn($cache);
    $refusal = null;
    try {
        app(NflTabularModelRunRegistrar::class)->register($fixture['run_directory'], $fixture['dataset_path']);
    } catch (RuntimeException $exception) {
        $refusal = ['class' => $exception::class, 'message' => $exception->getMessage()];
    }
    $after = $published?->fresh();
    $hashAfter = $after === null ? null : hash('sha256', $real->get($after->artifact_object_key));
    $bytesAfter = $after === null ? null : $real->size($after->artifact_object_key);
    $captureNflFinalFenceState('independent-preparation-storage-ownership', [
        'real_absence_observed_before_other_publication' => $absenceObserved,
        'refusal' => $refusal, 'failed_unpublished_key' => $interruptedKey,
        'published_key' => $after?->artifact_object_key, 'published_before' => $publishedBefore,
        'hash_before' => $hashBefore, 'hash_after' => $hashAfter, 'bytes_before' => $bytesBefore, 'bytes_after' => $bytesAfter,
    ], $interrupted);
    expect($absenceObserved)->toBeFalse()->and($interrupted)->toBeTrue()
        ->and($refusal)->toBe(['class' => RuntimeException::class, 'message' => 'Synthetic unpublished staging failure.'])
        ->and($after)->not->toBeNull()->and($after->artifact_object_key)->not->toBe($interruptedKey)
        ->and($hashAfter)->toBe($hashBefore)->and($hashAfter)->toBe($after->artifact_hash)
        ->and($bytesAfter)->toBe($bytesBefore)->and($bytesAfter)->toBe($after->artifact_size)
        ->and($after->getAttributes())->toBe($publishedBefore)
        ->and(ModelArtifact::query()->count())->toBe(1)->and(ModelRun::query()->count())->toBe(1);
})->group('nfl-prepared-storage-ownership');

function nflNativeJsonMetricFixture(string $directory): array
{
    $fixture = nflTabularRunFixture($directory);
    $reportPath = $fixture['run_directory'].'/evaluation.json';
    $report = json_decode(File::get($reportPath), true, 64, JSON_THROW_ON_ERROR);
    $report['walk_forward']['summary']['mean_home_margin_mae'] = 1.3139849999999997;
    $report['walk_forward']['summary']['integer_identity'] = 9007199254740993;
    File::put($reportPath, json_encode($report, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
    $manifestPath = $fixture['run_directory'].'/manifest.json';
    $manifest = json_decode(File::get($manifestPath), true, 64, JSON_THROW_ON_ERROR);
    $manifest['runtime_seconds'] = 1.3139849999999997;
    $manifest['artifacts']['evaluation.json'] = ['sha256' => hash_file('sha256', $reportPath), 'bytes' => filesize($reportPath)];
    File::put($manifestPath, json_encode($manifest, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));

    return $fixture;
}

it('registers native JSON metric serialization with exact report identity', function () {
    $fixture = nflNativeJsonMetricFixture($this->nflMlTestRoot.'/native-metrics');
    $reportPath = $fixture['run_directory'].'/evaluation.json';
    $artifact = app(NflTabularModelRunRegistrar::class)->register($fixture['run_directory'], $fixture['dataset_path']);
    expect($artifact->status)->toBe('challenger')->and($artifact->promoted_at)->toBeNull()
        ->and($artifact->evaluation_report_hash)->toBe(hash_file('sha256', $reportPath))
        ->and(data_get($artifact->metrics, 'walk_forward.integer_identity'))->toBe(9007199254740993);
});

it('refuses JSON callback and stored rewrites around native metric serialization', function (string $mutation) {
    $fixture = nflNativeJsonMetricFixture($this->nflMlTestRoot.'/native-mutation');
    $dispatcher = ModelRun::getEventDispatcher();
    ModelRun::setEventDispatcher(clone $dispatcher);
    if ($mutation === 'run-callback-native') {
        ModelRun::creating(function (ModelRun $run) {
            if ($run->sport === 'nfl' && $run->run_type === 'training') {
                $metadata = $run->metadata;
                $metadata['python_manifest']['runtime_seconds'] = 1.3139849999999995;
                $run->metadata = $metadata;
            }
        });
    } else {
        $change = function (ModelArtifact $artifact) use ($mutation) {
            $metrics = $artifact->metrics;
            if (in_array($mutation, ['artifact-callback-native', 'artifact-updating-native'], true)) {
                $metrics['walk_forward']['mean_home_margin_mae'] = 1.3139849999999995;
                $artifact->metrics = $metrics;
            } else {
                if ($mutation === 'stored-integer-unit') {
                    $metrics['walk_forward']['integer_identity'] = 9007199254740992;
                } elseif ($mutation === 'stored-numeric-string') {
                    $metrics['walk_forward']['mean_home_margin_mae'] = '1.3139849999999997';
                } else {
                    $metrics['walk_forward']['mean_home_margin_mae'] = 1.3139849999999993;
                }
                DB::table('model_artifacts')->where('id', $artifact->id)->update(['metrics' => json_encode($metrics, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)]);
            }
        };
        if ($mutation === 'artifact-updating-native') {
            ModelArtifact::updating($change);
        } elseif ($mutation === 'artifact-callback-native') {
            ModelArtifact::creating($change);
        } else {
            ModelArtifact::created($change);
        }
    }
    try {
        $register = function () use ($fixture, $mutation) {
            $registrar = app(NflTabularModelRunRegistrar::class);
            if ($mutation !== 'artifact-updating-native') {
                return $registrar->register($fixture['run_directory'], $fixture['dataset_path']);
            }
            $prepared = $registrar->prepare($fixture['run_directory'], $fixture['dataset_path']);

            return DB::transaction(function () use ($registrar, $prepared) {
                $artifact = $registrar->persistPrepared($prepared);
                $changes = ['metrics' => [...$prepared->registration->artifactAttributes['metrics'], 'fixture_phase' => 'decision_update']];
                $artifact->forceFill($changes)->save();
                $registrar->assertArtifactCallback($prepared, $artifact, $changes);

                return $artifact;
            });
        };
        expect($register)->toThrow(RuntimeException::class);
    } finally {
        ModelRun::setEventDispatcher($dispatcher);
    }
    expect(ModelArtifact::query()->whereKey($fixture['artifact_id'])->exists())->toBeFalse()
        ->and(ModelRun::query()->whereKey($fixture['model_run_id'])->exists())->toBeFalse()
        ->and(DB::transactionLevel())->toBe(0);
})->with(['run-callback-native', 'artifact-callback-native', 'artifact-updating-native', 'stored-nearby-float', 'stored-integer-unit', 'stored-numeric-string']);
