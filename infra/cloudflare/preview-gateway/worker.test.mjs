// Run with: node --test infra/cloudflare/preview-gateway/worker.test.mjs
import assert from 'node:assert/strict';
import test from 'node:test';
import worker, {
    movedAddress,
    pointAtGateway,
    readCookie,
    setLocation,
    starting,
    withoutCookie,
    waitingForComputer,
    withoutFrameBlock,
} from './worker.js';

const env = {
    APP_URL: 'https://onedrop.io',
    GATEWAY_DOMAIN: 'onedrop.io',
    GATEWAY_SECRET: 'the-secret',
};

/**
 * Run the Worker on a request, with the app's authorize answer given and every outgoing fetch recorded.
 */
async function run(
    url,
    authorize,
    { cookie, headers: sentHeaders = {}, upstream } = {},
) {
    const sent = [];
    const store = new Map();

    globalThis.caches = {
        default: {
            match: async (key) => store.get(key.url)?.clone(),
            put: async (key, response) => store.set(key.url, response),
        },
    };
    globalThis.fetch = async (input, init = {}) => {
        const target = String(input instanceof Request ? input.url : input);
        sent.push({
            url: target,
            headers: new Headers(init.headers ?? input.headers),
        });

        if (target.startsWith('https://onedrop.io/sandbox-gateway/authorize')) {
            return authorize();
        }

        if (upstream) {
            return upstream(target);
        }

        return new Response(`from ${target}`, {
            headers: { 'Content-Type': 'text/plain' },
        });
    };

    const headers = {
        ...sentHeaders,
        ...(cookie ? { Cookie: `onedrop_gateway=${cookie}` } : {}),
    };
    const waits = [];
    const response = await worker.fetch(new Request(url, { headers }), env, {
        waitUntil: (p) => waits.push(p),
    });
    await Promise.all(waits);

    return { response, sent, store };
}

test('links and redirects to the provider address point at the gateway address', async () => {
    const response = new Response(
        '<link href="https://abc.preview.bl.run/app.css"><a href="/x">',
        {
            status: 200,
            headers: {
                'Content-Type': 'text/html',
                'Content-Length': '60',
                Location: 'https://abc.preview.bl.run/contacts',
            },
        },
    );

    const out = await pointAtGateway(
        response,
        'abc.preview.bl.run',
        'preview-12.onedrop.io',
    );

    assert.equal(
        await out.text(),
        '<link href="https://preview-12.onedrop.io/app.css"><a href="/x">',
    );
    assert.equal(
        out.headers.get('Location'),
        'https://preview-12.onedrop.io/contacts',
    );
    assert.equal(out.headers.get('Content-Length'), null);
});

test('http links and redirects to the provider address become https, as the gateway address only is', async () => {
    // E2B says nothing of https to the sandbox, so a sign-in's redirect came back http and the workspace's https
    // frame refused it.
    const response = new Response(
        '<a href="http://8081-abc.e2b.app/home">{"url":"http:\\/\\/8081-abc.e2b.app\\/x"}',
        {
            status: 302,
            headers: {
                'Content-Type': 'text/html',
                Location: 'http://8081-abc.e2b.app/login',
            },
        },
    );

    const out = await pointAtGateway(
        response,
        '8081-abc.e2b.app',
        'preview-12.onedrop.dev',
    );

    assert.equal(
        out.headers.get('Location'),
        'https://preview-12.onedrop.dev/login',
    );
    assert.equal(
        await out.text(),
        '<a href="https://preview-12.onedrop.dev/home">{"url":"https:\\/\\/preview-12.onedrop.dev\\/x"}',
    );
});

test('binary answers pass through untouched', async () => {
    const out = await pointAtGateway(
        new Response('abc.preview.bl.run', {
            headers: { 'Content-Type': 'image/png' },
        }),
        'abc.preview.bl.run',
        'preview-12.onedrop.io',
    );

    assert.equal(await out.text(), 'abc.preview.bl.run');
});

