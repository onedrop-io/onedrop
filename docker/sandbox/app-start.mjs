#!/usr/bin/env node
/**
 * Starts a project's app when it has no .onedrop/dev (LOCAL-008): the usual way for its kind, when there's exactly one.
 * start.sh runs the script this writes; with two possible ways, or none it knows, the preview shows the placeholder
 * with the reason instead, and the agent writes .onedrop/dev.
 *
 *   node app-start.mjs plan     how the app starts, in one line; exit 3 with the reason when it can't tell, and 4 when
 *                               the folder has no app yet
 *   node app-start.mjs script   the bash script that starts it (the same exits, the reason on stderr)
 *
 * Languages the image doesn't have (Ruby, Rust, Java, Elixir, .NET, Hugo) come from mise, and Go, Deno and Bun from
 * onedrop-tool, all installed on first use under ~/.cache/onedrop (one volume shared by every local stack). Packages
 * and builds live there or in the container's home, never in the folder: a worktree's folder can hold the host's,
 * built for another system.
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
const list = (folder = '.') => {
    try {
        return fs.readdirSync(path.join(workspace, folder), {
            withFileTypes: true,
        });
    } catch {
        return [];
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

/** Shared by every language's lines: where tools and packages go, and `use`, which puts a mise tool on PATH. */
const CACHE = '"$HOME/.cache/onedrop"';
const MISE = [
    `export MISE_DATA_DIR=${CACHE}/mise MISE_CACHE_DIR=${CACHE}/mise-cache MISE_YES=1`,
    // Bob's Erlang builds are for Ubuntu; 22.04's run on the image's Debian.
    'export MISE_ERLANG_PRECOMPILED_OS=ubuntu-22.04',
    'use() { mise install --quiet "$@" && eval "$(mise env --shell bash "$@")"; }',
];

/** A tool's version from the repository: .tool-versions, mise.toml, then the tool's own files; else `fallback`. */
function version(tool, fallback, ...own) {
    const pinned = (text('.tool-versions') ?? '').match(
        new RegExp(`^${tool}\\s+(\\S+)`, 'm'),
    );

    if (pinned) {
        return pinned[1];
    }

    for (const file of ['mise.toml', '.mise.toml']) {
        const found = (text(file) ?? '').match(
            new RegExp(`^\\s*${tool}\\s*=\\s*["']([^"']+)["']`, 'm'),
        );

        if (found) {
            return found[1];
        }
    }

    for (const read of own) {
        const found = read();

        if (found) {
            return found;
        }
    }

    return fallback;
}

const firstLine = (file) => () =>
    (text(file) ?? '').trim().split('\n')[0]?.trim() || null;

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
        // Docker Compose's own words (a missing env file), not `compose plan`'s closing line, and paths from the
        // folder rather than the sandbox's.
        const said = String(error.stderr ?? '')
            .trim()
            .split('\n')
            .filter(
                (line) =>
                    line &&
                    !/^The compose files .* can't be read\.$/.test(line),
            )
            .at(-1)
            ?.replaceAll(`${workspace}/`, '')
            .replace(/: stat [^:]+: no such file or directory$/, '');

        throw new CantStart(
            `its Docker Compose file can't be read${said ? ` (${said})` : ''}`,
        );
    }
}

function composePlan(compose) {
    if (!docker) {
        throw new CantStart(`it runs in Docker Compose, and ${NO_DOCKER}`);
    }

    return {
        name: 'Docker Compose',
        how: `docker compose up (port ${compose.preview.port}, service ${compose.preview.name})`,
        lines: [
            `export COMPOSE_FILE=${quote(compose.files)}`,
            `exec /opt/onedrop/compose up --preview ${compose.preview.port}`,
        ],
    };
}

// ── Node ───────────────────────────────────────────────────────────────────────────────────────────────────────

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
        name: `package.json's ${script} script`,
        how: `${manager.name} run ${script} (package.json's ${script} script)`,
        lines: [manager.install, `exec ${manager.run} ${script}${flag}`],
    };
}

// ── PHP ────────────────────────────────────────────────────────────────────────────────────────────────────────

const VITE_CONFIG = [
    'vite.config.js',
    'vite.config.ts',
    'vite.config.mjs',
    'vite.config.mts',
];

