<?php

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function () {
    $this->tmp = sys_get_temp_dir().'/onedrop-sweep-'.uniqid();

    // Left by work that stopped hours ago (a snapshot whose packed layers were never removed, a copy a deploy cut
    // off), work going on now, and folders that aren't the platform's work.
    foreach (['onedrop-snapshot-518', 'onedrop-fork-0kxvwdvv', 'onedrop-image-old', 'onedrop-snapshot-600', 'onedrop-fork-now', 'onedrop-server-old', 'other-old'] as $folder) {
        File::ensureDirectoryExists("{$this->tmp}/{$folder}/out");
        File::put("{$this->tmp}/{$folder}/out/layer", 'packed');
    }

    foreach (['onedrop-snapshot-518', 'onedrop-fork-0kxvwdvv', 'onedrop-image-old', 'onedrop-server-old', 'other-old'] as $folder) {
        touch("{$this->tmp}/{$folder}", now()->subHours(4)->getTimestamp());
    }
});

afterEach(function () {
    File::deleteDirectory($this->tmp);
});

/**
 * @return list<string>
 */
function workFoldersLeft(string $tmp): array
{
    return collect(File::directories($tmp))->map(fn (string $folder) => basename($folder))->sort()->values()->all();
}

test('starting a snapshot removes work folders left over from hours ago, and only those', function () {
    Process::env(['ONEDROP_TMP_DIR' => $this->tmp])
        ->run(['bash', base_path('docker/sandbox/snapshot'), 'begin', "{$this->tmp}/onedrop-snapshot-601"])
        ->throw();

    expect(workFoldersLeft($this->tmp))->toBe(['onedrop-fork-now', 'onedrop-server-old', 'onedrop-snapshot-600', 'onedrop-snapshot-601', 'other-old']);
})->group('ADMIN-010', 'SBX-009');

test('sending a copy or an image from Main removes them too', function (string $command) {
    // Just the sweep: running send itself would send this machine's files.
    Process::env(['ONEDROP_TMP_DIR' => $this->tmp])
        ->run(['bash', '-c', 'eval "$(sed -n "/^sweep_work_folders()/,/^}/p" "$1")" && sweep_work_folders', 'sweep', base_path('docker/sandbox/fork')])
        ->throw();

    expect(workFoldersLeft($this->tmp))->toBe(['onedrop-fork-now', 'onedrop-server-old', 'onedrop-snapshot-600', 'other-old'])
        ->and(File::get(base_path('docker/sandbox/fork')))->toMatch("/    {$command}\\)\\n        sweep_work_folders\\n/");
})->with(['send', 'save-image'])->group('ADMIN-010', 'TASK-003');
