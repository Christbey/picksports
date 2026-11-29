<?php

use App\Models\ModelArtifact;
use App\Models\NFL\DepthChartSnapshot;
use App\Models\NFL\Game;
use App\Models\NFL\Prediction;
use App\Models\NFL\Team;
use App\Services\Predictions\ModelRunRecorder;
use App\Services\Predictions\PredictionFeatureSnapshotRecorder;
use App\Services\Predictions\PredictionPersistenceChecks;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\StandaloneEloTestCase;

uses(StandaloneEloTestCase::class);

it('keeps the complete two-artifact snapshot depth and shadow cohort within its unchanged context budgets', function (bool $inherited) {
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
    $other = $artifact->replicate();
    $other->id = (string) Str::uuid();
    $other->artifact_hash = hash('sha256', 'second-capacity-artifact');
    $other->save();
    $context = $metadata['shadow_inference'];
    $metadata['shadow_inference'] = ['cohort' => [$context, [...$context, 'artifact_id' => $other->id]]];
    $depth = $connection->transactionLevel();
    $checks = new PredictionPersistenceChecks($connection, $pdo);
    try {
        $result = app(PredictionFeatureSnapshotRecorder::class)->record($prediction, $game, 'nfl', ['model_metadata' => $metadata], checks: $checks);
        $counts = [];
        $measure = function (PredictionPersistenceChecks $node) use (&$measure, &$counts) {
            $records = (new ReflectionProperty(PredictionPersistenceChecks::class, 'records'))->getValue($node);
            $metadata = (new ReflectionProperty(PredictionPersistenceChecks::class, 'metadata'))->getValue($node);
            $counts[] = count($records) + count($metadata);
            foreach ((new ReflectionProperty(PredictionPersistenceChecks::class, 'contexts'))->getValue($node) as $child) {
                $measure($child);
            }
        };
        $measure($checks);
        $budget = (new ReflectionProperty(PredictionPersistenceChecks::class, 'budget'))->getValue($checks);
        $bindings = [];
        foreach (DB::table('shadow_model_outputs')->orderBy('id')->get() as $output) {
            $run = DB::table('model_runs')->where('id', $output->inference_run_id)->sole();
            $storedArtifact = DB::table('model_artifacts')->where('id', $output->model_artifact_id)->sole();
            $bindings[] = ['artifact' => $output->model_artifact_id, 'hash' => $storedArtifact->artifact_hash,
                'run' => $run->id, 'parameters' => json_decode($run->parameters, true, flags: JSON_THROW_ON_ERROR)];
        }
        $links = DB::table('nfl_game_depth_chart_links')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        if ($trace = getenv('PICKSPORTS_SERVICE_BOUNDARY_TRACE')) {
            file_put_contents($trace, json_encode(['fault' => 'full-two-artifact-capacity', 'inherited' => $inherited,
                'snapshot_id' => $result->id, 'frames_by_context' => $counts, 'shared_budget' => (array) $budget,
                'bindings' => $bindings, 'links' => $links, 'depth_before' => $depth, 'depth_after' => $connection->transactionLevel(),
                'same_pdo' => $connection->getPdo() === $pdo, 'pdo_active' => $pdo->inTransaction()], JSON_THROW_ON_ERROR)."\n", FILE_APPEND | LOCK_EX);
        }
        expect($result->exists)->toBeTrue()->and($links)->toHaveCount(1)->and($bindings)->toHaveCount(6)
            ->and(PredictionPersistenceChecks::LIMITS['frames'])->toBe(8)->and(count($counts))->toBe(5)
            ->and($budget->contexts)->toBe(5)->and(array_count_values($counts)[6] ?? 0)->toBe(2);
        foreach ($counts as $count) {
            expect($count)->toBeLessThanOrEqual(8);
        }
        expect($budget->bytes)->toBeLessThanOrEqual(PredictionPersistenceChecks::LIMITS['cohort_bytes']);
        foreach ($bindings as $binding) {
            expect($binding['parameters']['model_artifact_id'] ?? null)->toBe($binding['artifact'])
                ->and($binding['parameters']['artifact_hash'] ?? null)->toBe($binding['hash']);
        }
        expect(array_unique(array_column($bindings, 'run')))->toHaveCount(2)
            ->and($connection->transactionLevel())->toBe($depth)->and($connection->getPdo())->toBe($pdo)->and($pdo->inTransaction())->toBe($inherited);
    } finally {
        if ($connection->getPdo() === $pdo && $connection->transactionLevel() > $depth) {
            $connection->rollBack($depth);
        }
        if ($inherited && $connection->getPdo() === $pdo && $connection->transactionLevel() === $depth) {
            $connection->rollBack(0);
        }
    }
})->with([false, true]);
