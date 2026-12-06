#!/usr/bin/env node
/**
 * Starts a project's app when it has no .onedrop/dev (LOCAL-008): the usual way for its kind, when there's exactly one.
 * start.sh runs the script this writes; with two possible ways, or none it knows, the preview shows the placeholder
 * with the reason instead, and the agent writes .onedrop/dev.
 *
 *   node app-start.mjs plan     how the app starts, in one line; exit 3 with the reason when it can't tell, and 4 when
 *                               the folder has no app yet
 *   node app-start.mjs script   the bash script that starts it (the same exits, the reason on stderr)
 */
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';

const workspace = process.env.ONEDROP_WORKSPACE || '/workspace';
const composeTool = process.env.ONEDROP_COMPOSE_TOOL || '/opt/onedrop/compose';
const docker = process.env.ONEDROP_DOCKER === '1';

const CANT_TELL = 3;
const NOTHING = 4;

const has = (file) => fs.existsSync(path.join(workspace, file));
const text = (file) => {
    try {
        return fs.readFileSync(path.join(workspace, file), 'utf8');
    } catch {
        return null;
    }
};
const json = (file) => {
    try {
        return JSON.parse(text(file) ?? '');
    } catch {
        return null;
    }
};
const quote = (value) => `'${String(value).replaceAll("'", "'\\''")}'`;

/** Why the app can't be started by itself, or that there's nothing to start. */
class CantStart extends Error {
    constructor(reason, code = CANT_TELL) {
        super(reason);
        this.code = code;
    }
}

const NO_DOCKER =
    "Docker isn't on in this sandbox (an admin turns on Docker inside sandboxes in Settings → Sandboxes)";

/** The repository's Docker Compose stack, from `compose plan`: its files, services, preview port, whether the app is in it. */
function composeStack() {
    if (
        ![
            'compose.yaml',
            'compose.yml',
            'docker-compose.yaml',
            'docker-compose.yml',
        ].some(has)
    ) {
        return null;
    }

    try {
        return JSON.parse(
            execFileSync('bash', [composeTool, 'plan'], {
                env: { ...process.env, ONEDROP_WORKSPACE: workspace },
                encoding: 'utf8',
                stdio: ['ignore', 'pipe', 'pipe'],
            }),
        );
    } catch (error) {
        const said = String(error.stderr ?? '')
            .trim()
            .split('\n')
            .filter(Boolean)
            .at(-1);

        throw new CantStart(
            `its Docker Compose file can't be read${said ? ` (${said})` : ''}`,
        );
    }
}

/** The package manager the lockfile (or `packageManager`) names, and its commands. */
function packageManager(pkg) {
    const named = String(pkg.packageManager ?? '').split('@')[0];
    const pick = (name, lockfiles) => named === name || lockfiles.some(has);

    if (pick('pnpm', ['pnpm-lock.yaml'])) {
        return {
            name: 'pnpm',
            install: 'corepack pnpm install',
            run: 'corepack pnpm run',
            exec: 'corepack pnpm exec',
            dashes: false,
        };
    }

    if (pick('yarn', ['yarn.lock'])) {
        return {
            name: 'yarn',
            install: 'corepack yarn install',
            run: 'corepack yarn run',
            exec: 'corepack yarn',
            dashes: false,
        };
    }

    if (pick('bun', ['bun.lockb', 'bun.lock'])) {
        return {
            name: 'bun',
            install: 'bun install',
            run: 'bun run',
            exec: 'bunx',
            dashes: false,
        };
    }

    return {
        name: 'npm',
        install: 'npm install --no-audit --no-fund',
        run: 'npm run',
        exec: 'npx',
        dashes: true,
    };
}

/** Dev servers that ignore $PORT and take `--port` instead. */
const PORT_FLAG =
    /^(?:npx\s+)?(?:vite|astro|react-router|ng|nuxi|nuxt|vue-cli-service|webpack|webpack-dev-server)(?:\s|$)/;

