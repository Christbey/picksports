<?php

use App\Events\GameFinalized;
use App\Exceptions\Predictions\PredictionLifecycleException;
use App\Listeners\TriggerGameFinalizationGrading;
use App\Models\CalculationRun;
use App\Models\CanonicalPrediction;
use App\Models\EventInputSnapshot;
use App\Models\MLB\Game;
use App\Models\NBA\Prediction;
use App\Models\PredictionEvaluation;
use App\Models\PredictionMarket;
use App\Models\SportEvent;
use App\Models\SportEventResult;
use App\Services\GameFinalizationDispatcher;
use App\Services\PerformanceStatistics;
use App\Services\Predictions\CanonicalPredictionEvaluator;
use App\Services\Predictions\CanonicalTeamGameEvaluator;
use App\Services\Predictions\SportEventResultRecorder;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Support\ObservedMlbGameFixture;

function canonicalFinalizationFixture(string $sport = 'nba', bool $withRun = false): array
{
    config(["prediction_lifecycle.canonical_pipeline.{$sport}" => true,
        "prediction_lifecycle.canonical_reads.{$sport}" => false]);
    $start = now()->subHours(4);
    $event = SportEvent::factory()->create(['sport' => $sport, 'starts_at' => $start]);
    $gameClass = 'App\\Models\\'.strtoupper($sport).'\\Game';
    $teamClass = 'App\\Models\\'.strtoupper($sport).'\\Team';
    $game = $gameClass::factory()->create([
        'home_team_id' => $teamClass::factory()->create()->id,
        'away_team_id' => $teamClass::factory()->create()->id,
        'sport_event_id' => $event->id, 'status' => 'STATUS_FINAL',
        'home_score' => 108, 'away_score' => 100,
        ...($sport !== 'mlb' ? ['game_clock' => '0:00'] : []),
    ]);
    $mlbInput = null;
    if ($game instanceof Game) {
        // Establish the synthetic schedule and capture at their actual pregame clock.
        $captureAt = CarbonImmutable::instance($start)->subMinutes(20);
        $mlbInput = CarbonImmutable::withTestNow($captureAt, function () use ($game, $start, $captureAt) {
            ObservedMlbGameFixture::observe($game, $start);

            return EventInputSnapshot::factory()->create(ObservedMlbGameFixture::snapshotAttributes($game, [], $captureAt));
        });
    }
    $run = ($withRun || $mlbInput !== null) ? CalculationRun::factory()->create([
        'sport_event_id' => $event->id, 'status' => 'succeeded',
        'event_input_snapshot_id' => $mlbInput?->id ?? EventInputSnapshot::factory()->create([
            'sport_event_id' => $event->id, 'sport' => $sport,
        ])->id,
    ]) : null;
    $prediction = CanonicalPrediction::factory()->create([
        'sport' => $sport, 'sport_event_id' => $event->id,
        'calculation_run_id' => $run?->id,
        'phase' => 'pregame', 'publication_state' => 'draft',
        'detail_source' => null, 'detail_sport' => null, 'detail_id' => null,
        'generated_at' => $start->copy()->subMinutes(10),
        'output_metadata' => ['market_conventions' => ['spread' => 'sportsbook_home_line']],
    ]);
    PredictionMarket::factory()->create(['prediction_id' => $prediction->id,
        'market_type' => 'moneyline', 'selection' => 'home', 'probability' => 0.65]);
    PredictionMarket::factory()->create(['prediction_id' => $prediction->id,
        'market_type' => 'spread', 'selection' => 'home', 'projected_line' => -6.5]);
    PredictionMarket::factory()->create(['prediction_id' => $prediction->id,
        'market_type' => 'total', 'selection' => 'combined', 'projected_line' => 210.5]);
    $prediction->update(['publication_state' => 'published', 'published_at' => $start->copy()->subMinute()]);

    return [$game, $prediction->refresh()];
}

function handleCanonicalFinalization($game): void
{
    app(TriggerGameFinalizationGrading::class)->handle(new GameFinalized(
        sport: $game->sportEvent->sport, gameId: $game->id,
        season: $game->season, gameModelClass: $game::class,
    ));
}