function laravel(app) {
    if (!has('artisan') || !has('composer.json')) {
        return null;
    }

    const lines = [
        'composer install --no-interaction',
        'if [ ! -f .env ] && [ -f .env.example ]; then cp .env.example .env; fi',
        "if [ -f .env ] && ! grep -q '^APP_KEY=.' .env; then php artisan key:generate --force --no-interaction; fi",
        'php artisan migrate --force --no-interaction',
    ];
    // The preview only reaches $PORT, so the assets are built on every change rather than served by Vite's dev server;
    // the old build stays while a new one is written (as guides/laravel.md has it).
    const assets = app && VITE_CONFIG.some(has);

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
        name: 'Laravel',
        usesPackageJson: true,
        how: `php artisan serve (Laravel), with its migrations, queue${assets ? ' and assets' : ''}`,
        lines,
    };
}

function php(app) {
    const composer = json('composer.json');
    const symfony =
        has('bin/console') &&
        Boolean(composer?.require?.['symfony/framework-bundle']);
    const root = has('public/index.php')
        ? 'public'
        : has('index.php')
          ? '.'
          : null;

    if (has('artisan')) {
        return null;
    }

    if (!root) {
        return composer
            ? {
                  name: 'PHP',
                  hint: 'a PHP app with no index.php (or public/index.php)',
              }
            : null;
    }

    const lines = composer ? ['composer install --no-interaction'] : [];

    if (app?.pkg.scripts?.build) {
        lines.push(app.manager.install, `${app.manager.run} build`);
    }

    lines.push(`exec php -S 0.0.0.0:"$PORT" -t ${root}`);

    return {
        name: symfony ? 'Symfony' : 'PHP',
        usesPackageJson: true,
        how: `php -S on ${root === '.' ? 'the top folder' : 'public/'} (${symfony ? 'Symfony' : 'PHP'})`,
        lines,
    };
}

// ── Python ─────────────────────────────────────────────────────────────────────────────────────────────────────

/** Lines that install the app's Python packages into $VENV, outside the folder. */
function pythonPackages(kind) {
    const pyproject = text('pyproject.toml') ?? '';
    const lines = [
        'VENV="$HOME/.onedrop-venv"',
        `export UV_CACHE_DIR=${CACHE}/uv`,
    ];

    if (has('uv.lock') || /^\[project\]/m.test(pyproject)) {
        lines.push('UV_PROJECT_ENVIRONMENT="$VENV" uv sync');
    } else if (/^\[tool\.poetry\]/m.test(pyproject)) {
        lines.push(
            '[ -x "$VENV/bin/python" ] || uv venv "$VENV"',
            'VIRTUAL_ENV="$VENV" uvx poetry install --no-root',
        );
    } else if (has('requirements.txt')) {
        lines.push(
            '[ -x "$VENV/bin/python" ] || uv venv "$VENV"',
            'uv pip install --python "$VENV/bin/python" -r requirements.txt',
        );
    } else {
        throw new CantStart(
            `its ${kind} app's packages aren't in a form onedrop installs (pyproject.toml, Poetry or requirements.txt)`,
        );
    }

    return lines;
}

function django() {
    if (!has('manage.py')) {
        return null;
    }

    return {
        name: 'Django',
        how: 'python manage.py runserver (Django), after its migrations',
        lines: [
            ...pythonPackages('Django'),
            '"$VENV/bin/python" manage.py migrate --noinput',
            'exec "$VENV/bin/python" manage.py runserver 0.0.0.0:"$PORT"',
        ],
    };
}