function node() {
    const pkg = json('package.json');

    if (!pkg) {
        return null;
    }

    const scripts = pkg.scripts ?? {};
    const script = scripts.dev ? 'dev' : scripts.start ? 'start' : null;
    const workspaces =
        Boolean(pkg.workspaces) ||
        ['pnpm-workspace.yaml', 'turbo.json', 'nx.json', 'lerna.json'].some(
            has,
        );

    return { pkg, script, workspaces, manager: packageManager(pkg) };
}

function nodePlan({ script, pkg, manager }) {
    const flag = PORT_FLAG.test(String(pkg.scripts[script]).trim())
        ? `${manager.dashes ? ' --' : ''} --port "$PORT"`
        : '';

    return {
        how: `${manager.name} run ${script} (package.json's ${script} script)`,
        lines: [manager.install, `exec ${manager.run} ${script}${flag}`],
    };
}

function laravelPlan(app) {
    const lines = [
        'composer install --no-interaction',
        'if [ ! -f .env ] && [ -f .env.example ]; then cp .env.example .env; fi',
        "if [ -f .env ] && ! grep -q '^APP_KEY=.' .env; then php artisan key:generate --force --no-interaction; fi",
        'php artisan migrate --force --no-interaction',
    ];

    // The preview only reaches $PORT, so the assets are built on every change rather than served by Vite's dev server;
    // the old build stays while a new one is written (as guides/laravel.md has it).
    const assets =
        app &&
        [
            'vite.config.js',
            'vite.config.ts',
            'vite.config.mjs',
            'vite.config.mts',
        ].some(has);

    if (assets) {
        lines.push(
            app.manager.install,
            'rm -f public/hot',
            `${app.manager.exec} vite build --watch --emptyOutDir=false &`,
        );
    }

    lines.push(
        'php artisan queue:listen --tries=1 &',
        'exec php artisan serve --host=0.0.0.0 --port="$PORT"',
    );

    return {
        how: `php artisan serve (Laravel), with its migrations, queue${assets ? ' and assets' : ''}`,
        lines,
    };
}

function djangoPlan() {
    const pyproject = text('pyproject.toml') ?? '';
    // Outside the folder: a worktree's .venv may be the host's, built for another system.
    const lines = ['VENV="$HOME/.onedrop-venv"'];

    if (has('uv.lock') || /^\[project\]/m.test(pyproject)) {
        lines.push('UV_PROJECT_ENVIRONMENT="$VENV" uv sync');
    } else if (has('requirements.txt')) {
        lines.push(
            '[ -x "$VENV/bin/python" ] || python3 -m venv "$VENV"',
            '"$VENV/bin/pip" install -q -r requirements.txt',
        );
    } else {
        throw new CantStart(
            "its Django app's packages aren't in uv's or pip's form (pyproject.toml's [project] or requirements.txt)",
        );
    }

    lines.push(
        '"$VENV/bin/python" manage.py migrate --noinput',
        'exec "$VENV/bin/python" manage.py runserver 0.0.0.0:"$PORT"',
    );

    return {
        how: 'python manage.py runserver (Django), after its migrations',
        lines,
    };
}

/** What kind of app the folder holds, when onedrop doesn't start that kind itself. */
function unknownKind() {
    const kinds = [
        ['Gemfile', 'a Ruby app (Gemfile)'],
        ['go.mod', 'a Go app (go.mod)'],
        ['Cargo.toml', 'a Rust app (Cargo.toml)'],
        ['mix.exs', 'an Elixir app (mix.exs)'],
        ['pom.xml', 'a Java app (pom.xml)'],
        ['build.gradle', 'a Java app (build.gradle)'],
        ['build.gradle.kts', 'a Kotlin app (build.gradle.kts)'],
        ['composer.json', "a PHP app that isn't Laravel"],
        ['pyproject.toml', "a Python app that isn't Django"],
        ['requirements.txt', "a Python app that isn't Django"],
        ['Dockerfile', 'a Dockerfile with no Compose file'],
        ['Procfile', 'a Procfile'],
        ['index.html', 'an index.html'],
    ];
    const found = kinds.find(([file]) => has(file));

    return found ? found[1] : null;
}

