<?php

namespace App\Console\Commands\ESPN\CFB;

use App\Console\Commands\ESPN\AbstractSyncMissingPlayerStatsGameDetailsCommand;
use App\Jobs\ESPN\CFB\FetchGameDetails;
use App\Models\CFB\Game;
use App\Services\CFB\Data\CfbDataReadiness;
use Illuminate\Database\Eloquent\Collection;

class SyncGameDetailsCommand extends AbstractSyncMissingPlayerStatsGameDetailsCommand
{
    protected const COMMAND_NAME = 'espn:sync-cfb-game-details';

    protected const SPORT_CODE = 'CFB';

    protected const GAME_MODEL_CLASS = Game::class;

    protected const GAME_DETAILS_JOB_CLASS = FetchGameDetails::class;

    protected function pendingGames(): Collection
    {
        $direction = $this->option('latest') ? 'desc' : 'asc';
        $query = Game::query()
            ->when($this->requiresFinalStatus(), fn ($query) => $query->where('status', 'STATUS_FINAL'))
            ->whereNotNull('espn_event_id')
            ->when($this->lookbackDays() !== null, fn ($query) => $query->whereDate('game_date', '>=', now()->copy()->subDays($this->lookbackDays())->toDateString()))
            ->when($this->daysForward() !== null, fn ($query) => $query->whereDate('game_date', '<=', now()->copy()->addDays($this->daysForward())->toDateString()))
            ->withExists(['playerStats', 'teamStats', 'plays'])
            ->orderBy('game_date', $direction)->orderBy('id', $direction);
        $refresh = (bool) $this->option('refresh-existing');
        $limit = max(0, (int) $this->option('limit'));
        $recentFinalDay = now()->subDay()->toDateString();
        $readiness = app(CfbDataReadiness::class);
        $pending = new Collection;
        foreach ($query->lazy(100) as $game) {
            $missing = ! $game->player_stats_exists || ! $game->team_stats_exists || ! $game->plays_exists;
            $recentFinal = $game->status === 'STATUS_FINAL'
                && substr((string) $game->getRawOriginal('game_date'), 0, 10) >= $recentFinalDay;
            if (! $refresh && ! $missing && ! $recentFinal) {
                $ready = true;
                foreach (['boxscore', 'plays'] as $component) {
                    $check = $readiness->acceptedCheck($game, $component);
                    if ($check === null || $check->state !== 'complete') {
                        $ready = false;
                        break;
                    }
                }
                if ($ready) {
                    continue;
                }
            }
            $pending->push($game);
            // Preserve the existing dispatch budget, after authoritative qualification.
            if ($limit > 0 && $pending->count() >= $limit) {
                break;
            }
        }

        return $pending;
    }
}
