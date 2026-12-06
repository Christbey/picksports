// Run with Playwright installed, or PLAYWRIGHT_MODULE_PATH pointing to its index.mjs.
// Exercises real game-page components/CSS with synthetic data; app chrome is stubbed.
import assert from 'node:assert/strict';
import { fileURLToPath } from 'node:url';
import { mkdir } from 'node:fs/promises';
import { createServer } from 'vite';
import vue from '@vitejs/plugin-vue';
import tailwind from '@tailwindcss/vite';

const { chromium } = await import(
    process.env.PLAYWRIGHT_MODULE_PATH || 'playwright'
);
const root = fileURLToPath(new URL('../../', import.meta.url));
const server = await createServer({
    root,
    configFile: false,
    optimizeDeps: {
        noDiscovery: true,
        include: [
            'vue',
            '@inertiajs/vue3',
            '@vueuse/core',
            'lucide-vue-next',
            'reka-ui',
            'class-variance-authority',
            'clsx',
            'tailwind-merge',
        ],
    },
    plugins: [
        {
            name: 'nfl-mobile-fixture',
            enforce: 'pre',
            load(id) {
                if (id.endsWith('/composables/useViewerAccess.ts')) {
                    return 'import { ref } from "vue"; export const useViewerAccess = () => ({ isAdmin: ref(true) });';
                }
                if (id.endsWith('/composables/useNflDetailedGamePage.ts')) {
                    return "export { useFixturePage as useNflDetailedGamePage } from '/tests/browser/fixtures/nfl-mobile.mjs';";
                }
                if (id.endsWith('/game-page/GamePageShell.vue')) {
                    return '<template><main class="mx-auto flex w-full max-w-7xl flex-col gap-4 p-3"><slot /></main></template>';
                }
            },
            configureServer(vite) {
                vite.middlewares.use(
                    '/__nfl-mobile',
                    async (_request, response) => {
                        response.setHeader('Content-Type', 'text/html');
                        response.end(
                            await vite.transformIndexHtml(
                                '/__nfl-mobile',
                                `<!doctype html><html><head><meta name="viewport" content="width=device-width, initial-scale=1"></head><body><div id="app"></div><script type="module">
import { createApp } from 'vue';
import Game from '/resources/js/pages/NFL/Game.vue';
import '/resources/css/app.css';
createApp(Game, { gameId: 1722 }).mount('#app');
</script></body></html>`,
                            ),
                        );
                    },
                );
            },
        },
        vue(),
        tailwind(),
    ],
    resolve: { alias: { '@': `${root}resources/js` } },
    server: { host: '127.0.0.1', port: 0, hmr: false, ws: false, watch: null },
});
let browser;
try {
    await server.listen();
    const { revision } = await server.ssrLoadModule(
        '/tests/browser/fixtures/nfl-mobile.mjs',
    );
    browser = await chromium.launch({
        headless: true,
        channel: process.env.PLAYWRIGHT_CHANNEL,
    });
    const page = await browser.newPage();
    const errors = [];
    page.on('pageerror', (error) => {
        errors.push(error.message);
        console.error(error.message);
    });
    let researchRequests = 0;
    await page.route('**/api/v2/sports/nfl/games/1722/research', (route) => {
        researchRequests++;
        return route.fulfill({
            json: { data: { game_id: 1722, revisions: [revision] } },
        });
    });
    const assertVisible = async (locator, expected = true) =>
        assert.equal(await locator.isVisible(), expected);
    const checkWidth = async () => {
        if (
            await page.evaluate(
                () => document.documentElement.scrollWidth > innerWidth,
            )
        ) {
            if (process.env.MOBILE_SCREENSHOT_DIR)
                await page.screenshot({
                    path: `${process.env.MOBILE_SCREENSHOT_DIR}/overflow-failure.png`,
                    fullPage: true,
                });
            console.error(
                await page.evaluate(() =>
                    [...document.querySelectorAll('body *')]
                        .map((e) => ({
                            tag: e.tagName,
                            cls: e.className,
                            text: e.textContent.slice(0, 70),
                            right: e.getBoundingClientRect().right,
                            width: e.getBoundingClientRect().width,
                        }))
                        .filter((e) => e.right > innerWidth + 1 && e.width > 0)
                        .slice(-20),
                ),
            );
        }
        assert.equal(
            await page.evaluate(
                () => document.documentElement.scrollWidth <= innerWidth,
            ),
            true,
            'No page-level horizontal overflow',
        );
    };
    const nav = page.getByRole('navigation', { name: 'Game sections' });
    const checkTabText = async () => {
        assert.equal(
            await nav.evaluate((element) =>
                [...element.querySelectorAll('[data-section-label]')].every(
                    (label) => {
                        const button = label
                            .closest('button')
                            .getBoundingClientRect();
                        const range = document.createRange();
                        range.selectNodeContents(label);
                        return [...range.getClientRects()].every(
                            (rect) =>
                                rect.left >= button.left - 1 &&
                                rect.right <= button.right + 1 &&
                                rect.top >= button.top - 1 &&
                                rect.bottom <= button.bottom + 1,
                        );
                    },
                ),
            ),
            true,
            'Tab labels wrap within their button bounds',
        );
    };
    const checkMatchupRow = async () => {
        const cells = await page.locator('[data-matchup-row] > *').all();
        assert.equal(cells.length, 3);
        const boxes = await Promise.all(
            cells.map((cell) => cell.boundingBox()),
        );
        const centers = boxes.map((box) => box.y + box.height / 2);
        assert.ok(
            Math.max(...centers) - Math.min(...centers) <= 2,
            'Teams and score stay aligned in one row',
        );
        assert.ok(
            boxes[0].x + boxes[0].width <= boxes[1].x &&
                boxes[1].x + boxes[1].width <= boxes[2].x,
            'Matchup columns do not overlap',
        );
        await assertVisible(
            page.getByRole('link', {
                name: 'Detroit Lions (Away)',
                exact: true,
            }),
        );
        await assertVisible(
            page.getByRole('link', {
                name: 'Buffalo Bills (Home)',
                exact: true,
            }),
        );
    };
    const select = async (name) => {
        await nav.getByRole('button', { name, exact: true }).click();
        await nav
            .getByRole('button', { name, exact: true })
            .and(page.locator('[aria-pressed="true"]'))
            .waitFor();
        await checkWidth();
    };
    const probeReader = async (view) => {
        if (!process.env.SAFARI_READER_SCRIPT || !process.env.READER_FOCUSED)
            return;
        for (const top of [0, 400, 800, 1200]) {
            const candidate = await page.evaluate((y) => {
                scrollTo(0, y);
                const finder = window.ReaderArticleFinderJS;
                finder.resetArticleInformation();
                const available = finder.isReaderModeAvailable();
                const article = finder.articleNode();
                return {
                    available,
                    article:
                        article?.getAttribute('aria-label') ??
                        article
                            ?.querySelector('h2,h3,h4')
                            ?.textContent?.trim() ??
                        article?.tagName ??
                        null,
                };
            }, top);
            assert.equal(
                candidate.available,
                false,
                `${view} at scroll position ${top}: ${candidate.article}`,
            );
        }
    };
    const output = process.env.MOBILE_SCREENSHOT_DIR;
    if (output) await mkdir(output, { recursive: true });
    for (const width of process.env.READER_FOCUSED
        ? [390]
        : [320, 390, 767, 1280]) {
        await page.setViewportSize({ width, height: 844 });
        await page.goto(`${server.resolvedUrls.local[0]}__nfl-mobile`);
        await page.getByText('Pregame forecast', { exact: true }).waitFor();
        await assertVisible(
            page.getByRole('region', { name: 'Final result summary' }),
        );
        await checkMatchupRow();
        const count = researchRequests;
        await assertVisible(
            page.getByText('Pregame forecast', { exact: true }),
        );
        await assertVisible(page.getByText('Model total', { exact: true }));
        await assertVisible(
            page.getByRole('region', { name: 'Forecast and market overview' }),
        );
        await assertVisible(
            page.getByRole('img', {
                name: 'Stored market home spread: -4.5',
                exact: true,
            }),
        );
        await assertVisible(page.getByText('48.5', { exact: true }).first());
        await assertVisible(page.getByText('1500', { exact: true }), false);
        await assertVisible(
            page.getByText('Total Yards', { exact: true }),
            false,
        );
        await page
            .locator('summary')
            .filter({ hasText: 'Team ratings' })
            .click();
        await assertVisible(page.getByText('1500', { exact: true }));
        await assertVisible(
            page.getByText('Captured pregame Elo rating', { exact: true }),
        );
        if (output && width === 390) {
            await page.screenshot({
                path: `${output}/team-ratings-390.png`,
                fullPage: true,
            });
        }

        await page
            .locator('summary')
            .filter({ hasText: 'Team ratings' })
            .click();
        await page
            .locator('summary')
            .filter({ hasText: 'Box score & game statistics' })
            .click();
        await assertVisible(page.getByText('Total Yards', { exact: true }));
        assert.equal(
            await page
                .locator('.ui-table-wrap')
                .evaluateAll((elements) =>
                    elements.every(
                        (element) =>
                            element.scrollWidth <= element.clientWidth + 1,
                    ),
                ),
            true,
            'Box score needs no horizontal swipe',
        );
        await checkWidth();
        await page
            .locator('summary')
            .filter({ hasText: 'Box score & game statistics' })
            .click();
        await assertVisible(
            page.getByRole('heading', { name: 'Team comparison', exact: true }),
            false,
        );
        await assertVisible(
            page.getByText('Verified supporting claim.', { exact: true }),
            false,
        );
        await assertVisible(
            page.getByText('DET Starter 1', { exact: true }),
            false,
        );
        assert.equal(
            await page.getByText('Betting Plan', { exact: true }).count(),
            0,
        );
        for (const button of await nav.getByRole('button').all()) {
            assert.ok((await button.boundingBox()).height >= 44);
        }
        await checkWidth();
        if (output && width === 390)
            await page.screenshot({
                path: `${output}/overview-390.png`,
                fullPage: true,
            });
        if (process.env.SAFARI_READER_SCRIPT && process.env.READER_FOCUSED) {
            await page.addScriptTag({ path: process.env.SAFARI_READER_SCRIPT });
        }
        await select('Research');
        await assertVisible(
            page.getByText('Pregame forecast', { exact: true }),
            false,
        );
        await assertVisible(
            page.getByText('Matchup research', { exact: true }),
        );
        await assertVisible(
            page.getByText('Verified supporting claim.', { exact: true }),
        );
        await assertVisible(page.getByRole('heading', { name: 'References' }));
        assert.equal(
            await page
                .getByRole('link', { name: '[1] example.com', exact: true })
                .getAttribute('href'),
            'https://example.com/evidence',
        );
        assert.equal(
            await page.getByText('Forecast history', { exact: true }).count(),
            0,
        );
        await checkWidth();
        await select('Roster');
        await page
            .locator('summary')
            .filter({ hasText: 'Depth charts & starters' })
            .click();
        await assertVisible(page.getByText('DET Starter 1', { exact: true }));
        await checkWidth();
        await select('Trends');
        const evidence = page.getByRole('region', {
            name: 'Team evidence windows',
        });
        const metrics = evidence.getByRole('table', {
            name: 'Team comparison metrics',
        });
        await assertVisible(metrics);
        await assertVisible(
            page.getByRole('region', { name: 'Visual team comparison' }),
        );
        await assertVisible(
            metrics.getByRole('columnheader', { name: 'DET', exact: true }),
        );
        await assertVisible(
            metrics.getByRole('columnheader', { name: 'BUF', exact: true }),
        );
        assert.ok(
            (
                await evidence
                    .getByRole('region', { name: 'Visual team comparison' })
                    .boundingBox()
            ).y < 700,
            'Visual comparison should start in the first screen',
        );
        await evidence
            .getByRole('combobox', { name: 'Evidence window' })
            .selectOption('historical');
        await assertVisible(metrics);
        await evidence
            .getByText('Samples, ranks & methodology', { exact: true })
            .click();
        await evidence
            .getByText(/Regular season only. Windows overlap./)
            .waitFor({ state: 'visible' });
        await probeReader('Trends metrics help');
        await checkWidth();
        if (output && width === 390)
            await page.screenshot({
                path: `${output}/trends-390.png`,
                fullPage: true,
            });
        await select('Overview');
        await assertVisible(
            page.getByText('Pregame forecast', { exact: true }),
        );
        assert.equal(
            researchRequests,
            count,
            'Navigation must not refetch research',
        );
        // Resizing retains the selected section; other panels remain available through navigation.
        await select('Research');
        await page.setViewportSize({ width: 1280, height: 900 });
        await checkMatchupRow();
        await assertVisible(nav);
        await select('Overview');
        await assertVisible(
            page.getByText('Pregame forecast', { exact: true }),
        );
        if (output && width === 390) {
            await page.screenshot({
                path: `${output}/overview-desktop.png`,
                fullPage: true,
            });
            await page.evaluate(() =>
                document.documentElement.classList.add('dark'),
            );
            await page
                .getByText('Pregame forecast', { exact: true })
                .locator('xpath=ancestor::*[@data-slot="card"]')
                .screenshot({ path: `${output}/forecast-desktop-dark.png` });
            await page.evaluate(() =>
                document.documentElement.classList.remove('dark'),
            );
        }
        await select('Trends');
        await assertVisible(
            page.getByRole('heading', { name: 'Team comparison', exact: true }),
        );
        await assertVisible(
            metrics.getByRole('columnheader', { name: 'DET', exact: true }),
        );
        await assertVisible(
            metrics.getByRole('columnheader', { name: 'BUF', exact: true }),
        );
        await checkWidth();
        await page.evaluate(
            () => (document.documentElement.style.fontSize = '200%'),
        );
        await checkWidth();
        await page.evaluate(
            () => (document.documentElement.style.fontSize = ''),
        );
        console.log(
            `PASS: ${width}px mobile navigation, evidence, holds, overflow, 1280px desktop restoration`,
        );
    }
    for (const phase of ['scheduled', 'live']) {
        await page.setViewportSize({ width: 320, height: 844 });
        await page.goto(
            `${server.resolvedUrls.local[0]}__nfl-mobile?phase=${phase}`,
        );
        await page.getByText('Pregame forecast', { exact: true }).waitFor();
        await assertVisible(
            page.getByRole('region', { name: 'Final result summary' }),
            false,
        );
        await checkMatchupRow();
        await checkWidth();
        await page.evaluate(
            () => (document.documentElement.style.fontSize = '200%'),
        );
        await checkWidth();
        await checkTabText();
        if (output)
            await page.screenshot({
                path: `${output}/${phase}-text-200.png`,
                fullPage: true,
            });
        const scoreTable = page.getByRole('table', {
            name: 'Linescore',
            exact: true,
        });
        await scoreTable.evaluate(
            (element) => (element.style.minWidth = '40rem'),
        );
        await checkWidth();
        assert.equal(
            await scoreTable.evaluate(
                (element) =>
                    element.parentElement.scrollWidth >
                    element.parentElement.clientWidth,
            ),
            true,
            'Wide linescores scroll within their own container',
        );
        await scoreTable.evaluate((element) => (element.style.minWidth = ''));
        for (const font of ['Arial', 'monospace']) {
            await page.evaluate(
                (value) => (document.body.style.fontFamily = value),
                font,
            );
            await checkWidth();
            await checkMatchupRow();
            await checkTabText();
        }
        await page.evaluate(() => {
            document.documentElement.style.fontSize = '';
            document.body.style.fontFamily = '';
        });
        console.log(
            `PASS: 320px ${phase} matchup header, doubled text and fallback fonts`,
        );
    }
    assert.deepEqual(errors, [], 'No browser runtime errors');
} finally {
    await browser?.close();
    await server.close();
}
