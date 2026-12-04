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
            className="pointer-events-auto fixed bottom-4 left-1/2 z-[100] flex -translate-x-1/2 items-center gap-3 rounded-full bg-amber-500 px-4 py-2 text-sm text-amber-950 shadow-lg"
            data-test="impersonation-banner"
        >
            <UserRoundCog className="size-4" />
            <span>
                You ({impersonator.name}) are signed in as{' '}
                <strong>{auth.user.name}</strong>.
            </span>
            <button
                type="button"
                onClick={stopImpersonating}
                className="font-medium underline underline-offset-4"
                data-test="stop-impersonating"
            >
                Stop impersonating
            </button>
        </div>
    );
}
