import type { CSSProperties, ReactNode } from 'react';
import { AbsoluteFill, Img, staticFile } from 'remotion';
import {
    AMBER,
    BODY,
    CREAM,
    DISPLAY,
    INK,
    MUTED,
    Mark,
    useBrandFonts,
} from './brand';

/**
 * A recipe video's poster (VIDEO-001): the picture on its card and before it plays, designed to sell its one idea at a
 * glance, small on the Recipes page with a play button over its middle. A big headline on the left, and on the right
 * crops of the frames its video recorded from the real app (tests/Browser/Videos), never drawn screens. Each video's
 * design is in POSTERS, by its name; render.mjs renders it as `<name>.jpg`.
 */
export const POSTER_WIDTH = 1920;
export const POSTER_HEIGHT = 1080;

/** Recorded frames are 2× a 1440×810 page, or 3× a 390-wide phone; crops are in those page pixels. */
type Crop = [x: number, y: number, width: number, height: number];

function Shot({
    frame,
    crop: [x, y, w, h],
    width,
    phone = false,
    style,
}: {
    frame: string;
    crop: Crop;
    width: number;
    phone?: boolean;
    style?: CSSProperties;
}) {
    const scale = width / w;

    return (
        <div
            style={{
                position: 'relative',
                width,
                height: h * scale,
                overflow: 'hidden',
                ...style,
            }}
        >
            <Img
                src={staticFile(
                    frame.includes('/') ? frame : `frames/${frame}.png`,
                )}
                style={{
                    position: 'absolute',
                    left: -x * scale,
                    top: -y * scale,
                    width: (phone ? 390 : 1440) * scale,
                    maxWidth: 'none',
                }}
            />
        </div>
    );
}

/** Placed absolutely, turned a little, with a deep shadow. */
function Place({
    left,
    top,
    rotate = 0,
    z,
    children,
}: {
    left: number;
    top: number;
    rotate?: number;
    z?: number;
    children: ReactNode;
}) {
    return (
        <div
            style={{
                position: 'absolute',
                left,
                top,
                zIndex: z,
                transform: `rotate(${rotate}deg)`,
                filter: 'drop-shadow(0 40px 60px rgba(0,0,0,0.55))',
            }}
        >
            {children}
        </div>
    );
}

/** A browser window around a crop, its address in the bar. */
function Window({
    address,
    children,
    light = false,
}: {
    address?: string;
    children: ReactNode;
    light?: boolean;
}) {
    return (
        <div
            style={{
                borderRadius: 22,
                overflow: 'hidden',
                background: light ? '#F3F1EE' : '#1C1B1A',
                boxShadow: '0 0 0 1.5px rgba(255,255,255,0.14)',
            }}
        >
            <div
                style={{
                    height: 50,
                    display: 'flex',
                    alignItems: 'center',
                    gap: 10,
                    padding: '0 20px',
                    background: light ? '#E6E2DD' : '#262422',
                }}
            >
                {['#FF5F57', '#FEBC2E', '#28C840'].map((color) => (
                    <span
                        key={color}
                        style={{
                            width: 13,
                            height: 13,
                            borderRadius: 7,
                            background: color,
                        }}
                    />
                ))}
                {address && (
                    <span
                        style={{
                            marginLeft: 16,
                            flex: 1,
                            height: 32,
                            borderRadius: 16,
                            display: 'flex',
                            alignItems: 'center',
                            padding: '0 16px',
                            fontSize: 19,
                            color: light ? '#57534E' : '#C9BFB7',
                            background: light ? '#F6F4F1' : '#151413',
                        }}
                    >
                        {address}
                    </span>
                )}
            </div>
            {children}
        </div>
    );
}

/** A phone around a crop of a phone frame. */
function Phone({
    frame,
    width,
    height,
}: {
    frame: string;
    width: number;
    height: number;
}) {
    const inner = width - 24;

    return (
        <div
            style={{
                width,
                padding: 12,
                borderRadius: 54,
                background: '#0C0B0B',
                boxShadow:
                    '0 0 0 2px rgba(255,255,255,0.16), inset 0 0 0 2px #2A2826',
            }}
        >
            <div
                style={{
                    position: 'relative',
                    borderRadius: 42,
                    overflow: 'hidden',
                }}
            >
                <Shot
                    frame={frame}
                    crop={[0, 0, 390, (390 * (height - 24)) / inner]}
                    width={inner}
                    phone
                />
                <span
                    style={{
                        position: 'absolute',
                        top: 12,
                        left: '50%',
                        width: 96,
                        height: 28,
                        marginLeft: -48,
                        borderRadius: 14,
                        background: '#0C0B0B',
                    }}
                />
            </div>
        </div>
    );
}

