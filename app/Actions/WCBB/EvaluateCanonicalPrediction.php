<?php

namespace App\Actions\WCBB;

use App\Models\PredictionEvaluation;
use App\Models\WCBB\Game;
use App\Services\Predictions\Basketball\CanonicalBasketballGameEvaluator;
use App\Services\WCBB\Predictions\WcbbSpreadTracking;

class EvaluateCanonicalPrediction
{
    public function __construct(
        private readonly CanonicalBasketballGameEvaluator $evaluator,
        private readonly WcbbSpreadTracking $spreadTracking,
    ) {}

    public function execute(Game $game): ?PredictionEvaluation
    {
        $evaluation = $this->evaluator->evaluate($game, 'wcbb');
        if ($evaluation !== null) {
            $this->spreadTracking->settle($game, $evaluation);
        }

        return $evaluation;
    }
}
