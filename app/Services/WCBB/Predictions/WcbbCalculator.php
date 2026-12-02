<?php

namespace App\Services\WCBB\Predictions;

use App\Application\Predictions\Data\CalculationReleaseData;
use App\Application\Predictions\Data\EventInputSnapshotData;
use App\Application\Predictions\Data\PredictionOutput;
use App\Services\Predictions\Basketball\CanonicalBasketballCalculator;
use App\Services\Predictions\EstablishedModelTransport;

class WcbbCalculator extends CanonicalBasketballCalculator
{
    public function calculate(EventInputSnapshotData $snapshot, CalculationReleaseData $release): PredictionOutput
    {
        if (app(WcbbTeamMetricPolicy::class)->strictRelease($release)) {
            app(WcbbTeamMetricPolicy::class)->assertSnapshot($snapshot->inputs,
                (bool) data_get($release->configuration, 'inputs.use_previous_season_metrics_fallback', false));
        }

        $source = data_get($release->configuration, 'forecast.source');
        if ($source === null) {
            return parent::calculate($snapshot, $release);
        }

        return app(EstablishedModelTransport::class)->calculate(
            $snapshot, $release, 'wcbb', WcbbFullModelReleaseDefinition::INPUT_SCHEMA_VERSION, WcbbFullModelReleaseDefinition::FORECAST_SOURCE,
        );
    }

    protected function expectedSport(): string
    {
        return 'wcbb';
    }

    protected function expectedInputSchemaVersion(): string
    {
        return WcbbCalculationReleaseDefinition::INPUT_SCHEMA_VERSION;
    }
}