test('the gateway cookie is read, and kept from the app in the sandbox', () => {
    assert.equal(
        readCookie('a=1; onedrop_gateway=abc=; b=2', 'onedrop_gateway'),
        'abc=',
    );
    assert.equal(readCookie('a=1', 'onedrop_gateway'), null);
    assert.equal(
        withoutCookie('a=1; onedrop_gateway=abc; b=2', 'onedrop_gateway'),
        'a=1; b=2',
    );
    assert.equal(withoutCookie('onedrop_gateway=abc', 'onedrop_gateway'), '');
});

test("the visitor's location comes from Cloudflare, never from the browser", () => {
    const headers = new Headers({
        'X-OneDrop-Geo-City': 'Faked',
        'X-OneDrop-Geo-Region': 'Faked',
    });

    setLocation(headers, {
        country: 'CA',
        city: 'Montréal',
        latitude: '45.50884',
        longitude: '-73.58781',
    });

    assert.equal(headers.get('X-OneDrop-Geo-Country'), 'CA');
    assert.equal(headers.get('X-OneDrop-Geo-City'), 'Montr%C3%A9al');
    assert.equal(headers.get('X-OneDrop-Geo-Latitude'), '45.50884');
    assert.equal(headers.get('X-OneDrop-Geo-Longitude'), '-73.58781');
    assert.equal(headers.get('X-OneDrop-Geo-Region'), null);

    setLocation(headers, undefined);
    assert.equal(headers.get('X-OneDrop-Geo-Country'), null);
});

test("the app's own gateway pages can be shown in the workspace frame", () => {
    const out = withoutFrameBlock(
        new Response('Reopen', {
            status: 401,
            headers: { 'X-Frame-Options': 'DENY' },
        }),
    );

    assert.equal(out.headers.get('X-Frame-Options'), null);
    assert.equal(out.status, 401);
});

test('a public app is served without a cookie, and the answer is shared for a minute', async () => {
    const { response, sent, store } = await run(
        'https://time-tracker-4.onedrop.io/invoices',
        () =>
            new Response(null, {
                status: 200,
                headers: {
                    'X-OneDrop-Upstream': 'https://abc.preview.bl.run',
                    'X-OneDrop-Upstream-Header': 'X-Blaxel-Preview-Token',
                    'X-OneDrop-Upstream-Token': 'secret-token',
                },
            }),
    );

    assert.equal(response.status, 200);
    // Forwarded to the provider; its links in the answer point back at the app's own address.
    assert.equal(sent[1].url, 'https://abc.preview.bl.run/invoices');
    assert.equal(
        await response.text(),
        'from https://time-tracker-4.onedrop.io/invoices',
    );
    assert.equal(
        sent[0].headers.get('X-OneDrop-Gateway-Host'),
        'time-tracker-4.onedrop.io',
    );
    assert.equal(sent[1].headers.get('X-Blaxel-Preview-Token'), 'secret-token');
    assert.ok(
        store.has(
            'https://gateway-auth.internal/time-tracker-4.onedrop.io/public',
        ),
    );
});

test('the sandbox is told the address the browser used, never one the browser names', async () => {
    const { sent } = await run(
        'https://preview-25.onedrop.io/live/websocket',
        () =>
            new Response(null, {
                status: 200,
                headers: { 'X-OneDrop-Upstream': 'https://abc.runtime.dev' },
            }),
        {
            headers: {
                Origin: 'https://preview-25.onedrop.io',
                'X-OneDrop-Host': 'evil.example.com',
            },
        },
    );

    assert.equal(sent[1].url, 'https://abc.runtime.dev/live/websocket');
    assert.equal(
        sent[1].headers.get('X-OneDrop-Host'),
        'preview-25.onedrop.io',
    );
    assert.equal(
        sent[1].headers.get('Origin'),
        'https://preview-25.onedrop.io',
    );
});

