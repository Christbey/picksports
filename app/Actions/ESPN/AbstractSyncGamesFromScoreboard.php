<?php

namespace App\Actions\ESPN;

use App\Actions\ESPN\Concerns\CoordinatesProviderGameWrites;
use App\DataTransferObjects\ESPN\GameData;
use App\Models\MLB\Game;
use App\Services\ESPN\BaseEspnService;
use App\Services\GameFinalizationDispatcher;
use App\Support\EspnBasketballNeutralSite;
use App\Support\EspnGameStatusResolver;
use App\Support\MLB\MlbGameStart;
use App\Support\NflGameStateGuard;
use Illuminate\Database\Eloquent\Model;

abstract class AbstractSyncGamesFromScoreboard
{
    use CoordinatesProviderGameWrites;

    protected const GAME_MODEL_CLASS = '';

    protected const TEAM_MODEL_CLASS = '';

    protected const UPDATE_LIVE_PREDICTION_ACTION_CLASS = '';

    protected const SYNC_ORPHANED_IN_PROGRESS_GAMES = false;

    protected const SYNC_ORPHANED_SCHEDULED_GAMES = false;

    protected object $updateLivePrediction;

    public function __construct(
        protected BaseEspnService $espnService,
        ?object $updateLivePrediction = null,
        protected ?EspnGameStatusResolver $statusResolver = null,
    ) {
        $this->updateLivePrediction = $updateLivePrediction
            ?? app($this->updateLivePredictionActionClass());
        $this->statusResolver ??= app(EspnGameStatusResolver::class);
    }

    protected function getUniqueGameKey(): string
    {
        return 'espn_event_id';
    }

    /**
     * @param  array<string, mixed>  $response
     * @return array<int, array<string, mixed>>
     */
    protected function getResponseEvents(array $response): array
    {
        return is_array($response['events'] ?? null) ? $response['events'] : [];
    }

    /**
     * @param  array<string, mixed>  $eventData
     */
    protected function gameDtoFromResponse(array $eventData): object
    {
        return GameData::fromEspnResponse($eventData);
    }

    protected function shouldSyncOrphanedInProgressGames(): bool
    {
        return static::SYNC_ORPHANED_IN_PROGRESS_GAMES;
    }

    protected function shouldSyncOrphanedScheduledGames(): bool
    {
        return static::SYNC_ORPHANED_SCHEDULED_GAMES;
    }

    /**
     * @return array<int, string>
     */
    protected function getOrphanedScheduledStatuses(): array
    {
        return ['STATUS_SCHEDULED', 'STATUS_DELAYED'];
    }

    protected function shouldAutoCreateMissingTeams(): bool
    {
        return false;
    }

    /**
     * @return array<int, string>
     */
    protected function getInProgressStatuses(): array
    {
        return GameData::inProgressStatuses();
    }

    /**
     * @param  array<string, mixed>  $eventData
     * @return array{0:?Model,1:?Model}
     */
    protected function resolveTeams(object $dto, array $eventData): array
    {
        $homeTeam = $this->findTeamByEspnId($dto->homeTeamEspnId);
        $awayTeam = $this->findTeamByEspnId($dto->awayTeamEspnId);

        if ($this->shouldAutoCreateMissingTeams()) {
            if (! $homeTeam) {
                $homeTeam = $this->createMissingTeamFromEventData($eventData, 'home', $dto->homeTeamEspnId);
            }
            if (! $awayTeam) {
                $awayTeam = $this->createMissingTeamFromEventData($eventData, 'away', $dto->awayTeamEspnId);
            }
        }

        return [$homeTeam, $awayTeam];
    }

    /**
     * @param  array<string, mixed>  $eventData
     */
    protected function createMissingTeamFromEventData(array $eventData, string $homeAway, string $espnTeamId): ?Model
    {
        return null;
    }

