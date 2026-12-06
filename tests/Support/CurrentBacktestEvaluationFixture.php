<?php

namespace Tests\Support;

use App\Models\CanonicalPrediction;
use App\Models\PredictionEvaluation;
use App\Models\SportEventResult;
use App\Services\Predictions\CanonicalPredictionEvaluator;
use Illuminate\Database\Eloquent\Model;

/** Synthetic reader receipts; producer/evaluator behavior is tested with real generation separately. */
final class CurrentBacktestEvaluationFixture
{
    public static function record(Model $game, CanonicalPrediction $prediction): void
    {
        $result = SportEventResult::factory()->create([
            'sport_event_id' => $game->sport_event_id,
            'revision' => (SportEventResult::where('sport_event_id', $game->sport_event_id)->max('revision') ?? 0) + 1,
            'home_score' => $game->home_score, 'away_score' => $game->away_score,
        ]);
        $margin = $game->home_score - $game->away_score;
        $homeLine = $prediction->markets()->where('market_type', 'spread')->where('selection', 'home')->value('projected_line');
        PredictionEvaluation::create([
            'canonical_prediction_id' => $prediction->id, 'sport_event_id' => $game->sport_event_id,
            'sport_event_result_id' => $result->id,
            'evaluation_revision' => (PredictionEvaluation::where('canonical_prediction_id', $prediction->id)->max('evaluation_revision') ?? 0) + 1,
            'sport' => $prediction->sport, 'prediction_phase' => 'pregame',
            'scoring_version' => $prediction->sport === 'cbb'
                ? CanonicalPredictionEvaluator::CBB_MARKET_SCORING_VERSION : CanonicalPredictionEvaluator::SCORING_VERSION,
            'evaluation_hash' => hash('sha256', 'reader-fixture:'.$prediction->id.':'.$result->id),
            'actuals' => ['home_score' => $game->home_score, 'away_score' => $game->away_score],
            'errors' => ['winner_correct' => is_numeric($homeLine) && (($margin > 0 && $homeLine < 0) || ($margin < 0 && $homeLine > 0))],
            'evaluated_at' => now(),
        ]);
    }
}