test("a private app's sign-in redirect reaches the browser, and isn't cached", async () => {
    const { response, sent, store } = await run(
        'https://time-tracker-4.onedrop.io/',
        () =>
            new Response(null, {
                status: 302,
                headers: {
                    Location: 'https://onedrop.io/projects/4/open/app?path=%2F',
                },
            }),
    );

    assert.equal(response.status, 302);
    assert.equal(
        response.headers.get('Location'),
        'https://onedrop.io/projects/4/open/app?path=%2F',
    );
    assert.equal(sent.length, 1);
    assert.equal(store.size, 0);
});

test('a name that only looks like a published app goes on to its own origin', async () => {
    const { response, sent } = await run(
        'https://status-2.onedrop.io/',
        () => new Response('Not found', { status: 404 }),
    );

    assert.equal(await response.text(), 'from https://status-2.onedrop.io/');
    assert.equal(sent.length, 2);
});

test('an unknown preview is not found, not passed on', async () => {
    const { response } = await run(
        'https://preview-99.onedrop.io/',
        () => new Response('Not found', { status: 404 }),
    );

    assert.equal(response.status, 404);
});

test("a worktree task's address goes to the app, whatever its branch is called", async () => {
    const { response, sent } = await run(
        'https://wt-34-new-shadcn.onedrop.io/',
        () =>
            new Response(null, {
                status: 200,
                headers: { 'X-OneDrop-Upstream': 'https://abc.runtime.dev' },
            }),
    );

    assert.equal(response.status, 200);
    assert.equal(sent[1].url, 'https://abc.runtime.dev/');
    assert.match(
        sent[0].url,
        /^https:\/\/onedrop\.io\/sandbox-gateway\/authorize/,
    );
});

test('an unknown worktree address is not found, not passed on', async () => {
    const { response } = await run(
        'https://wt-99-gone.onedrop.io/',
        () => new Response('Not found', { status: 404 }),
    );

    assert.equal(response.status, 404);
});

test("the app's other names are never sent to the gateway", async () => {
    const { response, sent } = await run(
        'https://docs.onedrop.io/install',
        () => {
            throw new Error('asked the app');
        },
    );

    assert.equal(await response.text(), 'from https://docs.onedrop.io/install');
    assert.equal(sent.length, 1);
});

test('a custom domain is served like the app it belongs to, and the app hears which page was asked for', async () => {
    const { response, sent } = await run(
        'https://shop.example.com/cart?x=1',
        () =>
            new Response(null, {
                status: 200,
                headers: { 'X-OneDrop-Upstream': 'https://abc.runtime.dev' },
            }),
    );

    assert.equal(response.status, 200);
    assert.equal(
        sent[0].headers.get('X-OneDrop-Gateway-Host'),
        'shop.example.com',
    );
    assert.equal(sent[0].headers.get('X-Forwarded-Uri'), '/cart?x=1');
    assert.equal(sent[1].url, 'https://abc.runtime.dev/cart?x=1');
});

test('a custom domain that no app has gets a not-connected page, not the origin', async () => {
    const { response, sent } = await run(
        'https://unknown.example.com/',
        () => new Response('Not found', { status: 404 }),
    );

    assert.equal(response.status, 404);
    assert.match(await response.text(), /isn’t connected/);
    assert.equal(sent.length, 1);
});

test('a move to the primary domain is passed on to the browser', async () => {
    const { response } = await run(
        'https://time-tracker-4.onedrop.io/invoices',
        () =>
            new Response(null, {
                status: 302,
                headers: { Location: 'https://shop.example.com/invoices' },
            }),
    );

    assert.equal(response.status, 302);
    assert.equal(
        response.headers.get('Location'),
        'https://shop.example.com/invoices',
    );
});