    protected function findTeamByEspnId(string $espnId): ?Model
    {
        $teamModel = $this->teamModelClass();

        return $teamModel::query()->where('espn_id', $espnId)->first();
    }

    /**
     * @param  array<string, mixed>  $eventData
     * @return array<string, mixed>
     */
    protected function buildGameAttributes(object $dto, array $eventData, ?Model $homeTeam, ?Model $awayTeam): array
    {
        $attributes = method_exists($dto, 'toArray') ? $dto->toArray() : [
            'espn_event_id' => $dto->espnEventId,
        ];
        [$homeCompetitor, $awayCompetitor] = $this->resolveCompetitors($eventData);

        return array_merge($attributes, [
            'espn_uid' => $eventData['uid'] ?? null,
            'home_team_id' => $homeTeam?->getKey(),
            'away_team_id' => $awayTeam?->getKey(),
            'home_team_display_name' => $this->competitorDisplayName($homeCompetitor),
            'away_team_display_name' => $this->competitorDisplayName($awayCompetitor),
            'home_team_abbreviation' => $this->competitorAbbreviation($homeCompetitor),
            'away_team_abbreviation' => $this->competitorAbbreviation($awayCompetitor),
        ]);
    }

    protected function currentGameAttributes(Model $game, array $attributes): array
    {
        return $attributes;
    }

    public function execute(string $date): int
    {
        $this->beforeProviderWork();
        $response = $this->espnService->getScoreboard($date);
        if (! is_array($response)) {
            return 0;
        }

        $events = $this->getResponseEvents($response);
        $gameModel = $this->gameModelClass();
        $uniqueKey = $this->getUniqueGameKey();
        $synced = 0;
        $scoreboardEventIds = [];

        foreach ($events as $eventData) {
            if (empty($eventData['id'])) {
                continue;
            }

            $scoreboardEventIds[] = (string) $eventData['id'];
            if (! EspnBasketballNeutralSite::valid($this->sportKey(), $eventData)) {
                continue;
            }
            $dto = $this->gameDtoFromResponse($eventData);
            [$homeTeam, $awayTeam] = $this->resolveTeams($dto, $eventData);

            $attributes = EspnBasketballNeutralSite::attributes($this->sportKey(),
                $this->buildGameAttributes($dto, $eventData, $homeTeam, $awayTeam), $eventData);

            if (! $homeTeam || ! $awayTeam) {
                if (! $this->shouldStorePartialGame($attributes)) {
                    continue;
                }
            }

            if (($attributes['home_team_display_name'] ?? null) === 'TBD') {
                $attributes['home_team_display_name'] = null;
                $attributes['home_team_abbreviation'] = null;
            }

            if (($attributes['away_team_display_name'] ?? null) === 'TBD') {
                $attributes['away_team_display_name'] = null;
                $attributes['away_team_abbreviation'] = null;
            }

            if (
                ! $homeTeam
                && ! $awayTeam
                && empty($attributes['home_team_display_name'])
                && empty($attributes['away_team_display_name'])
            ) {
                continue;
            }

            $existingGame = $gameModel::query()->where($uniqueKey, $dto->espnEventId)->first();
            $reported = EspnBasketballNeutralSite::reported($this->sportKey(), $eventData);
            $previousStatus = null;
            if ($existingGame) {
                $this->mutateProviderGame($existingGame, $eventData, 'scoreboard', function (Model $locked) use ($attributes, $eventData, &$previousStatus): void {
                    $previousStatus = (string) $locked->status;
                    $updates = $this->preserveExistingTeamSlots($this->currentGameAttributes($locked, $attributes), $locked);
                    $updates = NflGameStateGuard::preserve($locked, $updates);
                    $updates['status'] = $this->statusResolver->resolveForUpdate((string) $locked->status, (string) ($updates['status'] ?? ''), 'scoreboard', $this->sportKey());
                    $updates = $this->guardFinalStatusForSync($updates, $locked, 'scoreboard');
                    if (! in_array($locked->status, GameData::finalStatuses(), true)) {
                        $locked->update($locked instanceof Game ? MlbGameStart::prepare($locked, $updates) : $updates);
                    }
                    EspnBasketballNeutralSite::persist($this->sportKey(), $locked, $eventData);
                    $this->touchSyncedGame($locked);
                }, $reported);
                $game = $existingGame->fresh();
            } else {
                $attributes['status'] = $this->statusResolver->resolveForCreate((string) ($attributes['status'] ?? ''), 'scoreboard', $this->sportKey());
                $attributes = $this->guardFinalStatusForSync($attributes, null, 'scoreboard');
                $game = $this->createProviderGame($gameModel, $attributes, $eventData, $reported);
            }
            $game->getConnection()->afterCommit(fn () => app(GameFinalizationDispatcher::class)->dispatchIfFinalizedTransition($game, $previousStatus));

            if ($game->home_team_id && $game->away_team_id) {
                $this->updateLivePrediction->execute($game);
            }
            $synced++;
        }

        if ($this->shouldSyncOrphanedInProgressGames()) {
            $synced += $this->syncOrphanedInProgressGames($scoreboardEventIds);
        }

        if ($this->shouldSyncOrphanedScheduledGames()) {
            $synced += $this->syncOrphanedScheduledGames($scoreboardEventIds, $date);
        }

        return $synced;
    }

