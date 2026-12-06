<script setup lang="ts">
import { computed } from 'vue';
import { useNflChartColors } from '@/composables/useNflChartColors';
const colors = useNflChartColors();
import type {
    PositionEpaMatchups,
    PositionEpaSample,
} from '@/lib/nflMatchupSignals';

const props = defineProps<{
    data: PositionEpaMatchups;
    teamName: (id: number) => string;
}>();
const value = (sample: PositionEpaSample | null): number | null =>
    sample?.eligible === true &&
    typeof sample.epa_per_play === 'number' &&
    Number.isFinite(sample.epa_per_play)
        ? sample.epa_per_play
        : null;
const format = (n: number | null) =>
    n === null ? 'Unavailable' : `${n > 0 ? '+' : ''}${n.toFixed(3)}`;
const rows = computed(() =>
    props.data.directions.flatMap((direction) =>
        direction.splits
            .filter((split) => ['pass', 'run'].includes(split.split))
            .map((split) => ({
                key: `${direction.offense_team_id}-${split.split}`,
                offenseTeam: props.teamName(direction.offense_team_id),
                defenseTeam: props.teamName(direction.defense_team_id),
                label: split.split === 'pass' ? 'Passing' : 'Rushing',
                offense: value(split.offense),
                defense: value(split.defense),
                samples: [
                    {
                        label: 'Offense',
                        teamId: direction.offense_team_id,
                        value: value(split.offense),
                        sample: split.offense,
                    },
                    {
                        label: 'Defense allowed',
                        teamId: direction.defense_team_id,
                        value: value(split.defense),
                        sample: split.defense,
                    },
                ],
            })),
    ),
);
// Keep a symmetric scale across all matchups, expanding for observed extremes.
const bound = computed(() => {
    const values = rows.value.flatMap((row) => [row.offense, row.defense]);
    const maximum = Math.max(0.2, ...values.map((n) => Math.abs(n ?? 0)));
    return Math.ceil(maximum * 10) / 10;
});
const position = (n: number) => `${50 + (n / bound.value) * 50}%`;
</script>

<template>
    <section
        v-if="rows.length"
        class="min-w-0 space-y-4"
        aria-label="EPA efficiency matchups"
    >
        <div>
            <h3 class="font-semibold">{{ data.season }} efficiency matchups</h3>
            <p class="text-xs text-muted-foreground">
                EPA per play · current season before kickoff
            </p>
        </div>
        <div class="flex flex-wrap gap-x-5 gap-y-2 text-xs">
            <span class="inline-flex items-center gap-2">
                <span
                    class="h-2.5 w-2.5 rounded-full bg-muted-foreground"
                    aria-hidden="true"
                />
                Offense · higher is better →
            </span>
            <span class="inline-flex items-center gap-2">
                <span
                    class="h-2.5 w-2.5 bg-muted-foreground"
                    aria-hidden="true"
                />
                Defense allowed · ← lower is better
            </span>
        </div>
        <div
            v-for="row in rows"
            :key="row.key"
            class="grid min-w-0 gap-3 border-t pt-4 sm:grid-cols-[11rem_minmax(0,1fr)] sm:gap-5"
        >
            <div>
                <h4 class="text-sm font-medium">
                    {{ row.offenseTeam }} {{ row.label.toLowerCase() }}
                </h4>
                <p class="text-xs text-muted-foreground">
                    vs. {{ row.defenseTeam }} defense
                </p>
            </div>
            <div class="min-w-0 space-y-2">
                <div
                    class="mx-7 flex justify-between text-xs text-muted-foreground tabular-nums"
                    aria-hidden="true"
                >
                    <span>{{ format(-bound) }}</span
                    ><span>0</span><span>{{ format(bound) }}</span>
                </div>
                <div
                    v-for="(entry, index) in row.samples"
                    :key="entry.label"
                    class="space-y-1"
                >
                    <div class="flex flex-wrap justify-between gap-x-3 text-xs">
                        <span>{{ entry.label }}</span>
                        <span class="tabular-nums">{{
                            format(entry.value)
                        }}</span>
                    </div>
                    <div
                        class="relative mx-7 h-5"
                        role="img"
                        :aria-label="`${entry.label}: ${format(entry.value)}${entry.value === null ? '' : ' EPA per play'}`"
                    >
                        <span
                            class="absolute inset-x-0 top-1/2 border-t border-border"
                            aria-hidden="true"
                        />
                        <span
                            class="absolute inset-y-0 left-1/2 border-l border-border"
                            aria-hidden="true"
                        />
                        <span
                            v-if="entry.value !== null"
                            :style="{
                                left: position(entry.value),
                                backgroundColor: colors.forTeam(entry.teamId),
                            }"
                            :class="index === 0 ? 'rounded-full' : ''"
                            class="absolute top-1/2 h-2.5 w-2.5 -translate-x-1/2 -translate-y-1/2"
                            aria-hidden="true"
                        />
                    </div>
                    <p class="text-xs text-muted-foreground">
                        <template v-if="entry.value !== null"
                            >{{ entry.sample?.plays }} measured plays ·
                            {{ entry.sample?.games }} games</template
                        >
                        <template v-else>{{
                            entry.sample?.reason ||
                            'Qualifying sample unavailable'
                        }}</template>
                    </p>
                </div>
            </div>
        </div>
        <p class="text-xs text-muted-foreground">
            Zero means no expected points added per play, not the league
            average. Separate observed averages; no matchup projection or
            betting adjustment.
        </p>
    </section>
</template>