/** A round label: a live address, a price, an account. */
function Pill({
    children,
    dot,
    color = CREAM,
    background = 'rgba(20,18,17,0.92)',
    size = 30,
    style,
}: {
    children: ReactNode;
    dot?: string;
    color?: string;
    background?: string;
    size?: number;
    style?: CSSProperties;
}) {
    return (
        <div
            style={{
                display: 'inline-flex',
                alignItems: 'center',
                gap: size * 0.45,
                padding: `${size * 0.42}px ${size * 0.8}px`,
                borderRadius: 999,
                fontSize: size,
                fontWeight: 600,
                letterSpacing: '-0.01em',
                color,
                background,
                boxShadow:
                    '0 0 0 1.5px rgba(255,255,255,0.14), 0 24px 50px rgba(0,0,0,0.5)',
                whiteSpace: 'nowrap',
                ...style,
            }}
        >
            {dot && (
                <span
                    style={{
                        width: size * 0.5,
                        height: size * 0.5,
                        borderRadius: size,
                        background: dot,
                        boxShadow: `0 0 ${size * 0.6}px ${dot}`,
                    }}
                />
            )}
            {children}
        </div>
    );
}

/** A dashed arc with an arrowhead, from one point to another, bowing upwards. */
function Arc({
    from: [x1, y1],
    to: [x2, y2],
    bow = 120,
    color,
}: {
    from: [number, number];
    to: [number, number];
    bow?: number;
    color: string;
}) {
    const cx = (x1 + x2) / 2;
    const cy = Math.min(y1, y2) - bow;
    const angle = Math.atan2(y2 - cy, x2 - cx);
    const head = (offset: number) =>
        `${x2 - 26 * Math.cos(angle + offset)},${y2 - 26 * Math.sin(angle + offset)}`;

    return (
        <svg
            width={POSTER_WIDTH}
            height={POSTER_HEIGHT}
            style={{ position: 'absolute', inset: 0, zIndex: 5 }}
        >
            <path
                d={`M${x1},${y1} Q${cx},${cy} ${x2},${y2}`}
                fill="none"
                stroke={color}
                strokeWidth={7}
                strokeDasharray="4 18"
                strokeLinecap="round"
            />
            <polyline
                points={`${head(0.5)} ${x2},${y2} ${head(-0.5)}`}
                fill="none"
                stroke={color}
                strokeWidth={7}
                strokeLinecap="round"
                strokeLinejoin="round"
            />
        </svg>
    );
}

type Design = {
    /** The recipe's color, for the glow and the headline's second half. */
    accent: string;
    /** The headline's lines; the ones after `split` take the accent. Short: it's read small. */
    lines: string[];
    split: number;
    /** One plain line under it. */
    sub: string;
    art: (accent: string, say: Say) => ReactNode;
};

/** A word on the poster, in the video's language: the translation's `poster.words[key]`, or the English. */
type Say = (key: string, english: string) => string;

/** RECIPE-004's picture: the task board's column and two of its previews at their own addresses. */
const liveLinksArt = (accent: string, say: Say) => (
    <>
        <Place left={1000} top={120} rotate={-7}>
            <div
                style={{
                    borderRadius: 22,
                    overflow: 'hidden',
                    boxShadow: '0 0 0 1.5px rgba(255,255,255,0.14)',
                }}
            >
                <Shot frame="0008" crop={[566, 126, 298, 300]} width={340} />
            </div>
        </Place>
        <Place left={1150} top={300} rotate={-2} z={2}>
            <Window address="preview-2.onedrop.dev">
                <Shot frame="0012" crop={[706, 154, 726, 330]} width={600} />
            </Window>
        </Place>
        <Place left={1290} top={520} rotate={3} z={3}>
            <Window address="preview-3.onedrop.dev" light>
                <Shot frame="0016" crop={[706, 154, 726, 330]} width={560} />
            </Window>
        </Place>
        <Place left={1050} top={860} rotate={-3} z={4}>
            <Pill dot={accent} size={30}>
                {say('pill', 'Its own copy, its own address')}
            </Pill>
        </Place>
    </>
);

