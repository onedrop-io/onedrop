/**
 * Session recording proxy (ADMIN-008). Serves LogRocket's recorder script and takes its uploads on one of our own
 * names (edge.onedrop.io), so ad blockers that block LogRocket's domains don't stop recordings on the hosted install.
 * The app points LogRocket here when LOGROCKET_PROXY_URL is set.
 *
 *   /r.js  → the recorder script (cached at the edge for its own max-age)
 *   /i, /s → the recording and stats uploads, with the visitor's IP passed on for LogRocket's location data
 */

const SCRIPT_URL = 'https://cdn.logr-in.com/logger-1.min.js';
const INGEST_ORIGIN = 'https://r.logr-in.com';

/** Request headers that stay behind: our own site's cookies, and the ones Cloudflare sets or that name the route here. */
function isDropped(name) {
    return (
        name === 'cookie' ||
        name === 'host' ||
        name.startsWith('cf-') ||
        name.startsWith('x-forwarded-') ||
        name === 'x-real-ip'
    );
}

/**
 * The upstream request for a path, or null when the path isn't one this proxy serves.
 *
 * @param {Request} request
 * @returns {Request | null}
 */
export function upstreamRequest(request) {
    const url = new URL(request.url);

    if (url.pathname === '/r.js') {
        if (request.method !== 'GET' && request.method !== 'HEAD') {
            return null;
        }

        return new Request(SCRIPT_URL, { method: request.method });
    }

    if (url.pathname !== '/i' && url.pathname !== '/s') {
        return null;
    }

    const headers = new Headers();

    for (const [name, value] of request.headers) {
        if (!isDropped(name)) {
            headers.set(name, value);
        }
    }

    const ip = request.headers.get('cf-connecting-ip');

    if (ip) {
        headers.set('x-forwarded-for', ip);
    }

    const hasBody = request.method !== 'GET' && request.method !== 'HEAD';

    return new Request(INGEST_ORIGIN + url.pathname + url.search, {
        method: request.method,
        headers,
        body: hasBody ? request.body : undefined,
        duplex: 'half',
    });
}

export default {
    /**
     * @param {Request} request
     * @returns {Promise<Response>}
     */
    async fetch(request) {
        const upstream = upstreamRequest(request);

        if (!upstream) {
            return new Response('Not found', { status: 404 });
        }

        if (upstream.url === SCRIPT_URL) {
            return fetch(upstream, { cf: { cacheEverything: true } });
        }

        return fetch(upstream);
    },
};
