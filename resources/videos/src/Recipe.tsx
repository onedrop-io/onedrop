import {
    AbsoluteFill,
    Audio,
    Easing,
    Img,
    Sequence,
    interpolate,
    spring,
    staticFile,
    useCurrentFrame,
    useVideoConfig,
} from 'remotion';
import {
    AMBER,
    BODY,
    Backdrop,
    CREAM,
    DISPLAY,
    INK,
    MUTED,
    Mark,
    ORANGE,
    PEACH,
    useBrandFonts,
} from './brand';

/**
 * A recipe's video (VIDEO-001): a title card, then each recorded scene (tests/Browser/Videos, see Film.php) in a
 * browser window or a phone with its caption and the recipe's steps along the bottom, a cursor that glides to each
 * click with a ripple and a zoom towards it, and an end card with the OneDrop mark and where to start, over music
 * (`music.mp3`, copied in by render.mjs) that fades in and out.
 * Times in the props are ms from the start of their scene; positions are fractions of the page.
 */
export const FPS = 30;
const INTRO = 108;
const OUTRO = 150;
const FADE = 10;
/** The music's level under the pictures, and how long it takes to fade in and out (frames). */
const MUSIC_VOLUME = 0.6;
const MUSIC_FADE_IN = 12;
const MUSIC_FADE_OUT = 75;

const PAGE_WIDTH = 1376;
const PAGE_HEIGHT = 774;
const BAR = 46;
const WINDOW_LEFT = (1920 - PAGE_WIDTH) / 2;
const WINDOW_TOP = 150;
const ZOOM = 0.24;
const GLIDE_MS = 650;
const RIPPLE_MS = 650;

type Frame = { src: string; t: number };
type Mouse = {
    t: number;
    type: 'move' | 'down' | 'focus';
    x: number;
    y: number;
};
type Address = { t: number; address: string };

export type Scene = {
    caption: string;
    step: string;
    /**
     * 'app' is a desktop app's window: no address bar, its title (the scene's address) instead. 'phone' is one
     * picture of a published app beside the messages that sent its link; 'mobile' is OneDrop itself on a phone, with
     * taps instead of a cursor.
     */
    kind: 'browser' | 'phone' | 'app' | 'mobile';
    durationMs: number;
    frames: Frame[];
    mouse: Mouse[];
    urls: Address[];
};

export type RecipeProps = {
    title: string;
    tagline: string;
    /** Who it's for, on the title card ("for beginners"). */
    audience?: string;
    /** The phone scene's messages: the link sent with `sent`, and a friend's `reply`. */
    texts?: { sent: string; reply: string } | null;
    /** The cards' own words, for a video in another language (resources/videos/translations). */
    words?: {
        recipe?: string;
        card?: string;
        start?: string;
        promise?: string;
        watch?: string;
    } | null;
    scenes: Scene[];
};

export const sceneFrames = (scene: Scene) =>
    Math.max(FADE * 3, Math.ceil((scene.durationMs / 1000) * FPS) + FADE);

export function totalFrames(props: RecipeProps) {
    return (
        INTRO +
        props.scenes.reduce((sum, scene) => sum + sceneFrames(scene), 0) +
        OUTRO
    );
}

/** The first frame of each scene, after the title card. */
export function sceneStarts(props: RecipeProps) {
    let from = INTRO;

    return props.scenes.map((scene) => {
        const start = from;
        from += sceneFrames(scene);

        return start;
    });
}

const ease = Easing.inOut(Easing.cubic);
const clamp01 = (n: number) => Math.min(1, Math.max(0, n));
const clamp = { extrapolateLeft: 'clamp', extrapolateRight: 'clamp' } as const;

