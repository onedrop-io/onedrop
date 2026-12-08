import type { CSSProperties, ReactNode } from 'react';
import {
    AbsoluteFill,
    Audio,
    Easing,
    interpolate,
    OffthreadVideo,
    Sequence,
    spring,
    staticFile,
    useCurrentFrame,
    useVideoConfig,
} from 'remotion';
import {
    AMBER,
    Backdrop,
    CREAM,
    DISPLAY,
    INK,
    Mark,
    MUTED,
    ORANGE,
    PEACH,
    useBrandFonts,
} from './brand';
import { MONO, retime, screen, spanStyle } from './terminal';
import type { Cast, Span } from './terminal';

/**
 * "Every worktree, running at its own URL" (RECIPE-011, VIDEO-001): the onedrop command on a real repository, recorded
 * for real by resources/videos/record/worktrees.mjs. The terminal is what each command printed, at its own pace; the
 * browser shows the real addresses, and a worktree waking up is a screen recording. Nothing on screen is drawn: the
 * motion around it is.
 *
 * Storyboard, for developers whose coding agents work in git worktrees. One idea: every worktree gets its own running
 * app at its own URL, with one command and no account.
 *   Hook        "Your agents work in parallel. Your app can't."
 *   Worktrees   `git worktree list`: three agents' worktrees.
 *   Up          `onedrop up` in the main checkout: the whole stack, then its address; the app at that address.
 *   Copy        `onedrop up` in an agent's worktree: a copy of the main checkout's files and data.
 *   Status      `onedrop status`: every worktree's URL, running, asleep or not made yet.
 *   Side        Three worktrees' apps at once, then the fix next to main: each runs its own code on the same data.
 *   Wake        A worktree nobody opened: its address makes its copy, then shows the app.
 *   Test        `onedrop exec -- npm test`: the agent's tests, in its worktree's copy.
 *   Team        `onedrop link`, then `onedrop url`: the same worktree on OneDrop's cloud, for the team.
 *   End         The install command.
 */

export const WORKTREES_FPS = 30;

/** Everything the video says, so each language has its own (resources/videos/translations). */
export type WorktreesWords = {
    hook: [string, string];
    worktrees: string;
    up: string;
    browser: string;
    copy: string;
    status: string;
    side: string;
    compare: string;
    wake: string;
    test: string;
    team: string;
    end: [string, string];
    speed: string;
    labels: { main: string; fix: string; revenue: string; refunds: string };
};

export const WORKTREES_ENGLISH: WorktreesWords = {
    hook: ['Your agents work in parallel.', 'Your app *can’t.*'],
    worktrees: 'Every agent works in its own *worktree.*',
    up: 'One command runs the *whole stack.*',
    browser: 'Your app, at *its own URL.*',
    copy: 'Each worktree gets a copy. *Data included.*',
    status: 'Every worktree, *its own URL.*',
    side: 'All of them running. *Side by side.*',
    compare: 'Check a fix against main, *live.*',
    wake: 'Asleep until *you open it.*',
    test: 'Your agent checks *its own work.*',
    team: 'Need your team? *Link it to OneDrop.*',
    end: ['Every worktree.', 'Running.'],
    speed: 'speed',
    labels: {
        main: 'main',
        fix: 'fix-refunds',
        revenue: 'Revenue',
        refunds: 'refunds left out',
    },
};

export type WorktreesProps = {
    /** The recorded commands, by name (worktrees, up-main, up-fix, status, test, link, url). */
    casts: Record<string, Cast>;
    /** Pictures of the real pages at 2880×1620, in the public folder: main, fix, dark, search. */
    shots: Record<string, string>;
    /** The screen recording of a worktree waking: its file, and when its app showed, in seconds. */
    wake: { src: string; appShownAt: number } | null;
    /** The repository's folder as the terminal shows it, e.g. ~/code/shop. */
    repository: string;
    /** This language's words; English when none. */
    words?: Partial<WorktreesWords> | null;
    music: boolean;
};

const T = {
    terminalIn: 96,
    worktrees: 120,
    up: 245,
    browser: 420,
    cd: 555,
    upFix: 600,
    status: 735,
    side: 880,
    compare: 985,
    wake: 1090,
    test: 1280,
    link: 1430,
    url: 1505,
    end: 1610,
    total: 1780,
};

export const WORKTREES_FRAMES = T.total;

const TYPE = 1.35;
const ROWS = 14;
const LINE = 48;
const FONT = 30;
const ease = Easing.bezier(0.16, 1, 0.3, 1);

type Block = {
    at: number;
    cwd: string;
    command: string;
    cast?: Cast;
    speed?: number;
    clear?: boolean;
};

