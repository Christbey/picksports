<?php

namespace App\Actions\ESPN\WCBB;

use App\Actions\ESPN\AbstractSummaryUpdatingSyncGameDetails;
use App\DataTransferObjects\ESPN\GameData;
use App\Models\WCBB\Game;
use App\Services\ESPN\WCBB\EspnService;
use App\Support\ScoreObservation;
use Illuminate\Database\Eloquent\Model;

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
}
