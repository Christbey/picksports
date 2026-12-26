<?php

namespace App\Actions\CBB;

use App\Actions\Sports\AbstractCollegeBasketballPredictionGenerator;
use App\Exceptions\EloAdmissionRefused;
use App\Models\CBB\Game;
use App\Models\CBB\Prediction;
use App\Models\CBB\Team;
use App\Models\CBB\TeamMetric;
use App\Models\CBB\TeamStat;
use App\Models\SportEvent;
use App\Services\CBB\CbbDataQuality;
use App\Services\CBB\CbbPregameEligibility;
use App\Services\CBB\CbbScoreMarginRatings;
use App\Services\CBB\CbbSeasonInitializer;
use App\Services\CBB\CbbSeasonInputs;
use App\Services\Predictions\PredictionDeliverySource;
use App\Services\Sports\Elo\EloAdmissionMode;
use App\Services\Sports\SportsDateWindowService;
use App\Support\Odds\CbbBookmakerSpread;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use LogicException;

class GeneratePrediction extends AbstractCollegeBasketballPredictionGenerator
{
    private ?array $bookmakerSpread = null;

    protected const SPORT_KEY = 'cbb';

    protected const TEAM_METRIC_MODEL = TeamMetric::class;

    protected const PREDICTION_MODEL = Prediction::class;

    protected const GAME_MODEL = Game::class;

    protected const TEAM_STAT_MODEL = TeamStat::class;

    protected const MODEL_VERSION = 'cbb-season-v2';

    private array $seasonEvidence = [];