export function Recipe(props: RecipeProps) {
    useBrandFonts();
    const frame = useCurrentFrame();
    const { durationInFrames } = useVideoConfig();
    const starts = sceneStarts(props);
    const outroFrom =
        INTRO +
        props.scenes.reduce((sum, scene) => sum + sceneFrames(scene), 0);

    return (
        <AbsoluteFill style={{ fontFamily: BODY, color: CREAM }}>
            <Backdrop frame={frame} />
            <Audio
                src={staticFile('music.mp3')}
                volume={(f) =>
                    MUSIC_VOLUME *
                    interpolate(
                        f,
                        [
                            0,
                            MUSIC_FADE_IN,
                            durationInFrames - MUSIC_FADE_OUT,
                            durationInFrames - 4,
                        ],
                        [0, 1, 1, 0],
                        clamp,
                    )
                }
            />
            <Sequence durationInFrames={INTRO}>
                <TitleCard {...props} />
            </Sequence>
            {props.scenes.map((scene, index) => (
                <Sequence
                    key={index}
                    from={starts[index]}
                    durationInFrames={sceneFrames(scene)}
                >
                    {scene.kind === 'phone' ? (
                        <PhoneScene
                            scene={scene}
                            index={index}
                            texts={props.texts ?? null}
                        />
                    ) : scene.kind === 'mobile' ? (
                        <MobileScene scene={scene} index={index} />
                    ) : (
                        <BrowserScene scene={scene} index={index} />
                    )}
                </Sequence>
            ))}
            {props.scenes.length > 0 && (
                <Sequence
                    from={INTRO - 12}
                    durationInFrames={outroFrom - INTRO + 24}
                >
                    <Steps
                        scenes={props.scenes}
                        starts={starts.map((s) => s - INTRO + 12)}
                    />
                </Sequence>
            )}
            <Sequence from={outroFrom} durationInFrames={OUTRO}>
                <EndCard {...props} />
            </Sequence>
        </AbsoluteFill>
    );
}

/** Fades a sequence in at its start and out at its end. */
function useFade(duration: number) {
    const frame = useCurrentFrame();

    return interpolate(
        frame,
        [0, FADE, duration - FADE, duration],
        [0, 1, 1, 0],
        clamp,
    );
}

/** Words that rise into place one after another. */
function Rise({
    text,
    delay = 0,
    stagger = 3,
    style,
    wordStyle,
}: {
    text: string;
    delay?: number;
    stagger?: number;
    style?: React.CSSProperties;
    /** Styles for each word, e.g. a gradient fill, which a clip on the whole line loses once words move. */
    wordStyle?: React.CSSProperties;
}) {
    const frame = useCurrentFrame();
    const { fps } = useVideoConfig();

    return (
        <span style={{ display: 'inline-block', ...style }}>
            {text.split(' ').map((word, index) => {
                const p = spring({
                    frame: frame - delay - index * stagger,
                    fps,
                    config: { damping: 200, mass: 0.6 },
                });

                return (
                    <span
                        key={index}
                        style={{
                            display: 'inline-block',
                            whiteSpace: 'pre',
                            opacity: p,
                            transform: `translateY(${(1 - p) * 0.45}em)`,
                            ...wordStyle,
                        }}
                    >
                        {word}
                        {index < text.split(' ').length - 1 ? ' ' : ''}
                    </span>
                );
            })}
        </span>
    );
}

function TitleCard({ title, tagline, audience, words }: RecipeProps) {
    const frame = useCurrentFrame();
    const { fps } = useVideoConfig();
    const mark = spring({ frame, fps, config: { damping: 14, mass: 0.7 } });
    const leave = interpolate(frame, [INTRO - 16, INTRO], [0, 1], clamp);

    return (
        <AbsoluteFill
            style={{
                alignItems: 'center',
                justifyContent: 'center',
                opacity: 1 - leave,
                transform: `translateY(${-60 * ease(leave)}px) scale(${1 - 0.04 * leave})`,
            }}
        >
            <div
                style={{
                    transform: `scale(${mark})`,
                    opacity: clamp01(mark * 2),
                    marginBottom: 44,
                }}
            >
                <Mark size={112} />
            </div>
            <div
                style={{
                    fontSize: 26,
                    fontWeight: 600,
                    letterSpacing: '0.22em',
                    color: PEACH,
                    opacity: interpolate(frame, [6, 18], [0, 1], clamp),
                    marginBottom: 26,
                }}
            >
                {`${words?.recipe ?? 'OneDrop recipe'}${audience ? ` · ${audience}` : ''}`.toUpperCase()}
            </div>
            <div
                style={{
                    fontFamily: DISPLAY,
                    // A long title wraps onto two centred lines rather than running off the frame.
                    fontSize: title.length > 20 ? 128 : 150,
                    fontWeight: 800,
                    letterSpacing: '-0.045em',
                    lineHeight: 1.02,
                    maxWidth: 1640,
                    textAlign: 'center',
                }}
            >
                <Rise text={title} delay={10} />
            </div>
            <div
                style={{
                    fontFamily: DISPLAY,
                    fontSize: 76,
                    fontWeight: 700,
                    letterSpacing: '-0.03em',
                    marginTop: 18,
                    paddingBottom: 10,
                }}
            >
                <Rise
                    text={tagline}
                    delay={24}
                    stagger={2}
                    wordStyle={{
                        backgroundImage: `linear-gradient(90deg, ${ORANGE}, ${PEACH})`,
                        WebkitBackgroundClip: 'text',
                        backgroundClip: 'text',
                        color: 'transparent',
                        paddingBottom: 8,
                    }}
                />
            </div>
        </AbsoluteFill>
    );
}

