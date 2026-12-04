import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { createServer } from 'vite';
import vue from '@vitejs/plugin-vue';
import { createSSRApp } from 'vue';
import { renderToString } from 'vue/server-renderer';

let server;
let component;
let chart;
before(async () => {
    server = await createServer({
        configFile: false,
        plugins: [vue()],
        server: { middlewareMode: true, hmr: false, ws: false, watch: null },
        optimizeDeps: { noDiscovery: true, include: [] },
        resolve: {
            alias: {
                '@': fileURLToPath(
                    new URL('../../resources/js', import.meta.url),
                ),
            },
        },
    });
    component = (
        await server.ssrLoadModule(
            '/resources/js/components/game-page/NflPositionEpaMatchups.vue',
        )
    ).default;
    chart = (
        await server.ssrLoadModule(
            '/resources/js/components/game-page/NflEpaMatchupChart.vue',
        )
    ).default;
});
after(async () => {
    await server?.close();
});

const sample = (extra = {}) => ({
    eligible: true,
    epa_per_play: -0.1,
    rank: null,
    plays: 40,
    games: 3,
    league_teams: 20,
    ...extra,
});
const render = (defense = sample()) =>
    renderToString(
        createSSRApp(component, {
            teamName: (id) => (id === 1 ? 'SEA' : 'KC'),
            data: {
                season: 2026,
                directions: [
                    {
                        offense_team_id: 1,
                        defense_team_id: 2,
                        splits: [
                            {
                                split: 'TE',
                                offense: sample(),
                                defense,
                                previous_opponents: {
                                    games: 2,
                                    weighted_epa_allowed: 0.05,
                                },
                            },
                        ],
                    },
                ],
            },
        }),
    );
test('shows position EPA and prior defenses without inventing league ranks or individual grades', async () => {
    const html = await render();
    assert.match(html, /SEA offense vs KC defense/);
    assert.match(html, /TE targets/);
    assert.match(html, /-0.100 · rank unavailable/);
    assert.match(html, /0.050 EPA allowed/);
    assert.match(html, /2\/3 comparable games/);
    assert.match(html, /not individual coverage grades/);
});
test('incomplete position evidence is withheld while mapping coverage remains visible', async () => {
    const html = await render(
        sample({
            eligible: false,
            epa_per_play: 9.9,
            target_mapping_coverage: 0.5,
            reason: 'Missing position mapping',
        }),
    );
    assert.match(html, /Insufficient coverage/);
    assert.match(html, /Position mapping: 50%/);
    assert.match(html, /Missing position mapping/);
    assert.doesNotMatch(html, /9.900/);
});

const renderChart = (offense, defense, split = 'pass') =>
    renderToString(
        createSSRApp(chart, {
            teamName: (id) => (id === 1 ? 'SEA' : 'KC'),
            data: {
                season: 2026,
                directions: [
                    {
                        offense_team_id: 1,
                        defense_team_id: 2,
                        splits: [{ split, offense, defense }],
                    },
                ],
            },
        }),
    );
test('EPA chart preserves signs and separates offense from defense allowed', async () => {
    const html = await renderChart(
        sample({ epa_per_play: 0.15 }),
        sample({ epa_per_play: -0.08 }),
    );
    assert.match(html, /SEA passing/);
    assert.match(html, /vs. KC defense/);
    assert.match(html, /Offense: \+0.150 EPA per play/);
    assert.match(html, /Defense allowed: -0.080 EPA per play/);
    assert.match(html, /left:87.5%/);
    assert.match(html, /left:30%/);
    assert.match(html, /40 measured plays · 3 games/);
});
test('EPA chart withholds ineligible and nonfinite samples instead of plotting zero', async () => {
    const html = await renderChart(
        sample({
            eligible: false,
            epa_per_play: 9.9,
            reason: 'Incomplete sample',
        }),
        sample({ epa_per_play: NaN }),
    );
    assert.match(html, /Offense: Unavailable/);
    assert.match(html, /Defense allowed: Unavailable/);
    assert.match(html, /Incomplete sample/);
    assert.doesNotMatch(html, /9.900|NaN|left:50%/);
});
test('EPA chart expands a shared symmetric scale without clipping extreme values', async () => {
    const html = await renderChart(
        sample({ epa_per_play: 0.6 }),
        sample({ epa_per_play: -0.6 }),
        'run',
    );
    assert.match(html, /SEA rushing/);
    assert.match(html, /left:100%/);
    assert.match(html, /left:0%/);
    assert.match(html, /-0.600/);
    assert.match(html, /\+0.600/);
});
