<?php

namespace App\Services\Predictions;

use App\Exceptions\Predictions\PredictionLifecycleException;
use App\Models\CanonicalPrediction;
use App\Models\PredictionEvaluation;
use App\Models\PredictionMarket;
use App\Models\SportEvent;
use App\Models\SportEventResult;
use App\Services\CBB\Predictions\CbbEvaluationIdentityAdjudication;
use App\Services\CBB\Predictions\CbbForecastResultIdentity;
use App\Services\CBB\Predictions\CbbPregameMarketSnapshot;
use App\Services\CFB\Predictions\CfbCandidateReview;
use App\Services\CFB\Predictions\CfbForecastCandidates;
use App\Services\NFL\Predictions\NflCanonicalForecastSources;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class CanonicalPredictionEvaluator
{
    public const SCORING_VERSION = 'canonical-v1';

    public const CFB_MARKET_SCORING_VERSION = 'canonical-cfb-candidates-v1';

    public const NFL_MARKET_SCORING_VERSION = 'canonical-nfl-market-v2';

    public const CBB_MARKET_SCORING_VERSION = 'canonical-cbb-market-v2';

    public function __construct(private readonly CanonicalPayloadHasher $hasher) {}

    public function evaluate(
        CanonicalPrediction $prediction,
        SportEventResult $result,
    ): PredictionEvaluation {
        if ($prediction->sport_event_id !== $result->sport_event_id) {
            throw new PredictionLifecycleException('Prediction and result must belong to the same canonical event.');
        }

        if (! in_array($prediction->publication_state, ['published', 'superseded'], true)
            || $prediction->published_at === null) {
            throw new PredictionLifecycleException('Only published canonical prediction revisions can be evaluated.');
        }

        return DB::transaction(function () use ($prediction, $result): PredictionEvaluation {
            // Serialize with result correction and publication, using current reads
            // even when the caller already opened a REPEATABLE READ snapshot.
            SportEvent::query()->lockForUpdate()->findOrFail($prediction->sport_event_id);
            $prediction = CanonicalPrediction::query()->lockForUpdate()->findOrFail($prediction->getKey());
            $result = SportEventResult::query()->lockForUpdate()->findOrFail($result->getKey());
            $latestResult = SportEventResult::query()
                ->where('sport_event_id', $prediction->sport_event_id)
                ->orderByDesc('revision')->lockForUpdate()->first();

            if ($result->sport_event_id !== $prediction->sport_event_id
                || $latestResult === null || ! $latestResult->is($result)) {
                throw new PredictionLifecycleException('Cannot evaluate a superseded result as the current result.');
            }
            if ($result->status !== 'official') {
                throw new PredictionLifecycleException('Canonical evaluation requires an official result.');
            }
            if (! in_array($prediction->publication_state, ['published', 'superseded'], true)
                || $prediction->published_at === null) {
                throw new PredictionLifecycleException('Only published canonical prediction revisions can be evaluated.');
            }

            $prediction->loadMissing('markets', 'calculationRun.inputSnapshot');
            $metrics = $this->score($prediction, $result);
            $scoringVersion = $this->scoringVersion($prediction);
            $evaluationHash = $this->hasher->hash([
                'prediction' => $prediction->public_id,
                'prediction_output' => $prediction->output_hash,
                'result' => $result->result_hash,
                'scoring_version' => $scoringVersion,
                ...($prediction->sport === 'cfb' ? ['cfb_comparison' => $metrics['market_comparison']['cfb_comparison']] : []),
                ...isset($metrics['market_comparison']['identity_adjudication']) ? ['identity_adjudication' => $metrics['market_comparison']['identity_adjudication']] : [],
            ]);

            $existing = PredictionEvaluation::query()
                ->where('evaluation_hash', $evaluationHash)
                ->lockForUpdate()->first();

            if ($existing !== null) {
                $this->sealCbbIdentity($prediction, $result, $metrics);
                if (isset($metrics['market_comparison']['identity_adjudication'])) {
                    $this->sealAdjudicatedEvaluation($existing);
                }

                return $existing;
            }

            $latest = PredictionEvaluation::query()
                ->where('canonical_prediction_id', $prediction->getKey())
                ->orderByDesc('evaluation_revision')
                ->lockForUpdate()->first();

            $evaluation = PredictionEvaluation::query()->create([
                'canonical_prediction_id' => $prediction->getKey(),
                'sport_event_id' => $prediction->sport_event_id,
                'sport_event_result_id' => $result->getKey(),
                'evaluation_revision' => ($latest?->evaluation_revision ?? 0) + 1,
                'supersedes_prediction_evaluation_id' => $latest?->getKey(),
                'sport' => $prediction->sport,
                'prediction_phase' => $prediction->phase,
                'scoring_version' => $scoringVersion,
                'evaluation_hash' => $evaluationHash,
                'prediction_table' => null,
                'prediction_id' => null,
                'game_id' => null,
                'model_version' => $prediction->model_version,
                'feature_version' => $prediction->feature_version,
                'blend_version' => $prediction->blend_version,
                'actuals' => $metrics['actuals'],
                'errors' => $metrics['errors'],
                'market_comparison' => $metrics['market_comparison'],
                'evaluated_at' => now(),
            ]);
            $this->sealCbbIdentity($prediction, $result, $metrics);
            if (isset($metrics['market_comparison']['identity_adjudication'])) {
                $this->sealAdjudicatedEvaluation($evaluation);
            }

            return $evaluation;
        });
    }

    public function hasCurrentEvaluation(CanonicalPrediction $prediction, SportEventResult $result): bool
    {
        return $this->currentEvaluationPredictionIds(collect([$prediction]), collect([$result]))->contains($prediction->getKey());
    }

    /** @return Collection<int, int> */
    public function currentEvaluationPredictionIds(Collection $predictions, Collection $results): Collection
    {
        if ($predictions->isEmpty() || $results->isEmpty()) {
            return collect();
        }
        $nfl = $predictions->filter(fn ($prediction) => $prediction->sport === 'nfl');
        (new \Illuminate\Database\Eloquent\Collection($nfl->all()))->loadMissing('calculationRun.inputSnapshot');
        $evaluations = PredictionEvaluation::query()->whereIn('canonical_prediction_id', $predictions->pluck('id'))
            ->whereIn('sport_event_result_id', $results->pluck('id'))
            ->get(['canonical_prediction_id', 'sport_event_result_id', 'scoring_version', 'market_comparison'])
            ->keyBy(fn ($evaluation) => $evaluation->canonical_prediction_id.':'.$evaluation->sport_event_result_id.':'.$evaluation->scoring_version);
        $byEvent = $results->keyBy('sport_event_id');

        return $predictions->filter(function ($prediction) use ($evaluations, $byEvent): bool {
            $result = $byEvent->get($prediction->sport_event_id);

            if ($result === null || ! $evaluations->has($prediction->id.':'.$result->id.':'.$this->scoringVersion($prediction))) {
                return false;
            }
            if ($prediction->sport === 'cbb') {
                try {
                    $identity = app(CbbForecastResultIdentity::class)->scores($prediction, $result);
                    $proof = $identity['identity_adjudication'] ?? null;
                    $evaluation = $evaluations->get($prediction->id.':'.$result->id.':'.$this->scoringVersion($prediction));
                    if ($proof !== null && $this->hasher->hash($proof) !== $this->hasher->hash($evaluation->market_comparison['identity_adjudication'] ?? [])) {
                        return false;
                    }
                } catch (\Throwable) {
                    return false;
                }
            }

            return true;
        })->pluck('id')->values();
    }

    /** Callback-free final new-grade barrier; exact types/list order, unordered JSON object keys only. */
    private function sealAdjudicatedEvaluation(PredictionEvaluation $evaluation): void
    {
        $c = $evaluation->getConnection();
        $pdo = $c->getRawPdo();
        if (! $pdo instanceof \PDO || ! $pdo->inTransaction() || $c->transactionLevel() < 1
            || ($c->getRawReadPdo() !== null && $c->getRawReadPdo() !== $pdo)) {
            throw new PredictionLifecycleException('Adjudicated evaluation owner changed.');
        }
        $q = $pdo->prepare('SELECT * FROM prediction_evaluations WHERE id=? LIMIT 2');
        $q->execute([$evaluation->id]);
        $rows = $q->fetchAll(\PDO::FETCH_ASSOC);
        $expected = $evaluation->getRawOriginal();
        if (count($rows) !== 1 || array_diff_key($rows[0], $expected) !== []) {
            throw new PredictionLifecycleException('Adjudicated evaluation row shape changed.');
        }
        foreach ($expected as $field => $value) {
            $actual = $rows[0][$field] ?? null;
            if (in_array($field, ['actuals', 'errors', 'market_comparison'], true)) {
                $value = $this->storedEvaluationJson($value);
                $actual = $this->storedEvaluationJson($actual);
            }
            if ($actual !== $value) {
                throw new PredictionLifecycleException('Adjudicated evaluation postimage changed.');
            }
        }
    }

    private function storedEvaluationJson(?string $value): string
    {
        $sort = function ($v, int $depth = 0) use (&$sort) {
            if ($depth > 64) {
                throw new PredictionLifecycleException('Evaluation JSON depth exceeded.');
            }
            if ($v instanceof \stdClass) {
                $properties = get_object_vars($v);
                ksort($properties, SORT_STRING);
                $v = new \stdClass;
                foreach ($properties as $key => $child) {
                    $v->{$key} = $sort($child, $depth + 1);
                }
            } elseif (is_array($v)) {
                $v = array_map(fn ($child) => $sort($child, $depth + 1), $v);
            }

            return $v;
        };

        return serialize($sort($value === null ? null : json_decode($value, false, 64, JSON_THROW_ON_ERROR)));
    }

    private function sealCbbIdentity(CanonicalPrediction $prediction, SportEventResult $result, array $metrics): void
    {
        $expected = $metrics['market_comparison']['identity_adjudication'] ?? null;
        if ($expected !== null) {
            $actual = app(CbbEvaluationIdentityAdjudication::class)->equivalent($prediction, $result, true);
            if ($actual !== $expected) {
                throw new PredictionLifecycleException('Evaluation identity authority changed before commit.');
            }
        }
    }

    /** @return array{actuals:array<string,mixed>,errors:array<string,mixed>,market_comparison:array<string,mixed>} */
    private function score(CanonicalPrediction $prediction, SportEventResult $result): array
    {
        $identity = $prediction->sport === 'cbb'
            ? app(CbbForecastResultIdentity::class)->scores($prediction, $result, true)
            : ['home_score' => $result->home_score, 'away_score' => $result->away_score];
        $homeScore = $identity['home_score'];
        $awayScore = $identity['away_score'];
        $homeMoneyline = $this->market($prediction, 'moneyline', 'home');
        $homeSpread = $this->market($prediction, 'spread', 'home');
        $total = $this->market($prediction, 'total', 'combined');
        $spreadConvention = data_get($prediction->output_metadata, 'market_conventions.spread');

        if ($spreadConvention !== 'sportsbook_home_line') {
            throw new PredictionLifecycleException('Canonical evaluation requires the sportsbook home-line spread convention.');
        }

        $homeWinProbability = $this->requiredNumber($homeMoneyline->probability, 'home moneyline probability');
        $homeLine = $this->requiredNumber($homeSpread->projected_line, 'home spread line');
        $predictedTotal = $this->requiredNumber($total->projected_line, 'predicted total');

        $boundaryCollegeBasketballProbability = in_array($prediction->sport, ['cbb', 'wcbb'], true)
            && in_array($homeWinProbability, [0.0, 1.0], true);
        if (($homeWinProbability <= 0 || $homeWinProbability >= 1) && ! $boundaryCollegeBasketballProbability) {
            throw new PredictionLifecycleException('Home moneyline probability must be strictly between zero and one.');
        }

        $actualHomeMargin = $homeScore - $awayScore;

        if ($actualHomeMargin === 0 && $prediction->sport !== 'nfl') {
            throw new PredictionLifecycleException('Canonical winner evaluation does not support tied final results.');
        }

        $actualTotal = $homeScore + $awayScore;
        $actualHomeWin = $actualHomeMargin === 0 ? null : ($actualHomeMargin > 0 ? 1.0 : 0.0);
        $predictedHomeMargin = -$homeLine;
        $spreadSignedError = $actualHomeMargin - $predictedHomeMargin;
        $totalSignedError = $actualTotal - $predictedTotal;

        $marketComparison = [
            'home_win_probability' => round($homeWinProbability, 6),
            'home_spread_line' => round($homeLine, 4),
            'predicted_total' => round($predictedTotal, 4),
            'spread_convention' => $spreadConvention,
            ...(($sources = app(NflCanonicalForecastSources::class)->forPrediction($prediction)) === null ? [] : ['forecast_sources' => $sources]),
        ];

        if (in_array($prediction->sport, ['nfl', 'cbb'], true)) {
            $marketComparison['pregame_market'] = $this->pregameMarketComparison(
                $prediction,
                $actualHomeMargin,
                $actualTotal,
                $predictedHomeMargin,
                $predictedTotal,
            );
        }

        if ($prediction->sport === 'cfb') {
            $suite = app(CfbCandidateReview::class)->suite($prediction);
            $marketComparison['cfb_comparison'] = ['version' => CfbForecastCandidates::VERSION,
                'status' => $suite['status'], 'market' => $suite['market'],
                'grades' => app(CfbForecastCandidates::class)->grade($suite, $homeScore, $awayScore),
                'approval_status' => 'tracking_only'];
        }

        if (isset($identity['identity_adjudication'])) {
            $marketComparison['identity_adjudication'] = $identity['identity_adjudication'];
        }

        $teamErrors = [];
        foreach (['home' => $homeScore, 'away' => $awayScore] as $side => $score) {
            $market = $prediction->markets->first(fn ($m) => $m->market_type === 'team_total' && $m->selection === $side);
            if ($market && is_numeric($market->projected_line)) {
                $teamErrors[$side] = [
                    'predicted' => (float) $market->projected_line, 'actual' => $score,
                    'signed_error' => $score - (float) $market->projected_line,
                    'absolute_error' => abs($score - (float) $market->projected_line)];
            }
        }

        return [
            'actuals' => [
                ...($prediction->sport === 'cbb' ? ['home_team_id' => $identity['home_team_id'], 'away_team_id' => $identity['away_team_id'],
                    ...isset($identity['identity_adjudication']) ? ['actual_home_team_id' => $identity['actual_home_team_id'], 'actual_away_team_id' => $identity['actual_away_team_id']] : []] : []),
                'home_score' => $homeScore,
                'away_score' => $awayScore,
                'home_margin' => $actualHomeMargin,
                'total_points' => $actualTotal,
                'winner' => $actualHomeWin === null ? 'tie' : ($actualHomeWin === 1.0 ? 'home' : 'away'),
            ],
            'errors' => [
                ...($teamErrors ? ['team_totals' => $teamErrors] : []),
                'winner_correct' => $actualHomeWin === null ? null : ($homeWinProbability >= 0.5) === ($actualHomeWin === 1.0),
                'brier_score' => $actualHomeWin === null ? null : round(($homeWinProbability - $actualHomeWin) ** 2, 8),
                ...($boundaryCollegeBasketballProbability ? ['probability_metric_status' => 'boundary_probability_log_loss_unavailable'] : []),
                'log_loss' => $actualHomeWin === null || $boundaryCollegeBasketballProbability ? null : round(-(($actualHomeWin * log($homeWinProbability))
                    + ((1 - $actualHomeWin) * log(1 - $homeWinProbability))), 8),
                'predicted_home_margin' => round($predictedHomeMargin, 4),
                'home_margin_signed_error' => round($spreadSignedError, 4),
                'spread_absolute_error' => round(abs($spreadSignedError), 4),
                'predicted_total' => round($predictedTotal, 4),
                'total_signed_error' => round($totalSignedError, 4),
                'total_absolute_error' => round(abs($totalSignedError), 4),
            ],
            'market_comparison' => $marketComparison,
        ];
    }

    private function scoringVersion(CanonicalPrediction $prediction): string
    {
        if ($prediction->sport === 'cfb') {
            return self::CFB_MARKET_SCORING_VERSION;
        }

        if ($prediction->sport === 'cbb') {
            return self::CBB_MARKET_SCORING_VERSION;
        }

        return $prediction->sport === 'nfl'
            && data_get($prediction->calculationRun?->inputSnapshot?->inputs, 'pregame_market.available') === true
                ? self::NFL_MARKET_SCORING_VERSION
                : self::SCORING_VERSION;
    }

    /** @return array<string, mixed> */
    private function pregameMarketComparison(
        CanonicalPrediction $prediction,
        int $actualHomeMargin,
        int $actualTotal,
        float $predictedHomeMargin,
        float $predictedTotal,
    ): array {
        $snapshot = (array) data_get(
            $prediction->calculationRun?->inputSnapshot?->inputs,
            'pregame_market',
            [],
        );
        if ($prediction->sport === 'cbb' && ! array_key_exists('pregame_market', (array) $prediction->calculationRun?->inputSnapshot?->inputs)) {
            $prediction->loadMissing('sportEvent.cbbGame');
            $game = $prediction->sportEvent?->cbbGame;
            if ($game !== null && $prediction->generated_at !== null && $prediction->sportEvent?->starts_at !== null) {
                $snapshot = app(CbbPregameMarketSnapshot::class)->capture(
                    $game, $prediction->generated_at, $prediction->sportEvent->starts_at->toImmutable(),
                );
                $snapshot['evidence_origin'] = 'archived_quotes_known_at_forecast';
            }
        }
        $spread = (array) data_get($snapshot, 'consensus.spread', []);
        $total = (array) data_get($snapshot, 'consensus.total', []);
        $marketHomeLine = $this->optionalNumber($spread['line'] ?? null);
        $marketAwayLine = $this->optionalNumber(data_get($spread, 'opposite_quote.line'));
        $marketTotal = $this->optionalNumber($total['line'] ?? null);
        $spreadEdge = $marketHomeLine === null
            ? null
            : $predictedHomeMargin - (-$marketHomeLine);
        $spreadSide = $spreadEdge === null || abs($spreadEdge) < 0.000001
            ? null
            : ($spreadEdge > 0 ? 'home' : 'away');
        $spreadSelectionLine = match ($spreadSide) {
            'home' => $marketHomeLine,
            'away' => $marketAwayLine ?? ($marketHomeLine === null ? null : -$marketHomeLine),
            default => null,
        };
        $spreadResultValue = match ($spreadSide) {
            'home' => $spreadSelectionLine === null ? null : $actualHomeMargin + $spreadSelectionLine,
            'away' => $spreadSelectionLine === null ? null : -$actualHomeMargin + $spreadSelectionLine,
            default => null,
        };
        $totalEdge = $marketTotal === null ? null : $predictedTotal - $marketTotal;
        $totalSide = $totalEdge === null || abs($totalEdge) < 0.000001
            ? null
            : ($totalEdge > 0 ? 'over' : 'under');
        $totalResultValue = match ($totalSide) {
            'over' => $marketTotal === null ? null : $actualTotal - $marketTotal,
            'under' => $marketTotal === null ? null : $marketTotal - $actualTotal,
            default => null,
        };

        return [
            'available' => ($snapshot['available'] ?? false) === true,
            ...($prediction->sport === 'cbb' ? ['consensus' => $snapshot['consensus'] ?? [], 'quotes' => $snapshot['quotes'] ?? [], 'evidence_origin' => $snapshot['evidence_origin'] ?? 'frozen_input_snapshot', 'market_coverage' => $snapshot['market_coverage'] ?? []] : []),
            'source' => $snapshot['source'] ?? null,
            'event_input_snapshot_id' => $prediction->calculationRun?->inputSnapshot?->public_id,
            'game_odds_snapshot_id' => $snapshot['game_odds_snapshot_id'] ?? null,
            'captured_at' => $snapshot['captured_at'] ?? null,
            'spread' => [
                'market_home_line' => $marketHomeLine,
                'model_home_margin' => round($predictedHomeMargin, 4),
                ...($prediction->sport === 'cbb' ? ['selection_price' => $spreadSide === 'home' ? ($spread['price'] ?? null) : ($spreadSide === 'away' ? data_get($spread, 'opposite_quote.price') : null)] : []),
                'edge_points' => $spreadEdge === null ? null : round($spreadEdge, 4),
                'selection' => $spreadSide,
                'selection_line' => $spreadSelectionLine,
                'result_value' => $spreadResultValue,
                'result' => $this->grade($spreadResultValue),
                'market_quote_id' => $spread['market_quote_id'] ?? null,
                'quote_hash' => $spread['quote_hash'] ?? null,
            ],
            'total' => [
                'market_line' => $marketTotal,
                'model_total' => round($predictedTotal, 4),
                ...($prediction->sport === 'cbb' ? ['selection_price' => $totalSide === 'over' ? ($total['price'] ?? null) : ($totalSide === 'under' ? data_get($total, 'opposite_quote.price') : null)] : []),
                'edge_points' => $totalEdge === null ? null : round($totalEdge, 4),
                'selection' => $totalSide,
                'result_value' => $totalResultValue,
                'result' => $this->grade($totalResultValue),
                'market_quote_id' => $total['market_quote_id'] ?? null,
                'quote_hash' => $total['quote_hash'] ?? null,
            ],
        ];
    }

    private function grade(?float $resultValue): ?string
    {
        if ($resultValue === null) {
            return null;
        }

        return match (true) {
            abs($resultValue) < 0.000001 => 'push',
            $resultValue > 0 => 'win',
            default => 'loss',
        };
    }

    private function optionalNumber(mixed $value): ?float
    {
        return is_numeric($value) ? (float) $value : null;
    }

    private function market(CanonicalPrediction $prediction, string $type, string $selection): PredictionMarket
    {
        $markets = $prediction->markets
            ->where('market_type', $type)
            ->where('selection', $selection);

        if ($markets->count() !== 1) {
            throw new PredictionLifecycleException("Canonical evaluation requires exactly one {$type}:{$selection} market.");
        }

        return $markets->first();
    }

    private function requiredNumber(mixed $value, string $field): float
    {
        if (! is_numeric($value)) {
            throw new PredictionLifecycleException("Canonical evaluation requires a numeric {$field}.");
        }

        return (float) $value;
    }
}
