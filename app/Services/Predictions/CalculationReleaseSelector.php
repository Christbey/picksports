<?php

namespace App\Services\Predictions;

use App\Exceptions\Predictions\PredictionLifecycleException;
use App\Models\CalculationRelease;
use App\Models\SportEvent;
use Carbon\CarbonImmutable;

class CalculationReleaseSelector
{
    public function select(
        SportEvent $event,
        string $phase,
        ?CarbonImmutable $effectiveAt = null,
    ): CalculationRelease {
        $effectiveAt = $effectiveAt ?? CarbonImmutable::now('UTC');

        $query = CalculationRelease::query()->useWritePdo()
            ->where('sport', $event->sport)
            ->where('phase', $phase)
            ->whereIn('status', ['approved', 'retired'])
            ->whereNull('invalidated_at')->whereNull('invalidated_at_utc');
        CalculationReleaseWindow::constrain($query, $effectiveAt);
        $releases = $query->orderByDesc('id')->get();

        if ($releases->count() !== 1) {
            throw new PredictionLifecycleException(sprintf(
                'Expected exactly one approved %s %s calculation release; found %d.',
                $event->sport,
                $phase,
                $releases->count(),
            ));
        }

        return $releases->sole();
    }
}
