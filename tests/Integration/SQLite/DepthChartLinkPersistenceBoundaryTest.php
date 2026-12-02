<?php

use App\Models\NFL\DepthChartSnapshot;
use App\Models\NFL\Game;
use App\Models\NFL\GameDepthChartLink;
use App\Models\NFL\Team;
use App\Models\PredictionFeatureSnapshot;
use App\Services\NFL\GameDepthChartLinkRecorder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\StandaloneEloTestCase;

uses(StandaloneEloTestCase::class);

$boundary = function (string $fault, bool $inherited = false) {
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
    if ($inherited) {
        $connection->beginTransaction();
    }
    $depth = $connection->transactionLevel();
    $rows = function () {
        $state = [];
        foreach (['nfl_game_depth_chart_links', 'nfl_depth_chart_snapshots', 'prediction_feature_snapshots', 'nfl_games'] as $table) {
            $state[$table] = DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        }

        return $state;
    };
    $before = $rows();
    $original = Model::getEventDispatcher();
    $owned = clone $original;
    $hits = 0;
    $owned->listen('eloquent.creating: '.GameDepthChartLink::class, function (GameDepthChartLink $row) use (&$hits, $fault, $game) {
        $hits++;
        if ($fault === 'veto') {
            return false;
        }
        if ($fault === 'wrong-team') {
            $row->team_id = $game->away_team_id;
        }
        if ($fault === 'wrong-status') {
            $row->identity_status = 'confirmed_starter';
        }

        return null;
    });
    Model::setEventDispatcher($owned);
    $normal = false;
    $refusal = null;
    try {
        try {
            app(GameDepthChartLinkRecorder::class)->record($game, $revision);
            $normal = true;
        } catch (QueryException $error) {
            throw $error;
        } catch (LogicException $error) {
            $refusal = $error::class;
        } catch (RuntimeException $error) {
            if (! str_contains(strtolower($error->getMessage()), 'depth') && ! str_contains($error->getMessage(), 'persistence')) {
                throw $error;
            }
            $refusal = $error::class;
        }
        $after = $rows();
        $state = ['fault' => $fault, 'inherited' => $inherited, 'hits' => $hits, 'normal_return' => $normal, 'refusal' => $refusal, 'before' => $before, 'after' => $after,
            'depth_before' => $depth, 'depth_after' => $connection->transactionLevel(), 'same_pdo' => $connection->getPdo() === $pdo, 'pdo_active' => $pdo->inTransaction()];
        if ($trace = getenv('PICKSPORTS_SERVICE_BOUNDARY_TRACE')) {
            file_put_contents($trace, json_encode($state, JSON_THROW_ON_ERROR)."\n", FILE_APPEND | LOCK_EX);
        }
        expect($hits)->toBeGreaterThan(0);
        if ($fault === 'positive') {
            expect($normal)->toBeTrue()->and($after['nfl_game_depth_chart_links'])->toHaveCount(1);
            expect((int) $after['nfl_game_depth_chart_links'][0]['team_id'])->toBe((int) $game->home_team_id)->and($after['nfl_game_depth_chart_links'][0]['identity_status'])->toBe('projected_not_confirmed_starter');
        } else {
            expect($normal)->toBeFalse()->and($after)->toBe($before);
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

it('does not acknowledge a valid depth chart link lost or rewritten during creation', $boundary)->with(['veto', 'wrong-team', 'wrong-status', 'positive']);

it('preserves the inherited caller boundary for depth links', $boundary)->with([['veto', true], ['wrong-team', true], ['wrong-status', true], ['positive', true]]);
