<?php

namespace App\Services\WCBB\Predictions;

use App\Application\Predictions\Data\CalculationReleaseData;
use App\Models\SportEvent;
use App\Models\WCBB\Game;
use App\Models\WCBB\PlayerInjury;
use App\Models\WCBB\TeamMetric;
use App\Services\Predictions\Basketball\BasketballInputSnapshotBuilder;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

class WcbbInputSnapshotBuilder extends BasketballInputSnapshotBuilder
{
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
