// OneDrop preview gateway: previews and shells at preview-<id>.<domain> / shell-<id>.<domain>, and projects
// published to the domain at <name>-<project id>.<domain> (PUB-002), in front of whichever provider runs the
// sandbox (Blaxel, Runtime). It does what Caddy does on a server (GW-001):
//
//   /__onedrop/enter  → the app trades its short-lived hand-off token for this address's own cookie.
//   anything else → the app checks that cookie (who may see the project), answers with the provider's address
//                   and private preview token, and the Worker forwards the request there with the token in a
//                   header, so the browser only ever deals with onedrop.io addresses and cookies. A public app
//                   needs no cookie; a private one answers with a redirect to sign in, passed on to the browser.
//
// Custom domains (DOM-001) reach it too, as Cloudflare for SaaS custom hostnames on the zone's catch-all route: the
// app says whether one belongs to a project published to the domain, and it's served the same way.
//
// Only this Worker can ask the app where a sandbox lives: it proves itself with GATEWAY_SECRET.
//
// relay.<domain> is the device relay (DESK-010, device-relay.js): a Durable Object per computer that the desktop app
// keeps a WebSocket open to. The app reaches sandboxes on that computer through it, and so do their previews and
// shells: the app's answer names `device:<id>/<container>:<port>` instead of a provider's address.
//
// FORMER_GATEWAY_DOMAIN, when set, is a domain the addresses used to be under (onedrop.io, before onedrop.dev): its
// previews, shells and published apps move permanently to the same name under GATEWAY_DOMAIN, so shared links work.

import { DeviceRelay } from './device-relay.js';

export { DeviceRelay };

/**
 * Previews and shells (preview-<id>, shell-<id>) and worktree tasks' addresses (wt-<task id>-<branch>, WT-002), which
 * are always the app's to answer: an unknown one is not found, never passed on to an origin.
 */
const GATEWAY_HOST = /^(?:(?:preview|shell)-\d+|wt-\d+(?:-[a-z0-9-]*)?)\./;

/** A project published to the domain. Names like this that the app doesn't know go on to their own origin. */
const APP_HOST = /^[a-z0-9-]+-\d+\./;

/** A sandbox on someone's computer, reached through the device relay: device:<id>/<container>:<port>. */
const DEVICE_UPSTREAM = /^device:(\d+)\/([A-Za-z0-9_.-]+):(\d+)$/;
const DEVICE_PATH = /^\/__onedrop\/devices\/(\d+)\//;
const COOKIE = 'onedrop_gateway';

/**
 * The longest an authorization answer is reused for the same cookie on the same address. The app may ask for less
 * (X-OneDrop-Reuse-Seconds): only while the sandbox is sure to stay awake, since a request forwarded to a sleeping
 * sandbox wakes it, and often enough that a visit keeps counting as use (SBX-007).
 */
const AUTH_CACHE_SECONDS = 60;

/** Text answers whose links to the provider's address are pointed at the gateway address. */
const REWRITABLE =
    /^(text\/(html|css|javascript|plain|xml)|application\/(javascript|json|xml|xhtml\+xml|manifest\+json)|image\/svg\+xml)/i;
const MAX_REWRITE_BYTES = 20_000_000;

/**
 * Answers that mean nothing in the sandbox is answering yet (its app or proxy still starting, or a paused sandbox
 * waking): the provider's bad gateway and timeout, and Cloudflare's own origin errors in front of it. Not 503, which
 * an app may send itself (Laravel's maintenance page).
 */
const NOT_READY = new Set([502, 504, 520, 521, 522, 523, 524, 525, 526, 530]);