function EndCard({ words }: RecipeProps) {
    const frame = useCurrentFrame();
    const { fps } = useVideoConfig();
    const enter = spring({
        frame: frame - 4,
        fps,
        config: { damping: 16, mass: 0.7 },
    });
    const line = spring({ frame: frame - 18, fps, config: { damping: 200 } });
    const pill = spring({
        frame: frame - 30,
        fps,
        config: { damping: 12, mass: 0.6 },
    });
    const blink = Math.floor(frame / 15) % 2 === 0 ? 1 : 0.15;

    return (
        <AbsoluteFill
            style={{
                alignItems: 'center',
                justifyContent: 'center',
                opacity: useFade(OUTRO),
            }}
        >
            <div
                style={{
                    display: 'flex',
                    alignItems: 'center',
                    gap: 36,
                    opacity: clamp01(enter * 1.5),
                    transform: `scale(${0.85 + 0.15 * enter})`,
                }}
            >
                <Mark size={150} />
                <div
                    style={{
                        display: 'flex',
                        alignItems: 'baseline',
                        fontSize: 150,
                        fontWeight: 500,
                        letterSpacing: '-0.04em',
                    }}
                >
                    onedrop
                    <span
                        style={{
                            display: 'inline-block',
                            width: 56,
                            height: 16,
                            marginLeft: 8,
                            background: AMBER,
                            opacity: blink,
                        }}
                    />
                </div>
            </div>
            <div
                style={{
                    marginTop: 40,
                    fontSize: 52,
                    color: MUTED,
                    opacity: line,
                    transform: `translateY(${(1 - line) * 24}px)`,
                }}
            >
                {words?.promise ?? 'From an idea to a live app. No code.'}
            </div>
            <div
                style={{
                    marginTop: 56,
                    padding: '24px 52px',
                    borderRadius: 999,
                    background: ORANGE,
                    color: INK,
                    fontFamily: DISPLAY,
                    fontSize: 48,
                    fontWeight: 800,
                    letterSpacing: '-0.02em',
                    opacity: clamp01(pill * 1.4),
                    transform: `scale(${0.8 + 0.2 * pill})`,
                    boxShadow: '0 20px 60px rgba(255,77,28,0.35)',
                }}
            >
                {words?.start ?? 'Start free at onedrop.io'}
            </div>
        </AbsoluteFill>
    );
}

/** The recipe's steps along the bottom, the current one lit, with a bar filling as the video goes. */
function Steps({ scenes, starts }: { scenes: Scene[]; starts: number[] }) {
    const frame = useCurrentFrame();
    const { durationInFrames } = useVideoConfig();
    const opacity = interpolate(
        frame,
        [0, 12, durationInFrames - 12, durationInFrames],
        [0, 1, 1, 0],
        clamp,
    );
    const current = starts.reduce(
        (found, start, index) => (frame >= start ? index : found),
        0,
    );

    return (
        <div
            style={{
                position: 'absolute',
                left: 0,
                right: 0,
                bottom: 34,
                display: 'flex',
                justifyContent: 'center',
                gap: 14,
                opacity,
            }}
        >
            {scenes.map((scene, index) => {
                const end = starts[index + 1] ?? durationInFrames - 12;
                const progress = clamp01(
                    (frame - starts[index]) / Math.max(1, end - starts[index]),
                );
                const active = index === current;

                return (
                    <div key={index} style={{ width: 200 }}>
                        <div
                            style={{
                                height: 5,
                                borderRadius: 3,
                                background: 'rgba(255,255,255,0.12)',
                                overflow: 'hidden',
                            }}
                        >
                            <div
                                style={{
                                    width: `${progress * 100}%`,
                                    height: '100%',
                                    background:
                                        index <= current
                                            ? ORANGE
                                            : 'transparent',
                                }}
                            />
                        </div>
                        <div
                            style={{
                                marginTop: 12,
                                fontSize: 22,
                                fontWeight: 600,
                                color: active
                                    ? CREAM
                                    : index < current
                                      ? MUTED
                                      : 'rgba(179,166,156,0.5)',
                                display: 'flex',
                                gap: 10,
                                alignItems: 'center',
                            }}
                        >
                            <span style={{ color: active ? PEACH : 'inherit' }}>
                                {index + 1}
                            </span>
                            {scene.step}
                        </div>
                    </div>
                );
            })}
        </div>
    );
}

