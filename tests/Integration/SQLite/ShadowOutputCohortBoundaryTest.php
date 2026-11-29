<?php

use App\Models\ModelArtifact;
use App\Models\PredictionFeatureSnapshot;
use App\Models\ShadowModelOutput;
use App\Services\ML\ShadowModelOutputRecorder;
use App\Services\Predictions\ModelRunRecorder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\StandaloneEloTestCase;

uses(StandaloneEloTestCase::class);

$boundary = function (string $fault, bool $inherited = false) {
    $this->travelTo('2026-10-01T17:00:00Z');
    $training = app(ModelRunRecorder::class)->create(sport: 'nfl', runType: 'training', modelVersion: 'synthetic-shadow-v1',
        featureVersion: 'synthetic-features-v1', blendVersion: 'tabular-v1', status: 'completed', completedAt: now()->subDay());
    $id = (string) Str::uuid();
    $artifact = ModelArtifact::create(['id' => $id, 'training_run_id' => $training->id, 'sport' => 'nfl', 'market_type' => 'multi_market',
        'model_type' => 'nfl_tabular_bundle', 'model_version' => 'synthetic-shadow-v1', 'feature_version' => 'synthetic-features-v1',
        'dataset_hash' => hash('sha256', 'synthetic-dataset'), 'artifact_path' => storage_path('app/synthetic-not-loaded.zip'),
        'artifact_hash' => hash('sha256', 'synthetic-not-loaded'), 'status' => 'challenger']);
    $snapshot = PredictionFeatureSnapshot::create(['sport' => 'nfl', 'prediction_table' => 'nfl_predictions', 'prediction_id' => 7,
        'game_id' => 7, 'snapshot_run_id' => (string) Str::uuid(), 'model_version' => 'synthetic', 'feature_version' => 'synthetic', 'blend_version' => 'synthetic',
        'features' => [], 'outputs' => [], 'market_context' => [], 'model_metadata' => ['shadow_inference' => [
            'artifact_id' => $artifact->id, 'baseline_outputs' => ['win_probability' => 0.6, 'predicted_spread' => -3.0, 'predicted_total' => 42.0],
            'challenger_outputs' => ['win_probability' => 0.7, 'predicted_spread' => -2.0, 'predicted_total' => 43.0],
            'market_promotion' => ['win_probability' => false, 'spread' => false, 'total' => false],
        ]], 'feature_hash' => hash('sha256', 'synthetic'), 'generated_at' => now()]);
    $connection = DB::connection();
    $pdo = $connection->getPdo();
    if ($inherited) {
        $connection->beginTransaction();
    }
    $depth = $connection->transactionLevel();
    $rows = function () {
        $state = [];
        foreach (['model_runs', 'model_artifacts', 'prediction_feature_snapshots', 'shadow_model_outputs'] as $table) {
            $state[$table] = DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        }

        return $state;
    };
    $before = $rows();
    $original = Model::getEventDispatcher();
    $owned = clone $original;
    $hits = 0;
    $faultHits = 0;
    $changed = null;
    $owned->listen('eloquent.created: '.ShadowModelOutput::class, function (ShadowModelOutput $row) use (&$hits, &$faultHits, &$changed, $fault, $snapshot, $connection) {
        $hits++;
        if ($fault === 'later-corruption' && $row->market_type === 'spread') {
            $faultHits++;
            $changed = DB::table('shadow_model_outputs')->where('prediction_feature_snapshot_id', $snapshot->id)
                ->where('market_type', 'win_probability')->update(['challenger_output' => 0.123456]);
        }
        if ($fault === 'leaked-savepoint' && $row->market_type === 'total') {
            $faultHits++;
            $connection->beginTransaction();
        }
    });
    Model::setEventDispatcher($owned);
    $normal = false;
    $refusal = null;
    $result = null;
    try {
        try {
            $result = app(ShadowModelOutputRecorder::class)->record($snapshot);
            $normal = true;
        } catch (QueryException $error) {
            throw $error;
        } catch (RuntimeException $error) {
            if (! str_contains(strtolower($error->getMessage()), 'shadow') && ! str_contains($error->getMessage(), 'persistence')) {
                throw $error;
            }
            $refusal = $error::class;
        }
        $after = $rows();
        $state = ['fault' => $fault, 'inherited' => $inherited, 'created_hits' => $hits, 'fault_hits' => $faultHits, 'changed_rows' => $changed,
            'normal_return' => $normal, 'returned_id' => $result?->getKey(), 'refusal' => $refusal, 'before' => $before, 'after' => $after,
            'depth_before' => $depth, 'depth_after' => $connection->transactionLevel(), 'same_pdo' => $connection->getPdo() === $pdo, 'pdo_active' => $pdo->inTransaction()];
        if ($trace = getenv('PICKSPORTS_SERVICE_BOUNDARY_TRACE')) {
            file_put_contents($trace, json_encode($state, JSON_THROW_ON_ERROR)."\n", FILE_APPEND | LOCK_EX);
        }
        if ($fault === 'positive') {
            expect($hits)->toBe(3)->and($normal)->toBeTrue()->and($result?->exists)->toBeTrue()->and($after['shadow_model_outputs'])->toHaveCount(3);
            expect(ShadowModelOutput::where('market_type', 'win_probability')->sole()->challenger_output)->toBe(0.7);
        } else {
            expect($faultHits)->toBe(1)->and($normal)->toBeFalse()->and($after)->toBe($before);
        }
        expect($connection->transactionLevel())->toBe($depth)->and($connection->getPdo())->toBe($pdo)->and($pdo->inTransaction())->toBe($inherited);
    } finally {
        Model::setEventDispatcher($original);
        if ($connection->getPdo() === $pdo && $connection->transactionLevel() > $depth) {
            $connection->rollBack($depth);
        }
        if ($inherited && $connection->getPdo() === $pdo && $connection->transactionLevel() === $depth) {
            $connection->rollBack(0);
        }
    }
};

it('acknowledges only a complete shadow cohort with its original transaction boundary', $boundary)->with(['later-corruption', 'leaked-savepoint', 'positive']);

it('preserves the inherited caller boundary for shadow outputs', $boundary)->with([['later-corruption', true], ['leaked-savepoint', true], ['positive', true]]);
