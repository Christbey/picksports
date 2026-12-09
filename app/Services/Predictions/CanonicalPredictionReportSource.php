<?php

namespace App\Services\Predictions;

use App\DataTransferObjects\ESPN\GameData;
use App\Services\Api\V2\CanonicalSportPredictionQuery;
use App\Services\CBB\Predictions\CbbEvaluationIdentityAdjudication;
use App\Services\Predictions\Basketball\BasketballBacktestForecastSource;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use InvalidArgumentException;

class CanonicalPredictionReportSource
{
    public function resolve(string $sport, string $source, ?string $forecastSource = null): string
    {
        if ($forecastSource !== null) {
            if ($source !== 'selected' && $source !== $forecastSource) {
                throw new InvalidArgumentException('Source options must agree when both are supplied.');
            }
            if (! in_array($forecastSource, ['legacy', 'canonical'], true)) {
                throw new InvalidArgumentException('Forecast source must be canonical or legacy.');
            }
            $source = $forecastSource;
        }
        if (! in_array($source, ['selected', 'legacy', 'canonical'], true)) {
            throw new InvalidArgumentException('Source must be selected, legacy, or canonical.');
        }

        return $source === 'selected'
            ? app(BasketballBacktestForecastSource::class)->name($sport)
            : $source;
    }

    /** Retain deployed frozen-input and timestamp admission before adding current-grade admission. */
    public function evaluatedForecasts(string $sport, ?int $season, ?int $seasonType = null): Collection
    {
        $evaluated = $this->currentEvaluatedQuery($sport, $season)->reorder()->select('predictions.id')
            ->withOnly(['latestEvaluation' => fn ($query) => $query->select([
                'prediction_evaluations.id', 'prediction_evaluations.canonical_prediction_id',
                'prediction_evaluations.sport_event_result_id', 'prediction_evaluations.evaluation_revision',
                'prediction_evaluations.errors',
            ]), 'latestEvaluation.eventResult:id,home_score,away_score'])->get()->keyBy('id');

        return app(BasketballBacktestForecastSource::class)->forFinalGames($sport, $season, $seasonType)
            ->filter(fn (object $row): bool => $evaluated->has($row->canonical_prediction_id))
            ->map(fn (object $row): object => (object) [...get_object_vars($row),
                'evaluation' => $evaluated->get($row->canonical_prediction_id)->latestEvaluation])->values();
    }

    /** Current official result and scoring admission shared by reports and cutover readiness. */
    public function currentEvaluatedQuery(string $sport, ?int $season): Builder
    {
        return app(CanonicalSportPredictionQuery::class)->queryForSport($sport, $season === null ? [] : ['season' => $season])
            ->whereIn($sport.'_games.status', GameData::finalStatuses())
            ->whereNotNull($sport.'_games.home_score')->whereNotNull($sport.'_games.away_score')
            ->whereHas('latestEvaluation', fn ($evaluation) => $evaluation
                ->where('scoring_version', $sport === 'cbb'
                    ? CanonicalPredictionEvaluator::CBB_MARKET_SCORING_VERSION
                    : CanonicalPredictionEvaluator::SCORING_VERSION)
                ->whereHas('eventResult', fn ($result) => $result->where('status', 'official')
                    ->whereColumn('sport_event_results.home_score', $sport.'_games.home_score')
                    ->whereColumn('sport_event_results.away_score', $sport.'_games.away_score')
                    ->when($sport === 'cbb', fn ($current) => $current
                        ->where(function ($cases): void {
                            $cases->whereNotIn('sport_event_results.sport_event_id', app(CbbEvaluationIdentityAdjudication::class)->equivalentEventIds())
                                ->orWhere(function ($case): void {
                                    app(CbbEvaluationIdentityAdjudication::class)->constrainEvaluationResult($case);
                                });
                        }))));
    }

    /** Preserve the existing report cohort while requiring selected current evaluations. */
    public function withCurrentEvaluationReadiness(string $sport, ?int $season, array $report): array
    {
        $cutoverStartedAt = ($report['cutover_started_at'] ?? null) === null
            ? null : CarbonImmutable::parse($report['cutover_started_at']);
        $required = app(CanonicalSportPredictionQuery::class)->queryForSport($sport, $season === null ? [] : ['season' => $season])
            ->where($sport.'_games.status', 'STATUS_FINAL')
            ->whereNotNull($sport.'_games.home_score')->whereNotNull($sport.'_games.away_score')
            ->when($cutoverStartedAt !== null, fn ($query) => $query
                ->where('sport_events.starts_at', '>=', $cutoverStartedAt))
            ->pluck('predictions.sport_event_id')->unique()->values();
        $current = $this->currentEvaluatedQuery($sport, $season)
            ->whereIn('predictions.sport_event_id', $required)
            ->pluck('predictions.sport_event_id')->unique()->values();
        $missing = $required->diff($current)->count();

        $report['current_evaluation_required_event_count'] = $required->count();
        $report['current_evaluated_final_event_count'] = $current->count();
        $report['missing_current_evaluation_count'] = $missing;
        $report['ready_for_cutover'] = $report['ready_for_cutover'] && $missing === 0;
        if ($missing > 0) {
            $report['readiness_blockers'] = array_values(array_unique([...($report['readiness_blockers'] ?? []), 'missing_current_evaluations']));
            $report['read_transport_ready'] = false;
            $report['next_action'] = 'Evaluate the selected safe final forecasts against current official results and scoring version, then rerun this report.';
        }

        return $report;
    }
}
