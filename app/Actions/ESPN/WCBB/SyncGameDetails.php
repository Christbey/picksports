<?php

namespace App\Actions\ESPN\WCBB;

use App\Actions\ESPN\AbstractSummaryUpdatingSyncGameDetails;
use App\DataTransferObjects\ESPN\GameData;
use App\Models\WCBB\Game;
use App\Services\ESPN\WCBB\EspnService;
use App\Support\ScoreObservation;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

class SyncGameDetails extends AbstractSummaryUpdatingSyncGameDetails
{
    protected const GAME_MODEL_CLASS = Game::class;

    public function __construct(EspnService $espnService, SyncPlayerStats $syncPlayerStats, SyncTeamStats $syncTeamStats, SyncPlays $syncPlays)
    {
        parent::__construct($espnService, $syncPlayerStats, $syncTeamStats, $syncPlays);
    }

    protected function filterSummaryAttributes(array $updates, array $gameData, Model $game): array
    {
        $competitors = collect(data_get($gameData, 'header.competitions.0.competitors', []));
        $home = ScoreObservation::from(data_get($competitors->firstWhere('homeAway', 'home'), 'score'));
        $away = ScoreObservation::from(data_get($competitors->firstWhere('homeAway', 'away'), 'score'));
        $observedScores = $competitors->filter(fn ($competitor): bool => is_array($competitor)
            && array_key_exists('score', $competitor) && $competitor['score'] !== null)->count();
        if (in_array($updates['status'] ?? null, GameData::finalStatuses(), true) && $observedScores >= 2) {
            $this->assertFinalPairIdentity($gameData, $game);
        }
        // Match the schedule's observed-pair contract using the fresh locked Game.
        if (in_array($game->status, GameData::finalStatuses(), true) && ($home === null || $away === null)) {
            $updates['home_score'] = $game->home_score;
            $updates['away_score'] = $game->away_score;
        } else {
            $updates['home_score'] = $home;
            $updates['away_score'] = $away;
        }

        return $updates;
    }

    private function assertFinalPairIdentity(array $gameData, Model $game): void
    {
        $refuse = static function (): never {
            throw new InvalidArgumentException('WCBB final summary identity does not match the current game.');
        };
        $identifier = static function (mixed $value): ?string {
            if ((is_string($value) || is_int($value)) && preg_match('/\A[1-9][0-9]{0,49}\z/D', (string) $value) === 1) {
                return (string) $value;
            }

            return null;
        };
        $integer = static function (mixed $value): ?int {
            if ((is_int($value) || is_string($value)) && preg_match('/\A[1-9][0-9]{0,8}\z/D', (string) $value) === 1) {
                return (int) $value;
            }

            return null;
        };
        $header = $gameData['header'] ?? null;
        if (! is_array($header) || $identifier($header['id'] ?? null) === null
            || $identifier($header['id']) !== $identifier($game->espn_event_id)
            || $integer(data_get($header, 'season.year')) === null
            || $integer(data_get($header, 'season.year')) !== $integer($game->season)
            || $integer(data_get($header, 'season.type')) === null
            || $integer(data_get($header, 'season.type')) !== $integer($game->season_type)) {
            $refuse();
        }
        $competitions = $header['competitions'] ?? null;
        if (! is_array($competitions) || ! array_is_list($competitions) || count($competitions) !== 1
            || $identifier(data_get($competitions, '0.id')) !== $identifier($header['id'])) {
            $refuse();
        }
        $competitors = $competitions[0]['competitors'] ?? null;
        if (! is_array($competitors) || ! array_is_list($competitors) || count($competitors) !== 2) {
            $refuse();
        }
        $providerIds = [];
        foreach ($competitors as $competitor) {
            if (! is_array($competitor)) {
                $refuse();
            }
            $side = $competitor['homeAway'] ?? null;
            $providerId = $identifier(data_get($competitor, 'team.id'));
            if (! in_array($side, ['home', 'away'], true) || isset($providerIds[$side]) || $providerId === null) {
                $refuse();
            }
            $providerIds[$side] = $providerId;
        }
        if (count($providerIds) !== 2 || $providerIds['home'] === $providerIds['away']
            || ! $game->home_team_id || ! $game->away_team_id || (int) $game->home_team_id === (int) $game->away_team_id) {
            $refuse();
        }
        // The owning identity transaction already holds the current Game; never reuse loaded Team relations.
        $teams = $game->getConnection()->table('wcbb_teams')
            ->whereIn('id', [$game->home_team_id, $game->away_team_id])->orderBy('id')->lockForUpdate()->get(['id', 'espn_id'])->keyBy('id');
        if ($teams->count() !== 2 || $identifier($teams->get($game->home_team_id)?->espn_id) !== $providerIds['home']
            || $identifier($teams->get($game->away_team_id)?->espn_id) !== $providerIds['away']) {
            $refuse();
        }
        $bindings = $game->getConnection()->table('wcbb_teams')
            ->whereIn('espn_id', array_values($providerIds))->orderBy('id')->lockForUpdate()->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $expected = [(int) $game->home_team_id, (int) $game->away_team_id];
        sort($expected);
        if ($bindings !== $expected) {
            $refuse();
        }
    }
}
