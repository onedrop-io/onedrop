// Loaded into the Shell tab's ttyd page (see the Dockerfile). The Shell is another origin, so the workspace
// never sees its keys or styles; this hands it the workspace shortcuts typed in the terminal instead of the
// shell, gives the terminal the workspace's thin, rounded scrollbar, and takes the workspace's color theme: the
// workspace posts the theme's terminal palette (SET-002) when the page loads and whenever the theme changes.
// Cmd+P on a Mac, Ctrl+P elsewhere, opens "Go to file" (FILE-006). Ctrl+P on a Mac stays the shell's
// "previous command". Input in the terminal is reported to the workspace as `activity` (at most every few seconds),
// since it never reaches the page, and only input keeps the sandbox awake (SBX-007).
(() => {
    const style = document.createElement('style');
    style.textContent = `
        ::-webkit-scrollbar { width: 10px; height: 10px; }
        ::-webkit-scrollbar-track, ::-webkit-scrollbar-corner { background: transparent; }
        :root { --thumb: rgb(255 255 255 / 0.14); --thumb-hover: rgb(255 255 255 / 0.26); color-scheme: dark; }
        :root.light { --thumb: rgb(0 0 0 / 0.18); --thumb-hover: rgb(0 0 0 / 0.32); color-scheme: light; }
        ::-webkit-scrollbar-thumb { border: 2px solid transparent; border-radius: 9999px; background: var(--thumb) padding-box; }
        ::-webkit-scrollbar-thumb:hover { background: var(--thumb-hover) padding-box; }
        @supports not selector(::-webkit-scrollbar) {
            * { scrollbar-width: thin; scrollbar-color: var(--thumb) transparent; }
        }
    `;
    document.head.append(style);

    // ttyd makes its xterm a moment after the page loads and exposes it as window.term; until then the theme waits.
    let theme = null;
    let waiting = null;

    const applyTheme = () => {
        if (!window.term) {
            waiting ??= setInterval(applyTheme, 100);

            return;
        }

        clearInterval(waiting);
        waiting = null;
        window.term.options.theme = theme.colors;
        document.documentElement.classList.toggle(
            'light',
            theme.kind === 'light',
        );
        document.body.style.background = theme.colors.background;
    };

    window.addEventListener('message', (event) => {
        if (
            event.source === window.parent &&
            event.data?.onedrop === 'theme' &&
            event.data.colors
        ) {
            theme = event.data;
            applyTheme();
        }
    });

    const mac = /Mac|iPhone|iPad/.test(navigator.platform);

    window.addEventListener(
        'keydown',
        (event) => {
            const modifier = mac
                ? event.metaKey && !event.ctrlKey
                : event.ctrlKey && !event.metaKey;

            if (
                modifier &&
                !event.shiftKey &&
                !event.altKey &&
                event.key.toLowerCase() === 'p'
            ) {
                event.preventDefault();
                event.stopImmediatePropagation();
                window.parent.postMessage({ onedrop: 'quick-open' }, '*');
            }
        },
        true,
    );

    const reported = { true: 0, false: 0 };
    const report = (move) => {
        const now = Date.now();

        if (now - reported[move] < 5000) {
            return;
        }

        reported[move] = now;
        window.parent.postMessage({ onedrop: 'activity', move }, '*');
    };

    for (const name of ['keydown', 'pointerdown', 'wheel']) {
        window.addEventListener(name, () => report(false), {
            capture: true,
            passive: true,
        });
    }

    window.addEventListener('pointermove', () => report(true), {
        capture: true,
        passive: true,
    });

    // Links that run onto the next rows (TAB-001). tmux redraws every row on its own, so xterm never knows a long
    // URL (Claude Code's sign-in link) was wrapped, and ttyd's link finder linked only its first row: a cut-off,
    // broken address. This one joins a URL that reaches the right edge with the next row's start, and goes first
    // so the first-row-only link doesn't win.
    const url =
        /(https?|HTTPS?):[/]{2}[^\s"'!*(){}|\\^<>`]*[^\s"':,.!?{}|\\^~[\]`()<>]/g;

    const linkAcrossRows = (term) => {
        const buffer = () => term.buffer.active;

        // A row's text, with the column each character sits in (wide characters take two).
        const read = (y) => {
            const line = buffer().getLine(y);
            const text = [];
            const columns = [];

            if (!line) {
                return null;
            }

            for (let x = 0; x < term.cols; x++) {
                const cell = line.getCell(x);

                if (!cell || cell.getWidth() === 0) {
                    continue;
                }

                for (const char of cell.getChars() || ' ') {
                    text.push(char);
                    columns.push(x);
                }
            }

            while (text.length && text[text.length - 1] === ' ') {
                text.pop();
                columns.pop();
            }

            return { text: text.join(''), columns, wrapped: line.isWrapped };
        };

        // Whether row y's last word is a URL that goes on at the start of the row below.
        const runsOn = (y, depth = 0) => {
            const row = read(y);
            const next = read(y + 1);

            if (!row || !next || !row.text || !next.text.trim()) {
                return false;
            }

            if (next.wrapped) {
                return true;
            }

            if (
                row.columns[row.columns.length - 1] < term.cols - 3 ||
                /^\s*["'<>`]/.test(next.text)
            ) {
                return false;
            }

            const word = row.text.match(/\S+$/)[0];

            if (/https?:\/\//i.test(word)) {
                return true;
            }

            // A row that's all one word may be the middle of a URL begun above.
            return word === row.text.trimStart() && depth < 20
                ? runsOn(y - 1, depth + 1)
                : false;
        };

        return {
            provideLinks(row, callback) {
                const y = row - 1;
                let first = y;

                while (first > 0 && y - first < 20 && runsOn(first - 1)) {
                    first--;
                }

                let text = '';
                const cells = [];

                for (let at = first; at - first < 40; at++) {
                    const part = read(at);

                    if (!part) {
                        break;
                    }

                    const start =
                        at === first || part.wrapped
                            ? 0
                            : part.text.length - part.text.trimStart().length;
                    text += part.text.slice(start);
                    part.columns
                        .slice(start)
                        .forEach((x) => cells.push({ x, y: at }));

                    if (at >= y && !runsOn(at)) {
                        break;
                    }
                }

                const links = [];

                for (const match of text.matchAll(url)) {
                    const from = cells[match.index];
                    const to = cells[match.index + match[0].length - 1];

                    if (from.y > y || to.y < y) {
                        continue;
                    }

                    links.push({
                        text: match[0],
                        range: {
                            start: { x: from.x + 1, y: from.y + 1 },
                            end: { x: to.x + 1, y: to.y + 1 },
                        },
                        activate: (event, address) => {
                            const opened = window.open();

                            if (opened) {
                                opened.opener = null;
                                opened.location.href = address;
                            }
                        },
                    });
                }

                callback(links.length ? links : undefined);
            },
        };
    };

    const addLinks = () => {
        const term = window.term;

        if (!term?.registerLinkProvider || !term.buffer) {
            return false;
        }

        const provider = linkAcrossRows(term);
        term.registerLinkProvider(provider);

        // Before ttyd's own link finder, whose first-row-only links would otherwise hide these.
        const providers = term._core?._linkProviderService?.linkProviders;

        if (Array.isArray(providers) && providers.includes(provider)) {
            providers.splice(providers.indexOf(provider), 1);
            providers.unshift(provider);
        }

        return true;
    };

    let tries = 0;
    const linking = setInterval(() => {
        if (addLinks() || ++tries > 100) {
            clearInterval(linking);
        }
    }, 100);
})();