function decide() {
    const compose = composeStack();

    if (compose?.app) {
        if (!docker) {
            throw new CantStart(`it runs in Docker Compose, and ${NO_DOCKER}`);
        }

        if (!compose.preview) {
            throw new CantStart(
                'it runs in Docker Compose, and no service publishes a port to show',
            );
        }

        return {
            how: `docker compose up (port ${compose.preview.port}, service ${compose.preview.name})`,
            lines: [
                `export COMPOSE_FILE=${quote(compose.files)}`,
                `exec /opt/onedrop/compose up --preview ${compose.preview.port}`,
            ],
        };
    }

    const app = node();
    const laravel = has('artisan') && has('composer.json');
    const django = has('manage.py');

    if (laravel && django) {
        throw new CantStart(
            'it has both a Laravel app (artisan) and a Django app (manage.py)',
        );
    }

    if (django && app?.script === 'dev') {
        throw new CantStart(
            'it has a Django app (manage.py) and a package.json dev script, and either could be what serves its pages',
        );
    }

    let plan = null;

    if (laravel) {
        plan = laravelPlan(app);
    } else if (django) {
        plan = djangoPlan();
    } else if (app?.workspaces) {
        throw new CantStart(
            "it holds several packages (a workspace), so which one is the app isn't clear",
        );
    } else if (app?.script) {
        plan = nodePlan(app);
    } else if (app) {
        throw new CantStart('its package.json has no dev or start script');
    }

    if (!plan) {
        if (compose?.preview && compose.preview.rank < 99) {
            if (!docker) {
                throw new CantStart(
                    `it runs in Docker Compose, and ${NO_DOCKER}`,
                );
            }

            return {
                how: `docker compose up (port ${compose.preview.port}, service ${compose.preview.name})`,
                lines: [
                    `export COMPOSE_FILE=${quote(compose.files)}`,
                    `exec /opt/onedrop/compose up --preview ${compose.preview.port}`,
                ],
            };
        }

        const kind = unknownKind();

        if (kind) {
            throw new CantStart(
                `it looks like ${kind}, and onedrop only starts Node, Laravel, Django and Docker Compose apps by itself`,
            );
        }

        throw new CantStart(
            compose
                ? 'its Docker Compose file has no app or web port in it'
                : 'there is no app here yet',
            compose ? CANT_TELL : NOTHING,
        );
    }

    // The app's own services (databases, Redis) from its Compose file, before the app.
    if (compose) {
        if (!docker) {
            throw new CantStart(
                `it needs its Docker Compose services, and ${NO_DOCKER}`,
            );
        }

        plan.how += `, after its Docker Compose services (${compose.services.join(', ')})`;
        plan.lines.unshift(
            `export COMPOSE_FILE=${quote(compose.files)}`,
            'for _ in $(seq 1 120); do docker info >/dev/null 2>&1 && break; sleep 0.5; done',
            'docker compose up --detach --wait || echo "onedrop: not every Docker Compose service started; see docker compose ps"',
        );
    }

    return plan;
}

function script(plan) {
    return [
        '#!/usr/bin/env bash',
        `# Written by onedrop for a repository with no .onedrop/dev: ${plan.how}.`,
        '# To start the app another way, save this as .onedrop/dev and change it.',
        'set -e',
        `cd ${quote(workspace)}`,
        'export COREPACK_ENABLE_DOWNLOAD_PROMPT=0',
        `echo ${quote(`onedrop: starting with ${plan.how}. Write .onedrop/dev to start it another way.`)}`,
        ...plan.lines,
        '',
    ].join('\n');
}

const command = process.argv[2];

if (!['plan', 'script'].includes(command)) {
    console.error('Usage: app-start.mjs plan | script');
    process.exit(2);
}

try {
    if (fs.existsSync(path.join(workspace, '.onedrop/dev'))) {
        console.log(
            command === 'plan'
                ? '.onedrop/dev'
                : `#!/usr/bin/env bash\ncd ${quote(workspace)}\nexec ./.onedrop/dev\n`,
        );
        process.exit(0);
    }

    const plan = decide();

    console.log(command === 'plan' ? plan.how : script(plan));
} catch (error) {
    if (!(error instanceof CantStart)) {
        throw error;
    }

    (command === 'plan' ? console.log : console.error)(error.message);
    process.exit(error.code);
}