/** When a typed command's output starts and ends. */
function timing(block: Block) {
    const typed = block.at + Math.ceil(block.command.length * TYPE);
    const out = typed + 7;
    const events = block.cast ? retime(block.cast, block.speed ?? 1) : [];

    return {
        typed,
        out,
        end: out + Math.ceil((events.at(-1)?.[0] ?? 0) * WORKTREES_FPS),
        events,
    };
}

function within(frame: number, from: number, to: number, fade = 10) {
    return interpolate(
        frame,
        [from, from + fade, to - fade, to],
        [0, 1, 1, 0],
        {
            extrapolateLeft: 'clamp',
            extrapolateRight: 'clamp',
        },
    );
}

function tween(frame: number, keys: [number, number][]) {
    return interpolate(
        frame,
        keys.map(([f]) => f),
        keys.map(([, v]) => v),
        { easing: ease, extrapolateLeft: 'clamp', extrapolateRight: 'clamp' },
    );
}

/** A caption's words, with the *starred* part in the brand's orange. */
function tokens(text: string): { word: string; hot: boolean }[] {
    const out: { word: string; hot: boolean }[] = [];
    let hot = false;

    for (const part of text.split(/(\*)/)) {
        if (part === '*') {
            hot = !hot;
            continue;
        }

        for (const word of part.split(/\s+/).filter(Boolean)) {
            out.push({ word, hot });
        }
    }

    return out;
}

function Caption({
    text,
    from,
    to,
    size = 68,
}: {
    text: string;
    from: number;
    to: number;
    size?: number;
}) {
    const frame = useCurrentFrame();
    const { fps } = useVideoConfig();

    if (frame < from || frame > to) {
        return null;
    }

    const out = interpolate(frame, [to - 10, to], [1, 0], {
        extrapolateLeft: 'clamp',
        extrapolateRight: 'clamp',
    });

    return (
        <div
            style={{
                position: 'absolute',
                left: 120,
                right: 120,
                bottom: 70,
                fontFamily: DISPLAY,
                fontWeight: 800,
                fontSize: size,
                letterSpacing: '-0.035em',
                lineHeight: 1.05,
                color: CREAM,
                opacity: out,
                display: 'flex',
                flexWrap: 'wrap',
                gap: `0 ${size * 0.26}px`,
                textShadow: '0 8px 40px rgba(0,0,0,0.6)',
            }}
        >
            {tokens(text).map(({ word, hot }, index) => {
                const rise = spring({
                    frame: frame - from - index * 2.2,
                    fps,
                    config: { damping: 18, stiffness: 140 },
                });

                return (
                    <span
                        key={index}
                        style={{
                            display: 'inline-block',
                            overflow: 'hidden',
                            paddingBottom: size * 0.12,
                        }}
                    >
                        <span
                            style={{
                                display: 'inline-block',
                                transform: `translateY(${(1 - rise) * 110}%)`,
                                color: hot ? PEACH : CREAM,
                            }}
                        >
                            {word}
                        </span>
                    </span>
                );
            })}
        </div>
    );
}

/** A small pill saying the shot plays faster than it happened. */
function Speed({
    rate,
    from,
    to,
    words,
}: {
    rate: number;
    from: number;
    to: number;
    words: WorktreesWords;
}) {
    const frame = useCurrentFrame();
    const shown = within(frame, from, to, 8);

    if (shown === 0 || rate <= 1.05) {
        return null;
    }

    return (
        <div
            style={{
                position: 'absolute',
                right: 120,
                top: 28,
                opacity: shown,
                fontFamily: MONO,
                fontSize: 22,
                color: MUTED,
                padding: '8px 16px',
                borderRadius: 999,
                background: 'rgba(255,255,255,0.06)',
                border: '1px solid rgba(255,255,255,0.1)',
            }}
        >
            {rate.toFixed(rate < 2 ? 1 : 0)}× {words.speed}
        </div>
    );
}

function Chrome({
    title,
    width,
    children,
    style,
}: {
    title: ReactNode;
    width: number;
    children: ReactNode;
    style?: CSSProperties;
}) {
    return (
        <div
            style={{
                width,
                borderRadius: 18,
                overflow: 'hidden',
                background: '#100d0c',
                border: '1px solid rgba(255,255,255,0.10)',
                boxShadow:
                    '0 50px 120px rgba(0,0,0,0.65), 0 0 0 1px rgba(0,0,0,0.4), 0 0 120px rgba(255,77,28,0.10)',
                ...style,
            }}
        >
            <div
                style={{
                    height: 52,
                    display: 'flex',
                    alignItems: 'center',
                    gap: 10,
                    padding: '0 20px',
                    background: 'linear-gradient(#1d1917, #161311)',
                    borderBottom: '1px solid rgba(255,255,255,0.06)',
                }}
            >
                {['#ff5f57', '#febc2e', '#28c840'].map((color) => (
                    <span
                        key={color}
                        style={{
                            width: 14,
                            height: 14,
                            borderRadius: 7,
                            background: color,
                            opacity: 0.9,
                        }}
                    />
                ))}
                <div
                    style={{
                        flex: 1,
                        display: 'flex',
                        justifyContent: 'center',
                        marginRight: 70,
                    }}
                >
                    {title}
                </div>
            </div>
            {children}
        </div>
    );
}

