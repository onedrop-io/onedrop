import { useEffect, useRef, useState } from 'react';
import SandboxActivityController from '@/actions/App/Http/Controllers/SandboxActivityController';
import { jsonRequest } from '@/lib/json-request';

// Well within the two minutes a person's use keeps the sandbox awake (Sandbox::USE_SECONDS).
const EVERY_MS = 20_000;

// Clicking, typing or scrolling pings at most this often.
const ACTIVITY_MS = 5_000;

// A visible page nobody has touched for this long (a window left open, focused or not) stops keeping the sandbox
// awake. Waking takes about a second, so only real input (or an agent run, held awake by the server) counts.
const UNUSED_MS = 60_000;

// Once the page is hidden or left untouched: well before the sandbox sleeps (two minutes after the last ping), so the
// preview and Shell frames are gone before their reconnecting could count as someone visiting (SBX-014).
const AWAY_MS = 50_000;

// Using the page. Input inside the preview or Shell frame never reaches it: those frames post `activity` instead.
const ACTIVITY_EVENTS = ['pointerdown', 'keydown', 'wheel'] as const;

/**
 * While the workspace is visible and used, tell the app its sandbox is in use, so it stays awake, and wake it straight
 * away when the tab comes back or the page is used (SBX-007). Only real input counts: a visible page left untouched
 * for a minute stops pinging, even when focused, and a focused preview or Shell frame counts only while it reports
 * input. The sandbox then sleeps two minutes after the last ping, unless an agent run or the platform's work holds it
 * (SBX-014). `task` is a task whose own copy of the app is shown.
 *
 * Returns whether the page has been away long enough for the sandbox to pause: frames connected to it (the preview,
 * the Shell) should be unloaded until it's back, or reconnecting would wake it straight away.
 *
 * @param onReturn Called when the tab comes back, or when using the page or the open workspace's own ping woke the
 * sandbox; `woke` says it had been asleep (its preview is stale).
 */
export function useSandboxActivity(
    projectId: number,
    task: number | null,
    onReturn: (woke: boolean) => void,
): boolean {
    const latest = useRef(onReturn);
    const [away, setAway] = useState(false);

    useEffect(() => {
        latest.current = onReturn;
    });

    useEffect(() => {
        let lastPing = 0;
        let lastUsed = Date.now();
        let gone = false;
        let awayTimer: number | undefined;

        const inUse = () => Date.now() - lastUsed < UNUSED_MS;

        const ping = async (): Promise<boolean> => {
            lastPing = Date.now();
            gone = false;
            window.clearTimeout(awayTimer);
            setAway(false);

            const { woke } = await jsonRequest<{ woke: boolean }>(
                SandboxActivityController.store.url(projectId),
                task ? { task } : {},
            );

            return woke;
        };

        // Nobody's using it from here any more (once, until the next ping): the pings stop, and the frames go soon.
        const leave = () => {
            if (gone) {
                return;
            }

            gone = true;
            awayTimer = window.setTimeout(() => setAway(true), AWAY_MS);
        };

        // A sandbox can fall asleep with the tab still visible (the computer slept): the ping that wakes it reloads the
        // preview too.
        const onTimer = () => {
            if (document.visibilityState !== 'visible') {
                return;
            }

            if (!inUse()) {
                leave();

                return;
            }

            ping()
                .then((woke) => {
                    if (woke) {
                        latest.current(true);
                    }
                })
                .catch(() => {});
        };

        const onVisible = () => {
            if (document.visibilityState === 'hidden') {
                leave();
            }

            if (document.visibilityState === 'visible') {
                lastUsed = Date.now();
                ping()
                    .then((woke) => latest.current(woke))
                    .catch(() => latest.current(false));
            }
        };

        const onActivity = () => {
            lastUsed = Date.now();

            if (Date.now() - lastPing < ACTIVITY_MS) {
                return;
            }

            ping()
                .then((woke) => {
                    if (woke) {
                        latest.current(true);
                    }
                })
                .catch(() => {});
        };

        // Moving the mouse over the page counts as use, without a ping of its own.
        const onMove = () => {
            lastUsed = Date.now();

            // Back at a page left untouched: bring its frames back now, not at the next ping.
            if (gone && document.visibilityState === 'visible') {
                onActivity();
            }
        };

        const onBlur = () => {
            // The window blurs a moment before the frame becomes the active element.
            window.setTimeout(() => {
                if (document.activeElement instanceof HTMLIFrameElement) {
                    onActivity();
                }
            });
        };

        // The preview and Shell report input inside them, since it never reaches the page: keys, clicks and
        // scrolling like the page's own, the mouse moving (`move`) like moving it over the page.
        const onMessage = (event: MessageEvent) => {
            const data = event.data as {
                onedrop?: string;
                move?: boolean;
            } | null;

            if (event.source === window || data?.onedrop !== 'activity') {
                return;
            }

            if (data.move) {
                onMove();
            } else {
                onActivity();
            }
        };

        const timer = window.setInterval(onTimer, EVERY_MS);
        document.addEventListener('visibilitychange', onVisible);
        ACTIVITY_EVENTS.forEach((event) =>
            document.addEventListener(event, onActivity, { passive: true }),
        );
        document.addEventListener('pointermove', onMove, { passive: true });
        window.addEventListener('focus', onActivity);
        window.addEventListener('blur', onBlur);
        window.addEventListener('pagehide', leave);
        window.addEventListener('message', onMessage);

        return () => {
            window.clearInterval(timer);
            document.removeEventListener('visibilitychange', onVisible);
            ACTIVITY_EVENTS.forEach((event) =>
                document.removeEventListener(event, onActivity),
            );
            document.removeEventListener('pointermove', onMove);
            window.removeEventListener('focus', onActivity);
            window.removeEventListener('blur', onBlur);
            window.removeEventListener('pagehide', leave);
            window.removeEventListener('message', onMessage);
            leave();
            window.clearTimeout(awayTimer);
        };
    }, [projectId, task]);

    return away;
}