export default {
    async fetch(request, env, ctx) {
        const url = new URL(request.url);
        const moved = movedAddress(url, env);

        if (moved) {
            return Response.redirect(moved, 308);
        }

        if (url.hostname === `relay.${env.GATEWAY_DOMAIN}`) {
            return toRelay(request, env, url);
        }

        const preview = GATEWAY_HOST.test(url.hostname);
        const ours = [env.GATEWAY_DOMAIN, env.FORMER_GATEWAY_DOMAIN].some(
            (domain) =>
                domain &&
                (url.hostname === domain ||
                    url.hostname.endsWith(`.${domain}`)),
        );

        // The app itself, and other names under the wildcard, go on to their own origin.
        if (ours && !(preview || APP_HOST.test(url.hostname))) {
            return fetch(request);
        }

        if (url.pathname === '/__onedrop/enter') {
            return withoutFrameBlock(
                await askApp(
                    env,
                    '/__onedrop/enter' + url.search,
                    url.hostname,
                ),
            );
        }

        const auth = await authorize(request, env, ctx, url);

        // Looked like a published app, but isn't one: some other name under the wildcard, or a custom domain that
        // isn't (or is no longer) connected.
        if (!preview && auth.status === 404) {
            return ours ? fetch(request) : notConnected();
        }

        if (auth.status !== 200) {
            return withoutFrameBlock(auth);
        }

        return forward(request, url, env, {
            upstream: auth.headers.get('X-OneDrop-Upstream'),
            header: auth.headers.get('X-OneDrop-Upstream-Header'),
            token: auth.headers.get('X-OneDrop-Upstream-Token'),
            computer: auth.headers.get('X-OneDrop-Upstream-Computer'),
        });
    },
};

/**
 * The same preview, shell or published app under GATEWAY_DOMAIN, for an address under FORMER_GATEWAY_DOMAIN.
 */
export function movedAddress(url, env) {
    const suffix = `.${env.FORMER_GATEWAY_DOMAIN}`;

    if (!env.FORMER_GATEWAY_DOMAIN || !url.hostname.endsWith(suffix)) {
        return null;
    }

    const name = url.hostname.slice(0, -suffix.length);

    if (!GATEWAY_HOST.test(`${name}.`) && !APP_HOST.test(`${name}.`)) {
        return null;
    }

    return `https://${name}.${env.GATEWAY_DOMAIN}${url.pathname}${url.search}`;
}

/**
 * Ask the app about a gateway address, as the Worker (with the shared secret and the address it serves).
 */
function askApp(env, path, host, cookie = '', uri = '') {
    return fetch(new URL(path, env.APP_URL), {
        headers: {
            'X-OneDrop-Gateway-Secret': env.GATEWAY_SECRET,
            'X-OneDrop-Gateway-Host': host,
            Accept: 'text/html',
            // The page asked for, so a sign-in or a move to the primary domain comes back to it.
            ...(uri ? { 'X-Forwarded-Uri': uri } : {}),
            ...(cookie ? { Cookie: `${COOKIE}=${cookie}` } : {}),
        },
        redirect: 'manual',
    });
}

/**
 * A custom domain pointed here that no published app has.
 */
export function notConnected() {
    return new Response(
        '<!doctype html><title>Not connected</title><p>This domain isn’t connected to a published app.</p>',
        {
            status: 404,
            headers: {
                'Content-Type': 'text/html; charset=utf-8',
                'Cache-Control': 'no-store',
            },
        },
    );
}

/**
 * A preview whose project runs on someone's computer while the OneDrop app isn't open there (DESK-010).
 */
export function waitingForComputer(computer) {
    const name = (computer ? decodeURIComponent(computer) : 'its computer')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;');

    return new Response(
        `<!doctype html><meta name="viewport" content="width=device-width"><title>Waiting for ${name}</title>` +
            '<body style="font:16px/1.5 system-ui,sans-serif;display:grid;place-items:center;min-height:90vh;margin:0;color:#555">' +
            `<p style="max-width:28rem;text-align:center">This project runs on ${name}. It’s back as soon as the OneDrop app is open there.</p>`,
        {
            status: 503,
            headers: {
                'Content-Type': 'text/html; charset=utf-8',
                'Cache-Control': 'no-store',
                'Retry-After': '10',
            },
        },
    );
}

/**
 * A page asked for while the app in the sandbox isn't answering yet: it says so and reloads itself until it does.
 */
export function starting() {
    return new Response(
        '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width"><meta http-equiv="refresh" content="5">' +
            '<title>Starting…</title>' +
            '<style>:root{color-scheme:light dark}body{font:16px/1.5 system-ui,sans-serif;display:grid;place-items:center;min-height:90vh;margin:0;background:Canvas;color:CanvasText}' +
            'main{max-width:28rem;padding:2rem;text-align:center}p{opacity:.7;margin:0}' +
            '.spin{width:1.5rem;height:1.5rem;margin:0 auto 1rem;border:2px solid color-mix(in srgb,CanvasText 20%,transparent);border-top-color:CanvasText;border-radius:50%;animation:s 1s linear infinite}' +
            '@keyframes s{to{transform:rotate(360deg)}}</style>' +
            '<main><div class="spin"></div><p>The app is starting. This page reloads by itself when it’s ready.</p></main>',
        {
            status: 503,
            headers: {
                'Content-Type': 'text/html; charset=utf-8',
                'Cache-Control': 'no-store',
                'Retry-After': '5',
            },
        },
    );
}

