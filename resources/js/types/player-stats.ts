import type { UrlMethodPair } from '@inertiajs/core';
import type { ApiV2SportSlug, BreadcrumbItem } from '@/types';

export type HrefLike = string | UrlMethodPair;

export interface PlayerLeaderboardEntry {
    player_id: number;
    player: {
        id: number;
        full_name: string;
        headshot_url: string | null;
        position: string | null;
        jersey_number: string | null;
        team: {
            id: number;
            name: string;
            display_name: string;
            abbreviation: string;
        } | null;
    } | null;
    games_played: number;
    games_played_semantics?: 'observed_stat_games_not_participation';
    identity_only_rows_excluded?: number;
    field_coverage?: Record<
        string,
        {
            observed_games: number;
            eligible_observed_stat_games: number;
            complete: boolean;
            excluded_authority_states: Record<string, number>;
        }
    >;
    observed_subtotals?: Record<string, number | null>;
    observed_per_game?: Record<string, number | null>;
    field_samples?: Record<string, number>;
    complete_box_score_games?: number;
    minutes_samples?: number;
    shooting_samples?: {
        field_goals: number;
        three_point: number;
        free_throws: number;
    };
    points_per_game: number | null;
    rebounds_per_game: number | null;
    assists_per_game: number | null;
    steals_per_game: number | null;
    blocks_per_game: number | null;
    minutes_per_game: number | null;
    field_goal_percentage: number | null;
    three_point_percentage: number | null;
    three_pointers_made_per_game?: number | null;
    free_throw_percentage: number | null;
    estimated_epa_per_game?: number | null;
    estimated_epa_per_36?: number | null;
    estimated_epa_total?: number;
    estimated_epa_per_opportunity?: number;
    passing_yards_per_game?: number | null;
    passing_touchdowns_per_game?: number | null;
    completion_percentage?: number | null;
    interceptions_thrown_per_game?: number | null;
    rushing_yards_per_game?: number | null;
    rushing_touchdowns_per_game?: number | null;
    yards_per_carry?: number | null;
    receptions_per_game?: number | null;
    receiving_yards_per_game?: number | null;
    tackles_per_game?: number | null;
    sacks_per_game?: number | null;
    def_interceptions_per_game?: number | null;
    passes_defended_per_game?: number | null;
    fumbles_recovered_per_game?: number | null;
    field_goals_made_per_game?: number | null;
    extra_points_made_per_game?: number | null;
    field_goal_percentage_special?: number | null;
    extra_point_percentage?: number | null;
}

export interface SortOption {
    key: string;
    label: string;
}

export interface StatColumn {
    key: string;
    label: string;
    cellClass?: string;
    format?: (
        value: number | undefined,
        entry: PlayerLeaderboardEntry,
    ) => string;
}

export interface StatCategoryOption {
    key: string;
    label: string;
    minGames?: number;
    defaultSortBy?: string;
    sortOptions?: SortOption[];
    statColumns?: StatColumn[];
    match?: (entry: PlayerLeaderboardEntry) => boolean;
}

export interface SportPlayerStatsShellConfig {
    sport: ApiV2SportSlug;
    pageTitle: string;
    heading: string;
    description: string;
    breadcrumb: BreadcrumbItem;
    bannerStorageKey: string;
    showEpaColumns?: boolean;
    showTeamFilter?: boolean;
    sortOptions?: SortOption[];
    statColumns?: StatColumn[];
    statCategoryOptions?: StatCategoryOption[];
    minGames?: number;
    seasonTypeOptions?: Array<{ value: string; label: string }>;
    defaultSeasonType?: string;
    playerLink?: (id: number) => HrefLike;
    teamLink?: (id: number) => HrefLike;
}

export type PlayerStatsProps = { config: SportPlayerStatsShellConfig };
export type NumericLeaderboardKey = Exclude<
    keyof PlayerLeaderboardEntry,
    | 'player'
    | 'field_samples'
    | 'shooting_samples'
    | 'field_coverage'
    | 'observed_subtotals'
    | 'observed_per_game'
    | 'games_played_semantics'
>;
