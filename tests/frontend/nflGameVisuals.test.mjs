import assert from 'node:assert/strict';
import { before, after, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { createServer } from 'vite';
import vue from '@vitejs/plugin-vue';
import { computed, createSSRApp, h } from 'vue';
import { renderToString } from 'vue/server-renderer';
let server;
const components = {};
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
    for (const name of [
        'NflForecastVisuals',
        'NflEpaMatchupChart',
        'NflTeamComparisonBars',
        'NflRecentFormChart',
        'NflRecordBar',
        'NflUnitMatchupGrid',
        'NflSituationalVisuals',
    ]) {
        components[name] = (
            await server.ssrLoadModule(
                `/resources/js/components/game-page/${name}.vue`,
            )
        ).default;
    }
});
after(async () => server?.close());
const render = (name, props) =>
    renderToString(createSSRApp(components[name], props));
test('forecast keeps home margin and bookmaker handicap conventions distinct', async () => {
    const html = await render('NflForecastVisuals', {
        awayLabel: 'AWY',
        homeLabel: 'HME',
        prediction: {
            predicted_spread: 3,
            predicted_total: 51,
            nfl_board: {
                market: {
                    home_spread: -4.5,
                    total: 47.5,
                    observed_at: '2020-01-01T00:00:00Z',
                },
            },
        },
    });
    assert.match(html, /24.0 – 27.0/);
    assert.match(html, /AWY \+4.5/);
    assert.match(html, /Over 47.5/);
    assert.match(html, /Model home spread: -3.0/);
    assert.match(html, /Stored market home spread: -4.5/);
    assert.match(html, /1.5-point projection gap/);
    assert.match(html, /Stale/);
});
test('missing markets do not become zero lines and pass remains pass', async () => {
    const missing = await render('NflForecastVisuals', {
        prediction: { predicted_spread: 3, predicted_total: 48 },
    });
    assert.match(missing, /Stored market home spread: unavailable/);
    assert.match(missing, /Freshness unavailable/);
    assert.doesNotMatch(missing, /Over 0|Under 0/);
    const pass = await render('NflForecastVisuals', {
        prediction: {
            predicted_spread: 3,
            spread_assessment: { recommendation: 'pass_small_edge' },
            nfl_board: { market: { home_spread: -4.5 } },
        },
    });
    assert.match(pass, /Pass · small edge/);
});
test('team bars retain zero observations and exclude metrics without samples', async () => {
    const html = await render('NflTeamComparisonBars', {
        awayLabel: 'AWY',
        homeLabel: 'HME',
        away: {
            metrics: {
                margin: { value: -7.8, sample_size: 5 },
                turnovers: { value: 0, sample_size: 5 },
            },
        },
        home: { metrics: { margin: { value: 100, sample_size: 0 } } },
    });
    assert.match(html, /-7.80/);
    assert.match(html, /0.00/);
    assert.match(html, /Unavailable/);
    assert.doesNotMatch(html, /100.00/);
    assert.match(html, /lower is better/);
});
test('recent form excludes ungraded scores and preserves negative margin', async () => {
    const html = await render('NflRecentFormChart', {
        teamId: 1,
        hrefPrefix: '/nfl/games',
        games: [
            {
                id: 1,
                status: 'STATUS_FINAL',
                home_team_id: 1,
                away_team_id: 2,
                home_score: 10,
                away_score: 13,
                away_team: { abbreviation: 'OPP' },
            },
            {
                id: 2,
                status: 'STATUS_SCHEDULED',
                home_team_id: 1,
                away_team_id: 2,
                home_score: 0,
                away_score: 0,
            },
        ],
    });
    assert.match(html, /margin -3/);
    assert.match(html, /margin unavailable/);
    assert.match(html, /-3.0 average margin/);
    assert.match(html, /\/nfl\/games\/1/);
});
test('record bars separate pushes from covers and noncovers', async () => {
    const html = await render('NflRecordBar', {
        wins: 2,
        losses: 1,
        pushes: 1,
    });
    assert.match(html, /Cover: 2, Non-cover: 1, Push: 1/);
    assert.match(html, /width:50%/);
    assert.match(html, /width:25%/);
    const totals = await render('NflRecordBar', {
        wins: 2,
        losses: 1,
        pushes: 0,
        kind: 'totals',
    });
    assert.match(totals, /Over: 2, Under: 1, Push: 0/);
});
test('unit grid refuses ranks without all 32 qualified teams', async () => {
    const html = await render('NflUnitMatchupGrid', {
        teamName: (id) => `Team ${id}`,
        data: {
            season: 2026,
            directions: [
                {
                    offense_team_id: 1,
                    defense_team_id: 2,
                    splits: [
                        {
                            split: 'pass',
                            offense: {
                                eligible: true,
                                league_teams: 31,
                                rank: 1,
                            },
                            defense: {
                                eligible: true,
                                league_teams: 32,
                                rank: 23,
                            },
                        },
                    ],
                },
            ],
        },
    });
    assert.match(html, /Qualified ranks unavailable/);
    assert.doesNotMatch(html, /Offense #1/);
});
test('situational visuals respect sample minimums and do not present outright wins as covers', async () => {
    const row = {
        sample_size: 5,
        minimum_sample: 3,
        status: 'available',
        record: { wins: 3, losses: 2, ties: 0 },
        game_ids: [1, 2, 3, 4, 5],
    };
    const html = await render('NflSituationalVisuals', {
        data: {
            situational: {
                away: {
                    label: 'AWY',
                    records: [
                        {
                            ...row,
                            id: 'ats',
                            label: 'Road ATS',
                            record_type: 'ats',
                        },
                        { ...row, id: 'outright', label: 'Outright only' },
                        {
                            ...row,
                            id: 'thin',
                            label: 'Thin ATS',
                            record_type: 'ats',
                            sample_size: 1,
                        },
                    ],
                },
            },
        },
    });
    assert.match(html, /Road ATS/);
    assert.match(html, /Cover: 3, Non-cover: 2, Push: 0/);
    assert.doesNotMatch(html, /Outright only|Thin ATS/);
});

test('stored team colors reach comparison marks through the game context', async () => {
    const { provideNflChartTeams, normalizeTeamColor } =
        await server.ssrLoadModule(
            '/resources/js/composables/useNflChartColors.ts',
        );
    assert.equal(normalizeTeamColor('E31837'), '#E31837');
    assert.equal(normalizeTeamColor('#003594'), '#003594');
    assert.equal(normalizeTeamColor('red; display:none'), null);
    const html = await renderToString(
        createSSRApp({
            setup() {
                provideNflChartTeams(
                    computed(() => ({
                        away: { id: 1, color: 'E31837' },
                        home: { id: 2, color: '#003594' },
                    })),
                );
                return () =>
                    h(components.NflTeamComparisonBars, {
                        awayLabel: 'KC',
                        homeLabel: 'LAR',
                        away: {
                            metrics: {
                                points_for: { sample_size: 1, value: 21 },
                            },
                        },
                        home: {
                            metrics: {
                                points_for: { sample_size: 1, value: 28 },
                            },
                        },
                    });
            },
        }),
    );
    assert.match(html, /background-color:#E31837/);
    assert.match(html, /background-color:#003594/);
});

test('canonical page normalization preserves stored market data and converts handicap once', async () => {
    const { normalizePrediction } = await server.ssrLoadModule(
        '/resources/js/composables/useNflGamePage.ts',
    );
    const normalized = normalizePrediction({
        sport: 'nfl',
        phase: 'pregame',
        revision: 1,
        predicted_spread: -3,
        predicted_total: 51,
        nfl_board: { market: { home_spread: -4.5, total: 47.5 } },
    });
    const html = await render('NflForecastVisuals', {
        prediction: normalized,
        awayLabel: 'AWY',
        homeLabel: 'HME',
    });
    assert.match(html, /24.0 – 27.0/);
    assert.match(html, /AWY \+4.5/);
    assert.match(html, /Model home spread: -3.0/);
    const withheld = await render('NflForecastVisuals', {
        prediction: normalizePrediction({ sport: 'nfl' }),
    });
    assert.match(withheld, /Line comparison unavailable/);
    assert.doesNotMatch(withheld, /Over 0|Under 0|NaN|Infinity/);
});

test('EPA chart retains observed zero, withholds ineligible and nonfinite evidence', async () => {
    const html = await render('NflEpaMatchupChart', {
        teamName: (id) => `Team ${id}`,
        data: {
            season: 2026,
            directions: [
                {
                    offense_team_id: 1,
                    defense_team_id: 2,
                    splits: [
                        {
                            split: 'pass',
                            offense: {
                                eligible: true,
                                epa_per_play: 0,
                                plays: 40,
                                games: 3,
                            },
                            defense: {
                                eligible: false,
                                epa_per_play: 1.5,
                                reason: 'Incomplete coverage',
                            },
                        },
                        {
                            split: 'run',
                            offense: { eligible: true, epa_per_play: Infinity },
                            defense: null,
                        },
                    ],
                },
            ],
        },
    });
    assert.match(html, /Offense: 0.000/);
    assert.match(html, /Defense allowed: Unavailable/);
    assert.match(html, /Incomplete coverage/);
    assert.doesNotMatch(html, /NaN|Infinity|1.500/);
});
