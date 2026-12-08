import { router, usePage } from '@inertiajs/react';
import { UserRoundCog } from 'lucide-react';
import { useEffect } from 'react';
import ImpersonationController from '@/actions/App/Http/Controllers/ImpersonationController';

/**
 * Stop impersonating. The page behind the banner keeps reloading itself (polls, live updates); once the session is
 * the admin's again, those reloads aren't allowed (the project isn't theirs) and would show a 403. So drop them, ignore
 * any that fail on the way out, and let the server send the browser to a fresh page load.
 */
function stopImpersonating() {
    router.cancelAll();
    router.on('httpException', () => false);
    router.delete(ImpersonationController.destroy().url);
}

/** Shown on every page while an admin is signed in as someone else (USR-003). */
export default function ImpersonationBanner() {
    const { auth, impersonator } = usePage().props;
    const isImpersonating = Boolean(impersonator && auth?.user);

    // On a phone the banner is a bar across the top; this class makes room for it (app.css).
    useEffect(() => {
        document.documentElement.classList.toggle(
            'impersonating',
            isImpersonating,
        );

        return () => document.documentElement.classList.remove('impersonating');
    }, [isImpersonating]);

    if (!impersonator || !auth?.user) {
        return null;
    }

    return (
        <div
            role="status"
            className="pointer-events-auto fixed inset-x-0 top-0 z-40 flex h-(--impersonation-bar) items-center justify-center gap-2 bg-amber-500 px-3 text-xs whitespace-nowrap text-amber-950 sm:inset-x-auto sm:top-auto sm:bottom-4 sm:left-1/2 sm:z-[100] sm:h-auto sm:-translate-x-1/2 sm:gap-3 sm:rounded-full sm:px-4 sm:py-2 sm:text-sm sm:shadow-lg"
            data-test="impersonation-banner"
        >
            <UserRoundCog className="size-4 shrink-0" />
            <span className="min-w-0 truncate">
                <span className="hidden sm:inline">
                    You ({impersonator.name}) are signed in
                </span>
                <span className="sm:hidden">Signed in</span> as{' '}
                <strong>{auth.user.name}</strong>
                <span className="hidden sm:inline">.</span>
            </span>
            <button
                type="button"
                onClick={stopImpersonating}
                className="shrink-0 rounded-full bg-amber-950/10 px-2.5 py-0.5 font-medium sm:bg-transparent sm:p-0 sm:underline sm:underline-offset-4"
                data-test="stop-impersonating"
            >
                Stop<span className="hidden sm:inline"> impersonating</span>
            </button>
        </div>
    );
}
