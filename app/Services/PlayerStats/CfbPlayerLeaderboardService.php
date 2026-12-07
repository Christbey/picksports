<?php

namespace App\Services\PlayerStats;

use App\Models\CFB\PlayerStat;
use App\Services\CFB\Data\CfbPlayerCreditConsumer;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class CfbPlayerLeaderboardService
{
    public const OBSERVATION_POLICY = 'cfb-effective-observed-stat-games-v1';

    public function hasAffectedScope(?int $season = null, array $seasonTypeCandidates = []): bool
    {
        $scopes = app(CfbPlayerCreditConsumer::class)->affectedScopes();
        if ($scopes === []) {
            return false;
        }

        return PlayerStat::query()->where(function ($query) use ($scopes): void {
            foreach ($scopes as $game => $players) {
                $query->orWhere(fn ($q) => $q->where('game_id', $game)->whereIn('player_id', array_keys($players)));
            }
        })->whereHas('game', fn ($game) => $game->where('status', config('cfb.statuses.final'))
            ->when($season !== null, fn ($q) => $q->where('season', $season))
            ->when($seasonTypeCandidates !== [], fn ($q) => $q->whereIn('season_type', $seasonTypeCandidates)))->exists();
    }

    /**
     * @param  array<int, int|string>  $seasonTypeCandidates
     * @return Collection<int, array<string, mixed>>
     */
    public function execute(
        int $minGames = 4,
        ?int $season = null,
        array $seasonTypeCandidates = [],
    ): Collection {
        $credit = app(CfbPlayerCreditConsumer::class);
        $observed = '('.implode(' OR ', array_map(fn ($field) => 'cfb_player_stats.'.$field.' IS NOT NULL', CfbPlayerCreditConsumer::statFields())).')';
        $observedGames = 'COUNT(DISTINCT CASE WHEN '.$observed.' THEN cfb_player_stats.game_id END)';
        $query = PlayerStat::query()
            ->join('cfb_players', 'cfb_players.id', '=', 'cfb_player_stats.player_id')
            ->join('cfb_games', 'cfb_games.id', '=', 'cfb_player_stats.game_id')
            ->leftJoin('cfb_teams', 'cfb_teams.id', '=', 'cfb_players.team_id')
            ->where('cfb_games.status', config('cfb.statuses.final'))
            ->selectRaw('
                cfb_player_stats.player_id,
                '.$observedGames.' as games_played,
                COUNT(*) as stored_rows,
                SUM(CASE WHEN '.$observed.' THEN 0 ELSE 1 END) as identity_only_rows,
                SUM(COALESCE(cfb_player_stats.passing_yards, 0)) as passing_yards,
                SUM(COALESCE(cfb_player_stats.rushing_yards, 0)) as rushing_yards,
                SUM(COALESCE(cfb_player_stats.receiving_yards, 0)) as receiving_yards,
                SUM(COALESCE(cfb_player_stats.passing_touchdowns, 0)) as passing_touchdowns,
                SUM(COALESCE(cfb_player_stats.rushing_touchdowns, 0)) as rushing_touchdowns,
                SUM(COALESCE(cfb_player_stats.receiving_touchdowns, 0)) as receiving_touchdowns,
                SUM(COALESCE(cfb_player_stats.receptions, 0)) as receptions,
                SUM(COALESCE(cfb_player_stats.receiving_targets, 0)) as receiving_targets,
                SUM(COALESCE(cfb_player_stats.rushing_attempts, 0)) as rushing_attempts,
                SUM(COALESCE(cfb_player_stats.passing_completions, 0)) as passing_completions,
                SUM(COALESCE(cfb_player_stats.passing_attempts, 0)) as passing_attempts,
                SUM(COALESCE(cfb_player_stats.interceptions_thrown, 0)) as interceptions_thrown,
                SUM(COALESCE(cfb_player_stats.tackles_total, 0)) as tackles_total,
                SUM(COALESCE(cfb_player_stats.sacks, 0)) as sacks,
                SUM(COALESCE(cfb_player_stats.interceptions, 0)) as defensive_interceptions,
                SUM(COALESCE(cfb_player_stats.passes_defended, 0)) as passes_defended,
                SUM(COALESCE(cfb_player_stats.fumbles_recovered, 0)) as fumbles_recovered,
                SUM(COALESCE(cfb_player_stats.field_goals_made, 0)) as field_goals_made,
                SUM(COALESCE(cfb_player_stats.field_goals_attempted, 0)) as field_goals_attempted,
                SUM(COALESCE(cfb_player_stats.extra_points_made, 0)) as extra_points_made,
                SUM(COALESCE(cfb_player_stats.extra_points_attempted, 0)) as extra_points_attempted,
                cfb_players.id as player_ref_id,
                cfb_players.full_name,
                cfb_players.headshot_url,
                cfb_players.position,
                cfb_players.jersey_number,
                cfb_teams.id as team_id,
                cfb_teams.school as team_school,
                cfb_teams.mascot as team_mascot,
                cfb_teams.abbreviation as team_abbreviation
            ')
            ->groupBy([
                'cfb_player_stats.player_id',
                'cfb_players.id',
                'cfb_players.full_name',
                'cfb_players.headshot_url',
                'cfb_players.position',
                'cfb_players.jersey_number',
                'cfb_teams.id',
                'cfb_teams.school',
                'cfb_teams.mascot',
                'cfb_teams.abbreviation',
            ])
            ->havingRaw($observedGames.' >= ?', [$minGames])->havingRaw($observedGames.' > 0');

        if ($season !== null) {
            $query->where('cfb_games.season', $season);
        }

        if ($seasonTypeCandidates !== []) {
            $query->whereIn('cfb_games.season_type', $seasonTypeCandidates);
        }

        foreach (self::FIELDS as $field => $alias) {
            $query->selectRaw('COUNT(DISTINCT CASE WHEN cfb_player_stats.'.$field.' IS NOT NULL THEN cfb_player_stats.game_id END) as '.$alias.'_samples');
        }
        $affectedPlayers = collect($credit->affectedScopes())->flatMap(fn ($players) => array_keys($players))->unique()->values();
        if ($affectedPlayers->count() > 500) {
            throw new \RuntimeException('Bounded CFB credit leaderboard player scope exceeded.');
        }
        // Only this finite policy cohort can change eligibility/rank after SQL aggregation.
        // Keep enough ordinary candidates to fill the public cap after exclusions, and
        // include every affected candidate even if its raw rank was below that window.
        $ranked = (clone $query)->orderByDesc(DB::raw('(SUM(COALESCE(cfb_player_stats.passing_yards, 0)) + SUM(COALESCE(cfb_player_stats.rushing_yards, 0)) + SUM(COALESCE(cfb_player_stats.receiving_yards, 0))) / NULLIF('.$observedGames.', 0)'))
            ->orderBy('cfb_player_stats.player_id');
        $grouped = (clone $ranked)->limit(1000 + $affectedPlayers->count())->get();
        if ($affectedPlayers->isNotEmpty()) {
            $grouped = $grouped->concat((clone $query)->whereIn('cfb_player_stats.player_id', $affectedPlayers)->get())->unique('player_id')->values();
        }
        $affected = PlayerStat::query()->whereIn('player_id', $grouped->pluck('player_id'))->where(function ($query) use ($credit): void {
            foreach ($credit->affectedScopes() as $gameId => $players) {
                $query->orWhere(fn ($scope) => $scope->where('game_id', $gameId)->whereIn('player_id', array_keys($players)));
            }
            if ($credit->affectedScopes() === []) {
                $query->whereRaw('1=0');
            }
        })->whereHas('game', fn ($game) => $game->where('status', config('cfb.statuses.final'))
            ->when($season !== null, fn ($q) => $q->where('season', $season))
            ->when($seasonTypeCandidates !== [], fn ($q) => $q->whereIn('season_type', $seasonTypeCandidates)))->limit(501)->get();
        if ($affected->count() > 500) {
            throw new \RuntimeException('Bounded CFB credit leaderboard scope exceeded.');
        }
        $proofs = $credit->proofs($affected);

        return $grouped->map(fn ($row) => $this->mapObservedRow($row, $affected->where('player_id', $row->player_id), $proofs, $credit))
            ->filter(fn ($row) => $row['games_played'] >= $minGames && $row['games_played'] > 0)
            ->sortByDesc(fn ($row) => $row['observed_per_game']['total_yards'] ?? -INF)->take(1000)->values();
    }

    private const FIELDS = [
        'passing_yards' => 'passing_yards', 'rushing_yards' => 'rushing_yards', 'receiving_yards' => 'receiving_yards',
        'passing_touchdowns' => 'passing_touchdowns', 'rushing_touchdowns' => 'rushing_touchdowns', 'receiving_touchdowns' => 'receiving_touchdowns',
        'receptions' => 'receptions', 'receiving_targets' => 'receiving_targets', 'rushing_attempts' => 'rushing_attempts',
        'passing_completions' => 'passing_completions', 'passing_attempts' => 'passing_attempts', 'interceptions_thrown' => 'interceptions_thrown',
        'tackles_total' => 'tackles_total', 'sacks' => 'sacks', 'interceptions' => 'defensive_interceptions', 'passes_defended' => 'passes_defended',
        'fumbles_recovered' => 'fumbles_recovered', 'field_goals_made' => 'field_goals_made', 'field_goals_attempted' => 'field_goals_attempted',
        'extra_points_made' => 'extra_points_made', 'extra_points_attempted' => 'extra_points_attempted',
    ];

    private function mapObservedRow(object $row, Collection $affected, array $proofs, CfbPlayerCreditConsumer $credit): array
    {
        $excluded = [];
        $authority = [];
        foreach ($affected as $stat) {
            $rawObserved = collect(CfbPlayerCreditConsumer::statFields())->contains(fn ($field) => is_numeric($stat->{$field}));
            if ($rawObserved && ! $credit->hasObservation($stat, $proofs)) {
                $row->games_played--;
            }
            foreach (self::FIELDS as $field => $alias) {
                if (! $credit->affectedField($stat, $field)) {
                    continue;
                }
                $state = $credit->state($stat, $field, $proofs);
                if ($credit->value($stat, $field, $proofs) === null) {
                    if (is_numeric($stat->{$field})) {
                        $row->{$alias} -= (float) $stat->{$field};
                        $row->{$alias.'_samples'}--;
                    }
                    $excluded[$field][$state['state'] ?? 'unavailable'] = ($excluded[$field][$state['state'] ?? 'unavailable'] ?? 0) + 1;
                }
            }
            $authority[] = $credit->publicProof($stat, $proofs, array_keys(self::FIELDS));
        }
        $data = $this->mapRow($row);
        $games = (int) $row->games_played;
        $coverage = $subtotals = $observedAverages = [];
        foreach (self::FIELDS as $field => $alias) {
            $samples = (int) $row->{$alias.'_samples'};
            $complete = $games > 0 && $samples === $games && ($excluded[$field] ?? []) === [];
            $subtotals[$field] = $samples > 0 ? (float) $row->{$alias} : null;
            $observedAverages[$field] = $samples > 0 ? round((float) $row->{$alias} / $samples, 3) : null;
            $coverage[$field] = ['observed_games' => $samples, 'eligible_observed_stat_games' => $games,
                'complete' => $complete, 'excluded_authority_states' => $excluded[$field] ?? []];
        }
        $rate = function (array $fields, int $precision = 1) use ($coverage, $subtotals, $games): ?float {
            foreach ($fields as $field) {
                if (! $coverage[$field]['complete']) {
                    return null;
                }
            }

            return round(array_sum(array_map(fn ($field) => $subtotals[$field], $fields)) / max(1, $games), $precision);
        };
        $rates = ['passing_yards_per_game' => ['passing_yards'], 'passing_touchdowns_per_game' => ['passing_touchdowns'],
            'interceptions_thrown_per_game' => ['interceptions_thrown'], 'rushing_yards_per_game' => ['rushing_yards'],
            'rushing_touchdowns_per_game' => ['rushing_touchdowns'], 'receptions_per_game' => ['receptions'], 'receiving_yards_per_game' => ['receiving_yards'],
            'tackles_per_game' => ['tackles_total'], 'sacks_per_game' => ['sacks'], 'def_interceptions_per_game' => ['interceptions'],
            'passes_defended_per_game' => ['passes_defended'], 'fumbles_recovered_per_game' => ['fumbles_recovered'],
            'field_goals_made_per_game' => ['field_goals_made'], 'extra_points_made_per_game' => ['extra_points_made'],
            'points_per_game' => ['passing_yards', 'rushing_yards', 'receiving_yards'],
            'rebounds_per_game' => ['passing_touchdowns', 'rushing_touchdowns', 'receiving_touchdowns'],
            'assists_per_game' => ['receptions'], 'steals_per_game' => ['passing_yards'], 'blocks_per_game' => ['rushing_yards'],
            'minutes_per_game' => ['rushing_attempts', 'receiving_targets']];
        foreach ($rates as $key => $fields) {
            $data[$key] = $rate($fields, str_contains($key, 'touchdowns') || $key === 'rebounds_per_game' ? 2 : 1);
        }
        foreach (['completion_percentage' => ['passing_completions', 'passing_attempts', 100],
            'catch_percentage' => ['receptions', 'receiving_targets', 100], 'yards_per_carry' => ['rushing_yards', 'rushing_attempts', 1],
            'field_goal_percentage_special' => ['field_goals_made', 'field_goals_attempted', 100],
            'extra_point_percentage' => ['extra_points_made', 'extra_points_attempted', 100]] as $key => [$numerator, $denominator, $scale]) {
            $data[$key] = $coverage[$numerator]['complete'] && $coverage[$denominator]['complete']
                ? round($subtotals[$denominator] > 0 ? $subtotals[$numerator] / $subtotals[$denominator] * $scale : 0.0, 1) : null;
        }
        $data['field_goal_percentage'] = $data['completion_percentage'];
        $data['three_point_percentage'] = $data['catch_percentage'];
        $data['free_throw_percentage'] = $data['yards_per_carry'];
        $yardValues = array_filter(array_intersect_key($subtotals, array_flip(['passing_yards', 'rushing_yards', 'receiving_yards'])), fn ($value) => $value !== null);
        $subtotals['total_yards'] = $yardValues === [] ? null : array_sum($yardValues);
        $observedAverages['total_yards'] = $subtotals['total_yards'] === null || $games === 0 ? null : round($subtotals['total_yards'] / $games, 1);
        $data['field_samples'] = array_map(fn ($field) => $field['observed_games'], $coverage);
        $data['field_coverage'] = $coverage;
        $data['observed_subtotals'] = $subtotals;
        $data['observed_per_game'] = $observedAverages;
        $data['games_played_semantics'] = 'observed_stat_games_not_participation';
        $data['identity_only_rows_excluded'] = (int) $row->identity_only_rows;
        if ($authority !== []) {
            $data['field_authority'] = $authority;
        }

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    private function mapRow(object $row): array
    {
        $games = max(1, (int) $row->games_played);
        $passingYards = (float) $row->passing_yards;
        $rushingYards = (float) $row->rushing_yards;
        $receivingYards = (float) $row->receiving_yards;
        $totalYards = $passingYards + $rushingYards + $receivingYards;
        $touchdowns = (float) $row->passing_touchdowns + (float) $row->rushing_touchdowns + (float) $row->receiving_touchdowns;
        $touches = (float) $row->rushing_attempts + (float) $row->receiving_targets;

        $compPct = ((float) $row->passing_attempts) > 0
            ? (((float) $row->passing_completions / (float) $row->passing_attempts) * 100)
            : 0.0;
        $catchPct = ((float) $row->receiving_targets) > 0
            ? (((float) $row->receptions / (float) $row->receiving_targets) * 100)
            : 0.0;
        $yardsPerCarry = ((float) $row->rushing_attempts) > 0
            ? ((float) $row->rushing_yards / (float) $row->rushing_attempts)
            : 0.0;
        $fieldGoalPct = ((float) $row->field_goals_attempted) > 0
            ? (((float) $row->field_goals_made / (float) $row->field_goals_attempted) * 100)
            : 0.0;
        $extraPointPct = ((float) $row->extra_points_attempted) > 0
            ? (((float) $row->extra_points_made / (float) $row->extra_points_attempted) * 100)
            : 0.0;

        return [
            'player_id' => (int) $row->player_id,
            'player' => [
                'id' => (int) $row->player_ref_id,
                'full_name' => $row->full_name,
                'headshot_url' => $row->headshot_url,
                'position' => $row->position,
                'jersey_number' => $row->jersey_number,
                'team' => $row->team_id ? [
                    'id' => (int) $row->team_id,
                    'name' => trim("{$row->team_school} {$row->team_mascot}"),
                    'display_name' => trim("{$row->team_school} {$row->team_mascot}"),
                    'abbreviation' => $row->team_abbreviation,
                ] : null,
            ],
            'games_played' => (int) $row->games_played,
            'points_per_game' => round($totalYards / $games, 1),
            'rebounds_per_game' => round($touchdowns / $games, 2),
            'assists_per_game' => round((float) $row->receptions / $games, 2),
            'steals_per_game' => round($passingYards / $games, 1),
            'blocks_per_game' => round($rushingYards / $games, 1),
            'minutes_per_game' => round($touches / $games, 1),
            'field_goal_percentage' => round($compPct, 1),
            'three_point_percentage' => round($catchPct, 1),
            'free_throw_percentage' => round($yardsPerCarry, 1),
            'passing_yards_per_game' => round($passingYards / $games, 1),
            'passing_touchdowns_per_game' => round((float) $row->passing_touchdowns / $games, 2),
            'completion_percentage' => round($compPct, 1),
            'interceptions_thrown_per_game' => round((float) $row->interceptions_thrown / $games, 2),
            'rushing_yards_per_game' => round($rushingYards / $games, 1),
            'rushing_touchdowns_per_game' => round((float) $row->rushing_touchdowns / $games, 2),
            'yards_per_carry' => round($yardsPerCarry, 1),
            'receptions_per_game' => round((float) $row->receptions / $games, 2),
            'receiving_yards_per_game' => round($receivingYards / $games, 1),
            'tackles_per_game' => round((float) $row->tackles_total / $games, 1),
            'sacks_per_game' => round((float) $row->sacks / $games, 2),
            'def_interceptions_per_game' => round((float) $row->defensive_interceptions / $games, 2),
            'passes_defended_per_game' => round((float) $row->passes_defended / $games, 2),
            'fumbles_recovered_per_game' => round((float) $row->fumbles_recovered / $games, 2),
            'field_goals_made_per_game' => round((float) $row->field_goals_made / $games, 2),
            'extra_points_made_per_game' => round((float) $row->extra_points_made / $games, 2),
            'field_goal_percentage_special' => round($fieldGoalPct, 1),
            'extra_point_percentage' => round($extraPointPct, 1),
        ];
    }
}
