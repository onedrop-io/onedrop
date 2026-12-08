<?php

use Illuminate\Support\Facades\Process;
use Tests\TestCase;

uses(TestCase::class);

function gatewayHttpsFreePort(): int
{
    $server = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr(strrchr(stream_socket_get_name($server, false), ':'), 1);
    fclose($server);

    return $port;
}

beforeEach(function () {
    $this->appPort = gatewayHttpsFreePort();
    $this->port = gatewayHttpsFreePort();

    // An app that sends everyone to its sign-in at its own address, and says which scheme it was told.
    $this->server = Process::start(['node', '-e', "require('http').createServer((req, res) => {"
        ."res.writeHead(302, {Location: 'http://localhost:{$this->appPort}/login', 'X-Told-Proto': String(req.headers['x-forwarded-proto'])}); res.end(); })"
        .".listen({$this->appPort}, '127.0.0.1');"]);
    $this->proxy = Process::env([
        'PORT' => $this->appPort,
        'PROXY_PORT' => $this->port,
    ])->start(['node', base_path('docker/sandbox/host-proxy.mjs')]);

    foreach ([$this->appPort, $this->port] as $port) {
        for ($i = 0; $i < 100 && @fsockopen('127.0.0.1', $port) === false; $i++) {
            usleep(50_000);
        }
    }
});

afterEach(function () {
    $this->proxy->stop(1);
    $this->server->stop(1);
});

test("through the gateway Worker the app's redirects are https, though the provider in between says nothing of it", function () {
    // As E2B passes the Worker's request on: its own address as Host, the gateway address in X-OneDrop-Host, and no
    // X-Forwarded-Proto. An http redirect was refused in the workspace's https frame, so signing in did nothing.
    $headers = Process::run([
        'curl', '-s', '-o', '/dev/null', '-D', '-',
        '-H', 'Host: 8081-abc.e2b.app', '-H', 'X-OneDrop-Host: preview-12.onedrop.dev',
        "http://127.0.0.1:{$this->port}/projects",
    ])->output();

    expect($headers)->toMatch('/^location: https:\/\/8081-abc\.e2b\.app\/login\r?$/mi')
        ->and($headers)->toMatch('/^x-told-proto: https\r?$/mi');
})->group('GW-002');

test('a visitor reaching the sandbox directly keeps the scheme its proxy names', function () {
    $headers = Process::run([
        'curl', '-s', '-o', '/dev/null', '-D', '-',
        '-H', 'Host: preview-12.example.com',
        "http://127.0.0.1:{$this->port}/projects",
    ])->output();

    expect($headers)->toMatch('/^location: http:\/\/preview-12\.example\.com\/login\r?$/mi');
})->group('GW-002');
