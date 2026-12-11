<?php

namespace App\Console\Commands\ESPN\WCBB;

use App\Console\Commands\ESPN\AbstractSyncMissingPlayerStatsGameDetailsCommand;
use App\DataTransferObjects\ESPN\GameData;
use App\Jobs\ESPN\WCBB\FetchGameDetails;
use App\Models\WCBB\Game;
use Illuminate\Database\Eloquent\Collection;

class SyncGameDetailsCommand extends AbstractSyncMissingPlayerStatsGameDetailsCommand
{
    protected const COMMAND_NAME = 'espn:sync-wcbb-game-details';

    protected const SPORT_CODE = 'WCBB';

    protected const GAME_MODEL_CLASS = Game::class;

    protected const GAME_DETAILS_JOB_CLASS = FetchGameDetails::class;

    protected function pendingGames(): Collection
    {
        // Filter before the shared dispatch limit; future fixtures have no box scores yet.
        return parent::pendingGames()
            ->whereIn('status', [...GameData::finalStatuses(), ...GameData::inProgressStatuses()])
            ->values();
    }

    protected function whereMissingDetails($query, string $gameModel): void
    {
        // WCBB deliberately has no play ingestion; box scores and final scores are the recovery inputs.
        $query->whereDoesntHave('playerStats')->orHas('teamStats', '<', 2)
            ->orWhere(fn ($final) => $final->where('status', 'STATUS_FINAL')
                ->where(function ($scores) use ($gameModel): void {
                    $scores->whereNull('home_score')->orWhereNull('away_score');
                    foreach (['home', 'away'] as $side) {
                        $scores->orWhereHas('teamStats', fn ($stats) => $stats
                            ->whereColumn('team_id', (new $gameModel)->getTable().'.'.$side.'_team_id')
                            ->where(fn ($points) => $points->whereNull('points')
                                ->orWhereColumn('points', '!=', (new $gameModel)->getTable().'.'.$side.'_score')));
                    }
                }));
    }
}
