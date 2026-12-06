import type { ChatMessage } from '@/types/projects';

/*
 * When things happened in the chat (AGT-023), written in the viewer's own time zone and language.
 */

/** A gap this long between two messages puts the time on a divider. */
export const CHAT_GAP_MS = 10 * 60 * 1000;

const TIME = new Intl.DateTimeFormat(undefined, {
    hour: 'numeric',
    minute: '2-digit',
});
const FULL = new Intl.DateTimeFormat(undefined, {
    dateStyle: 'full',
    timeStyle: 'short',
});
const THIS_YEAR = new Intl.DateTimeFormat(undefined, {
    weekday: 'short',
    month: 'short',
    day: 'numeric',
});
const OTHER_YEAR = new Intl.DateTimeFormat(undefined, {
    month: 'short',
    day: 'numeric',
    year: 'numeric',
});
const RELATIVE_DAY = new Intl.RelativeTimeFormat(undefined, {
    numeric: 'auto',
});

function parse(iso: string | null): Date | null {
    if (!iso) {
        return null;
    }

    const date = new Date(iso);

    return Number.isNaN(date.getTime()) ? null : date;
}

function sameDay(a: Date, b: Date): boolean {
    return (
        a.getFullYear() === b.getFullYear() &&
        a.getMonth() === b.getMonth() &&
        a.getDate() === b.getDate()
    );
}

/** "3:42 PM". */
export function timeLabel(date: Date): string {
    return TIME.format(date);
}

/** "Monday, December 1, 2026 at 3:42 PM", for tooltips. */
export function fullLabel(date: Date): string {
    return FULL.format(date);
}

/** "Today", "Yesterday", "Mon, Dec 1", or "Dec 1, 2025" in another year. */
export function dayLabel(date: Date, now: Date): string {
    const yesterday = new Date(now);

    yesterday.setDate(now.getDate() - 1);

    if (sameDay(date, now) || sameDay(date, yesterday)) {
        const label = RELATIVE_DAY.format(sameDay(date, now) ? 0 : -1, 'day');

        return label.charAt(0).toLocaleUpperCase() + label.slice(1);
    }

    return (
        date.getFullYear() === now.getFullYear() ? THIS_YEAR : OTHER_YEAR
    ).format(date);
}

/** "45s", "4m 12s", "1h 3m". */
export function durationLabel(ms: number): string {
    const seconds = Math.max(1, Math.round(ms / 1000));

    if (seconds < 60) {
        return `${seconds}s`;
    }

    if (seconds < 3600) {
        return `${Math.floor(seconds / 60)}m ${seconds % 60}s`;
    }

    return `${Math.floor(seconds / 3600)}h ${Math.floor((seconds % 3600) / 60)}m`;
}

/**
 * The divider shown above a message: the day and time where the chat starts or the day changes, the time alone after
 * a gap, otherwise none.
 */
export function chatDivider(
    previous: ChatMessage | undefined,
    message: ChatMessage,
    now: Date,
): { label: string; title: string; iso: string } | null {
    const at = parse(message.created_at);

    if (!at) {
        return null;
    }

    const before = parse(previous?.created_at ?? null);
    const title = fullLabel(at);
    const iso = at.toISOString();

    if (!before || !sameDay(before, at)) {
        return { label: `${dayLabel(at, now)} · ${timeLabel(at)}`, title, iso };
    }

    if (at.getTime() - before.getTime() >= CHAT_GAP_MS) {
        return { label: timeLabel(at), title, iso };
    }

    return null;
}

/**
 * How long the agent worked on the turn that ends with the message at `index`, or null when it doesn't end a finished
 * turn. A turn starts when the agent took the user's message: when it was sent, or when the run before it ended if it
 * waited in the queue.
 */
export function finishedTurn(
    messages: ChatMessage[],
    index: number,
    working: boolean,
): { ms: number; finished: Date } | null {
    const message = messages[index];
    const next = messages[index + 1];

    if (message.role === 'user' || (next ? next.role !== 'user' : working)) {
        return null;
    }

    const userIndex = messages.findLastIndex(
        (other, position) => position < index && other.role === 'user',
    );
    const finished = parse(message.created_at);

    if (userIndex < 0 || !finished) {
        return null;
    }

    const sent = parse(messages[userIndex].created_at);
    const runBefore = parse(messages[userIndex - 1]?.created_at ?? null);

    if (!sent) {
        return null;
    }

    const started =
        runBefore && runBefore > sent ? runBefore.getTime() : sent.getTime();
    const ms = finished.getTime() - started;

    return ms > 0 ? { ms, finished } : null;
}