function Url({
    url,
    glow = 0,
    size = 22,
}: {
    url: string;
    glow?: number;
    size?: number;
}) {
    const match = /^(https?:\/\/)([^.]+)(\..*)$/.exec(url);

    return (
        <div
            style={{
                fontFamily: MONO,
                fontSize: size,
                padding: '7px 20px',
                borderRadius: 10,
                background: 'rgba(255,255,255,0.05)',
                border: `1px solid rgba(255,154,92,${0.12 + glow * 0.5})`,
                boxShadow: `0 0 ${glow * 40}px rgba(255,77,28,${glow * 0.45})`,
                color: '#a8a29e',
                whiteSpace: 'nowrap',
            }}
        >
            {match ? (
                <>
                    <span style={{ opacity: 0.6 }}>{match[1]}</span>
                    <span style={{ color: PEACH, fontWeight: 700 }}>
                        {match[2]}
                    </span>
                    <span style={{ color: '#e7e5e4' }}>{match[3]}</span>
                </>
            ) : (
                url
            )}
        </div>
    );
}

/** A browser window showing a real page: a picture of it, or a screen recording. */
function Browser({
    url,
    width,
    shot,
    video,
    glow = 0,
    style,
}: {
    url: string;
    width: number;
    shot?: string;
    video?: { src: string; rate: number; from: number };
    glow?: number;
    style?: CSSProperties;
}) {
    const height = (width * 9) / 16;

    return (
        <Chrome
            title={
                <Url url={url} glow={glow} size={Math.max(16, width / 70)} />
            }
            width={width}
            style={style}
        >
            <div
                style={{
                    width,
                    height,
                    position: 'relative',
                    background: '#fff',
                }}
            >
                {shot ? (
                    <img
                        src={staticFile(shot)}
                        style={{ width, height, display: 'block' }}
                    />
                ) : null}
                {video ? (
                    <Sequence from={video.from} layout="none">
                        <OffthreadVideo
                            src={staticFile(video.src)}
                            playbackRate={video.rate}
                            muted
                            style={{
                                width,
                                height,
                                display: 'block',
                                position: 'absolute',
                                inset: 0,
                            }}
                        />
                    </Sequence>
                ) : null}
            </div>
        </Chrome>
    );
}

function Prompt({
    cwd,
    text,
    cursor,
}: {
    cwd: string;
    text: string;
    cursor: boolean;
}) {
    const frame = useCurrentFrame();

    return (
        <div style={{ height: LINE, whiteSpace: 'pre' }}>
            <span style={{ color: ORANGE, fontWeight: 700 }}>➜ </span>
            <span style={{ color: '#7dd3fc' }}>{cwd} </span>
            <span style={{ color: '#fafaf9' }}>{text}</span>
            {cursor ? (
                <span
                    style={{
                        display: 'inline-block',
                        width: FONT * 0.6,
                        height: FONT * 1.15,
                        verticalAlign: -FONT * 0.22,
                        background: AMBER,
                        opacity: Math.floor(frame / 15) % 2 === 0 ? 0.9 : 0.15,
                    }}
                />
            ) : null}
        </div>
    );
}

function Line({ spans }: { spans: Span[] }) {
    return (
        <div style={{ height: LINE, whiteSpace: 'pre' }}>
            {spans.map((span, index) => (
                <span key={index} style={spanStyle(span.style)}>
                    {span.text}
                </span>
            ))}
        </div>
    );
}

