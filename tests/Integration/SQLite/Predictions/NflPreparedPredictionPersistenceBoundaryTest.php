<?php

use App\Models\NFL\Game;
use App\Models\NFL\Prediction;
use App\Models\NFL\Team;
use App\Models\SportEvent;
use App\Services\NFL\NflPredictionPublisher;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\StandaloneEloTestCase;

uses(StandaloneEloTestCase::class);

function nflPreparedPersistenceRows(): array
{
    $rows = [];
    foreach (['nfl_games', 'nfl_teams', 'sport_events', 'nfl_predictions', 'prediction_feature_snapshots',
        'model_runs', 'snapshot_metadata_payloads', 'shadow_model_outputs', 'nfl_game_depth_chart_links'] as $table) {
        $key = $table === 'snapshot_metadata_payloads' ? 'sha256' : 'id';
        $current = DB::table($table)->orderBy($key)->limit(101)->get()->map(fn ($row): array => (array) $row)->all();
        expect(count($current))->toBeLessThanOrEqual(100);
        $rows[$table] = $current;
    }

    return $rows;
}

it('refuses a true-returning NFL publisher callback rewrite without storing a mismatched forecast pair', function (): void {
    $this->travelTo('2026-11-02 12:00:00');
    Http::preventStrayRequests();
    Queue::fake();
    $home = Team::factory()->create(['elo_rating' => 1500]);
    $away = Team::factory()->create(['elo_rating' => 1500]);
    $event = SportEvent::factory()->create(['sport' => 'nfl', 'season' => 2026, 'season_type' => '2',
        'status' => 'STATUS_SCHEDULED', 'starts_at' => '2026-11-03 18:00:00', 'neutral_site' => false]);
    $game = Game::factory()->create(['sport_event_id' => $event->id,
        'home_team_id' => $home->id, 'away_team_id' => $away->id, 'neutral_site' => false,
        'season' => 2026, 'season_type' => 2, 'game_date' => '2026-11-03',
        'game_time' => '18:00:00', 'status' => 'STATUS_SCHEDULED']);
    $prepared = ['home_elo' => 1500, 'away_elo' => 1500, 'predicted_spread' => 4.5,
        'predicted_total' => 44.5, 'win_probability' => 0.6, 'confidence_score' => 60,
        'model_version' => 'nfl-callback-control', 'feature_version' => 'core-v1', 'blend_version' => 'baseline-v1'];
    $before = nflPreparedPersistenceRows();
    $dispatcher = Prediction::getEventDispatcher();
    Prediction::setEventDispatcher(clone $dispatcher);
    $hits = 0;
    Prediction::saving(function (Prediction $prediction) use (&$hits): bool {
        $hits++;
        $prediction->predicted_spread = (float) $prediction->predicted_spread + 7.0;

        return true;
    });
    $failure = null;
    try {
        app(NflPredictionPublisher::class)->publish($game, $prepared, []);
    } catch (Throwable $error) {
        $failure = $error;
    } finally {
        Prediction::setEventDispatcher($dispatcher);
    }
    $after = nflPreparedPersistenceRows();
    $path = getenv('REVIEW_PREPARED_PERSISTENCE_TRACE');
    if (is_string($path) && $path !== '') {
        $line = json_encode(['case' => 'NFL-publisher', 'prepared_spread' => 4.5, 'callback_hits' => $hits,
            'exception' => $failure === null ? null : ['class' => $failure::class, 'message' => $failure->getMessage()],
            'before' => $before, 'after' => $after], JSON_THROW_ON_ERROR)."\n";
        if (is_link($path) || strlen($line) + (is_file($path) ? filesize($path) : 0) > 4194304 || file_put_contents($path, $line, FILE_APPEND | LOCK_EX) !== strlen($line)) {
            throw new RuntimeException('Owned NFL persistence trace is unsafe or exceeded its bound.');
        }
    }
    if ($failure !== null && ((! $failure instanceof RuntimeException && ! $failure instanceof LogicException) || $failure instanceof QueryException)) {
        throw $failure;
    }
    expect($hits)->toBeGreaterThan(0);
    expect($failure)->not->toBeNull('The publisher must not acknowledge a different forecast.');
    expect($after)->toBe($before);
    Queue::assertNothingPushed();
});

