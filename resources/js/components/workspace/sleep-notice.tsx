import { Moon, Sun } from 'lucide-react';
import { useEffect, useState } from 'react';
import SandboxKeepAwakeController from '@/actions/App/Http/Controllers/SandboxKeepAwakeController';
import { Button } from '@/components/ui/button';
import { jsonRequest } from '@/lib/json-request';

/**
 * Says the sandbox is about to sleep when nobody has touched the workspace for a while (it's still on screen, so
 * someone may be watching the preview or a Shell), and lets them keep it awake for an hour, never longer. While it's
 * kept awake, says until when, with a way to let it sleep again (SBX-018).
 */
export function SleepNotice({
    projectId,
    task,
    away,
    working,
    keptAwakeUntil,
}: {
    projectId: number;
    /** A task whose own copy of the app is shown. */
    task: number | null;
    /** Nobody is using the sandbox from this page now (useSandboxActivity). */
    away: boolean;
    /** An agent run keeps it awake by itself. */
    working: boolean;
    keptAwakeUntil: string | null;
}) {
    const [until, setUntil] = useState(keptAwakeUntil);
    const [seen, setSeen] = useState(keptAwakeUntil);
    const [busy, setBusy] = useState(false);

    if (seen !== keptAwakeUntil) {
        setSeen(keptAwakeUntil);
        setUntil(keptAwakeUntil);
    }

    // Over when the hour is: the usual rule again.
    useEffect(() => {
        if (!until) {
            return;
        }

        const timer = window.setTimeout(
            () => setUntil(null),
            Math.max(0, new Date(until).getTime() - Date.now()),
        );

        return () => window.clearTimeout(timer);
    }, [until]);

    const keep = (awake: boolean) => {
        setBusy(true);

        void jsonRequest<{ until: string | null }>(
            awake
                ? SandboxKeepAwakeController.store.url(projectId)
                : SandboxKeepAwakeController.destroy.url(projectId),
            task ? { task } : {},
            awake ? 'POST' : 'DELETE',
        )
            .then((answer) => setUntil(answer.until))
            .catch(() => {})
            .finally(() => setBusy(false));
    };

    if (until && new Date(until).getTime() > Date.now()) {
        return (
            <div
                className="absolute right-3 bottom-3 z-20 flex items-center gap-2 rounded-md border bg-background px-3 py-1.5 text-sm shadow"
                data-test="kept-awake"
            >
                <Sun className="size-4 shrink-0 text-muted-foreground" />
                <span>
                    Kept awake until{' '}
                    {new Date(until).toLocaleTimeString([], {
                        hour: 'numeric',
                        minute: '2-digit',
                    })}
                </span>
                <Button
                    variant="ghost"
                    size="sm"
                    disabled={busy}
                    onClick={() => keep(false)}
                    data-test="let-sleep"
                >
                    Let it sleep
                </Button>
            </div>
        );
    }

    if (!away || working || document.visibilityState !== 'visible') {
        return null;
    }

    return (
        <div
            className="absolute inset-x-3 bottom-3 z-20 flex items-center gap-2 rounded-md border bg-background px-3 py-2 text-sm shadow"
            role="status"
            data-test="sleep-notice"
        >
            <Moon className="size-4 shrink-0 text-muted-foreground" />
            <span className="flex-1">
                Nobody&apos;s touched this for a bit, so the sandbox is going to
                sleep. The preview and Shell stay as they are, and it wakes in
                about a second when you use it.
            </span>
            <Button
                variant="outline"
                size="sm"
                disabled={busy}
                onClick={() => keep(true)}
                data-test="keep-awake"
            >
                Keep awake for an hour
            </Button>
        </div>
    );
}