    /**
     * @param  array<int, string>  $scoreboardEventIds
     */
    protected function syncOrphanedScheduledGames(array $scoreboardEventIds, string $date): int
    {
        $gameDate = $this->normalizeScoreboardDate($date);
        if ($gameDate === null) {
            return 0;
        }

        $gameModel = $this->gameModelClass();
        $uniqueKey = $this->getUniqueGameKey();

        $orphanedGames = $gameModel::query()
            ->whereIn('status', $this->getOrphanedScheduledStatuses())
            ->whereDate('game_date', $gameDate)
            ->when($scoreboardEventIds, fn ($q) => $q->whereNotIn($uniqueKey, $scoreboardEventIds))
            ->get();

        $synced = 0;

        foreach ($orphanedGames as $game) {
            $this->beforeProviderWork();
            $gameData = $this->espnService->getGame((string) $game->{$uniqueKey});
            if (! is_array($gameData) || ! EspnBasketballNeutralSite::valid($this->sportKey(), $gameData)) {
                usleep(300_000);

                continue;
            }

            $this->updateGameFromSummary($gameData, $game);
            $synced++;
            usleep(300_000);
        }

        return $synced;
    }

    protected function normalizeScoreboardDate(string $date): ?string
    {
        $trimmed = trim($date);
        if ($trimmed === '') {
            return null;
        }

        if (preg_match('/^\d{8}$/', $trimmed)) {
            $timestamp = strtotime($trimmed);

            return $timestamp === false ? null : date('Y-m-d', $timestamp);
        }

        $timestamp = strtotime($trimmed);

        return $timestamp === false ? null : date('Y-m-d', $timestamp);
    }

    /**
     * @param  array<int, string>  $scoreboardEventIds
     */
    protected function syncOrphanedInProgressGames(array $scoreboardEventIds): int
    {
        $gameModel = $this->gameModelClass();
        $uniqueKey = $this->getUniqueGameKey();

        $orphanedGames = $gameModel::query()
            ->whereIn('status', $this->getInProgressStatuses())
            ->when($scoreboardEventIds, fn ($q) => $q->whereNotIn($uniqueKey, $scoreboardEventIds))
            ->get();

        $synced = 0;

        foreach ($orphanedGames as $game) {
            $this->beforeProviderWork();
            $gameData = $this->espnService->getGame((string) $game->{$uniqueKey});
            if (! is_array($gameData) || ! EspnBasketballNeutralSite::valid($this->sportKey(), $gameData)) {
                usleep(300_000);

                continue;
            }

            $this->updateGameFromSummary($gameData, $game);
            $this->updateLivePrediction->execute($game->refresh());
            $synced++;
            usleep(300_000);
        }

        return $synced;
    }

