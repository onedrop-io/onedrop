import { Head, Link, usePage } from '@inertiajs/react';
import { ArrowRight, BookOpen } from 'lucide-react';
import type { KeyboardEvent } from 'react';
import { useEffect, useRef, useState } from 'react';
import { InstallCommand } from '@/components/home/install-command';
import { useMarketingBackground } from '@/components/home/recipes';
import { SiteFooter } from '@/components/home/site-footer';
import { SiteHeader } from '@/components/home/site-header';
import { LOCAL_WORKTREES_DOCS_URL } from '@/lib/links';
import { show } from '@/routes/recipes';

const INSTALLS = [
    {
        id: 'brew',
        label: 'Homebrew',
        command: 'brew install onedrop-io/tap/onedrop',
        note: 'macOS, and Linux on x86_64.',
    },
    {
        id: 'curl',
        label: 'Shell',
        command: 'curl -fsSL https://onedrop.io/cli | sh',
        note: 'macOS and Linux, without Homebrew.',
    },
    {
        id: 'windows',
        label: 'Windows',
        command: 'irm https://onedrop.io/cli.ps1 | iex',
        note: 'In PowerShell.',
    },
];

/** A line in a step's terminal: what you type, or what onedrop prints back. */
type Line = { type: 'command' | 'output'; text: string };

const STEPS: { title: string; body: string; lines: Line[] }[] = [
    {
        title: 'Install the command',
        body: 'With Homebrew, or the script above. You don’t sign in, and nothing leaves your computer.',
        lines: [
            { type: 'command', text: 'brew install onedrop-io/tap/onedrop' },
        ],
    },
    {
        title: 'Start your main checkout',
        body: 'onedrop starts your app the usual way for its kind: Node, Rails, Laravel, Django, Go, Rust, Phoenix, Docker Compose and more. Every new worktree starts as a copy of it, its database included. An app that needs special steps gets a .onedrop/dev script, which your coding agent writes.',
        lines: [
            { type: 'command', text: 'cd ~/code/shop' },
            { type: 'command', text: 'onedrop up' },
            {
                type: 'output',
                text: '✓ main is at http://main.shop.localhost:7400',
            },
            {
                type: 'output',
                text: "› Started with npm run dev (package.json's dev script)",
            },
        ],
    },
    {
        title: 'Open any worktree’s URL',
        body: 'Every worktree has one, even those your agents make later. Opening a new one copies the main checkout’s files and data in seconds. Copies sleep 30 seconds after you stop using them and wake on the next visit.',
        lines: [
            { type: 'command', text: 'onedrop status' },
            {
                type: 'output',
                text: '● main      running  http://main.shop.localhost:7400',
            },
            {
                type: 'output',
                text: '● fix-cart  asleep   http://fix-cart.shop.localhost:7400',
            },
        ],
    },
    {
        title: 'Let your agent check its own work',
        body: 'In its worktree, your agent runs tests, migrations and scripts in that worktree’s own copy of the app, without touching anyone else’s.',
        lines: [{ type: 'command', text: 'onedrop exec -- npm test' }],
    },
];

const WORKTREES = ['fix-cart', 'dark-mode', 'new-checkout', 'main'];

/**
 * The worktree's name in a URL, typed out and swapped for the next one, so the hero shows that every worktree has
 * its own. Holds still on the first name when the visitor asks for less motion.
 */
function useCyclingWorktree(): string {
    const [text, setText] = useState(WORKTREES[0]);

    useEffect(() => {
        if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
            return;
        }

        let index = 0;
        let length = WORKTREES[0].length;
        let deleting = false;
        let timer: number;

        const tick = () => {
            const word = WORKTREES[index];

            if (!deleting && length === word.length) {
                deleting = true;
                timer = window.setTimeout(tick, 2400);

                return;
            }

            if (deleting && length === 0) {
                deleting = false;
                index = (index + 1) % WORKTREES.length;
                timer = window.setTimeout(tick, 260);

                return;
            }

            length += deleting ? -1 : 1;
            setText(WORKTREES[index].slice(0, length));
            timer = window.setTimeout(tick, deleting ? 40 : 85);
        };

        timer = window.setTimeout(tick, 2400);

        return () => window.clearTimeout(timer);
    }, []);

    return text;
}

