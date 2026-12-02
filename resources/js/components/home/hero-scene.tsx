import { ArrowUp } from 'lucide-react';
import type { RefObject } from 'react';
import { useEffect, useState } from 'react';
import { BlackHole } from '@/components/home/black-hole';
import { DropMark } from '@/components/home/drop-mark';
import { Galaxy } from '@/components/home/galaxy';
import {
    DROP_START_MS,
    GravityField,
    IMPACT_DELAY_MS,
} from '@/components/home/particle-universe';

/*
 * The home page's animation (HOME-006): a prompt types and sends, a drop
 * falls and lands, ripples and impact tracks burst out, and the black hole
 * and its galaxy (with the cosmic zoom and every close-up) boot up around it.
 * The /universe page shows it on its own, so it outlives any home page
 * redesign. Never delete this file or what it draws; see REQ.md, Marketing.
 */

/**
 * Deterministic pseudo-random numbers, so the impact tracks look the same on every load.
 */
function seededRandom(seed: number): () => number {
    let state = seed;

    return () => {
        state = (state + 0x6d2b79f5) | 0;
        let t = Math.imul(state ^ (state >>> 15), 1 | state);
        t = (t + Math.imul(t ^ (t >>> 7), 61 | t)) ^ t;

        return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
    };
}

function buildImpactTracks(): string[] {
    const random = seededRandom(7);

    return Array.from({ length: 12 }, (_, index) => {
        const angle = (index / 12) * Math.PI * 2 + random() * 0.4;
        const length = 160 + random() * 240;
        const curl = (random() > 0.5 ? 1 : -1) * (0.9 + random() * 1.4);
        const point = (reach: number, twist: number) => {
            const theta = angle + twist;

            return `${(500 + Math.cos(theta) * reach).toFixed(1)} ${(500 + Math.sin(theta) * reach).toFixed(1)}`;
        };

        return `M500 500 C${point(length * 0.45, curl * 0.15)} ${point(length * 0.9, curl * 0.55)} ${point(length, curl)}`;
    });
}

const IMPACT_TRACKS = buildImpactTracks();

/**
 * The flash and bubble-chamber tracks at the moment the drop lands.
 */
function ImpactTracks() {
    return (
        <div className="pointer-events-none motion-reduce:hidden">
            <div
                className="absolute top-1/2 left-1/2 size-[420px] -translate-x-1/2 -translate-y-1/2 animate-impact-flash rounded-full bg-[radial-gradient(circle,rgba(255,225,209,0.9),rgba(255,77,28,0.45)_35%,transparent_70%)] opacity-0"
                style={{ animationDelay: `${IMPACT_DELAY_MS}ms` }}
            />
            <svg viewBox="0 0 1000 1000" className="absolute inset-0">
                {IMPACT_TRACKS.map((track, index) => (
                    <path
                        key={index}
                        d={track}
                        pathLength={1}
                        fill="none"
                        stroke={index % 3 === 0 ? '#FFE1D1' : '#FF9A5C'}
                        strokeWidth={index % 3 === 0 ? 1.5 : 1}
                        strokeLinecap="round"
                        strokeDasharray="1"
                        className="animate-track-draw opacity-0"
                        style={{
                            animationDelay: `${IMPACT_DELAY_MS + index * 25}ms`,
                        }}
                    />
                ))}
            </svg>
        </div>
    );
}

const HERO_PROMPT = 'A booking app for our meeting rooms';
const HERO_PROMPT_TYPING_AT_MS = 450;
const HERO_PROMPT_TYPE_SPEED_MS = 48;
const HERO_PROMPT_SENT_AT_MS = DROP_START_MS - 120;

/**
 * A small prompt above the landing point that types one sentence and sends
 * it; the drop falls out from under it.
 */