/**
 * The app's answer for this browser on this address, reused a few seconds so assets don't each cost a request.
 * Without a cookie only a public app is let through, so that answer is shared by everyone on the address.
 */
async function authorize(request, env, ctx, url) {
    const host = url.hostname;
    const cookie = readCookie(request.headers.get('Cookie'), COOKIE);
    // The desktop app's tunnel (DESK-007..009) is let in by a ticket in its address, not a cookie: its answer is for
    // that one request, and must never stand for everyone without a cookie.
    const tunnel = url.pathname === '/__onedrop/tunnel';
    const key = new Request(
        `https://gateway-auth.internal/${host}/${cookie ? await sha256(cookie) : 'public'}`,
    );
    const cached = tunnel ? null : await caches.default.match(key);

    if (cached) {
        return cached;
    }

    const answer = await askApp(
        env,
        '/sandbox-gateway/authorize',
        host,
        cookie ?? '',
        url.pathname + url.search,
    );

    const asked = Number.parseInt(
        answer.headers.get('X-OneDrop-Reuse-Seconds') ?? '',
        10,
    );
    const reuse = Number.isNaN(asked)
        ? AUTH_CACHE_SECONDS
        : Math.min(asked, AUTH_CACHE_SECONDS);

    // A sleeping sandbox's answer to the workspace's own frame (its dev server retrying its connection about every
    // second) is kept for a moment too, so those retries don't each reach the app.
    const asleep = answer.headers.get('X-OneDrop-Gateway') === 'asleep';

    if ((answer.status === 200 || asleep) && !tunnel && reuse > 0) {
        const body = asleep ? await answer.text() : null;
        const keep = new Response(body, {
            status: answer.status,
            headers: answer.headers,
        });
        keep.headers.set('Cache-Control', `max-age=${reuse}`);
        ctx.waitUntil(caches.default.put(key, keep.clone()));

        if (asleep) {
            return keep;
        }
    }

    return answer;
}

/**
 * relay.<domain>: each computer's requests go to its own Durable Object, which checks the ticket or the secret.
 */
function toRelay(request, env, url) {
    const device = DEVICE_PATH.exec(url.pathname)?.[1];

    if (!device) {
        return new Response('Not found', { status: 404 });
    }

    return relayFor(env, device).fetch(request);
}

function relayFor(env, device) {
    return env.DEVICE_RELAY.get(env.DEVICE_RELAY.idFromName(String(device)));
}

/**
 * Send the request on to the provider with its token, and point its answer back at the gateway address. A sandbox
 * on someone's computer is reached through its device relay instead.
 */
async function forward(
    request,
    url,
    env,
    { upstream, header, token, computer },
) {
    const headers = new Headers(request.headers);

    // Our cookie is for us; the app in the sandbox never sees it.
    const cookies = withoutCookie(headers.get('Cookie'), COOKIE);
    cookies ? headers.set('Cookie', cookies) : headers.delete('Cookie');

    if (header && token) {
        headers.set(header, token);
    }

    setLocation(headers, request.cf);

    // The provider's proxy sees its own address as Host; this is the one the browser used, so the sandbox can
    // tell the page's own Origin from another site's (Phoenix LiveView and Vite refuse sockets otherwise).
    headers.set('X-OneDrop-Host', url.host);

    const init = { method: request.method, headers, redirect: 'manual' };

    if (!['GET', 'HEAD'].includes(request.method)) {
        init.body = request.body;
    }

    const device = DEVICE_UPSTREAM.exec(upstream ?? '');

    // The computer gets the browser's request as it is (HTTP or WebSocket): its links are already to this address.
    if (device) {
        const [, id, container, port] = device;
        headers.set('X-OneDrop-Gateway-Secret', env.GATEWAY_SECRET);

        const response = await relayFor(env, id).fetch(
            `https://relay.${env.GATEWAY_DOMAIN}/__onedrop/devices/${id}/port/${container}/${port}${url.pathname}${url.search}`,
            init,
        );

        // The computer isn't connected: say so in words, for a person looking at the preview.
        return response.status === 503 &&
            request.headers.get('Accept')?.includes('text/html')
            ? waitingForComputer(computer)
            : response;
    }

    const target = new URL(url.pathname + url.search, upstream);

    // WebSockets (the Shell tab, hot reload) pass straight through.
    if (request.headers.get('Upgrade')?.toLowerCase() === 'websocket') {
        return fetch(target, init);
    }

    const response = await fetch(target, init).catch(() => null);

    // A person opening the page while the app isn't answering yet sees it starting, never the provider's error page.
    if (
        (response === null || NOT_READY.has(response.status)) &&
        request.method === 'GET' &&
        request.headers.get('Accept')?.includes('text/html')
    ) {
        return starting();
    }

    if (response === null) {
        return new Response('The app is starting', { status: 502 });
    }

    return pointAtGateway(response, new URL(upstream).host, url.host);
}