/** The install commands, one tab each, with the copy button the home page uses. */
function InstallTabs() {
    const [selectedId, setSelectedId] = useState(INSTALLS[0].id);
    const tabRefs = useRef<Array<HTMLButtonElement | null>>([]);
    const selected =
        INSTALLS.find((install) => install.id === selectedId) ?? INSTALLS[0];

    const moveFocus = (event: KeyboardEvent, index: number) => {
        const step =
            event.key === 'ArrowRight' ? 1 : event.key === 'ArrowLeft' ? -1 : 0;

        if (step === 0) {
            return;
        }

        event.preventDefault();
        const next = (index + step + INSTALLS.length) % INSTALLS.length;
        setSelectedId(INSTALLS[next].id);
        tabRefs.current[next]?.focus();
    };

    return (
        <div className="min-w-0 rounded-2xl bg-[#151110] p-2 ring-1 ring-[#2A2320]">
            <div
                role="tablist"
                aria-label="How to install"
                className="flex gap-1 overflow-x-auto"
            >
                {INSTALLS.map((install, index) => {
                    const isSelected = install.id === selected.id;

                    return (
                        <button
                            key={install.id}
                            ref={(element) => {
                                tabRefs.current[index] = element;
                            }}
                            type="button"
                            role="tab"
                            id={`cli-install-tab-${install.id}`}
                            aria-selected={isSelected}
                            aria-controls="cli-install-panel"
                            tabIndex={isSelected ? 0 : -1}
                            onClick={() => setSelectedId(install.id)}
                            onKeyDown={(event) => moveFocus(event, index)}
                            data-test={`cli-install-tab-${install.id}`}
                            className={`shrink-0 rounded-lg px-3.5 py-2 text-sm font-medium whitespace-nowrap transition-colors focus-visible:ring-2 focus-visible:ring-[#FF9A5C] focus-visible:outline-none ${isSelected ? 'bg-[#2A2320] text-white' : 'text-[#B3A69C] hover:text-white'}`}
                        >
                            {install.label}
                        </button>
                    );
                })}
            </div>
            <div
                id="cli-install-panel"
                role="tabpanel"
                aria-labelledby={`cli-install-tab-${selected.id}`}
                className="px-1 pt-3 pb-1"
            >
                <InstallCommand
                    command={selected.command}
                    name="cli-install-command"
                />
                <p className="mt-3 px-2 text-sm text-[#7D7068]">
                    {selected.note}
                </p>
            </div>
        </div>
    );
}

/** A step's commands and what they print, as a small terminal. */
function Terminal({ lines }: { lines: Line[] }) {
    return (
        <pre className="overflow-x-auto rounded-xl bg-[#100D0C] px-4 py-4 font-mono text-xs leading-7 ring-1 ring-white/[0.07] sm:p-5 sm:text-sm">
            <code>
                {lines.map((line, index) => (
                    <span key={index} className="block whitespace-pre">
                        {line.type === 'command' ? (
                            <>
                                <span
                                    aria-hidden="true"
                                    className="text-[#FF7A45]"
                                >
                                    ${' '}
                                </span>
                                <span className="text-[#F5EFEA]">
                                    {line.text}
                                </span>
                            </>
                        ) : (
                            <span className="text-[#8C7F76]">{line.text}</span>
                        )}
                    </span>
                ))}
            </code>
        </pre>
    );
}

/**
 * The `onedrop` command's page (HOME-008), at the address people paste into a terminal: browsers get this page, curl
 * gets the install script. Install it, the four steps, the recipe's video (RECIPE-011) and OneDrop's cloud.
 */