function nflPreparedPublisherFixture(object $case): array
{
    $case->travelTo('2026-11-02 12:00:00');
    Http::preventStrayRequests();
    Queue::fake();
    $home = Team::factory()->create(['elo_rating' => 1500]);
    $away = Team::factory()->create(['elo_rating' => 1500]);
    $event = SportEvent::factory()->create(['sport' => 'nfl', 'season' => 2026, 'season_type' => '2',
        'status' => 'STATUS_SCHEDULED', 'starts_at' => '2026-11-03 18:00:00', 'neutral_site' => false]);
    $game = Game::factory()->create(['sport_event_id' => $event->id,
        'home_team_id' => $home->id, 'away_team_id' => $away->id, 'neutral_site' => false,
        'season' => 2026, 'season_type' => 2, 'game_date' => '2026-11-03',
        'game_time' => '18:00:00', 'status' => 'STATUS_SCHEDULED']);
    $prepared = ['home_elo' => 1500, 'away_elo' => 1500, 'predicted_spread' => 4.5,
        'predicted_total' => 44.5, 'win_probability' => 0.6, 'confidence_score' => 60,
        'model_version' => 'nfl-callback-control', 'feature_version' => 'core-v1', 'blend_version' => 'baseline-v1'];

    return [$game, $prepared];
}

it('refuses a true-returning existing NFL forecast callback rewrite and preserves its complete prior cohort', function (): void {
    [$game, $prepared] = nflPreparedPublisherFixture($this);
    app(NflPredictionPublisher::class)->publish($game, $prepared, []);
    $before = nflPreparedPersistenceRows();
    $dispatcher = Prediction::getEventDispatcher();
    Prediction::setEventDispatcher(clone $dispatcher);
    $hits = 0;
    Prediction::saving(function (Prediction $prediction) use (&$hits): bool {
        $hits++;
        $prediction->predicted_spread = 11.5;

        return true;
    });
    $failure = null;
    try {
        app(NflPredictionPublisher::class)->publish($game, $prepared, []);
    } catch (Throwable $error) {
        $failure = $error;
    } finally {
        Prediction::setEventDispatcher($dispatcher);
    }
    if ($failure !== null && ((! $failure instanceof RuntimeException && ! $failure instanceof LogicException) || $failure instanceof QueryException)) {
        throw $failure;
    }
    expect($hits)->toBe(1)->and($failure)->not->toBeNull();
    expect(nflPreparedPersistenceRows())->toBe($before);
    Queue::assertNothingPushed();
});

it('keeps ordinary NFL prepared values and coherent snapshot links for new and existing projections', function (bool $existing): void {
    [$game, $prepared] = nflPreparedPublisherFixture($this);
    $firstId = null;
    if ($existing) {
        [$first] = app(NflPredictionPublisher::class)->publish($game, $prepared, []);
        $firstId = $first->id;
    }
    [$prediction, $snapshot] = app(NflPredictionPublisher::class)->publish($game, $prepared, []);
    expect((float) $prediction->fresh()->predicted_spread)->toBe(4.5)
        ->and((float) $snapshot->fresh()->outputs['predicted_spread'])->toBe(4.5)
        ->and($snapshot->prediction_id)->toBe($prediction->id)
        ->and($snapshot->game_id)->toBe($game->id);
    if ($existing) {
        expect($prediction->id)->toBe($firstId);
    }
    expect(DB::connection()->transactionLevel())->toBe(0);
    Queue::assertNothingPushed();
})->with([false, true]);
