<?php

use App\Models\NFL\DepthChartSnapshot;
use App\Models\NFL\Game;
use App\Models\NFL\Team;
use App\Models\PredictionFeatureSnapshot;
use App\Services\NFL\GameDepthChartLinkRecorder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\StandaloneEloTestCase;

uses(StandaloneEloTestCase::class);

it('preserves original selection clocks on retry while refusing a matched legacy confirmed-starter label', function (bool $wrongStatus) {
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
    $revision = PredictionFeatureSnapshot::create(['sport' => 'nfl', 'prediction_table' => 'nfl_predictions', 'prediction_id' => 7,
        'game_id' => $game->id, 'snapshot_run_id' => (string) Str::uuid(), 'model_version' => 'synthetic', 'feature_version' => 'synthetic', 'blend_version' => 'synthetic',
        'features' => [], 'outputs' => [], 'market_context' => [], 'model_metadata' => ['depth_chart_game_link' => $payload],
        'feature_hash' => hash('sha256', 'synthetic'), 'generated_at' => now()]);
    $connection = DB::connection();
    $pdo = $connection->getPdo();
    $depth = $connection->transactionLevel();
    $recorder = app(GameDepthChartLinkRecorder::class);
    $recorder->record($game, $revision);
    if ($wrongStatus) {
        DB::table('nfl_game_depth_chart_links')->where('prediction_feature_snapshot_id', $revision->id)->update(['identity_status' => 'confirmed_starter']);
    }
    $before = DB::table('nfl_game_depth_chart_links')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    $this->travelTo('2026-10-06T17:00:00Z');
    $normal = false;
    $refusal = null;
    try {
        $recorder->record($game, $revision);
        $normal = true;
    } catch (QueryException $error) {
        throw $error;
    } catch (RuntimeException $error) {
        if (! str_contains($error->getMessage(), 'persistence')) {
            throw $error;
        }
        $refusal = $error::class;
    }
    $after = DB::table('nfl_game_depth_chart_links')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    if ($trace = getenv('PICKSPORTS_SERVICE_BOUNDARY_TRACE')) {
        file_put_contents($trace, json_encode(['fault' => 'retained-depth-status', 'wrong_status' => $wrongStatus,
            'normal_return' => $normal, 'refusal' => $refusal, 'before' => $before, 'after' => $after,
            'depth_after' => DB::connection()->transactionLevel(), 'pdo_active' => DB::connection()->getPdo()->inTransaction()], JSON_THROW_ON_ERROR)."\n", FILE_APPEND | LOCK_EX);
    }
    expect($connection->getPdo())->toBe($pdo)->and($depth)->toBe(0)
        ->and($connection->transactionLevel())->toBe($depth)->and($pdo->inTransaction())->toBeFalse();
    expect($before)->toHaveCount(1)->and($after)->toBe($before)->and($normal)->toBe(! $wrongStatus);
    if (! $wrongStatus) {
        expect($after[0]['selection_mode'])->toBe('observed_pregame')->and($after[0]['identity_status'])->toBe('projected_not_confirmed_starter');
    } else {
        expect($refusal)->not->toBeNull();
    }
})->with([false, true]);