const POSTERS: Record<string, Design> = {
    // RECIPE-009: describe, build and publish an app from your phone.
    'build-it-from-your-phone': {
        accent: '#22C55E',
        lines: ['Your phone.', 'Your app.'],
        split: 1,
        sub: 'Describe it, watch it built and publish it, all on your phone.',
        art: (accent, say) => (
            <>
                <Place left={1030} top={150} rotate={-6}>
                    <Phone frame="0042" width={340} height={700} />
                </Place>
                <Place left={1450} top={230} rotate={5} z={2}>
                    <Phone frame="0045" width={360} height={740} />
                </Place>
                <Place left={1090} top={880} rotate={-3} z={3}>
                    <Pill dot="#34D399" size={34}>
                        {say('live', 'Live in one tap')}
                    </Pill>
                </Place>
                <Place left={1560} top={150} rotate={4} z={3}>
                    <Pill size={28} background={accent} color="#fff">
                        {say('publish', 'Publish')}
                    </Pill>
                </Place>
            </>
        ),
    },
    // RECIPE-002: build an app on the AI plan you already pay for.
    'first-app-with-your-ai': {
        accent: '#FF5A1F',
        lines: ['Your AI plan.', 'A live app.'],
        split: 1,
        sub: 'Built on the Claude or ChatGPT plan you already pay for.',
        art: (accent, say) => (
            <>
                <Place left={1035} top={150} rotate={-3}>
                    <Window address="potluck-sign-up-1.onedrop.dev" light>
                        <Shot
                            frame="0058"
                            crop={[706, 154, 726, 580]}
                            width={790}
                        />
                    </Window>
                </Place>
                <Place left={1520} top={420} rotate={5} z={2}>
                    <Phone frame="0066" width={320} height={600} />
                </Place>
                <Place left={1070} top={850} rotate={-3} z={3}>
                    <Pill dot="#34D399" size={34}>
                        {say('live', 'Live in one click')}
                    </Pill>
                </Place>
                <Place left={1140} top={92} rotate={-3} z={3}>
                    <Pill size={28} background={accent} color="#fff">
                        {say('subscription', 'Use my Claude subscription')}
                    </Pill>
                </Place>
            </>
        ),
    },
    // RECIPE-003: start from an open-source app and make it yours.
    'make-an-open-source-app-yours': {
        accent: '#E8743B',
        lines: ['Their app.', 'Your app.'],
        split: 1,
        sub: 'Start from any open-source app. Say what to change.',
        art: (accent, say) => (
            <>
                <Place left={990} top={130} rotate={-5}>
                    <div
                        style={{
                            borderRadius: 22,
                            overflow: 'hidden',
                            boxShadow: '0 0 0 1.5px rgba(255,255,255,0.14)',
                        }}
                    >
                        <Shot
                            frame="0009"
                            crop={[452, 300, 790, 112]}
                            width={780}
                        />
                    </div>
                </Place>
                <Arc
                    from={[1500, 290]}
                    to={[1640, 395]}
                    bow={50}
                    color={accent}
                />
                <Place left={1080} top={400} rotate={3} z={2}>
                    <Window address="cookbook-1-k7m2.vercel.app" light>
                        <Shot
                            frame="0051"
                            crop={[706, 154, 726, 470]}
                            width={760}
                        />
                    </Window>
                </Place>
                <Place left={1090} top={870} rotate={-3} z={3}>
                    <Pill size={30} background={accent} color="#fff">
                        {say('renamed', 'Now it’s Nana’s Kitchen')}
                    </Pill>
                </Place>
            </>
        ),
    },
    // RECIPE-004: every task gets its own running copy at its own address.
    'a-live-link-for-every-task': {
        accent: '#7C7CFF',
        lines: ['3 tasks.', '3 live links.'],
        split: 1,
        sub: 'Every fix and feature runs on its own, side by side.',
        art: liveLinksArt,
    },
    // RECIPE-010: every coding agent's worktree gets its own running copy, at its own address.
    // RECIPE-011: the onedrop command, every worktree's stack running on your computer at its own URL (recorded for
    // real: the pictures are of the real addresses).
    'every-worktree-running': {
        accent: '#FF4D1C',
        lines: ['Every worktree.', 'Running.'],
        split: 1,
        sub: 'Each at its own URL, on your computer.',
        art: (accent, say) => (
            <>
                <Place left={960} top={130} rotate={-3}>
                    <Window address="dark-mode.shop.localhost:7400">
                        <Shot
                            frame="shots/dark.png"
                            crop={[0, 0, 1440, 590]}
                            width={820}
                        />
                    </Window>
                </Place>
                <Place left={1200} top={540} rotate={3} z={2}>
                    <Window address="fix-refunds.shop.localhost:7400" light>
                        <Shot
                            frame="shots/fix.png"
                            crop={[0, 0, 1440, 590]}
                            width={680}
                        />
                    </Window>
                </Place>
                <Place left={1540} top={70} rotate={5} z={3}>
                    <Pill dot={accent} size={30}>
                        {say('url', 'Its own URL')}
                    </Pill>
                </Place>
            </>
        ),
    },
    'a-live-address-for-every-worktree': {
        accent: '#3B8BFF',
        lines: ['Every worktree.', 'Live.'],
        split: 1,
        sub: 'Your agents’ worktrees, each at its own address.',
        art: (accent, say) => (
            <>
                <Place left={960} top={130} rotate={-3}>
                    <Window>
                        <Shot
                            frame="0020"
                            crop={[0, 20, 880, 400]}
                            width={840}
                        />
                    </Window>
                </Place>
                <Place left={1230} top={600} rotate={3} z={2}>
                    <Window address="wt-1-fix-shares-report.onedrop.dev" light>
                        <Shot
                            frame="0026"
                            crop={[0, 0, 1440, 560]}
                            width={640}
                        />
                    </Window>
                </Place>
                <Place left={1540} top={70} rotate={5} z={3}>
                    <Pill dot={accent} size={30}>
                        {say('live', 'Its own address')}
                    </Pill>
                </Place>
            </>
        ),
    },
    // RECIPE-005: run a project in your own computer's Docker with the desktop app.
    'run-it-on-your-computer': {
        accent: '#2FBF71',
        lines: ['On your laptop.', '$0 to run.'],
        split: 1,
        sub: 'Your Docker, your editor, its database on localhost.',
        art: (accent, say) => (
            <>
                <Place left={985} top={150} rotate={-3}>
                    <Window>
                        <Shot
                            frame="0021"
                            crop={[0, 0, 860, 470]}
                            width={820}
                        />
                    </Window>
                </Place>
                <Place left={1080} top={700} rotate={2} z={2}>
                    <div
                        style={{
                            borderRadius: 20,
                            overflow: 'hidden',
                            boxShadow: `0 0 0 2px ${accent}`,
                        }}
                    >
                        <Shot
                            frame="0016"
                            crop={[954, 488, 436, 46]}
                            width={760}
                        />
                    </div>
                </Place>
                <Place left={1560} top={96} rotate={6} z={3}>
                    <Pill dot={accent} size={30}>
                        {say('docker', 'In your Docker')}
                    </Pill>
                </Place>
            </>
        ),
    },
    // RECIPE-006: one click puts each part of an app on the team's own hosting accounts.
    'your-apps-on-your-own-accounts': {
        accent: '#FF8A3D',
        lines: ['One click.', 'Every part', 'in its place.'],
        split: 1,
        sub: 'On your team’s own hosting accounts, billed to you.',
        art: (accent, say) => (
            <>
                <Place left={1560} top={150} rotate={6}>
                    <Phone frame="0029" width={300} height={560} />
                </Place>
                <Place left={990} top={250} rotate={-3} z={2}>
                    <div
                        style={{
                            width: 640,
                            padding: '22px 30px',
                            borderRadius: 26,
                            background: 'rgba(22,20,19,0.96)',
                            boxShadow: '0 0 0 1.5px rgba(255,255,255,0.14)',
                        }}
                    >
                        {[
                            [say('app', 'The app'), 'Fly.io'],
                            [say('data', 'Its data'), 'Neon'],
                            [say('reminders', 'Reminders'), 'Upstash'],
                            [say('photos', 'Photos'), 'Cloudflare'],
                        ].map(([part, where], index) => (
                            <div
                                key={part}
                                style={{
                                    display: 'flex',
                                    alignItems: 'center',
                                    gap: 18,
                                    padding: '18px 0',
                                    borderTop: index
                                        ? '1.5px solid rgba(255,255,255,0.08)'
                                        : undefined,
                                    fontSize: 34,
                                }}
                            >
                                <svg width={38} height={38} viewBox="0 0 38 38">
                                    <circle
                                        cx={19}
                                        cy={19}
                                        r={19}
                                        fill={accent}
                                    />
                                    <path
                                        d="M11 19.5l5.5 5.5L27.5 13"
                                        fill="none"
                                        stroke="#fff"
                                        strokeWidth={4}
                                        strokeLinecap="round"
                                        strokeLinejoin="round"
                                    />
                                </svg>
                                <span style={{ fontWeight: 600, color: CREAM }}>
                                    {part}
                                </span>
                                <span
                                    style={{ marginLeft: 'auto', color: MUTED }}
                                >
                                    {where}
                                </span>
                            </div>
                        ))}
                    </div>
                </Place>
                <Place left={1040} top={740} rotate={-3} z={3}>
                    <Pill dot={accent} size={32}>
                        {say('accounts', 'All on your accounts')}
                    </Pill>
                </Place>
            </>
        ),
    },
    // RECIPE-007: share a project from your computer through Tailscale.
    'share-it-from-your-computer': {
        accent: '#3DDC97',
        lines: ['No hosting', 'needed.'],
        split: 1,
        sub: 'Share it straight from your computer, through Tailscale.',
        art: (accent, say) => (
            <>
                <Place left={985} top={170} rotate={-3}>
                    <Window address="Your computer" light>
                        <Shot
                            frame="0001"
                            crop={[706, 154, 726, 520]}
                            width={700}
                        />
                    </Window>
                </Place>
                <Arc
                    from={[1330, 150]}
                    to={[1690, 318]}
                    bow={110}
                    color={accent}
                />
                <Place left={1560} top={330} rotate={6} z={2}>
                    <Phone frame="0010" width={290} height={560} />
                </Place>
                <Place left={1010} top={760} rotate={-2} z={3}>
                    <Pill dot={accent} size={30}>
                        desk-booking-1.tail4f2a9c.ts.net
                    </Pill>
                </Place>
                <Place left={1080} top={872} rotate={-2} z={3}>
                    <Pill size={30} background={accent} color={INK}>
                        {say('hosting', '$0 hosting')}
                    </Pill>
                </Place>
            </>
        ),
    },
    // RECIPE-008: the Tools every app already has.
    'everything-your-app-needs': {
        accent: '#4ADE80',
        lines: ['Everything', 'your app needs.', 'Built in.'],
        split: 2,
        sub: 'Domain, visitors, data, accounts, flags, files.',
        art: (_accent, say) => <ToolGrid say={say} />,
    },
};

