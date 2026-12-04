import { router } from '@inertiajs/react';
import type { Page, SharedPageProps } from '@inertiajs/core';

let started = false;
let reportedUserId: number | null | undefined;

/**
 * Report browser errors and traces to Sentry (ADMIN-009) when the server gives a DSN. Only the hosted install sets
 * `SENTRY_FRONTEND_DSN`; self-hosted installs and the published images send nothing and never load the library.
 * Session Replay stays off, since LogRocket (ADMIN-008) already records sessions.
 */
export function reportErrors(): void {
    router.on('navigate', (event) => {
        void start(event.detail.page);
    });
}

async function start(page: Page<SharedPageProps>): Promise<void> {
    const config = page.props.sentry;

    if (!config?.dsn) {
        return;
    }

    const Sentry = await import('@/lib/sentry');

    if (!started) {
        started = true;
        Sentry.init({
            dsn: config.dsn,
            environment: config.environment,
            release: config.release ?? undefined,
            integrations: [Sentry.browserTracingIntegration()],
            tracesSampleRate: config.tracesSampleRate,
            // Trace headers only on requests to this app, never to previews or other sites.
            tracePropagationTargets: [/^\//, window.location.origin],
        });
    }

    // Only the id: names and emails stay out of Sentry.
    const userId = page.props.auth?.user?.id ?? null;

    if (userId !== reportedUserId) {
        reportedUserId = userId;
        Sentry.setUser(userId === null ? null : { id: String(userId) });
    }
}