/**
 * Where the visitor is, from Cloudflare's own lookup, for the app's Growth analytics (the sandbox's proxy logs
 * it). Whatever the browser sent under these names is dropped, so visitors can't place themselves.
 */
export function setLocation(headers, cf) {
    const values = {
        country: cf?.country,
        region: cf?.region,
        city: cf?.city,
        latitude: cf?.latitude,
        longitude: cf?.longitude,
    };

    for (const [name, value] of Object.entries(values)) {
        headers.delete(`X-OneDrop-Geo-${name}`);

        if (value !== undefined && value !== null && value !== '') {
            // Header values are ASCII: names like Montréal are sent URL-encoded.
            headers.set(
                `X-OneDrop-Geo-${name}`,
                encodeURIComponent(String(value)),
            );
        }
    }
}

/**
 * Links and redirects to the provider's address become links to the gateway address.
 */
export async function pointAtGateway(response, upstreamHost, publicHost) {
    const headers = new Headers(response.headers);
    const location = headers.get('Location');
    // The gateway address is only https: an http link to it (a redirect after signing in) is refused in the
    // workspace's https frame.
    const toGateway = (text) =>
        text
            .split(`http://${upstreamHost}`)
            .join(`https://${publicHost}`)
            .split(`http:\\/\\/${upstreamHost}`)
            .join(`https:\\/\\/${publicHost}`)
            .split(upstreamHost)
            .join(publicHost);

    if (location) {
        headers.set('Location', toGateway(location));
    }

    const type = headers.get('Content-Type') ?? '';
    const size = Number(headers.get('Content-Length') ?? 0);

    if (
        !REWRITABLE.test(type) ||
        size > MAX_REWRITE_BYTES ||
        response.body === null
    ) {
        return new Response(response.body, {
            status: response.status,
            statusText: response.statusText,
            headers,
        });
    }

    // Read decoded, so sent on uncompressed with its new length.
    const text = await response.text();
    headers.delete('Content-Encoding');
    headers.delete('Content-Length');

    return new Response(toGateway(text), {
        status: response.status,
        statusText: response.statusText,
        headers,
    });
}

/**
 * The app's own pages here (the hand-off, "Reopen") are shown inside the workspace's frame.
 */
export function withoutFrameBlock(response) {
    const headers = new Headers(response.headers);
    headers.delete('X-Frame-Options');
    headers.set('Cache-Control', 'no-store');

    return new Response(response.body, {
        status: response.status,
        statusText: response.statusText,
        headers,
    });
}

export function readCookie(header, name) {
    for (const part of (header ?? '').split(';')) {
        const [key, ...value] = part.trim().split('=');

        if (key === name) {
            return value.join('=');
        }
    }

    return null;
}

export function withoutCookie(header, name) {
    return (header ?? '')
        .split(';')
        .map((part) => part.trim())
        .filter((part) => part !== '' && part.split('=')[0] !== name)
        .join('; ');
}

async function sha256(value) {
    const digest = await crypto.subtle.digest(
        'SHA-256',
        new TextEncoder().encode(value),
    );

    return [...new Uint8Array(digest)]
        .map((byte) => byte.toString(16).padStart(2, '0'))
        .join('');
}
