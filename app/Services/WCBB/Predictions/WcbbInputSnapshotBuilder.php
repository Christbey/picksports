<?php

namespace App\Services\WCBB\Predictions;

use App\Actions\WCBB\GeneratePrediction;
use App\Application\Predictions\Data\CalculationReleaseData;
use App\Application\Predictions\Data\EventInputSnapshotData;
use App\Exceptions\Predictions\PredictionLifecycleException;
use App\Models\SportEvent;
use App\Models\WCBB\Game;
use App\Models\WCBB\PlayerInjury;
use App\Models\WCBB\TeamMetric;
use App\Services\Predictions\Basketball\BasketballInputSnapshotBuilder;
use App\Services\Predictions\Basketball\CollegeBasketballPregameEligibility;
use App\Services\Predictions\EstablishedModelTransport;
use App\Services\WCBB\WcbbMetricSourceEvidence;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

class WcbbInputSnapshotBuilder extends BasketballInputSnapshotBuilder
{
    private ?WcbbMetricSourceEvidence $metricEvidence = null;

    public function build(SportEvent $event, CalculationReleaseData $release): EventInputSnapshotData
    {
        $game = $event->wcbbGame()->with(['homeTeam', 'awayTeam'])->first();
        if ($game === null || ! app(CollegeBasketballPregameEligibility::class)->teamsAreKnown($game->homeTeam, $game->awayTeam)) {
            throw new PredictionLifecycleException('WCBB pregame forecasts require known teams; placeholder matchups remain held.');
        }

        $game->setRelation('sportEvent', $event);
        if (data_get($release->configuration, 'forecast.source') === WcbbFullModelReleaseDefinition::FORECAST_SOURCE
            && ! app(CollegeBasketballPregameEligibility::class)->identityMatches($game)) {
            throw new PredictionLifecycleException('WCBB canonical kickoff and neutral-site identity must match the linked game.');
        }

        $strict = app(WcbbTeamMetricPolicy::class)->strictRelease($release);
        $evidence = new WcbbMetricSourceEvidence;
        app(EstablishedModelTransport::class)->usingConfiguration(
            (array) data_get($release->configuration, 'forecast.configuration', []),
            fn () => $evidence->prime(collect([$game]), now()->toImmutable()),
        );
        $previous = $this->metricEvidence;
        $this->metricEvidence = $evidence;
        try {
            $snapshot = parent::build($event, $release);
            app(WcbbTeamMetricPolicy::class)->assertSnapshot($snapshot->inputs,
                (bool) data_get($release->configuration, 'inputs.use_previous_season_metrics_fallback', false),
                $strict);

            return app(EstablishedModelTransport::class)->capture(
                $snapshot, $release, 'wcbb', WcbbFullModelReleaseDefinition::INPUT_SCHEMA_VERSION,
                WcbbFullModelReleaseDefinition::FORECAST_SOURCE, WcbbFullModelReleaseDefinition::configurationKeys(),
                function () use ($game, $strict, $evidence): ?array {
                    $generator = app(GeneratePrediction::class);

                    return $generator->usingSourceEvidence($evidence, fn () => $generator->usingSeasonMetricPolicy(
                        $strict,
                        fn () => $generator->previewForCanonical($game),
                    ));
                },
            );
        } finally {
            $this->metricEvidence = $previous;
        }
    }

    protected function metricFor(
        Model $game,
        Model $team,
        CarbonImmutable $capturedAt,
        CarbonImmutable $cutoffAt,
        CalculationReleaseData $release,
    ): ?Model {
        $generator = app(GeneratePrediction::class);
        $evidence = $this->metricEvidence ?? new WcbbMetricSourceEvidence;
        $strict = app(WcbbTeamMetricPolicy::class)->strictRelease($release);
        if ($strict) {
            $metric = app(EstablishedModelTransport::class)->usingConfiguration(
                (array) data_get($release->configuration, 'forecast.configuration', []),
                fn () => $generator->usingSourceEvidence($evidence, fn () => $generator->strictMetricForGameSeason(
                    (int) $team->getKey(), (int) $game->season, $capturedAt,
                    $capturedAt->min($cutoffAt)->toDateString(),
                )),
            );
        } elseif (data_get($release->configuration, 'inputs.recover_invalid_team_metrics') === true) {
            $metric = app(EstablishedModelTransport::class)->usingConfiguration(
                (array) data_get($release->configuration, 'forecast.configuration', []),
                fn () => $generator->usingSourceEvidence($evidence, fn () => $generator->metricWithPreviousSeasonFallback(
                    (int) $team->getKey(), (int) $game->season, $capturedAt, $game->game_date->toDateString(),
                )),
            );
        } else {
            $metric = parent::metricFor($game, $team, $capturedAt, $cutoffAt, $release);
        }
        if ($metric !== null) {
            app(WcbbTeamMetricPolicy::class)->assertMetrics($metric->getAttributes(),
                (int) $team->getKey() === (int) $game->home_team_id ? 'home' : 'away');
        }

        return $metric;
    }

    protected function additionalInputs(
        SportEvent $event,
        Model $game,
        CarbonImmutable $capturedAt,
        CarbonImmutable $cutoffAt,
        CalculationReleaseData $release,
    ): array {
        return ['pregame_market' => app(WcbbPregameSpread::class)->capture($game, $capturedAt, $cutoffAt)];
    }

    protected function sport(): string
    {
        return 'wcbb';
    }

    protected function inputSchemaVersion(): string
    {
        return WcbbCalculationReleaseDefinition::INPUT_SCHEMA_VERSION;
    }

    protected function gameRelation(): string
    {
        return 'wcbbGame';
    }

    /** @return class-string<Model> */
    protected function gameModel(): string
    {
        return Game::class;
    }

    /** @return class-string<Model> */
    protected function teamMetricModel(): string
    {
        return TeamMetric::class;
    }

    /** @return class-string<Model> */
    protected function playerInjuryModel(): string
    {
        return PlayerInjury::class;
    }

    protected function teamMetricsUseSeasonType(): bool
    {
        return false;
    }
}