test('the app itself passes straight through', async () => {
    const { response, sent } = await run('https://onedrop.io/dashboard', () => {
        throw new Error('not asked');
    });

    assert.equal(sent.length, 1);
    assert.equal(await response.text(), 'from https://onedrop.io/dashboard');
});

test("a preview whose computer is away says so in words, with the computer's name escaped", async () => {
    const response = waitingForComputer(encodeURIComponent('Ada’s <MacBook>'));

    assert.equal(response.status, 503);
    assert.equal(response.headers.get('Retry-After'), '10');
    assert.match(
        await response.text(),
        /runs on Ada’s &lt;MacBook&gt;\. It’s back as soon as the OneDrop app is open there\./,
    );
});

test("a tunnel's answer is never cached, so it can't let in someone without a cookie", async () => {
    const allowed = () =>
        new Response(null, {
            status: 200,
            headers: { 'X-OneDrop-Upstream': 'https://abc.preview.bl.run' },
        });

    const { store, sent } = await run(
        'https://preview-12.onedrop.io/__onedrop/tunnel?ticket=abc',
        allowed,
    );

    assert.equal(store.size, 0);
    assert.ok(
        sent.some((request) =>
            request.url.startsWith(
                'https://onedrop.io/sandbox-gateway/authorize',
            ),
        ),
    );

    // An ordinary request with a cookie is still cached.
    const page = await run('https://preview-12.onedrop.io/', allowed, {
        cookie: 'pass',
    });

    assert.equal(page.store.size, 1);
});

test('an answer is reused only as long as the app says the sandbox stays awake (SBX-007)', async () => {
    const answer = (seconds) => () =>
        new Response(null, {
            status: 200,
            headers: {
                'X-OneDrop-Upstream': 'https://abc.preview.bl.run',
                'X-OneDrop-Reuse-Seconds': seconds,
            },
        });

    const briefly = await run('https://preview-12.onedrop.io/', answer('10'), {
        cookie: 'pass',
    });

    assert.equal(
        [...briefly.store.values()][0].headers.get('Cache-Control'),
        'max-age=10',
    );

    // About to sleep: asked again next time, so a sleeping sandbox is never woken by a remembered answer.
    const sleeping = await run('https://preview-12.onedrop.io/', answer('0'), {
        cookie: 'pass',
    });

    assert.equal(sleeping.store.size, 0);
});

test("a sleeping sandbox's answer to the workspace's frame is kept a moment, not passed on to the sandbox (SBX-007)", async () => {
    const asleep = () =>
        new Response('<h1>The sandbox is asleep</h1>', {
            status: 503,
            headers: {
                'Content-Type': 'text/html',
                'X-OneDrop-Gateway': 'asleep',
                'X-OneDrop-Reuse-Seconds': '3',
                'Cache-Control': 'no-store',
            },
        });

    const { response, sent, store } = await run(
        'https://preview-12.onedrop.io/',
        asleep,
        { cookie: 'pass' },
    );

    assert.equal(response.status, 503);
    assert.match(await response.text(), /asleep/);
    assert.equal(response.headers.get('Cache-Control'), 'no-store');
    assert.equal(
        [...store.values()][0].headers.get('Cache-Control'),
        'max-age=3',
    );
    assert.ok(sent.every((request) => !request.url.includes('bl.run')));
});

test('previews, shells and published apps under the former domain move to the same name under the new one', () => {
    const moved = {
        ...env,
        GATEWAY_DOMAIN: 'onedrop.dev',
        FORMER_GATEWAY_DOMAIN: 'onedrop.io',
    };

    assert.equal(
        movedAddress(
            new URL('https://time-tracker-4.onedrop.io/invoices?page=2'),
            moved,
        ),
        'https://time-tracker-4.onedrop.dev/invoices?page=2',
    );
    assert.equal(
        movedAddress(
            new URL('https://preview-12.onedrop.io/__onedrop/enter?token=t'),
            moved,
        ),
        'https://preview-12.onedrop.dev/__onedrop/enter?token=t',
    );
    assert.equal(
        movedAddress(new URL('https://shell-12.onedrop.io/'), moved),
        'https://shell-12.onedrop.dev/',
    );
});

