<?php

namespace App\Actions\OddsApi\CBB;

use App\Actions\OddsApi\AbstractCollegeBasketballSyncOddsForGames;
use App\Models\CBB\Game;
use App\Services\CBB\CbbOddsWriteGuard;
use App\Services\OddsApi\GameOddsSnapshotRecorder;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

class SyncOddsForGames extends AbstractCollegeBasketballSyncOddsForGames
{
    protected const SPORT_KEY = 'basketball_ncaab';

    protected const GAME_MODEL_CLASS = Game::class;

    /** Prefer a unique exact pair; never turn ambiguous fuzzy evidence into first-row identity. */
    protected function matchEvent(array $event, string $oddsSportKey, ?int $daysAhead = null): ?Model
    {
        $eventTime = $this->eventCommenceTime($event);
        if ($eventTime === null || ! is_string($event['home_team'] ?? null) || ! is_string($event['away_team'] ?? null)
            || $this->oddsApiService->normalizeTeamName($event['home_team']) === ''
            || $this->oddsApiService->normalizeTeamName($event['away_team']) === '') {
            return null;
        }
        $games = $this->localGamesQuery($oddsSportKey, $daysAhead)
            ->with(['homeTeam', 'awayTeam'])
            ->whereDate('game_date', '>=', $eventTime->copy()->subDay()->toDateString())
            ->whereDate('game_date', '<=', $eventTime->copy()->addDay()->toDateString())
            ->get()->filter(fn (Model $game) => $this->gameFallsWithinEventTimeTolerance($game, $eventTime));
        $exact = $games->filter(fn (Model $game) => $this->exactTeamAlias((string) $event['home_team'], $this->homeTeamNames($game))
            && $this->exactTeamAlias((string) $event['away_team'], $this->awayTeamNames($game)));
        if ($exact->count() > 1) {
            return null;
        }
        $home = $this->oddsApiService->mappedEspnTeamName($oddsSportKey, (string) $event['home_team']);
        $away = $this->oddsApiService->mappedEspnTeamName($oddsSportKey, (string) $event['away_team']);
        $mapped = $games->filter(fn () => false);
        $hasHomeAlias = $home !== null && $this->oddsApiService->normalizeTeamName($home) !== '';
        $hasAwayAlias = $away !== null && $this->oddsApiService->normalizeTeamName($away) !== '';
        if ($hasHomeAlias || $hasAwayAlias) {
            $homeAlias = $hasHomeAlias ? $home : $event['home_team'];
            $awayAlias = $hasAwayAlias ? $away : $event['away_team'];
            $mapped = $games->filter(fn (Model $game) => $this->exactTeamAlias($homeAlias, $this->homeTeamNames($game))
                && $this->exactTeamAlias($awayAlias, $this->awayTeamNames($game)));
        }
        if ($mapped->count() > 1) {
            return null;
        }
        if ($exact->count() === 1) {
            if ($mapped->count() === 1 && ! $mapped->first()->is($exact->first())) {
                return null;
            }

            return $exact->first();
        }
        if ($mapped->count() === 1) {
            return $mapped->first();
        }
        // Mappings were resolved above as complete exact pairs. Do not re-enter
        // the shared helper's permissive manual-mapping substring shortcut.
        $fuzzy = $games->filter(fn (Model $game) => $this->oddsApiService->fuzzyMatchTeams(
            $event['home_team'], $event['away_team'], $this->homeTeamNames($game), $this->awayTeamNames($game), $this->matchThreshold(), null,
        ));

        return $fuzzy->count() === 1 ? $fuzzy->first() : null;
    }

    private function exactTeamAlias(string $source, array $aliases): bool
    {
        $normalized = $this->oddsApiService->normalizeTeamName($source);
        if ($normalized === '') {
            return false;
        }
        foreach ($aliases as $alias) {
            if ($this->oddsApiService->normalizeTeamName($alias) === $normalized) {
                return true;
            }
        }

        return false;
    }

    protected function persistMatchedOdds(Model $game, array $event, array $extractedOddsData): void
    {
        if (! $game instanceof Game || ! is_string($event['id'] ?? null)) {
            throw new RuntimeException('A CBB odds identity is required.');
        }
        app(CbbOddsWriteGuard::class)->persist($game, $event['id'], function (Game $locked) use ($event, $extractedOddsData): array {
            $this->gameOddsSnapshotRecorder ??= app(GameOddsSnapshotRecorder::class);
            $this->gameOddsSnapshotRecorder->record($this->snapshotSportKey(), $locked, $event, $extractedOddsData);
            $projection = ['odds_api_event_id' => $event['id'], 'odds_data' => $extractedOddsData, 'odds_updated_at' => now()->toImmutable()];
            if (! $locked->update($projection)) {
                throw new RuntimeException('CBB odds projection was refused.');
            }

            return $projection;
        });
    }
}
