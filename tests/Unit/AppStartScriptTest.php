<?php

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function () {
    $this->workspace = sys_get_temp_dir().'/onedrop-app-start-'.uniqid();
    File::ensureDirectoryExists($this->workspace);

    $this->run = fn (string $command = 'plan', bool $docker = true) => Process::env([
        'ONEDROP_WORKSPACE' => $this->workspace,
        'ONEDROP_DOCKER' => $docker ? '1' : '',
        'ONEDROP_COMPOSE_TOOL' => base_path('docker/sandbox/compose'),
        'COMPOSE_FILE' => '',
    ])->run(['node', base_path('docker/sandbox/app-start.mjs'), $command]);
    $this->write = function (array $files): void {
        foreach ($files as $path => $content) {
            File::ensureDirectoryExists(dirname("{$this->workspace}/{$path}"));
            File::put("{$this->workspace}/{$path}", $content);
        }
    };
    $this->needsCompose = function (): void {
        if (Process::run(['docker', 'compose', 'version'])->failed() || Process::run(['jq', '--version'])->failed()) {
            $this->markTestSkipped('Needs the docker compose CLI and jq.');
        }
    };
});

afterEach(function () {
    File::deleteDirectory($this->workspace);
});

test('a Node app starts with its dev script on $PORT, with the package manager its lockfile names', function (array $files, string $how, string $start) {
    ($this->write)($files);

    $plan = ($this->run)();
    $script = ($this->run)('script');

    expect($plan->exitCode())->toBe(0)
        ->and(trim($plan->output()))->toBe($how)
        ->and($script->output())->toContain($start)
        ->toContain("echo 'onedrop: starting with");
})->with([
    'vite on npm' => [['package.json' => '{"scripts":{"dev":"vite"}}'], "npm run dev (package.json's dev script)", 'exec npm run dev -- --port "$PORT"'],
    'next on pnpm' => [['package.json' => '{"scripts":{"dev":"next dev"}}', 'pnpm-lock.yaml' => ''], "pnpm run dev (package.json's dev script)", "exec corepack pnpm run dev\n"],
    'astro on yarn' => [['package.json' => '{"scripts":{"dev":"astro dev"}}', 'yarn.lock' => ''], "yarn run dev (package.json's dev script)", 'exec corepack yarn run dev --port "$PORT"'],
    'start on bun' => [['package.json' => '{"scripts":{"start":"node server.js"}}', 'bun.lock' => ''], "bun run start (package.json's start script)", "exec bun run start\n"],
])->group('LOCAL-008');

test('a Laravel app gets its packages, a key, its migrations, its assets built as they change, the queue and artisan serve', function () {
    ($this->write)([
        'artisan' => '',
        'composer.json' => '{}',
        'package.json' => '{"scripts":{"dev":"vite","build":"vite build"}}',
        'vite.config.ts' => '',
    ]);

    $script = ($this->run)('script')->output();

    expect(trim(($this->run)()->output()))->toBe('php artisan serve (Laravel), with its migrations, queue and assets')
        ->and($script)->toContain('composer install --no-interaction')
        ->toContain('cp .env.example .env')
        ->toContain('php artisan key:generate')
        ->toContain('php artisan migrate --force')
        ->toContain('npx vite build --watch --emptyOutDir=false &')
        ->toContain('php artisan queue:listen --tries=1 &')
        ->toContain('exec php artisan serve --host=0.0.0.0 --port="$PORT"')
        ->not->toContain('npm run dev');
})->group('LOCAL-008');

test('a Django app installs its packages in a virtualenv outside the folder, migrates and runs its server', function (array $files, string $install) {
    ($this->write)(['manage.py' => '', ...$files]);

    expect(($this->run)('script')->output())
        ->toContain('VENV="$HOME/.onedrop-venv"')
        ->toContain($install)
        ->toContain('manage.py migrate --noinput')
        ->toContain('exec "$VENV/bin/python" manage.py runserver 0.0.0.0:"$PORT"');
})->with([
    'uv' => [['uv.lock' => '', 'pyproject.toml' => "[project]\nname = \"shop\"\n"], 'UV_PROJECT_ENVIRONMENT="$VENV" uv sync'],
    'pip' => [['requirements.txt' => "django\n"], '"$VENV/bin/pip" install -q -r requirements.txt'],
])->group('LOCAL-008');

