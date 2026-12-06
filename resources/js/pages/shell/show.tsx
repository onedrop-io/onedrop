import { Head, Link, router, setLayoutProps, usePoll } from '@inertiajs/react';
import { FolderCog, HardDrive, MoreHorizontal, Trash2 } from 'lucide-react';
import { useCallback, useEffect, useRef, useState } from 'react';
import HeaderActions from '@/components/header-actions';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Spinner } from '@/components/ui/spinner';
import { GatewayFrame } from '@/components/workspace/gateway-frame';
import { SleepNotice } from '@/components/workspace/sleep-notice';
import { useAppearance } from '@/hooks/use-appearance';
import { useOrganization } from '@/hooks/use-organization';
import { useSandboxActivity } from '@/hooks/use-sandbox-activity';
import { useLiveReload, useProjectChannel } from '@/lib/realtime';
import { shellUrlWith } from '@/lib/shell-url';
import { terminalTheme } from '@/lib/themes';
import { index as drive } from '@/routes/drive';
import { index as homeFolder } from '@/routes/home-folder';
import { destroy, retry, show } from '@/routes/shells';

type ShellSandbox = {
    status: 'creating' | 'running' | 'paused' | 'failed';
    error: string | null;
    updating: boolean;
    kept_awake_until: string | null;
    shell_url: string | null;
    shell_via_gateway: boolean;
};

/** The tmux session the page's terminal runs in, so a reload or a wake gets the same one back (LAYOUT-005). */
const SESSION = 'home';

/**
 * The user's own Shell (DRIVE-006): a terminal in their home folder, which follows them into every project, task and
 * their computer (DRIVE-005). Only they can open it; it sleeps when unused like any sandbox (SBX-007).
 */
export default function ShellShow({
    project,
    sandbox,
}: {
    project: { id: number };
    sandbox: ShellSandbox | null;
}) {
    const organization = useOrganization();

    setLayoutProps({
        breadcrumbs: [{ title: 'Shell', href: show(organization.slug) }],
    });

    const reloadLive = useLiveReload(['sandbox']);
    // Bumped when using the page woke the sandbox: the terminal reconnects to its session.
    const [wakes, setWakes] = useState(0);
    const away = useSandboxActivity(project.id, null, (woke) => {
        reloadLive();

        if (woke) {
            setWakes((count) => count + 1);
        }
    });
    const live = useProjectChannel(project.id, { ProjectUpdated: reloadLive });
    const { start, stop } = usePoll(
        2000,
        { only: ['sandbox'] },
        { autoStart: false },
    );
    const running = sandbox?.status === 'running' && !sandbox.updating;
    const url =
        running && sandbox.shell_url
            ? shellUrlWith(sandbox.shell_url, sandbox.shell_via_gateway, [
                  'session',
                  SESSION,
              ])
            : null;

    // Catch up on anything missed while connecting.
    useEffect(() => {
        if (live) {
            reloadLive();
        }
    }, [live, reloadLive]);

    // Without live updates, poll while the Shell starts.
    useEffect(() => {
        if (!url && sandbox?.status !== 'failed' && !live) {
            start();
        } else {
            stop();
        }

        return stop;
    }, [url, sandbox?.status, live, start, stop]);

    const frame = useRef<HTMLIFrameElement>(null);
    const { resolvedTheme, resolvedAppearance } = useAppearance();
    /** Gives the terminal (another origin) the color theme's palette (SET-002; docker/sandbox/shell-keys.js). */
    const themeShell = useCallback(
        () =>
            frame.current?.contentWindow?.postMessage(
                {
                    onedrop: 'theme',
                    kind: resolvedAppearance,
                    colors: terminalTheme(),
                },
                '*',
            ),
        // eslint-disable-next-line react-hooks/exhaustive-deps
        [resolvedTheme, resolvedAppearance],
    );

    useEffect(() => {
        themeShell();
    }, [themeShell]);

    return (
        <>
            <Head title="Shell" />
            <HeaderActions>
                <ShellMenu organization={organization.slug} />
            </HeaderActions>
            <div
                className="relative flex h-[calc(100svh-4rem-var(--impersonation-bar))] min-h-0 flex-col bg-well md:h-[calc(100svh-5rem)]"
                data-test="shell-page"
            >
                {url ? (
                    <GatewayFrame
                        key={wakes}
                        workspace
                        ref={frame}
                        src={url}
                        title="Shell"
                        onLoad={() => {
                            themeShell();
                            frame.current?.focus();
                        }}
                        className="min-h-0 flex-1 border-0 bg-well"
                        data-test="shell-frame"
                    />
                ) : (
                    <ShellPlaceholder
                        organization={organization.slug}
                        sandbox={sandbox}
                    />
                )}
                <SleepNotice
                    projectId={project.id}
                    task={null}
                    away={away}
                    working={false}
                    keptAwakeUntil={sandbox?.kept_awake_until ?? null}
                />
            </div>
        </>
    );
}