it('discovers and evaluates canonical-only final games independently of the public read switch', function (string $sport) {
    Event::fake([GameFinalized::class]);
    [$game, $prediction] = canonicalFinalizationFixture($sport);
    $before = $prediction->getAttributes();
    $dispatcher = app(GameFinalizationDispatcher::class);
    $dispatcher->dispatchIfFinalizedTransition($game, 'STATUS_FINAL');
    Event::assertDispatchedTimes(GameFinalized::class, 1);
    expect(SportEventResult::query()->count())->toBe(0);

    handleCanonicalFinalization($game);
    handleCanonicalFinalization($game);
    $dispatcher->dispatchIfFinalizedTransition($game, 'STATUS_FINAL');
    Event::assertDispatchedTimes(GameFinalized::class, 1);
    $evaluation = PredictionEvaluation::query()->sole();
    expect($evaluation->canonical_prediction_id)->toBe($prediction->id)
        ->and($evaluation->actuals['home_margin'])->toBe(8)
        ->and($evaluation->actuals['total_points'])->toBe(208)
        ->and($evaluation->errors['spread_absolute_error'])->toBe(1.5)
        ->and(SportEventResult::query()->count())->toBe(1)
        ->and($prediction->fresh()->getAttributes())->toBe($before)
        ->and($game->prediction()->exists())->toBeFalse();
})->with(['nba', 'nfl', 'mlb', 'cbb', 'cfb', 'wnba', 'wcbb']);

it('appends corrected and reverted final results without rewriting earlier evaluations', function () {
    Event::fake([GameFinalized::class]);
    [$game] = canonicalFinalizationFixture();
    handleCanonicalFinalization($game);
    $first = PredictionEvaluation::query()->sole();
    $before = $first->getAttributes();
    foreach ([109, 108] as $score) {
        $game->update(['home_score' => $score]);
        app(GameFinalizationDispatcher::class)->dispatchIfFinalizedTransition($game, 'STATUS_FINAL');
        handleCanonicalFinalization($game);
    }
    Event::assertDispatchedTimes(GameFinalized::class, 2);
    $results = SportEventResult::query()->orderBy('revision')->get();
    $evaluations = PredictionEvaluation::query()->orderBy('evaluation_revision')->get();
    expect($results)->toHaveCount(3)
        ->and($results->pluck('home_score')->all())->toBe([108, 109, 108])
        ->and($results[2]->supersedes_sport_event_result_id)->toBe($results[1]->id)
        ->and($evaluations)->toHaveCount(3)
        ->and($evaluations[2]->supersedes_prediction_evaluation_id)->toBe($evaluations[1]->id)
        ->and($evaluations[2]->sport_event_result_id)->toBe($results[2]->id)
        ->and($first->fresh()->getAttributes())->toBe($before);
    app(GameFinalizationDispatcher::class)->dispatchIfFinalizedTransition($game, 'STATUS_FINAL');
    Event::assertDispatchedTimes(GameFinalized::class, 2);
});

it('waits for complete final scores and clock before rediscovering canonical work', function () {
    Event::fake([GameFinalized::class]);
    [$game] = canonicalFinalizationFixture();
    $game->update(['home_score' => null]);
    app(GameFinalizationDispatcher::class)->dispatchIfFinalizedTransition($game, 'STATUS_FINAL');
    handleCanonicalFinalization($game);
    expect(PredictionEvaluation::query()->count())->toBe(0);
    $game->update(['home_score' => 108, 'game_clock' => '4:21']);
    app(GameFinalizationDispatcher::class)->dispatchIfFinalizedTransition($game, 'STATUS_FINAL');
    Event::assertNotDispatched(GameFinalized::class);
    $game->update(['game_clock' => '0:00']);
    app(GameFinalizationDispatcher::class)->dispatchIfFinalizedTransition($game, 'STATUS_FINAL');
    Event::assertDispatchedTimes(GameFinalized::class, 1);
    handleCanonicalFinalization($game);
    expect(PredictionEvaluation::query()->count())->toBe(1);
});

it('respects the canonical pipeline switch while preserving legacy grading', function () {
    Event::fake([GameFinalized::class]);
    [$game] = canonicalFinalizationFixture();
    config(['prediction_lifecycle.canonical_pipeline.nba' => false, 'prediction_lifecycle.canonical_reads.nba' => true]);
    app(GameFinalizationDispatcher::class)->dispatchIfFinalizedTransition($game, 'STATUS_FINAL');
    Event::assertNotDispatched(GameFinalized::class);
    $legacy = Prediction::factory()->create(['game_id' => $game->id, 'graded_at' => null]);
    app(GameFinalizationDispatcher::class)->dispatchIfFinalizedTransition($game, 'STATUS_FINAL');
    Event::assertDispatchedTimes(GameFinalized::class, 1);
    handleCanonicalFinalization($game);
    expect($legacy->fresh()->graded_at)->not->toBeNull()
        ->and(PredictionEvaluation::query()->whereNotNull('canonical_prediction_id')->count())->toBe(0);
});

