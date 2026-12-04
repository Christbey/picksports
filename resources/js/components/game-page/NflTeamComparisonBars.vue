<script setup lang="ts">
import { computed } from 'vue';
import { useNflChartColors } from '@/composables/useNflChartColors';
const colors = useNflChartColors();
import type { NflEvidenceWindow } from '@/types';
const props = defineProps<{
    away?: NflEvidenceWindow;
    home?: NflEvidenceWindow;
    awayLabel: string;
    homeLabel: string;
}>();
const definitions = [
    ['points_for', 'Points scored / game', false],
    ['points_against', 'Points allowed / game', true],
    ['margin', 'Scoring margin / game', false],
    ['yards_per_play', 'Offensive yards / play', false],
    ['turnovers', 'Turnovers / game', true],
    ['third_down_pct', '3rd-down conversion %', false],
    ['red_zone_pct', 'Red-zone scoring %', false],
    ['yards_allowed', 'Yards allowed / game', true],
] as const;
const rows = computed(() =>
    definitions.map(([key, label, lower]) => {
        const values = [props.away, props.home].map((side) => {
            const metric = side?.metrics[key];
            return metric &&
                metric.sample_size > 0 &&
                typeof metric.value === 'number' &&
                Number.isFinite(metric.value)
                ? metric.value
                : null;
        });
        const max = Math.max(1, ...values.map((n) => Math.abs(n ?? 0)));
        return { key, label, lower, max, values, signed: key === 'margin' };
    }),
);
</script>
<template>
    <section aria-label="Visual team comparison" class="space-y-4">
        <div class="flex flex-wrap gap-4 text-xs">
            <span class="inline-flex items-center gap-2"
                ><i
                    class="h-2 w-2 rounded-full"
                    :style="{ backgroundColor: colors.away.value }"
                    aria-hidden="true"
                />{{ awayLabel }}</span
            ><span class="inline-flex items-center gap-2"
                ><i
                    class="h-2 w-2 rounded-full"
                    :style="{ backgroundColor: colors.home.value }"
                    aria-hidden="true"
                />{{ homeLabel }}</span
            >
        </div>
        <div class="grid gap-x-8 gap-y-5 md:grid-cols-2">
            <div v-for="row in rows" :key="row.key" class="min-w-0 space-y-2">
                <h4 class="text-xs font-medium">
                    {{ row.label }}
                    <span class="text-muted-foreground">{{
                        row.lower ? '↓ lower is better' : '↑ higher is better'
                    }}</span>
                </h4>
                <div
                    v-for="(n, index) in row.values"
                    :key="index"
                    class="space-y-1"
                >
                    <div class="flex justify-between gap-2 text-xs">
                        <span>{{ index === 0 ? awayLabel : homeLabel }}</span
                        ><span class="tabular-nums">{{
                            n === null
                                ? 'Unavailable'
                                : `${n > 0 && row.signed ? '+' : ''}${n.toFixed(2)}`
                        }}</span>
                    </div>
                    <div
                        class="relative h-2 overflow-hidden rounded-sm bg-muted/50"
                        aria-hidden="true"
                    >
                        <span
                            v-if="row.signed"
                            class="absolute inset-y-0 left-1/2 border-l border-border"
                        />
                        <span
                            v-if="n !== null"
                            class="absolute inset-y-0"
                            :style="{
                                backgroundColor:
                                    index === 0
                                        ? colors.away.value
                                        : colors.home.value,
                                width: `${(Math.abs(n) / row.max) * (row.signed ? 50 : 100)}%`,
                                left: row.signed
                                    ? `${n < 0 ? 50 - (Math.abs(n) / row.max) * 50 : 50}%`
                                    : '0%',
                            }"
                        />
                    </div>
                </div>
            </div>
        </div>
        <p class="text-xs text-muted-foreground">
            Each metric uses its own scale shared by both teams. Scoring margin
            is centered on zero.
        </p>
    </section>
</template>
