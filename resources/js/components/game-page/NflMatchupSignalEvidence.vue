<script setup lang="ts">
import NflSituationalVisuals from './NflSituationalVisuals.vue';
import { computed } from 'vue';
import NflMatchupCatalog from './NflMatchupCatalog.vue';
import NflEpaMatchupContext from './NflEpaMatchupContext.vue';
import {
    defenseEvidenceText,
    distinctMatchupSignals,
    signalStatus,
    type NflMatchupSignalData,
    type NflMatchupSignal,
} from '@/lib/nflMatchupSignals';

const props = defineProps<{
    data: NflMatchupSignalData;
    adminDiagnostics?: boolean;
}>();
const highlights = computed(() => {
    const directions = new Map<number, NflMatchupSignal>();
    for (const signal of props.data.matchup.signals) {
        if (
            signal.evidence.metric === 'epa' &&
            signal.status !== 'insufficient_data' &&
            !directions.has(signal.offense_team_id)
        ) {
            directions.set(signal.offense_team_id, signal);
        }
    }
    return [
        ...directions.values(),
        ...distinctMatchupSignals(props.data.matchup.signals).filter(
            (signal) => signal.evidence.metric !== 'epa',
        ),
    ].slice(0, 4);
});
const team = (id: number) =>
    Object.values(props.data.situational).find((side) => side.team_id === id)
        ?.label ?? `Team ${id}`;
const value = (number: number | null | undefined) =>
    number == null || !Number.isFinite(number)
        ? 'Unavailable'
        : number.toFixed(3);
const timestamp = (date: string | null) =>
    date && !Number.isNaN(Date.parse(date))
        ? new Date(date).toLocaleString(undefined, { timeZoneName: 'short' })
        : 'Unavailable';
const unavailable = computed(() =>
    props.data.matchup.catalog.filter(
        (entry) => entry.support === 'unavailable',
    ),
);
</script>

