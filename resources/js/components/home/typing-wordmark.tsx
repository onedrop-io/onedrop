import type { ReactNode } from 'react';
import { useCallback, useEffect, useRef, useState } from 'react';

const WORD = 'onedrop';

/** Backspacing is quick and even; typing is slower and a little uneven, like a person. */
const DELETE_MS = 45;
const PAUSE_MS = 380;
const TYPE_MIN_MS = 75;
const TYPE_JITTER_MS = 85;

/** How often, while the wordmark is on screen, it types itself out again on its own. */
const IDLE_MIN_MS = 25_000;
const IDLE_JITTER_MS = 25_000;

/**
 * Plays the "onedrop" wordmark's typing effect (BRAND-001): it backspaces to its cursor and types
 * itself back. `retype()` starts it (ignored while it's already playing); with `occasionally`, it
 * also plays now and then while on screen and the tab is visible. Never with reduced motion.
 */
export function useTypingWordmark({
    occasionally = false,
}: { occasionally?: boolean } = {}) {
    const [shown, setShown] = useState(WORD.length);
    const [isTyping, setIsTyping] = useState(false);
    const isTypingRef = useRef(false);
    const timers = useRef<number[]>([]);
    const ref = useRef<HTMLSpanElement>(null);

    const retype = useCallback(() => {
        if (
            isTypingRef.current ||
            window.matchMedia('(prefers-reduced-motion: reduce)').matches
        ) {
            return;
        }

        isTypingRef.current = true;
        setIsTyping(true);
        timers.current.length = 0;

        let at = 0;
        const later = (ms: number, step: () => void) => {
            at += ms;
            timers.current.push(window.setTimeout(step, at));
        };

        for (let length = WORD.length - 1; length >= 0; length--) {
            later(DELETE_MS, () => setShown(length));
        }

        at += PAUSE_MS;

        for (let length = 1; length <= WORD.length; length++) {
            later(TYPE_MIN_MS + Math.random() * TYPE_JITTER_MS, () =>
                setShown(length),
            );
        }

        later(PAUSE_MS, () => {
            isTypingRef.current = false;
            setIsTyping(false);
        });
    }, []);

    useEffect(() => {
        const pending = timers.current;

        return () => pending.forEach((timer) => window.clearTimeout(timer));
    }, []);

    useEffect(() => {
        const element = ref.current;

        if (!occasionally || !element) {
            return;
        }

        let isOnScreen = false;
        const observer = new IntersectionObserver(([entry]) => {
            isOnScreen = entry.isIntersecting;
        });
        observer.observe(element);

        let timer: number;
        const schedule = () => {
            timer = window.setTimeout(
                () => {
                    if (isOnScreen && document.visibilityState === 'visible') {
                        retype();
                    }

                    schedule();
                },
                IDLE_MIN_MS + Math.random() * IDLE_JITTER_MS,
            );
        };
        schedule();

        return () => {
            observer.disconnect();
            window.clearTimeout(timer);
        };
    }, [occasionally, retype]);

    return { ref, shown, isTyping, retype };
}

/**
 * The lowercase "onedrop" wordmark and its amber cursor, able to type itself out (see
 * `useTypingWordmark`). It keeps its full width while typing, so nothing beside it moves, and
 * the cursor follows the letters, solid, until it's done. `cursor` is the resting cursor
 * (the header's pops); `cursorClassName` draws the one that moves while typing.
 */
export function TypingWordmark({
    typing,
    cursor,
    cursorClassName,
}: {
    typing: ReturnType<typeof useTypingWordmark>;
    cursor?: ReactNode;
    cursorClassName: string;
}) {
    const { ref, shown, isTyping } = typing;

    return (
        <span
            ref={ref}
            className="flex items-baseline"
            data-test="wordmark"
            data-state={isTyping ? 'typing' : 'idle'}
        >
            <span className="sr-only">{WORD}</span>
            <span aria-hidden="true">
                {WORD.slice(0, shown)}
                {isTyping && (
                    <span className="inline-block w-0">
                        <span className={cursorClassName} />
                    </span>
                )}
                <span className="invisible">{WORD.slice(shown)}</span>
            </span>
            <span
                aria-hidden="true"
                className="flex items-baseline"
                style={{ opacity: isTyping ? 0 : 1 }}
            >
                {cursor ?? <span className={cursorClassName} />}
            </span>
        </span>
    );
}
