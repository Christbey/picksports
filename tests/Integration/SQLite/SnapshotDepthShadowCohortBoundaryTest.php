<?php

use App\Models\ModelArtifact;
use App\Models\NFL\DepthChartSnapshot;
use App\Models\NFL\Game;
use App\Models\NFL\Prediction;
use App\Models\NFL\Team;
use App\Models\ShadowModelOutput;
use App\Services\Predictions\ModelRunRecorder;
use App\Services\Predictions\PredictionFeatureSnapshotRecorder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\StandaloneEloTestCase;

uses(StandaloneEloTestCase::class);

it('keeps earlier depth links owned by the parent snapshot cohort after later shadow callbacks', function (bool $corrupt, bool $inherited) {
    $this->travelTo('2026-10-01T17:00:00Z');
    $game = Game::factory()->create(['home_team_id' => Team::factory()->create()->id, 'away_team_id' => Team::factory()->create()->id,
        'season' => 2026, 'season_type' => 2, 'game_date' => '2026-10-04', 'game_time' => '00:00:00', 'status' => 'STATUS_SCHEDULED',
        'nflverse_game_id' => '2026_04_BUF_KC', 'odds_data' => ['event_id' => 'nflverse:2026_04_BUF_KC', 'commence_time' => '2026-10-04T00:00:00Z',
            'market_context' => ['source' => 'nflverse_schedules', 'normalization_version' => 'nflverse_schedule_v2']]]);
    $snapshot = DepthChartSnapshot::create(['snapshot_uuid' => (string) Str::uuid(), 'team_id' => $game->home_team_id,
        'espn_team_id' => $game->homeTeam->espn_id, 'season' => 2026, 'provider' => 'espn', 'observed_at' => now()->subHour(),
        'payload_hash' => hash('sha256', 'synthetic-depth'), 'entry_count' => 0]);
    $payload = ['side' => 'home', 'game_id' => $game->id, 'team_id' => $game->home_team_id, 'snapshot_id' => $snapshot->id,
        'snapshot_uuid' => $snapshot->snapshot_uuid, 'as_of' => now()->toIso8601String()];
    $training = app(ModelRunRecorder::class)->create(sport: 'nfl', runType: 'training', modelVersion: 'synthetic-shadow-v1',
        featureVersion: 'synthetic-features-v1', blendVersion: 'tabular-v1', status: 'completed', completedAt: now()->subDay());
    $id = (string) Str::uuid();
    $artifact = ModelArtifact::create(['id' => $id, 'training_run_id' => $training->id, 'sport' => 'nfl', 'market_type' => 'multi_market',
        'model_type' => 'nfl_tabular_bundle', 'model_version' => 'synthetic-shadow-v1', 'feature_version' => 'synthetic-features-v1',
        'dataset_hash' => hash('sha256', 'synthetic-dataset'), 'artifact_path' => storage_path('app/synthetic-not-loaded.zip'),
        'artifact_hash' => hash('sha256', 'synthetic-not-loaded'), 'status' => 'challenger']);
    $prediction = Prediction::factory()->create(['game_id' => $game->id]);
    $metadata = ['depth_chart_game_link' => $payload, 'shadow_inference' => [
        'artifact_id' => $artifact->id,
        'baseline_outputs' => ['win_probability' => 0.6, 'predicted_spread' => -3.0, 'predicted_total' => 42.0],
        'challenger_outputs' => ['win_probability' => 0.7, 'predicted_spread' => -2.0, 'predicted_total' => 43.0],
        'market_promotion' => ['win_probability' => false, 'spread' => false, 'total' => false],
    ]];
    $connection = DB::connection();
    $pdo = $connection->getPdo();
    if ($inherited) {
        $connection->beginTransaction();
    }
    $depth = $connection->transactionLevel();
    $rows = function () {
        $out = [];
        foreach (['model_runs', 'prediction_feature_snapshots', 'snapshot_metadata_payloads', 'nfl_game_depth_chart_links', 'shadow_model_outputs'] as $table) {
            $out[$table] = DB::table($table)->orderBy($table === 'snapshot_metadata_payloads' ? 'sha256' : 'id')->get()->map(fn ($row) => (array) $row)->all();
        }

        return $out;
    };
    $before = $rows();
    $original = Model::getEventDispatcher();
    $owned = clone $original;
    $hits = 0;
    $changed = null;
    $owned->listen('eloquent.created: '.ShadowModelOutput::class, function (ShadowModelOutput $row) use ($corrupt, $game, &$hits, &$changed) {
        if ($row->market_type !== 'total') {
            return null;
        }
        $hits++;
        if ($corrupt) {
            $changed = DB::table('nfl_game_depth_chart_links')->where('game_id', $game->id)->update(['identity_status' => 'confirmed_starter']);
        }

        return null;
    });
    Model::setEventDispatcher($owned);
    $normal = false;
    $refusal = null;
    try {
        try {
            app(PredictionFeatureSnapshotRecorder::class)->record($prediction, $game, 'nfl', ['model_metadata' => $metadata]);
            $normal = true;
        } catch (QueryException $error) {
            throw $error;
        } catch (RuntimeException $error) {
            if (! str_contains($error->getMessage(), 'persistence')) {
                throw $error;
            }
            $refusal = $error::class;
        }
        $after = $rows();
        if ($trace = getenv('PICKSPORTS_SERVICE_BOUNDARY_TRACE')) {
            file_put_contents($trace, json_encode(['fault' => 'parent-shadow-depth', 'corrupt' => $corrupt, 'inherited' => $inherited,
                'hits' => $hits, 'changed_rows' => $changed, 'normal_return' => $normal, 'refusal' => $refusal,
                'before' => $before, 'after' => $after, 'depth_before' => $depth, 'depth_after' => $connection->transactionLevel(),
                'same_pdo' => $connection->getPdo() === $pdo, 'pdo_active' => $pdo->inTransaction()], JSON_THROW_ON_ERROR)."\n", FILE_APPEND | LOCK_EX);
        }
        expect($hits)->toBe(1);
        if ($corrupt) {
            expect($changed)->toBe(1)->and($normal)->toBeFalse()->and($after)->toBe($before);
        } else {
            expect($normal)->toBeTrue()->and($after['prediction_feature_snapshots'])->toHaveCount(1)
                ->and($after['nfl_game_depth_chart_links'])->toHaveCount(1)->and($after['shadow_model_outputs'])->toHaveCount(3)
                ->and($after['nfl_game_depth_chart_links'][0]['identity_status'])->toBe('projected_not_confirmed_starter');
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
})->with([[true, false], [true, true], [false, false], [false, true]]);