<template>
    <div class="mt-3 min-w-0 space-y-4">
        <NflSituationalVisuals :data="data" />
        <p class="text-sm text-muted-foreground">
            Descriptive evidence, not approved bets or extra model confidence.
            Overlapping rules are not independent confirmations.
        </p>
        <p class="text-xs text-muted-foreground">
            <template v-if="data.matchup.baseline">
                Performance baseline: {{ data.matchup.baseline.label }}. Current
                game personnel remain game-specific.
            </template>
            {{ data.matchup.season }} regular season, before
            {{ timestamp(data.matchup.cutoff_at) }}. Rankings require
            {{ data.matchup.minimum_games }} qualifying games. Team rankings
            require {{ data.matchup.minimum_league_teams }} qualifying teams; QB
            rankings require 24 qualified passers. No automatic prior-season
            fallback.
        </p>
        <p
            v-if="data.matchup.window === 'previous_season'"
            class="rounded-lg border p-3 text-sm"
        >
            Historical context: {{ data.matchup.season }} only, not the current
            season. Rosters and coaches may have changed. This sample is not
            blended into your prediction.
        </p>
        <div v-if="highlights.length" class="grid gap-3 md:grid-cols-2">
            <div
                v-for="signal in highlights"
                :key="`${signal.id}:${signal.offense_team_id}`"
                class="min-w-0 rounded-lg border p-3"
            >
                <h3 class="text-sm font-medium">
                    {{ team(signal.offense_team_id) }}
                    <template v-if="signal.evidence.personnel_only"
                        >projected offensive line</template
                    >
                    <template v-else-if="signal.evidence.offense_only"
                        >offense condition</template
                    >
                    <template v-else
                        >offense ·
                        {{ team(signal.defense_team_id) }} defense</template
                    >
                </h3>
                <p class="mt-1 text-sm">{{ signal.label }}</p>
                <NflEpaMatchupContext :signal="signal" />
                <p
                    v-if="signal.evidence.offense.display_value"
                    class="mt-2 text-xs text-muted-foreground"
                >
                    {{ signal.evidence.offense.display_value }}
                    <template
                        v-if="
                            !signal.evidence.personnel_only &&
                            !signal.evidence.offense_only
                        "
                        ><br />{{
                            defenseEvidenceText(signal.evidence.defense)
                        }}</template
                    >
                </p>
                <p v-else class="mt-2 text-xs text-muted-foreground">
                    {{ signal.evidence.offense.player_name ?? 'Offense' }}
                    {{ value(signal.evidence.offense.value) }} · rank
                    {{ signal.evidence.offense.rank ?? '—' }} ·
                    {{ signal.evidence.offense.games }} games
                    <template
                        v-if="
                            !signal.evidence.personnel_only &&
                            !signal.evidence.offense_only
                        "
                        ><br />{{
                            defenseEvidenceText(signal.evidence.defense)
                        }}</template
                    >
                </p>
            </div>
        </div>
        <p v-else class="rounded-lg border p-3 text-sm">
            No supported matchup conditions are confirmed for this sample.
            Missing history is not evidence of a disadvantage.
        </p>
        <NflMatchupCatalog :data="data" />
        <details v-if="adminDiagnostics">
            <summary
                class="min-h-11 cursor-pointer content-center text-sm font-medium"
            >
                Admin · matchup diagnostics
            </summary>
            <NflMatchupCatalog :data="data" diagnostics />
        </details>
        <details>
            <summary
                class="min-h-11 cursor-pointer content-center text-sm font-medium"
            >
                Situational records
            </summary>
            <p class="mb-3 text-xs text-muted-foreground">
                Current and previous 3 regular seasons, before kickoff. These
                are historical subsets, not a claim that every situation applies
                to this game. At least 3 games required; ties remain separate.
            </p>
            <div class="grid gap-4 md:grid-cols-2">
                <section
                    v-for="side in data.situational"
                    :key="side.label"
                    class="min-w-0"
                >
                    <h3 class="font-medium">{{ side.label }}</h3>
                    <dl class="divide-y text-sm">
                        <div
                            v-for="record in side.records.filter(
                                (r) =>
                                    r.sample_size > 0 &&
                                    r.status !== 'unavailable' &&
                                    (adminDiagnostics ||
                                        r.sample_size >= r.minimum_sample),
                            )"
                            :key="record.id"
                            class="py-2"
                        >
                            <dt>{{ record.label }}</dt>
                            <dd class="tabular-nums">
                                {{ record.record.wins }}–{{
                                    record.record.losses
                                }}–{{ record.record.ties }}
                                {{
                                    record.record_type === 'ats'
                                        ? 'W–L–P ATS'
                                        : record.record_type === 'totals'
                                          ? 'O–U–P'
                                          : 'W–L–T'
                                }}
                                · {{ record.sample_size }} games<span
                                    v-if="
                                        adminDiagnostics &&
                                        record.sample_size <
                                            record.minimum_sample
                                    "
                                >
                                    · Insufficient history</span
                                >
                            </dd>
                            <dd class="text-xs text-muted-foreground">
                                {{ record.definition }} ·
                                {{ record.from_date }} –
                                {{ record.through_date }}
                            </dd>
                        </div>
                    </dl>
                    <p
                        v-if="!side.records.some((r) => r.sample_size > 0)"
                        class="text-sm text-muted-foreground"
                    >
                        No qualifying history.
                    </p>
                    <details v-if="adminDiagnostics" class="mt-2">
                        <summary
                            class="min-h-11 cursor-pointer content-center text-xs"
                        >
                            Coverage and limitations
                        </summary>
                        <p
                            v-for="record in side.records.filter(
                                (r) =>
                                    r.sample_size === 0 ||
                                    r.status === 'unavailable',
                            )"
                            :key="record.id"
                            class="text-xs text-muted-foreground"
                        >
                            {{ record.label }}:
                            {{ signalStatus(record.status) }}
                        </p>
                        <p
                            v-for="(market, key) in side.market_records ?? {}"
                            :key="key"
                            class="mt-2 text-xs text-muted-foreground"
                        >
                            {{ key.toUpperCase() }}:
                            {{ signalStatus(market.status) }}.
                            {{ market.reason }}
                        </p>
                        <p
                            v-for="limitation in side.limitations"
                            :key="limitation"
                            class="mt-2 text-xs text-muted-foreground"
                        >
                            {{ limitation }}
                        </p>
                    </details>
                </section>
            </div>
        </details>
        <details v-if="adminDiagnostics">
            <summary
                class="min-h-11 cursor-pointer content-center text-sm font-medium"
            >
                Data coverage &amp; definitions
            </summary>
            <p class="text-xs text-muted-foreground">
                {{ data.matchup.summary.supported_rules }} matchup rule
                definitions implemented. {{ unavailable.length }} catalog
                definitions still need data or implementation. Situational
                records are evaluated separately above. Unavailable inputs do
                not block the existing forecast.
            </p>
            <p
                v-for="limitation in data.matchup.limitations ?? []"
                :key="limitation"
                class="mt-2 text-xs text-muted-foreground"
            >
                {{ limitation }}
            </p>
            <p class="mt-2 text-xs text-muted-foreground">
                Calculated {{ timestamp(data.generated_at) }}. Cached for up to
                2 minutes. No AI research calls.
            </p>
        </details>
    </div>
</template>
