// A command in the task's copy, run for the developer's computer (WT-005; docs/plans/worktrees.md, "Tunnel
// channels"): `onedrop exec`, `onedrop shell` and `onedrop logs`. tunnel.mjs hands a WebSocket opened with an `exec`
// ticket to execSession(). The first message names the command; it runs as the sandbox user in the app's folder with
// the app's environment (as start.sh starts the dev server: ~/.onedrop-env, then the organization's secrets), plus
// what the message sets. Output goes back as binary messages `[1 stdout | 2 stderr][bytes]`, input comes as `[0][bytes]`;
// the last message is `{"type": "exit", "code"}`. With `tty`, it runs on a terminal (pty-exec.py) that can be resized.
import { spawn } from 'node:child_process';
import { realpathSync, statSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

export const APP_DIR = process.env.ONEDROP_APP_DIR || '/workspace';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const PTY = path.join(HERE, 'pty-exec.py');
const ORG_SECRETS = path.join(HERE, 'org-secrets');
const STDIN = 0;
const STDOUT = 1;
const STDERR = 2;
/** After the connection goes, the command gets SIGHUP, then SIGKILL this much later if it's still running. */
const KILL_AFTER_MS = 5000;

// Loads the app's environment, then the message's own variables (NUL-separated, base64), then runs the command in
// the folder asked for. $1 is the folder; the rest is the command.
const ENTRY = [
    'if [ -f "$HOME/.onedrop-env" ]; then set -a; . "$HOME/.onedrop-env"; set +a; fi',
    `if [ -f ${quote(ORG_SECRETS)} ]; then . ${quote(ORG_SECRETS)}; fi`,
    'if [ -n "${ONEDROP_EXEC_ENV:-}" ]; then',
    '    while IFS= read -r -d "" __onedrop_kv; do export "$__onedrop_kv"; done < <(printf "%s" "$ONEDROP_EXEC_ENV" | base64 -d)',
    '    unset __onedrop_kv',
    'fi',
    'unset ONEDROP_EXEC_ENV',
    'cd -- "$1" || exit 126',
    'shift',
    'exec "$@"',
].join('\n');

const SIGNALS = new Set([
    'SIGINT',
    'SIGTERM',
    'SIGHUP',
    'SIGQUIT',
    'SIGKILL',
    'SIGUSR1',
    'SIGUSR2',
    'SIGWINCH',
    'SIGTSTP',
    'SIGCONT',
]);

function quote(value) {
    return `'${String(value).replaceAll("'", "'\\''")}'`;
}

function size(value, fallback) {
    return Number.isInteger(value) && value > 0 && value < 10000
        ? value
        : fallback;
}

/** The command from the first message, or an error message. */
export function parseExec(message, root = APP_DIR) {
    if (message?.type !== 'exec') {
        return { error: 'The first message must be an exec.' };
    }

    const { argv, cwd, env, tty } = message;

    if (
        !Array.isArray(argv) ||
        argv.length === 0 ||
        argv.some((arg) => typeof arg !== 'string' || arg.includes('\0'))
    ) {
        return { error: 'argv must be a list of strings, the program first.' };
    }

    let realRoot;

    try {
        realRoot = realpathSync(root);
    } catch {
        return { error: `The app's folder (${root}) doesn't exist.` };
    }

    let dir = realRoot;

    if (cwd !== undefined && cwd !== null && cwd !== '' && cwd !== '.') {
        if (
            typeof cwd !== 'string' ||
            cwd.startsWith('/') ||
            cwd.includes('\0') ||
            cwd.split('/').includes('..')
        ) {
            return { error: `Refused folder: ${JSON.stringify(cwd)}` };
        }

        try {
            dir = realpathSync(path.join(realRoot, cwd));
        } catch {
            return { error: `No folder ${cwd} in the app.` };
        }

        if (dir !== realRoot && !dir.startsWith(realRoot + path.sep)) {
            return { error: `${cwd} is outside the app's folder.` };
        }

        if (!statSync(dir).isDirectory()) {
            return { error: `${cwd} isn't a folder.` };
        }
    }

    const variables = [];

    if (env !== undefined && env !== null) {
        if (typeof env !== 'object' || Array.isArray(env)) {
            return { error: 'env must be an object of names and values.' };
        }

        for (const [name, value] of Object.entries(env)) {
            if (
                !/^[A-Za-z_][A-Za-z0-9_]*$/.test(name) ||
                typeof value !== 'string' ||
                value.includes('\0')
            ) {
                return { error: `Refused variable: ${name}` };
            }

            variables.push(`${name}=${value}\0`);
        }
    }

    return {
        argv,
        dir,
        env: variables.length
            ? Buffer.from(variables.join('')).toString('base64')
            : null,
        tty: tty === true,
        cols: size(message.cols, 80),
        rows: size(message.rows, 24),
    };
}

/** Run one command for a WebSocket (tunnel.mjs's: on('message'|'close'|'drain'), send, sendJson, close). */
export function execSession(ws, { root = APP_DIR } = {}) {
    let child = null;
    let control = null;
    let exited = false;
    let pending = [];

    const send = (stream, chunk) => {
        const frame = Buffer.allocUnsafe(chunk.length + 1);
        frame[0] = stream;
        chunk.copy(frame, 1);

        return ws.send(frame);
    };

    const refuse = (message) => {
        ws.sendJson({ type: 'error', message });
        ws.close(1008, 'Refused');
    };

    const start = (command) => {
        const entry = [
            '-c',
            ENTRY,
            'onedrop-exec',
            command.dir,
            ...command.argv,
        ];
        const env = { ...process.env };
        delete env.ONEDROP_EXEC_ENV;

        if (command.tty) {
            env.TERM = 'xterm-256color';
        }

        if (command.env) {
            env.ONEDROP_EXEC_ENV = command.env;
        }

        if (command.tty) {
            child = spawn(
                'python3',
                [
                    PTY,
                    String(command.cols),
                    String(command.rows),
                    '--',
                    'bash',
                    ...entry,
                ],
                {
                    cwd: command.dir,
                    env,
                    detached: true,
                    stdio: ['pipe', 'pipe', 'pipe', 'pipe'],
                },
            );
            control = child.stdio[3];
            control.on('error', () => {});
        } else {
            child = spawn('bash', entry, {
                cwd: command.dir,
                env,
                detached: true,
                stdio: ['pipe', 'pipe', 'pipe'],
            });
        }

        child.stdin.on('error', () => {});

        for (const [stream, which] of [
            [child.stdout, STDOUT],
            [child.stderr, STDERR],
        ]) {
            stream.on('data', (chunk) => {
                if (!send(which, chunk)) {
                    child.stdout.pause();
                    child.stderr.pause();
                }
            });
        }

        ws.on('drain', () => {
            child.stdout.resume();
            child.stderr.resume();
        });

        child.on('error', (error) => {
            if (!exited) {
                exited = true;
                send(STDERR, Buffer.from(`${error.message}\n`));
                ws.sendJson({ type: 'exit', code: 127 });
                ws.close(1000);
            }
        });

        // 'close' comes after the output streams ended, so nothing is cut off.
        child.on('close', (code, signal) => {
            if (exited) {
                return;
            }

            exited = true;
            const signals = {
                SIGHUP: 1,
                SIGINT: 2,
                SIGQUIT: 3,
                SIGKILL: 9,
                SIGTERM: 15,
            };
            ws.sendJson({
                type: 'exit',
                code: code ?? 128 + (signals[signal] ?? 0),
            });
            ws.close(1000);
        });

        for (const message of pending) {
            handle(message.data, message.binary);
        }

        pending = [];
    };

    const signal = (name) => {
        if (!child || exited) {
            return;
        }

        if (control) {
            control.write(`signal ${name}\n`);

            return;
        }

        try {
            process.kill(-child.pid, name);
        } catch {}
    };

    const handle = (data, binary) => {
        if (binary) {
            if (data.length && data[0] === STDIN && !child.stdin.destroyed) {
                child.stdin.write(data.subarray(1));
            }

            return;
        }

        let message;

        try {
            message = JSON.parse(data);
        } catch {
            return;
        }

        if (message?.type === 'stdin_eof') {
            // On a terminal, the end of input is ^D, which the terminal turns into EOF for the program.
            if (control) {
                child.stdin.write('\x04');
            } else {
                child.stdin.end();
            }
        } else if (message?.type === 'resize' && control) {
            control.write(
                `resize ${size(message.cols, 80)} ${size(message.rows, 24)}\n`,
            );
        } else if (message?.type === 'signal' && SIGNALS.has(message.name)) {
            signal(message.name);
        }
    };

    ws.on('message', (data, binary) => {
        if (child) {
            return handle(data, binary);
        }

        if (binary) {
            pending.push({ data, binary });

            return;
        }

        let message;

        try {
            message = JSON.parse(data);
        } catch {
            return refuse('Messages must be JSON.');
        }

        const command = parseExec(message, root);

        if (command.error) {
            return refuse(command.error);
        }

        start(command);
    });

    ws.on('close', () => {
        if (!child || exited) {
            return;
        }

        signal('SIGHUP');
        setTimeout(() => {
            if (!exited) {
                if (control) {
                    control.write('signal SIGKILL\n');
                }

                try {
                    process.kill(-child.pid, 'SIGKILL');
                } catch {}
            }
        }, KILL_AFTER_MS).unref();
    });
}
