import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { afterEach, beforeEach, test } from 'node:test';
import ts from 'typescript';

const source = await readFile(
    new URL('../../resources/js/composables/usePasskeys.ts', import.meta.url),
    'utf8',
);
const compiled = ts.transpileModule(source, {
    compilerOptions: {
        target: ts.ScriptTarget.ES2022,
        module: ts.ModuleKind.ESNext,
    },
}).outputText;
const { deletePasskey, registerPasskey, signInWithPasskey } = await import(
    `data:text/javascript;base64,${Buffer.from(`${compiled}\n//# sourceURL=passkey-module-under-test.mjs`).toString('base64')}`
);

const globals = [
    'document',
    'fetch',
    'window',
    'navigator',
    'PublicKeyCredential',
];
let originals;
let requests;
let metaToken;
let serverToken;
let refreshes;
let credentialPrompts;
let redirected;

class TestCredential {
    rawId = new Uint8Array([1, 2, 3]).buffer;
    response = {
        clientDataJSON: new Uint8Array([4, 5, 6]).buffer,
        authenticatorData: new Uint8Array([7, 8, 9]).buffer,
        signature: new Uint8Array([10, 11, 12]).buffer,
        attestationObject: new Uint8Array([13, 14, 15]).buffer,
    };
}

function json(body, status = 200) {
    return new Response(JSON.stringify(body), {
        status,
        headers: { 'Content-Type': 'application/json' },
    });
}

function setGlobal(name, value) {
    Object.defineProperty(globalThis, name, { configurable: true, value });
}

beforeEach(() => {
    originals = Object.fromEntries(
        globals.map((name) => [
            name,
            Object.getOwnPropertyDescriptor(globalThis, name),
        ]),
    );
    requests = [];
    refreshes = 0;
    credentialPrompts = 0;
    redirected = null;
    metaToken = 'stale-page-token';
    serverToken = 'current-cookie';
    setGlobal('document', {
        cookie: 'XSRF-TOKEN=current-cookie',
        querySelector: () =>
            metaToken ? { getAttribute: () => metaToken } : null,
    });
    setGlobal('PublicKeyCredential', TestCredential);
    setGlobal('window', {
        isSecureContext: true,
        PublicKeyCredential: TestCredential,
        location: {
            assign: (url) => {
                redirected = url;
            },
        },
    });
    setGlobal('navigator', {
        credentials: {
            get: async () => {
                credentialPrompts++;
                return new TestCredential();
            },
            create: async () => {
                credentialPrompts++;
                return new TestCredential();
            },
        },
    });
    setGlobal('fetch', async (url, options) => {
        requests.push({ url, ...options });
        if (url === '/sanctum/csrf-cookie') {
            refreshes++;
            document.cookie = 'XSRF-TOKEN=refreshed-cookie';
            serverToken = 'refreshed-cookie';
            return json({});
        }
        // Match Laravel's header precedence; a stale page token must fail even
        // when the cookie header is valid.
        const token =
            options.headers['X-CSRF-TOKEN'] ?? options.headers['X-XSRF-TOKEN'];
        if (token !== serverToken) return json({}, 419);
        if (url.endsWith('/options')) {
            return json({
                challenge_id: 'challenge-id',
                publicKey: {
                    challenge: 'Y2hhbGxlbmdl',
                    rpId: 'picksports.app',
                    rp: { id: 'picksports.app', name: 'PickSports' },
                    user: {
                        id: 'MQ',
                        name: 'test@example.com',
                        displayName: 'Test',
                    },
                    pubKeyCredParams: [{ type: 'public-key', alg: -7 }],
                    allowCredentials: [],
                    excludeCredentials: [],
                    userVerification: 'required',
                },
            });
        }
        return json({
            redirect: '/dashboard',
            message: 'Passkey deleted.',
            passkey: { id: 1 },
        });
    });
});

afterEach(() => {
    for (const name of globals) {
        if (originals[name])
            Object.defineProperty(globalThis, name, originals[name]);
        else delete globalThis[name];
    }
});

for (const [name, operation] of [
    ['sign-in', () => signInWithPasskey()],
    ['registration', () => registerPasskey('My passkey')],
    ['deletion', () => deletePasskey(1)],
]) {
    test(`${name} uses the cookie without a stale page-token override`, async () => {
        await operation();
        assert.equal(refreshes, 0);
        for (const request of requests) {
            assert.equal(request.headers['X-CSRF-TOKEN'], undefined);
            assert.equal(request.headers['X-XSRF-TOKEN'], 'current-cookie');
        }
    });

    test(`${name} retries 419 once with the refreshed cookie`, async () => {
        serverToken = 'server-rotated-token';
        await operation();
        assert.equal(refreshes, 1);
        const retry = requests[2];
        assert.equal(retry.url, requests[0].url);
        assert.equal(retry.headers['X-XSRF-TOKEN'], 'refreshed-cookie');
        assert.equal(retry.headers['X-CSRF-TOKEN'], undefined);
        if (name === 'sign-in') assert.equal(redirected, '/dashboard');
        assert.equal(credentialPrompts, name === 'deletion' ? 0 : 1);
    });
}

test('a current cookie works without a CSRF meta tag', async () => {
    metaToken = null;
    await deletePasskey(1);
    assert.equal(requests[0].headers['X-XSRF-TOKEN'], 'current-cookie');
});

test('deletion falls back to the page token when no cookie exists', async () => {
    document.cookie = '';
    metaToken = serverToken;
    await deletePasskey(1);
    assert.equal(requests[0].headers['X-CSRF-TOKEN'], serverToken);
    assert.equal(requests[0].headers['X-XSRF-TOKEN'], undefined);
});

test('a persistent 419 stops after one refresh', async () => {
    setGlobal('fetch', async (url) => {
        if (url === '/sanctum/csrf-cookie') {
            refreshes++;
            return json({});
        }
        requests.push(url);
        return json({}, 419);
    });
    await assert.rejects(deletePasskey(1), /Your session expired/);
    assert.equal(refreshes, 1);
    assert.equal(requests.length, 2);
});
