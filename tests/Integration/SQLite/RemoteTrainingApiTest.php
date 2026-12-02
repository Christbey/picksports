<?php

use App\Models\ModelArtifact;
use App\Models\ModelRun;
use App\Models\ModelTrainingAttempt;
use App\Models\ModelTrainingTransferSlot;
use App\Models\ModelTrainingUpload;
use App\Models\ModelTrainingWorker;
use App\Services\ML\LocalTrainingExecutor;
use App\Services\ML\MlArtifactStorage;
use App\Services\ML\MlStoredObject;
use App\Services\ML\ModelPromotionEvaluator;
use App\Services\ML\RemoteTrainingCompletionBudget;
use App\Services\ML\RemoteTrainingPreparation;
use App\Services\ML\RemoteTrainingService;
use App\Services\ML\ShadowArtifactSelector;
use App\Services\ML\WeeklyChallengerTrainingService;
use App\Services\MLB\MlbArtifactCohortSerializer;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Pest\TestSuite;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;
use Tests\StandaloneTrainingTestCase;
use Tests\Support\EloClockFixture;
use Tests\Support\ObservedMlbDatasetFixture;
use Tests\Support\SingleActorSqliteMlbArtifactCohortSerializer;
use Tests\Support\TestDatabaseSafety;

uses(StandaloneTrainingTestCase::class);

beforeEach(function () {
    TestDatabaseSafety::assertSafe(config()->all(), app()->configurationIsCached(),
        Env::get('PICKSPORTS_TEST_MYSQL_DATABASE'), Env::get('PICKSPORTS_TEST_MYSQL_SOCKET'));
    if (DB::connection()->transactionLevel() !== 0) {
        throw new RuntimeException('Remote training fixture requires a standalone disposable test connection.');
    }
    $this->resetStandaloneTrainingDatabase();
    EloClockFixture::prepare();
    $this->travelTo(Carbon::parse('2026-06-30T06:00:00Z'));
    Http::preventStrayRequests();
    if (DB::connection()->getDriverName() === 'sqlite') {
        app()->instance(MlbArtifactCohortSerializer::class, new SingleActorSqliteMlbArtifactCohortSerializer);
    }
    // Actual owned source capture and explicit exporter; no inherited transaction or read-time stamping.
    $this->ownedMlbDataset = ObservedMlbDatasetFixture::create(true);
    $this->root = sys_get_temp_dir().'/picksports-remote-'.Str::uuid();
    Storage::fake('remote-test-objects');
    Storage::fake('remote-test-cache');
    config()->set('ml.storage.disk', 'remote-test-objects');
    config()->set('ml.storage.cache_disk', 'remote-test-cache');
    config()->set('ml.remote.enabled', true);
    config()->set('ml.remote.staging_directory', $this->root.'/staging');
    foreach (['nfl', 'mlb'] as $sport) {
        config()->set($sport.'_ml.weekly_training.work_directory', $this->root.'/'.$sport);
        config()->set($sport.'_ml.weekly_training.enabled', true);
        config()->set($sport.'_ml.bundle.staging_directory', $this->root.'/bundles/'.$sport);
        Artisan::shouldReceive('call')->with($sport.':export-training-data', Mockery::on(function (array $arguments) use ($sport): bool {
            if ($sport === 'mlb') {
                File::copy($this->ownedMlbDataset['path'], $arguments['--path']);
                File::copy($this->ownedMlbDataset['path'].'.manifest.json', $arguments['--path'].'.manifest.json');
            } else {
                File::put($arguments['--path'], "target_home_win\n1\n");
            }

            return true;
        }))->andReturn(0);
    }
    Artisan::shouldReceive('call')->with('nfl:backfill-historical-predictions', Mockery::type('array'))->andReturn(0);
    $this->completionFailures = 0;
    Event::listen('eloquent.updating: '.ModelArtifact::class, function (ModelArtifact $artifact): void {
        if ($artifact->sport === 'mlb' && $artifact->isDirty('promotion_decision') && $this->completionFailures > 0) {
            $this->completionFailures--;
            throw new RuntimeException('Simulated crash after object storage writes.');
        }
    });
    Artisan::shouldReceive('call')->with('sports:evaluate-model-promotion', Mockery::on(fn (array $arguments): bool => array_keys($arguments) === ['artifact']))
        ->andReturnUsing(function (): int {
            if ($this->completionFailures > 0) {
                $this->completionFailures--;
                throw new RuntimeException('Simulated crash after object storage writes.');
            }

            return 0;
        });
    $shadow = Mockery::mock(ShadowArtifactSelector::class);
    $shadow->shouldReceive('activeChallenger')->andReturnNull();
    app()->instance(ShadowArtifactSelector::class, $shadow);
    $this->token = bin2hex(random_bytes(48));
    $this->worker = ModelTrainingWorker::query()->create([
        'id' => (string) Str::uuid(), 'name' => 'test mini', 'token_hash' => hash('sha256', $this->token),
        'sports' => ['nfl', 'mlb'], 'abilities' => ['training:read', 'training:claim', 'training:upload', 'training:complete'],
        'expires_at' => now()->addDay(),
    ]);
    $this->headers = ['Authorization' => 'Bearer '.$this->token, 'Accept' => 'application/json'];
    $this->prepare = function (string $sport = 'mlb'): ModelRun {
        $result = app(WeeklyChallengerTrainingService::class)->run($sport, true, false, true, $this->worker->id);

        return ModelRun::query()->findOrFail($result['cycle_run_id']);
    };
    $this->claim = fn (ModelRun $cycle) => $this->postJson('/api/ml-worker/v1/cycles/'.$cycle->id.'/claim', [], $this->headers);
    $this->putArtifact = function (array $task, string $path, string $content, ?string $sha256 = null) {
        return $this->call('PUT', remoteAttemptUrl($task).'/files', [], [], [], [
            'HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$this->token,
            'HTTP_X_TRAINING_OWNER' => $task['owner_token'], 'HTTP_X_ARTIFACT_PATH' => $path,
            'HTTP_X_CONTENT_SHA256' => $sha256 ?? hash('sha256', $content), 'CONTENT_LENGTH' => (string) strlen($content),
            'CONTENT_TYPE' => 'application/octet-stream',
        ], $content);
    };
});

afterEach(function () {
    File::deleteDirectory($this->root);
    @unlink($this->ownedMlbDataset['path']);
    @unlink($this->ownedMlbDataset['path'].'.manifest.json');
    if (DB::connection()->getDriverName() === 'sqlite') {
        RefreshDatabaseState::$migrated = false;
    }
    RefreshDatabaseState::$inMemoryConnections = [];
    if (DB::connection()->getDriverName() === 'mysql') {
        DB::disconnect();
    }
});

function remoteAttemptUrl(array $task): string
{
    return '/api/ml-worker/v1/cycles/'.$task['cycle_id'].'/attempts/'.$task['attempt_id'];
}

