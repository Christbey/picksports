import assert from 'node:assert/strict';
import { after, afterEach, before, beforeEach, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { createServer } from 'vite';

let server;
let context;
const originalFetch = globalThis.fetch;
const json = (body, status = 200) =>
    new Response(JSON.stringify(body), {
        status,
        headers: { 'Content-Type': 'application/json' },
    });
before(async () => {
    server = await createServer({
        configFile: false,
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
    context = await server.ssrLoadModule('/frontend/src/context.ts');
});
beforeEach(() => {
    context.session.context = null;
    context.session.loaded = false;
});
afterEach(() => {
    globalThis.fetch = originalFetch;
});
after(async () => server?.close());

test('concurrent account loads share the API client and preserve returned permissions', async () => {
    const calls = [];
    let resolve;
    globalThis.fetch = async (url, options) => {
        calls.push({ url, options });
        return new Promise((done) => {
            resolve = done;
        });
    };
    const first = context.loadSession();
    const second = context.loadSession();
    assert.equal(calls.length, 1);
    assert.equal(calls[0].url, '/api/v2/auth/context');
    assert.equal(calls[0].options.credentials, 'same-origin');
    const account = {
        name: 'PickSports',
        auth: { user: { id: 7 } },
        subscription: { tier: 'free', tiers_enabled: true, features: [] },
    };
    resolve(json({ data: account }));
    await Promise.all([first, second]);
    assert.equal(
        new Headers(calls[0].options.headers).get('Accept'),
        'application/json',
    );
    assert.deepEqual(
        JSON.parse(JSON.stringify(context.session.context)),
        account,
    );
    assert.equal(context.session.loaded, true);
});

test('unauthorized account context becomes a signed-out session', async () => {
    globalThis.fetch = async () => json({ message: 'Unauthenticated' }, 401);
    await context.loadSession();
    assert.equal(context.session.context, null);
    assert.equal(context.session.loaded, true);
});

test('access failures and missing context stay retryable instead of becoming signed-out success', async () => {
    for (const response of [
        json({ message: 'Forbidden' }, 403),
        json({ data: null }),
        new Response(null, { status: 204 }),
    ]) {
        globalThis.fetch = async () => response;
        await assert.rejects(context.loadSession());
        assert.equal(context.session.loaded, false);
    }
    globalThis.fetch = async () => json({ data: { name: 'Recovered' } });
    await context.loadSession();
    assert.equal(context.session.context.name, 'Recovered');
    assert.equal(context.session.loaded, true);
});
