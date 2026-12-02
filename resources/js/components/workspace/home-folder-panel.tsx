import { Link } from '@inertiajs/react';
import { TriangleAlert } from 'lucide-react';
import { useEffect, useState } from 'react';
import ProjectHomeFolderController from '@/actions/App/Http/Controllers/ProjectHomeFolderController';
import { Checkbox } from '@/components/ui/checkbox';
import { Spinner } from '@/components/ui/spinner';
import { jsonRequest } from '@/lib/json-request';
import { cn } from '@/lib/utils';
import { index as homeFolderSettings } from '@/routes/home-folder';

type Mode = 'all' | 'some' | 'none';

type HomeFolderState = {
    home_folder: Mode;
    home_items: string[];
    available: string[];
    owner: boolean;
    others: string[];
};

const MODES: { value: Mode; label: string; description: string }[] = [
    {
        value: 'all',
        label: 'All of it',
        description:
            'Your sign-ins, agent settings, MCP servers and dotfiles, in every task of this project.',
    },
    {
        value: 'some',
        label: 'Only some',
        description: 'Just the items you pick below.',
    },
    {
        value: 'none',
        label: 'None',
        description:
            'This project starts with a fresh home folder; you sign in to Claude here separately.',
    },
];

/**
 * What of its owner's home folder (~) the project's sandboxes get (DRIVE-005): all of it, some top-level items, or
 * none. Only the owner can change it; it names who else can open the project, and so read what it gets.
 */
export default function HomeFolderPanel({ projectId }: { projectId: number }) {
    const [state, setState] = useState<HomeFolderState | null>(null);
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState<string | null>(null);

    useEffect(() => {
        jsonRequest<HomeFolderState>(
            ProjectHomeFolderController.show.url(projectId),
        )
            .then(setState)
            .catch((e: Error) => setError(e.message));
    }, [projectId]);

    const save = (home_folder: Mode, home_items: string[]) => {
        setSaving(true);
        setError(null);
        jsonRequest<HomeFolderState>(
            ProjectHomeFolderController.update.url(projectId),
            { home_folder, home_items },
            'PATCH',
        )
            .then(setState)
            .catch((e: Error) => setError(e.message))
            .finally(() => setSaving(false));
    };

    if (!state) {
        return error ? (
            <p className="text-sm text-destructive">{error}</p>
        ) : (
            <Spinner />
        );
    }

    const picked = new Set(state.home_items);
    // What the project picked that's not in Home (yet) still shows, so it can be unticked.
    const choices = [...new Set([...state.available, ...state.home_items])];
    const disabled = !state.owner || saving;

    return (
        <div className="space-y-5" data-test="home-folder-panel">
            <p className="text-sm text-muted-foreground">
                Your home folder (~) goes with you into your projects and tasks:
                sign in to Claude once and it works everywhere. See what's in it
                in{' '}
                <Link
                    href={homeFolderSettings()}
                    className="font-medium text-foreground underline underline-offset-4"
                >
                    Settings → Home folder
                </Link>
                .
            </p>

            {!state.owner && (
                <p className="text-sm text-muted-foreground">
                    Only the project's owner can change this, since it's their
                    home folder.
                </p>
            )}

            <div className="space-y-2" role="radiogroup">
                {MODES.map((mode) => (
                    <button
                        key={mode.value}
                        type="button"
                        role="radio"
                        aria-checked={state.home_folder === mode.value}
                        disabled={disabled}
                        onClick={() =>
                            save(
                                mode.value,
                                mode.value === 'some' ? state.home_items : [],
                            )
                        }
                        className={cn(
                            'w-full rounded-lg border p-3 text-left transition-colors disabled:cursor-not-allowed',
                            state.home_folder === mode.value
                                ? 'border-primary bg-primary/5'
                                : 'hover:bg-accent/50',
                        )}
                        data-test={`home-folder-${mode.value}`}
                    >
                        <p className="text-sm font-medium">{mode.label}</p>
                        <p className="text-sm text-muted-foreground">
                            {mode.description}
                        </p>
                    </button>
                ))}
            </div>

            {state.home_folder === 'some' && (
                <div className="space-y-2" data-test="home-folder-items">
                    {choices.length === 0 ? (
                        <p className="text-sm text-muted-foreground">
                            Your home folder is empty so far.
                        </p>
                    ) : (
                        choices.map((name) => (
                            <label
                                key={name}
                                className="flex items-center gap-2 font-mono text-sm"
                            >
                                <Checkbox
                                    checked={picked.has(name)}
                                    disabled={disabled}
                                    onCheckedChange={(checked) =>
                                        save(
                                            'some',
                                            checked
                                                ? [...state.home_items, name]
                                                : state.home_items.filter(
                                                      (item) => item !== name,
                                                  ),
                                        )
                                    }
                                    data-test={`home-folder-item-${name}`}
                                />
                                {name}
                            </label>
                        ))
                    )}
                </div>
            )}

            {state.home_folder !== 'none' && state.others.length > 0 && (
                <div
                    className="flex gap-2 rounded-lg border border-amber-500/40 bg-amber-500/10 p-3 text-sm"
                    data-test="home-folder-warning"
                >
                    <TriangleAlert className="mt-0.5 size-4 shrink-0 text-amber-600" />
                    <p>
                        {state.others.join(', ')}{' '}
                        {state.others.length === 1 ? 'manages' : 'manage'} your
                        organization and can open this project, its Shell
                        included, so they could read what it gets of your home
                        folder (like your Claude sign-in).
                    </p>
                </div>
            )}

            {error && <p className="text-sm text-destructive">{error}</p>}
        </div>
    );
}