/** Six tiles, one for each tool, from its moment in the video. */
function ToolGrid({ say }: { say: Say }) {
    const tiles: [string, string, Crop][] = [
        [say('domain', 'Your domain'), '0001', [849, 300, 558, 250]],
        [say('visitors', 'Visitors'), '0004', [849, 282, 558, 330]],
        [say('data', 'Your data'), '0007', [849, 380, 558, 250]],
        [say('accounts', 'Accounts'), '0010', [849, 402, 558, 250]],
        [say('flags', 'Feature flags'), '0015', [849, 400, 558, 244]],
        [say('files', 'Photos & files'), '0020', [849, 330, 558, 250]],
    ];

    return (
        <>
            {tiles.map(([label, frame, crop], index) => (
                <Place
                    key={label}
                    left={1000 + (index % 2) * 440}
                    top={70 + Math.floor(index / 2) * 320}
                    rotate={index % 2 ? 2.5 : -2.5}
                    z={index}
                >
                    <div
                        style={{
                            width: 410,
                            height: 290,
                            borderRadius: 22,
                            overflow: 'hidden',
                            background: '#1C1B1A',
                            boxShadow: '0 0 0 1.5px rgba(255,255,255,0.14)',
                        }}
                    >
                        <div
                            style={{
                                display: 'flex',
                                alignItems: 'center',
                                gap: 14,
                                padding: '16px 22px',
                                fontSize: 32,
                                fontWeight: 700,
                                color: CREAM,
                                letterSpacing: '-0.02em',
                            }}
                        >
                            <span
                                style={{
                                    width: 14,
                                    height: 14,
                                    borderRadius: 7,
                                    background: '#4ADE80',
                                    boxShadow: '0 0 14px #4ADE80',
                                }}
                            />
                            {label}
                        </div>
                        <Shot frame={frame} crop={crop} width={410} />
                    </div>
                </Place>
            ))}
        </>
    );
}

