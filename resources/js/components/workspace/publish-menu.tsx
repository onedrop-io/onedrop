import { router, usePage } from '@inertiajs/react';
import {
    Check,
    Copy,
    ExternalLink,
    Globe,
    Lock,
    Rocket,
    Wrench,
} from 'lucide-react';
import { useState } from 'react';
import ProjectMessageController from '@/actions/App/Http/Controllers/ProjectMessageController';
import ProjectPublicationController from '@/actions/App/Http/Controllers/ProjectPublicationController';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Spinner } from '@/components/ui/spinner';
import { Switch } from '@/components/ui/switch';
import {
    DEPLOY_STEPS,
    DeployLog,
    HostingChanges,
} from '@/components/workspace/hosting-details';
import { useClipboard } from '@/hooks/use-clipboard';
import { useOrganization } from '@/hooks/use-organization';
import { openWorkspaceTool } from '@/lib/workspace-view';
import { cn } from '@/lib/utils';
import { index as apps, update as updateApp } from '@/routes/apps';
import type {
    Hosting,
    HostingPlatform,
    Publication,
    PublishTarget,
} from '@/types';

type Visibility = 'private' | 'public';

/** Who each means depends on the target (e.g. the tailnet, or people signed in to OneDrop). */
const VISIBILITY: Record<Visibility, { label: string; icon: typeof Globe }> = {
    private: { label: 'Private', icon: Lock },
    public: { label: 'Public', icon: Globe },
};

/** What publishing is waiting on in Tailscale, and the button that goes there. */
const WAITING: Record<
    Exclude<NonNullable<Publication['waiting_for']>, 'start'>,
    { message: string; action: string }
> = {
    login: {
        message:
            'Approve this project in Tailscale to give it a URL. You only need to do this once per project.',
        action: 'Approve in Tailscale',
    },
    funnel: {
        message:
            'Public links need Tailscale Funnel, which is off for this tailnet. Turn it on (add the "funnel" node attribute in your access controls), or publish privately.',
        action: 'Turn on Funnel',
    },
    https: {
        message:
            'Tailscale links need HTTPS certificates, which are off for this tailnet. Turn them on in the DNS settings.',
        action: 'Turn on HTTPS',
    },
};

/** The Tailscale step a sign-in link is for. */
function linkStep(publication: Publication): keyof typeof WAITING {
    const step = publication.waiting_for;

    return step && step !== 'start' ? step : 'login';
}

function timeAgo(iso: string): string {
    const seconds = Math.round((new Date(iso).getTime() - Date.now()) / 1000);
    const format = new Intl.RelativeTimeFormat(undefined, { numeric: 'auto' });

    for (const [unit, size] of [
        ['day', 86400],
        ['hour', 3600],
        ['minute', 60],
    ] as const) {
        if (Math.abs(seconds) >= size) {
            return format.format(Math.round(seconds / size), unit);
        }
    }

    return 'just now';
}

/**
 * The message asking the agent to fix a failed deploy (HOST-012): the error, the end of the deploy log, and, for an app
 * with a server on Fly.io, to check it starts in the sandbox before handing it back.
 */
export function deployFixRequest(
    deployment: NonNullable<Hosting['deployment']>,
): string {
    const log = (deployment.log ?? '').trim().split('\n').slice(-40).join('\n');
    const check =
        deployment.kind === 'server' && deployment.host !== 'vercel'
            ? 'Then run `/opt/onedrop/hosting check` (it starts the app the way it runs hosted) until it prints "ok", and tell me'
            : 'Then tell me';

    return `Publishing to Hosting failed: ${deployment.error ?? 'unknown error'}\n\nThe end of the deploy log:\n\n\`\`\`\n${log}\n\`\`\`\n\nFind the cause and fix it, following /opt/onedrop/guides/hosting.md. ${check} when it's ready to publish again.`;
}

/** Where a hosted app runs (HOST-011). */
const HOSTS = { fly: 'Fly.io', cloudflare: 'Cloudflare', vercel: 'Vercel' };