/** The terminal: each block's command typed out, then its recorded output; it scrolls like a real one. */
function Terminal({
    blocks,
    glowLine,
}: {
    blocks: Block[];
    glowLine: { at: number; to: number } | null;
}) {
    const frame = useCurrentFrame();
    const rows: ReactNode[] = [];
    const begun = blocks.filter((block) => frame >= block.at);
    // A block that clears the screen starts it afresh, as `clear` would.
    const cleared = begun.findLastIndex((block) => block.clear);
    const started = cleared > 0 ? begun.slice(cleared) : begun;
    const last = started.at(-1);
    let busy = false;

    for (const block of started) {
        const { typed, out, events } = timing(block);
        const count = Math.min(
            block.command.length,
            Math.floor((frame - block.at) / TYPE),
        );
        const typing = frame < typed + 7;
        rows.push(
            <Prompt
                key={`p${block.at}`}
                cwd={block.cwd}
                text={block.command.slice(0, count)}
                cursor={block === last && typing}
            />,
        );

        if (!typing && block.cast) {
            const elapsed = (frame - out) / WORKTREES_FPS;
            const text = events
                .filter(([at]) => at <= elapsed)
                .map(([, chunk]) => chunk)
                .join('');
            busy = block === last && events.some(([at]) => at > elapsed);

            if (text) {
                screen(text).forEach((spans, index) =>
                    rows.push(
                        <Line key={`o${block.at}-${index}`} spans={spans} />,
                    ),
                );
            }
        }
    }

    if (last && !busy && frame >= timing(last).typed + 7) {
        rows.push(<Prompt key="idle" cwd={last.cwd} text="" cursor />);
    }

    const hidden = Math.max(0, rows.length - ROWS);
    // The line that just printed an address glows for a moment.
    const glow = glowLine ? within(frame, glowLine.at, glowLine.to, 8) : 0;
    const glowRow = rows.length - hidden - 2;

    return (
        <Chrome
            title={
                <span
                    style={{ fontFamily: MONO, fontSize: 18, color: '#78716c' }}
                >
                    shop — zsh
                </span>
            }
            width={1560}
        >
            <div
                style={{
                    position: 'relative',
                    height: ROWS * LINE + 56,
                    padding: '28px 40px',
                    fontFamily: MONO,
                    fontSize: FONT,
                    lineHeight: `${LINE}px`,
                    color: '#d6d3d1',
                    overflow: 'hidden',
                    background:
                        'radial-gradient(ellipse 90% 70% at 30% 0%, #1a1513, #0e0b0a)',
                }}
            >
                {glow > 0 ? (
                    <div
                        style={{
                            position: 'absolute',
                            left: 24,
                            right: 24,
                            top: 28 + glowRow * LINE - 2,
                            height: LINE + 4,
                            borderRadius: 10,
                            background: `rgba(255,77,28,${0.12 * glow})`,
                            boxShadow: `0 0 0 1px rgba(255,154,92,${0.35 * glow}), 0 0 60px rgba(255,77,28,${0.35 * glow})`,
                        }}
                    />
                ) : null}
                <div style={{ position: 'relative' }}>{rows.slice(hidden)}</div>
            </div>
        </Chrome>
    );
}

/** A cast the CLI's own words make, for commands that talk to OneDrop's cloud (not run while recording). */
function said(lines: string[], gap = 0.25): Cast {
    return {
        command: '',
        events: lines.map((line, index) => [index * gap, `${line}\r\n`]),
        exit: 0,
    };
}

const B = '\x1b[1m';
const R = '\x1b[0m';
const BRAND = '\x1b[38;5;33m\x1b[1m◆ onedrop\x1b[0m';
const OK = '\x1b[38;5;10m✓\x1b[39m';
const LINK = (url: string) => `\x1b[38;5;33m\x1b[4m${url}\x1b[0m`;

function Hook({ words }: { words: WorktreesWords }) {
    const frame = useCurrentFrame();
    const { fps } = useVideoConfig();
    const out = interpolate(frame, [80, T.terminalIn], [1, 0], {
        extrapolateLeft: 'clamp',
        extrapolateRight: 'clamp',
    });

    return (
        <AbsoluteFill
            style={{
                justifyContent: 'center',
                padding: '0 160px',
                opacity: out,
            }}
        >
            {words.hook.map((line, row) => (
                <div
                    key={row}
                    style={{
                        display: 'flex',
                        gap: '0 28px',
                        flexWrap: 'wrap',
                        fontFamily: DISPLAY,
                        fontWeight: 800,
                        fontSize: 118,
                        letterSpacing: '-0.045em',
                        lineHeight: 1.04,
                        color: row === 0 ? CREAM : MUTED,
                    }}
                >
                    {tokens(line).map(({ word, hot }, index) => {
                        const rise = spring({
                            frame: frame - 6 - row * 34 - index * 3,
                            fps,
                            config: { damping: 16, stiffness: 120 },
                        });

                        return (
                            <span
                                key={index}
                                style={{
                                    display: 'inline-block',
                                    overflow: 'hidden',
                                    paddingBottom: 12,
                                }}
                            >
                                <span
                                    style={{
                                        display: 'inline-block',
                                        transform: `translateY(${(1 - rise) * 105}%) rotate(${(1 - rise) * 4}deg)`,
                                        color: hot ? ORANGE : undefined,
                                    }}
                                >
                                    {word}
                                </span>
                            </span>
                        );
                    })}
                </div>
            ))}
        </AbsoluteFill>
    );
}

