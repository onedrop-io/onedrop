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
    'pip' => [['requirements.txt' => "django\n"], 'uv pip install --python "$VENV/bin/python" -r requirements.txt'],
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
    'a Go app with several commands' => [['go.mod' => 'module shop', 'cmd/api/main.go' => "package main\n", 'cmd/worker/main.go' => "package main\n"], 'several commands (./cmd/api, ./cmd/worker)'],
    'a Cargo workspace' => [['Cargo.toml' => "[workspace]\nmembers = [\"api\", \"web\"]\n"], 'a Cargo workspace of several crates'],
    'two kinds of app' => [['go.mod' => 'module shop', 'main.go' => "package main\n", 'manage.py' => '', 'requirements.txt' => ''], 'more than one kind of app (Django, Go)'],
    'a FastAPI app and a dev script' => [['requirements.txt' => "fastapi\n", 'main.py' => "app = FastAPI()\n", 'package.json' => '{"scripts":{"dev":"vite"}}'], 'a FastAPI app and a package.json dev script'],
    'a Ruby app that is none of the kinds' => [['Gemfile' => ''], "a Ruby app that isn't Rails, Rack or Jekyll"],
    'a Java app that is not Spring Boot' => [['pom.xml' => '<project/>'], "a Java or Kotlin app that isn't Spring Boot"],
    'a Dockerfile alone' => [['Dockerfile' => 'FROM nginx'], 'a Dockerfile with no Compose file'],
])->group('LOCAL-008');

test('other languages start their usual way, their toolchains installed on first use and their builds kept out of the folder', function (array $files, string $how, array $lines) {
    ($this->write)($files);

    expect(trim(($this->run)()->output()))->toBe($how)
        ->and(($this->run)('script')->output())->toContain(...$lines);
})->with([
    'rails, with Procfile.dev\'s watchers' => [
        ['Gemfile' => "ruby \"3.4.7\"\n", 'config/application.rb' => '', 'bin/rails' => '', 'Procfile.dev' => "web: bin/rails server -p 3000\ncss: bin/rails tailwindcss:watch\n"],
        "bin/rails server (Rails), after db:prepare, with Procfile.dev's css",
        ['use ruby@3.4.7', 'export BUNDLE_PATH="$HOME/.cache/onedrop"/bundle', 'bin/rails db:prepare', '(bin/rails tailwindcss:watch) &', 'exec bin/rails server --binding 0.0.0.0 --port "$PORT"'],
    ],
    'rack' => [['Gemfile' => '', 'config.ru' => '', '.ruby-version' => "ruby-3.3.6\n"], 'rackup (config.ru)', ['use ruby@3.3.6', 'exec bundle exec rackup --host 0.0.0.0 --port "$PORT"']],
    'go' => [['go.mod' => 'module shop', 'main.go' => "package main\n"], 'go run . (Go), again on every change', ['GOMODCACHE="$HOME/.cache/onedrop"/go/mod', 'exec watchexec --restart', '-- go run .']],
    'go in cmd/' => [['go.mod' => 'module shop', 'cmd/server/main.go' => "package main\n"], 'go run ./cmd/server (Go), again on every change', ['-- go run ./cmd/server']],
    'rust' => [['Cargo.toml' => "[package]\nname = \"shop\"\n", 'src/main.rs' => '', 'rust-toolchain.toml' => "[toolchain]\nchannel = \"1.90\"\n"], 'cargo run (Rust), again on every change', ['use rust@1.90', 'CARGO_TARGET_DIR="$HOME/.onedrop-target"', '-- cargo run']],
    'phoenix' => [['mix.exs' => '{:phoenix, "~> 1.8"}, {:ecto_sql, "~> 3.12"}', '.tool-versions' => "erlang 28.1\nelixir 1.19.0\n"], 'mix phx.server (Phoenix), after its migrations', ['use erlang@28.1 elixir@1.19.0', 'MISE_ERLANG_PRECOMPILED_OS=ubuntu-22.04', 'mix ecto.migrate', 'exec mix phx.server']],
    'spring boot' => [['pom.xml' => '<artifactId>spring-boot-starter-web</artifactId>', 'mvnw' => ''], './mvnw spring-boot:run (Spring Boot)', ['use java@21', '-Dspring-boot.run.arguments=--server.port="$PORT"']],
    '.net' => [['Shop.csproj' => '<Project Sdk="Microsoft.NET.Sdk.Web"/>', 'global.json' => '{"sdk":{"version":"9.0.100"}}'], 'dotnet watch run (Shop.csproj)', ['use dotnet@9.0.100', 'dotnet watch run --project \'Shop.csproj\' --urls "http://0.0.0.0:$PORT"']],
    'fastapi' => [['requirements.txt' => "fastapi\nuvicorn\n", 'app/main.py' => "from fastapi import FastAPI\napi = FastAPI()\n"], 'uvicorn app.main:api (a Python web app)', ['-m uvicorn app.main:api --reload --host 0.0.0.0 --port "$PORT"']],
    'flask' => [['pyproject.toml' => "[project]\nname = \"shop\"\n", 'app.py' => "app = Flask(__name__)\n"], 'flask run (app:app)', ['UV_PROJECT_ENVIRONMENT="$VENV" uv sync', '-m flask --app app:app run --debug']],
    'symfony' => [['composer.json' => '{"require":{"symfony/framework-bundle":"^7.3"}}', 'bin/console' => '', 'public/index.php' => ''], 'php -S on public/ (Symfony)', ['composer install --no-interaction', 'exec php -S 0.0.0.0:"$PORT" -t public']],
    'deno' => [['deno.json' => '{"tasks":{"dev":"deno run -A --watch main.ts"}}'], 'deno task dev (deno.json)', ['exec deno task dev']],
    'hugo' => [['hugo.toml' => ''], 'hugo server (Hugo)', ['use hugo-extended@latest', 'exec hugo server --bind 0.0.0.0 --port "$PORT"']],
    'a static site' => [['index.html' => '<h1>hi</h1>'], 'a static file server (index.html)', ['exec python3 -m http.server "$PORT" --bind 0.0.0.0']],
])->group('LOCAL-008');

test('a Gemfile for tooling (CocoaPods, fastlane) does not stop a Node app from starting', function () {
    ($this->write)(['Gemfile' => "gem \"cocoapods\"\n", 'package.json' => '{"scripts":{"dev":"expo start"}}']);

    expect(trim(($this->run)()->output()))->toBe("npm run dev (package.json's dev script)");
})->group('LOCAL-008');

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

test('a Compose file that needs a file the repository lacks says which, in the folder\'s own paths', function () {
    ($this->needsCompose)();
    ($this->write)(['docker-compose.yml' => "services:\n  web:\n    image: nginx\n    env_file: .env.production\n"]);

    $plan = ($this->run)();

    expect($plan->exitCode())->toBe(3)
        ->and(trim($plan->output()))->toBe("its Docker Compose file can't be read (env file .env.production not found)");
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
