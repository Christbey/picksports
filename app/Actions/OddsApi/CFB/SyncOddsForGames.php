<?php

namespace App\Actions\OddsApi\CFB;

use App\Actions\OddsApi\AbstractSyncOddsForGames;
use App\Models\CFB\Game;
use App\Models\SportEventProviderMapping;
use App\Support\CFB\CfbGameStart;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class SyncOddsForGames extends AbstractSyncOddsForGames
{
    protected const SPORT_KEY = 'americanfootball_ncaaf';

    protected const GAME_MODEL_CLASS = Game::class;

    protected const MATCH_THRESHOLD = 85.0;

    protected function matchEvent(array $event, string $oddsSportKey, ?int $daysAhead = null): ?Model
    {
        $event['home_team'] = $this->normalizeSchoolLabel((string) $event['home_team']);
        $event['away_team'] = $this->normalizeSchoolLabel((string) $event['away_team']);

        $game = parent::matchEvent($event, $oddsSportKey, $daysAhead);

        if ($game === null && ($eventTime = $this->eventCommenceTime($event)) !== null) {
            $matches = $this->localGamesQuery($oddsSportKey, $daysAhead)
                ->where('neutral_site', true)
                ->whereDate('game_date', '>=', $eventTime->copy()->subDay()->toDateString())
                ->whereDate('game_date', '<=', $eventTime->copy()->addDay()->toDateString())
                ->with(['homeTeam', 'awayTeam'])->get()
                ->filter(function (Game $candidate) use ($event, $eventTime): bool {
                    $start = CfbGameStart::for($candidate);

                    return $start !== null
                        && abs($start->diffInMinutes($eventTime, false)) <= $this->maxEventTimeDifferenceMinutes()
                        && $this->hasReversedNeutralSides($event, $candidate);
                });
            $game = $matches->count() === 1 ? $matches->first() : null;
        }

        if ($game === null) {
            return null;
        }

        $mappedEventId = SportEventProviderMapping::query()
            ->where('provider', 'odds_api')
            ->where('provider_event_id', (string) $event['id'])
            ->value('sport_event_id');

        if ($mappedEventId !== null && (int) $game->sport_event_id !== (int) $mappedEventId) {
            return null;
        }

        return $game;
    }

    protected function extractOddsDataForGame(array $event, Model $game): array
    {
        if ($this->hasReversedNeutralSides($event, $game)) {
            // Outcomes retain their provider team names and prices. Only the
            // side labels used by quote normalization follow our game identity.
            [$event['home_team'], $event['away_team']] = [$event['away_team'], $event['home_team']];
        }

        return parent::extractOddsDataForGame($event, $game);
    }

    private function hasReversedNeutralSides(array $event, Model $game): bool
    {
        return (bool) $game->neutral_site
            && in_array($this->normalizeSchoolLabel((string) $event['home_team']), $this->awayTeamNames($game), true)
            && in_array($this->normalizeSchoolLabel((string) $event['away_team']), $this->homeTeamNames($game), true);
    }

    protected function homeTeamNames(Model $game): array
    {
        return $this->schoolIdentityTeamNames($game->homeTeam);
    }

    protected function awayTeamNames(Model $game): array
    {
        return $this->schoolIdentityTeamNames($game->awayTeam);
    }

    /**
     * @return list<string>
     */
    private function schoolIdentityTeamNames(mixed $team): array
    {
        $school = $this->normalizeSchoolLabel((string) ($team->school ?? ''));

        if ($school === '') {
            return [];
        }

        return array_values(array_unique([
            $school,
            $this->normalizeSchoolLabel($school.' '.($team->mascot ?? '')),
        ]));
    }

    private function normalizeSchoolLabel(string $name): string
    {
        return Str::of($name)->ascii()->lower()
            ->replace(["'", '’'], '')
            ->replaceMatches('/\bappalachian state\b/', 'app state')
            ->replaceMatches('/\bumass\b/', 'massachusetts')
            ->squish()->toString();
    }
}
