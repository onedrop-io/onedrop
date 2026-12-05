/**
 * How much faster the app's own timers run: 1 in production. A browser test can shorten them by setting
 * `testing.timer_scale`, which the page carries in a meta tag, so it waits a fraction of a second instead of a real
 * interval.
 */
const timerScale = (() => {
    if (typeof document === 'undefined') {
        return 1;
    }

    const scale = Number(
        document
            .querySelector('meta[name="onedrop-timer-scale"]')
            ?.getAttribute('content'),
    );

    return scale > 0 ? scale : 1;
})();

/**
 * A timer's length in milliseconds, scaled for tests.
 */
export function timerMs(ms: number): number {
    return ms * timerScale;
}
