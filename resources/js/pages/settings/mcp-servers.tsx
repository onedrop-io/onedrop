import { Head, router, useForm } from '@inertiajs/react';
import { Plug, Plus, Search, X } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Switch } from '@/components/ui/switch';
import {
    destroy,
    index,
    registry,
    signIn,
    store,
    update,
} from '@/routes/mcp-servers';

type Server = {
    id: number;
    name: string;
    url: string;
    enabled: boolean;
    status: 'connected' | 'needs_sign_in' | 'error';
    error: string | null;
    signs_in: boolean;
    headers: string[];
};

type Popular = { name: string; url: string; description: string };

type Header = { name: string; value: string; hint?: string | null };

type Listed = {
    name: string;
    title: string;
    description: string | null;
    url: string;
    website_url: string | null;
    icon_url: string | null;
    headers: {
        name: string;
        description: string | null;
        required: boolean;
        secret: boolean;
        placeholder: string | null;
    }[];
};

/**
 * The person's MCP servers (AGT-021): their agents use these servers' tools in every project, task and computer they
 * own, through OneDrop, which signs in to them.
 */
export default function McpServers({
    organization,
    servers,
    popular,
}: {
    organization: string | null;
    servers: Server[];
    popular: Popular[];
}) {
    return (
        <>
            <Head title="MCP servers" />

            <h1 className="sr-only">MCP servers</h1>

            <div className="space-y-8">
                <Heading
                    variant="small"
                    title="MCP servers"
                    description={`Give your agents your other tools, like Sentry, Linear or Notion. Add a server once and Claude Code, Codex and OpenCode can use it in every project, task and computer you own${organization ? ` in ${organization}` : ''}.`}
                />

                {servers.length > 0 && (
                    <div
                        className="overflow-hidden rounded-lg border"
                        data-test="mcp-servers"
                    >
                        {servers.map((server) => (
                            <ServerRow key={server.id} server={server} />
                        ))}
                    </div>
                )}

                <AddServer popular={popular} first={servers.length === 0} />

                <div className="space-y-2 text-sm text-muted-foreground">
                    <p>
                        Sign-ins and keys stay with OneDrop: your agents reach
                        each server through it, and they're never in a sandbox.
                        Anyone who can work in your projects (your
                        organization's owners and admins) can use these servers
                        through the project's agent.
                    </p>
                    <p>
                        A server that runs as a command on the machine (stdio)
                        is set up in the Shell instead, e.g.{' '}
                        <code className="rounded bg-muted px-1 py-0.5 font-mono text-xs">
                            claude mcp add -s user name -- npx -y package
                        </code>
                        . Your home folder carries it to every project.
                    </p>
                </div>
            </div>
        </>
    );
}

function ServerRow({ server }: { server: Server }) {
    const [confirming, setConfirming] = useState(false);
    const [busy, setBusy] = useState(false);

    const toggle = (enabled: boolean) =>
        router.patch(
            update.url(server.id),
            { enabled },
            { preserveScroll: true },
        );

    const remove = () => {
        setBusy(true);
        router.delete(destroy.url(server.id), {
            preserveScroll: true,
            onFinish: () => setBusy(false),
        });
    };

    return (
        <div
            className="flex flex-wrap items-center justify-between gap-3 border-b px-4 py-3 last:border-b-0"
            data-test="mcp-server"
        >
            <div className="flex min-w-0 items-start gap-3">
                <Plug className="mt-0.5 size-4 shrink-0 text-muted-foreground" />
                <div className="min-w-0">
                    <div className="flex flex-wrap items-center gap-2">
                        <p className="text-sm font-medium">{server.name}</p>
                        <Status server={server} />
                    </div>
                    <p className="truncate text-xs text-muted-foreground">
                        {server.url}
                        {server.headers.length > 0 &&
                            ` · ${server.headers.join(', ')}`}
                    </p>
                    {server.error && server.status !== 'connected' && (
                        <p className="mt-1 text-xs text-destructive">
                            {server.error}
                        </p>
                    )}
                </div>
            </div>
            <div className="flex shrink-0 items-center gap-2">
                {server.signs_in && server.status !== 'connected' && (
                    <Button
                        size="sm"
                        onClick={() => router.post(signIn.url(server.id))}
                        data-test="mcp-server-sign-in"
                    >
                        Sign in again
                    </Button>
                )}
                <Switch
                    checked={server.enabled}
                    onChange={toggle}
                    label={`Use ${server.name}`}
                    testId="mcp-server-enabled"
                />
                {confirming ? (
                    <>
                        <Button
                            variant="ghost"
                            size="sm"
                            onClick={() => setConfirming(false)}
                        >
                            Cancel
                        </Button>
                        <Button
                            variant="destructive"
                            size="sm"
                            disabled={busy}
                            onClick={remove}
                            data-test="mcp-server-confirm-remove"
                        >
                            Remove
                        </Button>
                    </>
                ) : (
                    <Button
                        variant="outline"
                        size="sm"
                        onClick={() => setConfirming(true)}
                        data-test="mcp-server-remove"
                    >
                        Remove
                    </Button>
                )}
            </div>
        </div>
    );
}

function Status({ server }: { server: Server }) {
    if (!server.enabled) {
        return <Badge variant="outline">Off</Badge>;
    }

    if (server.status === 'connected') {
        return (
            <Badge className="bg-emerald-600 text-white hover:bg-emerald-600 dark:bg-emerald-500">
                Connected
            </Badge>
        );
    }

    if (server.status === 'needs_sign_in') {
        return (
            <Badge className="bg-amber-500 text-white hover:bg-amber-500">
                Needs sign-in
            </Badge>
        );
    }

    return <Badge variant="destructive">Error</Badge>;
}

function AddServer({ popular, first }: { popular: Popular[]; first: boolean }) {
    const name = useRef<HTMLInputElement>(null);
    const form = useForm<{ name: string; url: string; headers: Header[] }>({
        name: '',
        url: '',
        headers: [],
    });
    const errors = form.errors as Record<string, string | undefined>;

    const pick = (server: Popular) => {
        form.setData({ ...form.data, name: server.name, url: server.url });
        form.clearErrors();
        name.current?.focus();
    };

    // A registry server: its title, address and the headers it needs, each with what the server says goes in it.
    const pickListed = (server: Listed) => {
        form.setData({
            name: server.title.slice(0, 60),
            url: server.url,
            headers: server.headers
                .filter((header) => header.required)
                .map((header) => ({
                    name: header.name,
                    value: '',
                    hint: header.description ?? header.placeholder,
                })),
        });
        form.clearErrors();
        name.current?.focus();
    };

    const setHeader = (position: number, header: Header) =>
        form.setData(
            'headers',
            form.data.headers.map((current, at) =>
                at === position ? header : current,
            ),
        );

    const submit = (event: React.FormEvent) => {
        event.preventDefault();
        form.transform((data) => ({
            ...data,
            headers: data.headers.map(({ name, value }) => ({ name, value })),
        }));
        form.post(store.url(), {
            preserveScroll: true,
            onSuccess: () => form.reset(),
        });
    };

    return (
        <section className="space-y-4" data-test="mcp-add">
            <div className="space-y-1">
                <h2 className="text-sm font-medium">
                    {first ? 'Add your first server' : 'Add a server'}
                </h2>
                <p className="text-sm text-muted-foreground">
                    Pick a popular one, search the MCP Registry, or paste a
                    server's address. If it needs a sign-in, you'll go to its
                    sign-in page and come back here.
                </p>
            </div>

            <div className="flex flex-wrap gap-2">
                {popular.map((server) => (
                    <Button
                        key={server.name}
                        type="button"
                        variant="outline"
                        size="sm"
                        title={server.description}
                        onClick={() => pick(server)}
                        data-test="mcp-popular"
                    >
                        {server.name}
                    </Button>
                ))}
            </div>

            <RegistrySearch onPick={pickListed} />

            <form onSubmit={submit} className="grid gap-4">
                <div className="grid gap-4 sm:grid-cols-[1fr_2fr]">
                    <div className="grid gap-2">
                        <Label htmlFor="mcp-name">Name</Label>
                        <Input
                            id="mcp-name"
                            ref={name}
                            value={form.data.name}
                            onChange={(event) =>
                                form.setData('name', event.target.value)
                            }
                            placeholder="Sentry"
                            autoComplete="off"
                            required
                        />
                        <InputError message={errors.name} />
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="mcp-url">Address</Label>
                        <Input
                            id="mcp-url"
                            type="url"
                            value={form.data.url}
                            onChange={(event) =>
                                form.setData('url', event.target.value)
                            }
                            placeholder="https://mcp.example.com/mcp"
                            autoComplete="off"
                            required
                        />
                        <InputError message={errors.url} />
                    </div>
                </div>

                {form.data.headers.map((header, position) => (
                    <div
                        key={position}
                        className="grid gap-2 sm:grid-cols-[1fr_2fr_auto]"
                    >
                        <Input
                            aria-label="Header name"
                            value={header.name}
                            onChange={(event) =>
                                setHeader(position, {
                                    ...header,
                                    name: event.target.value,
                                })
                            }
                            placeholder="Authorization"
                            autoComplete="off"
                            required
                        />
                        <Input
                            aria-label="Header value"
                            type="password"
                            value={header.value}
                            onChange={(event) =>
                                setHeader(position, {
                                    ...header,
                                    value: event.target.value,
                                })
                            }
                            placeholder="Bearer …"
                            autoComplete="off"
                            required
                        />
                        <Button
                            type="button"
                            variant="ghost"
                            size="icon"
                            aria-label="Remove header"
                            onClick={() =>
                                form.setData(
                                    'headers',
                                    form.data.headers.filter(
                                        (_, at) => at !== position,
                                    ),
                                )
                            }
                        >
                            <X className="size-4" />
                        </Button>
                        {header.hint && (
                            <p className="text-xs text-muted-foreground sm:col-span-3">
                                {header.hint}
                            </p>
                        )}
                        <InputError
                            className="sm:col-span-3"
                            message={
                                errors[`headers.${position}.name`] ??
                                errors[`headers.${position}.value`]
                            }
                        />
                    </div>
                ))}
                <InputError message={errors.headers} />

                <div className="flex flex-wrap items-center gap-2">
                    <Button
                        disabled={form.processing}
                        data-test="mcp-add-submit"
                    >
                        {form.processing ? 'Connecting…' : 'Add server'}
                    </Button>
                    {form.data.headers.length < 10 && (
                        <Button
                            type="button"
                            variant="ghost"
                            size="sm"
                            onClick={() =>
                                form.setData('headers', [
                                    ...form.data.headers,
                                    {
                                        name:
                                            form.data.headers.length === 0
                                                ? 'Authorization'
                                                : '',
                                        value: '',
                                    },
                                ])
                            }
                            data-test="mcp-add-header"
                        >
                            <Plus className="size-4" />
                            Add a key in a header
                        </Button>
                    )}
                </div>
            </form>
        </section>
    );
}

/**
 * Search OneDrop's copy of the MCP Registry, the open list of MCP servers: only ones with an address show.
 */
function RegistrySearch({ onPick }: { onPick: (server: Listed) => void }) {
    const [words, setWords] = useState('');
    const [results, setResults] = useState<Listed[]>([]);
    const [loading, setLoading] = useState(false);
    const [copying, setCopying] = useState(false);
    const searched = words.trim().length >= 2;

    useEffect(() => {
        if (!searched) {
            return;
        }

        const controller = new AbortController();
        const timer = setTimeout(() => {
            setLoading(true);
            fetch(registry.url({ query: { q: words.trim() } }), {
                headers: { Accept: 'application/json' },
                signal: controller.signal,
            })
                .then((response) => response.json())
                .then((body: { servers: Listed[]; loading: boolean }) => {
                    setResults(body.servers);
                    setCopying(body.loading);
                    setLoading(false);
                })
                .catch(() => {
                    if (!controller.signal.aborted) {
                        setLoading(false);
                    }
                });
        }, 250);

        return () => {
            clearTimeout(timer);
            controller.abort();
        };
    }, [words, searched]);

    const choose = (server: Listed) => {
        onPick(server);
        setWords('');
        setResults([]);
    };

    return (
        <div className="space-y-2" data-test="mcp-registry">
            <div className="relative">
                <Search className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground" />
                <Input
                    aria-label="Search the MCP Registry"
                    value={words}
                    onChange={(event) => setWords(event.target.value)}
                    placeholder="Search the MCP Registry: error tracking, calendar, payments…"
                    className="pl-9"
                    autoComplete="off"
                    data-test="mcp-registry-search"
                />
            </div>

            {searched && (
                <div className="overflow-hidden rounded-lg border">
                    {copying ? (
                        <p className="p-3 text-sm text-muted-foreground">
                            Getting the registry's list for the first time. Try
                            again in a minute.
                        </p>
                    ) : results.length === 0 ? (
                        <p className="p-3 text-sm text-muted-foreground">
                            {loading
                                ? 'Searching…'
                                : 'No servers with an address match that.'}
                        </p>
                    ) : (
                        <ul
                            className="max-h-80 divide-y overflow-y-auto"
                            data-test="mcp-registry-results"
                        >
                            {results.map((server) => (
                                <li
                                    key={server.name}
                                    className="flex items-start gap-3 px-3 py-2.5 hover:bg-muted/60"
                                >
                                    {server.icon_url ? (
                                        <img
                                            src={server.icon_url}
                                            alt=""
                                            className="mt-0.5 size-5 shrink-0 rounded"
                                            referrerPolicy="no-referrer"
                                        />
                                    ) : (
                                        <Plug className="mt-0.5 size-4 shrink-0 text-muted-foreground" />
                                    )}
                                    <button
                                        type="button"
                                        onClick={() => choose(server)}
                                        className="min-w-0 flex-1 text-left focus-visible:underline focus-visible:outline-none"
                                        data-test="mcp-registry-result"
                                    >
                                        <span className="block truncate text-sm font-medium">
                                            {server.title}
                                        </span>
                                        {server.description && (
                                            <span className="line-clamp-2 text-xs text-muted-foreground">
                                                {server.description}
                                            </span>
                                        )}
                                        <span className="block truncate text-xs text-muted-foreground">
                                            {new URL(server.url).host}
                                            {server.headers.some(
                                                (header) => header.required,
                                            ) && ' · needs a key'}
                                        </span>
                                    </button>
                                    {server.website_url && (
                                        <a
                                            href={server.website_url}
                                            target="_blank"
                                            rel="noreferrer noopener"
                                            className="shrink-0 text-xs text-muted-foreground underline-offset-2 hover:underline"
                                        >
                                            Website
                                        </a>
                                    )}
                                </li>
                            ))}
                        </ul>
                    )}
                    <p className="border-t bg-muted/40 px-3 py-2 text-xs text-muted-foreground">
                        Listed in the MCP Registry. OneDrop hasn't checked these
                        servers: add only ones you trust.
                    </p>
                </div>
            )}
        </div>
    );
}

McpServers.layout = {
    breadcrumbs: [{ title: 'MCP servers', href: index() }],
};