    /**
     * @param  array<string, mixed>  $gameData
     */
    protected function updateGameFromSummary(array $gameData, Model $game): void
    {
        if (! EspnBasketballNeutralSite::valid($this->sportKey(), $gameData)) {
            return;
        }
        $previousStatus = null;
        $this->mutateProviderGame($game, $gameData, 'scoreboard_summary', function (Model $game) use ($gameData, &$previousStatus): void {
            $previousStatus = (string) $game->status;
            $header = $gameData['header'] ?? [];
            $competition = $header['competitions'][0] ?? [];
            $competitors = $competition['competitors'] ?? [];
            $status = $competition['status'] ?? [];

            $homeTeam = collect($competitors)->firstWhere('homeAway', 'home');
            $awayTeam = collect($competitors)->firstWhere('homeAway', 'away');
            $normalizedStatus = GameData::normalizeStatus((string) ($status['type']['name'] ?? 'scheduled'));
            $resolvedStatus = $this->statusResolver->resolveForUpdate(
                (string) ($game->status ?? ''),
                $normalizedStatus,
                'summary',
                $this->sportKey(),
            );

            $updates = [
                'status' => $normalizedStatus,
                'home_score' => isset($homeTeam['score']) ? (int) $homeTeam['score'] : $game->home_score,
                'away_score' => isset($awayTeam['score']) ? (int) $awayTeam['score'] : $game->away_score,
                'home_linescores' => $homeTeam['linescores'] ?? $game->home_linescores,
                'away_linescores' => $awayTeam['linescores'] ?? $game->away_linescores,
                'period' => isset($status['period']) ? (int) $status['period'] : $game->period,
                'game_clock' => $status['displayClock'] ?? $game->game_clock,
            ];

            $updates = EspnBasketballNeutralSite::attributes($this->sportKey(), $updates, $gameData);
            $updates = NflGameStateGuard::preserve($game, $updates);
            $updates['status'] = $resolvedStatus;

            $summaryDate = $this->extractSummaryDate($header, $competition);
            if ($summaryDate !== null) {
                $dateParts = $this->summaryDateParts($summaryDate, $header, $competition);
                if ($game instanceof Game) {
                    $updates += array_intersect_key($dateParts, array_flip(MlbGameStart::FIELDS));
                }
                if ($game instanceof \App\Models\CFB\Game && array_key_exists('kickoff_observation', $dateParts)) {
                    $updates['kickoff_observation'] = $dateParts['kickoff_observation'];
                }
                if ($dateParts['game_date'] !== null) {
                    $updates['game_date'] = $dateParts['game_date'];
                }
                if ($dateParts['game_time'] !== null) {
                    $updates['game_time'] = $dateParts['game_time'];
                }
            }
            $updates = $this->guardFinalStatusForSync($updates, $game, 'summary');

            $game->update($game instanceof Game ? MlbGameStart::prepare($game, $updates) : $updates);
            $this->touchSyncedGame($game);
        }, EspnBasketballNeutralSite::reported($this->sportKey(), $gameData));
        $game = $game->fresh();
        $game->getConnection()->afterCommit(fn () => app(GameFinalizationDispatcher::class)->dispatchIfFinalizedTransition($game, $previousStatus));
    }

    protected function touchSyncedGame(Model $game): void
    {
        if (! $game->usesTimestamps()) {
            return;
        }

        $updatedAtColumn = $game->getUpdatedAtColumn();
        if ($updatedAtColumn === null) {
            return;
        }

        $game->forceFill([
            $updatedAtColumn => $game->freshTimestamp(),
        ])->saveQuietly();
    }