function End({ words }: { words: WorktreesWords }) {
    const frame = useCurrentFrame() - T.end;
    const { fps } = useVideoConfig();
    const pop = spring({
        frame: frame - 4,
        fps,
        config: { damping: 14, stiffness: 110 },
    });
    const command = 'brew install onedrop-io/tap/onedrop';
    const typed = command.slice(0, Math.max(0, Math.floor((frame - 40) / 1.1)));

    return (
        <AbsoluteFill
            style={{
                alignItems: 'center',
                justifyContent: 'center',
                opacity: interpolate(frame, [0, 12], [0, 1], {
                    extrapolateRight: 'clamp',
                }),
            }}
        >
            <div
                style={{
                    transform: `scale(${0.6 + pop * 0.4})`,
                    opacity: pop,
                    marginBottom: 40,
                }}
            >
                <Mark size={132} />
            </div>
            <div
                style={{
                    fontFamily: DISPLAY,
                    fontWeight: 800,
                    fontSize: 110,
                    letterSpacing: '-0.045em',
                    lineHeight: 1,
                    color: CREAM,
                    textAlign: 'center',
                }}
            >
                {words.end[0]}{' '}
                <span style={{ color: ORANGE }}>{words.end[1]}</span>
            </div>
            <div
                style={{
                    marginTop: 56,
                    fontFamily: MONO,
                    fontSize: 34,
                    padding: '20px 34px',
                    borderRadius: 18,
                    background: 'rgba(255,255,255,0.05)',
                    border: '1px solid rgba(255,154,92,0.35)',
                    boxShadow: '0 0 80px rgba(255,77,28,0.25)',
                    color: CREAM,
                    minWidth: 860,
                    opacity: interpolate(frame, [26, 38], [0, 1], {
                        extrapolateLeft: 'clamp',
                        extrapolateRight: 'clamp',
                    }),
                }}
            >
                <span style={{ color: ORANGE }}>$ </span>
                {typed}
                <span
                    style={{
                        display: 'inline-block',
                        width: 18,
                        height: 36,
                        verticalAlign: -6,
                        background: AMBER,
                        opacity: Math.floor(frame / 15) % 2 ? 0.2 : 0.9,
                    }}
                />
            </div>
            <div
                style={{
                    marginTop: 34,
                    fontFamily: DISPLAY,
                    fontWeight: 700,
                    fontSize: 40,
                    color: MUTED,
                    opacity: interpolate(frame, [70, 84], [0, 1], {
                        extrapolateLeft: 'clamp',
                        extrapolateRight: 'clamp',
                    }),
                }}
            >
                onedrop.io/cli
            </div>
        </AbsoluteFill>
    );
}

/** Where the app's Revenue card is on the pictures, in the page's own pixels (1440 wide). */
const REVENUE = {
    main: [40, 170, 442, 105],
    fix: [40, 170, 327, 105],
} as const;

function Callout({
    box,
    width,
    label,
    glow,
}: {
    box: readonly number[];
    width: number;
    label: string;
    glow: number;
}) {
    const scale = width / 1440;
    const [x, y, w, h] = box.map((value) => value * scale);

    return (
        <div
            style={{
                position: 'absolute',
                left: x - 6,
                top: 52 + y - 6,
                width: w + 12,
                height: h + 12,
                borderRadius: 16,
                border: `3px solid rgba(255,77,28,${glow})`,
                boxShadow: `0 0 50px rgba(255,77,28,${0.5 * glow})`,
            }}
        >
            <div
                style={{
                    position: 'absolute',
                    left: 0,
                    top: -50,
                    fontFamily: DISPLAY,
                    fontWeight: 700,
                    fontSize: 26,
                    color: INK,
                    background: ORANGE,
                    padding: '5px 14px',
                    borderRadius: 10,
                    opacity: glow,
                    whiteSpace: 'nowrap',
                }}
            >
                {label}
            </div>
        </div>
    );
}

