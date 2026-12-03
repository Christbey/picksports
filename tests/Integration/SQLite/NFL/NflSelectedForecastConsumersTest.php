<?php

use App\Http\Resources\Api\V2\CanonicalSportPredictionResource;
use App\Http\Resources\CanonicalDashboardPredictionResource;
use App\Models\SportEventResult;
use App\Models\User;
use App\Services\Api\V2\CanonicalPredictionPresentationService;
use App\Services\Api\V2\SportContextResolver;
use App\Services\NFL\Predictions\NflCanonicalCutoverReadinessService;
use App\Services\NFL\Predictions\NflCanonicalDecisionRecorder;
use App\Services\NFL\Predictions\NflCanonicalForecastSources;
use App\Services\NFL\Predictions\NflPregameMarketSnapshot;
use App\Services\NFL\Predictions\NflTabularCanonicalForecast;
use App\Services\OddsApi\GameOddsSnapshotRecorder;
use App\Services\Predictions\BettingForecastSource;
use App\Services\Predictions\CalculationReleaseSelector;
use App\Services\Predictions\CanonicalPredictionEvaluator;
use App\Services\Predictions\PredictionDeliverySource;
use App\Services\Predictions\PredictionPublisher;
use App\Support\PredictionFieldAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Spatie\Permission\Models\Permission;
use Tests\StandaloneEloTestCase;
use Tests\Support\NflManagedPublicationFixture;

uses(StandaloneEloTestCase::class, NflManagedPublicationFixture::class);

afterEach(function () {
    $this->travelBack();
    $this->tearDownCanonicalTrainingLineageFixture();
});

function nflSelectedConsumerPrediction($test, array $markets = ['win_probability', 'spread'])
{
    $test->prepareNflManagedPublicationFixture($markets);
    config(['prediction_lifecycle.canonical_reads.nfl' => true]);
    // The baseline points the other way and has official candidates. None may qualify a selected challenger bet.
    $test->baselineOutputs = ['predicted_spread' => -4.0, 'predicted_total' => 46.0, 'win_probability' => 0.4, 'confidence_score' => 90];
    $test->recommendationMetadata = ['true_epa' => ['enabled' => false, 'quarantined' => true], 'analysis_layer' => [
        'applied' => true, 'bet_classification' => 'bet', 'eligibility' => ['eligible' => true, 'data_reasons' => [], 'model_reasons' => []],
        'calculated_edge' => ['spread_points' => -6.5, 'market_spread' => 2.5, 'total_points' => 3.5, 'market_total' => 42.5],
        'pro_signal_layer' => ['tier' => 'official_candidate', 'recommended_markets' => [
            ['market' => 'winner', 'tier' => 'official_candidate', 'score' => 95],
            ['market' => 'spread', 'tier' => 'official_candidate', 'score' => 95],
            ['market' => 'total', 'tier' => 'official_candidate', 'score' => 95],
        ]],
    ]];
    $event = $test->publicationEvent = ($test->canonicalInputs)();
    $odds = ['home_team' => 'Synthetic Home', 'away_team' => 'Synthetic Away', 'bookmakers' => [[
        'key' => 'synthetic-book', 'title' => 'Synthetic Book', 'markets' => [
            ['key' => 'h2h', 'outcomes' => [['name' => 'Synthetic Home', 'price' => -120], ['name' => 'Synthetic Away', 'price' => 100]]],
            ['key' => 'spreads', 'outcomes' => [['name' => 'Synthetic Home', 'point' => -2.5, 'price' => -110], ['name' => 'Synthetic Away', 'point' => 2.5, 'price' => -110]]],
            ['key' => 'totals', 'outcomes' => [['name' => 'Over', 'point' => 42.5, 'price' => -110], ['name' => 'Under', 'point' => 42.5, 'price' => -110]]],
        ],
    ]]];
    $test->game->update(['odds_data' => $odds, 'odds_updated_at' => now()->subMinute()]);
    app(GameOddsSnapshotRecorder::class)->record('nfl', $test->game,
        ['id' => 'synthetic-selected-consumer', 'commence_time' => $event->starts_at->toIso8601String()],
        $odds, Carbon::parse(now()->subMinute()), 'synthetic-test');
    app()->instance(NflPregameMarketSnapshot::class, new NflPregameMarketSnapshot);

    return app(PredictionPublisher::class)->publish(($test->generateDraft)());
}

