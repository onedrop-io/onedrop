import { ChevronLeft, ChevronRight } from 'lucide-react';
import { useEffect, useState } from 'react';
import AuthPanel from '@/components/workspace/auth-panel';
import ComputerPanel from '@/components/workspace/computer-panel';
import DatabasePanel from '@/components/workspace/database-panel';
import DemoPanel from '@/components/workspace/demo-panel';
import DomainsPanel from '@/components/workspace/domains-panel';
import HomeFolderPanel from '@/components/workspace/home-folder-panel';
import HostingManager from '@/components/workspace/hosting-details';
import DeveloperPanel from '@/components/workspace/developer-panel';
import FlagsPanel from '@/components/workspace/flags-panel';
import GrowthPanel from '@/components/workspace/growth-panel';
import IconPanel from '@/components/workspace/icon-panel';
import MonitoringPanel from '@/components/workspace/monitoring-panel';
import PullRequestsPanel from '@/components/workspace/pull-requests-panel';
import SecretsPanel from '@/components/workspace/secrets-panel';
import SkillsPanel from '@/components/workspace/skills-panel';
import StoragePanel from '@/components/workspace/storage-panel';
import { TOOL_GROUPS, TOOL_SECTIONS } from '@/lib/tool-sections';
import { cn } from '@/lib/utils';
import { openWorkspaceTool } from '@/lib/workspace-view';
import type { Publication } from '@/types';

export default function ToolsPanel({
    projectId,
    running,
    working,
    publication,
    initialSection,
    onSectionChange,
}: {
    projectId: number;
    running: boolean;
    /** The agent is running a task. */
    working: boolean;
    publication: Publication;
    /** The section to open first, e.g. "git" (from `?tool=git`). */
    initialSection?: string | null;
    /** The user opened another section (the workspace keeps it in the URL). */
    onSectionChange?: (section: string) => void;
}) {
    const [active, setActive] = useState(() =>
        isSection(initialSection) ? initialSection : 'publishing',
    );
    const section =
        TOOL_SECTIONS.find((s) => s.id === active) ?? TOOL_SECTIONS[0];
    // In a narrow pane (a phone) the menu and the section take turns at full width.
    const [showingMenu, setShowingMenu] = useState(
        () => !isSection(initialSection),
    );

    // Asked for another section from outside (e.g. the header's git menu).
    useEffect(() => {
        if (isSection(initialSection)) {
            setActive(initialSection);
            setShowingMenu(false);
        }
    }, [initialSection]);

    return (
        <div className="@container flex min-h-0 flex-1" data-test="tools-panel">
            <nav
                aria-label="Tools"
                className={cn(
                    'min-w-0 flex-1 overflow-y-auto p-2 @lg:block @lg:w-52 @lg:flex-none @lg:border-r @lg:border-sidebar-border/70 @lg:dark:border-sidebar-border',
                    showingMenu ? 'block' : 'hidden',
                )}
            >
                {TOOL_GROUPS.map((group) => (
                    <div key={group.label} className="mb-3">
                        <p className="px-2 py-1 text-xs text-muted-foreground">
                            {group.label}
                        </p>
                        <ul>
                            {group.sections.map(({ id, label, icon: Icon }) => (
                                <li key={id}>
                                    <button
                                        type="button"
                                        onClick={() => {
                                            // Source Control is its own tab (SCM-001): this only opens it.
                                            if (id === 'git') {
                                                openWorkspaceTool('git');

                                                return;
                                            }

                                            setActive(id);
                                            setShowingMenu(false);
                                            onSectionChange?.(id);
                                        }}
                                        aria-current={
                                            active === id ? 'page' : undefined
                                        }
                                        data-test={`tool-${id}`}
                                        className={cn(
                                            'flex w-full items-center gap-3 rounded-md px-2 py-3 text-left text-base hover:bg-muted @lg:gap-2 @lg:py-1.5 @lg:text-sm',
                                            active === id &&
                                                '@lg:bg-muted @lg:font-medium',
                                        )}
                                    >
                                        <Icon className="size-5 text-muted-foreground @lg:size-4" />
                                        <span className="flex-1">{label}</span>
                                        <ChevronRight className="size-4 text-muted-foreground @lg:hidden" />
                                    </button>
                                </li>
                            ))}
                        </ul>
                    </div>
                ))}
            </nav>

            <section
                className={cn(
                    'min-w-0 flex-1 overflow-y-auto p-4 @lg:block @lg:p-6',
                    showingMenu ? 'hidden' : 'block',
                )}
                data-test={`tool-page-${section.id}`}
            >
                <button
                    type="button"
                    onClick={() => setShowingMenu(true)}
                    className="mb-3 -ml-2 flex items-center gap-1 rounded-md px-2 py-2 text-sm text-muted-foreground hover:bg-muted hover:text-foreground @lg:hidden"
                    data-test="tools-back"
                >
                    <ChevronLeft className="size-4" />
                    Tools
                </button>
                <h2 className="flex items-center gap-2 text-lg font-medium">
                    <section.icon className="size-5 text-muted-foreground" />
                    {section.label}
                </h2>
                <p className="mt-1 text-sm text-muted-foreground">
                    {section.description}
                </p>

                <div className="mt-6">
                    {section.id === 'publishing' ? (
                        <PublishingOverview
                            projectId={projectId}
                            publication={publication}
                        />
                    ) : section.id === 'domains' ? (
                        <DomainsPanel
                            projectId={projectId}
                            publication={publication}
                        />
                    ) : section.id === 'monitoring' ? (
                        <MonitoringPanel
                            projectId={projectId}
                            running={running}
                        />
                    ) : section.id === 'auth' ? (
                        <AuthPanel
                            projectId={projectId}
                            running={running}
                            working={working}
                        />
                    ) : section.id === 'growth' ? (
                        <GrowthPanel
                            projectId={projectId}
                            running={running}
                            working={working}
                        />
                    ) : section.id === 'secrets' ? (
                        <SecretsPanel
                            projectId={projectId}
                            running={running}
                            working={working}
                        />
                    ) : section.id === 'demo' ? (
                        <DemoPanel
                            projectId={projectId}
                            running={running}
                            working={working}
                        />
                    ) : section.id === 'flags' ? (
                        <FlagsPanel
                            projectId={projectId}
                            running={running}
                            working={working}
                        />
                    ) : section.id === 'storage' ? (
                        <StoragePanel
                            projectId={projectId}
                            running={running}
                            working={working}
                        />
                    ) : section.id === 'pulls' ? (
                        <PullRequestsPanel projectId={projectId} />
                    ) : section.id === 'home' ? (
                        <HomeFolderPanel projectId={projectId} />
                    ) : section.id === 'icon' ? (
                        <IconPanel projectId={projectId} running={running} />
                    ) : section.id === 'developer' ? (
                        <DeveloperPanel
                            projectId={projectId}
                            running={running}
                        />
                    ) : section.id === 'computer' ? (
                        <ComputerPanel
                            projectId={projectId}
                            running={running}
                        />
                    ) : section.id === 'skills' ? (
                        <SkillsPanel
                            projectId={projectId}
                            running={running}
                            working={working}
                        />
                    ) : section.id === 'database' ? (
                        <DatabasePanel
                            projectId={projectId}
                            running={running}
                            hosted={
                                publication.target === 'hosting' &&
                                publication.status !== null &&
                                // Only a Fly.io machine runs the database tool (HOST-011).
                                (publication.hosting?.host ?? 'fly') === 'fly'
                            }
                        />
                    ) : (
                        <ComingSoon />
                    )}
                </div>
            </section>
        </div>
    );
}

