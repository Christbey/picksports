<script setup lang="ts">
import { computed } from 'vue';
import NflRecordBar from './NflRecordBar.vue';
import type { NflMatchupSignalData } from '@/lib/nflMatchupSignals';
const props = defineProps<{ data: NflMatchupSignalData }>();
const sides = computed(() =>
    Object.values(props.data.situational).map((side) => ({
        ...side,
        rows: side.records.filter(
            (row) =>
                ['ats', 'totals'].includes(row.record_type ?? '') &&
                row.status !== 'unavailable' &&
                row.sample_size >= row.minimum_sample &&
                row.sample_size > 0,
        ),
    })),
);
</script>
<template>
    <section class="space-y-3" aria-label="Situational market results">
        <h3 class="font-semibold">Situational spread &amp; total results</h3>
        <div class="grid gap-5 md:grid-cols-2">
            <section
                v-for="side in sides"
                :key="side.label"
                class="min-w-0 space-y-3"
            >
                <h4 class="text-sm font-medium">{{ side.label }}</h4>
                <p
                    v-if="!side.rows.length"
                    class="text-xs text-muted-foreground"
                >
                    No qualifying market records available.
                </p>
                <div
                    v-for="row in side.rows.slice(0, 4)"
                    :key="row.id"
                    class="space-y-2 border-t pt-3"
                >
                    <div class="flex flex-wrap justify-between gap-2 text-xs">
                        <span
                            >{{ row.label }} ·
                            {{
                                row.record_type === 'ats' ? 'ATS' : 'Totals'
                            }}</span
                        ><span>{{ row.sample_size }} games</span>
                    </div>
                    <NflRecordBar
                        :team="side.team_id ?? side.label"
                        :wins="row.record.wins"
                        :losses="row.record.losses"
                        :pushes="row.record.ties"
                        :kind="row.record_type === 'totals' ? 'totals' : 'ats'"
                    />
                    <details>
                        <summary
                            class="min-h-11 cursor-pointer content-center text-xs"
                        >
                            Dates &amp; qualifying sample
                        </summary>
                        <p class="text-xs text-muted-foreground">
                            {{ row.definition }} · {{ row.from_date }} –
                            {{ row.through_date }} · Game IDs:
                            {{ row.game_ids.join(', ') }}
                        </p>
                    </details>
                </div>
            </section>
        </div>
        <p class="text-xs text-muted-foreground">
            Descriptive history across current and prior seasons. Samples
            overlap; records are not forecasts. Full records below.
        </p>
    </section>
</template>