    public function execute(Model $game, bool $dispatchNarratives = true): ?Model
    {
        app(PredictionDeliverySource::class)->assertLegacyWriterAvailable('cbb');
        if (! $game instanceof Game) {
            throw new EloAdmissionRefused('cbb_prediction_source_identity_invalid', [], []);
        }
        $connection = $game->getConnection();
        $pdo = $connection->getPdo();
        if ($connection->transactionLevel() !== 0 || $pdo->inTransaction()) {
            throw new EloAdmissionRefused('elo_input_requires_standalone_capture_before_any_source_lock', [], []);
        }
        foreach ([new Game, new Team, new SportEvent] as $model) {
            if ($model->getConnection() !== $connection || $connection->getPdo() !== $pdo) {
                throw new EloAdmissionRefused('cbb_prediction_connection_changed_during_preview', [], []);
            }
        }
        $this->participantIds($game);
        $start = $game->sportEvent?->starts_at ?? app(SportsDateWindowService::class)->gameDateTimeUtc($game->getRawOriginal('game_date'), $game->game_time);
        if (! ctype_digit((string) $game->espn_event_id) || ! $game->homeTeam || ! $game->awayTeam
            || ! $this->shouldGeneratePredictionForGame($game, $game->homeTeam, $game->awayTeam)
            || ! in_array($game->status, ['STATUS_SCHEDULED', 'STATUS_DELAYED'], true) || $start === null || $start->lte(now())) {
            return null;
        }
        // Managed inputs retain their real downstream admission; legacy initialization has no managed authority.
        if (! app(EloAdmissionMode::class)->managed('cbb', $connection)) {
            app(CbbSeasonInitializer::class)->initialize((int) $game->season);
        }
        $preparedGame = Game::query()->with(['homeTeam', 'awayTeam', 'sportEvent'])->findOrFail($game->getKey());
        $this->participantIds($preparedGame);
        $preparedContext = $this->publicationContext($preparedGame);
        $predictionData = $this->makePredictionData($preparedGame);
        if ($predictionData === null) {
            return null;
        }

        return $connection->transaction(function () use ($preparedGame, $preparedContext, $predictionData, $dispatchNarratives, $connection, $pdo): ?Model {
            if ($preparedGame->getConnection() !== $connection || $connection->getPdo() !== $pdo) {
                throw new EloAdmissionRefused('cbb_prediction_connection_changed_during_preview', [], []);
            }
            $assertConnection = static function (array $models) use ($connection, $pdo): void {
                foreach ($models as $model) {
                    if ($model->getConnection() !== $connection || $connection->getPdo() !== $pdo) {
                        throw new EloAdmissionRefused('cbb_prediction_connection_changed_during_preview', [], []);
                    }
                }
            };
            $assertConnection([$preparedGame, new SportEvent, new Team]);
            $eventId = $preparedContext['game']['sport_event_id'] ?? null;
            $event = $eventId === null ? null : SportEvent::query()->whereKey($eventId)->lockForUpdate()->first();
            if ($eventId !== null && $event === null) {
                throw new EloAdmissionRefused('cbb_prediction_source_changed_during_preview', [], []);
            }
            $assertConnection($event === null ? [$preparedGame] : [$preparedGame, $event]);
            $locked = Game::query()->whereKey($preparedGame->getKey())->lockForUpdate()->first();
            if ($locked === null || $locked->getRawOriginal() !== $preparedContext['game']) {
                throw new EloAdmissionRefused('cbb_prediction_source_changed_during_preview', [], []);
            }
            $assertConnection([$locked]);
            $teamIds = $this->participantIds($preparedGame);
            $teams = Team::query()->whereKey($teamIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            if ($teams->count() !== count($teamIds)) {
                throw new EloAdmissionRefused('cbb_prediction_source_changed_during_preview', [], []);
            }
            $assertConnection([$locked, ...$teams->all()]);
            $locked->setRelation('sportEvent', $event);
            $locked->setRelation('homeTeam', $teams->get($preparedContext['game']['home_team_id']));
            $locked->setRelation('awayTeam', $teams->get($preparedContext['game']['away_team_id']));
            if ($this->publicationContext($locked) !== $preparedContext) {
                throw new EloAdmissionRefused('cbb_prediction_source_changed_during_preview', [], []);
            }
            $start = $locked->sportEvent?->starts_at
                ?? app(SportsDateWindowService::class)->gameDateTimeUtc($locked->getRawOriginal('game_date'), $locked->game_time);
            if (! in_array($locked->status, ['STATUS_SCHEDULED', 'STATUS_DELAYED'], true) || $start === null
                || ($locked->sportEvent?->starts_at === null && blank($locked->game_time))) {
                return null;
            }
            if ($start->lte(now())) {
                throw new LogicException('CBB pregame window closed during generation; prediction was rolled back.');
            }
            app(PredictionDeliverySource::class)->assertLegacyWriterAvailable('cbb');
            $prediction = $this->persistPreparedPrediction($locked, $predictionData, false);
            if ($start->lte(now())) {
                throw new LogicException('CBB pregame window closed during generation; prediction was rolled back.');
            }
            if ($dispatchNarratives) {
                $connection->afterCommit(fn () => $this->dispatchNarrativeGeneration($prediction));
            }

            return $prediction;
        });
    }

    /** Exactly the two known positive participant identities, in deterministic lock order. */
    private function participantIds(Game $game): array
    {
        $ids = [$game->getAttribute('home_team_id'), $game->getAttribute('away_team_id')];
        foreach ($ids as $id) {
            if ((! is_int($id) && ! is_string($id)) || ! ctype_digit((string) $id) || (int) $id <= 0) {
                throw new EloAdmissionRefused('cbb_prediction_participants_invalid', [], []);
            }
        }
        $ids = array_map('intval', $ids);
        if ($ids[0] === $ids[1]) {
            throw new EloAdmissionRefused('cbb_prediction_participants_invalid', [], []);
        }
        sort($ids, SORT_NUMERIC);

        return $ids;
    }

    /** Source identity at admission; Elo evidence retains its original admission timestamp. */
    private function publicationContext(Game $game): array
    {
        return [
            'game' => $game->getRawOriginal(),
            'home_team' => $game->homeTeam?->getRawOriginal(),
            'away_team' => $game->awayTeam?->getRawOriginal(),
            'event' => $game->sportEvent?->getRawOriginal(),
        ];
    }

    public function executeHistorical(Model $game, bool $dispatchNarratives = false, array $snapshotOverrides = []): ?Model
    {
        return $game->prediction()->first() ?? parent::executeHistorical($game, $dispatchNarratives, $snapshotOverrides);
    }

    protected function teamMetricsForGame(Model $game, int $homeTeamId, int $awayTeamId): array
    {
        if (! $game instanceof Game) {
            throw new LogicException('CBB season inputs require a CBB game.');
        }
        $inputs = app(CbbSeasonInputs::class);
        $home = $inputs->forTeam($homeTeamId, $game);
        $away = $inputs->forTeam($awayTeamId, $game);
        $this->seasonEvidence = ['home' => $home['evidence'], 'away' => $away['evidence']];

        return [$home['metric'], $away['metric']];
    }

    protected function constrainStatGames(Builder $query): void
    {
        app(CbbDataQuality::class)->reconciledGames($query);
    }

    protected function modelVersion(): string
    {
        if (! config('cbb.prediction.score_margin.enabled', false)) {
            return parent::modelVersion();
        }

        if (config('cbb.prediction.roster.enabled', false) && config('cbb.prediction.roster.apply_adjustment', false)) {
            return 'cbb-roster-v1';
        }

        if (config('cbb.prediction.score_margin.peer_prior.enabled', false)) {
            return config('cbb.prediction.score_margin.cold_start_prior.enabled', false) ? 'cbb-score-margin-v3' : 'cbb-score-margin-v2';
        }

        return 'cbb-score-margin-v1';
    }

    protected function calculateWinProbability(float $spread): float
    {
        $probability = parent::calculateWinProbability($spread);

        return config('cbb.prediction.score_margin.enabled', false)
            ? max(0.001, min(0.999, $probability)) : $probability;
    }

    protected function calculatePredictedSpread(int $homeElo, int $awayElo, ?Model $homeMetrics, ?Model $awayMetrics, Model $game): float
    {
        if (! config('cbb.prediction.score_margin.enabled', false)) {
            return parent::calculatePredictedSpread($homeElo, $awayElo, $homeMetrics, $awayMetrics, $game);
        }
        $ratings = app(CbbScoreMarginRatings::class)->forGame($game);
        if (! $ratings['available']) {
            $spread = parent::calculatePredictedSpread($homeElo, $awayElo, $homeMetrics, $awayMetrics, $game);
            $this->metadata['score_margin_rating'] = $ratings;

            return $spread;
        }
        $this->trueEpaMetadata = [];
        $this->totalMetadata = [];
        $this->winProbabilityCalibrationMetadata = [];
        $market = $this->getVegasSpread($game);
        $spread = (float) $ratings['home_margin'];
        $this->metadata = ['score_margin_rating' => $ratings, 'baseline_model_spread' => $spread,
            'vegas_spread' => $market, 'odds_market_availability' => $this->oddsMarketAvailability($game)];
        if ($market !== null) {
            $spread = (float) config('cbb.prediction.model_weight_with_vegas', 0.85) * $spread
                - (float) config('cbb.prediction.vegas_weight', 0.15) * $market;
        }

        return round($spread, 1);
    }

    protected function spreadComponentWeights(?Model $homeMetrics, ?Model $awayMetrics, array $homeForm, array $awayForm, array $config): array
    {
        $weights = [
            'elo' => (float) $config['elo_weight'],
            'efficiency' => $homeMetrics !== null && $awayMetrics !== null ? (float) $config['efficiency_weight'] : 0.0,
            'form' => ($homeForm['games_count'] ?? 0) > 0 && ($awayForm['games_count'] ?? 0) > 0 ? (float) $config['form_weight'] : 0.0,
        ];
        $total = array_sum($weights);

        return array_map(fn (float $weight): float => $weight / $total, $weights);
    }

    protected function getVegasSpread(Model $game): ?float
    {
        $this->bookmakerSpread = null;
        if ($game->odds_updated_at === null || $game->odds_updated_at->lt(now()->subHours(36))) {
            return null;
        }

        return parent::getVegasSpread($game);
    }

    protected function bookmakerHomePoint(Model $game, array $bookmaker, array $market, array $outcome): ?float
    {
        $this->bookmakerSpread = CbbBookmakerSpread::capture($game, $bookmaker, $market);

        return parent::bookmakerHomePoint($game, $bookmaker, $market, $outcome);
    }

    protected function isHomeTeamOutcome(string $outcomeName, Model $game): bool
    {
        $homeName = data_get($game->odds_data, 'home_team');
        if (! is_string($homeName) || trim($homeName) === '') {
            return false;
        }

        return mb_strtolower(trim($outcomeName)) === mb_strtolower(trim($homeName));
    }

    protected function winProbabilityCalibration(float $baseline): array
    {
        $result = parent::winProbabilityCalibration($baseline);
        if (($result['active_source'] ?? 'baseline') !== 'baseline') {
            $result['active_source'] = 'baseline';
            $result['active_win_probability'] = $result['baseline_win_probability'];
            $result['apply_to_live_output'] = false;
            $result['reason'] = 'cbb_season_v2_requires_validation';
        }

        return $result;
    }

    protected function makePredictionData(Model $game, bool $allowCompleted = false): ?array
    {
        if (! ctype_digit((string) $game->espn_event_id) || ! $game->homeTeam || ! $game->awayTeam
            || ! $this->shouldGeneratePredictionForGame($game, $game->homeTeam, $game->awayTeam)) {
            return null;
        }
        $data = parent::makePredictionData($game, $allowCompleted);
        if ($data === null) {
            return null;
        }
        $metadata = $data['model_metadata'] ?? [];
        if ($this->bookmakerSpread !== null) {
            $metadata['market_context']['bookmaker_spread'] = $this->bookmakerSpread;
            $data['_snapshot']['market_context']['bookmaker_spread'] = $this->bookmakerSpread;
        }
        $metadata['season_inputs'] = $this->seasonEvidence;
        if (isset($this->metadata['score_margin_rating'])) {
            $metadata['score_margin_rating'] = $this->metadata['score_margin_rating'];
        }
        $metadata['provisional'] = collect($this->seasonEvidence)->contains(fn (array $team): bool => $team['provisional']);
        $metadata['statistical_inputs_available'] = collect($this->seasonEvidence)->every(fn (array $team): bool => $team['source'] !== 'baseline');
        $metadata['probability_validation'] = 'uncalibrated';
        $data['model_metadata'] = $metadata;
        $data['_snapshot']['model_metadata'] = $metadata;

        return $data;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function preview(Game $game): ?array
    {
        return $this->makePredictionData($game);
    }

    protected function shouldGeneratePredictionForGame(Model $game, Model $homeTeam, Model $awayTeam): bool
    {
        return app(CbbPregameEligibility::class)->teamsAreKnown($homeTeam, $awayTeam);
    }
}
