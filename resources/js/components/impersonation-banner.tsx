import { router, usePage } from '@inertiajs/react';
import { UserRoundCog } from 'lucide-react';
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

    if (!impersonator || !auth?.user) {
        return null;
    }

    return (
        <div
            role="status"
            className="pointer-events-auto fixed top-[calc(env(safe-area-inset-top)+0.5rem)] left-1/2 z-[100] flex max-w-[calc(100vw-2rem)] -translate-x-1/2 items-center gap-2 rounded-full bg-amber-500 py-1 pr-1 pl-3 text-xs whitespace-nowrap text-amber-950 shadow-lg sm:top-auto sm:bottom-4 sm:gap-3 sm:py-2 sm:pr-4 sm:pl-4 sm:text-sm"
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
                className="shrink-0 rounded-full bg-amber-950/10 px-2.5 py-1 font-medium sm:bg-transparent sm:p-0 sm:underline sm:underline-offset-4"
                data-test="stop-impersonating"
            >
                Stop<span className="hidden sm:inline"> impersonating</span>
            </button>
        </div>
    );
}
