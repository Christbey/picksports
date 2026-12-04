<script setup lang="ts">
import { computed } from 'vue';
import { finiteValue } from '@/lib/gameOutcome';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import type { GamePageTeam, LineScoreEntry } from '@/types';

const props = defineProps<{
    title: string;
    awayTeam: GamePageTeam | null;
    homeTeam: GamePageTeam | null;
    awayLinescores: LineScoreEntry[];
    homeLinescores: LineScoreEntry[];
    awayScore: number | null | undefined;
    homeScore: number | null | undefined;
    usePeriodNumbers?: boolean;
    periodPrefix?: string;
}>();

const periodFor = (entry: LineScoreEntry, index: number) =>
    entry.period ?? index + 1;
const periods = computed(() =>
    [
        ...new Set([
            ...props.homeLinescores.map(periodFor),
            ...props.awayLinescores.map(periodFor),
        ]),
    ]
        .filter((period) => Number.isInteger(period) && period > 0)
        .sort((a, b) => a - b),
);
const scoreFor = (entries: LineScoreEntry[], period: number) => {
    const matches = entries.filter(
        (entry, index) => periodFor(entry, index) === period,
    );
    if (matches.length !== 1) return '—';
    const value = finiteValue(matches[0].value);
    return value !== null && value >= 0 ? value : '—';
};
const isAhead = (
    side: number | null | undefined,
    other: number | null | undefined,
) => {
    const value = finiteValue(side),
        opponent = finiteValue(other);
    return value !== null && opponent !== null && value > opponent;
};
const getPeriodLabel = (period: number) =>
    `${props.usePeriodNumbers ? (props.periodPrefix ?? 'Q') : 'H'}${period}`;
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle class="tracking-tight">{{ title }}</CardTitle>
        </CardHeader>
        <CardContent>
            <div class="overflow-x-auto rounded-xl border border-border/70">
                <table class="w-full">
                    <thead>
                        <tr class="border-b bg-muted/35">
                            <th
                                class="p-2 text-left font-medium text-muted-foreground"
                            >
                                Team
                            </th>
                            <th
                                v-for="period in periods"
                                :key="period"
                                class="p-2 text-center font-medium text-muted-foreground"
                            >
                                {{ getPeriodLabel(period) }}
                            </th>
                            <th class="p-2 text-center font-bold">
                                {{ usePeriodNumbers ? 'Final' : 'Total' }}
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            class="border-b transition-colors hover:bg-muted/40"
                        >
                            <td class="p-2 font-medium">
                                <span class="flex items-center gap-2">
                                    <img
                                        v-if="awayTeam?.logo"
                                        :src="awayTeam.logo"
                                        :alt="awayTeam.abbreviation || 'Away'"
                                        class="h-5 w-5 object-contain"
                                    />
                                    {{ awayTeam?.abbreviation || 'Away' }}
                                </span>
                            </td>
                            <td
                                class="p-2 text-center"
                                v-for="period in periods"
                                :key="`a-${period}`"
                            >
                                {{ scoreFor(awayLinescores, period) }}
                            </td>
                            <td
                                class="p-2 text-center font-bold"
                                :class="
                                    isAhead(awayScore, homeScore)
                                        ? 'text-green-600 dark:text-green-400'
                                        : ''
                                "
                            >
                                {{ awayScore ?? '-' }}
                            </td>
                        </tr>
                        <tr class="transition-colors hover:bg-muted/40">
                            <td class="p-2 font-medium">
                                <span class="flex items-center gap-2">
                                    <img
                                        v-if="homeTeam?.logo"
                                        :src="homeTeam.logo"
                                        :alt="homeTeam.abbreviation || 'Home'"
                                        class="h-5 w-5 object-contain"
                                    />
                                    {{ homeTeam?.abbreviation || 'Home' }}
                                </span>
                            </td>
                            <td
                                class="p-2 text-center"
                                v-for="period in periods"
                                :key="`h-${period}`"
                            >
                                {{ scoreFor(homeLinescores, period) }}
                            </td>
                            <td
                                class="p-2 text-center font-bold"
                                :class="
                                    isAhead(homeScore, awayScore)
                                        ? 'text-green-600 dark:text-green-400'
                                        : ''
                                "
                            >
                                {{ homeScore ?? '-' }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </CardContent>
    </Card>
</template>
