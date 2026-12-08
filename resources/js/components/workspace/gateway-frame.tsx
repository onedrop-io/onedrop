import { useEffect, useState, type ComponentProps } from 'react';
import { jsonRequest } from '@/lib/json-request';
import { gateway } from '@/routes/desktop';

/** Where a preview or shell address signs in (Gateway::enterUrl()); only the desktop app's pages get these. */
const HAND_OFF_PATH = '/__onedrop/enter';

/**
 * Whether the address is a sandbox's own sign-in, good for a minute from when the page loaded.
 */
export function isHandOff(src: string): boolean {
    try {
        return new URL(src, window.location.origin).pathname === HAND_OFF_PATH;
    } catch {
        return false;
    }
}

/**
 * A sign-in's address without its token: the sandbox address and page it opens. The page gets a new token on every
 * reload (the workspace reloads itself while anything happens), and a frame that took each as a new page reloaded
 * again and again.
 */
export function handOffPage(src: string): string {
    const url = new URL(src, window.location.origin);
    url.searchParams.delete('token');

    return url.href;
}

/**
 * The app's own link to a preview or Shell (SandboxGatewayController::open), marked as the workspace's own frame, whose
 * traffic never wakes the sandbox (SBX-007). Any other address (the sandbox's own, without the gateway) is left as is.
 */
export function asWorkspaceFrame(src: string): string {
    try {
        const url = new URL(src, window.location.origin);

        if (url.origin !== window.location.origin) {
            return src;
        }

        url.searchParams.set('workspace', '1');

        return url.href;
    } catch {
        return src;
    }
}

/**
 * A preview, Shell or desktop frame. In the desktop app the page's address for it signs in for a minute only, and a
 * frame may open (a Shell tab) or reload (a preview) long after, so each time it's shown it loads a fresh one
 * instead (DESK-002). Anywhere else it's an ordinary iframe. `workspace` marks the workspace's own preview or Shell:
 * its requests don't count as someone using the sandbox, and never wake it (SBX-007).
 */
export function GatewayFrame({
    src,
    workspace = false,
    ...props
}: ComponentProps<'iframe'> & { workspace?: boolean }) {
    const handOff = typeof src === 'string' && isHandOff(src);
    // A hand-off loads a fresh one only for another address or page, not for the new token each reload brings.
    const page = handOff ? handOffPage(src) : null;
    const [fresh, setFresh] = useState<{ for: string; url: string } | null>(
        null,
    );

    useEffect(() => {
        if (!page) {
            return;
        }

        let cancelled = false;

        void jsonRequest<{ url: string }>(
            gateway.url({
                query: {
                    url: page,
                    frame: 1,
                    ...(workspace ? { workspace: 1 } : {}),
                },
            }),
        )
            // The page's own address may still be good; if not, it says how to get back.
            .catch(() => ({ url: src as string }))
            .then(({ url }) => {
                if (!cancelled) {
                    setFresh({ for: page, url });
                }
            });

        return () => {
            cancelled = true;
        };
        // Only another page loads a fresh sign-in; `src` is read for it then, its token changes with every reload.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [page, workspace]);

    if (page && fresh?.for !== page) {
        return null;
    }

    return (
        <iframe
            {...props}
            src={
                page
                    ? fresh?.url
                    : workspace && typeof src === 'string'
                      ? asWorkspaceFrame(src)
                      : src
            }
        />
    );
}
