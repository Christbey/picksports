import {
    computed,
    inject,
    provide,
    type ComputedRef,
    type InjectionKey,
} from 'vue';
import type { GamePageTeam } from '@/types';

type Teams = { away?: GamePageTeam | null; home?: GamePageTeam | null };
const key: InjectionKey<ComputedRef<Teams>> = Symbol('nfl-chart-teams');
export const normalizeTeamColor = (value: unknown): string | null => {
    if (typeof value !== 'string') return null;
    const hex = value.trim().replace(/^#/, '');
    return /^(?:[0-9a-f]{3}|[0-9a-f]{6})$/i.test(hex) ? `#${hex}` : null;
};
export function provideNflChartTeams(teams: ComputedRef<Teams>) {
    provide(key, teams);
}
export function useNflChartColors() {
    const teams = inject(
        key,
        computed<Teams>(() => ({})),
    );
    const away = computed(
        () =>
            normalizeTeamColor(teams.value.away?.color) ??
            'var(--color-sky-500)',
    );
    const home = computed(
        () =>
            normalizeTeamColor(teams.value.home?.color) ??
            'var(--color-amber-500)',
    );
    const forTeam = (id: number | string | undefined) => {
        const matches = (team?: GamePageTeam | null) =>
            team &&
            [team.id, team.abbreviation, team.name, team.display_name].some(
                (value) => value != null && String(value) === String(id),
            );
        return matches(teams.value.home)
            ? home.value
            : matches(teams.value.away)
              ? away.value
              : 'var(--color-sky-500)';
    };
    return { away, home, forTeam };
}
