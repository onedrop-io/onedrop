#!/usr/bin/env node
// Records RECIPE-011's video, "Every worktree, running at its own URL" (VIDEO-001), for real: the onedrop command on a
// small real app (roastery/: a dashboard on Postgres, started by its .onedrop/dev) with three coding agents' worktrees
// (agents/*.patch). Each command runs in a terminal of its own size and is recorded with its timing (cast.py); the
// browser pictures and the screen recording of a worktree waking are of the real addresses. The Worktrees composition
// (src/Worktrees.tsx) plays it all back; nothing on screen is drawn.
//
// Needs Docker and the onedrop command on this computer (OneDrop's daemon or `onedrop up` serves the addresses), and
// `npx playwright install chromium` once. Run from the repository:
//
//   node resources/videos/record/worktrees.mjs        then composer videos:render every-worktree-running
//
// It writes storage/app/videos/every-worktree-running (film.json, shots/, clips/) and removes its stacks when done.
import { execFileSync, spawnSync } from 'node:child_process';
import {
    copyFileSync,
    cpSync,
    existsSync,
    mkdirSync,
    readFileSync,
    realpathSync,
    rmSync,
    writeFileSync,
} from 'node:fs';
import { homedir, platform, tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright';

const HERE = dirname(fileURLToPath(import.meta.url));
const ROOT = join(HERE, '../../..');
const OUT = join(ROOT, 'storage/app/videos/every-worktree-running');
// The repository's folder is named `shop`, so its addresses are http://<worktree>.shop.localhost:7400.
// Its real path (macOS's temporary folder is a symlink), as git and onedrop print it.
const WORK = join(realpathSync(tmpdir()), 'onedrop-film');
const REPO = join(WORK, 'shop');
const SHOWN_AS = '~/code';
const AGENTS = {
    'fix-refunds': 'claude/fix-refunds',
    'dark-mode': 'codex/dark-mode',
    'order-search': 'cursor/order-search',
};
const PAGE = { width: 1440, height: 810 };
const CONFIG =
    platform() === 'darwin'
        ? join(homedir(), 'Library/Application Support/onedrop')
        : join(
              process.env.XDG_CONFIG_HOME ?? join(homedir(), '.config'),
              'onedrop',
          );
const STACKS = join(CONFIG, 'stacks.json');
// Another build of the command, e.g. one not released yet: ONEDROP=desktop/target/release/onedrop.
const ONEDROP = process.env.ONEDROP ?? 'onedrop';
const author = {
    GIT_AUTHOR_NAME: 'Sam',
    GIT_AUTHOR_EMAIL: 'sam@example.com',
    GIT_COMMITTER_NAME: 'Sam',
    GIT_COMMITTER_EMAIL: 'sam@example.com',
};

const address = (worktree) => `http://${worktree}.shop.localhost:7400`;

function run(command, args, cwd = REPO) {
    return execFileSync(command, args, {
        cwd,
        env: { ...process.env, ...author },
        encoding: 'utf8',
    });
}

/** Run a command in a terminal and keep what it printed, and when (cast.py). */
function cast(name, cwd, ...command) {
    const file = join(WORK, `${name}.json`);
    const result = spawnSync(
        'python3',
        [join(HERE, 'cast.py'), file, cwd, ...command],
        { stdio: ['ignore', 'ignore', 'inherit'] },
    );

    if (result.status !== 0) {
        throw new Error(`${name}: ${command.join(' ')} failed`);
    }

    const recorded = JSON.parse(readFileSync(file, 'utf8'));

    // The folder it ran in, as a developer's would read.
    return {
        command: command.join(' ').replace(ONEDROP, 'onedrop'),
        events: recorded.events.map(([at, text]) => [
            at,
            text.replaceAll(WORK, SHOWN_AS),
        ]),
        exit: recorded.exit,
    };
}

/** Wait until the worktree's address shows the app. */
async function answers(worktree, seconds = 300) {
    for (let i = 0; i < seconds; i++) {
        const page = await fetch(address(worktree))
            .then((response) => response.text())
            .catch(() => '');

        if (page.includes('<title>Roastery')) {
            return;
        }

        await new Promise((resolve) => setTimeout(resolve, 1000));
    }

    throw new Error(`${worktree} never answered at ${address(worktree)}`);
}

function makeRepository() {
    rmSync(WORK, { recursive: true, force: true });
    mkdirSync(REPO, { recursive: true });
    cpSync(join(HERE, 'roastery'), REPO, { recursive: true });
    run('chmod', ['+x', '.onedrop/dev']);
    run('git', ['init', '-q', '-b', 'main']);
    run('git', ['add', '-A']);
    run('git', ['commit', '-qm', 'Roastery orders dashboard']);
    writeFileSync(join(REPO, '.git/info/exclude'), '.worktrees\n', {
        flag: 'a',
    });

    for (const [worktree, branch] of Object.entries(AGENTS)) {
        const path = join(REPO, '.worktrees', worktree);
        run('git', ['worktree', 'add', '-q', '-b', branch, path]);
        run('git', ['apply', join(HERE, 'agents', `${worktree}.patch`)], path);
        run('git', ['commit', '-qam', worktree], path);
    }
}

/** `onedrop status` lists every repository on this computer; only the film's is shown while it's recorded. */
function onlyThisRepository(during) {
    const saved = existsSync(STACKS) ? readFileSync(STACKS, 'utf8') : null;

    try {
        if (saved) {
            const stacks = JSON.parse(saved);
            stacks.repositories = stacks.repositories.filter(
                (repository) => repository.path === REPO,
            );
            writeFileSync(STACKS, JSON.stringify(stacks, null, 2));
        }

        return during();
    } finally {
        if (saved) {
            const now = JSON.parse(readFileSync(STACKS, 'utf8'));
            const before = JSON.parse(saved);
            // Keep the film's own registration until it's taken down.
            before.repositories = [
                ...before.repositories.filter(
                    (repository) => repository.path !== REPO,
                ),
                ...now.repositories,
            ];
            writeFileSync(STACKS, JSON.stringify(before, null, 2));
        }
    }
}

/** A worktree's page, at twice its pixels. */
async function shoot(browser, worktree, file) {
    const page = await browser.newPage({
        viewport: PAGE,
        deviceScaleFactor: 2,
    });
    await page.goto(address(worktree));
    await page.waitForFunction(() => document.title.includes('Roastery'));
    await page.screenshot({ path: join(OUT, 'shots', file) });
    await page.close();
}

/** Opening a worktree nobody opened yet, recorded from Chrome's screencast with each frame's own time. */
async function recordWake(browser, worktree) {
    const frames = join(WORK, 'wake');
    mkdirSync(frames, { recursive: true });
    const context = await browser.newContext({
        viewport: PAGE,
        deviceScaleFactor: 2,
    });
    const page = await context.newPage();
    const cdp = await context.newCDPSession(page);
    const shots = [];
    cdp.on('Page.screencastFrame', async ({ data, metadata, sessionId }) => {
        const file = join(
            frames,
            `${String(shots.length).padStart(5, '0')}.jpg`,
        );
        writeFileSync(file, Buffer.from(data, 'base64'));
        shots.push({ file, at: metadata.timestamp });
        await cdp
            .send('Page.screencastFrameAck', { sessionId })
            .catch(() => {});
    });
    await page.goto('about:blank');
    await cdp.send('Page.startScreencast', {
        format: 'jpeg',
        quality: 92,
        maxWidth: PAGE.width * 2,
        maxHeight: PAGE.height * 2,
    });
    const start = Date.now() / 1000;
    await page.goto(address(worktree)).catch(() => {});
    await page.waitForFunction(
        () => document.title.includes('Roastery'),
        null,
        { timeout: 300000, polling: 200 },
    );
    const appShownAt = Date.now() / 1000 - start;
    await page.waitForTimeout(3000);
    await cdp.send('Page.stopScreencast');
    const end = Date.now() / 1000;
    await context.close();

    // Each picture for as long as it was on screen.
    const list = shots.map(
        (shot, index) =>
            `file '${shot.file}'\nduration ${((shots[index + 1]?.at ?? end) - shot.at).toFixed(3)}`,
    );
    writeFileSync(
        join(frames, 'list.txt'),
        `${list.join('\n')}\nfile '${shots.at(-1).file}'\n`,
    );
    execFileSync('ffmpeg', [
        '-y',
        '-loglevel',
        'error',
        '-f',
        'concat',
        '-safe',
        '0',
        '-i',
        join(frames, 'list.txt'),
        '-vf',
        `fps=30,scale=${PAGE.width * 2}:${PAGE.height * 2}:flags=lanczos,format=yuv420p`,
        '-c:v',
        'libx264',
        '-crf',
        '16',
        '-preset',
        'slow',
        join(OUT, 'clips/wake.mp4'),
    ]);

    return {
        src: 'clips/wake.mp4',
        appShownAt:
            Math.round((appShownAt - (shots[0].at - start)) * 100) / 100,
    };
}

function takeDown() {
    for (const worktree of [...Object.keys(AGENTS), '']) {
        const path = worktree ? join(REPO, '.worktrees', worktree) : REPO;
        spawnSync(ONEDROP, ['down', '--yes'], { cwd: path, stdio: 'ignore' });
    }

    if (existsSync(STACKS)) {
        const stacks = JSON.parse(readFileSync(STACKS, 'utf8'));
        stacks.repositories = stacks.repositories.filter(
            (repository) => repository.path !== REPO,
        );
        writeFileSync(STACKS, JSON.stringify(stacks, null, 2));
    }
}

const worktree = (name) => join(REPO, '.worktrees', name);

rmSync(OUT, { recursive: true, force: true });
mkdirSync(join(OUT, 'shots'), { recursive: true });
mkdirSync(join(OUT, 'clips'), { recursive: true });
makeRepository();
const browser = await chromium.launch();

try {
    const casts = {};
    casts.worktrees = cast(
        'worktrees',
        REPO,
        'git',
        '-c',
        'color.ui=always',
        'worktree',
        'list',
    );
    // The main checkout's stack, its app made by .onedrop/dev (Postgres, the dependencies, its orders).
    casts['up-main'] = cast('up-main', REPO, ONEDROP, 'up');
    await answers('main');
    // Two agents' worktrees, each a copy of the main checkout's files and data.
    casts['up-fix'] = cast('up-fix', worktree('fix-refunds'), ONEDROP, 'up');
    await answers('fix-refunds');
    spawnSync(ONEDROP, ['up'], { cwd: worktree('dark-mode'), stdio: 'ignore' });
    await answers('dark-mode');
    await shoot(browser, 'main', 'main.png');
    await shoot(browser, 'fix-refunds', 'fix.png');
    await shoot(browser, 'dark-mode', 'dark.png');
    casts.test = cast(
        'test',
        worktree('fix-refunds'),
        ONEDROP,
        'exec',
        '--',
        'npm',
        'test',
    );
    // Unused for a while, main and dark mode fall asleep; the last worktree has no copy until it's opened.
    await new Promise((resolve) => setTimeout(resolve, 45000));
    spawnSync('curl', ['-s', '-o', '/dev/null', address('fix-refunds')]);
    casts.status = onlyThisRepository(() =>
        cast('status', worktree('fix-refunds'), ONEDROP, 'status'),
    );
    // Stacks Docker still has from other repositories are listed after it, as gone: not the film's.
    const listed = casts.status.events.map(([, text]) => text).join('');
    const others = listed.indexOf('\n\x1b[1m', listed.indexOf('\x1b[1mshop'));
    casts.status.events = [
        [0, others > 0 ? listed.slice(0, others + 1) : listed],
    ];
    const wake = await recordWake(browser, 'order-search');
    await shoot(browser, 'order-search', 'search.png');

    writeFileSync(
        join(OUT, 'film.json'),
        JSON.stringify(
            {
                composition: 'Worktrees',
                title: 'Every worktree, running',
                tagline: 'its own URL, on your computer',
                audience: 'for developers',
                repository: `${SHOWN_AS}/shop`,
                casts,
                shots: {
                    main: 'shots/main.png',
                    fix: 'shots/fix.png',
                    dark: 'shots/dark.png',
                    search: 'shots/search.png',
                },
                wake,
                picture: 'shots/fix.png',
            },
            null,
            1,
        ),
    );
    console.log(`Recorded into ${OUT}`);
} finally {
    await browser.close();
    takeDown();
}
