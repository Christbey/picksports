// Replays captured real Laravel Blade responses with their actual security headers.
// No PHP HTTP server, deployed fixture route, provider connection or authentication claim.
import assert from 'node:assert/strict';
import { createServer } from 'node:http';
import { mkdtempSync, mkdirSync, readFileSync, statSync, lstatSync, realpathSync, writeFileSync, chmodSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { resolve, join, extname } from 'node:path';
import { fileURLToPath } from 'node:url';
import { spawnSync } from 'node:child_process';
import { launchFixtureBrowser } from '../accessibility/runtime.mjs';
const { chromium } = await import('playwright');
const root = fileURLToPath(new URL('../../../', import.meta.url));
const owner = realpathSync(mkdtempSync(join(process.env.RUNNER_TEMP || tmpdir(), 'picksports-sensitive-csp-')));
chmodSync(owner, 0o700);
console.log('CSP_OWNED_OUTPUT', owner);
const capture = join(owner, 'capture');
mkdirSync(capture, { mode: 0o700 });
const outcomes = [];
const documents = new Map();
const prefetchResponses = new Map();
const requests = [];
const networks = [];
let browser;
let origin;
const mime = { '.js': 'text/javascript', '.css': 'text/css', '.json': 'application/json', '.webmanifest': 'application/manifest+json', '.svg': 'image/svg+xml', '.png': 'image/png', '.ico': 'image/x-icon', '.woff2': 'font/woff2', '.woff': 'font/woff' };
const server = createServer((request, response) => {
    try {
        const url = new URL(request.url, origin);
        assert.equal(url.origin, origin);
        assert(requests.length < 3000, 'Owned request budget exceeded');
        if (request.method === 'POST' && url.pathname.startsWith('/api/v2/security/reports/')) {
            let bytes = 0;
            request.on('data', (chunk) => { bytes += chunk.length; if (bytes > 16384) request.destroy(); });
            request.on('end', () => { response.writeHead(bytes <= 16384 ? 204 : 413); response.end(); });
            return;
        }
        if (request.method === 'POST' && url.pathname === '/app/heartbeat') {
            // Actual shell sends this background POST; fixture acknowledgement writes no user/cache state.
            let body = '';
            request.on('data', (chunk) => { body += chunk; if (body.length > 64) request.destroy(); });
            request.on('end', () => {
                if (body !== '{}') { requests.push({ refused: true, path: '/app/heartbeat' }); response.writeHead(400); response.end(); return; }
                requests.push({ path: '/app/heartbeat', syntheticAcknowledgementOnly: true });
                response.writeHead(204); response.end();
            });
            return;
        }
        assert.equal(request.method, 'GET', 'No application mutation is served by this fixture');
        if (request.headers['x-inertia'] && request.headers.purpose === 'prefetch' && prefetchResponses.has(url.pathname)) {
            const captured = prefetchResponses.get(url.pathname);
            requests.push({ path: url.pathname, capturedPrefetch: true, inertia: true });
            response.writeHead(captured.status, captured.headers); response.end(captured.body); return;
        }
        if (documents.has(url.pathname)) {
            const queue = documents.get(url.pathname);
            assert(queue.length > 0, 'Captured document inventory exhausted');
            assert(!request.headers['x-inertia'], 'Sensitive-boundary transitions must be full document requests');
            const document = queue.shift();
            requests.push({ path: url.pathname, document: true, label: document.label, inertia: false });
            response.writeHead(200, document.headers);
            response.end(document.html);
            return;
        }
        if (url.pathname === '/passkeys') {
            assert.equal(request.method, 'GET');
            assert(request.headers.accept?.includes('application/json'));
            requests.push({ path: '/passkeys', synthetic: 'empty-passkey-inventory', method: request.method });
            response.writeHead(200, { 'Content-Type': 'application/json', 'Cache-Control': 'no-store' });
            response.end(JSON.stringify({ passkeys: [] }));
            return;
        }
        const pathname = decodeURIComponent(url.pathname);
        assert(!pathname.includes('\0'));
        const publicRoot = resolve(root, 'public');
        const path = resolve(publicRoot, '.' + pathname);
        assert(path.startsWith(publicRoot + '/'));
        assert(pathname.startsWith('/build/') || ['/favicon.ico', '/favicon.svg', '/apple-touch-icon.png', '/site.webmanifest', '/icon-192.png', '/icon-512.png', '/icon-512-maskable.png', '/picksports-share.png'].includes(pathname), 'Only built assets and fixed icons are served');
        assert(lstatSync(path).isFile() && !lstatSync(path).isSymbolicLink());
        assert(realpathSync(path).startsWith(realpathSync(publicRoot) + '/'));
        const size = statSync(path).size;
        assert(size <= 8388608 && statSync(path).isFile());
        requests.push({ path: pathname, document: false });
        response.writeHead(200, { 'Content-Type': mime[extname(path)] || 'application/octet-stream', 'X-Content-Type-Options': 'nosniff' });
        response.end(readFileSync(path));
    } catch (error) {
        requests.push({ refused: true, path: new URL(request.url, origin).pathname, reason: error.message });
        response.writeHead(500, { 'Content-Type': 'text/plain' });
        response.end('Owned CSP fixture request refused');
    }
});
async function context() {
    const context = await browser.newContext({ viewport: { width: 1280, height: 900 }, serviceWorkers: 'block' });
    const state = { denied: [], websockets: 0 };
    networks.push(state);
    await context.routeWebSocket('**/*', (socket) => { state.websockets++; socket.close(); });
    await context.route('**/*', async (route) => {
        const url = new URL(route.request().url());
        if (url.origin !== origin || url.protocol !== 'http:') {
            assert(state.denied.length < 100);
            // Fonts/GTM are intentionally not contacted. Their delivery/container behavior is not qualified.
            state.denied.push({ origin: url.origin, path: url.pathname });
            await route.abort('blockedbyclient');
        } else await route.continue();
    });
    const page = await context.newPage();
    page.setDefaultTimeout(15000);
    page.setDefaultNavigationTimeout(20000);
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    return { context, page, errors };
}
async function mounted(page, pathname) {
    await page.waitForURL(origin + pathname);
    await page.waitForFunction(() => Boolean(document.querySelector('#app')?.__vue_app__));
}
async function run(id, action) {
    const scope = await context();
    try {
        await action(scope.page);
        assert.deepEqual(scope.errors, [], 'Real built application must not raise JavaScript exceptions');
        outcomes.push({ id, status: 'passed' });
    } catch (error) {
        outcomes.push({ id, status: 'failed', error: error.message });
        throw error;
    } finally { await scope.context.close(); }
}
try {
    await new Promise((resolve, reject) => { server.once('error', reject); server.listen(0, '127.0.0.1', resolve); });
    origin = `http://127.0.0.1:${server.address().port}`;
    const php = spawnSync('php', ['-d', 'memory_limit=256M', 'vendor/bin/pest', 'tests/browser/security/CaptureDocumentsTest.php', '--do-not-cache-result', '--display-all-issues', '--fail-on-phpunit-warning', '--fail-on-phpunit-notice'], {
        cwd: root, encoding: 'utf8', timeout: 60000, maxBuffer: 4194304,
        env: { ...process.env, APP_ENV: 'testing', APP_DEBUG: 'false', APP_URL: origin,
            DB_CONNECTION: 'sqlite', DB_DATABASE: ':memory:', DB_URL: '', CACHE_STORE: 'array',
            SESSION_DRIVER: 'array', QUEUE_CONNECTION: 'sync', MAIL_MAILER: 'array',
            STRIPE_KEY: '', STRIPE_SECRET: '', PICKSPORTS_CSP_CAPTURE_DIR: capture,
            PICKSPORTS_CSP_CAPTURE_ORIGIN: origin },
    });
    writeFileSync(join(owner, 'capture.log'), (php.stdout || '') + (php.stderr || ''), { mode: 0o600 });
    assert.equal(php.error, undefined, 'PHP capture must terminate within its bounds');
    assert.equal(php.status, 0, 'Real Laravel capture failed; see owned capture.log');
    const data = JSON.parse(readFileSync(join(capture, 'documents.json'), 'utf8'));
    assert.equal(data.origin, origin);
    assert.equal(data.documents.length, 7);
    for (const document of data.documents) {
        assert(['/','/login','/settings/profile'].includes(document.path));
        if (!documents.has(document.path)) documents.set(document.path, []);
        documents.get(document.path).push(document);
    }
    for (const [path, captured] of Object.entries(data.prefetchResponses)) {
        assert.equal(path, '/settings/profile'); assert.equal(captured.status, 409);
        assert.equal(captured.headers['X-Inertia-Location'], origin + path);
        prefetchResponses.set(path, captured);
    }
    browser = await launchFixtureBrowser(chromium);
    await run('CSP01-built-login-functional', async (page) => {
        const response = await page.goto(origin + '/login');
        assert(response.headers()['content-security-policy']);
        await mounted(page, '/login');
        const reveal = page.getByRole('button', { name: 'Use email instead', exact: true });
        await reveal.focus();
        await page.keyboard.press('Enter');
        const email = page.getByRole('textbox', { name: 'Email address', exact: true });
        await email.focus();
        await page.keyboard.type('csp-local@example.test');
        assert.equal(await email.inputValue(), 'csp-local@example.test');
        assert.equal(await page.getByRole('button', { name: 'Log in', exact: true }).count(), 1);
    });
    await run('CSP02-inline-handler-and-foreign-script-blocked', async (page) => {
        await page.goto(origin + '/login');
        await mounted(page, '/login');
        await page.evaluate(() => {
            window.__cspUnexpected = 0; window.__cspAllowed = 0; window.__cspViolations = [];
            document.addEventListener('securitypolicyviolation', (event) => {
                if (event.disposition === 'enforce') window.__cspViolations.push({ directive: event.effectiveDirective, blocked: event.blockedURI });
            });
            const inline = document.createElement('script'); inline.textContent = 'window.__cspUnexpected = 1'; document.head.append(inline);
            const foreign = document.createElement('script'); foreign.src = 'https://csp-negative.invalid/blocked.js'; document.head.append(foreign);
            const button = document.createElement('button'); button.type = 'button'; button.id = 'csp-negative-handler';
            button.setAttribute('onclick', 'window.__cspUnexpected = 2'); button.textContent = 'Synthetic CSP negative'; document.body.append(button);
            const allowed = document.createElement('script'); allowed.nonce = document.querySelector('script[nonce]').nonce;
            allowed.textContent = 'window.__cspAllowed = 1'; document.head.append(allowed);
        });
        await page.locator('#csp-negative-handler').click();
        await page.waitForFunction(() => window.__cspViolations.length >= 3);
        const state = await page.evaluate(() => ({ allowed: window.__cspAllowed, unexpected: window.__cspUnexpected, violations: window.__cspViolations }));
        assert.equal(state.allowed, 1); assert.equal(state.unexpected, 0);
        assert(state.violations.some((row) => row.directive === 'script-src-attr'));
        assert(state.violations.some((row) => row.blocked.startsWith('https://csp-negative.invalid')));
    });
    await run('CSP03-built-profile-and-dynamic-menu', async (page) => {
        await page.goto(origin + '/settings/profile'); await mounted(page, '/settings/profile');
        const name = page.getByRole('textbox', { name: 'Name', exact: true });
        assert.equal(await name.inputValue(), 'CSP Fixture User');
        await name.fill('CSP Local Edit'); assert.equal(await name.inputValue(), 'CSP Local Edit');
        await page.getByRole('button', { name: /CSP Fixture User/ }).click();
        await page.getByRole('menu').waitFor({ state: 'visible' });
        await page.keyboard.press('Escape');
    });
    await run('CSP04-enter-and-leave-sensitive-full-documents', async (page) => {
        await page.goto(origin + '/'); await mounted(page, '/');
        await page.evaluate(() => { window.__cspNavigationMarker = 'old-public-document'; });
        await page.getByRole('link', { name: 'Log in', exact: true }).first().click();
        await mounted(page, '/login');
        assert.equal(await page.evaluate(() => window.__cspNavigationMarker), undefined);
        assert.equal(await page.locator('meta[name="ps-sensitive-document"]').getAttribute('content'), 'true');
        await page.evaluate(() => { window.__cspNavigationMarker = 'old-sensitive-document'; });
        await page.locator(`a[href="/"],a[href="${origin}/"]`).first().click();
        await mounted(page, '/');
        assert.equal(await page.evaluate(() => window.__cspNavigationMarker), undefined);
        assert.equal(await page.locator('meta[name="ps-sensitive-document"]').getAttribute('content'), 'false');
    });
    assert.deepEqual(outcomes.map((row) => row.id), ['CSP01-built-login-functional', 'CSP02-inline-handler-and-foreign-script-blocked', 'CSP03-built-profile-and-dynamic-menu', 'CSP04-enter-and-leave-sensitive-full-documents']);
    assert(requests.every((row) => !row.refused));
    for (const state of networks) {
        assert.equal(state.websockets, 0);
        assert(state.denied.every((row) => ['https://fonts.bunny.net','https://cdn.jsdelivr.net','https://www.googletagmanager.com','https://pagead2.googlesyndication.com'].includes(row.origin)), 'Unexpected attempted external origin');
    }
    console.log(JSON.stringify({ passed: 4, scope: 'Built HTML/header snapshots, synthetic user, no form submissions or live provider calls', owner }));
} finally {
    console.log('CSP_OUTCOMES', JSON.stringify(outcomes));
    writeFileSync(join(owner, 'browser-results.json'), JSON.stringify({ outcomes, requests, networks,
        limits: ['Snapshots are replayed; nonce freshness is separately tested in actual Laravel captures/PHP controls.', 'External fonts/GTM are blocked by the fixture, not qualified.', 'No manual assistive-technology, production headers, auth delivery or full application conformance claim.'] }, null, 2), { mode: 0o600 });
    if (browser) await browser.close();
    await new Promise((resolve) => server.close(resolve));
}