export function Worktrees({
    casts,
    shots,
    wake,
    repository,
    words: own,
    music,
}: WorktreesProps) {
    useBrandFonts();
    const words = { ...WORKTREES_ENGLISH, ...own };
    const frame = useCurrentFrame();
    const { fps } = useVideoConfig();
    const fix = `${repository}/.worktrees/fix-refunds`;
    const address = (worktree: string) =>
        `http://${worktree}.shop.localhost:7400`;
    const cloud = 'https://wt-482-fix-refunds.onedrop.dev';

    const blocks: Block[] = [
        {
            at: T.worktrees,
            cwd: repository,
            command: 'git worktree list',
            cast: casts.worktrees,
        },
        {
            at: T.up,
            cwd: repository,
            command: 'onedrop up',
            cast: casts['up-main'],
            speed: 1.6,
        },
        { at: T.cd, cwd: repository, command: 'cd .worktrees/fix-refunds' },
        {
            at: T.upFix,
            cwd: fix,
            command: 'onedrop up',
            cast: casts['up-fix'],
            speed: 1.6,
        },
        {
            at: T.status,
            cwd: fix,
            command: 'onedrop status',
            cast: casts.status,
        },
        {
            at: T.test,
            cwd: fix,
            command: 'onedrop exec -- npm test',
            cast: casts.test,
            clear: true,
        },
        {
            at: T.link,
            cwd: fix,
            command: 'onedrop link',
            cast: said([
                BRAND,
                `\x1b[38;5;33m?\x1b[0m ${B}Where should it run?${R} \x1b[2m›\x1b[0m \x1b[38;5;33mOneDrop’s cloud\x1b[0m`,
                `${OK} Linked \x1b[2m${repository}\x1b[0m to ${B}shop${R} \x1b[2m(in OneDrop’s cloud)\x1b[0m`,
            ]),
        },
        {
            at: T.url,
            cwd: fix,
            command: 'onedrop url',
            cast: said([LINK(cloud)]),
        },
    ];
    const upMain = timing(blocks[1]);
    const upFix = timing(blocks[3]);
    const url = timing(blocks[7]);

    // The terminal steps back while a browser is in front of it, and leaves before the end card.
    const browserUp = Math.max(
        within(frame, T.browser, T.cd - 6, 16),
        within(frame, T.side, T.test - 6, 16),
    );
    const termIn = spring({
        frame: frame - T.terminalIn,
        fps,
        config: { damping: 20, stiffness: 90 },
    });
    const termOut = interpolate(frame, [T.end - 14, T.end], [1, 0], {
        extrapolateLeft: 'clamp',
        extrapolateRight: 'clamp',
    });
    // Each address the terminal prints comes out of it, big, for a moment.
    const pops = [
        { at: upMain.end + 4, url: address('main') },
        { at: upFix.end + 4, url: address('fix-refunds') },
        { at: url.end + 4, url: cloud },
    ];
    const pop = Math.max(
        ...pops.map(({ at }) => within(frame, at, at + 62, 12)),
    );

    const wakeRate = wake ? Math.max(1, wake.appShownAt / 3.6) : 1;
    // The starting page's few words, close up, until the app shows.
    const appShows =
        T.wake +
        Math.round(((wake?.appShownAt ?? 0) / wakeRate) * WORKTREES_FPS);
    const wakeZoom = wake
        ? tween(frame, [
              [T.wake + 12, 1],
              [T.wake + 34, 1.6],
              [appShows - 4, 1.6],
              [appShows + 16, 1],
          ])
        : 1;

    return (
        <AbsoluteFill style={{ background: INK }}>
            <Backdrop frame={frame} />
            {music ? (
                <Audio
                    src={staticFile('music.mp3')}
                    volume={(f) =>
                        interpolate(
                            f,
                            [0, 20, T.total - 45, T.total],
                            [0, 0.9, 0.9, 0],
                            {
                                extrapolateLeft: 'clamp',
                                extrapolateRight: 'clamp',
                            },
                        )
                    }
                />
            ) : null}

            {frame < T.terminalIn + 4 ? <Hook words={words} /> : null}

            {frame >= T.terminalIn && frame < T.end ? (
                <AbsoluteFill
                    style={{
                        perspective: 2400,
                        alignItems: 'center',
                        paddingTop: 54,
                    }}
                >
                    <div
                        style={{
                            transformOrigin: '50% 80%',
                            transform: `translateY(${(1 - termIn) * 500}px) rotateX(${(1 - termIn) * 28 + 4 - browserUp * 4}deg) scale(${0.86 + termIn * 0.06 - browserUp * 0.1 - pop * 0.04})`,
                            opacity:
                                termIn *
                                termOut *
                                (1 - browserUp * 0.65 - pop * 0.35),
                            filter:
                                browserUp + pop > 0
                                    ? `blur(${browserUp * 8 + pop * 3}px)`
                                    : undefined,
                        }}
                    >
                        <Terminal
                            blocks={blocks}
                            glowLine={
                                frame < upMain.end + 90
                                    ? { at: upMain.end, to: upMain.end + 80 }
                                    : frame < upFix.end + 90
                                      ? { at: upFix.end, to: upFix.end + 80 }
                                      : { at: url.end, to: url.end + 80 }
                            }
                        />
                    </div>
                </AbsoluteFill>
            ) : null}

            {pops.map(({ at, url: popped }) => (
                <UrlPop key={at} url={popped} from={at} to={at + 62} />
            ))}

            {/* The main checkout's app at its address. */}
            <Window from={T.browser} to={T.cd - 6}>
                {(enter) => (
                    <div
                        style={{
                            transform: `translateX(${(1 - enter) * 700}px) rotateY(${(1 - enter) * -18}deg)`,
                        }}
                    >
                        <Browser
                            url={address('main')}
                            width={1400}
                            shot={shots.main}
                            glow={within(
                                frame,
                                T.browser + 14,
                                T.browser + 70,
                                12,
                            )}
                        />
                    </div>
                )}
            </Window>

            {/* Three worktrees at once, then the fix beside main. */}
            <Window from={T.side} to={T.wake}>
                {() => {
                    const fan = spring({
                        frame: frame - T.side,
                        fps,
                        config: { damping: 18, stiffness: 80 },
                    });
                    const pair = spring({
                        frame: frame - T.compare,
                        fps,
                        config: { damping: 20, stiffness: 90 },
                    });
                    const windows = [
                        {
                            name: 'dark-mode',
                            shot: shots.dark,
                            x: -560,
                            z: -260,
                            r: 26,
                        },
                        { name: 'main', shot: shots.main, x: 0, z: -80, r: 0 },
                        {
                            name: 'fix-refunds',
                            shot: shots.fix,
                            x: 560,
                            z: -260,
                            r: -26,
                        },
                    ];
                    // In pairs: main to the left, the fix to the right, dark mode gone.
                    const target = {
                        'dark-mode': { x: -1400, z: -600, r: 30 },
                        main: { x: -430, z: 0, r: 0 },
                        'fix-refunds': { x: 430, z: 0, r: 0 },
                    } as const;

                    return (
                        <AbsoluteFill
                            style={{
                                perspective: 2200,
                                alignItems: 'center',
                                justifyContent: 'center',
                                paddingBottom: 120,
                                transformOrigin: '50% 12%',
                                transform: `scale(${tween(frame, [
                                    [T.compare + 30, 1],
                                    [T.compare + 56, 1.07],
                                ])})`,
                            }}
                        >
                            {windows.map((window, index) => {
                                const to =
                                    target[window.name as keyof typeof target];
                                const x = interpolate(
                                    pair,
                                    [0, 1],
                                    [window.x * fan, to.x],
                                );
                                const z = interpolate(
                                    pair,
                                    [0, 1],
                                    [window.z * fan - (1 - fan) * 400, to.z],
                                );
                                const r = interpolate(
                                    pair,
                                    [0, 1],
                                    [window.r * fan, to.r],
                                );
                                const width = interpolate(
                                    pair,
                                    [0, 1],
                                    [1040, 840],
                                );
                                const lit =
                                    window.name === 'dark-mode'
                                        ? 0
                                        : within(
                                              frame,
                                              T.compare + 26,
                                              T.wake - 4,
                                              10,
                                          );

                                return (
                                    <div
                                        key={window.name}
                                        style={{
                                            position: 'absolute',
                                            transform: `translate3d(${x}px, ${(1 - fan) * 200}px, ${z}px) rotateY(${r}deg)`,
                                            opacity:
                                                interpolate(
                                                    fan,
                                                    [0, 0.3],
                                                    [0, 1],
                                                ) *
                                                (window.name === 'dark-mode'
                                                    ? 1 - pair
                                                    : 1),
                                            zIndex: index === 1 ? 2 : 1,
                                        }}
                                    >
                                        <div style={{ position: 'relative' }}>
                                            <Browser
                                                url={address(window.name)}
                                                width={width}
                                                shot={window.shot}
                                                glow={lit * 0.6}
                                            />
                                            {window.name !== 'dark-mode' ? (
                                                <Callout
                                                    box={
                                                        window.name === 'main'
                                                            ? REVENUE.main
                                                            : REVENUE.fix
                                                    }
                                                    width={width}
                                                    label={
                                                        window.name === 'main'
                                                            ? `${words.labels.main} · ${words.labels.revenue}`
                                                            : `${words.labels.fix} · ${words.labels.refunds}`
                                                    }
                                                    glow={lit}
                                                />
                                            ) : null}
                                        </div>
                                    </div>
                                );
                            })}
                        </AbsoluteFill>
                    );
                }}
            </Window>

            {/* A worktree nobody opened yet wakes up: the real recording. */}
            <Window from={T.wake} to={T.test - 6}>
                {(enter) => (
                    <div
                        style={{
                            transform: `scale(${(0.9 + enter * 0.1) * wakeZoom})`,
                            transformOrigin: '50% 40%',
                        }}
                    >
                        <Browser
                            url={address('order-search')}
                            width={1400}
                            shot={wake ? undefined : shots.search}
                            video={
                                wake
                                    ? {
                                          src: wake.src,
                                          rate: wakeRate,
                                          from: T.wake,
                                      }
                                    : undefined
                            }
                            glow={within(frame, T.wake + 10, T.wake + 60, 10)}
                        />
                    </div>
                )}
            </Window>

            {/* Captions sit on a soft shade, so they read over any window. */}
            <AbsoluteFill
                style={{
                    background:
                        'linear-gradient(transparent 68%, rgba(10,8,7,0.82) 88%, rgba(10,8,7,0.92))',
                    opacity: frame >= T.terminalIn && frame < T.end ? 1 : 0,
                }}
            />
            <Caption text={words.worktrees} from={T.worktrees} to={T.up - 6} />
            <Caption text={words.up} from={T.up} to={T.browser - 4} />
            <Caption text={words.browser} from={T.browser + 6} to={T.cd - 6} />
            <Caption text={words.copy} from={T.cd} to={T.status - 4} />
            <Caption text={words.status} from={T.status} to={T.side - 4} />
            <Caption text={words.side} from={T.side + 6} to={T.compare - 2} />
            <Caption
                text={words.compare}
                from={T.compare + 4}
                to={T.wake - 4}
            />
            <Caption text={words.wake} from={T.wake + 6} to={T.test - 6} />
            <Caption text={words.test} from={T.test} to={T.link - 4} />
            <Caption text={words.team} from={T.link} to={T.end - 4} />
            <Speed
                rate={1.6}
                from={upMain.out}
                to={upMain.end + 10}
                words={words}
            />
            <Speed
                rate={1.6}
                from={upFix.out}
                to={upFix.end + 10}
                words={words}
            />
            <Speed
                rate={wakeRate}
                from={T.wake + 8}
                to={T.test - 10}
                words={words}
            />

            {frame >= T.end ? <End words={words} /> : null}
            <Grain frame={frame} />
        </AbsoluteFill>
    );
}

