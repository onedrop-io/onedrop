<?php

use App\Jobs\SyncTask;

test('a merge needs the agent for conflicts, setup files, or when what came in is unknown', function (array $conflicts, ?array $files, bool $needed) {
    expect(SyncTask::needsAgent($conflicts, $files))->toBe($needed);
})->with([
    'plain code' => [[], ['src/app.ts', 'README.md', 'tests/login.spec.js'], false],
    'nothing' => [[], [], false],
    'conflicts' => [['src/app.ts'], ['src/app.ts'], true],
    'unknown' => [[], null, true],
    'a nested lockfile' => [[], ['ui/3x/pnpm-lock.yaml'], true],
    'a manifest' => [[], ['package.json'], true],
    'requirements' => [[], ['requirements-dev.txt'], true],
    'a migration' => [[], ['database/migrations/2026_12_01_000000_add_users.php'], true],
    'rails migrate' => [[], ['db/migrate/20261201_add_users.rb'], true],
    'the dev script' => [[], ['.onedrop/dev'], true],
    'compose' => [[], ['docker-compose.override.yml'], true],
    'build config' => [[], ['vite.config.ts'], true],
])->group('GIT-014', 'TASK-003');
