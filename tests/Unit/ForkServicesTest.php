<?php

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

uses(TestCase::class);

test('only data services outside the sandbox count as shared with Main, whatever the case of the setting', function () {
    $workspace = sys_get_temp_dir().'/onedrop-fork-services-'.bin2hex(random_bytes(4));
    File::ensureDirectoryExists($workspace);
    // The app's own Compose services (mongo, redis, mysql) run in the copy itself; only names with a dot and IP
    // addresses are elsewhere.
    File::put("{$workspace}/.env", implode("\n", [
        'pixwel_mongo_server=mongo',
        'redis_host=redis',
        'DB_HOST=mysql',
        'MONGO_URL=mongodb://mongo:27017/app',
        'DB_HOST=127.0.0.1',
        'search_host=10.0.0.5',
        'REDIS_URL=redis://cache.internal:6379',
        'DATABASE_URL=postgres://user:secret@db.example.com:5432/app',
    ])."\n");

    try {
        $services = Process::env(['ONEDROP_WORKSPACE' => $workspace])
            ->run(['bash', base_path('docker/sandbox/fork'), 'services'])
            ->throw()
            ->output();
    } finally {
        File::deleteDirectory($workspace);
    }

    expect(explode("\n", trim($services)))->toBe(['10.0.0.5', 'cache.internal', 'db.example.com']);
})->group('TASK-003');