/** A FastAPI, Starlette or Flask app: the file that makes it and the variable it's in. */
function pythonWeb() {
    if (has('manage.py') || !['pyproject.toml', 'requirements.txt'].some(has)) {
        return null;
    }

    const files = [
        'main.py',
        'app.py',
        'server.py',
        'api.py',
        'wsgi.py',
        'asgi.py',
    ];
    const candidates = [
        ...files,
        ...['app', 'src', 'api', 'backend'].flatMap((folder) =>
            files.map((file) => `${folder}/${file}`),
        ),
    ];

    for (const file of candidates) {
        const source = text(file) ?? '';
        const asgi = source.match(
            /^(\w+)\s*=\s*(?:FastAPI|Starlette|Litestar)\(/m,
        );
        const flask = source.match(/^(\w+)\s*=\s*Flask\(/m);
        const module = file.replace(/\.py$/, '').replaceAll('/', '.');

        if (asgi) {
            return {
                name: 'FastAPI',
                how: `uvicorn ${module}:${asgi[1]} (a Python web app)`,
                lines: [
                    ...pythonPackages('Python'),
                    `exec "$VENV/bin/python" -m uvicorn ${module}:${asgi[1]} --reload --host 0.0.0.0 --port "$PORT"`,
                ],
            };
        }

        if (flask) {
            return {
                name: 'Flask',
                how: `flask run (${module}:${flask[1]})`,
                lines: [
                    ...pythonPackages('Flask'),
                    `exec "$VENV/bin/python" -m flask --app ${module}:${flask[1]} run --debug --host 0.0.0.0 --port "$PORT"`,
                ],
            };
        }
    }

    return {
        name: 'Python',
        hint: "a Python app that isn't Django, FastAPI or Flask",
    };
}

// ── Ruby ───────────────────────────────────────────────────────────────────────────────────────────────────────

function ruby() {
    const gemfile = text('Gemfile');

    if (gemfile === null) {
        return null;
    }

    const v = version(
        'ruby',
        'latest',
        () => firstLine('.ruby-version')()?.replace(/^ruby-/, ''),
        () => gemfile.match(/^\s*ruby\s+["']([\d.]+)["']/m)?.[1],
    );
    const setup = [
        ...MISE,
        `use ruby@${v}`,
        `export BUNDLE_PATH=${CACHE}/bundle`,
        'bundle install',
    ];

    if (has('config/application.rb') && has('bin/rails')) {
        return { name: 'Rails', usesPackageJson: true, ruby: true, setup, v };
    }

    if (has('_config.yml') && /["']jekyll["']/.test(gemfile)) {
        return {
            name: 'Jekyll',
            how: 'jekyll serve (Jekyll)',
            lines: [
                ...setup,
                'exec bundle exec jekyll serve --host 0.0.0.0 --port "$PORT"',
            ],
        };
    }

    if (has('config.ru')) {
        return {
            name: 'Rack',
            how: 'rackup (config.ru)',
            lines: [
                ...setup,
                'exec bundle exec rackup --host 0.0.0.0 --port "$PORT"',
            ],
        };
    }

    // A Gemfile for tooling (fastlane, CocoaPods) mustn't stop another kind of app from starting.
    return {
        name: 'Ruby',
        hint: "a Ruby app that isn't Rails, Rack or Jekyll",
    };
}

/** Rails: its database prepared, Procfile.dev's other processes (CSS and JS watchers), and its server on $PORT. */
function railsPlan(rails, app) {
    const lines = [...rails.setup];

    if (app) {
        lines.push(app.manager.install);
    }

    lines.push('bin/rails db:prepare');

    // Procfile.dev's web line often names its own port (3000), so the server is started here on $PORT instead.
    const procs = (text('Procfile.dev') ?? '')
        .split('\n')
        .map((line) => line.match(/^([\w-]+):\s*(.+)$/))
        .filter((match) => match && match[1] !== 'web');

    for (const [, , command] of procs) {
        lines.push(`(${command}) &`);
    }

    lines.push('exec bin/rails server --binding 0.0.0.0 --port "$PORT"');

    return {
        name: 'Rails',
        how: `bin/rails server (Rails), after db:prepare${procs.length ? `, with Procfile.dev's ${procs.map(([, name]) => name).join(', ')}` : ''}`,
        lines,
    };
}

// ── Compiled languages ─────────────────────────────────────────────────────────────────────────────────────────

const isMain = (source) => /^package main\b/m.test(source);

function go() {
    if (!has('go.mod')) {
        return null;
    }

    const rootMain = list().some(
        (entry) =>
            entry.isFile() &&
            entry.name.endsWith('.go') &&
            isMain(text(entry.name) ?? ''),
    );
    const commands = list('cmd')
        .filter((entry) => entry.isDirectory())
        .filter((entry) =>
            list(`cmd/${entry.name}`).some(
                (file) =>
                    file.name.endsWith('.go') &&
                    isMain(text(`cmd/${entry.name}/${file.name}`) ?? ''),
            ),
        )
        .map((entry) => `./cmd/${entry.name}`);
    const targets = rootMain ? ['.'] : commands;

    if (targets.length !== 1) {
        return {
            name: 'Go',
            unknown: targets.length
                ? `a Go app with several commands (${targets.join(', ')}), so which one serves its pages isn't clear`
                : 'a Go module with no main package at the top or in cmd/',
        };
    }

    return {
        name: 'Go',
        how: `go run ${targets[0]} (Go), again on every change`,
        lines: [
            `export GOMODCACHE=${CACHE}/go/mod GOCACHE=${CACHE}/go/build GOTOOLCHAIN=auto`,
            `exec watchexec --restart --exts go,mod,sum,html,tmpl,css,js --ignore .git -- go run ${targets[0]}`,
        ],
    };
}

function rust() {
    const cargo = text('Cargo.toml');

    if (cargo === null) {
        return null;
    }

    const bins = [...cargo.matchAll(/^\[\[bin\]\]/gm)].length;
    const runnable =
        /^\[package\]/m.test(cargo) &&
        (has('src/main.rs') || bins === 1 || /^default-run\s*=/m.test(cargo));

    if (!runnable) {
        return {
            name: 'Rust',
            unknown: /^\[workspace\]/m.test(cargo)
                ? "a Cargo workspace of several crates, so which one serves its pages isn't clear"
                : 'a Rust crate with no binary to run',
        };
    }

    const channel = version(
        'rust',
        'stable',
        () =>
            (text('rust-toolchain.toml') ?? '').match(
                /channel\s*=\s*["']([^"']+)["']/,
            )?.[1],
        firstLine('rust-toolchain'),
    );

    return {
        name: 'Rust',
        how: 'cargo run (Rust), again on every change',
        lines: [
            ...MISE,
            `export CARGO_HOME=${CACHE}/cargo RUSTUP_HOME=${CACHE}/rustup CARGO_TARGET_DIR="$HOME/.onedrop-target"`,
            `use rust@${channel}`,
            'exec watchexec --restart --exts rs,toml,html,css,js --ignore .git -- cargo run',
        ],
    };
}

function phoenix(app) {
    const mix = text('mix.exs');

    if (mix === null) {
        return null;
    }

    if (!/:phoenix\b/.test(mix)) {
        return { name: 'Elixir', unknown: "an Elixir app that isn't Phoenix" };
    }

    const lines = [
        ...MISE,
        `export MIX_HOME=${CACHE}/mix HEX_HOME=${CACHE}/hex MIX_BUILD_ROOT="$HOME/.onedrop-mix-build"`,
        `use erlang@${version('erlang', 'latest')} elixir@${version('elixir', 'latest')}`,
        'mix local.hex --force --if-missing && mix local.rebar --force --if-missing',
        'mix deps.get',
    ];

    if (app) {
        lines.push(
            `(cd ${app.inAssets ? 'assets' : '.'} && ${app.manager.install})`,
        );
    }

    if (/:ecto_sql\b/.test(mix)) {
        lines.push('mix ecto.create --quiet || true', 'mix ecto.migrate');
    }

    lines.push('exec mix phx.server');

    return {
        name: 'Phoenix',
        usesPackageJson: true,
        how: 'mix phx.server (Phoenix), after its migrations',
        lines,
    };
}

function java() {
    const maven = has('pom.xml');
    const gradle = ['build.gradle', 'build.gradle.kts'].some(has);

    if (!maven && !gradle) {
        return null;
    }

    const build =
        text(
            maven
                ? 'pom.xml'
                : has('build.gradle')
                  ? 'build.gradle'
                  : 'build.gradle.kts',
        ) ?? '';

    if (!/spring-boot/.test(build)) {
        return {
            name: 'Java',
            unknown: "a Java or Kotlin app that isn't Spring Boot",
        };
    }

    const wrapper = maven ? 'mvnw' : 'gradlew';

    if (!has(wrapper)) {
        return {
            name: 'Spring Boot',
            unknown: `a Spring Boot app without its build wrapper (${wrapper})`,
        };
    }

    const v = version('java', '21', firstLine('.java-version'));

    return {
        name: 'Spring Boot',
        how: `${maven ? './mvnw spring-boot:run' : './gradlew bootRun'} (Spring Boot)`,
        lines: [
            ...MISE,
            `use java@${v}`,
            `export GRADLE_USER_HOME=${CACHE}/gradle MAVEN_OPTS="-Dmaven.repo.local=$HOME/.cache/onedrop/m2"`,
            maven
                ? 'exec sh ./mvnw spring-boot:run -Dspring-boot.run.arguments=--server.port="$PORT"'
                : 'exec sh ./gradlew bootRun --args=--server.port="$PORT"',
        ],
    };
}

function dotnet() {
    const projects = list().filter(
        (entry) => entry.isFile() && /\.(cs|fs)proj$/.test(entry.name),
    );

    if (projects.length === 0) {
        return list().some((entry) => entry.name.endsWith('.sln'))
            ? {
                  name: '.NET',
                  unknown:
                      "a .NET solution of several projects, so which one serves its pages isn't clear",
              }
            : null;
    }

    if (projects.length > 1) {
        return {
            name: '.NET',
            unknown:
                "several .NET projects at the top, so which one serves its pages isn't clear",
        };
    }

    const v = version('dotnet', 'lts', () => json('global.json')?.sdk?.version);

    return {
        name: '.NET',
        how: `dotnet watch run (${projects[0].name})`,
        lines: [
            ...MISE,
            `use dotnet@${v}`,
            `export NUGET_PACKAGES=${CACHE}/nuget DOTNET_CLI_TELEMETRY_OPTOUT=1 DOTNET_WATCH_SUPPRESS_LAUNCH_BROWSER=1`,
            `exec dotnet watch run --project ${quote(projects[0].name)} --urls "http://0.0.0.0:$PORT"`,
        ],
    };
}

// ── Others ─────────────────────────────────────────────────────────────────────────────────────────────────────

function deno() {
    const config = json('deno.json') ?? json('deno.jsonc');

    if (!config?.tasks) {
        return null;
    }

    const task = config.tasks.dev ? 'dev' : config.tasks.start ? 'start' : null;

    return task
        ? {
              name: 'Deno',
              how: `deno task ${task} (deno.json)`,
              lines: [`exec deno task ${task}`],
          }
        : { name: 'Deno', unknown: 'a Deno app with no dev or start task' };
}

function hugo() {
    const config =
        ['hugo.toml', 'hugo.yaml', 'hugo.json'].some(has) ||
        (has('config.toml') && has('content'));

    if (!config) {
        return null;
    }

    return {
        name: 'Hugo',
        how: 'hugo server (Hugo)',
        lines: [
            ...MISE,
            `use hugo-extended@${version('hugo', 'latest')}`,
            'exec hugo server --bind 0.0.0.0 --port "$PORT" --baseURL / --appendPort=false',
        ],
    };
}

function staticSite() {
    return has('index.html')
        ? {
              name: 'a static site',
              how: 'a static file server (index.html)',
              lines: ['exec python3 -m http.server "$PORT" --bind 0.0.0.0'],
          }
        : null;
}

// ── Choosing ───────────────────────────────────────────────────────────────────────────────────────────────────

function decide() {
    const compose = composeStack();

    if (compose?.app) {
        if (!compose.preview) {
            throw new CantStart(
                'it runs in Docker Compose, and no service publishes a port to show',
            );
        }

        return composePlan(compose);
    }

    const app = node();
    // Phoenix keeps its JavaScript packages in assets/.
    const assetsPkg = app ? null : json('assets/package.json');
    const assets = assetsPkg && {
        pkg: assetsPkg,
        manager: packageManager(assetsPkg),
        inAssets: true,
    };

    // Every server-side kind the folder holds; package.json is either the app or a framework's assets.
    const found = [
        laravel(app),
        php(app),
        django(),
        pythonWeb(),
        ruby(),
        go(),
        rust(),
        phoenix(app ?? assets),
        java(),
        dotnet(),
        deno(),
        hugo(),
        has('Dockerfile')
            ? { name: 'Docker', hint: 'a Dockerfile with no Compose file' }
            : null,
    ].filter(Boolean);
    // Hints only say why when nothing else starts.
    const hints = found.filter((kind) => kind.hint);
    const kinds = found.filter((kind) => !kind.hint);
    const names = [...new Set(kinds.map((kind) => kind.name))];

    if (names.length > 1) {
        throw new CantStart(
            `it has more than one kind of app (${names.join(', ')})`,
        );
    }

    let plan = null;
    const kind = kinds[0];

    if (kind?.unknown) {
        throw new CantStart(`it's ${kind.unknown}`);
    }

    if (kind) {
        if (app?.script === 'dev' && !kind.usesPackageJson) {
            throw new CantStart(
                `it has ${kind.name === 'Deno' ? 'a deno.json task' : `a ${kind.name} app`} and a package.json dev script, and either could be what serves its pages`,
            );
        }

        plan = kind.ruby ? railsPlan(kind, app) : kind;
    } else if (app?.workspaces) {
        throw new CantStart(
            "it holds several packages (a workspace), so which one is the app isn't clear",
        );
    } else if (app?.script) {
        plan = nodePlan(app);
    } else if (app) {
        throw new CantStart('its package.json has no dev or start script');
    } else if (compose?.preview && compose.preview.rank < 99) {
        return composePlan(compose);
    } else {
        plan = staticSite();
    }

    if (!plan && hints.length) {
        throw new CantStart(
            `it looks like ${hints[0].hint}, which onedrop doesn't start by itself`,
        );
    }

    if (!plan) {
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

        plan = {
            ...plan,
            how: `${plan.how}, after its Docker Compose services (${compose.services.join(', ')})`,
            lines: [
                `export COMPOSE_FILE=${quote(compose.files)}`,
                'for _ in $(seq 1 120); do docker info >/dev/null 2>&1 && break; sleep 0.5; done',
                'docker compose up --detach --wait || echo "onedrop: not every Docker Compose service started; see docker compose ps"',
                ...plan.lines,
            ],
        };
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
