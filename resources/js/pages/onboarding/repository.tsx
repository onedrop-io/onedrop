import { Head, Link, router } from '@inertiajs/react';
import { ChevronRight, LoaderCircle, Lock } from 'lucide-react';
import { useMemo, useState } from 'react';
import ProjectController from '@/actions/App/Http/Controllers/ProjectController';
import AppLogoIcon from '@/components/app-logo-icon';
import { Skeleton } from '@/components/ui/skeleton';
import { useOrganization } from '@/hooks/use-organization';
import { dashboard } from '@/routes';

type Repository = { full_name: string; private: boolean };

/** Shown at first; more than this gets a filter box. */
const SHOWN = 6;

/**
 * Right after connecting GitHub in the step before (GIT-032): start from one of their repositories in one click, or
 * not now.
 */
export default function OnboardingRepository({
    repositories,
    addUrl,
}: {
    repositories?: { list: Repository[]; error: string | null };
    addUrl: string;
}) {
    const organization = useOrganization();
    const [query, setQuery] = useState('');
    const [starting, setStarting] = useState<string | null>(null);
    const [error, setError] = useState<string | null>(null);

    const list = repositories?.list ?? [];
    const shown = useMemo(() => {
        const q = query.trim().toLowerCase();

        return list
            .filter((repository) =>
                repository.full_name.toLowerCase().includes(q),
            )
            .slice(0, SHOWN);
    }, [list, query]);

    const start = (repository: string) =>
        router.post(
            ProjectController.store(organization.slug).url,
            { repository },
            {
                onStart: () => {
                    setStarting(repository);
                    setError(null);
                },
                onFinish: () => setStarting(null),
                onError: (errors) =>
                    setError(
                        Object.values(errors)[0] ??
                            'Couldn’t start the project. Try again.',
                    ),
            },
        );

    return (
        <>
            <Head title="Start from a repository" />

            <div className="min-h-svh bg-background px-4 py-12">
                <div className="mx-auto flex max-w-xl flex-col gap-8">
                    <div className="space-y-3">
                        <AppLogoIcon className="size-8" />
                        <h1 className="text-2xl font-semibold tracking-tight">
                            Start from one of your repositories?
                        </h1>
                        <p className="text-muted-foreground">
                            GitHub is connected. Pick one and the AI gets it
                            running in a project of its own.
                        </p>
                    </div>

                    <div className="space-y-3">
                        {list.length > SHOWN && (
                            <input
                                value={query}
                                onChange={(event) =>
                                    setQuery(event.target.value)
                                }
                                placeholder="Find a repository"
                                aria-label="Find a repository"
                                autoFocus
                                className="w-full rounded-lg border border-input bg-transparent px-3 py-2 text-sm outline-none placeholder:text-muted-foreground focus-visible:ring-2 focus-visible:ring-ring"
                                data-test="repository-filter"
                            />
                        )}

                        {!repositories ? (
                            <div className="space-y-2">
                                {[0, 1, 2].map((row) => (
                                    <Skeleton
                                        key={row}
                                        className="h-11 w-full rounded-lg"
                                    />
                                ))}
                            </div>
                        ) : repositories.error ? (
                            <p className="text-sm text-destructive">
                                {repositories.error}
                            </p>
                        ) : list.length === 0 ? (
                            <p className="text-sm text-muted-foreground">
                                OneDrop can’t reach any repositories with code
                                yet.{' '}
                                <a
                                    href={addUrl}
                                    className="text-foreground underline underline-offset-2"
                                >
                                    Choose some on GitHub
                                </a>
                                , or start something new.
                            </p>
                        ) : (
                            <ul
                                className="divide-y divide-sidebar-border/70 overflow-hidden rounded-xl border border-sidebar-border/70 dark:divide-sidebar-border dark:border-sidebar-border"
                                data-test="onboarding-repositories"
                            >
                                {shown.map((repository) => (
                                    <li key={repository.full_name}>
                                        <button
                                            type="button"
                                            onClick={() =>
                                                start(repository.full_name)
                                            }
                                            disabled={starting !== null}
                                            className="flex w-full items-center gap-2 px-4 py-3 text-left text-sm transition hover:bg-muted focus-visible:bg-muted focus-visible:outline-none disabled:opacity-60"
                                        >
                                            <span className="truncate">
                                                {repository.full_name}
                                            </span>
                                            {repository.private && (
                                                <Lock
                                                    className="size-3 shrink-0 text-muted-foreground"
                                                    aria-label="Private"
                                                />
                                            )}
                                            {starting ===
                                            repository.full_name ? (
                                                <LoaderCircle className="ml-auto size-4 shrink-0 animate-spin text-muted-foreground" />
                                            ) : (
                                                <ChevronRight className="ml-auto size-4 shrink-0 text-muted-foreground" />
                                            )}
                                        </button>
                                    </li>
                                ))}
                                {shown.length === 0 && (
                                    <li className="px-4 py-3 text-sm text-muted-foreground">
                                        None match “{query}”.
                                    </li>
                                )}
                            </ul>
                        )}

                        {error && (
                            <p className="text-sm text-destructive">{error}</p>
                        )}
                    </div>

                    <Link
                        href={dashboard()}
                        className="self-start text-sm text-muted-foreground underline-offset-4 hover:text-foreground hover:underline"
                        data-test="skip-repository"
                    >
                        Not now, I’ll start something new
                    </Link>
                </div>
            </div>
        </>
    );
}