function PublishingOverview({
    projectId,
    publication,
}: {
    projectId: number;
    publication: Publication;
}) {
    const live = publication.status === 'live';

    const status = live
        ? 'Live'
        : publication.status === 'publishing'
          ? 'Publishing…'
          : publication.status === 'failed'
            ? 'Failed'
            : 'Not published';

    return (
        <div className="max-w-xl space-y-4">
            <dl className="grid grid-cols-[8rem_1fr] gap-y-3 rounded-xl border border-sidebar-border/70 p-4 text-sm dark:border-sidebar-border">
                <dt className="text-muted-foreground">Status</dt>
                <dd
                    className="flex items-center gap-2"
                    data-test="tools-publish-status"
                >
                    <span
                        className={cn(
                            'size-2 rounded-full',
                            live ? 'bg-green-500' : 'bg-muted-foreground/40',
                        )}
                    />
                    {status}
                </dd>
                {live && publication.visibility && (
                    <>
                        <dt className="text-muted-foreground">
                            Who can open it
                        </dt>
                        <dd>{publication.audience}</dd>
                    </>
                )}
                {live && publication.url && (
                    <>
                        <dt className="text-muted-foreground">URL</dt>
                        <dd className="truncate">
                            <a
                                href={publication.url}
                                target="_blank"
                                rel="noreferrer"
                                className="underline underline-offset-4"
                            >
                                {publication.url.replace('https://', '')}
                            </a>
                        </dd>
                    </>
                )}
                {publication.published_by && publication.published_at && (
                    <>
                        <dt className="text-muted-foreground">Published by</dt>
                        <dd>{publication.published_by}</dd>
                    </>
                )}
            </dl>
            <p className="text-sm text-muted-foreground">
                Use the Publish button at the top right to publish, change who
                can open it, or unpublish.
            </p>
            {publication.hosting && (
                <HostingManager
                    projectId={projectId}
                    hosting={publication.hosting}
                />
            )}
        </div>
    );
}

function ComingSoon() {
    return (
        <div
            className="max-w-xl rounded-xl border border-dashed border-sidebar-border p-6 text-sm text-muted-foreground"
            data-test="tool-coming-soon"
        >
            Coming soon.
        </div>
    );
}

/** A section Tools can show: Source Control is listed, but opens its own tab instead. */
function isSection(id: string | null | undefined): id is string {
    return id !== 'git' && TOOL_SECTIONS.some((s) => s.id === id);
}
