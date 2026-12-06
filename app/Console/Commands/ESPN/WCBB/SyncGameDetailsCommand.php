<?php

namespace App\Console\Commands\ESPN\WCBB;

use App\Console\Commands\ESPN\AbstractSyncMissingPlayerStatsGameDetailsCommand;
use App\Jobs\ESPN\WCBB\FetchGameDetails;
use App\Models\WCBB\Game;

class SyncGameDetailsCommand extends AbstractSyncMissingPlayerStatsGameDetailsCommand
{
    protected const COMMAND_NAME = 'espn:sync-wcbb-game-details';

    protected const SPORT_CODE = 'WCBB';

    protected const GAME_MODEL_CLASS = Game::class;

    protected const GAME_DETAILS_JOB_CLASS = FetchGameDetails::class;

    protected function whereMissingDetails($query, string $gameModel): void
    {
        // WCBB deliberately has no play ingestion; box scores and final scores are the recovery inputs.
        $query->whereDoesntHave('playerStats')->orHas('teamStats', '<', 2)
            ->orWhere(fn ($final) => $final->where('status', 'STATUS_FINAL')
                ->where(fn ($scores) => $scores->whereNull('home_score')->orWhereNull('away_score')));
    }
}
