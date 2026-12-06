<?php

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

uses(TestCase::class);

function railsProxyFreePort(): int
{
    $server = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr(strrchr(stream_socket_get_name($server, false), ':'), 1);
    fclose($server);

    return $port;
}

beforeEach(function () {
    $this->workspace = sys_get_temp_dir().'/onedrop-rails-proxy-'.bin2hex(random_bytes(4));
    File::ensureDirectoryExists($this->workspace);

    $this->appPort = railsProxyFreePort();
    $this->port = railsProxyFreePort();

    // The app answers with the headers it was sent, as bytes the proxy leaves alone (it points localhost links in
    // text answers back at the visitor's address).
    $this->server = Process::start(['node', '-e', "require('http').createServer((req, res) => {"
        ."res.setHeader('Content-Type', 'application/octet-stream'); res.end(JSON.stringify(req.headers)); })"
        .".listen({$this->appPort}, '127.0.0.1');"]);
    $this->proxy = Process::env([
        'PORT' => $this->appPort,
        'PROXY_PORT' => $this->port,
        'ONEDROP_WORKSPACE' => $this->workspace,
    ])->start(['node', base_path('docker/sandbox/host-proxy.mjs')]);

    foreach ([$this->appPort, $this->port] as $port) {
        for ($i = 0; $i < 100 && @fsockopen('127.0.0.1', $port) === false; $i++) {
            usleep(50_000);
        }
    }

    $this->sent = fn (): array => json_decode(Process::run([
        'curl', '-s', '-H', 'Host: main.fizzy.localhost:7400', '-H', 'Origin: http://main.fizzy.localhost:7400', "http://127.0.0.1:{$this->port}/",
    ])->output(), true);
});

afterEach(function () {
    $this->proxy->stop(1);
    $this->server->stop(1);
    File::deleteDirectory($this->workspace);
});

test('a Rails app sees only localhost, so its own config.hosts and its Origin check let the preview in', function () {
    File::ensureDirectoryExists("{$this->workspace}/bin");
    File::ensureDirectoryExists("{$this->workspace}/config");
    File::put("{$this->workspace}/bin/rails", '');
    File::put("{$this->workspace}/config/application.rb", '');

    $sent = ($this->sent)();

    expect($sent['host'])->toBe("localhost:{$this->appPort}")
        ->and($sent)->not->toHaveKey('x-forwarded-host')
        ->and($sent['origin'])->toBe("http://localhost:{$this->appPort}");
})->group('LOCAL-008');

test('other apps are told the address the visitor used', function () {
    $sent = ($this->sent)();

    expect($sent['host'])->toBe("localhost:{$this->appPort}")
        ->and($sent['x-forwarded-host'])->toBe('main.fizzy.localhost:7400');
})->group('LOCAL-008');
