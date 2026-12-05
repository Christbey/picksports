<?php

namespace App\Actions\ESPN\CFB;

use App\Actions\CFB\UpdateLivePrediction;
use App\Actions\ESPN\AbstractSyncGamesFromScoreboard;
use App\Actions\ESPN\CFB\Concerns\CoordinatesCfbGameWrites;
use App\Models\CFB\Game;
use App\Models\CFB\Team;
use App\Services\ESPN\CFB\EspnService;
use App\Support\CFB\CfbGameStart;
use App\Support\CFB\CfbWeek;
use App\Support\CfbPostseasonRoundResolver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;

class SyncGamesFromScoreboard extends AbstractSyncGamesFromScoreboard
{
    use CoordinatesCfbGameWrites;

    protected const GAME_MODEL_CLASS = Game::class;

    protected const TEAM_MODEL_CLASS = Team::class;

    protected const UPDATE_LIVE_PREDICTION_ACTION_CLASS = UpdateLivePrediction::class;

    protected const SYNC_ORPHANED_IN_PROGRESS_GAMES = true;

    protected const SYNC_ORPHANED_SCHEDULED_GAMES = true;

    private bool $scheduleDiscovery = false;

    private bool $discoveryResponseObserved = false;

    public function forScheduleDiscovery(): self
    {
        $copy = clone $this;
        $copy->scheduleDiscovery = true;

        return $copy;
    }

    public function execute(string $date): int
    {
        $this->discoveryResponseObserved = false;
        $count = parent::execute($date);
        if ($this->scheduleDiscovery && ! $this->discoveryResponseObserved) {
            throw new \RuntimeException('CFB schedule discovery did not receive a usable scoreboard response.');
        }

        return $count;
    }

    protected function getResponseEvents(array $response): array
    {
        if ($this->scheduleDiscovery && ! is_array($response['events'] ?? null)) {
            throw new \RuntimeException('CFB schedule discovery scoreboard response is incomplete.');
        }
        $this->discoveryResponseObserved = true;
        $events = parent::getResponseEvents($response);
        if (! $this->scheduleDiscovery) {
            return $events;
        }
        $resolved = [];
        $deferred = [];
        foreach ($events as $event) {
            if (! is_array($event) || empty($event['id'])
                || (! is_string($event['id']) && ! is_int($event['id']))) {
                throw new \RuntimeException('CFB schedule discovery event is malformed.');
            }
            [$home, $away] = $this->resolveCompetitors($event);
            $homeId = data_get($home, 'team.id');
            $awayId = data_get($away, 'team.id');
            if (! $homeId || ! $awayId || ! $this->findTeamByEspnId((string) $homeId)
                || ! $this->findTeamByEspnId((string) $awayId)) {
                $deferred[] = $event['id'] ?? null;

                continue;
            }
            $resolved[] = $event;
        }
        if ($deferred !== []) {
            Log::info('CFB schedule discovery deferred unresolved matchups.', ['event_ids' => $deferred]);
        }

        return $resolved;
    }

    protected function shouldSyncOrphanedInProgressGames(): bool
    {
        return ! $this->scheduleDiscovery && parent::shouldSyncOrphanedInProgressGames();
    }

    protected function shouldSyncOrphanedScheduledGames(): bool
    {
        return ! $this->scheduleDiscovery && parent::shouldSyncOrphanedScheduledGames();
    }

    public function __construct(
        EspnService $espnService,
        ?object $updateLivePrediction = null,
        protected ?CfbPostseasonRoundResolver $postseasonRoundResolver = null,
    ) {
        $this->postseasonRoundResolver ??= app(CfbPostseasonRoundResolver::class);

        parent::__construct($espnService, $updateLivePrediction);
    }

    /**
     * @param  array<string, mixed>  $eventData
     * @return array<string, mixed>
     */
    protected function buildGameAttributes(object $dto, array $eventData, ?Model $homeTeam, ?Model $awayTeam): array
    {
        return array_merge(
            parent::buildGameAttributes($dto, $eventData, $homeTeam, $awayTeam),
            [
                ...CfbGameStart::attributes($eventData['date'] ?? null, array_replace_recursive(['status' => $eventData['status'] ?? []], $eventData['competitions'][0] ?? []), 'espn_scoreboard', $dto->espnEventId),
                'week' => CfbWeek::productWeekForGame(
                    $dto->season,
                    $dto->seasonType,
                    $dto->week,
                    $dto->gameDate,
                ),
                'postseason_round' => $this->postseasonRoundResolver?->resolveFromEspnEvent($eventData),
            ],
        );
    }

    protected function updateGameFromSummary(array $gameData, Model $game): void
    {
        if ((string) data_get($gameData, 'header.id') !== (string) $game->espn_event_id
            || (int) data_get($gameData, 'header.season.year') !== (int) $game->season) {
            throw new \RuntimeException('CFB summary identity or season could not be verified.');
        }
        parent::updateGameFromSummary($gameData, $game);
    }

    protected function summaryDateParts(string $summaryDate, array $header, array $competition): array
    {
        return ['game_date' => null, 'game_time' => null,
            ...CfbGameStart::attributes($summaryDate, $competition, 'espn_verified_summary', (string) ($header['id'] ?? ''))];
    }

    protected function currentGameAttributes(Model $game, array $attributes): array
    {
        if (data_get($attributes, 'kickoff_observation.status') !== 'known') {
            unset($attributes['game_date'], $attributes['game_time']);
        }

        return $attributes;
    }
}