/** The scene's caption, rising in word by word, with its step number. */
function Caption({ scene, index }: { scene: Scene; index: number }) {
    const frame = useCurrentFrame();
    const { fps } = useVideoConfig();
    const badge = spring({ frame: frame - 2, fps, config: { damping: 14 } });

    return (
        <div
            style={{
                position: 'absolute',
                top: 40,
                left: 0,
                right: 0,
                display: 'flex',
                justifyContent: 'center',
                alignItems: 'center',
                gap: 22,
                fontFamily: DISPLAY,
                fontSize: 58,
                fontWeight: 800,
                letterSpacing: '-0.03em',
            }}
        >
            <span
                style={{
                    width: 62,
                    height: 62,
                    borderRadius: 31,
                    background: ORANGE,
                    color: INK,
                    fontSize: 36,
                    display: 'grid',
                    placeItems: 'center',
                    transform: `scale(${badge})`,
                    flexShrink: 0,
                }}
            >
                {index + 1}
            </span>
            <Rise text={scene.caption} delay={4} stagger={2} />
        </div>
    );
}

/** The last item at or before `t` in a list sorted by time (else the first). */
function latest<T extends { t: number }>(items: T[], t: number): T | undefined {
    let found: T | undefined;

    for (const item of items) {
        if (item.t <= t) {
            found = item;
        }
    }

    return found ?? items[0];
}

/** Where the cursor is at `t`: it glides to each position so it arrives as the page got there. */
function cursorAt(mouse: Mouse[], t: number) {
    if (mouse.length === 0) {
        return null;
    }

    const next = mouse.findIndex((m) => m.t > t);

    if (next === -1) {
        return { x: mouse.at(-1)!.x, y: mouse.at(-1)!.y, opacity: 1 };
    }

    const to = mouse[next];
    const from = mouse[next - 1] ?? { t: to.t - GLIDE_MS, x: 0.62, y: 0.78 };
    const start = Math.max(from.t, to.t - GLIDE_MS);
    const p = ease(clamp01((t - start) / Math.max(1, to.t - start)));

    return {
        x: from.x + (to.x - from.x) * p,
        y: from.y + (to.y - from.y) * p,
        opacity: next === 0 ? clamp01((t - start) / 200) : 1,
    };
}

/** How far to zoom at `t`, and towards where: in before each click or field typed into, held, then out. */
function zoomAt(mouse: Mouse[], t: number) {
    let strongest = 0;
    let weight = 0;
    let x = 0;
    let y = 0;

    for (const m of mouse) {
        if (m.type === 'move') {
            continue;
        }

        const hold = m.type === 'focus' ? 3200 : 1300;
        const envelope = ease(
            Math.min(
                clamp01((t - (m.t - 700)) / 500),
                clamp01((m.t + hold - t) / 600),
            ),
        );

        if (envelope > 0) {
            strongest = Math.max(strongest, envelope);
            weight += envelope;
            x += m.x * envelope;
            y += m.y * envelope;
        }
    }

    return weight > 0
        ? { scale: 1 + ZOOM * strongest, x: x / weight, y: y / weight }
        : { scale: 1, x: 0.5, y: 0.5 };
}

