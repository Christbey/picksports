<?php

namespace App\Actions\ESPN\CBB;

use App\Actions\ESPN\AbstractBasketballSyncTeamStats;
use App\Models\CBB\Team;
use App\Models\CBB\TeamStat;

class SyncTeamStats extends AbstractBasketballSyncTeamStats
{
    protected const TEAM_MODEL_CLASS = Team::class;

    protected const TEAM_STAT_MODEL_CLASS = TeamStat::class;

    protected const TEAM_TYPE_MODE = 'home_away';

    protected function calculatePossessions(array $stats): ?float
    {
        foreach (['fieldGoalsAttempted', 'offensiveRebounds', 'turnovers', 'freeThrowsAttempted'] as $field) {
            if (! isset($stats[$field]) || ! is_numeric($stats[$field])) {
                return null;
            }
        }
        $fga = $stats['fieldGoalsAttempted'];
        $oreb = $stats['offensiveRebounds'];
        $turnovers = $stats['turnovers'];
        $fta = $stats['freeThrowsAttempted'];

        return $fga - $oreb + $turnovers + (0.4 * $fta);
    }
}
