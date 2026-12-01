import { router } from '@inertiajs/react';
import type { Page, SharedPageProps } from '@inertiajs/core';

let started = false;
let identifiedUserId: number | null = null;

/**
 * Record sessions with LogRocket (ADMIN-008) when the server gives an app ID. Only the hosted install sets
 * `LOGROCKET_APP_ID`; self-hosted installs and the published images send nothing and never load the library.
 * Typed text and request bodies stay out of recordings, since people type API keys and secrets into the app.
 */
export function recordSessions(): void {
    router.on('navigate', (event) => {
        void start(event.detail.page);
    });
}

async function start(page: Page<SharedPageProps>): Promise<void> {
    const config = page.props.logRocket;

    if (!config?.appId) {
        return;
    }

    // Through our own proxy (infra/cloudflare/session-proxy) when there is one, so ad blockers that block LogRocket's
    // domains don't stop recordings. The library reads the script's address from this global.
    if (config.proxyUrl) {
        (window as Window & { _lrAsyncScript?: string })._lrAsyncScript =
            `${config.proxyUrl}/r.js`;
    }

    const LogRocket = (await import('logrocket')).default;

    if (!started) {
        started = true;
        LogRocket.init(config.appId, {
            ...(config.proxyUrl && {
                serverURL: `${config.proxyUrl}/i`,
                statsURL: `${config.proxyUrl}/s`,
            }),
            dom: { inputSanitizer: true },
            network: {
                requestSanitizer: (request) => {
                    request.body = undefined;
                    delete request.headers['Authorization'];
                    delete request.headers['X-XSRF-TOKEN'];

                    return request;
                },
                responseSanitizer: (response) => {
                    response.body = undefined;

                    return response;
                },
            },
        });
    }

    const user = page.props.auth?.user;

    if (user && user.id !== identifiedUserId) {
        identifiedUserId = user.id;
        LogRocket.identify(String(user.id), {
            name: user.name,
            email: user.email,
        });
    }
}