it('records selected market forecasts without borrowing contrary baseline candidates or confidence and retains the baseline total policy', function () {
    $prediction = nflSelectedConsumerPrediction($this);
    $recorder = app(NflCanonicalDecisionRecorder::class);
    $decisions = $recorder->record($prediction, $this->game)->keyBy('market_type');
    expect($decisions)->toHaveCount(3);
    foreach (['moneyline' => 0.6, 'spread' => 3.0] as $type => $value) {
        $decision = $decisions[$type];
        expect($decision->side)->toBe('home')->and((float) $decision->explanation['forecast_value'])->toBe($value)
            ->and($decision->confidence)->toBeNull()->and($decision->is_bet)->toBeFalse()
            ->and($decision->status)->toBe('model_hold')->and($decision->is_public)->toBeFalse()
            ->and($decision->eligibility_reasons)->toContain(NflCanonicalForecastSources::BETTING_HOLD)
            ->and($decision->model_artifact_id)->toBe($this->artifact->id)
            ->and($decision->model_run_id)->toBe($this->training->id)
            ->and(data_get($decision->feature_snapshot, 'forecast_source.source'))->toBe(NflTabularCanonicalForecast::SOURCE);
    }
    expect(fn () => $decisions['moneyline']->update(['is_public' => true, 'is_bet' => true]))->toThrow(LogicException::class, 'immutable');
    expect(fn () => $decisions['spread']->delete())->toThrow(LogicException::class, 'immutable');
    expect((float) $decisions['moneyline']->model_probability)->toBe(0.6)
        ->and($decisions['spread']->model_probability)->toBeNull()
        ->and($decisions['total']->side)->toBe('over')->and($decisions['total']->is_bet)->toBeTrue()
        ->and($decisions['total']->status)->toBe('released_tracking_bet')
        ->and((float) $decisions['total']->explanation['forecast_value'])->toBe(46.0)
        ->and(data_get($decisions['total']->feature_snapshot, 'forecast_source.betting_policy_status'))->toBe('baseline_policy_retained')
        ->and($recorder->record($prediction, $this->game)->pluck('id')->sort()->values()->all())->toBe($decisions->pluck('id')->sort()->values()->all());
});

it('presents the same selected source and correctly signed forecast through delivery, API and both dashboard layouts', function () {
    $prediction = nflSelectedConsumerPrediction($this);
    $game = $prediction->load('sportEvent.nflGame.homeTeam', 'sportEvent.nflGame.awayTeam')->sportEvent->nflGame;
    $snapshot = $prediction->calculationRun->inputSnapshot->fresh();
    expect($snapshot->latest_source_available_at->lte($snapshot->captured_at))->toBeTrue();
    $delivery = app(PredictionDeliverySource::class)->forGame($game, 'nfl');
    expect($delivery)->not->toBeNull();
    expect($delivery->predictedSpread)->toBe(3.0)->and($delivery->homeWinProbability)->toBe(0.6)->and($delivery->confidenceScore)->toBeNull();
    $forecast = app(BettingForecastSource::class)->fromModel($prediction, 'nfl');
    expect($forecast->game)->not->toBeNull()->and($forecast->predictedSpread)->toBe(3.0)
        ->and($forecast->winProbability)->toBe(0.6)->and($forecast->confidenceScore)->toBeNull();
    $context = app(SportContextResolver::class)->resolve('nfl');
    $prediction->loadMissing('sportEvent.nflGame.homeTeam', 'sportEvent.nflGame.awayTeam');
    $presentation = app(CanonicalPredictionPresentationService::class)->forPrediction($prediction);
    $request = Request::create('/synthetic-selected-consumer');
    $user = User::factory()->admin()->create();
    foreach (['view-prediction-spread', 'view-prediction-win-probability', 'view-prediction-confidence-score'] as $permission) {
        Permission::findOrCreate($permission, 'web');
        $user->givePermissionTo($permission);
    }
    app()->instance('request', $request);
    $request->setUserResolver(fn () => $user);
    expect($request->user())->toBe($user)
        ->and(app(PredictionFieldAccess::class)->canViewField($user, 'spread'))->toBeTrue()
        ->and((float) $prediction->marketFor('spread', 'home')->projected_line)->toBe(-3.0);
    $api = (new CanonicalSportPredictionResource($prediction, $context, $presentation))->resolve($request);
    expect($api['predicted_spread'])->toBe(-3.0)->and($api['win_probability'])->toBe(0.6)
        ->and($api['predicted_total'])->toBe(46.0)->and($api['confidence_score'])->toBeNull()
        ->and($api['confidence_context']['tier'])->toBe('unavailable')
        ->and($api['forecast_sources']['moneyline']['probability_status'])->toBe('model_estimate')
        ->and($api['forecast_sources']['spread']['artifact_id'])->toBe($this->artifact->id)
        ->and($api['forecast_sources']['spread']['confidence_status'])->toBe('unavailable')
        ->and($api['forecast_sources']['total']['betting_policy_status'])->toBe('baseline_policy_retained');
    foreach ([false, true] as $compact) {
        $dashboard = (new CanonicalDashboardPredictionResource($prediction, $context,
            ['live_statuses' => [], 'final_statuses' => []], $presentation, compact: $compact))->resolve($request);
        expect($dashboard['predicted_spread'])->toBe(3.0)->and($dashboard['win_probability'])->toBe(0.6)
            ->and($dashboard['forecast_sources'])->toBe($api['forecast_sources']);
    }
});