function BrowserScene({ scene, index }: { scene: Scene; index: number }) {
    const frame = useCurrentFrame();
    const { fps } = useVideoConfig();
    const t = (frame / fps) * 1000;
    const shown = latest(scene.frames, t);
    const address = latest(scene.urls, t)?.address ?? '';
    const cursor = cursorAt(scene.mouse, t);
    const zoom = zoomAt(scene.mouse, t);
    const enter = spring({ frame, fps, config: { damping: 200 } });
    const ripples = scene.mouse.filter(
        (m) => m.type === 'down' && t >= m.t && t <= m.t + RIPPLE_MS,
    );

    return (
        <AbsoluteFill style={{ opacity: useFade(sceneFrames(scene)) }}>
            <Caption scene={scene} index={index} />
            <div
                style={{
                    position: 'absolute',
                    left: WINDOW_LEFT,
                    top: WINDOW_TOP,
                    width: PAGE_WIDTH,
                    height: BAR + PAGE_HEIGHT,
                    borderRadius: 18,
                    overflow: 'hidden',
                    background: '#1b1715',
                    boxShadow:
                        '0 50px 140px rgba(0,0,0,0.6), 0 0 0 1px rgba(255,255,255,0.09), 0 0 120px rgba(255,77,28,0.10)',
                    transform: `translateY(${(1 - enter) * 40}px)`,
                }}
            >
                <div
                    style={{
                        height: BAR,
                        display: 'flex',
                        alignItems: 'center',
                        gap: 9,
                        padding: '0 18px',
                    }}
                >
                    {['#ff5f57', '#febc2e', '#28c840'].map((color) => (
                        <div
                            key={color}
                            style={{
                                width: 13,
                                height: 13,
                                borderRadius: 7,
                                background: color,
                            }}
                        />
                    ))}
                    {scene.kind === 'app' ? (
                        <div
                            style={{
                                margin: '0 auto',
                                color: 'rgba(245,239,234,0.8)',
                                fontSize: 18,
                                fontWeight: 600,
                            }}
                        >
                            {address}
                        </div>
                    ) : (
                        <div
                            style={{
                                margin: '0 auto',
                                width: 560,
                                height: 30,
                                borderRadius: 9,
                                background: 'rgba(255,255,255,0.07)',
                                color: 'rgba(245,239,234,0.75)',
                                fontSize: 17,
                                display: 'flex',
                                alignItems: 'center',
                                justifyContent: 'center',
                                gap: 8,
                            }}
                        >
                            <Lock />
                            {address}
                        </div>
                    )}
                    <div style={{ width: 57 }} />
                </div>
                <div
                    style={{
                        position: 'relative',
                        width: PAGE_WIDTH,
                        height: PAGE_HEIGHT,
                        overflow: 'hidden',
                        background: INK,
                    }}
                >
                    <div
                        style={{
                            position: 'absolute',
                            inset: 0,
                            transform: `scale(${zoom.scale})`,
                            transformOrigin: `${zoom.x * 100}% ${zoom.y * 100}%`,
                        }}
                    >
                        {shown && (
                            <Img
                                src={staticFile(shown.src)}
                                style={{
                                    width: PAGE_WIDTH,
                                    height: PAGE_HEIGHT,
                                    display: 'block',
                                }}
                            />
                        )}
                        {ripples.map((m) => {
                            const p = (t - m.t) / RIPPLE_MS;
                            const size = 18 + 64 * ease(p);

                            return (
                                <div
                                    key={m.t}
                                    style={{
                                        position: 'absolute',
                                        left: m.x * PAGE_WIDTH - size / 2,
                                        top: m.y * PAGE_HEIGHT - size / 2,
                                        width: size,
                                        height: size,
                                        borderRadius: '50%',
                                        border: `4px solid ${ORANGE}`,
                                        background: 'rgba(255,77,28,0.2)',
                                        opacity: 1 - p,
                                    }}
                                />
                            );
                        })}
                        {cursor && (
                            <Cursor
                                x={cursor.x * PAGE_WIDTH}
                                y={cursor.y * PAGE_HEIGHT}
                                opacity={cursor.opacity}
                                scale={1 / zoom.scale}
                            />
                        )}
                    </div>
                </div>
            </div>
        </AbsoluteFill>
    );
}

function Cursor({
    x,
    y,
    opacity,
    scale,
}: {
    x: number;
    y: number;
    opacity: number;
    scale: number;
}) {
    return (
        <svg
            width={34}
            height={34}
            viewBox="0 0 24 24"
            style={{
                position: 'absolute',
                left: x - 6,
                top: y - 4,
                opacity,
                transform: `scale(${scale})`,
                transformOrigin: '6px 4px',
                filter: 'drop-shadow(0 3px 6px rgba(0,0,0,0.45))',
            }}
        >
            <path
                d="M5 3l14 8-6.5 1.5L9 19z"
                fill="#111"
                stroke="white"
                strokeWidth={1.6}
                strokeLinejoin="round"
            />
        </svg>
    );
}