function remoteFiles(array $task, string $schema): array
{
    $artifact = (string) Str::uuid();
    $schemaHash = hash('sha256', 'semantic-schema');
    $files = [
        'feature_schema.yaml' => $schema, 'preprocessor.joblib' => 'preprocessor', 'prediction_example.json' => '{}',
        'models/logistic_classifier.joblib' => 'logistic', 'models/xgboost_classifier.ubj' => 'classifier',
        'models/xgboost_home_margin.ubj' => 'margin', 'models/xgboost_total_points.ubj' => 'total',
        'calibrators/logistic_regression_isotonic.joblib' => 'isotonic', 'calibrators/logistic_regression_platt.joblib' => 'platt',
        'calibrators/xgboost_isotonic.joblib' => 'xgb-isotonic', 'calibrators/xgboost_platt.joblib' => 'xgb-platt',
        'evaluation.json' => json_encode([
            'report_type' => $task['sport'].'_tabular_walk_forward_evaluation',
            'model_type' => $task['sport'].'_tabular_bundle',
            'model_run_id' => $task['run_id'], 'artifact_id' => $artifact,
            'dataset' => ['sha256' => $task['dataset']['sha256']], 'feature_schema' => ['sha256' => $schemaHash],
        ]),
    ];
    if ($task['sport'] === 'nfl') {
        $files = array_combine(
            array_map(fn (string $path): string => str_replace(['.joblib', '.ubj', 'feature_schema.yaml'], ['.json', '.json', 'feature_schema.json'], $path), array_keys($files)),
            array_values($files),
        );
        $files['feature_schema.json'] = json_encode(Yaml::parse($schema), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE);
        $files['tuning/optuna_provenance.json'] = '{}';
        $files['explanations/global_shap_importance.json'] = '{}';
        $files['explanations/xgboost_feature_importance.json'] = '{}';
        $files['explanations/shap_values.parquet'] = 'synthetic-nonexecuted-evidence';
    }
    if ($task['sport'] === 'mlb') {
        $files = array_combine(
            array_map(fn (string $path): string => str_replace(['.joblib', '.ubj', 'feature_schema.yaml'], ['.json', '.json', 'feature_schema.json'], $path), array_keys($files)),
            array_values($files),
        );
        $files['feature_schema.json'] = json_encode(Yaml::parse($schema), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE);
    }
    $inventory = [];
    foreach ($files as $path => $content) {
        $inventory[$path] = ['sha256' => hash('sha256', $content), 'bytes' => strlen($content)];
    }
    $files['manifest.json'] = json_encode([
        'manifest_version' => $task['sport'] === 'nfl' ? 2 : 1,
        ...($task['sport'] === 'nfl' ? ['execution_format' => 'picksports-nfl-tabular-numeric-v1', 'blend_version' => 'baseline-anchored-v2'] : []),
        ...($task['sport'] === 'mlb' ? ['execution_format' => 'picksports-tabular-numeric-v1', 'generated_at' => now()->utc()->toIso8601String()] : []),
        'model_type' => $task['sport'].'_tabular_bundle',
        'model_version' => $task['sport'] === 'nfl' ? 'nfl-tabular-v3' : 'mlb-tabular-v1',
        'package' => 'picksports_'.$task['sport'].'_ml', 'module' => 'picksports_'.$task['sport'].'_ml',
        'model_run_id' => $task['run_id'], 'artifact_id' => $artifact,
        'dataset_hash' => $task['dataset']['sha256'], 'feature_schema_hash' => $schemaHash,
        'feature_schema_version' => $task['sport'] === 'nfl' ? 'nfl-pregame-ml-v3' : 'mlb-pregame-ml-v1',
        'generated_at' => now()->utc()->toIso8601String(),
        'source_hash' => $task['source_hash'], 'config_hash' => hash('sha256', 'config'), 'artifacts' => $inventory,
    ]);

    return $files;
}

function remoteResultHash(array $files): string
{
    ksort($files);
    $context = hash_init('sha256');
    foreach ($files as $path => $content) {
        hash_update($context, $path."\0".hash('sha256', $content)."\0".strlen($content)."\n");
    }

    return hash_final($context);
}

it('is opt in and requires dedicated expiring credentials rather than user authentication', function () {
    config()->set('ml.remote.enabled', false);
    $this->getJson('/api/ml-worker/v1/cycles', $this->headers)->assertNotFound();
    config()->set('ml.remote.enabled', true);
    $this->getJson('/api/ml-worker/v1/cycles')->assertUnauthorized();
    $this->getJson('/api/ml-worker/v1/cycles', ['Authorization' => 'Bearer '.str_repeat('b', 96)])->assertUnauthorized();
    $this->worker->update(['expires_at' => now()->subSecond()]);
    $this->getJson('/api/ml-worker/v1/cycles', $this->headers)->assertUnauthorized();
    $this->worker->update(['expires_at' => now()->addDay(), 'revoked_at' => now()]);
    $this->getJson('/api/ml-worker/v1/cycles', $this->headers)->assertUnauthorized();
});

it('enforces operation sport and assigned worker scope without exposing private metadata', function () {
    $cycle = ($this->prepare)();
    $this->getJson('/api/ml-worker/v1/cycles', $this->headers)->assertExactJson(['data' => [['cycle_id' => $cycle->id, 'sport' => 'mlb']]]);
    $this->worker->update(['abilities' => ['training:read']]);
    ($this->claim)($cycle)->assertForbidden();
    $this->worker->update(['abilities' => ['training:read', 'training:claim'], 'sports' => ['nfl']]);
    ($this->claim)($cycle)->assertNotFound();
    $this->worker->update(['sports' => ['mlb']]);
    $cycle->update(['metadata' => [...$cycle->metadata, 'remote_worker_id' => (string) Str::uuid()]]);
    ($this->claim)($cycle)->assertNotFound();
    expect(ModelTrainingAttempt::query()->count())->toBe(0);
});