export default function PublishMenu({
    projectId,
    publication,
}: {
    projectId: number;
    publication: Publication;
}) {
    const { errors } = usePage<{ errors: Record<string, string> }>().props;
    const [visibility, setVisibility] = useState<Visibility>(
        publication.visibility ?? 'private',
    );
    const [target, setTarget] = useState<PublishTarget>(
        publication.target ??
            publication.targets.find((option) => !option.unavailable)?.target ??
            'tailscale',
    );
    const chosen =
        publication.targets.find((option) => option.target === target) ??
        publication.targets[0];
    // Where on Hosting (HOST-011), when there's more than one platform.
    const [platform, setPlatform] = useState<HostingPlatform>(
        publication.platform,
    );
    // Where it can't be private (hosting), it's public.
    const chosenVisibility: Visibility =
        chosen?.private === null ? 'public' : visibility;
    const hosting = publication.hosting;
    const deploying =
        publication.target === 'hosting' &&
        hosting?.deployment?.status === 'running';
    const publishedTo = publication.targets.find(
        (option) => option.target === publication.target,
    );
    const [copiedText, copy] = useClipboard();
    const organization = useOrganization();
    const published = publication.status === 'live';
    const publishing = publication.status === 'publishing';
    const inReview = publication.status === 'review';
    const everPublished = publication.published_at !== null;
    // The sandbox has changes the hosted app doesn't yet (HOST-004).
    const pendingChanges = hosting?.changes?.count ?? 0;
    const action =
        pendingChanges > 0 && target === 'hosting'
            ? 'Update'
            : everPublished
              ? 'Republish'
              : 'Publish';
    const error = errors.publish ?? publication.error;

    const publish = () =>
        router.post(
            ProjectPublicationController.store.url(projectId),
            {
                visibility: chosenVisibility,
                target,
                ...(target === 'hosting' ? { platform } : {}),
            },
            { preserveScroll: true },
        );

    // Show or hide it on the organization's Apps page (APPS-003).
    const listInApps = (listed: boolean) =>
        router.patch(
            updateApp.url([organization.slug, projectId]),
            { listed },
            { preserveScroll: true },
        );

    // A failed deploy goes to the agent to fix (HOST-012).
    const failedDeploy =
        publication.status === 'failed' &&
        publication.target === 'hosting' &&
        hosting?.deployment?.status === 'failed'
            ? hosting.deployment
            : null;
    const fixDeploy = () =>
        failedDeploy &&
        router.post(
            ProjectMessageController.store.url(projectId),
            { content: deployFixRequest(failedDeploy) },
            { preserveScroll: true },
        );

    const unpublish = () =>
        router.delete(ProjectPublicationController.destroy.url(projectId), {
            preserveScroll: true,
        });

    return (
        <DropdownMenu modal={false}>
            <DropdownMenuTrigger asChild>
                <Button
                    size="sm"
                    className="relative"
                    data-test="publish-button"
                >
                    {publishing ? <Spinner /> : <Rocket className="size-4" />}
                    {publishing
                        ? 'Publishing…'
                        : everPublished
                          ? 'Republish'
                          : 'Publish'}
                    {pendingChanges > 0 && (
                        <span
                            className="absolute -top-1 -right-1 size-2.5 rounded-full border-2 border-background bg-amber-500"
                            aria-label="Changes not published"
                            data-test="publish-pending"
                        />
                    )}
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent
                align="end"
                className="max-h-[calc(100svh-5rem)] w-96 max-w-[calc(100vw-1rem)] space-y-4 overflow-y-auto p-4"
                data-test="publish-panel"
                // The preview iframe can grab focus while loading; only close on a real click outside or Escape.
                onFocusOutside={(event) => event.preventDefault()}
            >
                <h2 className="font-medium">{action}</h2>

                {publication.unavailable ? (
                    <p
                        className="text-sm text-muted-foreground"
                        data-test="publish-unavailable"
                    >
                        {publication.unavailable}
                    </p>
                ) : (
                    <>
                        <dl className="grid grid-cols-[6rem_1fr] gap-y-2 text-sm">
                            <dt className="text-muted-foreground">Status</dt>
                            <dd
                                className="flex items-center gap-2"
                                data-test="publish-status"
                            >
                                <span
                                    className={cn(
                                        'size-2 rounded-full',
                                        published && 'bg-green-500',
                                        publishing &&
                                            'animate-pulse bg-amber-500',
                                        publication.status === 'failed' &&
                                            'bg-red-500',
                                        inReview && 'bg-amber-500',
                                        !publication.status &&
                                            'bg-muted-foreground/40',
                                    )}
                                />
                                {published
                                    ? `${publication.published_by ?? 'Someone'} published ${timeAgo(publication.published_at!)}`
                                    : publishing
                                      ? deploying
                                          ? `${DEPLOY_STEPS[hosting?.deployment?.step ?? ''] ?? 'Deploying'}…`
                                          : 'Publishing…'
                                      : publication.status === 'failed'
                                        ? 'Failed'
                                        : inReview
                                          ? 'Waiting for a review'
                                          : 'Not published'}
                            </dd>
                            {published &&
                                publishedTo &&
                                publication.targets.length > 1 && (
                                    <>
                                        <dt className="text-muted-foreground">
                                            Where
                                        </dt>
                                        <dd data-test="published-target">
                                            {publishedTo.label}
                                            {publication.target === 'hosting' &&
                                                hosting?.host &&
                                                ` · ${HOSTS[hosting.host]}`}
                                        </dd>
                                    </>
                                )}
                            {published && publication.visibility && (
                                <>
                                    <dt className="text-muted-foreground">
                                        Visibility
                                    </dt>
                                    <dd>
                                        {
                                            VISIBILITY[publication.visibility]
                                                .label
                                        }
                                    </dd>
                                </>
                            )}
                            {published && publication.url && (
                                <>
                                    <dt className="text-muted-foreground">
                                        URL
                                    </dt>
                                    <dd className="flex min-w-0 items-center gap-1">
                                        <a
                                            href={publication.url}
                                            target="_blank"
                                            rel="noreferrer"
                                            className="truncate underline-offset-4 hover:underline"
                                            data-test="published-url"
                                        >
                                            {publication.url.replace(
                                                'https://',
                                                '',
                                            )}
                                        </a>
                                        <button
                                            type="button"
                                            onClick={() =>
                                                void copy(publication.url!)
                                            }
                                            aria-label="Copy URL"
                                            className="shrink-0 rounded p-1 hover:bg-muted"
                                        >
                                            {copiedText === publication.url ? (
                                                <Check className="size-3.5" />
                                            ) : (
                                                <Copy className="size-3.5" />
                                            )}
                                        </button>
                                        <a
                                            href={publication.url}
                                            target="_blank"
                                            rel="noreferrer"
                                            aria-label="Open published app"
                                            className="shrink-0 rounded p-1 hover:bg-muted"
                                        >
                                            <ExternalLink className="size-3.5" />
                                        </a>
                                    </dd>
                                </>
                            )}
                            {published && publication.apps_listed !== null && (
                                <>
                                    <dt className="text-muted-foreground">
                                        Apps
                                    </dt>
                                    <dd className="flex items-center gap-2">
                                        <Switch
                                            checked={publication.apps_listed}
                                            onChange={listInApps}
                                            label={`List in ${organization.name}'s Apps`}
                                            testId="publish-apps-listed"
                                        />
                                        <a
                                            href={apps.url(organization.slug)}
                                            className="text-muted-foreground underline-offset-4 hover:underline"
                                        >
                                            {publication.apps_listed
                                                ? `Listed for ${organization.name}`
                                                : 'Hidden'}
                                        </a>
                                    </dd>
                                </>
                            )}
                        </dl>

                        {inReview && (
                            <p
                                className="rounded-md bg-amber-500/10 p-3 text-sm text-amber-700 dark:text-amber-400"
                                data-test="publish-review"
                            >
                                OneDrop checks apps before they go public, and
                                this one needs a person to look at it first. It
                                goes live as soon as it's approved; you can keep
                                working meanwhile.
                            </p>
                        )}

                        {publication.targets.length > 1 && (
                            <fieldset>
                                <legend className="mb-2 text-sm text-muted-foreground">
                                    Publish to
                                </legend>
                                <div
                                    className={cn(
                                        'grid gap-2',
                                        publication.targets.length > 2
                                            ? 'grid-cols-3'
                                            : 'grid-cols-2',
                                    )}
                                >
                                    {publication.targets.map((option) => (
                                        <label
                                            key={option.target}
                                            className={cn(
                                                'cursor-pointer rounded-lg border p-2 text-center text-sm font-medium',
                                                target === option.target
                                                    ? 'border-primary bg-raised'
                                                    : 'border-input hover:bg-muted/50',
                                            )}
                                        >
                                            <input
                                                type="radio"
                                                name="target"
                                                value={option.target}
                                                checked={
                                                    target === option.target
                                                }
                                                onChange={() =>
                                                    setTarget(option.target)
                                                }
                                                className="sr-only"
                                                data-test={`target-${option.target}`}
                                            />
                                            {option.label}
                                        </label>
                                    ))}
                                </div>
                            </fieldset>
                        )}

                        {target === 'hosting' &&
                            publication.platforms.length > 1 && (
                                <fieldset>
                                    <legend className="mb-2 text-sm text-muted-foreground">
                                        Host on
                                    </legend>
                                    <div className="grid grid-cols-2 gap-2">
                                        {publication.platforms.map((option) => (
                                            <label
                                                key={option.value}
                                                className={cn(
                                                    'cursor-pointer rounded-lg border p-2 text-sm',
                                                    platform === option.value
                                                        ? 'border-primary bg-raised'
                                                        : 'border-input hover:bg-muted/50',
                                                )}
                                            >
                                                <input
                                                    type="radio"
                                                    name="platform"
                                                    value={option.value}
                                                    checked={
                                                        platform ===
                                                        option.value
                                                    }
                                                    onChange={() =>
                                                        setPlatform(
                                                            option.value,
                                                        )
                                                    }
                                                    className="sr-only"
                                                    data-test={`platform-${option.value}`}
                                                />
                                                <span className="block font-medium">
                                                    {option.label}
                                                </span>
                                                <span className="text-xs text-muted-foreground">
                                                    {option.description}
                                                </span>
                                            </label>
                                        ))}
                                    </div>
                                </fieldset>
                            )}

                        {chosen?.unavailable && (
                            <p
                                className="text-sm text-muted-foreground"
                                data-test="publish-target-unavailable"
                            >
                                {chosen.unavailable}
                            </p>
                        )}

                        <fieldset className="space-y-2">
                            <legend className="mb-2 text-sm text-muted-foreground">
                                Who can open it
                            </legend>
                            {(Object.keys(VISIBILITY) as Visibility[])
                                .filter((key) => chosen?.[key] !== null)
                                .map((key) => {
                                    const option = VISIBILITY[key];

                                    return (
                                        <label
                                            key={key}
                                            className={cn(
                                                'flex cursor-pointer items-start gap-3 rounded-lg border p-3 text-sm',
                                                chosenVisibility === key
                                                    ? 'border-primary bg-raised'
                                                    : 'border-input hover:bg-muted/50',
                                            )}
                                        >
                                            <input
                                                type="radio"
                                                name="visibility"
                                                value={key}
                                                checked={
                                                    chosenVisibility === key
                                                }
                                                onChange={() =>
                                                    setVisibility(key)
                                                }
                                                className="sr-only"
                                                data-test={`visibility-${key}`}
                                            />
                                            <option.icon className="mt-0.5 size-4 text-muted-foreground" />
                                            <span>
                                                <span className="block font-medium">
                                                    {option.label}
                                                </span>
                                                <span className="text-muted-foreground">
                                                    {chosen?.[key]}
                                                </span>
                                            </span>
                                        </label>
                                    );
                                })}
                        </fieldset>

                        {publishing && publication.login_url && (
                            <div
                                className="space-y-2 rounded-lg border border-amber-500/40 bg-amber-500/10 p-3 text-sm"
                                data-test="publish-login"
                            >
                                <p>{WAITING[linkStep(publication)].message}</p>
                                <Button asChild size="sm" variant="outline">
                                    <a
                                        href={publication.login_url}
                                        target="_blank"
                                        rel="noreferrer"
                                        data-test="publish-login-link"
                                    >
                                        {WAITING[linkStep(publication)].action}
                                        <ExternalLink className="size-3.5" />
                                    </a>
                                </Button>
                                <p className="text-muted-foreground">
                                    This panel updates by itself once you're
                                    done.
                                </p>
                            </div>
                        )}

                        {publishing && publication.waiting_for === 'start' && (
                            <div
                                className="space-y-2 rounded-lg border border-amber-500/40 bg-amber-500/10 p-3 text-sm"
                                data-test="publish-waiting-start"
                            >
                                <p>
                                    The agent is getting the app ready to
                                    publish. Published apps run as they would in
                                    production, never on the dev server, so it's
                                    writing the app's production start.
                                </p>
                                <p className="text-muted-foreground">
                                    This panel updates by itself once it's
                                    ready.
                                </p>
                            </div>
                        )}

                        {hosting && (
                            <div className="space-y-2">
                                <HostingChanges changes={hosting.changes} />
                                {hosting.deployment && (
                                    <DeployLog
                                        deployment={hosting.deployment}
                                    />
                                )}
                                <DropdownMenuItem
                                    onSelect={() =>
                                        openWorkspaceTool('publishing')
                                    }
                                    className="cursor-pointer px-0 text-sm text-muted-foreground"
                                    data-test="manage-hosting"
                                >
                                    Manage hosting: deploys, machine size, data
                                    →
                                </DropdownMenuItem>
                            </div>
                        )}

                        {error && (
                            <p
                                className="text-sm text-red-600"
                                data-test="publish-error"
                            >
                                {error}
                            </p>
                        )}

                        {failedDeploy && (
                            <DropdownMenuItem
                                onSelect={fixDeploy}
                                className="cursor-pointer justify-center rounded-md border border-input text-sm"
                                data-test="publish-fix"
                            >
                                <Wrench className="size-4" />
                                Fix with agent
                            </DropdownMenuItem>
                        )}

                        <div className="flex gap-2">
                            {(published || publication.status === 'failed') && (
                                <Button
                                    variant="outline"
                                    className="flex-1"
                                    onClick={unpublish}
                                    data-test="unpublish"
                                >
                                    Unpublish
                                </Button>
                            )}
                            <Button
                                className="flex-1"
                                onClick={publish}
                                disabled={publishing || !!chosen?.unavailable}
                                data-test="publish-submit"
                            >
                                {publishing && <Spinner />}
                                {publishing ? 'Publishing…' : action}
                            </Button>
                        </div>
                    </>
                )}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}