function Lock() {
    return (
        <svg
            width={14}
            height={14}
            viewBox="0 0 24 24"
            fill="none"
            stroke="currentColor"
            strokeWidth={2.4}
        >
            <rect x="5" y="11" width="14" height="10" rx="2" />
            <path d="M8 11V7a4 4 0 0 1 8 0v4" />
        </svg>
    );
}

/** A phone's screen as recorded (390×844), with a status strip above it for the Dynamic Island. */
const MOBILE_W = 390;
const MOBILE_H = 844;
const MOBILE_STATUS = 44;
const MOBILE_BEZEL = 14;
const MOBILE_LEFT = 1190;
const MOBILE_TOP = 52;

/** How visible the finger is at `t`: only while it reaches for something and taps it. */
function fingerAt(mouse: Mouse[], t: number) {
    let shown = 0;

    for (const m of mouse) {
        if (m.type === 'move') {
            continue;
        }

        shown = Math.max(
            shown,
            Math.min(
                clamp01((t - (m.t - GLIDE_MS - 250)) / 200),
                clamp01((m.t + 650 - t) / 250),
            ),
        );
    }

    return shown;
}

/**
 * OneDrop itself on a phone: the recorded screen in a phone on the right, zooming towards each tap, a finger that
 * reaches for what's tapped, and the caption large on the left.
 */