    /**
     * @param  array<string, mixed>  $header
     * @param  array<string, mixed>  $competition
     * @return array{game_date:?string,game_time:?string}
     */
    protected function summaryDateParts(string $summaryDate, array $header, array $competition): array
    {
        return GameData::extractDateParts($summaryDate);
    }

    /**
     * @param  array<string, mixed>  $header
     * @param  array<string, mixed>  $competition
     */
    protected function extractSummaryDate(array $header, array $competition): ?string
    {
        $candidates = [
            $competition['date'] ?? null,
            $header['competitions'][0]['date'] ?? null,
            $header['date'] ?? null,
        ];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && $candidate !== '') {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $eventData
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    protected function resolveCompetitors(array $eventData): array
    {
        $competition = $eventData['competitions'][0] ?? data_get($eventData, 'header.competitions.0', []);
        $competitors = $competition['competitors'] ?? [];

        return [
            collect($competitors)->firstWhere('homeAway', 'home') ?? [],
            collect($competitors)->firstWhere('homeAway', 'away') ?? [],
        ];
    }

    /**
     * @param  array<string, mixed>  $competitor
     */
    protected function competitorDisplayName(array $competitor): ?string
    {
        return $this->firstNonEmptyString([
            data_get($competitor, 'team.displayName'),
            data_get($competitor, 'team.location'),
            data_get($competitor, 'displayName'),
            data_get($competitor, 'name'),
        ]);
    }

    /**
     * @param  array<string, mixed>  $competitor
     */
    protected function competitorAbbreviation(array $competitor): ?string
    {
        return $this->firstNonEmptyString([
            data_get($competitor, 'team.abbreviation'),
            data_get($competitor, 'abbreviation'),
            data_get($competitor, 'shortDisplayName'),
        ]);
    }

    /**
     * @param  array<int, mixed>  $values
     */
    protected function firstNonEmptyString(array $values): ?string
    {
        foreach ($values as $value) {
            if (! is_string($value)) {
                continue;
            }

            $trimmed = trim($value);
            if ($trimmed !== '') {
                return $trimmed;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function shouldStorePartialGame(array $attributes): bool
    {
        return (bool) ($attributes['is_ncaa_tournament'] ?? false);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function guardFinalStatusForSync(array $attributes, ?Model $existingGame, string $source): array
    {
        return $attributes;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function preserveExistingTeamSlots(array $attributes, Model $existingGame): array
    {
        foreach ([
            'home_team_id',
            'away_team_id',
            'home_team_display_name',
            'away_team_display_name',
            'home_team_abbreviation',
            'away_team_abbreviation',
        ] as $key) {
            if (($attributes[$key] ?? null) === null && $existingGame->{$key} !== null) {
                $attributes[$key] = $existingGame->{$key};
            }
        }

        return $attributes;
    }

    /**
     * @return class-string<Model>
     */
    protected function gameModelClass(): string
    {
        if (static::GAME_MODEL_CLASS === '') {
            throw new \RuntimeException('GAME_MODEL_CLASS must be defined.');
        }

        return static::GAME_MODEL_CLASS;
    }

    /**
     * @return class-string<Model>
     */
    protected function teamModelClass(): string
    {
        if (static::TEAM_MODEL_CLASS === '') {
            throw new \RuntimeException('TEAM_MODEL_CLASS must be defined.');
        }

        return static::TEAM_MODEL_CLASS;
    }

    /**
     * @return class-string
     */
    protected function updateLivePredictionActionClass(): string
    {
        if (static::UPDATE_LIVE_PREDICTION_ACTION_CLASS === '') {
            throw new \RuntimeException('UPDATE_LIVE_PREDICTION_ACTION_CLASS must be defined.');
        }

        return static::UPDATE_LIVE_PREDICTION_ACTION_CLASS;
    }

    protected function sportKey(): string
    {
        $parts = explode('\\', $this->gameModelClass());

        return strtolower($parts[2] ?? '');
    }
}
