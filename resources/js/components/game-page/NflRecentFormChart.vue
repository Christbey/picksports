<script setup lang="ts">
import { computed } from 'vue';
import { useNflChartColors } from '@/composables/useNflChartColors';
const colors = useNflChartColors();
import { Link } from '@/platform';
import type { RecentGameListItem } from '@/types';
import { gameOutcome, finiteValue } from '@/lib/gameOutcome';
const props = defineProps<{
    games: RecentGameListItem[];
    teamId: number;
    hrefPrefix: string;
}>();
const rows = computed(() =>
    [...props.games].reverse().map((game) => {
        const home = game.home_team_id === props.teamId;
        const outcome = gameOutcome(game, props.teamId);
        const score = finiteValue(home ? game.home_score : game.away_score);
        const allowed = finiteValue(home ? game.away_score : game.home_score);
        const margin =
            outcome !== null && score !== null && allowed !== null
                ? score - allowed
                : null;
        const opponent =
            (home ? game.away_team : game.home_team)?.abbreviation ?? 'Unknown';
        return {
            game,
            margin,
            label: `${home ? 'vs' : '@'} ${opponent}`,
            score: `${score ?? '—'}–${allowed ?? '—'}`,
            outcome,
        };
    }),
);
const bound = computed(() =>
    Math.max(1, ...rows.value.map((row) => Math.abs(row.margin ?? 0))),
);
const mean = computed(() => {
    const values = rows.value.flatMap((row) =>
        row.margin === null ? [] : [row.margin],
    );
    return values.length
        ? values.reduce((a, b) => a + b, 0) / values.length
        : null;
});
</script>
<template>
    <section aria-label="Recent scoring margins" class="space-y-3">
        <div class="text-xs text-muted-foreground">
            Scoring margin · oldest → newest
        </div>
        <div class="flex gap-2">
            <Link
                v-for="row in rows"
                :key="row.game.id"
                :href="`${hrefPrefix}/${row.game.id}`"
                class="min-w-0 flex-1 rounded-md text-center focus-visible:outline-2 focus-visible:outline-ring"
                :aria-label="`${row.label}, ${row.outcome ?? 'ungraded'}, ${row.score}, margin ${row.margin ?? 'unavailable'}`"
            >
                <div class="text-xs tabular-nums">
                    {{
                        row.margin === null
                            ? '—'
                            : `${row.margin > 0 ? '+' : ''}${row.margin}`
                    }}
                </div>
                <div class="relative mt-2 h-28" aria-hidden="true">
                    <span
                        class="absolute inset-x-0 top-1/2 border-t border-border"
                    /><span
                        v-if="row.margin !== null"
                        class="absolute left-1/4 w-1/2 rounded-sm"
                        :class="row.margin >= 0 ? '' : 'opacity-60'"
                        :style="{
                            backgroundColor: colors.forTeam(teamId),
                            height: `${(Math.abs(row.margin) / bound) * 50}%`,
                            bottom:
                                row.margin >= 0
                                    ? '50%'
                                    : `${50 - (Math.abs(row.margin) / bound) * 50}%`,
                        }"
                    />
                </div>
                <div class="mt-2 text-xs font-medium">{{ row.label }}</div>
                <div class="text-xs text-muted-foreground">
                    {{ row.outcome ?? '—' }} {{ row.score }}
                </div>
            </Link>
        </div>
        <p class="text-xs text-muted-foreground">
            Above zero: win · below zero: loss ·
            {{
                mean === null
                    ? 'Margin unavailable'
                    : `${mean > 0 ? '+' : ''}${mean.toFixed(1)} average margin`
            }}. Ungraded games excluded.
        </p>
    </section>
</template>