/** An address the terminal just printed, held up big. */
function UrlPop({ url, from, to }: { url: string; from: number; to: number }) {
    const frame = useCurrentFrame();
    const { fps } = useVideoConfig();

    if (frame < from || frame >= to) {
        return null;
    }

    const rise = spring({
        frame: frame - from,
        fps,
        config: { damping: 15, stiffness: 130 },
    });
    const leave = interpolate(frame, [to - 10, to], [1, 0], {
        extrapolateLeft: 'clamp',
        extrapolateRight: 'clamp',
    });

    return (
        <AbsoluteFill
            style={{
                alignItems: 'center',
                justifyContent: 'center',
                paddingBottom: 120,
            }}
        >
            <div
                style={{
                    transform: `translateY(${(1 - rise) * 60}px) scale(${0.8 + rise * 0.2})`,
                    opacity: Math.min(1, rise * 1.5) * leave,
                    padding: '30px 54px',
                    borderRadius: 28,
                    background:
                        'linear-gradient(180deg, rgba(40,26,20,0.92), rgba(18,13,11,0.92))',
                    border: '1px solid rgba(255,154,92,0.45)',
                    boxShadow:
                        '0 40px 120px rgba(0,0,0,0.6), 0 0 140px rgba(255,77,28,0.35)',
                    display: 'flex',
                    alignItems: 'center',
                    gap: 26,
                }}
            >
                <span
                    style={{
                        width: 20,
                        height: 20,
                        borderRadius: 10,
                        background: '#4ade80',
                        boxShadow: '0 0 24px #4ade80',
                    }}
                />
                <Url url={url} size={54} glow={0} />
            </div>
        </AbsoluteFill>
    );
}

