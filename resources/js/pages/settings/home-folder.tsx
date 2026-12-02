import { Head, router } from '@inertiajs/react';
import { File, Folder } from 'lucide-react';
import { useState } from 'react';
import Heading from '@/components/heading';
import { Button } from '@/components/ui/button';
import { destroy, index } from '@/routes/home-folder';

type HomeItem = {
    id: number;
    name: string;
    folder: boolean;
    size: number;
    updated_at: string | null;
};

function formatSize(bytes: number): string {
    const units = ['B', 'KB', 'MB', 'GB'];
    let value = bytes;
    let unit = 0;

    while (value >= 1024 && unit < units.length - 1) {
        value /= 1024;
        unit++;
    }

    return `${unit === 0 ? value : value.toFixed(1)} ${units[unit]}`;
}

/**
 * The home folder that follows the user into their projects and tasks (DRIVE-005): what's in it, with a way to
 * delete an item from every sandbox.
 */
export default function HomeFolderSettings({
    organization,
    items,
}: {
    organization: string | null;
    items: HomeItem[];
}) {
    const [confirming, setConfirming] = useState<number | null>(null);
    const [deleting, setDeleting] = useState<number | null>(null);

    const remove = (id: number) => {
        setDeleting(id);
        router.delete(destroy.url(id), {
            preserveScroll: true,
            onFinish: () => {
                setDeleting(null);
                setConfirming(null);
            },
        });
    };

    return (
        <>
            <Head title="Home folder" />

            <h1 className="sr-only">Home folder</h1>

            <div className="space-y-6">
                <Heading
                    variant="small"
                    title="Home folder"
                    description={`Your home folder (~) goes with you into every project and task you own${organization ? ` in ${organization}` : ''}: sign in to Claude once, and your agents' settings, MCP servers and dotfiles come along. Choose what each project gets in its Tools → Home folder.`}
                />

                {items.length === 0 ? (
                    <p
                        className="rounded-lg border p-4 text-sm text-muted-foreground"
                        data-test="home-folder-empty"
                    >
                        Nothing yet. What you and your agents put in ~ in a
                        project shows up here within seconds.
                    </p>
                ) : (
                    <div className="overflow-hidden rounded-lg border">
                        {items.map((item) => (
                            <div
                                key={item.id}
                                className="flex items-center justify-between gap-4 border-b px-4 py-3 last:border-b-0"
                                data-test="home-folder-item"
                            >
                                <div className="flex min-w-0 items-center gap-3">
                                    {item.folder ? (
                                        <Folder className="size-4 shrink-0 text-muted-foreground" />
                                    ) : (
                                        <File className="size-4 shrink-0 text-muted-foreground" />
                                    )}
                                    <p className="truncate font-mono text-sm">
                                        {item.name}
                                    </p>
                                </div>
                                <div className="flex shrink-0 items-center gap-3">
                                    <span className="text-sm text-muted-foreground tabular-nums">
                                        {formatSize(item.size)}
                                    </span>
                                    {confirming === item.id ? (
                                        <>
                                            <Button
                                                variant="ghost"
                                                size="sm"
                                                onClick={() =>
                                                    setConfirming(null)
                                                }
                                            >
                                                Cancel
                                            </Button>
                                            <Button
                                                variant="destructive"
                                                size="sm"
                                                disabled={deleting === item.id}
                                                onClick={() => remove(item.id)}
                                                data-test="home-folder-confirm-delete"
                                            >
                                                Delete everywhere
                                            </Button>
                                        </>
                                    ) : (
                                        <Button
                                            variant="outline"
                                            size="sm"
                                            onClick={() =>
                                                setConfirming(item.id)
                                            }
                                            data-test="home-folder-delete"
                                        >
                                            Delete
                                        </Button>
                                    )}
                                </div>
                            </div>
                        ))}
                    </div>
                )}

                <p className="text-sm text-muted-foreground">
                    Caches, package stores, chat history and files over 100 MB
                    stay in each sandbox. Your home folder counts toward your
                    organization's Drive storage.
                </p>
            </div>
        </>
    );
}

HomeFolderSettings.layout = {
    breadcrumbs: [{ title: 'Home folder', href: index() }],
};
