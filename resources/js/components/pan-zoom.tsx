import { useRef, useState } from 'react';
import type { PointerEvent, ReactNode, WheelEvent } from 'react';
import { cn } from '@/lib/utils';

type View = { x: number; y: number; scale: number };
type Point = { x: number; y: number };

const MIN_SCALE = 1;
const MAX_SCALE = 8;
const FITTED: View = { x: 0, y: 0, scale: 1 };

const clamp = (scale: number) =>
    Math.min(MAX_SCALE, Math.max(MIN_SCALE, scale));

/** The view zoomed to `scale`, keeping the content under `at` (in the frame's coordinates) where it is. */
function zoomAt(view: View, scale: number, at: Point): View {
    const next = clamp(scale);
    const ratio = next / view.scale;

    return next === MIN_SCALE
        ? FITTED
        : {
              x: at.x - (at.x - view.x) * ratio,
              y: at.y - (at.y - view.y) * ratio,
              scale: next,
          };
}

/**
 * Pinch or scroll to zoom, drag with one finger (or the mouse) to move around, double-tap to zoom in or back out
 * (AGT-005). Its own gestures, not the browser's page zoom: inside a full-screen dialog, which stops the page from
 * scrolling, a zoomed page couldn't be moved around with one finger.
 */
export default function PanZoom({
    children,
    className,
}: {
    children: ReactNode;
    className?: string;
}) {
    const [view, setView] = useState<View>(FITTED);
    const pointers = useRef(new Map<number, Point>());
    const lastTap = useRef(0);

    const local = (event: {
        clientX: number;
        clientY: number;
        currentTarget: Element;
    }): Point => {
        const frame = event.currentTarget.getBoundingClientRect();

        return { x: event.clientX - frame.left, y: event.clientY - frame.top };
    };

    const pinch = () => {
        const [a, b] = [...pointers.current.values()];

        return {
            middle: { x: (a.x + b.x) / 2, y: (a.y + b.y) / 2 },
            distance: Math.hypot(a.x - b.x, a.y - b.y),
        };
    };

    const onPointerDown = (event: PointerEvent<HTMLDivElement>) => {
        try {
            // Keeps the drag when the finger leaves the frame.
            event.currentTarget.setPointerCapture(event.pointerId);
        } catch {
            // A pointer the browser no longer knows; the drag still works inside the frame.
        }
        pointers.current.set(event.pointerId, local(event));

        if (pointers.current.size === 1) {
            const now = event.timeStamp;

            if (now - lastTap.current < 300) {
                const at = local(event);

                setView((current) =>
                    current.scale > MIN_SCALE
                        ? FITTED
                        : zoomAt(current, 2.5, at),
                );
                lastTap.current = 0;
            } else {
                lastTap.current = now;
            }
        }
    };

    const onPointerMove = (event: PointerEvent<HTMLDivElement>) => {
        const before = pointers.current.get(event.pointerId);

        if (!before) {
            return;
        }

        if (pointers.current.size === 1) {
            const now = local(event);

            pointers.current.set(event.pointerId, now);
            // Fitted, there's nothing to move to.
            setView((current) =>
                current.scale === MIN_SCALE
                    ? current
                    : {
                          ...current,
                          x: current.x + now.x - before.x,
                          y: current.y + now.y - before.y,
                      },
            );

            return;
        }

        const from = pinch();

        pointers.current.set(event.pointerId, local(event));

        const to = pinch();

        if (from.distance === 0) {
            return;
        }

        setView((current) => {
            const zoomed = zoomAt(
                current,
                current.scale * (to.distance / from.distance),
                from.middle,
            );

            return zoomed.scale === MIN_SCALE
                ? zoomed
                : {
                      ...zoomed,
                      x: zoomed.x + to.middle.x - from.middle.x,
                      y: zoomed.y + to.middle.y - from.middle.y,
                  };
        });
    };

    const onPointerUp = (event: PointerEvent<HTMLDivElement>) => {
        pointers.current.delete(event.pointerId);
    };

    const onWheel = (event: WheelEvent<HTMLDivElement>) => {
        const at = local(event);

        setView((current) =>
            zoomAt(current, current.scale * Math.exp(-event.deltaY / 300), at),
        );
    };

    return (
        <div
            data-test="pan-zoom"
            className={cn(
                'relative touch-none overflow-hidden select-none',
                view.scale > 1 ? 'cursor-grab' : 'cursor-zoom-in',
                className,
            )}
            onPointerDown={onPointerDown}
            onPointerMove={onPointerMove}
            onPointerUp={onPointerUp}
            onPointerCancel={onPointerUp}
            onWheel={onWheel}
        >
            <div
                data-test="pan-zoom-content"
                className="size-full origin-top-left"
                style={{
                    transform: `translate(${view.x}px, ${view.y}px) scale(${view.scale})`,
                }}
            >
                {children}
            </div>
        </div>
    );
}