it('does not discover withdrawn forecasts as canonical finalization work', function (string $state) {
    Event::fake([GameFinalized::class]);
    [$game, $prediction] = canonicalFinalizationFixture();
    $prediction->update(['publication_state' => $state]);
    app(GameFinalizationDispatcher::class)->dispatchIfFinalizedTransition($game, 'STATUS_FINAL');
    Event::assertNotDispatched(GameFinalized::class);
    handleCanonicalFinalization($game);
    expect(PredictionEvaluation::query()->count())->toBe(0);
})->with(['withdrawn']);

it('waits for the existing minimum final age and evaluates the latest persisted scores', function () {
    Event::fake([GameFinalized::class]);
    [$game] = canonicalFinalizationFixture();
    $game->sportEvent->update(['starts_at' => now()->subMinutes(30)]);
    expect(app(CanonicalTeamGameEvaluator::class)->hasPendingEvaluation($game, 'nba'))->toBeFalse();
    $this->travel(61)->minutes();
    app(GameFinalizationDispatcher::class)->dispatchIfFinalizedTransition($game, 'STATUS_FINAL');
    Event::assertDispatchedTimes(GameFinalized::class, 1);
    $game->newQuery()->whereKey($game->id)->update(['home_score' => 111]);
    handleCanonicalFinalization($game);
    expect(PredictionEvaluation::query()->sole()->actuals['home_score'])->toBe(111);
});

it('rediscovers missing or outdated canonical evaluations for an already recorded result', function (bool $oldEvaluation) {
    Event::fake([GameFinalized::class]);
    [$game, $prediction] = canonicalFinalizationFixture();
    $result = app(SportEventResultRecorder::class)->record(
        $game->sportEvent, 108, 100, 'espn', (string) $game->id,
    );
    if ($oldEvaluation) {
        PredictionEvaluation::query()->create([
            'canonical_prediction_id' => $prediction->id, 'sport_event_id' => $game->sport_event_id,
            'sport_event_result_id' => $result->id, 'sport' => 'nba',
            'evaluation_revision' => 1, 'scoring_version' => 'old-scoring-version',
            'actuals' => ['home_score' => 108, 'away_score' => 100], 'errors' => [],
            'prediction_phase' => 'pregame', 'evaluated_at' => now(),
        ]);
    }
    app(GameFinalizationDispatcher::class)->dispatchIfFinalizedTransition($game, 'STATUS_FINAL');
    Event::assertDispatchedTimes(GameFinalized::class, 1);
    handleCanonicalFinalization($game);
    expect(app(CanonicalTeamGameEvaluator::class)->hasPendingEvaluation($game, 'nba'))->toBeFalse()
        ->and(PredictionEvaluation::query()->count())->toBe($oldEvaluation ? 2 : 1)
        ->and(SportEventResult::query()->count())->toBe(1);
})->with([true, false]);

it('ignores a newer draft and evaluates the latest published pregame revision', function () {
    Event::fake([GameFinalized::class]);
    [$game, $published] = canonicalFinalizationFixture();
    CanonicalPrediction::factory()->create([
        'sport' => 'nba', 'sport_event_id' => $game->sport_event_id,
        'revision' => 2, 'phase' => 'pregame', 'publication_state' => 'draft',
    ]);
    app(GameFinalizationDispatcher::class)->dispatchIfFinalizedTransition($game, 'STATUS_FINAL');
    handleCanonicalFinalization($game);
    expect(PredictionEvaluation::query()->sole()->canonical_prediction_id)->toBe($published->id);
});

it('grades legacy and canonical records independently when both exist for a finalized game', function () {
    [$game, $native] = canonicalFinalizationFixture();
    $before = $native->getAttributes();
    $legacy = Prediction::factory()->create(['game_id' => $game->id, 'graded_at' => null]);
    handleCanonicalFinalization($game);
    expect($legacy->fresh()->graded_at)->not->toBeNull()
        ->and($native->fresh()->getAttributes())->toBe($before)
        ->and(PredictionEvaluation::query()->where('canonical_prediction_id', $native->id)->count())->toBe(1)
        ->and(PredictionEvaluation::query()->where('prediction_table', 'nba_predictions')->where('prediction_id', $legacy->id)->count())->toBe(1);
});

it('evaluates full-time results through the shared finalization status contract', function (string $sport) {
    Event::fake([GameFinalized::class]);
    [$game, $prediction] = canonicalFinalizationFixture($sport);
    $game->update(['status' => 'STATUS_FULL_TIME']);
    $dispatcher = app(GameFinalizationDispatcher::class);
    $dispatcher->dispatchIfFinalizedTransition($game, 'STATUS_FULL_TIME');
    Event::assertDispatchedTimes(GameFinalized::class, 1);

    handleCanonicalFinalization($game);
    handleCanonicalFinalization($game);
    $dispatcher->dispatchIfFinalizedTransition($game, 'STATUS_FULL_TIME');

    Event::assertDispatchedTimes(GameFinalized::class, 1);
    expect(PredictionEvaluation::query()->sole()->canonical_prediction_id)->toBe($prediction->id)
        ->and(SportEventResult::query()->count())->toBe(1);
})->with(['nba', 'nfl', 'mlb', 'cbb', 'cfb', 'wnba', 'wcbb']);

