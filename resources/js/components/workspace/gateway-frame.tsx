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
    const [fresh, setFresh] = useState<{ for: string; url: string } | null>(
        null,
    );

    useEffect(() => {
        if (!handOff) {
            return;
        }

        let cancelled = false;

        void jsonRequest<{ url: string }>(
            gateway.url({
                query: {
                    url: src,
                    frame: 1,
                    ...(workspace ? { workspace: 1 } : {}),
                },
            }),
        )
            // The page's own address may still be good; if not, it says how to get back.
            .catch(() => ({ url: src }))
            .then(({ url }) => {
                if (!cancelled) {
                    setFresh({ for: src, url });
                }
            });

        return () => {
            cancelled = true;
        };
    }, [handOff, src, workspace]);

    if (handOff && fresh?.for !== src) {
        return null;
    }

    return (
        <iframe
            {...props}
            src={
                handOff
                    ? fresh?.url
                    : workspace && typeof src === 'string'
                      ? asWorkspaceFrame(src)
                      : src
            }
        />
    );
}