export default function CliPage({
    video,
    poster,
    recipe,
}: {
    /** RECIPE-011's video and poster, or null until it's published. */
    video: string | null;
    poster: string | null;
    recipe: string | null;
}) {
    const { auth } = usePage().props;
    useMarketingBackground();
    const worktree = useCyclingWorktree();

    return (
        <>
            <Head title="The onedrop CLI" />

            <div className="min-h-screen overflow-x-clip bg-[#0A0807] font-sans text-[#F5EFEA] antialiased [color-scheme:dark]">
                <SiteHeader isLoggedIn={Boolean(auth.user)} />

                <main>
                    <section className="relative">
                        <div
                            aria-hidden="true"
                            className="pointer-events-none absolute inset-x-0 -top-40 h-[620px] bg-[radial-gradient(45%_55%_at_30%_0%,rgba(255,77,28,0.22),transparent_70%)]"
                        />
                        <div className="relative mx-auto max-w-6xl px-6 pt-14 pb-16 md:pt-24">
                            <h1
                                className="max-w-5xl font-display text-[2.6rem] leading-[0.98] font-extrabold tracking-[-0.04em] text-balance sm:text-6xl lg:text-[5.25rem]"
                                data-test="cli-title"
                            >
                                Every worktree, running at its own URL.
                            </h1>
                            <div className="mt-8 grid gap-10 lg:mt-12 lg:grid-cols-2 lg:gap-16">
                                <div>
                                    <p className="max-w-xl text-lg leading-relaxed text-[#B3A69C] sm:text-xl">
                                        Your coding agents each work in their
                                        own git worktree. onedrop gives every
                                        one its own copy of your whole app,
                                        database and services included, in your
                                        computer’s Docker. No account needed.
                                    </p>
                                    <p
                                        className="mt-8 inline-flex max-w-full items-center gap-3 rounded-full bg-white/[0.04] py-2 pr-5 pl-3 font-mono text-[13px] ring-1 ring-white/10 sm:text-[15px]"
                                        aria-label="Each worktree's URL, like http://fix-cart.shop.localhost:7400"
                                    >
                                        <span
                                            aria-hidden="true"
                                            className="size-2 shrink-0 rounded-full bg-[#3DDC84] shadow-[0_0_10px_#3DDC84]"
                                        />
                                        <span
                                            aria-hidden="true"
                                            className="truncate"
                                        >
                                            <span className="text-[#7D7068]">
                                                http://
                                            </span>
                                            <span className="text-[#FF9A5C]">
                                                {worktree}
                                            </span>
                                            <span className="mx-px inline-block h-[1.1em] w-[2px] animate-cursor-blink bg-[#FF9A5C] align-[-0.2em] motion-reduce:animate-none" />
                                            <span className="text-[#D9CFC7]">
                                                .shop.localhost:7400
                                            </span>
                                        </span>
                                    </p>
                                </div>

                                <div className="min-w-0">
                                    <InstallTabs />
                                    <p className="mt-4 px-1 text-sm leading-relaxed text-[#7D7068]">
                                        Needs Docker (Docker Desktop, OrbStack,
                                        Colima or Docker Engine) and a git
                                        repository.
                                    </p>
                                </div>
                            </div>
                        </div>
                    </section>

                    <section className="relative px-4 pb-24 sm:px-6">
                        <div
                            aria-hidden="true"
                            className="pointer-events-none absolute inset-x-0 top-1/4 mx-auto h-2/3 max-w-4xl bg-[radial-gradient(50%_50%_at_50%_50%,rgba(255,77,28,0.16),transparent_70%)] blur-2xl"
                        />
                        <a
                            href="/images/cli/terminal.png"
                            className="relative mx-auto block max-w-[880px] rounded-2xl focus-visible:ring-2 focus-visible:ring-[#FF9A5C] focus-visible:outline-none"
                            data-test="cli-screenshot"
                        >
                            <img
                                src="/images/cli/terminal.png"
                                width={1976}
                                height={2126}
                                alt="A terminal running onedrop up, which puts the main checkout at http://main.shop.localhost:7400; onedrop status, listing four worktrees of the shop repository, each at its own URL, running or asleep; then onedrop login and onedrop link, which move the repository to OneDrop’s cloud, after which onedrop url prints https://wt-482-fix-cart.onedrop.dev and onedrop status lists each worktree’s onedrop.dev URL."
                                className="w-full rounded-2xl shadow-[0_50px_140px_rgba(0,0,0,0.65)] ring-1 ring-white/10"
                            />
                        </a>
                    </section>

                    <section className="border-t border-[#2A2320]">
                        <div className="mx-auto max-w-6xl px-6 py-24">
                            <h2 className="max-w-2xl font-display text-3xl font-bold tracking-[-0.025em] text-balance sm:text-5xl">
                                From one command to every worktree running
                            </h2>
                            <ol className="mt-14" data-test="cli-steps">
                                {STEPS.map((step, index) => (
                                    <li
                                        key={step.title}
                                        className="grid gap-6 border-t border-[#2A2320] py-10 lg:grid-cols-[minmax(0,5fr)_minmax(0,7fr)] lg:gap-16"
                                    >
                                        <div className="flex gap-5">
                                            <span className="font-display text-4xl leading-none font-extrabold text-[#FF4D1C] tabular-nums">
                                                {index + 1}
                                            </span>
                                            <div>
                                                <h3 className="font-display text-xl font-bold sm:text-2xl">
                                                    {step.title}
                                                </h3>
                                                <p className="mt-3 leading-relaxed text-[#B3A69C]">
                                                    {step.body}
                                                </p>
                                            </div>
                                        </div>
                                        <div className="min-w-0 self-center">
                                            <Terminal lines={step.lines} />
                                        </div>
                                    </li>
                                ))}
                            </ol>
                        </div>
                    </section>

                    {video && (
                        <section className="bg-[#120E0C]">
                            <div className="mx-auto max-w-5xl px-6 py-24">
                                <div className="flex flex-wrap items-end justify-between gap-4">
                                    <h2 className="font-display text-3xl font-bold tracking-[-0.025em] sm:text-4xl">
                                        Watch it in under a minute
                                    </h2>
                                    {recipe && (
                                        <Link
                                            href={show({ recipe })}
                                            className="inline-flex items-center gap-1.5 text-sm font-medium text-[#B3A69C] hover:text-white"
                                        >
                                            The recipe, step by step
                                            <ArrowRight
                                                aria-hidden="true"
                                                className="size-3.5"
                                            />
                                        </Link>
                                    )}
                                </div>
                                <video
                                    src={video}
                                    poster={poster ?? undefined}
                                    controls
                                    playsInline
                                    preload="metadata"
                                    className="mt-8 aspect-video w-full rounded-2xl bg-black shadow-[0_40px_120px_rgba(0,0,0,0.6)] ring-1 ring-white/10"
                                    data-test="cli-video"
                                />
                            </div>
                        </section>
                    )}

                    <section className="border-t border-[#2A2320]">
                        <div className="mx-auto grid max-w-6xl gap-12 px-6 py-24 lg:grid-cols-2 lg:items-center lg:gap-20">
                            <div>
                                <h2 className="font-display text-3xl font-bold tracking-[-0.025em] text-balance sm:text-4xl">
                                    On OneDrop’s cloud when your team needs it
                                </h2>
                                <p className="mt-5 text-lg leading-relaxed text-[#B3A69C]">
                                    Sign in and link the repository, and its
                                    worktrees run on OneDrop instead, each at an
                                    address anyone on the project can open. The
                                    same commands keep working.
                                </p>
                            </div>
                            <div
                                className="min-w-0 rounded-2xl bg-[#151110] p-6 ring-1 ring-[#2A2320] sm:p-8"
                                data-test="cli-cloud"
                            >
                                <p className="text-sm text-[#7D7068]">
                                    On your computer
                                </p>
                                <p className="mt-2 font-mono text-[13px] break-all text-[#D9CFC7] sm:text-base">
                                    http://fix-cart.shop.localhost:7400
                                </p>
                                <div className="my-6 ml-1 border-l border-dashed border-[#FF4D1C]/50 py-1 pl-6">
                                    <p className="font-mono text-sm leading-7">
                                        <span
                                            aria-hidden="true"
                                            className="text-[#FF7A45]"
                                        >
                                            ${' '}
                                        </span>
                                        onedrop login
                                    </p>
                                    <p className="font-mono text-sm leading-7">
                                        <span
                                            aria-hidden="true"
                                            className="text-[#FF7A45]"
                                        >
                                            ${' '}
                                        </span>
                                        onedrop link
                                    </p>
                                </div>
                                <p className="text-sm text-[#7D7068]">
                                    On OneDrop’s cloud, for your team
                                </p>
                                <p className="mt-2 font-mono text-[13px] break-all text-[#FF9A5C] sm:text-base">
                                    https://wt-482-fix-cart.onedrop.dev
                                </p>
                            </div>
                        </div>
                    </section>

                    <section className="relative overflow-hidden border-t border-[#2A2320]">
                        <div
                            aria-hidden="true"
                            className="pointer-events-none absolute inset-x-0 -bottom-48 h-[420px] bg-[radial-gradient(45%_60%_at_50%_100%,rgba(255,77,28,0.2),transparent_70%)]"
                        />
                        <div className="relative mx-auto max-w-2xl px-6 py-28 text-center">
                            <h2 className="font-display text-3xl font-bold tracking-[-0.025em] text-balance sm:text-5xl">
                                Try it on your repository
                            </h2>
                            <div className="mt-10 text-left">
                                <InstallCommand
                                    command={INSTALLS[0].command}
                                    name="cli-install-command-again"
                                />
                            </div>
                            <a
                                href={LOCAL_WORKTREES_DOCS_URL}
                                className="mt-8 inline-flex items-center gap-2 rounded-xl bg-[#FF4D1C] px-6 py-3.5 font-semibold text-[#0A0807] hover:bg-[#FF6A3D] focus-visible:ring-2 focus-visible:ring-[#FF9A5C] focus-visible:outline-none"
                                data-test="cli-guide"
                            >
                                <BookOpen
                                    aria-hidden="true"
                                    className="size-4"
                                />
                                Read the full guide
                            </a>
                        </div>
                    </section>
                </main>

                <SiteFooter />
            </div>
        </>
    );
}
