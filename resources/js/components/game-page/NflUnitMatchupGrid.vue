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
const rank = (sample: PositionEpaSample | null) =>
    sample?.eligible &&
    sample.league_teams === 32 &&
    Number.isInteger(sample.rank) &&
    sample.rank! >= 1 &&
    sample.rank! <= 32
        ? sample.rank
        : null;
const rows = computed(() =>
    props.data.directions.flatMap((direction) =>
        direction.splits
            .filter((split) => ['pass', 'run'].includes(split.split))
            .map((split) => {
                const offense = rank(split.offense);
                const defense = rank(split.defense);
                const context =
                    offense === null || defense === null
                        ? 'Qualified ranks unavailable'
                        : offense <= 10 && defense <= 10
                          ? 'Strength vs. strength'
                          : offense <= 10 && defense >= 23
                            ? 'Offense favorable'
                            : offense >= 23 && defense <= 10
                              ? 'Defense favorable'
                              : 'Mixed rank comparison';
                return {
                    key: `${direction.offense_team_id}-${split.split}`,
                    teamId: direction.offense_team_id,
                    offenseTeam: props.teamName(direction.offense_team_id),
                    defenseTeam: props.teamName(direction.defense_team_id),
                    label:
                        split.split === 'pass'
                            ? 'Passing · sacks included'
                            : 'Rushing',
                    offense,
                    defense,
                    previous: split.previous_opponents,
                    context,
                };
            }),
    ),
);
</script>
<template>
    <section aria-label="Offense meets defense" class="space-y-3">
        <div>
            <h3 class="font-semibold">Offense meets defense</h3>
            <p class="text-xs text-muted-foreground">
                {{ data.season }} EPA ranks · 1 is best · all 32 teams required
            </p>
        </div>
        <div class="grid gap-3 md:grid-cols-2">
            <div
                v-for="row in rows"
                :key="row.key"
                class="min-w-0 rounded-lg border-l-4 bg-muted/40 p-3"
                :style="{ borderLeftColor: colors.forTeam(row.teamId) }"
            >
                <h4 class="text-sm font-medium">
                    {{ row.offenseTeam }} vs. {{ row.defenseTeam }} ·
                    {{ row.label }}
                </h4>
                <div class="mt-2 flex flex-wrap justify-between gap-2 text-xs">
                    <span
                        >Offense
                        {{
                            row.offense === null
                                ? 'unavailable'
                                : `#${row.offense}`
                        }}</span
                    ><span
                        >Defense
                        {{
                            row.defense === null
                                ? 'unavailable'
                                : `#${row.defense}`
                        }}</span
                    >
                </div>
                <p
                    class="mt-2 border-l-2 border-border pl-2 text-xs text-muted-foreground"
                >
                    {{ row.context }}
                </p>
            </div>
        </div>
        <p class="text-xs text-muted-foreground">
            Rank bands describe units, not projected points or betting
            confidence.
        </p>
    </section>
</template>
