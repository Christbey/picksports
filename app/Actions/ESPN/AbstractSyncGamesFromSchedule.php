<?php

namespace App\Actions\ESPN;

use App\Actions\ESPN\Concerns\CoordinatesProviderGameWrites;
use App\DataTransferObjects\ESPN\GameData;
use App\Models\MLB\Game;
use App\Services\ESPN\BaseEspnService;
use App\Support\EspnBasketballNeutralSite;
use App\Support\EspnGameStatusResolver;
use App\Support\MLB\MlbGameStart;
use App\Support\NflGameStateGuard;
use Illuminate\Database\Eloquent\Model;

abstract class AbstractSyncGamesFromSchedule
{
    use CoordinatesProviderGameWrites;

    protected const GAME_MODEL_CLASS = Model::class;

    public function __construct(
        protected BaseEspnService $espnService,
        protected ?EspnGameStatusResolver $statusResolver = null,
    ) {
        $this->statusResolver ??= app(EspnGameStatusResolver::class);
    }

    public function execute(string $teamEspnId, ?int $season = null): int
    {
        $this->beforeProviderWork();
        $response = $this->espnService->getSchedule($teamEspnId, $season);

        if (! $response || ! isset($response['events']) || ! is_array($response['events'])) {
            return 0;
        }

        $synced = 0;
        $gameModel = $this->gameModelClass();

        foreach ($response['events'] as $game) {
            if (empty($game['id']) || ! EspnBasketballNeutralSite::valid($this->sportKey(), $game)) {
                continue;
            }

            $dto = $this->gameDtoFromResponse($game);

            [$homeTeam, $awayTeam] = $this->resolveTeams($dto, $game);

            $attributes = $homeTeam && $awayTeam
                ? $this->gameAttributes($dto, $game, $homeTeam, $awayTeam)
                : $this->partialGameAttributes($dto, $game, $homeTeam, $awayTeam);
            $attributes = EspnBasketballNeutralSite::attributes($this->sportKey(), $attributes, $game);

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

            $lookup = $this->gameLookupAttributes($dto);
            $existingGame = $gameModel::query()->where($lookup)->first();
            $reported = EspnBasketballNeutralSite::reported($this->sportKey(), $game);
            if ($existingGame) {
                $this->mutateProviderGame($existingGame, $game, 'schedule', function (Model $locked) use ($dto, $game, $homeTeam, $awayTeam, $attributes): void {
                    if ($this->shouldUpdateExistingGame($locked, $dto, $game)) {
                        $updates = $homeTeam && $awayTeam
                            ? $this->existingGameAttributes($dto, $game, $homeTeam, $awayTeam, $locked)
                            : $attributes;
                        $updates = $this->preserveExistingTeamSlots($updates, $locked);
                        $updates = EspnBasketballNeutralSite::attributes($this->sportKey(), $updates, $game);
                        $updates['status'] = $dto->status;
                        $updates = NflGameStateGuard::preserve($locked, $updates);
                        $updates['status'] = $this->statusResolver->resolveForUpdate((string) $locked->status, (string) ($attributes['status'] ?? ''), 'schedule', $this->sportKey());
                        $locked->update($locked instanceof Game ? MlbGameStart::prepare($locked, $updates) : $updates);
                    }
                    EspnBasketballNeutralSite::persist($this->sportKey(), $locked, $game);
                }, $reported);
            } else {
                $attributes['status'] = $this->statusResolver->resolveForCreate((string) ($attributes['status'] ?? ''), 'schedule', $this->sportKey());
                $this->createProviderGame($gameModel, $attributes, $game, $reported);
            }
            $synced++;
        }

        return $synced;
    }

    /**
     * @return array{0:?Model,1:?Model}
     */
    abstract protected function resolveTeams(GameData $dto, array $rawGame): array;

