<?php

namespace App\Actions\CBB;

use App\Actions\Sports\AbstractGradePredictions;
use App\Models\CBB\Prediction;
use App\Support\Odds\CbbBookmakerSpread;
use App\Support\Odds\MarketSpread;
use Illuminate\Database\Eloquent\Model;

class GradePredictions extends AbstractGradePredictions
{
    protected const PREDICTION_MODEL = Prediction::class;

    protected const PREDICTION_TABLE = 'cbb_predictions';

    protected const GAMES_TABLE = 'cbb_games';

    protected function additionalGradingUpdates(Model $prediction, float $actualSpread, float $actualTotal): array
    {
        $marketSpread = CbbBookmakerSpread::verifiedLine($prediction, $prediction->game);
        if ($marketSpread === null || ! is_numeric($prediction->predicted_spread)) {
            // A repair may only be filling a missing evaluation. Leave the original
            // ATS fields out of the update when we cannot verify the frozen line.
            if ($prediction->graded_at !== null && $prediction->ats_pick_result !== null) {
                return [];
            }

            return ['ats_pick_side' => null, 'ats_pick_result' => null, 'ats_pick_edge' => null];
        }

        $marketModelSpread = MarketSpread::bookmakerHomeLineToHomeMargin($marketSpread);
        $predictedSpread = (float) $prediction->predicted_spread;
        $pickSide = $predictedSpread > $marketModelSpread ? 'home' : 'away';
        $coverMargin = $pickSide === 'home'
            ? ($actualSpread - $marketModelSpread)
            : ((-$actualSpread) + $marketModelSpread);
        $result = abs($coverMargin) < 0.0001
            ? 'push'
            : ($coverMargin > 0 ? 'win' : 'loss');

        return [
            'ats_pick_side' => $pickSide,
            'ats_pick_result' => $result,
            'ats_pick_edge' => round(abs($predictedSpread - $marketModelSpread), 1),
        ];
    }
}
