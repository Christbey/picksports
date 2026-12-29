<?php

namespace App\Services\CBB;

use App\Actions\CBB\CalculateElo;
use DomainException;
use Illuminate\Support\Collection;

final readonly class ReviewedScoreReplay
{
    public function __construct(private CalculateElo $calculator) {}

    /** Keep the original formula and venue assumptions on both sides of the comparison. */
    public function replay(Collection $games, Collection $history, array $corrections): array
    {
        $delta = $last = $trace = [];
        foreach ($games as $game) {
            $id = $game->id;
            $teams = ['home' => $game->home_team_id, 'away' => $game->away_team_id];
            $correction = $corrections[$id] ?? null;
            if (! $correction && empty($delta[$teams['home']]) && empty($delta[$teams['away']])) {
                continue;
            }
            $pair = $history->get($id, collect());
            if ($pair->count() !== 2 || $teams['home'] === $teams['away'] || $game->home_score === null || $game->away_score === null) {
                throw new DomainException("Incomplete game or Elo pair for {$id}.");
            }
            $rows = $pair->keyBy('team_id');
            foreach ($teams as $side => $team) {
                $row = $rows->get($team);
                if (! $row || ! is_numeric($row->elo_change) || ! is_numeric($row->elo_rating)) {
                    throw new DomainException("Missing Elo input for {$id}:{$team}.");
                }
                // Positive integer ratings were rounded after adding a one-decimal change.
                $before[$side] = (int) $row->elo_rating - (int) floor((float) $row->elo_change + 0.5);
                if (isset($last[$team]) && $last[$team] !== $before[$side]) {
                    throw new DomainException("Discontinuous Elo input for {$id}:{$team}.");
                }
                $adjusted[$side] = $before[$side] + ($delta[$team] ?? 0);
            }
            $control = clone $game;
            // These UConn games predate the postseason type fix. Isolate score effects.
            if (in_array($id, [5624, 5648, 5663], true)) {
                $control->season_type = '2';
            }
            $old = $this->calculator->previewChanges($control, $before['home'], $before['away']);
            if ($correction) {
                [$control->home_score, $control->away_score] = $correction['final'];
            }
            $new = $this->calculator->previewChanges($control, $adjusted['home'], $adjusted['away']);
            foreach ($teams as $side => $team) {
                $row = $rows[$team];
                if ($old[$side.'_change'] != $row->elo_change || $old[$side.'_new_elo'] != $row->elo_rating) {
                    throw new DomainException("Historical Elo does not reproduce for {$id}:{$team}.");
                }
                $last[$team] = $old[$side.'_new_elo'];
                $delta[$team] = $new[$side.'_new_elo'] - $last[$team];
            }
            $trace[$id] = ['event' => $game->espn_event_id, 'date' => $game->getRawOriginal('game_date'),
                'time' => $game->getRawOriginal('game_time'), 'score' => [$game->home_score, $game->away_score],
                'season_type' => $game->season_type, 'replay_type' => $control->season_type, 'neutral_site' => $game->neutral_site,
                'teams' => $teams, 'history' => $rows->pluck('id', 'team_id')->all(),
                'inputs' => $before, 'adjusted' => $adjusted, 'original' => $old, 'projected' => $new];
        }
        $closing = [];
        foreach (array_filter($delta) as $team => $difference) {
            $closing[$team] = [$last[$team], $last[$team] + $difference];
        }
        ksort($closing);
        if ($closing !== [97 => [1469, 1468], 157 => [1372, 1373], 315 => [1747, 1746]]
            || array_keys($trace) !== [2853, 5320, 997, 5409, 5434, 5502, 5538, 5561, 5624, 5648, 5663, 5669, 5672, 5678]) {
            throw new DomainException('The reviewed 2026 Elo scope or closing ratings changed.');
        }

        return compact('trace', 'closing');
    }
}