    /**
     * @return array<string,mixed>
     */
    abstract protected function gameAttributes(GameData $dto, array $rawGame, Model $homeTeam, Model $awayTeam): array;

    /** @param array<string,mixed> $game */
    protected function gameDtoFromResponse(array $game): GameData
    {
        return GameData::fromEspnResponse($game);
    }

    /** @return array<string,mixed> */
    protected function partialGameAttributes(GameData $dto, array $rawGame, ?Model $homeTeam, ?Model $awayTeam): array
    {
        $dateParts = GameData::extractDateParts($rawGame['date'] ?? null);
        [$homeCompetitor, $awayCompetitor] = $this->resolveCompetitors($rawGame);

        return [
            'espn_event_id' => $dto->espnEventId,
            'espn_uid' => $rawGame['uid'] ?? null,
            'season' => $dto->season,
            'week' => $dto->week,
            'season_type' => $dto->seasonType,
            'game_date' => $dateParts['game_date'],
            'game_time' => $dateParts['game_time'],
            'name' => $dto->name,
            'short_name' => $dto->shortName,
            'home_team_id' => $homeTeam?->getKey(),
            'away_team_id' => $awayTeam?->getKey(),
            'home_team_display_name' => $this->competitorDisplayName($homeCompetitor),
            'away_team_display_name' => $this->competitorDisplayName($awayCompetitor),
            'home_team_abbreviation' => $this->competitorAbbreviation($homeCompetitor),
            'away_team_abbreviation' => $this->competitorAbbreviation($awayCompetitor),
            'home_score' => $dto->homeScore,
            'away_score' => $dto->awayScore,
            'home_linescores' => $dto->homeLinescores,
            'away_linescores' => $dto->awayLinescores,
            'status' => $dto->status,
            'period' => $dto->period,
            'game_clock' => $dto->gameClock,
            'venue_name' => $dto->venueName,
            'venue_city' => $dto->venueCity,
            'venue_state' => $dto->venueState,
            'broadcast_networks' => $dto->broadcastNetworks,
            ...$this->extraPartialGameAttributes($dto, $rawGame, $homeTeam, $awayTeam),
        ];
    }

    /**
     * @return array<string,mixed>
     */
    protected function extraPartialGameAttributes(GameData $dto, array $rawGame, ?Model $homeTeam, ?Model $awayTeam): array
    {
        return [];
    }

    /**
     * @return array<string,mixed>
     */
    protected function existingGameAttributes(
        GameData $dto,
        array $rawGame,
        Model $homeTeam,
        Model $awayTeam,
        Model $existingGame
    ): array {
        return $this->gameAttributes($dto, $rawGame, $homeTeam, $awayTeam);
    }

    /**
     * @return array<string,mixed>
     */
    protected function gameLookupAttributes(GameData $dto): array
    {
        return ['espn_event_id' => $dto->espnEventId];
    }

    protected function shouldUpdateExistingGame(Model $existingGame, GameData $dto, array $rawGame): bool
    {
        return true;
    }

    /**
     * @return class-string<Model>
     */
    protected function gameModelClass(): string
    {
        if (static::GAME_MODEL_CLASS === Model::class) {
            throw new \RuntimeException('GAME_MODEL_CLASS must be defined.');
        }

        return static::GAME_MODEL_CLASS;
    }

    /**
     * @param  array<string, mixed>  $rawGame
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    protected function resolveCompetitors(array $rawGame): array
    {
        $competition = $rawGame['competitions'][0] ?? data_get($rawGame, 'header.competitions.0', []);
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
     * @param  array<string,mixed>  $attributes
     */
    protected function shouldStorePartialGame(array $attributes): bool
    {
        return (bool) ($attributes['is_ncaa_tournament'] ?? false);
    }

    /**
     * @param  array<string,mixed>  $attributes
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

    protected function sportKey(): string
    {
        $parts = explode('\\', $this->gameModelClass());

        return strtolower($parts[2] ?? '');
    }
}