function HeroPrompt() {
    const [elapsed, setElapsed] = useState(0);

    useEffect(() => {
        const startedAt = performance.now();
        let frame = 0;

        const tick = () => {
            const now = performance.now() - startedAt;
            setElapsed(now);

            if (now < DROP_START_MS + 800) {
                frame = requestAnimationFrame(tick);
            }
        };

        frame = requestAnimationFrame(tick);

        return () => cancelAnimationFrame(frame);
    }, []);

    const typedPrompt = HERO_PROMPT.slice(
        0,
        Math.max(
            0,
            Math.floor(
                (elapsed - HERO_PROMPT_TYPING_AT_MS) /
                    HERO_PROMPT_TYPE_SPEED_MS,
            ),
        ),
    );
    const isPressing = elapsed >= HERO_PROMPT_SENT_AT_MS - 220;
    const isSent = elapsed >= HERO_PROMPT_SENT_AT_MS;

    return (
        <div
            className={`absolute bottom-[calc(50%+150px)] left-1/2 hidden w-80 -translate-x-1/2 animate-in items-center gap-2 rounded-full bg-[#151110]/90 py-1.5 pr-1.5 pl-4 text-sm shadow-[0_20px_50px_-15px_rgba(255,77,28,0.5)] ring-1 ring-[#3A302B] backdrop-blur transition-all duration-500 fade-in motion-reduce:hidden sm:flex ${isSent ? '-translate-y-4 scale-95 opacity-0' : ''}`}
        >
            <span className="min-w-0 flex-1 truncate">
                {typedPrompt.length === 0 ? (
                    <span className="text-[#7D7068]">Describe your app…</span>
                ) : (
                    <span className="text-[#F5EFEA]">
                        {typedPrompt}
                        <span className="ml-px inline-block h-4 w-px translate-y-0.5 animate-pulse bg-[#F5EFEA]" />
                    </span>
                )}
            </span>
            <span
                className={`grid size-7 shrink-0 place-items-center rounded-full bg-[#FF4D1C] text-white transition duration-200 ${isPressing ? 'scale-90 shadow-[0_0_20px_rgba(255,77,28,0.9)] brightness-125' : ''}`}
            >
                <ArrowUp className="size-4" />
            </span>
        </div>
    );
}

const RIPPLE_RADII = [70, 130, 200, 280, 370, 470];

/**
 * The drop's landing point, the black hole and galaxy around it, and the dot
 * grid behind. Fills its positioned parent; `centerClassName` places the
 * landing point (the home page puts it right of the headline, /universe in
 * the middle). `centerRef` is where `ParticleUniverse` bursts from.
 */
export function HeroScene({
    centerRef,
    centerClassName = 'top-[230px] left-[78%]',
}: {
    centerRef: RefObject<HTMLDivElement | null>;
    centerClassName?: string;
}) {
    return (
        <div
            aria-hidden="true"
            className="pointer-events-none absolute inset-0 overflow-hidden"
        >
            <GravityField centerRef={centerRef} />
            <div
                ref={centerRef}
                className={`absolute size-[1000px] -translate-x-1/2 -translate-y-1/2 ${centerClassName}`}
            >
                <div className="absolute inset-[12%] rounded-full bg-[radial-gradient(closest-side,rgba(255,77,28,0.25)_35%,transparent)]" />
                <svg viewBox="0 0 1000 1000" className="absolute inset-0">
                    <defs>
                        <radialGradient id="ripple-stroke">
                            <stop offset="0%" stopColor="#FFB27A" />
                            <stop offset="100%" stopColor="#FF4D1C" />
                        </radialGradient>
                    </defs>
                    {RIPPLE_RADII.map((radius, index) => (
                        <circle
                            key={radius}
                            cx="500"
                            cy="500"
                            r={radius}
                            fill="none"
                            stroke="url(#ripple-stroke)"
                            strokeWidth={index === 0 ? 2 : 1.5}
                            strokeOpacity={0.55 - index * 0.08}
                            className="origin-center animate-ripple-in [transform-box:fill-box] motion-reduce:animate-none"
                            style={{
                                animationDelay: `${IMPACT_DELAY_MS - 10 + index * 130}ms`,
                            }}
                        />
                    ))}
                    <circle
                        cx="500"
                        cy="500"
                        r="470"
                        fill="none"
                        stroke="#FFB27A"
                        strokeWidth="3"
                        className="origin-center animate-ripple-splash opacity-0 [transform-box:fill-box] motion-reduce:hidden"
                        style={{ animationDelay: `${IMPACT_DELAY_MS - 10}ms` }}
                    />
                </svg>
                <Galaxy>
                    <BlackHole />
                </Galaxy>
                <HeroPrompt />
                <DropMark
                    className="absolute top-1/2 left-1/2 size-9 -translate-x-1/2 -translate-y-[85%] animate-drop-fall text-[#FFB27A] drop-shadow-[0_0_18px_rgba(255,178,122,0.9)] motion-reduce:hidden"
                    style={{ animationDelay: `${DROP_START_MS}ms` }}
                />
                <ImpactTracks />
            </div>
        </div>
    );
}