function MobileScene({ scene, index }: { scene: Scene; index: number }) {
    const frame = useCurrentFrame();
    const { fps } = useVideoConfig();
    const t = (frame / fps) * 1000;
    const shown = latest(scene.frames, t);
    const finger = cursorAt(scene.mouse, t);
    const fingerOpacity = fingerAt(scene.mouse, t);
    const zoom = zoomAt(scene.mouse, t);
    const enter = spring({ frame, fps, config: { damping: 200 } });
    const badge = spring({ frame: frame - 2, fps, config: { damping: 14 } });
    const float = Math.sin(frame / 26) * 4;
    const ripples = scene.mouse.filter(
        (m) => m.type === 'down' && t >= m.t && t <= m.t + RIPPLE_MS,
    );

    return (
        <AbsoluteFill style={{ opacity: useFade(sceneFrames(scene)) }}>
            <div
                style={{
                    position: 'absolute',
                    left: 170,
                    top: 0,
                    bottom: 110,
                    width: 900,
                    display: 'flex',
                    flexDirection: 'column',
                    justifyContent: 'center',
                    gap: 34,
                }}
            >
                <span
                    style={{
                        width: 84,
                        height: 84,
                        borderRadius: 42,
                        background: ORANGE,
                        color: INK,
                        fontFamily: DISPLAY,
                        fontSize: 48,
                        fontWeight: 800,
                        display: 'grid',
                        placeItems: 'center',
                        transform: `scale(${badge})`,
                    }}
                >
                    {index + 1}
                </span>
                <div
                    style={{
                        fontFamily: DISPLAY,
                        fontSize: 96,
                        fontWeight: 800,
                        letterSpacing: '-0.04em',
                        lineHeight: 1.04,
                    }}
                >
                    <Rise text={scene.caption} delay={4} stagger={2} />
                </div>
            </div>

            <div
                style={{
                    position: 'absolute',
                    left: MOBILE_LEFT,
                    top: MOBILE_TOP,
                    padding: MOBILE_BEZEL,
                    borderRadius: 66,
                    background: 'linear-gradient(160deg, #2a2522, #0d0b0a)',
                    boxShadow:
                        '0 60px 140px rgba(0,0,0,0.65), 0 0 0 2px rgba(255,255,255,0.08), 0 0 140px rgba(255,77,28,0.16)',
                    transform: `translateY(${(1 - enter) * 50 + float}px)`,
                }}
            >
                <div
                    style={{
                        position: 'relative',
                        width: MOBILE_W,
                        height: MOBILE_STATUS + MOBILE_H,
                        borderRadius: 52,
                        overflow: 'hidden',
                        background: '#fff',
                    }}
                >
                    <div
                        style={{
                            height: MOBILE_STATUS,
                            display: 'flex',
                            alignItems: 'center',
                            justifyContent: 'space-between',
                            padding: '4px 34px 0',
                            fontSize: 16,
                            fontWeight: 600,
                            color: '#111',
                        }}
                    >
                        <span>9:41</span>
                        <span
                            style={{
                                width: 112,
                                height: 32,
                                borderRadius: 16,
                                background: '#000',
                            }}
                        />
                        <span style={{ letterSpacing: 2 }}>▮▮▮</span>
                    </div>
                    <div
                        style={{
                            position: 'relative',
                            width: MOBILE_W,
                            height: MOBILE_H,
                            overflow: 'hidden',
                        }}
                    >
                        <div
                            style={{
                                position: 'absolute',
                                inset: 0,
                                transform: `scale(${zoom.scale})`,
                                transformOrigin: `${zoom.x * 100}% ${zoom.y * 100}%`,
                            }}
                        >
                            {shown && (
                                <Img
                                    src={staticFile(shown.src)}
                                    style={{
                                        width: MOBILE_W,
                                        height: MOBILE_H,
                                        display: 'block',
                                    }}
                                />
                            )}
                            {ripples.map((m) => {
                                const p = (t - m.t) / RIPPLE_MS;
                                const size = 16 + 52 * ease(p);

                                return (
                                    <div
                                        key={m.t}
                                        style={{
                                            position: 'absolute',
                                            left: m.x * MOBILE_W - size / 2,
                                            top: m.y * MOBILE_H - size / 2,
                                            width: size,
                                            height: size,
                                            borderRadius: '50%',
                                            border: `3px solid ${ORANGE}`,
                                            background: 'rgba(255,77,28,0.2)',
                                            opacity: 1 - p,
                                        }}
                                    />
                                );
                            })}
                            {finger && fingerOpacity > 0 && (
                                <div
                                    style={{
                                        position: 'absolute',
                                        left: finger.x * MOBILE_W - 21,
                                        top: finger.y * MOBILE_H - 21,
                                        width: 42,
                                        height: 42,
                                        borderRadius: '50%',
                                        background: 'rgba(255,255,255,0.45)',
                                        border: '2px solid rgba(255,255,255,0.9)',
                                        boxShadow:
                                            '0 4px 14px rgba(0,0,0,0.35)',
                                        opacity: fingerOpacity,
                                        transform: `scale(${1 / zoom.scale})`,
                                    }}
                                />
                            )}
                        </div>
                    </div>
                </div>
            </div>
        </AbsoluteFill>
    );
}

