<?php

namespace App\Services\Validation;

use App\Models\CFB\Game;
use App\Support\CFB\CfbGameStart;
use Illuminate\Support\Facades\DB;
use LengthException;

/** Eligibility observation only; no prop fetch, preparation, scoring, dispatch or receipt creation. */
final class CfbPropHeartbeatWorkload
{
    public function inspect(): array
    {
        $day = now('America/Chicago')->startOfDay();
        $rows = DB::table('cfb_games')->where('status', 'STATUS_SCHEDULED')->whereNotNull('odds_api_event_id')
            ->whereDate('game_date', '>=', $day->copy()->subDay()->toDateString())
            ->whereDate('game_date', '<=', $day->copy()->addDay()->toDateString())
            ->orderBy('game_date')->orderBy('id')->limit(201)->select(['id', 'espn_event_id', 'game_date', 'game_time'])
            ->selectRaw('CASE WHEN LENGTH(kickoff_observation) <= 1024 THEN kickoff_observation ELSE NULL END AS kickoff_observation')->get();
        if ($rows->count() > 200) {
            throw new LengthException('CFB heartbeat calendar capacity exceeded.');
        }
        $eligible = $unknown = 0;
        foreach ($rows as $row) {
            $game = new Game;
            $game->setRawAttributes((array) $row, true);
            $kickoff = CfbGameStart::for($game);
            if ($kickoff === null) {
                $unknown++;
            } elseif ($kickoff->setTimezone('America/Chicago')->toDateString() === $day->toDateString() && $kickoff->gt(now())) {
                $eligible++;
            }
        }

        return ['eligible_games' => $eligible, 'unknown_kickoff_games' => $unknown];
    }
}
