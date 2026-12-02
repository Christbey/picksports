<?php

use App\Models\NFL\Game;
use App\Models\NFL\Team;
use App\Models\PredictionFeatureSnapshot;
use App\Services\ML\TrustedSnapshotDataset;
use App\Services\Predictions\ModelRunRecorder;
use App\Services\Predictions\PredictionFeatureSnapshotArchive;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function archivedNflTrainingRows(int $count): array
{
    $run = app(ModelRunRecorder::class)->forPrediction('nfl', 'memory-fixture-v1', 'archive-fixture-v1', 'historical-v1');
    $home = Team::factory()->create();
    $away = Team::factory()->create();
    $ids = [];
    foreach (range(1, $count) as $index) {
        $start = Carbon::parse('2025-09-01T12:00:00Z')->addDays($index);
        $game = Game::factory()->create(['home_team_id' => $home->id, 'away_team_id' => $away->id, 'season' => 2025, 'status' => 'STATUS_FINAL', 'home_score' => 27, 'away_score' => 20]);
        $snapshot = PredictionFeatureSnapshot::query()->create([
            'sport' => 'nfl', 'prediction_table' => 'nfl_predictions', 'prediction_id' => 50000 + $index,
            'game_id' => $game->id, 'model_run_id' => $run->id, 'snapshot_run_id' => (string) Str::uuid(),
            'model_version' => 'memory-fixture-v1', 'feature_version' => 'archive-fixture-v1', 'blend_version' => 'historical-v1',
            'features' => [], 'outputs' => ['predicted_spread' => 3.5, 'predicted_total' => 44.0, 'win_probability' => .6],
            'feature_hash' => hash('sha256', (string) $index), 'generated_at' => $start, 'game_start_at' => $start,
            'features_available_at' => $start, 'pregame_safe' => true, 'availability_status' => 'verified_reconstruction',
            'lineage_metadata' => ['historical_profile' => 'full-historical'],
        ]);
        DB::table('prediction_feature_snapshots')->where('id', $snapshot->id)->update([
            'features' => json_encode([PredictionFeatureSnapshotArchive::MARKER => ['object_key' => 'synthetic-'.$index]], JSON_THROW_ON_ERROR),
        ]);
        $ids[] = $game->id;
    }

    return $ids;
}

it('releases unused archived metadata between training rows while preserving frozen features', function () {
    $ids = archivedNflTrainingRows(24);
    $archive = Mockery::mock(PredictionFeatureSnapshotArchive::class)->makePartial();
    $archive->shouldReceive('read')->times(24)->andReturnUsing(fn (array $manifest) => [
        'features_json' => '{"home_elo":1500,"away_elo":1490}',
        // Each response owns a distinct large metadata document; the exporter needs only its features.
        'model_metadata_json' => '{"padding":"'.str_repeat('x', 1048576).'","key":"'.$manifest['object_key'].'"}',
    ]);
    app()->instance(PredictionFeatureSnapshotArchive::class, $archive);
    memory_reset_peak_usage();
    $before = memory_get_usage();
    $rows = app(TrustedSnapshotDataset::class)->rows('nfl', historicalProfile: 'full-historical', featureVersion: 'archive-fixture-v1');
    $growth = memory_get_peak_usage() - $before;
    expect($rows->pluck('game_id')->all())->toBe($ids)
        ->and($rows->pluck('feature_home_elo')->unique()->all())->toBe([1500])
        ->and($rows->pluck('target_home_margin')->unique()->all())->toBe([7])
        ->and($growth)->toBeLessThan(12 * 1024 * 1024);
});

it('applies the chronological training row limit before downloading archived payloads', function () {
    $ids = archivedNflTrainingRows(8);
    $archive = Mockery::mock(PredictionFeatureSnapshotArchive::class)->makePartial();
    $archive->shouldReceive('read')->times(3)->andReturn([
        'features_json' => '{"home_elo":1500,"away_elo":1490}', 'model_metadata_json' => '{}',
    ]);
    app()->instance(PredictionFeatureSnapshotArchive::class, $archive);
    $rows = app(TrustedSnapshotDataset::class)->rows('nfl', historicalProfile: 'full-historical', limit: 3, featureVersion: 'archive-fixture-v1');
    expect($rows->pluck('game_id')->all())->toBe(array_slice($ids, 0, 3));
});