/** The published app on a phone, with the link arriving as a message beside it, and a reply. */
function PhoneScene({
    scene,
    index,
    texts,
}: {
    scene: Scene;
    index: number;
    texts: RecipeProps['texts'];
}) {
    const frame = useCurrentFrame();
    const { fps } = useVideoConfig();
    const shown = scene.frames[0];
    const address = scene.urls[0]?.address ?? '';
    const rise = spring({
        frame: frame - 4,
        fps,
        config: { damping: 18, mass: 0.9 },
    });
    const sent = spring({
        frame: frame - 22,
        fps,
        config: { damping: 14, mass: 0.6 },
    });
    const reply = spring({
        frame: frame - 62,
        fps,
        config: { damping: 14, mass: 0.6 },
    });
    const float = Math.sin(frame / 22) * 6;
    const pulse = (frame % 40) / 40;
    const SCREEN_W = 372;
    const SCREEN_H = Math.round((SCREEN_W * 2532) / 1170);

    return (
        <AbsoluteFill style={{ opacity: useFade(sceneFrames(scene)) }}>
            <Caption scene={scene} index={index} />

            <div
                style={{
                    position: 'absolute',
                    left: 300,
                    top: 330,
                    width: 620,
                }}
            >
                <Bubble side="right" progress={sent}>
                    {texts?.sent}
                    <div
                        style={{
                            marginTop: 8,
                            fontWeight: 600,
                            textDecoration: 'underline',
                        }}
                    >
                        {address}
                    </div>
                </Bubble>
                <div style={{ height: 26 }} />
                {texts?.reply && (
                    <Bubble side="left" progress={reply}>
                        {texts.reply}
                    </Bubble>
                )}
            </div>

            <div
                style={{
                    position: 'absolute',
                    left: 1110,
                    top: 168,
                    width: SCREEN_W + 28,
                    padding: 14,
                    borderRadius: 64,
                    background: 'linear-gradient(160deg, #2a2522, #0d0b0a)',
                    boxShadow:
                        '0 60px 140px rgba(0,0,0,0.65), 0 0 0 2px rgba(255,255,255,0.08), 0 0 140px rgba(255,77,28,0.18)',
                    transform: `translateY(${(1 - rise) * 260 + float}px) rotate(${(1 - rise) * 6 - 2}deg)`,
                    opacity: clamp01(rise * 1.5),
                }}
            >
                <div
                    style={{
                        position: 'relative',
                        width: SCREEN_W,
                        height: 806,
                        borderRadius: 50,
                        overflow: 'hidden',
                        background: '#fff8ef',
                    }}
                >
                    <div
                        style={{
                            height: 92,
                            background: '#f4ece4',
                            display: 'flex',
                            flexDirection: 'column',
                            alignItems: 'center',
                            justifyContent: 'flex-end',
                            paddingBottom: 10,
                            borderBottom: '1px solid rgba(0,0,0,0.06)',
                        }}
                    >
                        <div
                            style={{
                                position: 'absolute',
                                top: 12,
                                width: 110,
                                height: 30,
                                borderRadius: 16,
                                background: '#000',
                            }}
                        />
                        <div
                            style={{
                                display: 'flex',
                                alignItems: 'center',
                                gap: 6,
                                padding: '6px 14px',
                                borderRadius: 12,
                                background: 'rgba(0,0,0,0.06)',
                                color: '#2b1d12',
                                fontSize: 15,
                                fontWeight: 500,
                            }}
                        >
                            <Lock />
                            {address}
                        </div>
                    </div>
                    {shown && (
                        <Img
                            src={staticFile(shown.src)}
                            style={{
                                width: SCREEN_W,
                                height: SCREEN_H,
                                display: 'block',
                            }}
                        />
                    )}
                </div>
                <div
                    style={{
                        position: 'absolute',
                        top: -22,
                        right: -34,
                        display: 'flex',
                        alignItems: 'center',
                        gap: 10,
                        padding: '10px 20px',
                        borderRadius: 999,
                        background: '#12301f',
                        color: '#7ee2a8',
                        fontSize: 24,
                        fontWeight: 700,
                        boxShadow: '0 10px 30px rgba(0,0,0,0.4)',
                        transform: `scale(${sent})`,
                    }}
                >
                    <span
                        style={{ position: 'relative', width: 12, height: 12 }}
                    >
                        <span
                            style={{
                                position: 'absolute',
                                inset: 0,
                                borderRadius: 6,
                                background: '#34d27b',
                            }}
                        />
                        <span
                            style={{
                                position: 'absolute',
                                inset: -10 * pulse,
                                borderRadius: '50%',
                                border: '2px solid #34d27b',
                                opacity: 1 - pulse,
                            }}
                        />
                    </span>
                    Live
                </div>
            </div>
        </AbsoluteFill>
    );
}

function Bubble({
    side,
    progress,
    children,
}: {
    side: 'left' | 'right';
    progress: number;
    children: React.ReactNode;
}) {
    const mine = side === 'right';

    return (
        <div
            style={{
                display: 'flex',
                justifyContent: mine ? 'flex-end' : 'flex-start',
            }}
        >
            <div
                style={{
                    maxWidth: 520,
                    padding: '20px 26px',
                    borderRadius: 30,
                    borderBottomRightRadius: mine ? 8 : 30,
                    borderBottomLeftRadius: mine ? 30 : 8,
                    background: mine ? ORANGE : '#2a2320',
                    color: mine ? INK : CREAM,
                    fontSize: 30,
                    lineHeight: 1.3,
                    fontWeight: 500,
                    opacity: clamp01(progress * 1.4),
                    transform: `translateY(${(1 - progress) * 30}px) scale(${0.9 + 0.1 * progress})`,
                    transformOrigin: mine ? 'bottom right' : 'bottom left',
                    boxShadow: '0 16px 40px rgba(0,0,0,0.35)',
                }}
            >
                {children}
            </div>
        </div>
    );
}
