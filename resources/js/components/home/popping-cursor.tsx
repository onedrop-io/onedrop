import { useRef, useState } from 'react';
import { findEasterEgg } from '@/components/home/easter-eggs';
import { universe } from '@/components/home/particle-universe';

/** How long the cursor stays gone before it bounces back, and the wait before it can pop again. */
export const GONE_MS = 1000;
const COOLDOWN_MS = 2500;

/**
 * The green cursor after the header's wordmark (BRAND-001). Hovering the logo pops it into a small
 * burst of particles like the hero's drop, then it bounces back. Only once the hero's drop has
 * landed, and never with reduced motion.
 */
export function usePoppingCursor() {
    const cursorRef = useRef<HTMLSpanElement>(null);
    const lastPopAt = useRef(0);
    const [isGone, setIsGone] = useState(false);

    /** Pops the cursor; says whether it did (it can't before the drop lands, during its cooldown or with reduced motion). */
    const pop = (): boolean => {
        const cursor = cursorRef.current;
        const now = performance.now();

        if (
            !cursor ||
            universe.firstImpactAt === null ||
            now - lastPopAt.current < COOLDOWN_MS ||
            window.matchMedia('(prefers-reduced-motion: reduce)').matches
        ) {
            return false;
        }

        const rect = cursor.getBoundingClientRect();
        lastPopAt.current = now;
        universe.pendingBursts.push({
            x: rect.left + rect.width / 2 + window.scrollX,
            y: rect.top + rect.height / 2 + window.scrollY,
        });
        setIsGone(true);
        findEasterEgg('logo');
        window.setTimeout(() => setIsGone(false), GONE_MS);

        return true;
    };

    const cursor = (
        <span
            ref={cursorRef}
            aria-hidden="true"
            data-test="logo-cursor"
            data-state={isGone ? 'popped' : 'idle'}
            className="ml-[3px] inline-block h-1 w-3 shrink-0 bg-[#FF9F2E]"
            style={{
                transform: isGone ? 'scale(0)' : 'scale(1)',
                opacity: isGone ? 0 : 1,
                transition: isGone
                    ? 'transform 160ms ease-in, opacity 160ms ease-in'
                    : 'transform 520ms cubic-bezier(0.34, 1.7, 0.64, 1), opacity 200ms ease-out',
            }}
        />
    );

    return { pop, cursor };
}