test("the former domain's own names, and the new domain's addresses, stay where they are", () => {
    const moved = {
        ...env,
        GATEWAY_DOMAIN: 'onedrop.dev',
        FORMER_GATEWAY_DOMAIN: 'onedrop.io',
    };

    for (const address of [
        'https://onedrop.io/dashboard',
        'https://www.onedrop.io/',
        'https://docs.onedrop.io/install',
        'https://relay.onedrop.io/__onedrop/devices/4/connect',
        'https://time-tracker-4.onedrop.dev/',
    ]) {
        assert.equal(movedAddress(new URL(address), moved), null, address);
    }

    assert.equal(
        movedAddress(new URL('https://time-tracker-4.onedrop.io/'), env),
        null,
    );
});

test('an address under the former domain is redirected before the app is asked', async () => {
    globalThis.fetch = async () => {
        throw new Error('fetched');
    };

    const response = await worker.fetch(
        new Request('https://preview-12.onedrop.io/contacts'),
        {
            ...env,
            GATEWAY_DOMAIN: 'onedrop.dev',
            FORMER_GATEWAY_DOMAIN: 'onedrop.io',
        },
        { waitUntil: () => {} },
    );

    assert.equal(response.status, 308);
    assert.equal(
        response.headers.get('Location'),
        'https://preview-12.onedrop.dev/contacts',
    );
});

test("the former domain's own names still pass straight through, not as custom domains", async () => {
    globalThis.fetch = async (input) => new Response(`from ${input.url}`);

    const response = await worker.fetch(
        new Request('https://docs.onedrop.io/install'),
        {
            ...env,
            GATEWAY_DOMAIN: 'onedrop.dev',
            FORMER_GATEWAY_DOMAIN: 'onedrop.io',
        },
        { waitUntil: () => {} },
    );

    assert.equal(await response.text(), 'from https://docs.onedrop.io/install');
});

const toProvider = () =>
    new Response(null, {
        status: 200,
        headers: { 'X-OneDrop-Upstream': 'https://abc.e2b.app' },
    });

test("a page opened before the app answers says it's starting and reloads, never the provider's error", async () => {
    for (const upstream of [
        () =>
            new Response('<h1>Bad gateway</h1>', {
                status: 502,
                headers: { 'Content-Type': 'text/html' },
            }),
        () => new Response('timeout', { status: 524 }),
        () => Promise.reject(new TypeError('connection refused')),
    ]) {
        const { response } = await run(
            'https://pr-12-shop-4.onedrop.io/',
            toProvider,
            {
                cookie: 'pass',
                headers: { Accept: 'text/html,*/*' },
                upstream,
            },
        );

        assert.equal(response.status, 503);
        assert.equal(response.headers.get('Cache-Control'), 'no-store');
        const body = await response.text();
        assert.match(body, /The app is starting/);
        assert.match(body, /http-equiv="refresh"/);
    }

    assert.equal(starting().headers.get('Retry-After'), '5');
});

test("scripts and the app's own 503 pass through as they are", async () => {
    const script = await run(
        'https://pr-12-shop-4.onedrop.io/app.js',
        toProvider,
        {
            cookie: 'pass',
            headers: { Accept: '*/*' },
            upstream: () => new Response('down', { status: 502 }),
        },
    );
    assert.equal(script.response.status, 502);

    const maintenance = await run(
        'https://pr-12-shop-4.onedrop.io/',
        toProvider,
        {
            cookie: 'pass',
            headers: { Accept: 'text/html' },
            upstream: () => new Response('Be right back', { status: 503 }),
        },
    );
    assert.equal(maintenance.response.status, 503);
    assert.equal(await maintenance.response.text(), 'Be right back');
});
