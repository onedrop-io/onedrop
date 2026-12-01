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

    const LogRocket = (await import('logrocket')).default;

    if (!started) {
        started = true;
        LogRocket.init(config.appId, {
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
