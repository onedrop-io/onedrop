<?php

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

uses(TestCase::class);

function publishedFreePort(): int
{
    $server = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr(strrchr(stream_socket_get_name($server, false), ':'), 1);
    fclose($server);

    return $port;
}

function publishedWaitFor(int $port): void
{
    for ($i = 0; $i < 100 && @fsockopen('127.0.0.1', $port) === false; $i++) {
        usleep(50_000);
    }
}

beforeEach(function () {
    $this->root = sys_get_temp_dir().'/onedrop-proxy-published-'.bin2hex(random_bytes(4));
    $this->dir = "{$this->root}/published";
    File::ensureDirectoryExists("{$this->root}/dev");
    File::ensureDirectoryExists("{$this->root}/prod");
    File::ensureDirectoryExists("{$this->dir}/site/assets");
    File::put("{$this->root}/dev/index.php", 'dev server');
    File::put("{$this->root}/prod/index.php", 'production copy');
    File::put("{$this->dir}/site/index.html", '<p>built</p>');
    File::put("{$this->dir}/site/assets/app.js", 'console.log(1)');
    File::put("{$this->dir}/site/.env", 'SECRET=1');

    // What the proxy runs to have the copy made: here it only notes that it was asked.
    $this->tool = "{$this->root}/published-tool";
    File::put($this->tool, "#!/usr/bin/env bash\necho \"\$1\" >> '{$this->root}/asked'\n");
    chmod($this->tool, 0755);

    $this->appPort = publishedFreePort();
    $this->prodPort = publishedFreePort();
    $this->dev = Process::start(['php', '-S', "127.0.0.1:{$this->appPort}", '-t', "{$this->root}/dev"]);
    $this->prod = Process::start(['php', '-S', "127.0.0.1:{$this->prodPort}", '-t', "{$this->root}/prod"]);

    $this->startProxy = function (array $env = []) {
        $this->port = publishedFreePort();
        $this->proxy = Process::env([
            'PORT' => $this->appPort,
            'PROXY_PORT' => $this->port,
            'ONEDROP_WORKSPACE' => $this->root,
            'ONEDROP_ROUTES_FILE' => "{$this->root}/routes.json",
            'ONEDROP_PUBLISHED_DIR' => $this->dir,
            'ONEDROP_PUBLISHED_TOOL' => $this->tool,
            ...$env,
        ])->start(['node', base_path('docker/sandbox/host-proxy.mjs')]);

        publishedWaitFor($this->port);
    };

    $this->state = fn (array $state) => File::put("{$this->dir}/state.json", json_encode(['at' => (int) (microtime(true) * 1000), ...$state]));

    /** A request as the Worker sends it: the provider's address as Host, the visitor's in X-OneDrop-Host. */
    $this->visit = fn (string $path, string $visitor = 'time-tracker-7.onedrop.dev', array $headers = []) => Http::withHeaders([
        'Host' => 'sandbox-1.e2b.app',
        'X-OneDrop-Host' => $visitor,
        'Accept' => 'text/html',
        ...$headers,
    ])->get("http://127.0.0.1:{$this->port}{$path}");

    publishedWaitFor($this->appPort);
    publishedWaitFor($this->prodPort);
    ($this->startProxy)();
});

afterEach(function () {
    $this->proxy->stop(1);
    $this->dev->stop(1);
    $this->prod->stop(1);
    File::deleteDirectory($this->root);
});

test('the preview, a pull request\'s link and a worktree\'s address keep the dev server', function (string $visitor) {
    ($this->state)(['kind' => 'server', 'ready' => true, 'port' => $this->prodPort]);

    expect(($this->visit)('/', $visitor)->body())->toBe('dev server');
})->with(['preview-12.onedrop.dev', 'pr-3-time-tracker-7.onedrop.dev', 'wt-9-fix-login.onedrop.dev', 'main.fizzy.localhost:7400', '10.0.0.5:8000'])->group('PUB-005');

test('a published address gets the production copy of an app with a server, never the dev server', function () {
    ($this->state)(['kind' => 'server', 'ready' => true, 'port' => $this->prodPort]);

    expect(($this->visit)('/')->body())->toBe('production copy')
        ->and(($this->visit)('/@id/__vite-browser-external:x')->body())->toBe('production copy');
})->group('PUB-005');

test('a published front end is served from its build, with its routes falling back to index.html, never a dotfile', function () {
    ($this->state)(['kind' => 'static', 'ready' => true, 'site' => "{$this->dir}/site"]);

    $asset = ($this->visit)('/assets/app.js');

    expect(($this->visit)('/')->body())->toBe('<p>built</p>')
        ->and($asset->body())->toBe('console.log(1)')
        ->and($asset->header('Content-Type'))->toBe('text/javascript; charset=utf-8')
        ->and(($this->visit)('/users/3')->body())->toBe('<p>built</p>')
        ->and(($this->visit)('/missing.png')->status())->toBe(404)
        ->and(($this->visit)('/.env')->status())->toBe(404)
        ->and(($this->visit)('/%2e%2e/state.json')->status())->toBe(404)
        // A dev server's own paths are just the app's routes here.
        ->and(($this->visit)('/@fs/etc/passwd')->body())->toBe('<p>built</p>');
})->group('PUB-005');

test('the first visitor has the copy made and is told the app is starting', function () {
    $response = ($this->visit)('/');

    expect($response->status())->toBe(503)
        ->and($response->body())->toContain('The app is starting');

    for ($i = 0; $i < 40 && ! File::exists("{$this->root}/asked"); $i++) {
        usleep(50_000);
    }

    expect(File::get("{$this->root}/asked"))->toBe("serve\n");
})->group('PUB-005');

test('an app with no production start is not served', function () {
    ($this->state)(['kind' => 'none', 'ready' => false, 'why' => 'it has a server and no .onedrop/start yet']);

    $response = ($this->visit)('/');

    expect($response->status())->toBe(503)
        ->and($response->body())->toContain("isn't ready to be published yet")
        ->not->toContain('dev server')
        ->not->toContain('.onedrop/start');
})->group('PUB-005');

test('a Docker Compose stack is served as the preview runs it', function () {
    ($this->state)(['kind' => 'compose', 'ready' => true]);

    expect(($this->visit)('/')->body())->toBe('dev server');
})->group('PUB-005');

test('a hosted app already runs as it is hosted', function () {
    $this->proxy->stop(1);
    ($this->startProxy)(['ONEDROP_HOSTED' => '1']);

    expect(Http::withHeaders(['Host' => 'time-tracker.fly.dev'])->get("http://127.0.0.1:{$this->port}/")->body())->toBe('dev server');
})->group('PUB-005');