it('does not let delayed grading of a superseded result become the current evaluation', function () {
    [$game, $prediction] = canonicalFinalizationFixture();
    $recorder = app(SportEventResultRecorder::class);
    $older = $recorder->record($game->sportEvent, 108, 100, 'espn');
    $corrected = $recorder->record($game->sportEvent, 99, 100, 'espn');
    $evaluator = app(CanonicalPredictionEvaluator::class);
    $current = $evaluator->evaluate($prediction, $corrected);

    expect(fn () => $evaluator->evaluate($prediction, $older))
        ->toThrow(PredictionLifecycleException::class, 'superseded result');
    expect($prediction->fresh()->latestEvaluation->id)->toBe($current->id)
        ->and(PredictionEvaluation::query()->count())->toBe(1)
        ->and(SportEventResult::query()->count())->toBe(2);
});

it('rechecks publication admission instead of trusting a worker cached prediction', function () {
    [$game, $cached] = canonicalFinalizationFixture();
    $result = app(SportEventResultRecorder::class)->record($game->sportEvent, 108, 100, 'espn');
    $cached->fresh()->update(['publication_state' => 'withdrawn']);

    expect(fn () => app(CanonicalPredictionEvaluator::class)->evaluate($cached, $result))
        ->toThrow(PredictionLifecycleException::class, 'Only published');
    expect(PredictionEvaluation::query()->count())->toBe(0);
});

it('withholds a prior grade while a corrected result is awaiting evaluation', function () {
    [$game, $prediction] = canonicalFinalizationFixture();
    handleCanonicalFinalization($game);
    $prior = $prediction->fresh()->latestEvaluation;
    app(SportEventResultRecorder::class)->record($game->sportEvent, 99, 100, 'espn');

    expect($prediction->fresh()->latestEvaluation)->toBeNull()
        ->and(CanonicalPrediction::query()->whereKey($prediction->id)->whereHas('latestEvaluation')->exists())->toBeFalse()
        ->and($prior->fresh()->actuals['home_score'])->toBe(108);
    $game->update(['home_score' => 99]);
    handleCanonicalFinalization($game);
    $reloaded = CanonicalPrediction::query()->with('latestEvaluation')->findOrFail($prediction->id);
    expect($reloaded->latestEvaluation->actuals['home_score'])->toBe(99)
        ->and(CanonicalPrediction::query()->whereKey($prediction->id)->whereHas('latestEvaluation')->exists())->toBeTrue()
        ->and(PredictionEvaluation::query()->count())->toBe(2);
});

it('refuses an older observed score from reverting a newer recorded correction', function () {
    [$game] = canonicalFinalizationFixture();
    $recorder = app(SportEventResultRecorder::class);
    $observed = CarbonImmutable::now()->startOfSecond();
    $recorder->record($game->sportEvent, 108, 100, 'espn', observedAt: $observed);
    $current = $recorder->record($game->sportEvent, 99, 100, 'espn', observedAt: $observed->addMinute());

    expect(fn () => $recorder->record($game->sportEvent, 108, 100, 'espn', observedAt: $observed))
        ->toThrow(PredictionLifecycleException::class, 'older observation');
    expect(SportEventResult::query()->count())->toBe(2)
        ->and(SportEventResult::query()->orderByDesc('revision')->first()->id)->toBe($current->id);
});

it('omits a grade invalidated between the performance query and eager loading', function () {
    [$game] = canonicalFinalizationFixture('nba', withRun: true);
    handleCanonicalFinalization($game);
    config(['prediction_lifecycle.canonical_reads.nba' => true]);
    $connection = DB::connection();
    $original = $connection->getEventDispatcher();
    $dispatcher = clone $original;
    $connection->setEventDispatcher($dispatcher);
    $corrected = false;
    $dispatcher->listen(QueryExecuted::class, function ($query) use (&$corrected, $game) {
        if (! $corrected && str_starts_with(str_replace('`', '"', $query->sql), 'select "predictions".*')
            && str_contains($query->sql, 'prediction_evaluations')) {
            $corrected = true;
            app(SportEventResultRecorder::class)->record($game->sportEvent, 99, 100, 'espn');
        }
    });
    try {
        $stats = app(PerformanceStatistics::class)->getOverallStats();
        expect($corrected)->toBeTrue()->and($stats['total_predictions'])->toBe(0);
    } finally {
        $connection->setEventDispatcher($original);
    }
});
