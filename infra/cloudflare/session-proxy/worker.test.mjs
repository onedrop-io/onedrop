// Run with: node --test infra/cloudflare/session-proxy/worker.test.mjs
import assert from 'node:assert/strict';
import test from 'node:test';
import worker, { upstreamRequest } from './worker.js';

test("the recorder script comes from LogRocket's CDN", () => {
    const upstream = upstreamRequest(
        new Request('https://edge.onedrop.io/r.js'),
    );

    assert.equal(upstream.url, 'https://cdn.logr-in.com/logger-1.min.js');
    assert.equal(upstream.method, 'GET');
});

test("uploads go to LogRocket with their query, body, headers and the visitor's IP, but no cookies", async () => {
    const upstream = upstreamRequest(
        new Request('https://edge.onedrop.io/i?a=nnm%2Fonedropio&r=1', {
            method: 'POST',
            headers: {
                'content-type': 'application/octet-stream',
                'content-encoding': 'gzip',
                origin: 'https://onedrop.io',
                cookie: 'onedrop_session=secret',
                'x-logrocket-relay-version': '2',
                'cf-connecting-ip': '203.0.113.7',
                'x-forwarded-for': '10.0.0.1',
            },
            body: 'recording',
        }),
    );

    assert.equal(upstream.url, 'https://r.logr-in.com/i?a=nnm%2Fonedropio&r=1');
    assert.equal(upstream.method, 'POST');
    assert.equal(
        upstream.headers.get('content-type'),
        'application/octet-stream',
    );
    assert.equal(upstream.headers.get('content-encoding'), 'gzip');
    assert.equal(upstream.headers.get('origin'), 'https://onedrop.io');
    assert.equal(upstream.headers.get('x-forwarded-for'), '203.0.113.7');
    assert.equal(upstream.headers.get('x-logrocket-relay-version'), '2');
    assert.equal(upstream.headers.get('cookie'), null);
    assert.equal(upstream.headers.get('cf-connecting-ip'), null);
    assert.equal(await upstream.text(), 'recording');
});

test('stats uploads and CORS preflights reach LogRocket too', () => {
    const stats = upstreamRequest(
        new Request('https://edge.onedrop.io/s', {
            method: 'POST',
            body: '{}',
        }),
    );
    const preflight = upstreamRequest(
        new Request('https://edge.onedrop.io/i', {
            method: 'OPTIONS',
            headers: {
                'access-control-request-method': 'POST',
                'access-control-request-headers': 'content-type',
            },
        }),
    );

    assert.equal(stats.url, 'https://r.logr-in.com/s');
    assert.equal(preflight.method, 'OPTIONS');
    assert.equal(
        preflight.headers.get('access-control-request-method'),
        'POST',
    );
    assert.equal(
        preflight.headers.get('access-control-request-headers'),
        'content-type',
    );
});

test('every other path is not found, so the proxy reaches nothing else', async () => {
    assert.equal(
        upstreamRequest(new Request('https://edge.onedrop.io/')),
        null,
    );
    assert.equal(
        upstreamRequest(new Request('https://edge.onedrop.io/logger.min.js')),
        null,
    );
    assert.equal(
        upstreamRequest(
            new Request('https://edge.onedrop.io/r.js', {
                method: 'POST',
                body: 'x',
            }),
        ),
        null,
    );

    const response = await worker.fetch(
        new Request('https://edge.onedrop.io/api/anything'),
    );

    assert.equal(response.status, 404);
});
