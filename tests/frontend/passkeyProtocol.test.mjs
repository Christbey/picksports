import assert from 'node:assert/strict';
import { test } from 'node:test';
import {
    deletePasskey,
    registerPasskey,
    signInWithPasskey,
} from '../../resources/js/composables/usePasskeys.ts';

function browser(t, responses) {
    const saved = { document: globalThis.document, fetch: globalThis.fetch };
    const calls = [];
    globalThis.document = {
        cookie: 'XSRF-TOKEN=fixture',
        querySelector: () => ({ getAttribute: () => 'fixture-csrf' }),
    };
    globalThis.fetch = async (url, options) => {
        calls.push({ url, options });
        assert.ok(responses.length, 'Unexpected request');
        return responses.shift();
    };
    t.after(() => {
        globalThis.document = saved.document;
        globalThis.fetch = saved.fetch;
    });
    return calls;
}
for (const [label, body, status, contentType] of [
    ['HTML login', '<html>Login</html>', 200, 'text/html'],
    ['malformed JSON', '{', 200, 'application/json'],
    ['empty response', null, 204, 'application/json'],
    ['null JSON', 'null', 200, 'application/json'],
    ['array JSON', '[]', 200, 'application/json'],
    ['missing receipt', '{}', 200, 'application/json'],
]) {
    test(`passkey removal rejects ${label} without replaying the mutation`, async (t) => {
        const calls = browser(t, [
            new Response(body, {
                status,
                headers: { 'Content-Type': contentType },
            }),
        ]);
        await assert.rejects(
            deletePasskey(7),
            /Unexpected response|Invalid response/,
        );
        assert.equal(calls.length, 1);
        assert.equal(calls[0].url, '/passkeys/7');
        assert.equal(calls[0].options.method, 'DELETE');
    });
}
test('passkey removal accepts its JSON acknowledgment', async (t) => {
    const calls = browser(t, [Response.json({ message: 'Passkey deleted.' })]);
    await deletePasskey(7);
    assert.equal(calls.length, 1);
});
test('passkey removal refreshes CSRF only after an explicit419 refusal', async (t) => {
    const calls = browser(t, [
        Response.json({ message: 'Expired' }, { status: 419 }),
        new Response(null, { status: 204 }),
        Response.json({ message: 'Passkey deleted.' }),
    ]);
    await deletePasskey(7);
    assert.deepEqual(
        calls.map((c) => c.options.method),
        ['DELETE', 'GET', 'DELETE'],
    );
});

function authenticator(t) {
    const saved = {
        window: globalThis.window,
        navigator: Object.getOwnPropertyDescriptor(globalThis, 'navigator'),
        credential: globalThis.PublicKeyCredential,
    };
    const bytes = new Uint8Array([1, 2]).buffer;
    class Credential {
        rawId = bytes;
        response = {
            attestationObject: bytes,
            clientDataJSON: bytes,
            authenticatorData: bytes,
            signature: bytes,
        };
    }
    const redirects = [];
    globalThis.PublicKeyCredential = Credential;
    globalThis.window = {
        isSecureContext: true,
        PublicKeyCredential: Credential,
        location: { assign: (url) => redirects.push(url) },
    };
    Object.defineProperty(globalThis, 'navigator', {
        configurable: true,
        value: {
            credentials: {
                create: async () => new Credential(),
                get: async () => new Credential(),
            },
        },
    });
    t.after(() => {
        globalThis.window = saved.window;
        globalThis.PublicKeyCredential = saved.credential;
        if (saved.navigator)
            Object.defineProperty(globalThis, 'navigator', saved.navigator);
        else delete globalThis.navigator;
    });
    return redirects;
}
function options(operation) {
    return operation === 'register'
        ? {
              publicKey: {
                  challenge: 'AQI',
                  rp: { id: 'fixture.invalid', name: 'Fixture' },
                  user: { id: 'AQI', name: 'fixture', displayName: 'Fixture' },
                  pubKeyCredParams: [{ type: 'public-key', alg: -7 }],
                  excludeCredentials: [],
              },
          }
        : {
              challenge_id: 'fixture-challenge',
              publicKey: {
                  challenge: 'AQI',
                  rpId: 'fixture.invalid',
                  allowCredentials: [],
                  userVerification: 'preferred',
              },
          };
}
for (const operation of ['register', 'sign-in']) {
    for (const [label, body, status, contentType] of [
        ['HTML login', '<html>Login</html>', 200, 'text/html'],
        ['malformed JSON', '{', 200, 'application/json'],
        ['empty response', null, 204, 'application/json'],
        ['null JSON', 'null', 200, 'application/json'],
        ['array JSON', '[]', 200, 'application/json'],
        ['missing receipt', '{}', 200, 'application/json'],
    ]) {
        test(`passkey ${operation} rejects final ${label} without claiming success or retrying`, async (t) => {
            const calls = browser(t, [
                Response.json(options(operation)),
                new Response(body, {
                    status,
                    headers: { 'Content-Type': contentType },
                }),
            ]);
            const redirects = authenticator(t);
            await assert.rejects(
                operation === 'register'
                    ? registerPasskey('Fixture')
                    : signInWithPasskey(),
                /Unexpected response|Invalid response/,
            );
            assert.equal(calls.length, 2);
            assert.deepEqual(redirects, []);
            assert.ok(calls[1].url.endsWith('/verify'));
        });
    }
    test(`passkey ${operation} accepts the owning JSON verification receipt`, async (t) => {
        const acknowledgment =
            operation === 'register'
                ? { message: 'Passkey saved.', passkey: { id: 7 } }
                : { redirect: '/dashboard' };
        const calls = browser(t, [
            Response.json(options(operation)),
            Response.json(acknowledgment),
        ]);
        const redirects = authenticator(t);
        await (operation === 'register'
            ? registerPasskey('Fixture')
            : signInWithPasskey());
        assert.equal(calls.length, 2);
        assert.deepEqual(
            redirects,
            operation === 'register' ? [] : ['/dashboard'],
        );
    });
}