it('downloads private immutable inputs replays claims and registers a complete verified run once', function (string $sport) {
    // Observe the real completion exception before the HTTP controller deliberately maps it to a generic conflict.
    $realTraining = app(RemoteTrainingService::class);
    $trainingProxy = Mockery::mock($realTraining);
    $trainingProxy->shouldReceive('complete')->andReturnUsing(function (...$arguments) use ($realTraining): array {
        try {
            return $realTraining->complete(...$arguments);
        } catch (Throwable $exception) {
            try {
                $message = substr($exception->getMessage(), 0, 2048);
                $message = preg_replace(['/\bBearer\s+\S+/i', '/\b[a-f0-9]{32,}\b/i', '/\b[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\b/i'],
                    ['Bearer [redacted]', '[redacted-identifier]', '[redacted-identifier]'], $message);
                fwrite(STDERR, 'REMOTE_COMPLETION_DIAGNOSTIC '.json_encode([
                    'class' => substr($exception::class, 0, 256),
                    'file' => substr($exception->getFile(), 0, 512),
                    'line' => $exception->getLine(),
                    'message' => $message,
                ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE).PHP_EOL);
            } catch (Throwable) {
                // Diagnostic output must never replace the original completion exception.
            }
            throw $exception;
        }
    });
    app()->instance(RemoteTrainingService::class, $trainingProxy);
    $cycle = ($this->prepare)($sport);
    $task = ($this->claim)($cycle)->assertOk()->json();
    expect(($this->claim)($cycle)->assertOk()->json())->toBe($task)
        ->and(ModelTrainingAttempt::query()->count())->toBe(1)
        ->and(json_encode($task))->not->toContain('object_key', 'token_hash', 'dataset_path', 'python_command', 'schema_path');
    File::delete(data_get($cycle->metadata, 'dataset_path'));
    if ($sport === 'mlb') {
        File::delete(data_get($cycle->metadata, 'dataset_path').'.manifest.json');
    }
    $ownerHeaders = [...$this->headers, 'X-Training-Owner' => $task['owner_token']];
    $this->get(remoteAttemptUrl($task).'/inputs/dataset', $ownerHeaders)->assertOk()->assertHeader('Cache-Control', 'no-store, private');
    $schema = File::get(config($sport.'_ml.weekly_training.schema_path'));
    $this->get(remoteAttemptUrl($task).'/inputs/schema', $ownerHeaders)->assertOk();
    $files = remoteFiles($task, $schema);
    foreach ($files as $path => $content) {
        ($this->putArtifact)($task, $path, $content)->assertOk();
    }
    ($this->putArtifact)($task, 'preprocessor.json', 'preprocessor')->assertOk();
    ($this->putArtifact)($task, 'preprocessor.json', 'conflict')->assertConflict();
    $headers = [...$ownerHeaders, 'X-Result-SHA256' => remoteResultHash($files)];
    $result = $this->postJson(remoteAttemptUrl($task).'/complete', [], $headers)->assertOk()->json();
    $budget = Mockery::mock(RemoteTrainingCompletionBudget::class);
    $budget->shouldNotReceive('run'); // Durable replay needs no disk, copy, or completion slot.
    app()->instance(RemoteTrainingCompletionBudget::class, $budget);
    $this->postJson(remoteAttemptUrl($task).'/complete', [], $headers)->assertOk()->assertExactJson($result);
    ($this->claim)($cycle)->assertOk()->assertJsonPath('status', 'completed')->assertJsonPath('result.artifact_id', $result['artifact_id']);
    $this->postJson(remoteAttemptUrl($task).'/complete', [], [...$ownerHeaders, 'X-Result-SHA256' => str_repeat('a', 64)])->assertConflict();
    ($this->putArtifact)($task, 'unexpected.json', '{}')->assertConflict();
    expect(ModelArtifact::query()->count())->toBe(1)
        ->and(ModelArtifact::query()->sole()->status)->toBe('challenger')
        ->and(ModelRun::query()->findOrFail($cycle->id)->status)->toBe('completed')
        ->and(ModelTrainingUpload::query()->count())->toBe(count($files));
    foreach (ModelTrainingUpload::query()->get() as $upload) {
        expect(Storage::disk($upload->disk)->getVisibility($upload->object_key))->toBe('private');
    }
    if ($sport === 'nfl') {
        $artifact = ModelArtifact::query()->sole();
        $storage = app(MlArtifactStorage::class);
        foreach ([['artifact', 'artifact_hash'], ['dataset', 'dataset_hash'], ['evaluation_report', 'evaluation_report_hash']] as [$kind, $hashField]) {
            $path = $artifact->{$kind.'_path'};
            expect(strlen($path))->toBeLessThanOrEqual(255)
                ->and($artifact->{$kind.'_object_key'})->toContain('/preparations/')
                ->and(File::delete($path))->toBeTrue()->and(File::exists($path))->toBeFalse();
            $materialized = $storage->materialize($artifact->{$kind.'_disk'}, $artifact->{$kind.'_object_key'},
                $artifact->{$hashField}, $artifact->{$kind.'_content_type'}, $artifact->{$kind.'_size'});
            expect($materialized)->toBe($path)
                ->and(hash_file('sha256', $materialized))->toBe($artifact->{$hashField})
                ->and($artifact->fresh()->{$kind.'_path'})->toBe($path);
        }
    }
})->with(['mlb', 'nfl']);

it('rejects traversal wrong hashes oversize files and quota overflow', function () {
    $task = ($this->claim)(($this->prepare)())->assertOk()->json();
    foreach (['../escape', '/absolute', 'models/../../escape', 'models\\escape', '.hidden', 'models//x'] as $path) {
        ($this->putArtifact)($task, $path, 'bad')->assertUnprocessable();
    }
    ($this->putArtifact)($task, 'model.ubj', 'bad', str_repeat('a', 64))->assertUnprocessable();
    config()->set('ml.remote.maximum_file_bytes', 2);
    ($this->putArtifact)($task, 'model.ubj', 'bad')->assertUnprocessable();
    config()->set('ml.remote.maximum_file_bytes', 100);
    config()->set('ml.remote.maximum_total_bytes', 4);
    ($this->putArtifact)($task, 'one.ubj', '123')->assertOk();
    ($this->putArtifact)($task, 'two.ubj', '456')->assertStatus(413);
    expect(ModelTrainingUpload::query()->count())->toBe(1);
});

it('rejects late or forged owners and recovers an expired claim', function () {
    $cycle = ($this->prepare)();
    $task = ($this->claim)($cycle)->assertOk()->json();
    $this->getJson(remoteAttemptUrl($task).'/inputs/dataset', [...$this->headers, 'X-Training-Owner' => (string) Str::uuid()])->assertConflict();
    $this->travel(15001)->seconds();
    $replacement = ($this->claim)($cycle)->assertOk()->json();
    expect($replacement['attempt_id'])->not->toBe($task['attempt_id']);
    ($this->putArtifact)($task, 'old.json', '{}')->assertConflict();
    $this->postJson(remoteAttemptUrl($task).'/fail', [], [...$this->headers, 'X-Training-Owner' => $task['owner_token']])->assertConflict();
    expect(ModelTrainingUpload::query()->count())->toBe(0)
        ->and(ModelTrainingAttempt::query()->findOrFail($task['attempt_id'])->status)->toBe('abandoned');
});

it('rejects mismatched lineage schema and inventories without registration', function (string $problem) {
    $cycle = ($this->prepare)();
    $task = ($this->claim)($cycle)->assertOk()->json();
    $files = remoteFiles($task, File::get(config('mlb_ml.weekly_training.schema_path')));
    $manifest = json_decode($files['manifest.json'], true);
    if ($problem === 'source') {
        $manifest['source_hash'] = str_repeat('a', 64);
    } elseif ($problem === 'schema') {
        $files['feature_schema.json'] = 'wrong schema';
    } elseif ($problem === 'inventory') {
        $files['models/xgboost_classifier.json'] = 'corrupted after manifest';
    } else {
        unset($files['models/xgboost_classifier.json']);
    }
    $files['manifest.json'] = json_encode($manifest);
    foreach ($files as $path => $content) {
        ($this->putArtifact)($task, $path, $content)->assertOk();
    }
    $this->postJson(remoteAttemptUrl($task).'/complete', [], [...$this->headers,
        'X-Training-Owner' => $task['owner_token'], 'X-Result-SHA256' => remoteResultHash($files),
    ])->assertUnprocessable();
    expect(ModelArtifact::query()->count())->toBe(0)
        ->and(ModelTrainingAttempt::query()->sole()->status)->toBe('running');
})->with(['source', 'schema', 'inventory', 'missing']);

it('makes upload receipts immutable even through quiet model methods', function () {
    $task = ($this->claim)(($this->prepare)())->assertOk()->json();
    ($this->putArtifact)($task, 'example.json', '{}')->assertOk();
    $upload = ModelTrainingUpload::query()->sole();
    expect(fn () => $upload->updateQuietly(['sha256' => str_repeat('b', 64)]))->toThrow(LogicException::class);
    expect(fn () => $upload->deleteQuietly())->toThrow(LogicException::class);
    expect(fn () => $upload->incrementQuietly('bytes'))->toThrow(LogicException::class);
    expect(fn () => $upload->decrementQuietly('bytes'))->toThrow(LogicException::class);
    expect($upload->refresh()->sha256)->toBe(hash('sha256', '{}'));
});

it('fences the public completion service against a mismatched cycle', function () {
    $cycle = ($this->prepare)();
    ($this->claim)($cycle)->assertOk();
    $other = $cycle->replicate();
    $other->id = (string) Str::uuid();
    $other->save();
    expect(fn () => app(WeeklyChallengerTrainingService::class)->completeAttempt(
        $other, ModelTrainingAttempt::query()->sole(), '/unused', str_repeat('a', 64),
    ))->toThrow(RuntimeException::class, 'does not match its attempt');
    expect(ModelArtifact::query()->count())->toBe(0);
});

it('reuses immutable stored objects when database completion rolls back after registration', function () {
    $cycle = ($this->prepare)();
    $task = ($this->claim)($cycle)->assertOk()->json();
    $files = remoteFiles($task, File::get(config('mlb_ml.weekly_training.schema_path')));
    foreach ($files as $path => $content) {
        ($this->putArtifact)($task, $path, $content)->assertOk();
    }
    $headers = [...$this->headers, 'X-Training-Owner' => $task['owner_token'], 'X-Result-SHA256' => remoteResultHash($files)];
    $this->completionFailures = 1;
    $this->postJson(remoteAttemptUrl($task).'/complete', [], $headers)->assertConflict();
    expect(ModelArtifact::query()->count())->toBe(0)
        ->and(ModelTrainingAttempt::query()->sole()->status)->toBe('running');
    $objectsAfterFailure = Storage::disk('remote-test-objects')->allFiles();
    $this->postJson(remoteAttemptUrl($task).'/complete', [], $headers)->assertOk();
    expect(ModelArtifact::query()->count())->toBe(1)
        ->and(Storage::disk('remote-test-objects')->allFiles())->toBe($objectsAfterFailure);
});

it('does not grant customer API access to a worker credential', function () {
    $this->getJson('/api/v2/auth/me', $this->headers)->assertUnauthorized();
});

it('matches the Python training source identity for each supported sport', function (string $sport) {
    $process = new Process([
        'python3', '-c', 'import runpy,sys; m=runpy.run_path(sys.argv[1]); print(m["source_hash"](m["Path"](sys.argv[2]),sys.argv[3]))',
        base_path('scripts/ml_worker.py'), base_path('ml/'.$sport), $sport,
    ]);
    $process->mustRun();
    expect(app(RemoteTrainingPreparation::class)->sourceHash($sport, base_path('ml/'.$sport)))
        ->toBe(trim($process->getOutput()));
})->with(['nfl', 'mlb']);

it('reserves bounded staging before body reads and reclaims expired upload reservations', function () {
    $cycle = ($this->prepare)();
    $task = ($this->claim)($cycle)->assertOk()->json();
    $oldOwner = (string) Str::uuid();
    $slot = ModelTrainingTransferSlot::query()->create([
        'worker_id' => $this->worker->id, 'attempt_id' => $task['attempt_id'],
        'owner_token' => $oldOwner, 'reserved_bytes' => 3, 'expires_at' => now()->addSeconds(600),
    ]);
    $oldDirectory = $this->root.'/staging/'.$oldOwner;
    File::ensureDirectoryExists($oldDirectory);
    File::put($oldDirectory.'/upload', 'old');
    $stream = fopen('php://temp', 'w+');
    fwrite($stream, 'new');
    rewind($stream);
    try {
        expect(fn () => app(RemoteTrainingService::class)->upload(
            $this->worker, $cycle->id, $task['attempt_id'], $task['owner_token'], 'model.ubj', hash('sha256', 'new'), $stream, 3,
        ))->toThrow(HttpException::class, 'Upload staging is busy');
        expect(ftell($stream))->toBe(0)->and(ModelTrainingUpload::query()->count())->toBe(0);
        $this->travel(601)->seconds();
        ($this->putArtifact)($task, 'model.ubj', 'new')->assertOk();
        expect(File::exists($oldDirectory))->toBeFalse()
            ->and($slot->refresh()->reserved_bytes)->toBe(0);
    } finally {
        fclose($stream);
    }
});

it('enforces global staging bytes and metadata caps before reading files', function () {
    $task = ($this->claim)(($this->prepare)())->assertOk()->json();
    config()->set('ml.remote.maximum_staging_bytes', 2);
    ($this->putArtifact)($task, 'model.ubj', '123')->assertStatus(429);
    config()->set('ml.remote.maximum_staging_bytes', 100);
    config()->set('ml.remote.maximum_manifest_bytes', 2);
    ($this->putArtifact)($task, 'manifest.json', '{} ')->assertStatus(413);
    config()->set('ml.remote.maximum_report_bytes', 2);
    ($this->putArtifact)($task, 'evaluation.json', '{} ')->assertStatus(413);
    expect(ModelTrainingUpload::query()->count())->toBe(0);
});

it('retains exhausted attempt history when a remote recovery claim is refused', function () {
    config()->set('ml.training.maximum_attempts', 1);
    $cycle = ($this->prepare)();
    $task = ($this->claim)($cycle)->assertOk()->json();
    $this->travel(15001)->seconds();
    ($this->claim)($cycle)->assertConflict();
    expect(ModelTrainingAttempt::query()->sole()->status)->toBe('abandoned')
        ->and($cycle->refresh()->status)->toBe('failed');
    $this->getJson('/api/ml-worker/v1/cycles', $this->headers)->assertExactJson(['data' => []]);
});

it('refuses unqualified remote completion and changed frozen caller bindings', function (string $change) {
    $cycle = ($this->prepare)();
    ($this->claim)($cycle)->assertOk();
    $cycle->refresh();
    if ($change === 'dataset') {
        File::put(data_get($cycle->metadata, 'dataset_path'), "target_home_win\n0\n");
    } else {
        $metadata = $cycle->metadata;
        $metadata['training_specification']['model_type'] = 'other-model';
        $cycle->metadata = $metadata;
    }
    expect(fn () => app(WeeklyChallengerTrainingService::class)->completeAttempt(
        $cycle, ModelTrainingAttempt::query()->sole(), '/unused', str_repeat('a', 64),
    ))->toThrow(RuntimeException::class, $change === 'dataset'
        ? 'MLB completion must bind its actual remote credential and uploads.'
        : 'MLB completion frozen cycle binding changed after its caller snapshot.');
    expect(ModelArtifact::query()->count())->toBe(0)
        ->and(ModelRun::query()->where('run_type', 'training')->count())->toBe(0)
        ->and(ModelTrainingAttempt::query()->sole()->status)->toBe('running');
    if ($change === 'dataset') {
        expect(hash_file('sha256', data_get($cycle->metadata, 'dataset_path')))->not->toBe(data_get($cycle->fresh()->metadata, 'dataset_hash'));
    }
})->with(['dataset', 'specification']);

it('refuses NFL numeric returned feature order drift before artifact registration', function () {
    $cycle = ($this->prepare)('nfl');
    $task = ($this->claim)($cycle)->assertOk()->json();
    $files = remoteFiles($task, File::get(config('nfl_ml.weekly_training.schema_path')));
    $schema = json_decode($files['feature_schema.json'], true, flags: JSON_THROW_ON_ERROR);
    $schema['features'] = array_reverse($schema['features'], true);
    $files['feature_schema.json'] = json_encode($schema, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
    $manifest = json_decode($files['manifest.json'], true, flags: JSON_THROW_ON_ERROR);
    $manifest['artifacts']['feature_schema.json'] = ['bytes' => strlen($files['feature_schema.json']), 'sha256' => hash('sha256', $files['feature_schema.json'])];
    $files['manifest.json'] = json_encode($manifest, JSON_THROW_ON_ERROR);
    foreach ($files as $path => $body) {
        ($this->putArtifact)($task, $path, $body)->assertOk();
    }
    $this->postJson(remoteAttemptUrl($task).'/complete', [], [...$this->headers, 'X-Training-Owner' => $task['owner_token'], 'X-Result-SHA256' => remoteResultHash($files)])
        ->assertUnprocessable();
    expect(ModelArtifact::query()->count())->toBe(0);
});

it('transfers NFL numeric components under their fixed component cap without broadening unknown JSON', function () {
    $cycle = ($this->prepare)('nfl');
    $task = ($this->claim)($cycle)->assertOk()->json();
    // Transport-only bytes: no completion or numerical model admission is claimed.
    $body = '{"padding":"'.str_repeat('x', 2097152).'"}';
    ($this->putArtifact)($task, 'preprocessor.json', $body)->assertOk();
    ($this->putArtifact)($task, 'unknown-model.json', $body)->assertStatus(413);
    $this->call('PUT', remoteAttemptUrl($task).'/files', [], [], [], [
        'HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$this->token,
        'HTTP_X_TRAINING_OWNER' => $task['owner_token'], 'HTTP_X_ARTIFACT_PATH' => 'models/xgboost_classifier.json',
        'HTTP_X_CONTENT_SHA256' => hash('sha256', ''), 'CONTENT_LENGTH' => '8388609', 'CONTENT_TYPE' => 'application/octet-stream',
    ], '')->assertStatus(413);
    expect(ModelTrainingUpload::query()->count())->toBe(1)->and(ModelArtifact::query()->count())->toBe(0);
});

it('publishes MLB upload storage outside worker and cycle SQL locks', function () {
    $cycle = ($this->prepare)();
    $task = ($this->claim)($cycle)->assertOk()->json();
    $real = Storage::disk('remote-test-objects');
    $disk = Mockery::mock(FilesystemAdapter::class);
    $levels = [];
    $disk->shouldReceive('put')->once()->andReturnUsing(function ($path, $contents, $options) use ($real, &$levels) {
        $levels[] = DB::connection()->transactionLevel();

        return $real->put($path, $contents, $options);
    });
    Storage::shouldReceive('disk')->with('remote-test-objects')->andReturn($disk);
    ($this->putArtifact)($task, 'preprocessor.json', '{}')->assertOk();
    expect($levels)->toBe([0])->and(ModelTrainingUpload::query()->count())->toBe(1);
});

it('rechecks MLB upload credentials after object staging before publishing its pointer', function () {
    $cycle = ($this->prepare)();
    $task = ($this->claim)($cycle)->assertOk()->json();
    $real = Storage::disk('remote-test-objects');
    $disk = Mockery::mock(FilesystemAdapter::class);
    $disk->shouldReceive('put')->once()->andReturnUsing(function ($path, $contents, $options) use ($real) {
        $stored = $real->put($path, $contents, $options);
        ModelTrainingWorker::query()->whereKey($this->worker->id)->update(['revoked_at' => now()]);

        return $stored;
    });
    Storage::shouldReceive('disk')->with('remote-test-objects')->andReturn($disk);
    ($this->putArtifact)($task, 'preprocessor.json', '{}')->assertUnauthorized();
    expect(ModelTrainingUpload::query()->count())->toBe(0)
        ->and(ModelTrainingAttempt::query()->sole()->status)->toBe('running');
});

it('refuses MLB upload lease changes during object staging without a pointer', function (string $lease) {
    $cycle = ($this->prepare)();
    $task = ($this->claim)($cycle)->assertOk()->json();
    $real = Storage::disk('remote-test-objects');
    $disk = Mockery::mock(FilesystemAdapter::class);
    $disk->shouldReceive('put')->once()->andReturnUsing(function ($path, $contents, $options) use ($real, $lease, $task) {
        $stored = $real->put($path, $contents, $options);
        if ($lease === 'attempt') {
            ModelTrainingAttempt::query()->whereKey($task['attempt_id'])->update(['lease_expires_at' => now()->subSecond()]);
        } else {
            ModelTrainingTransferSlot::query()->whereKey($this->worker->id)->update(['expires_at' => now()->subSecond()]);
        }

        return $stored;
    });
    Storage::shouldReceive('disk')->with('remote-test-objects')->andReturn($disk);
    ($this->putArtifact)($task, 'preprocessor.json', '{}')->assertConflict();
    expect(ModelTrainingUpload::query()->count())->toBe(0)
        ->and(ModelTrainingAttempt::query()->sole()->status)->toBe('running');
})->with(['attempt', 'transfer']);

it('refuses excess MLB transfer reservation inventory before consuming the request stream', function () {
    $cycle = ($this->prepare)();
    $task = ($this->claim)($cycle)->assertOk()->json();
    $workers = $slots = [];
    for ($i = 0; $i < 1000; $i++) {
        $id = (string) Str::uuid();
        $workers[] = ['id' => $id, 'name' => 'synthetic inventory', 'token_hash' => hash('sha256', $id),
            'sports' => '["mlb"]', 'abilities' => '[]', 'expires_at' => now()->addDay()];
        $slots[] = ['worker_id' => $id, 'attempt_id' => $task['attempt_id'], 'owner_token' => (string) Str::uuid(),
            'reserved_bytes' => 0, 'expires_at' => now()->subSecond()];
    }
    ModelTrainingWorker::query()->insert($workers);
    ModelTrainingTransferSlot::query()->insert($slots);
    $stream = fopen('php://temp', 'w+');
    fwrite($stream, 'x');
    rewind($stream);
    try {
        expect(fn () => app(RemoteTrainingService::class)->upload($this->worker, $cycle->id, $task['attempt_id'],
            $task['owner_token'], 'preprocessor.json', hash('sha256', 'x'), $stream, 1))
            ->toThrow(HttpException::class, 'reservation inventory exceeds');
        expect(ftell($stream))->toBe(0)->and(ModelTrainingUpload::query()->count())->toBe(0)
            ->and(ModelTrainingTransferSlot::query()->count())->toBe(1000);
    } finally {
        fclose($stream);
    }
});

// Completion-only instrumentation: no learner, provider, production or remote host runs.
$prepareNflCompletionControl = static function ($test): array {
    $cycle = ($test->prepare)('nfl');
    $task = ($test->claim)($cycle)->assertOk()->json();
    $files = remoteFiles($task, File::get(config('nfl_ml.weekly_training.schema_path')));
    foreach ($files as $path => $content) {
        ($test->putArtifact)($task, $path, $content)->assertOk();
    }
    $headers = [...$test->headers, 'X-Training-Owner' => $task['owner_token'], 'X-Result-SHA256' => remoteResultHash($files)];

    return [$cycle, $task, $files, $headers];
};

$traceNflCompletionStorage = static function (?Closure $hook = null): object {
    $trace = (object) ['levels' => [], 'operations' => [], 'hook' => $hook];
    $storage = new class($trace) extends MlArtifactStorage
    {
        public function __construct(private readonly object $trace) {}

        private function observe(string $operation): void
        {
            $this->trace->levels[] = DB::connection()->transactionLevel();
            $this->trace->operations[] = $operation;
            $tracePath = getenv('OPS_NFL_COMPLETION_IO_TRACE');
            if (is_string($tracePath) && $tracePath !== '') {
                $test = TestSuite::getInstance()->test;
                if (! $test instanceof TestCase) {
                    throw new RuntimeException('Synthetic trace requires the actual current PHPUnit test instance.');
                }
                $record = ['runtime_test_class' => get_class($test), 'runtime_test_method' => $test->nameWithDataSet(),
                    'operation' => $operation, 'transaction_level' => DB::connection()->transactionLevel(),
                    'nice_observed' => function_exists('pcntl_getpriority') ? pcntl_getpriority() : null,
                    'memory_limit' => ini_get('memory_limit')];
                $line = json_encode($record, JSON_THROW_ON_ERROR)."\n";
                if (file_put_contents($tracePath, $line, FILE_APPEND | LOCK_EX) !== strlen($line)) {
                    throw new RuntimeException('Unable to persist owned synthetic I O trace.');
                }
            }
            if ($this->trace->hook !== null) {
                ($this->trace->hook)($operation);
            }
        }

        public function materialize(string $disk, string $objectKey, string $sha256, ?string $contentType = null, ?int $expectedBytes = null): string
        {
            $this->observe('materialize');

            return parent::materialize($disk, $objectKey, $sha256, $contentType, $expectedBytes);
        }

        public function storeArtifact(ModelRun $trainingRun, string $artifactId, string $sourcePath, ?string $contentType = null, ?int $expectedBytes = null, ?string $expectedSha256 = null): MlStoredObject
        {
            $this->observe('storeArtifact');

            return parent::storeArtifact($trainingRun, $artifactId, $sourcePath, $contentType, $expectedBytes, $expectedSha256);
        }

        public function storeDataset(ModelRun $trainingRun, string $artifactId, string $sourcePath, ?string $contentType = null, ?int $expectedBytes = null, ?string $expectedSha256 = null): MlStoredObject
        {
            $this->observe('storeDataset');

            return parent::storeDataset($trainingRun, $artifactId, $sourcePath, $contentType, $expectedBytes, $expectedSha256);
        }

        public function storeReport(ModelRun $trainingRun, string $artifactId, string $sourcePath, ?string $contentType = null, ?int $expectedBytes = null, ?string $expectedSha256 = null): MlStoredObject
        {
            $this->observe('storeReport');

            return parent::storeReport($trainingRun, $artifactId, $sourcePath, $contentType, $expectedBytes, $expectedSha256);
        }
    };
    app()->instance(MlArtifactStorage::class, $storage);

    return $trace;
};

it('stages NFL completion object reads and writes outside SQL before publishing its receipt', function () use ($prepareNflCompletionControl, $traceNflCompletionStorage) {
    [$cycle, $task, $files, $headers] = $prepareNflCompletionControl($this);
    $trace = $traceNflCompletionStorage();
    $this->postJson(remoteAttemptUrl($task).'/complete', [], $headers)->assertOk();
    expect($trace->operations)->toContain('materialize', 'storeArtifact', 'storeDataset', 'storeReport')
        ->and(array_unique($trace->levels))->toBe([0])
        ->and(ModelTrainingAttempt::query()->findOrFail($task['attempt_id'])->status)->toBe('succeeded')
        ->and(ModelArtifact::query()->count())->toBe(1);
})->group('nfl-completion-staging-control');

it('rechecks the NFL completion credential after materialization before any artifact pointer commits', function () use ($prepareNflCompletionControl, $traceNflCompletionStorage) {
    [$cycle, $task, $files, $headers] = $prepareNflCompletionControl($this);
    $changed = false;
    $trace = $traceNflCompletionStorage(function (string $operation) use (&$changed): void {
        if (! $changed && $operation === 'materialize') {
            $changed = true;
            ModelTrainingWorker::query()->whereKey($this->worker->id)->update(['revoked_at' => now()]);
        }
    });
    $this->postJson(remoteAttemptUrl($task).'/complete', [], $headers)->assertUnauthorized();
    expect($changed)->toBeTrue()->and($trace->levels)->not->toBeEmpty()
        ->and(ModelArtifact::query()->count())->toBe(0)
        ->and(ModelTrainingAttempt::query()->findOrFail($task['attempt_id'])->status)->toBe('running');
})->group('nfl-completion-staging-control');

it('retains no SQL completion pointer when NFL artifact staging outlives its attempt lease', function () use ($prepareNflCompletionControl, $traceNflCompletionStorage) {
    [$cycle, $task, $files, $headers] = $prepareNflCompletionControl($this);
    $expired = false;
    $traceNflCompletionStorage(function (string $operation) use (&$expired): void {
        if (! $expired && $operation === 'storeArtifact') {
            $expired = true;
            $this->travelTo(ModelTrainingAttempt::query()->findOrFail($task['attempt_id'])->lease_expires_at);
        }
    });
    $refusal = $this->postJson(remoteAttemptUrl($task).'/complete', [], $headers);
    expect($refusal->getStatusCode())->toBeIn([409, 500]); // Existing late runtime refusal or earlier owner/lease admission; never a success.
    expect($expired)->toBeTrue()->and(ModelArtifact::query()->count())->toBe(0)
        ->and(ModelTrainingAttempt::query()->findOrFail($task['attempt_id'])->status)->toBe('running')
        ->and(ModelRun::query()->findOrFail($cycle->id)->status)->not->toBe('completed');
})->group('nfl-completion-staging-control');

it('replays an identical completed NFL receipt without repeating artifact I O', function () use ($prepareNflCompletionControl, $traceNflCompletionStorage) {
    [$cycle, $task, $files, $headers] = $prepareNflCompletionControl($this);
    $trace = $traceNflCompletionStorage();
    $receipt = $this->postJson(remoteAttemptUrl($task).'/complete', [], $headers)->assertOk()->json();
    $operations = $trace->operations;
    $this->postJson(remoteAttemptUrl($task).'/complete', [], $headers)->assertOk()->assertExactJson($receipt);
    expect($trace->operations)->toBe($operations)
        ->and(ModelArtifact::query()->count())->toBe(1)
        ->and(ModelTrainingAttempt::query()->findOrFail($task['attempt_id'])->status)->toBe('succeeded');
})->group('nfl-completion-staging-control');

it('stages the ordinary local NFL weekly registration outside SQL without invoking its learner', function () use ($traceNflCompletionStorage) {
    $executor = Mockery::mock(LocalTrainingExecutor::class);
    $executor->shouldReceive('execute')->once()->andReturnUsing(function (string $sport, string $runId, string $dataset, string $datasetHash, string $output, array $specification): string {
        expect($sport)->toBe('nfl')->and(hash_file('sha256', $dataset))->toBe($datasetHash);
        $task = ['sport' => 'nfl', 'run_id' => $runId, 'dataset' => ['sha256' => $datasetHash],
            'source_hash' => app(RemoteTrainingPreparation::class)->sourceHash('nfl', $specification['package_directory'])];
        $directory = $output.'/'.$runId;
        foreach (remoteFiles($task, File::get($specification['schema_path'])) as $path => $content) {
            File::ensureDirectoryExists(dirname($directory.'/'.$path), 0700, true);
            File::put($directory.'/'.$path, $content);
        }

        return $directory;
    });
    app()->instance(LocalTrainingExecutor::class, $executor);
    $trace = $traceNflCompletionStorage();
    $result = app(WeeklyChallengerTrainingService::class)->run('nfl', true, false, true);
    expect($result['status'])->toBe('completed')
        ->and($trace->operations)->toContain('storeArtifact', 'storeDataset', 'storeReport')
        ->and(array_unique($trace->levels))->toBe([0])
        ->and(ModelArtifact::query()->count())->toBe(1);
})->group('nfl-completion-staging-control');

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

it('refuses NFL completion when its final SQL acknowledgement consumes the original running lease', function () use ($prepareNflCompletionControl, $captureNflFinalFenceState) {
    [$cycle, $task, $files, $headers] = $prepareNflCompletionControl($this);
    $lease = ModelTrainingAttempt::query()->findOrFail($task['attempt_id'])->lease_expires_at->toImmutable();
    $acknowledged = false;
    $dispatcher = ModelTrainingAttempt::getEventDispatcher();
    ModelTrainingAttempt::setEventDispatcher(clone $dispatcher);
    ModelTrainingAttempt::updated(function (ModelTrainingAttempt $attempt) use ($task, $lease, &$acknowledged): void {
        if ((int) $attempt->id === (int) $task['attempt_id'] && $attempt->status === 'succeeded') {
            $acknowledged = true;
            $this->travelTo($lease);
        }
    });
    try {
        $response = $this->postJson(remoteAttemptUrl($task).'/complete', [], $headers);
        $captureNflFinalFenceState('final-running-lease', ['HTTP_status' => $response->getStatusCode(), 'returned_JSON' => $response->json()], $acknowledged);
        expect($response->getStatusCode())->toBeIn([409, 500]);
        expect($acknowledged)->toBeTrue()
            ->and(ModelArtifact::query()->count())->toBe(0)
            ->and(ModelTrainingAttempt::query()->findOrFail($task['attempt_id'])->status)->toBe('running')
            ->and(ModelRun::query()->findOrFail($cycle->id)->status)->not->toBe('completed');
    } finally {
        ModelTrainingAttempt::setEventDispatcher($dispatcher);
    }
})->group('nfl-completion-final-fence-control');

it('refuses oversized NFL cycle JSON at the actual post acknowledgement SQL refresh before hydration', function () use ($prepareNflCompletionControl, $captureNflFinalFenceState) {
    [$cycle, $task, $files, $headers] = $prepareNflCompletionControl($this);
    $priorMetadata = ModelRun::query()->findOrFail($cycle->id)->getRawOriginal('metadata');
    $injected = false;
    $reads = [];
    $connection = DB::connection();
    $sqlDispatcher = $connection->getEventDispatcher();
    $connection->setEventDispatcher(clone $sqlDispatcher);
    $modelDispatcher = ModelTrainingAttempt::getEventDispatcher();
    ModelTrainingAttempt::setEventDispatcher(clone $modelDispatcher);
    $table = $connection->getQueryGrammar()->wrapTable('model_runs');
    $connection->listen(function (QueryExecuted $event) use (&$injected, &$reads, $table): void {
        if ($injected && preg_match('/^\s*select\b/i', $event->sql) === 1 && str_contains($event->sql, $table)) {
            if (count($reads) >= 8 || strlen($event->sql) > 16384) {
                throw new RuntimeException('Synthetic scalar SQL evidence exceeded its bound.');
            }
            $reads[] = ['sql' => $event->sql, 'bindings' => $event->bindings];
        }
    });
    ModelTrainingAttempt::updated(function (ModelTrainingAttempt $attempt) use ($cycle, $task, &$injected): void {
        if ((int) $attempt->id === (int) $task['attempt_id'] && $attempt->status === 'succeeded') {
            $raw = json_encode(['synthetic_oversized' => str_repeat('x', 2097152)], JSON_THROW_ON_ERROR);
            $injected = DB::table('model_runs')->where('id', $cycle->id)->update(['metadata' => $raw]) === 1;
        }
    });
    try {
        $response = $this->postJson(remoteAttemptUrl($task).'/complete', [], $headers);
        $captureNflFinalFenceState('post-acknowledgement-oversized-cycle',
            ['HTTP_status' => $response->getStatusCode(), 'returned_JSON' => $response->json(),
                'actual_post_injection_model_run_selects' => $reads], $injected);
        expect($response->getStatusCode())->toBeIn([409, 500]);
        expect($injected)->toBeTrue()->and($reads)->not->toBeEmpty()
            ->and(ModelArtifact::query()->count())->toBe(0)
            ->and(ModelTrainingAttempt::query()->findOrFail($task['attempt_id'])->status)->toBe('running')
            ->and(hash('sha256', (string) ModelRun::query()->findOrFail($cycle->id)->getRawOriginal('metadata')))
            ->toBe(hash('sha256', (string) $priorMetadata));
    } finally {
        ModelTrainingAttempt::setEventDispatcher($modelDispatcher);
        $connection->setEventDispatcher($sqlDispatcher);
    }
})->group('nfl-completion-final-fence-control');

it('refuses NFL completion when a late cycle acknowledgement rewrites its artifact pointer', function () use ($prepareNflCompletionControl, $captureNflFinalFenceState) {
    [$cycle, $task, $files, $headers] = $prepareNflCompletionControl($this);
    $priorMetadata = ModelRun::query()->findOrFail($cycle->id)->getRawOriginal('metadata');
    $rewritten = false;
    $dispatcher = ModelRun::getEventDispatcher();
    ModelRun::setEventDispatcher(clone $dispatcher);
    ModelRun::updated(function (ModelRun $run) use ($cycle, &$rewritten): void {
        if ($run->id === $cycle->id && $run->status === 'completed') {
            $metadata = (array) $run->metadata;
            $metadata['artifact_id'] = 'ffffffff-ffff-4fff-bfff-ffffffffffff';
            $rewritten = DB::table('model_runs')->where('id', $cycle->id)
                ->update(['metadata' => json_encode($metadata, JSON_THROW_ON_ERROR)]) === 1;
        }
    });
    try {
        $response = $this->postJson(remoteAttemptUrl($task).'/complete', [], $headers);
        $captureNflFinalFenceState('late-cycle-artifact-pointer',
            ['HTTP_status' => $response->getStatusCode(), 'returned_JSON' => $response->json()], $rewritten);
        expect($response->getStatusCode())->toBeIn([409, 500]);
        expect($rewritten)->toBeTrue()
            ->and(ModelArtifact::query()->count())->toBe(0)
            ->and(ModelTrainingAttempt::query()->findOrFail($task['attempt_id'])->status)->toBe('running')
            ->and(hash('sha256', (string) ModelRun::query()->findOrFail($cycle->id)->getRawOriginal('metadata')))
            ->toBe(hash('sha256', (string) $priorMetadata));
    } finally {
        ModelRun::setEventDispatcher($dispatcher);
    }
})->group('nfl-completion-final-fence-control');

it('stages uploads outside SQL and returns exact retries without another object put', function (string $sport) use ($captureNflFinalFenceState) {
    $cycle = ($this->prepare)($sport);
    $task = ($this->claim)($cycle)->assertOk()->json();
    $real = Storage::disk('remote-test-objects');
    $disk = Mockery::mock(FilesystemAdapter::class);
    $puts = [];
    $disk->shouldReceive('put')->andReturnUsing(function ($key, $contents, $options) use ($real, &$puts) {
        $puts[] = ['key' => $key, 'transaction_level' => DB::connection()->transactionLevel()];

        return $real->put($key, $contents, $options);
    });
    Storage::shouldReceive('disk')->with('remote-test-objects')->andReturn($disk);
    $first = ($this->putArtifact)($task, 'preprocessor.json', '{}');
    $rowBefore = ModelTrainingUpload::query()->sole()->getAttributes();
    $second = ($this->putArtifact)($task, 'preprocessor.json', '{}');
    $conflict = ($this->putArtifact)($task, 'preprocessor.json', '{"changed":true}');
    $captureNflFinalFenceState('upload-idempotency-'.$sport, [
        'HTTP_statuses' => [$first->getStatusCode(), $second->getStatusCode(), $conflict->getStatusCode()],
        'actual_puts' => $puts, 'upload_before' => $rowBefore,
        'uploads_after' => ModelTrainingUpload::query()->get()->map(fn ($row) => $row->getRawOriginal())->all(),
    ], count($puts) > 0);
    $first->assertOk();
    $second->assertOk()->assertExactJson($first->json());
    $conflict->assertConflict();
    expect($puts)->toHaveCount(1)->and($puts[0]['transaction_level'])->toBe(0)
        ->and(ModelTrainingUpload::query()->sole()->getAttributes())->toBe($rowBefore)
        ->and($real->get($rowBefore['object_key']))->toBe('{}');
})->with(['nfl', 'mlb'])->group('nfl-upload-staging-control');

it('refuses an NFL upload whose owner fence changes during the real object put', function (string $mutation) use ($captureNflFinalFenceState) {
    $cycle = ($this->prepare)('nfl');
    $task = ($this->claim)($cycle)->assertOk()->json();
    $real = Storage::disk('remote-test-objects');
    $disk = Mockery::mock(FilesystemAdapter::class);
    $hit = false;
    $key = null;
    $level = null;
    $disk->shouldReceive('put')->once()->andReturnUsing(function ($objectKey, $contents, $options) use ($real, $mutation, $task, &$hit, &$key, &$level) {
        $level = DB::connection()->transactionLevel();
        $stored = $real->put($objectKey, $contents, $options);
        $key = $objectKey;
        if ($mutation === 'credential') {
            ModelTrainingWorker::query()->whereKey($this->worker->id)->update(['revoked_at' => now()]);
        } elseif ($mutation === 'attempt') {
            ModelTrainingAttempt::query()->whereKey($task['attempt_id'])->update(['lease_expires_at' => now()->subSecond()]);
        } else {
            ModelTrainingTransferSlot::query()->whereKey($this->worker->id)->update(['expires_at' => now()->subSecond()]);
        }
        $hit = true;

        return $stored;
    });
    Storage::shouldReceive('disk')->with('remote-test-objects')->andReturn($disk);
    $response = ($this->putArtifact)($task, 'preprocessor.json', '{}');
    $captureNflFinalFenceState('upload-staging-'.$mutation, [
        'HTTP_status' => $response->getStatusCode(), 'put_transaction_level' => $level,
        'staged_object_exists' => $key !== null && $real->exists($key),
        'uploads_after' => ModelTrainingUpload::query()->get()->map(fn ($row) => $row->getRawOriginal())->all(),
    ], $hit);
    expect($response->getStatusCode())->toBe($mutation === 'credential' ? 401 : 409);
    expect($hit)->toBeTrue()->and($level)->toBe(0)->and(ModelTrainingUpload::query()->count())->toBe(0)
        ->and($key)->not->toBeNull()->and($real->get($key))->toBe('{}');
})->with(['credential', 'attempt', 'slot'])->group('nfl-upload-staging-control');

it('refuses an NFL upload whose pointer save is cancelled or rewritten', function (string $mutation) use ($captureNflFinalFenceState) {
    $cycle = ($this->prepare)('nfl');
    $task = ($this->claim)($cycle)->assertOk()->json();
    $hit = false;
    $dispatcher = ModelTrainingUpload::getEventDispatcher();
    ModelTrainingUpload::setEventDispatcher(clone $dispatcher);
    if ($mutation === 'cancel') {
        ModelTrainingUpload::creating(function () use (&$hit): bool {
            $hit = true;

            return false;
        });
    } else {
        ModelTrainingUpload::created(function (ModelTrainingUpload $upload) use (&$hit): void {
            $hit = DB::table('model_training_uploads')->where('id', $upload->id)
                ->update(['object_key' => 'synthetic-unowned-pointer']) === 1;
        });
    }
    try {
        $response = ($this->putArtifact)($task, 'preprocessor.json', '{}');
        $captureNflFinalFenceState('upload-pointer-'.$mutation, [
            'HTTP_status' => $response->getStatusCode(),
            'uploads_after' => ModelTrainingUpload::query()->get()->map(fn ($row) => $row->getRawOriginal())->all(),
        ], $hit);
        $response->assertConflict();
        expect($hit)->toBeTrue()->and(ModelTrainingUpload::query()->count())->toBe(0)
            ->and(Storage::disk('remote-test-objects')->exists('synthetic-unowned-pointer'))->toBeFalse();
    } finally {
        ModelTrainingUpload::setEventDispatcher($dispatcher);
    }
})->with(['cancel', 'rewrite'])->group('nfl-upload-staging-control');

it('registers an offline eligible remote model without selecting or promoting it', function (string $sport) {
    $evaluator = Mockery::mock(ModelPromotionEvaluator::class);
    $evaluator->shouldReceive('evaluateReport')->andReturn([
        'eligible' => true, 'eligible_markets' => [], 'available_markets' => [], 'markets' => [],
        'checks' => [], 'window_count' => 3, 'delta_convention' => [], 'promotion_summary' => [], 'criteria' => [],
    ]);
    app()->instance(ModelPromotionEvaluator::class, $evaluator);
    $cycle = ($this->prepare)($sport);
    $task = ($this->claim)($cycle)->assertOk()->json();
    $files = remoteFiles($task, File::get(config($sport.'_ml.weekly_training.schema_path')));
    foreach ($files as $path => $content) {
        ($this->putArtifact)($task, $path, $content)->assertOk();
    }
    $receipt = $this->postJson(remoteAttemptUrl($task).'/complete', [], [...$this->headers,
        'X-Training-Owner' => $task['owner_token'], 'X-Result-SHA256' => remoteResultHash($files),
    ])->assertOk()->json();
    $artifact = ModelArtifact::query()->findOrFail($receipt['artifact_id']);
    expect($artifact->status)->toBe('promotion_eligible')
        ->and(data_get($artifact->metrics, 'shadow_selection.active', false))->toBeFalse()
        ->and($artifact->promoted_at)->toBeNull()
        ->and($receipt['shadow_artifact_id'])->toBeNull();
})->with(['mlb', 'nfl']);