test('it says why, rather than guessing, when the app could start more than one way or is a kind it doesn\'t start', function (array $files, string $reason) {
    ($this->write)($files);

    $plan = ($this->run)();
    $script = ($this->run)('script');

    expect($plan->exitCode())->toBe(3)
        ->and($plan->output())->toContain($reason)
        ->and($script->exitCode())->toBe(3)
        ->and($script->output())->toBe('')
        ->and($script->errorOutput())->toContain($reason);
})->with([
    'django and a dev script' => [['manage.py' => '', 'requirements.txt' => '', 'package.json' => '{"scripts":{"dev":"vite"}}'], 'either could be what serves its pages'],
    'a workspace of packages' => [['package.json' => '{"workspaces":["apps/*"],"scripts":{"dev":"turbo dev"}}'], 'several packages'],
    'no script' => [['package.json' => '{"name":"lib"}'], 'no dev or start script'],
    'ruby' => [['Gemfile' => ''], 'a Ruby app (Gemfile)'],
    'go' => [['go.mod' => ''], 'a Go app (go.mod)'],
])->group('LOCAL-008');

test('an empty folder has nothing to start, so the placeholder keeps its usual words', function () {
    expect(($this->run)()->exitCode())->toBe(4);
})->group('LOCAL-008');

test('.onedrop/dev always wins', function () {
    ($this->write)(['.onedrop/dev' => "#!/bin/sh\n", 'package.json' => '{"scripts":{"dev":"vite"}}']);

    expect(trim(($this->run)()->output()))->toBe('.onedrop/dev')
        ->and(($this->run)('script')->output())->toContain('exec ./.onedrop/dev');
})->group('LOCAL-008');

test('a Compose stack with the app in it runs as it is, showing its web port', function () {
    ($this->needsCompose)();
    ($this->write)(['compose.yaml' => "services:\n  app:\n    build: .\n    ports: [\"8080:80\"]\n  db:\n    image: postgres\n", 'package.json' => '{"scripts":{"dev":"vite"}}']);

    expect(trim(($this->run)()->output()))->toBe('docker compose up (port 8080, service app)')
        ->and(($this->run)('script')->output())->toContain("export COMPOSE_FILE='compose.yaml'")
        ->toContain('exec /opt/onedrop/compose up --preview 8080')
        ->and(($this->run)(docker: false)->output())->toContain("Docker isn't on in this sandbox");
})->group('LOCAL-008');

test('Compose services without the app start first, then the app', function () {
    ($this->needsCompose)();
    ($this->write)(['compose.yaml' => "services:\n  db:\n    image: postgres\n    ports: [\"5432:5432\"]\n", 'package.json' => '{"scripts":{"dev":"node server.js"}}']);

    $script = ($this->run)('script')->output();

    expect(trim(($this->run)()->output()))->toBe("npm run dev (package.json's dev script), after its Docker Compose services (db)")
        ->and(strpos($script, 'docker compose up --detach --wait'))->toBeLessThan(strpos($script, 'exec npm run dev'));
})->group('LOCAL-008');

test('the placeholder says why the app could not start, and keeps its usual words when there is no app', function () {
    $why = '/tmp/onedrop-app-start.why';
    $kept = File::exists($why) ? File::get($why) : null;

    try {
        File::put($why, "it looks like a Ruby app (Gemfile), and onedrop only starts Node, Laravel, Django and Docker Compose apps by itself\n");
        $page = Process::run(['php', base_path('docker/sandbox/placeholder/index.php')])->output();

        File::put($why, '');
        $empty = Process::run(['php', base_path('docker/sandbox/placeholder/index.php')])->output();
    } finally {
        $kept === null ? File::delete($why) : File::put($why, $kept);
    }

    expect($page)->toContain("OneDrop can't tell how to start this app: it looks like a Ruby app (Gemfile)")
        ->toContain('<code>.onedrop/dev</code>')
        ->and($empty)->toContain('The agent will build your app here.')
        ->not->toContain("can't tell");
})->group('LOCAL-008');
