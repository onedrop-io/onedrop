import type { CSSProperties } from 'react';

/**
 * A terminal session recorded for real (resources/videos/record/cast.py: what a command printed, and when), played
 * back in a video: the prompt, the command typed out, then its output at its recorded pace, with long waits shortened.
 */

/** One recorded command: its output as [seconds since it started, text] pairs, with the terminal's escapes. */
export type Cast = {
    command: string;
    events: [number, string][];
    exit: number;
};

export const MONO =
    '"JetBrains Mono", ui-monospace, "SF Mono", Menlo, monospace';

type Style = { fg?: string; bold?: boolean; dim?: boolean; under?: boolean };
type Cell = { ch: string; style: Style };
export type Span = { text: string; style: Style };

const BASIC: Record<number, string> = {
    30: '#3f3f46',
    31: '#ff6b6b',
    32: '#4ade80',
    33: '#facc15',
    34: '#60a5fa',
    35: '#c084fc',
    36: '#22d3ee',
    37: '#e7e5e4',
    90: '#78716c',
    91: '#f87171',
    92: '#86efac',
    93: '#fde047',
    94: '#93c5fd',
    95: '#d8b4fe',
    96: '#67e8f9',
    97: '#fafaf9',
};

/** The 256-colour palette's entries the CLI uses, in its own colours (desktop/cli/src/ui.rs), then xterm's. */
function palette(index: number): string {
    const named: Record<number, string> = {
        9: '#f87171',
        10: '#4ade80',
        33: '#4f9bff',
    };

    if (named[index]) {
        return named[index];
    }

    if (index < 16) {
        return BASIC[index < 8 ? 30 + index : 82 + index] ?? '#e7e5e4';
    }

    if (index >= 232) {
        const level = 8 + (index - 232) * 10;

        return `rgb(${level},${level},${level})`;
    }

    const cube = index - 16;
    const step = (value: number) => (value === 0 ? 0 : 55 + value * 40);

    return `rgb(${step(Math.floor(cube / 36))},${step(Math.floor(cube / 6) % 6)},${step(cube % 6)})`;
}

function sgr(params: number[], style: Style): Style {
    let next = { ...style };

    for (let i = 0; i < params.length; i++) {
        const code = params[i];

        if (code === 0) {
            next = {};
        } else if (code === 1) {
            next.bold = true;
        } else if (code === 2) {
            next.dim = true;
        } else if (code === 22) {
            next.bold = false;
            next.dim = false;
        } else if (code === 4) {
            next.under = true;
        } else if (code === 24) {
            next.under = false;
        } else if (code === 39) {
            delete next.fg;
        } else if (code === 38 && params[i + 1] === 5) {
            next.fg = palette(params[i + 2] ?? 7);
            i += 2;
        } else if (BASIC[code]) {
            next.fg = BASIC[code];
        }
    }

    return next;
}

/** What a terminal shows after printing `text`: its lines, each as styled spans. */
export function screen(text: string): Span[][] {
    const lines: Cell[][] = [[]];
    let row = 0;
    let col = 0;
    let style: Style = {};
    // Hyperlinks and window titles print nothing. Terminal output's escapes are what these match.
    // eslint-disable-next-line no-control-regex
    const input = text.replace(/\x1b\][^\x07\x1b]*(?:\x07|\x1b\\)/g, '');

    for (let i = 0; i < input.length; i++) {
        const ch = input[i];

        if (ch === '\x1b' && input[i + 1] === '[') {
            // eslint-disable-next-line no-control-regex
            const match = /^\x1b\[([?\d;]*)([A-Za-z])/.exec(
                input.slice(i, i + 24),
            );

            if (!match) {
                continue;
            }

            i += match[0].length - 1;
            const params = match[1]
                .replace('?', '')
                .split(';')
                .filter(Boolean)
                .map(Number);
            const line = lines[row];

            if (match[2] === 'm') {
                style = sgr(params.length ? params : [0], style);
            } else if (match[2] === 'K') {
                lines[row] = (params[0] ?? 0) === 2 ? [] : line.slice(0, col);
            } else if (match[2] === 'G') {
                col = Math.max(0, (params[0] ?? 1) - 1);
            } else if (match[2] === 'A') {
                row = Math.max(0, row - (params[0] ?? 1));
            }

            continue;
        }

        if (ch === '\r') {
            col = 0;
        } else if (ch === '\n') {
            row++;
            col = 0;
            lines[row] ??= [];
        } else if (ch === '\b') {
            col = Math.max(0, col - 1);
        } else if (ch >= ' ' || ch === '\t') {
            const line = lines[row];

            while (line.length < col) {
                line.push({ ch: ' ', style: {} });
            }

            line[col] = { ch: ch === '\t' ? ' ' : ch, style };
            col++;
        }
    }

    // A command's output ends with a newline; the empty line after it isn't shown.
    while (lines.length > 1 && lines.at(-1)!.length === 0) {
        lines.pop();
    }

    return lines.map((line) => {
        const spans: Span[] = [];

        for (const cell of line) {
            const last = spans.at(-1);

            if (last && last.style === cell.style) {
                last.text += cell.ch;
            } else {
                spans.push({ text: cell.ch, style: cell.style });
            }
        }

        return spans;
    });
}

/**
 * The cast's events on the video's clock: `speed` times faster, and no wait longer than `maxGap` seconds (a command that
 * waits on the network or a download would otherwise hold a shot still).
 */
export function retime(
    cast: Cast,
    speed = 1,
    maxGap = 0.6,
): [number, string][] {
    let previous = 0;
    let clock = 0;

    return cast.events.map(([at, text]) => {
        clock += Math.min(maxGap, (at - previous) / speed);
        previous = at;

        return [clock, text];
    });
}

export function spanStyle(style: Style): CSSProperties {
    return {
        color: style.fg ?? (style.bold ? '#fafaf9' : undefined),
        fontWeight: style.bold ? 700 : undefined,
        opacity: style.dim ? 0.45 : undefined,
        textDecoration: style.under ? 'underline' : undefined,
        textUnderlineOffset: style.under ? 5 : undefined,
        textDecorationColor: style.under ? 'rgba(79,155,255,0.45)' : undefined,
    };
}
