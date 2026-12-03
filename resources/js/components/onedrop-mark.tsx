import { useId } from 'react';
import { cn } from '@/lib/utils';

/**
 * The OneDrop mark (BRAND-001): a dark terminal tile holding only a green cursor, the same on light and dark
 * backgrounds. Size it with `className`; it brings its own colors. `public/favicon.svg` is the same drawing.
 */
export function OneDropMark({ className }: { className?: string }) {
    const tile = useId();

    return (
        <svg
            viewBox="0 0 32 32"
            xmlns="http://www.w3.org/2000/svg"
            aria-hidden="true"
            className={cn('shrink-0', className)}
            data-test="onedrop-mark"
        >
            <defs>
                <linearGradient id={tile} x1="0" y1="0" x2="0" y2="1">
                    <stop offset="0" stopColor="#262626" />
                    <stop offset="1" stopColor="#0a0a0a" />
                </linearGradient>
            </defs>
            <rect width="32" height="32" rx="9" fill={`url(#${tile})`} />
            <rect
                x="0.5"
                y="0.5"
                width="31"
                height="31"
                rx="8.5"
                fill="none"
                stroke="#fff"
                strokeOpacity="0.08"
            />
            <rect x="7" y="22" width="9" height="3" fill="#ff9f2e" />
        </svg>
    );
}