/**
 * What's happening while the Shell starts or updates, or why it didn't start.
 */
function ShellPlaceholder({
    organization,
    sandbox,
}: {
    organization: string;
    sandbox: ShellSandbox | null;
}) {
    const failed = sandbox?.status === 'failed';

    return (
        <div
            className="flex flex-1 items-center justify-center p-6"
            data-test="shell-placeholder"
        >
            <div className="max-w-sm rounded-xl border border-sidebar-border/70 bg-background/95 p-5 text-center text-sm shadow-sm dark:border-sidebar-border">
                {!failed && (
                    <Spinner className="mx-auto mb-3 size-5 text-muted-foreground" />
                )}
                <p className="font-medium">
                    {failed
                        ? "Your Shell didn't start"
                        : sandbox?.updating
                          ? 'Updating your Shell…'
                          : 'Starting your Shell…'}
                </p>
                <p
                    className={
                        failed
                            ? 'mt-1 text-red-600'
                            : 'mt-1 text-muted-foreground'
                    }
                    data-test="shell-message"
                >
                    {failed
                        ? sandbox.error
                        : sandbox?.updating
                          ? 'Getting the latest tools. Your home folder is kept.'
                          : 'A terminal in your home folder will appear here in a moment.'}
                </p>
                {failed && (
                    <Button
                        className="mt-4"
                        size="sm"
                        onClick={() => router.post(retry.url(organization))}
                        data-test="shell-retry"
                    >
                        Try again
                    </Button>
                )}
            </div>
        </div>
    );
}

/**
 * The Shell's menu in the header: what's in the home folder, Drive, or a fresh Shell.
 */
function ShellMenu({ organization }: { organization: string }) {
    const [resetting, setResetting] = useState(false);
    const [processing, setProcessing] = useState(false);

    return (
        <>
            <DropdownMenu modal={false}>
                <DropdownMenuTrigger asChild>
                    <Button
                        variant="ghost"
                        size="icon"
                        aria-label="Shell menu"
                        data-test="shell-menu"
                    >
                        <MoreHorizontal className="size-4" />
                    </Button>
                </DropdownMenuTrigger>
                <DropdownMenuContent align="end">
                    <DropdownMenuItem asChild>
                        <Link href={homeFolder()} data-test="shell-home-folder">
                            <FolderCog />
                            Home folder
                        </Link>
                    </DropdownMenuItem>
                    <DropdownMenuItem asChild>
                        <Link href={drive(organization)}>
                            <HardDrive />
                            Open Drive
                        </Link>
                    </DropdownMenuItem>
                    <DropdownMenuSeparator />
                    <DropdownMenuItem
                        variant="destructive"
                        onSelect={() => setResetting(true)}
                        data-test="shell-reset"
                    >
                        <Trash2 />
                        Reset Shell…
                    </DropdownMenuItem>
                </DropdownMenuContent>
            </DropdownMenu>
            <Dialog open={resetting} onOpenChange={setResetting}>
                <DialogContent>
                    <DialogTitle>Reset your Shell?</DialogTitle>
                    <DialogDescription>
                        You get a new sandbox for your Shell. What's running
                        stops, and files that aren't synced (outside your home
                        folder, and caches like node_modules) are deleted. Your
                        home folder and Drive are kept.
                    </DialogDescription>
                    <DialogFooter>
                        <Button
                            variant="outline"
                            onClick={() => setResetting(false)}
                        >
                            Cancel
                        </Button>
                        <Button
                            variant="destructive"
                            disabled={processing}
                            data-test="shell-reset-confirm"
                            onClick={() =>
                                router.delete(destroy.url(organization), {
                                    onStart: () => setProcessing(true),
                                    onFinish: () => {
                                        setProcessing(false);
                                        setResetting(false);
                                    },
                                })
                            }
                        >
                            Reset Shell
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </>
    );
}