it('grades the selected typed forecast with its actual baseline total and immutable per-market provenance', function () {
    $prediction = nflSelectedConsumerPrediction($this);
    $result = SportEventResult::factory()->create(['sport_event_id' => $prediction->sport_event_id, 'home_score' => 20, 'away_score' => 19]);
    $evaluation = app(CanonicalPredictionEvaluator::class)->evaluate($prediction, $result);
    expect($evaluation->errors['spread_absolute_error'])->toEqual(2.0)
        ->and($evaluation->errors['total_absolute_error'])->toEqual(7.0)
        ->and($evaluation->errors['brier_score'])->toEqual(0.16)
        ->and($evaluation->errors['winner_correct'])->toBeTrue()
        ->and(data_get($evaluation->market_comparison, 'forecast_sources.spread.artifact_id'))->toBe($this->artifact->id)
        ->and(data_get($evaluation->market_comparison, 'forecast_sources.total.betting_policy_status'))->toBe('baseline_policy_retained');
});

it('retains the real baseline winner and its confidence when only spread is selected', function () {
    $prediction = nflSelectedConsumerPrediction($this, ['spread']);
    $decisions = app(NflCanonicalDecisionRecorder::class)->record($prediction, $this->game)->keyBy('market_type');
    expect((float) $decisions['moneyline']->explanation['forecast_value'])->toBe(0.4)
        ->and((float) $decisions['moneyline']->confidence)->toBe(0.9)
        ->and($decisions['spread']->confidence)->toBeNull()
        ->and($decisions['spread']->status)->toBe('model_hold');
    $prediction->loadMissing('sportEvent.nflGame.homeTeam', 'sportEvent.nflGame.awayTeam');
    $presentation = app(CanonicalPredictionPresentationService::class)->forPrediction($prediction);
    expect($presentation->confidenceContext['tier'])->toBe('high');
});

it('recognizes selected forecast coverage and does not require the baseline winner or spread candidates to be released', function () {
    $prediction = nflSelectedConsumerPrediction($this);
    app(NflCanonicalDecisionRecorder::class)->record($prediction, $this->game);
    app()->forgetInstance(CalculationReleaseSelector::class);
    $report = app(NflCanonicalCutoverReadinessService::class)->report(2026);
    expect($report['configuration_blockers'])->not->toContain('canonical_release_incompatible')
        ->and($report['selected_release_id'])->toBe($this->release->id)
        ->and($report['full_model_forecast_event_count'])->toBe(0)
        ->and($report['tabular_forecast_event_count'])->toBe(1)
        ->and($report['qualified_forecast_event_count'])->toBe(1)
        ->and($report['missing_qualified_forecast_game_ids'])->toBe([])
        ->and($report['official_candidate_market_count'])->toBe(1)
        ->and($report['released_candidate_decision_count'])->toBe(1);
});
