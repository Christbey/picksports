<?php

use App\Models\ModelRun;
use App\Models\NFL\Game;
use App\Models\NFL\Prediction;
use App\Models\NFL\Team;
use App\Models\PredictionFeatureSnapshot;
use App\Services\Api\V2\SportPredictionFeatureSnapshotQuery;
use App\Services\ML\TrustedSnapshotDataset;
use App\Services\NFL\NflTrainingTimestampRepair;
use App\Services\Predictions\ModelRunRecorder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

function timestampRepairParent(): array
{
    Http::preventStrayRequests();
    config(['app.timezone' => 'America/Chicago']);
    $game = Game::factory()->create(['home_team_id' => Team::factory(), 'away_team_id' => Team::factory(), 'season' => 2026, 'season_type' => '2', 'status' => 'STATUS_FINAL',
        'game_date' => '2026-09-13', 'game_time' => '17:00:00', 'home_score' => 21, 'away_score' => 14]);
    $prediction = Prediction::factory()->create(['game_id' => $game->id, 'predicted_spread' => 31.5]);
    $run = app(ModelRunRecorder::class)->forPrediction('nfl', 'nfl-full-historical', 'nfl-pregame-ml-v3', 'full-historical');
    $source = PredictionFeatureSnapshot::query()->create(['sport' => 'nfl', 'prediction_table' => 'nfl_predictions',
        'prediction_id' => $prediction->id, 'game_id' => $game->id, 'model_run_id' => $run->id,
        'snapshot_run_id' => (string) Str::uuid(), 'model_version' => $run->model_version,
        'feature_version' => 'nfl-pregame-ml-v3', 'blend_version' => 'full-historical',
        'features' => ['home_elo' => 1512.5, 'away_elo' => 1500, 'tiny' => 1.3139849999999997],
        'outputs' => ['predicted_spread' => 1.5, 'predicted_total' => 44.5, 'win_probability' => 0.55],
        'market_context' => ['market_total' => null], 'model_metadata' => ['qb_form' => ['applied' => false]],
        'feature_hash' => str_repeat('a', 64), 'generated_at' => '2026-12-02 00:49:38',
        'game_start_at' => '2026-09-13 12:00:00', 'features_available_at' => '2026-09-13 17:00:00',
        'pregame_safe' => true, 'availability_status' => 'verified_reconstruction',
        'source_timestamps' => ['as_of_game_date' => '2026-09-13'],
        'lineage_metadata' => ['historical_profile' => 'full-historical', 'point_in_time_verified' => true,
            'run_type' => 'historical_reconstruction', 'verification_method' => 'profile_contract_uses_only_sources_as_of_game_start']]);

    return [$game, $prediction->fresh(), $source->fresh()];
}

it('inspects, appends and replays a timestamp repair without changing source values or public readers', function () {
    [$game, $prediction, $source] = timestampRepairParent();
    $before = $source->getRawOriginal();
    $forecast = $prediction->getRawOriginal();
    $args = ['--season' => '2026', '--snapshot-id' => [(string) $source->id]];
    expect(Artisan::call('nfl:repair-training-snapshot-time', $args))->toBe(0);
    $plan = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
    expect(PredictionFeatureSnapshot::query()->count())->toBe(1);
    $args += ['--apply' => true, '--expected-plan-sha256' => $plan['plan_sha256']];
    expect(Artisan::call('nfl:repair-training-snapshot-time', $args))->toBe(0);
    $lines = array_map(fn ($line) => json_decode($line, true, 512, JSON_THROW_ON_ERROR), array_filter(explode("\n", trim(Artisan::output()))));
    expect($lines[1]['status'])->toBe('created');
    $child = PredictionFeatureSnapshot::query()->findOrFail($lines[1]['snapshot_id']);
    foreach (['features', 'outputs', 'market_context', 'model_metadata', 'feature_hash', 'model_run_id', 'source_timestamps'] as $field) {
        expect($child->getRawOriginal($field))->toBe($source->getRawOriginal($field));
    }
    expect($child->prediction_table)->toBe('nfl_games')
        ->and($child->prediction_id)->toBe($game->id)
        ->and($child->getRawOriginal('features_available_at'))->toBe($child->getRawOriginal('game_start_at'))
        ->and($source->fresh()->getRawOriginal())->toBe($before)
        ->and($prediction->fresh()->getRawOriginal())->toBe($forecast)
        ->and(ModelRun::query()->count())->toBe(1);
    $visible = app(SportPredictionFeatureSnapshotQuery::class)->latestForPredictions(collect([$prediction]));
    expect($visible->get($prediction->id)?->id)->toBe($source->id);
    $rows = app(TrustedSnapshotDataset::class)->rows('nfl', season: 2026, historicalProfile: 'full-historical');
    expect($rows->sole()['snapshot_run_id'])->toBe($child->snapshot_run_id);
    expect(Artisan::call('nfl:repair-training-snapshot-time', $args))->toBe(0)
        ->and(Artisan::output())->toContain('"status":"existing"')
        ->and(PredictionFeatureSnapshot::query()->count())->toBe(2);
});

