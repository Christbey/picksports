<?php

namespace App\Services\Predictions;

use App\DataTransferObjects\ESPN\GameData;
use App\Models\CanonicalPrediction;
use App\Models\CBB\Game as CbbGame;
use App\Models\CFB\Game as CfbGame;
use App\Models\MLB\Game as MlbGame;
use App\Models\NBA\Game as NbaGame;
use App\Models\NFL\Game as NflGame;
use App\Models\PredictionEvaluation;
use App\Models\WCBB\Game as WcbbGame;
use App\Models\WNBA\Game as WnbaGame;
use App\Support\Sports\CanonicalEventStart;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

class CanonicalTeamGameEvaluator
{
    private const MINIMUM_FINAL_MINUTES_AFTER_TIP = 90;

    /** @var array<string, class-string<Model>> */
    private const GAME_MODELS = [
        'cbb' => CbbGame::class,
        'cfb' => CfbGame::class,
        'nba' => NbaGame::class,
        'nfl' => NflGame::class,
        'mlb' => MlbGame::class,
        'wcbb' => WcbbGame::class,
        'wnba' => WnbaGame::class,
    ];

    public function __construct(
        private readonly SportEventResultRecorder $results,
        private readonly CanonicalPredictionEvaluator $evaluator,
    ) {}

    public function evaluate(Model $game, string $sport): ?PredictionEvaluation
    {
        $sport = strtolower(trim($sport));
        $prediction = $this->predictionForGame($game, $sport);
        if ($prediction === null) {
            return null;
        }
        $event = $game->getRelation('sportEvent');

        $result = $this->results->record(
            $event,
            (int) $game->getAttribute('home_score'),
            (int) $game->getAttribute('away_score'),
            source: 'espn',
            sourceReference: (string) ($game->getAttribute('espn_event_id') ?: $game->getKey()),
            observedAt: CarbonImmutable::parse($game->updated_at),
            finalizedAt: $game->getAttribute('completed_at') === null
                ? null
                : CarbonImmutable::parse($game->getAttribute('completed_at')),
            metadata: ["{$sport}_game_id" => $game->getKey()],
        );

        return $this->evaluator->evaluate($prediction, $result);
    }

    public function hasPendingEvaluation(Model $game, string $sport): bool
    {
        $prediction = $this->predictionForGame($game, strtolower(trim($sport)));
        if ($prediction === null) {
            return false;
        }
        $result = $game->getRelation('sportEvent')->results()->orderByDesc('revision')->first();
        if ($result === null
            || $result->status !== 'official'
            || $result->home_score !== (int) $game->home_score
            || $result->away_score !== (int) $game->away_score) {
            return true;
        }

        return ! $this->evaluator->hasCurrentEvaluation($prediction, $result);
    }

    private function predictionForGame(Model $game, string $sport): ?CanonicalPrediction
    {
        $gameClass = self::GAME_MODELS[$sport] ?? null;

        if ($gameClass === null || ! $game instanceof $gameClass) {
            throw new \InvalidArgumentException("Canonical team-game evaluation does not support {$sport} game input.");
        }

        $game->loadMissing('sportEvent');
        $event = $game->getRelation('sportEvent');

        $start = $event === null ? null : CanonicalEventStart::forEvent($event, true);
        if ($event === null || $start === null
            || $event->sport !== $sport
            || ! in_array($game->getAttribute('status'), GameData::finalStatuses(), true)
            || $game->getAttribute('home_score') === null
            || $game->getAttribute('away_score') === null
            || ! $this->hasFinalClock($game->getAttribute('game_clock'))
            || CarbonImmutable::now('UTC')->lt($start->utc()->addMinutes(self::MINIMUM_FINAL_MINUTES_AFTER_TIP))) {
            return null;
        }

        $candidate = CanonicalPrediction::query()
            ->where('sport_event_id', $event->getKey())
            ->where('sport', $sport)
            ->where('phase', 'pregame')
            ->whereIn('publication_state', ['published', 'superseded'])
            ->whereNotNull('published_at')
            ->where('published_at', '<=', $start)
            ->orderByDesc('revision')
            ->first();

        return $candidate !== null && CanonicalEventStart::snapshot($event, $candidate->calculationRun?->inputSnapshot, true) ? $candidate : null;

    }

    private function hasFinalClock(mixed $clock): bool
    {
        $normalized = trim((string) $clock);

        return $normalized === ''
            || in_array($normalized, ['0', '0.0', '0:00', '00:00'], true);
    }
}