/** A video without a design yet gets its picture (the last frame in a window) filling the poster. */
export function Thumbnail({
    name,
    picture,
    from,
    poster,
}: {
    name: string;
    picture: string | null;
    /** A video in another language (VIDEO-002) takes its original's design… */
    from?: string | null;
    /** …with its own headline, line and words. */
    poster?: {
        lines?: string[];
        split?: number;
        sub?: string;
        words?: Record<string, string>;
    } | null;
}) {
    useBrandFonts();
    const original = POSTERS[from ?? name];
    const design = original && { ...original, ...poster };
    const say: Say = (key, english) => poster?.words?.[key] ?? english;

    if (!design) {
        return (
            <AbsoluteFill style={{ background: INK }}>
                {picture && (
                    <Img
                        src={staticFile(picture)}
                        style={{
                            width: '100%',
                            height: '100%',
                            objectFit: 'cover',
                        }}
                    />
                )}
            </AbsoluteFill>
        );
    }

    const { accent, lines, split, sub, art } = design;

    return (
        <AbsoluteFill
            style={{
                fontFamily: BODY,
                color: CREAM,
                background: INK,
                overflow: 'hidden',
            }}
        >
            <AbsoluteFill
                style={{
                    background: `radial-gradient(ellipse 60% 75% at 78% 45%, ${accent}55, transparent 70%), radial-gradient(ellipse 55% 60% at 0% 0%, rgba(255,77,28,0.28), transparent 70%)`,
                }}
            />
            <AbsoluteFill
                style={{
                    backgroundImage:
                        'radial-gradient(rgba(255,255,255,0.08) 1.4px, transparent 1.4px)',
                    backgroundSize: '40px 40px',
                    maskImage:
                        'radial-gradient(ellipse 70% 70% at 70% 50%, black, transparent 80%)',
                    WebkitMaskImage:
                        'radial-gradient(ellipse 70% 70% at 70% 50%, black, transparent 80%)',
                }}
            />
            {art(accent, say)}
            <div
                style={{
                    position: 'absolute',
                    left: 110,
                    top: 96,
                    display: 'flex',
                    alignItems: 'center',
                    gap: 18,
                    fontSize: 40,
                    fontWeight: 500,
                    letterSpacing: '-0.02em',
                }}
            >
                <Mark size={60} />
                <span style={{ display: 'flex', alignItems: 'baseline' }}>
                    onedrop
                    <span
                        style={{
                            width: 17,
                            height: 5,
                            marginLeft: 4,
                            background: AMBER,
                            display: 'inline-block',
                        }}
                    />
                </span>
            </div>
            <div
                style={{
                    position: 'absolute',
                    left: 104,
                    bottom: 120,
                    width: 900,
                }}
            >
                <div
                    style={{
                        fontFamily: DISPLAY,
                        fontSize: 150,
                        fontWeight: 800,
                        // Chinese characters touch at the Latin headline's tight spacing.
                        letterSpacing: lines.some((line) =>
                            /[\u3000-\u9fff]/.test(line),
                        )
                            ? '0.02em'
                            : '-0.05em',
                        lineHeight: 0.94,
                    }}
                >
                    {lines.map((line, index) => (
                        <div
                            key={line}
                            style={
                                index >= split
                                    ? {
                                          backgroundImage: `linear-gradient(90deg, ${accent}, ${AMBER})`,
                                          WebkitBackgroundClip: 'text',
                                          backgroundClip: 'text',
                                          color: 'transparent',
                                      }
                                    : undefined
                            }
                        >
                            {line}
                        </div>
                    ))}
                </div>
                <div
                    style={{
                        marginTop: 34,
                        fontSize: 38,
                        lineHeight: 1.25,
                        color: MUTED,
                        maxWidth: 820,
                        textWrap: 'balance',
                    }}
                >
                    {sub}
                </div>
            </div>
        </AbsoluteFill>
    );
}
