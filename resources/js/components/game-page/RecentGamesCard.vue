<script setup lang="ts">
import { Link } from '@/platform';
import NflRecentFormChart from './NflRecentFormChart.vue';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import type { RecentGameListItem } from '@/types';
import { gameOutcome } from '@/lib/gameOutcome';

defineProps<{
    title: string;
    record: string;
    recentGames: RecentGameListItem[];
    teamId: number;
    gameHrefPrefix: string;
}>();

const opponentAbbreviation = (
    game: RecentGameListItem,
    teamId: number,
): string => {
    return (
        (game.home_team_id === teamId
            ? game.away_team?.abbreviation
            : game.home_team?.abbreviation) || '-'
    );
};

const formattedScore = (game: RecentGameListItem, teamId: number): string => {
    const isHome = game.home_team_id === teamId;
    const teamScore = isHome ? game.home_score : game.away_score;
    const oppScore = isHome ? game.away_score : game.home_score;
    return `${teamScore ?? '—'}-${oppScore ?? '—'}`;
};
</script>

<template>
    <Card v-if="recentGames.length > 0">
        <CardHeader>
            <div class="ui-kicker">Form Guide</div>
            <CardTitle class="tracking-tight">{{ title }}</CardTitle>
            <div class="text-sm text-muted-foreground">{{ record }}</div>
        </CardHeader>
        <CardContent>
            <NflRecentFormChart
                v-if="gameHrefPrefix === '/nfl/games'"
                :games="recentGames"
                :team-id="teamId"
                :href-prefix="gameHrefPrefix"
            />
            <details :open="gameHrefPrefix !== '/nfl/games'">
                <summary
                    v-if="gameHrefPrefix === '/nfl/games'"
                    class="min-h-11 cursor-pointer content-center text-sm"
                >
                    Full recent results
                </summary>
                <div class="space-y-2">
                    <Link
                        v-for="recentGame in recentGames"
                        :key="recentGame.id"
                        :href="`${gameHrefPrefix}/${recentGame.id}`"
                        class="ui-surface-subtle block p-3 transition-all duration-200 hover:-translate-y-0.5 hover:shadow-sm"
                    >
                        <div class="flex items-center justify-between">
                            <div class="text-sm font-medium">
                                <span v-if="recentGame.home_team_id === teamId"
                                    >vs</span
                                >
                                <span v-else>@</span>
                                {{ opponentAbbreviation(recentGame, teamId) }}
                            </div>
                            <div class="text-sm font-semibold">
                                <span
                                    :class="
                                        gameOutcome(recentGame, teamId) === 'W'
                                            ? 'text-green-600 dark:text-green-400'
                                            : gameOutcome(
                                                    recentGame,
                                                    teamId,
                                                ) === 'L'
                                              ? 'text-red-600 dark:text-red-400'
                                              : 'text-muted-foreground'
                                    "
                                >
                                    {{
                                        gameOutcome(recentGame, teamId) ??
                                        'Ungraded'
                                    }}
                                    {{ formattedScore(recentGame, teamId) }}
                                </span>
                            </div>
                        </div>
                    </Link>
                </div>
            </details>
        </CardContent>
    </Card>
</template>
