<?php

namespace App\Services\WCBB\Predictions;

use App\Actions\WCBB\GeneratePrediction;
use App\Application\Predictions\Data\CalculationReleaseData;
use App\Exceptions\Predictions\PredictionLifecycleException;
use App\Models\CalculationRelease;
use App\Models\WCBB\Game;
use App\Models\WCBB\TeamMetric;
use App\Services\Predictions\EstablishedModelTransport;
use App\Services\WCBB\WcbbMetricSourceEvidence;
use Closure;
use Illuminate\Support\Collection;

class WcbbPregameInputReadiness
{
    /** @return array<int, array{holds: array, metrics: array{home: ?TeamMetric, away: ?TeamMetric}}> */
    public function forGames(Collection $games, ?CalculationRelease $release = null): array
    {
        return $this->withinRelease($release,
            function (GeneratePrediction $generator) use ($games): array {
                $evidence = new WcbbMetricSourceEvidence;
                $evidence->prime($games, now()->toImmutable());

                return $generator->usingSourceEvidence($evidence, function () use ($games, $generator): array {
                    $results = [];
                    foreach ($games as $game) {
                        $metrics = $generator->selectedMetricsForGame($game);
                        $holds = $generator->metricInputHolds($game, $metrics);
                        $results[$game->id] = ['holds' => $holds, 'metrics' => $metrics];
                    }

                    return $results;
                });
            },
        );
    }

    /** @return array{home: ?TeamMetric, away: ?TeamMetric} */
    public function metrics(Game $game, ?CalculationRelease $release = null): array
    {
        return $this->withinRelease($release,
            fn (GeneratePrediction $generator) => $generator->selectedMetricsForGame($game),
        );
    }

    /** @return list<array{side: string, metric_id: ?int, reason: string}> */
    public function holds(Game $game, ?CalculationRelease $release = null): array
    {
        return $this->withinRelease($release,
            fn (GeneratePrediction $generator) => $generator->metricInputHolds($game),
        );
    }

    private function withinRelease(?CalculationRelease $release, Closure $callback): mixed
    {
        $generator = app(GeneratePrediction::class);
        $strict = $release === null;
        if ($release !== null && (data_get($release->configuration, 'inputs.team_metric_policy') !== null
            || $release->semantic_version === WcbbSeasonMetricReleaseDefinition::SEMANTIC_VERSION)) {
            foreach (['public_id', 'sport', 'phase', 'calculator_name', 'release_type', 'semantic_version',
                'code_revision', 'configuration_hash', 'input_schema_version'] as $field) {
                $value = $release->getAttribute($field);
                if (! $release->exists || ! is_string($value) || trim($value) === '') {
                    throw new PredictionLifecycleException('Prospective WCBB readiness requires a complete stored release identity.');
                }
            }
            $strict = app(WcbbTeamMetricPolicy::class)->strictRelease(CalculationReleaseData::fromModel($release));
        }

        return app(EstablishedModelTransport::class)->usingConfiguration(
            (array) data_get($release?->configuration, 'forecast.configuration', []),
            fn () => $generator->usingSeasonMetricPolicy($strict,
                fn () => $callback($generator)),
        );
    }
}