it('refuses unsupported provenance, profiles, clocks and season scopes', function (string $case) {
    [$game, , $source] = timestampRepairParent();
    $season = 2026;
    match ($case) {
        'qb' => DB::table('prediction_feature_snapshots')->where('id', $source->id)->update(['model_metadata' => json_encode(['qb_form' => ['applied' => true]])]),
        'unverified' => DB::table('prediction_feature_snapshots')->where('id', $source->id)->update(['pregame_safe' => false]),
        'profile' => DB::table('prediction_feature_snapshots')->where('id', $source->id)->update(['lineage_metadata' => json_encode(['historical_profile' => 'configured'])]),
        'offset' => DB::table('prediction_feature_snapshots')->where('id', $source->id)->update(['features_available_at' => '2026-09-13 18:00:00']),
        'clock' => DB::table('nfl_games')->where('id', $game->id)->update(['game_time' => '18:00:00']),
        'season' => $season = 2025,
        'run' => DB::table('model_runs')->where('id', $source->model_run_id)->update(['feature_version' => 'wrong-version']),
        'forecast' => DB::table('prediction_feature_snapshots')->where('id', $source->id)->update(['prediction_id' => $source->prediction_id + 1000]),
    };
    expect(fn () => app(NflTrainingTimestampRepair::class)->inspect($source->id, $season))->toThrow(RuntimeException::class);
    expect(PredictionFeatureSnapshot::query()->count())->toBe(1);
})->with(['qb', 'unverified', 'profile', 'offset', 'clock', 'season', 'run', 'forecast']);

it('requires the reviewed plan and refuses stale plans without appending', function () {
    [, , $source] = timestampRepairParent();
    $repair = app(NflTrainingTimestampRepair::class);
    $plan = $repair->inspect($source->id, 2026);
    $args = ['--season' => '2026', '--snapshot-id' => [(string) $source->id], '--apply' => true];
    expect(Artisan::call('nfl:repair-training-snapshot-time', $args))->toBe(1);
    $plan['source_sha256'] = str_repeat('0', 64);
    expect(fn () => $repair->apply($plan))->toThrow(RuntimeException::class, 'plan changed');
    expect(PredictionFeatureSnapshot::query()->count())->toBe(1);
});

it('rolls back a repair when a callback changes the preserved forecast', function () {
    [, $prediction, $source] = timestampRepairParent();
    $repair = app(NflTrainingTimestampRepair::class);
    $plan = $repair->inspect($source->id, 2026);
    $forecast = $prediction->getRawOriginal();
    $called = false;
    Event::listen('eloquent.created: '.PredictionFeatureSnapshot::class, function () use ($prediction, &$called) {
        $called = true;
        DB::table('nfl_predictions')->where('id', $prediction->id)->update(['predicted_spread' => 99]);
    });
    expect(fn () => $repair->apply($plan))->toThrow(RuntimeException::class, 'stored prepared values changed');
    expect($called)->toBeTrue()
        ->and($prediction->fresh()->getRawOriginal())->toBe($forecast)
        ->and(PredictionFeatureSnapshot::query()->count())->toBe(1);
});

it('refuses a conflicting existing repair rather than acknowledging replay', function () {
    [, , $source] = timestampRepairParent();
    $repair = app(NflTrainingTimestampRepair::class);
    $plan = $repair->inspect($source->id, 2026);
    $receipt = $repair->apply($plan);
    DB::table('prediction_feature_snapshots')->where('id', $receipt['snapshot_id'])->update(['outputs' => '{"predicted_spread":99}']);
    expect(fn () => $repair->apply($plan))->toThrow(RuntimeException::class);
    expect(PredictionFeatureSnapshot::query()->count())->toBe(2);
});

it('refuses empty, excessive, duplicate or malformed repair batches', function (array $ids) {
    expect(Artisan::call('nfl:repair-training-snapshot-time', ['--season' => '2026', '--snapshot-id' => $ids]))->toBe(1);
    expect(PredictionFeatureSnapshot::query()->count())->toBe(0);
})->with([
    'empty' => [[]],
    'excessive' => [array_map(strval(...), range(1, 21))],
    'duplicate' => [['1', '1']],
    'malformed' => [['1 OR 1=1']],
    'overflow' => [['9223372036854775808']],
]);

it('refuses inherited SQL transactions instead of weakening standalone repair admission', function () {
    [, , $source] = timestampRepairParent();
    DB::beginTransaction();
    try {
        expect(fn () => app(NflTrainingTimestampRepair::class)->inspect($source->id, 2026))
            ->toThrow(RuntimeException::class, 'standalone');
        expect(DB::transactionLevel())->toBe(1);
    } finally {
        DB::rollBack();
    }
});
