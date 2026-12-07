<?php

namespace App\Services\CBB\Data;

use App\Models\CBB\Game;
use App\Models\CBB\Team;
use App\Models\CBB\TeamStat;

class CbbTeamTotalsAdmission
{
    private const MAP = ['field_goals_made' => 'fieldGoalsMade', 'field_goals_attempted' => 'fieldGoalsAttempted', 'three_point_made' => 'threePointFieldGoalsMade', 'three_point_attempted' => 'threePointFieldGoalsAttempted', 'free_throws_made' => 'freeThrowsMade', 'free_throws_attempted' => 'freeThrowsAttempted', 'rebounds' => 'totalRebounds', 'offensive_rebounds' => 'offensiveRebounds', 'defensive_rebounds' => 'defensiveRebounds', 'assists' => 'assists', 'turnovers' => 'turnovers', 'steals' => 'steals', 'blocks' => 'blocks', 'fouls' => 'fouls', 'points' => 'points', 'possessions' => 'possessions', 'fast_break_points' => 'fastBreakPoints', 'points_in_paint' => 'pointsInPaint', 'second_chance_points' => 'secondChancePoints', 'bench_points' => 'benchPoints', 'biggest_lead' => 'biggestLead', 'times_tied' => 'timesTied', 'lead_changes' => 'leadChanges'];

    public function ownedEmptyPair(array $data, Game $game): bool
    {
        if ((string) data_get($data, 'header.id') !== (string) $game->espn_event_id || (int) data_get($data, 'header.season.year') !== (int) $game->season) {
            return false;
        }
        $sections = data_get($data, 'boxscore.teams');
        if (! is_array($sections) || count($sections) !== 2) {
            return false;
        }
        $expected = Team::on($game->getConnectionName())->whereIn('id', [$game->home_team_id, $game->away_team_id])->pluck('espn_id')->map(fn ($id) => (string) $id)->sort()->values()->all();
        $ids = [];
        foreach ($sections as $section) {
            if (! is_array($section) || ! array_key_exists('statistics', $section) || $section['statistics'] !== []) {
                return false;
            }
            $ids[] = (string) data_get($section, 'team.id');
        }
        sort($ids);

        return count($expected) === 2 && $ids === $expected;
    }

    /** Mirrors the existing writer's projected fields solely to refuse observed-field loss. */
    public function candidateRows(array $data, Game $game, callable $parse): ?array
    {
        $sections = data_get($data, 'boxscore.teams');
        if (! is_array($sections) || $sections === []) {
            return null;
        }
        $rows = [];
        foreach ($sections as $section) {
            if (! is_array($section) || ! is_array($section['statistics'] ?? null) || $section['statistics'] === []) {
                return null;
            }
            $team = Team::on($game->getConnectionName())->where('espn_id', data_get($section, 'team.id'))->first();
            if ($team === null || ! in_array((int) $team->id, [(int) $game->home_team_id, (int) $game->away_team_id], true) || isset($rows[$team->id])) {
                return null;
            }
            $stats = $parse($section['statistics']);
            if ($stats === null) {
                return null;
            }
            $attributes = [];
            foreach (self::MAP as $field => $source) {
                $attributes[$field] = $stats[$source] ?? null;
            }
            if ($attributes['points'] === null && count(array_filter(array_intersect_key($attributes, array_flip(['field_goals_made', 'field_goals_attempted', 'three_point_made', 'three_point_attempted', 'free_throws_made', 'free_throws_attempted'])), fn ($v) => $v !== null)) === 6) {
                $attributes['points'] = 2 * $attributes['field_goals_made'] + $attributes['three_point_made'] + $attributes['free_throws_made'];
            }
            if ($attributes['possessions'] === null && collect(['field_goals_attempted', 'offensive_rebounds', 'turnovers', 'free_throws_attempted'])->every(fn ($f) => $attributes[$f] !== null)) {
                $attributes['possessions'] = $attributes['field_goals_attempted'] - $attributes['offensive_rebounds'] + $attributes['turnovers'] + (float) config('cbb.metrics.possession_coefficient', 0.4) * $attributes['free_throws_attempted'];
            }
            $rows[$team->id] = $attributes;
        }

        return $rows;
    }

    public function preserves(Game $game, array $incoming): bool
    {
        foreach (TeamStat::on($game->getConnectionName())->where('game_id', $game->id)->orderBy('team_id')->lockForUpdate()->get() as $old) {
            if (! isset($incoming[$old->team_id])) {
                return false;
            }
            foreach (self::MAP as $field => $unused) {
                if ($old->{$field} !== null && ($incoming[$old->team_id][$field] ?? null) === null) {
                    return false;
                }
            }
        }

        return true;
    }
}
