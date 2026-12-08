<?php

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

uses(TestCase::class);

function failingProxyFreePort(): int
{
    $server = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr(strrchr(stream_socket_get_name($server, false), ':'), 1);
    fclose($server);

    return $port;
}

beforeEach(function () {
    $this->dir = sys_get_temp_dir().'/onedrop-failing-'.bin2hex(random_bytes(4));
    File::ensureDirectoryExists("{$this->dir}/bin");
    File::ensureDirectoryExists("{$this->dir}/monitor");

    $this->appPort = failingProxyFreePort();
    $this->port = failingProxyFreePort();

    // The app answers every request with a 500, as an API does when its database is down.
    $this->server = Process::start(['node', '-e', "require('http').createServer((req, res) => {"
        ."res.statusCode = 500; res.setHeader('Content-Type', 'application/json'); res.end('{\"error\":{\"code\":500}}'); })"
        .".listen({$this->appPort}, '127.0.0.1');"]);
});

afterEach(function () {
    $this->proxy->stop(1);
    $this->server->stop(1);
    File::deleteDirectory($this->dir);
});

function startFailingProxy(object $test, string $dockerPs): void
{
    // A stand-in docker: `ps` lists the app's containers, `logs` prints a crashing database's last lines.
    File::put("{$test->dir}/bin/docker", "#!/bin/bash\n"
        ."case \"\$1\" in\n"
        ."  ps) printf '{$dockerPs}' ;;\n"
        ."  logs) echo \"Metadata file /data/db/storage.bson cannot be empty (\$4)\" >&2 ;;\n"
        ."esac\n");
    chmod("{$test->dir}/bin/docker", 0755);

    $test->proxy = Process::env([
        'PORT' => $test->appPort,
        'PROXY_PORT' => $test->port,
        'ONEDROP_WORKSPACE' => $test->dir,
        'ONEDROP_MONITOR_DIR' => "{$test->dir}/monitor",
        'PATH' => "{$test->dir}/bin:".getenv('PATH'),
    ])->start(['node', base_path('docker/sandbox/host-proxy.mjs')]);

    foreach ([$test->appPort, $test->port] as $port) {
        for ($i = 0; $i < 100 && @fsockopen('127.0.0.1', $port) === false; $i++) {
            usleep(50_000);
        }
    }
}

/**
 * @return array<string, mixed>
 */
function loggedServerError(object $test): array
{
    Process::run(['curl', '-s', "http://127.0.0.1:{$test->port}/api/session/methods"]);
    $log = "{$test->dir}/monitor/errors.log";

    for ($i = 0; $i < 100 && ! (File::exists($log) && str_contains(File::get($log), "\n")); $i++) {
        usleep(50_000);
    }

    return json_decode(trim(File::get($log)), true);
}

test("a server error names the app's containers that keep crashing, with the end of their logs", function () {
    startFailingProxy($this, 'workspace-app-1\tUp 4 days\nworkspace-mongo-1\tRestarting (14) 5 seconds ago\nworkspace-migrate-1\tExited (0) 2 days ago\nworkspace-redis-1\tExited (137) 1 day ago\n');

    $entry = loggedServerError($this);

    expect($entry['k'])->toBe('server')
        ->and($entry['s'])->toBe(500)
        ->and($entry['failing'])->toBe([[
            'name' => 'workspace-mongo-1',
            'status' => 'Restarting (14) 5 seconds ago',
            'log' => 'Metadata file /data/db/storage.bson cannot be empty (workspace-mongo-1)',
        ]]);
})->group('ERR-001');

test('a server error has no failing containers when they all run', function () {
    startFailingProxy($this, 'workspace-app-1\tUp 4 days\nworkspace-mongo-1\tUp 4 days\n');

    expect(loggedServerError($this))->toHaveKey('k', 'server')->not->toHaveKey('failing');
})->group('ERR-001');
