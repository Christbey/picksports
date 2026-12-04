<script setup lang="ts">
import { computed } from 'vue';
import { useNflChartColors } from '@/composables/useNflChartColors';
const colors = useNflChartColors();
const props = withDefaults(
    defineProps<{
        wins: number;
        losses: number;
        pushes: number;
        kind?: 'ats' | 'totals';
        team?: number | string;
    }>(),
    { kind: 'ats' },
);
const total = computed(() => props.wins + props.losses + props.pushes);
const segments = computed(() => [
    {
        label: props.kind === 'totals' ? 'Over' : 'Cover',
        count: props.wins,
        color: props.team === undefined ? 'bg-sky-600 dark:bg-sky-400' : '',
        fill: props.team === undefined ? undefined : colors.forTeam(props.team),
    },
    {
        label: props.kind === 'totals' ? 'Under' : 'Non-cover',
        count: props.losses,
        color: 'bg-muted-foreground/50',
        fill: undefined,
    },
    {
        label: 'Push',
        count: props.pushes,
        color: 'bg-muted-foreground/25',
        fill: undefined,
    },
]);
</script>
<template>
    <div v-if="total > 0" class="space-y-2">
        <div
            class="flex h-3 overflow-hidden rounded"
            role="img"
            :aria-label="
                segments.map((s) => `${s.label}: ${s.count}`).join(', ')
            "
        >
            <span
                v-for="segment in segments"
                :key="segment.label"
                :class="segment.color"
                :style="{
                    width: `${(segment.count / total) * 100}%`,
                    backgroundColor: segment.fill,
                }"
            />
        </div>
        <div
            class="flex flex-wrap gap-x-4 gap-y-1 text-xs text-muted-foreground"
        >
            <span
                v-for="segment in segments"
                :key="segment.label"
                class="inline-flex items-center gap-1.5"
                ><i
                    :class="segment.color"
                    :style="{ backgroundColor: segment.fill }"
                    class="h-2 w-2 rounded-sm"
                    aria-hidden="true"
                />{{ segment.count }} {{ segment.label.toLowerCase() }}</span
            >
        </div>
    </div>
    <p v-else class="text-xs text-muted-foreground">
        No graded market results.
    </p>
</template>
