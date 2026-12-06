<script setup lang="ts">
import { computed } from 'vue';
import type { NflPagePrediction } from '@/types';
import { record } from '@/lib/nflBoardPresentation';
import { finiteValue } from '@/lib/gameOutcome';
import { storedTimestamp } from '@/lib/dataFreshness';
const props = defineProps<{
    prediction: NflPagePrediction;
    awayLabel?: string | null;
    homeLabel?: string | null;
}>();
const market = computed(() =>
    record(record(props.prediction.nfl_board).market),
);
const margin = computed(() => finiteValue(props.prediction.predicted_spread));
const total = computed(() => finiteValue(props.prediction.predicted_total));
const homeLine = computed(() => finiteValue(market.value.home_spread));
const marketTotal = computed(() => finiteValue(market.value.total));
const signed = (n: number) => `${n > 0 ? '+' : ''}${n.toFixed(1)}`;
const edge = computed(() =>
    margin.value !== null && homeLine.value !== null
        ? margin.value + homeLine.value
        : null,
);
const spreadLean = computed(() => {
    if (
        props.prediction.spread_assessment?.recommendation === 'pass_small_edge'
    )
        return 'Pass · small edge';
    if (edge.value === null || homeLine.value === null)
        return 'Line comparison unavailable';
    if (Math.abs(edge.value) < 0.05) return 'No directional lean';
    return `${edge.value > 0 ? props.homeLabel || 'Home' : props.awayLabel || 'Away'} ${signed(edge.value > 0 ? homeLine.value : -homeLine.value)}`;
});
const bound = computed(() =>
    Math.max(
        3,
        Math.ceil(
            Math.max(
                Math.abs(margin.value ?? 0),
                Math.abs(homeLine.value ?? 0),
            ) + 1,
        ),
    ),
);
const marks = computed(() => [
    { label: 'Model', value: margin.value === null ? null : -margin.value },
    { label: 'Stored market', value: homeLine.value },
]);
const quoteTime = computed(() =>
    typeof market.value.observed_at === 'string'
        ? Date.parse(market.value.observed_at)
        : NaN,
);
const stale = computed(
    () =>
        market.value.spread_stale === true ||
        (Number.isFinite(quoteTime.value) &&
            Date.now() - quoteTime.value > 36 * 3600000),
);
const score = computed(() => {
    if (
        margin.value === null ||
        total.value === null ||
        total.value < Math.abs(margin.value)
    )
        return null;
    return {
        away: (total.value - margin.value) / 2,
        home: (total.value + margin.value) / 2,
    };
});
</script>
<template>
    <section aria-label="Forecast and market overview" class="space-y-5">
        <div class="grid gap-4 sm:grid-cols-3">
            <div>
                <p class="text-xs text-muted-foreground">
                    Implied score · {{ awayLabel || 'Away' }} /
                    {{ homeLabel || 'Home' }}
                </p>
                <p class="mt-1 text-xl font-semibold tabular-nums">
                    {{
                        score
                            ? `${score.away.toFixed(1)} – ${score.home.toFixed(1)}`
                            : 'Unavailable'
                    }}
                </p>
            </div>
            <div>
                <p class="text-xs text-muted-foreground">Spread lean</p>
                <p class="mt-1 text-sm font-semibold">{{ spreadLean }}</p>
            </div>
            <div>
                <p class="text-xs text-muted-foreground">Total lean</p>
                <p class="mt-1 text-sm font-semibold">
                    {{
                        total === null || marketTotal === null
                            ? 'Line comparison unavailable'
                            : Math.abs(total - marketTotal) < 0.05
                              ? 'No directional lean'
                              : `${total > marketTotal ? 'Over' : 'Under'} ${marketTotal}`
                    }}
                </p>
            </div>
        </div>
        <div class="space-y-3 border-t pt-4">
            <h3 class="text-sm font-medium">
                Model vs. stored market · {{ homeLabel || 'Home' }} spread
            </h3>
            <div
                v-for="(mark, index) in marks"
                :key="mark.label"
                class="space-y-1"
            >
                <div class="flex justify-between gap-3 text-xs">
                    <span>{{ mark.label }}</span
                    ><span class="tabular-nums">{{
                        mark.value === null ? 'Unavailable' : signed(mark.value)
                    }}</span>
                </div>
                <div
                    class="relative mx-5 h-6"
                    role="img"
                    :aria-label="`${mark.label} home spread: ${mark.value === null ? 'unavailable' : signed(mark.value)}`"
                >
                    <span
                        class="absolute inset-x-0 top-1/2 border-t border-border"
                    /><span
                        class="absolute inset-y-0 left-1/2 border-l border-border"
                    /><span
                        v-if="mark.value !== null"
                        class="absolute top-1/2 h-3 w-3 -translate-x-1/2 -translate-y-1/2"
                        :class="
                            index === 0
                                ? 'rounded-full bg-sky-600 dark:bg-sky-400'
                                : 'bg-amber-700 dark:bg-amber-400'
                        "
                        :style="{ left: `${50 + (mark.value / bound) * 50}%` }"
                    />
                </div>
            </div>
            <div
                class="mx-5 flex flex-wrap justify-between gap-x-2 gap-y-1 text-xs text-muted-foreground tabular-nums"
            >
                <span>{{ signed(-bound) }}</span
                ><span>0</span><span>{{ signed(bound) }}</span>
            </div>
            <p class="text-xs text-muted-foreground">
                {{
                    edge === null
                        ? 'Projection gap unavailable'
                        : `${Math.abs(edge).toFixed(1)}-point projection gap`
                }}
                · not a cover probability or wager approval.
            </p>
            <p class="text-xs text-muted-foreground">
                {{
                    market.historical === true
                        ? 'Archived quote'
                        : 'Stored quote'
                }}
                · {{ market.bookmaker || 'Book unavailable' }} ·
                {{ storedTimestamp(market.observed_at)
                }}<span v-if="stale"> · Stale</span
                ><span v-else-if="!Number.isFinite(quoteTime)">
                    · Freshness unavailable</span
                >. Price unavailable in this comparison.
            </p>
        </div>
    </section>
</template>
