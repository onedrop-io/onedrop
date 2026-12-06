import { useEffect, useState } from 'react';
import {
    AbsoluteFill,
    continueRender,
    delayRender,
    staticFile,
} from 'remotion';

/** OneDrop's colors and fonts, as on the marketing pages (BRAND-001). */
export const INK = '#0A0807';
export const CREAM = '#F5EFEA';
export const MUTED = '#B3A69C';
export const ORANGE = '#FF4D1C';
export const PEACH = '#FF9A5C';
export const AMBER = '#FF9F2E';
export const DISPLAY =
    '"Schibsted Grotesk", "Instrument Sans", system-ui, sans-serif';
export const BODY = '"Instrument Sans", system-ui, sans-serif';

const FONTS: [string, string, string][] = [
    ['Schibsted Grotesk', '700', 'fonts/schibsted-grotesk-700.woff2'],
    ['Schibsted Grotesk', '800', 'fonts/schibsted-grotesk-800.woff2'],
    ['Instrument Sans', '400', 'fonts/instrument-sans-400.woff2'],
    ['Instrument Sans', '500', 'fonts/instrument-sans-500.woff2'],
    ['Instrument Sans', '600', 'fonts/instrument-sans-600.woff2'],
    ['JetBrains Mono', '400', 'fonts/jetbrains-mono-400.woff2'],
    ['JetBrains Mono', '700', 'fonts/jetbrains-mono-700.woff2'],
];

/** Loads the brand fonts render.mjs copied in before the first frame is taken. */
export function useBrandFonts() {
    const [handle] = useState(() => delayRender('fonts'));

    useEffect(() => {
        void Promise.all(
            FONTS.map(([family, weight, file]) =>
                new FontFace(family, `url(${staticFile(file)})`, { weight })
                    .load()
                    .then((face) => document.fonts.add(face))
                    .catch(() => undefined),
            ),
        ).then(() => continueRender(handle));
    }, [handle]);
}

/** The OneDrop mark: a dark terminal tile holding an amber cursor. */
export function Mark({ size }: { size: number }) {
    return (
        <svg width={size} height={size} viewBox="0 0 32 32">
            <defs>
                <linearGradient id="tile" x1="0" y1="0" x2="0" y2="1">
                    <stop offset="0" stopColor="#262626" />
                    <stop offset="1" stopColor="#0a0a0a" />
                </linearGradient>
            </defs>
            <rect width="32" height="32" rx="9" fill="url(#tile)" />
            <rect
                x="0.5"
                y="0.5"
                width="31"
                height="31"
                rx="8.5"
                fill="none"
                stroke="#fff"
                strokeOpacity="0.12"
            />
            <rect x="7" y="22" width="9" height="3" fill={AMBER} />
        </svg>
    );
}

/** The warm dark background with the marketing pages' orange glow and a faint dot grid, drifting slowly. */
export function Backdrop({ frame }: { frame: number }) {
    const drift = Math.sin(frame / 90) * 40;

    return (
        <AbsoluteFill style={{ background: INK }}>
            <AbsoluteFill
                style={{
                    background: `radial-gradient(ellipse 70% 55% at ${50 + drift / 20}% -5%, rgba(255,77,28,0.30), transparent 70%), radial-gradient(ellipse 45% 40% at ${92 - drift / 30}% 105%, rgba(255,159,46,0.16), transparent 70%)`,
                }}
            />
            <AbsoluteFill
                style={{
                    backgroundImage:
                        'radial-gradient(rgba(255,255,255,0.07) 1.2px, transparent 1.2px)',
                    backgroundSize: '36px 36px',
                    backgroundPosition: `${drift / 4}px ${frame / 6}px`,
                    maskImage:
                        'radial-gradient(ellipse 80% 70% at 50% 40%, black, transparent 85%)',
                    WebkitMaskImage:
                        'radial-gradient(ellipse 80% 70% at 50% 40%, black, transparent 85%)',
                }}
            />
        </AbsoluteFill>
    );
}