/** A window that comes in and goes out with the camera; `children` gets how far it has come in. */
function Window({
    from,
    to,
    children,
}: {
    from: number;
    to: number;
    children: (enter: number) => ReactNode;
}) {
    const frame = useCurrentFrame();
    const { fps } = useVideoConfig();

    if (frame < from || frame >= to) {
        return null;
    }

    const enter = spring({
        frame: frame - from,
        fps,
        config: { damping: 20, stiffness: 100 },
    });
    const leave = interpolate(frame, [to - 12, to], [1, 0], {
        extrapolateLeft: 'clamp',
        extrapolateRight: 'clamp',
    });

    return (
        <AbsoluteFill
            style={{
                perspective: 2200,
                alignItems: 'center',
                justifyContent: 'center',
                paddingBottom: 130,
                opacity: Math.min(1, enter * 1.6) * leave,
            }}
        >
            {children(enter)}
        </AbsoluteFill>
    );
}

/** A little film grain, so the flat dark doesn't band. */
function Grain({ frame }: { frame: number }) {
    return (
        <AbsoluteFill
            style={{
                pointerEvents: 'none',
                opacity: 0.06,
                mixBlendMode: 'overlay',
            }}
        >
            <svg width="100%" height="100%">
                <filter id="grain">
                    <feTurbulence
                        type="fractalNoise"
                        baseFrequency="0.9"
                        numOctaves="2"
                        seed={frame % 6}
                    />
                </filter>
                <rect width="100%" height="100%" filter="url(#grain)" />
            </svg>
        </AbsoluteFill>
    );
}
