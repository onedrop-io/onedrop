<?php

use App\Enums\SandboxStatus;
use App\Jobs\CreateSandbox;
use App\Models\Project;
use App\Models\Task;
use App\Sandbox\Providers\DockerSandboxProvider;
use App\Sandbox\SandboxProvider;
use App\Sandbox\TaskCopies;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

/*
 * Talks to real Docker. Opt in with: RUN_DOCKER_TESTS=1 vendor/bin/pest tests/Integration
 * Needs `php artisan sandbox:build-image` first.
 */
uses(TestCase::class);

beforeEach(function () {
    if (! env('RUN_DOCKER_TESTS')) {
        $this->markTestSkipped('Set RUN_DOCKER_TESTS=1 to run Docker integration tests.');
    }
});

/**
 * Docker that doesn't fork, so a copy goes through storage as on providers that can't (TASK-003).
 */
function copiesTheLongWay(): DockerSandboxProvider
{
    return new class(config('sandbox.providers.docker')) extends DockerSandboxProvider
    {
        public function canFork(string $id): bool
        {
            return false;
        }
    };
}

test("a task's copy has Main's files and a consistent database mid-write, and its work merges back", function () {
    $this->artisan('migrate:fresh');
    $storage = sys_get_temp_dir().'/onedrop-task-copy-'.bin2hex(random_bytes(3));
    config(['sandbox.provider' => 'docker', 'sandbox.providers.docker.storage_path' => $storage, 'sandbox.task_copies' => true]);
    $docker = copiesTheLongWay();
    app()->instance(SandboxProvider::class, $docker);

    $project = Project::factory()->create();
    CreateSandbox::dispatchSync($project);
    $main = $project->sandbox()->firstOrFail()->external_id;
    $task = Task::factory()->for($project)->create(['title' => 'Dark mode']);
    $task->sandbox()->create(['provider' => 'docker', 'status' => SandboxStatus::Creating]);
    $copy = null;
    $sh = fn (string $id, string $script) => $docker->exec($id, ['bash', '-c', "cd /workspace && {$script}"]);

    try {
        // An app with a dev server, a dependency folder, and a SQLite database written to constantly (no stack knowledge needed).
        $setup = 'echo tmp/ > .gitignore && mkdir -p .onedrop/data node_modules/left-pad public && echo "module.exports=1" > node_modules/left-pad/index.js'
            .' && echo "<h1>Main</h1>" > public/index.html'
            .' && printf "#!/usr/bin/env bash\nexec php -S 0.0.0.0:\$PORT -t /workspace/public\n" > .onedrop/dev && chmod +x .onedrop/dev'
            .' && sqlite3 .onedrop/data/app.db "create table hits (id integer primary key, at text)"'
            .' && echo "Build the app" | /opt/onedrop/checkpoint && /opt/onedrop/restart'
            .' && (setsid bash -c "while true; do sqlite3 .onedrop/data/app.db \"insert into hits (at) values (datetime())\"; done" >/dev/null 2>&1 &)';
        expect($sh($main, $setup)->successful())->toBeTrue();
        // A database in one of the app's containers keeps its files as its own user, readable by no one else.
        expect($docker->exec($main, ['bash', '-c', 'mkdir -p /workspace/tmp/mongo && echo wired > /workspace/tmp/mongo/WiredTiger && chown -R 999:999 /workspace/tmp/mongo && chmod -R go-rwx /workspace/tmp/mongo'], root: true)->successful())->toBeTrue();
        sleep(2);

        expect(app(TaskCopies::class)->fork($task))->toBe([]);

        $copy = $task->sandbox()->firstOrFail()->external_id;
        // Both sleep once the copy's work lets go of them (SBX-007).
        $docker->wake($main);
        $docker->wake($copy);

        expect(trim($sh($copy, 'git branch --show-current')->output))->toBe("task-{$task->id}")
            ->and(trim($sh($copy, 'cat node_modules/left-pad/index.js')->output))->toBe('module.exports=1')
            ->and(trim($docker->exec($copy, ['cat', '/workspace/tmp/mongo/WiredTiger'], root: true)->output))->toBe('wired')
            ->and(trim($sh($copy, 'sqlite3 .onedrop/data/app.db "pragma integrity_check"')->output))->toBe('ok')
            ->and((int) trim($sh($copy, 'sqlite3 .onedrop/data/app.db "select count(*) from hits"')->output))->toBeGreaterThan(0)
            ->and($task->fresh()->base_commit)->toBe(trim($sh($main, 'git rev-parse HEAD')->output))
            // Main kept running while it was copied.
            ->and(trim($sh($main, 'ps -o stat= -p "$(pgrep -f "insert into hits" | head -1)"')->output))->not->toContain('T');

        $preview = $task->sandbox()->firstOrFail()->preview_url;
        expect(retry(20, fn () => Http::timeout(2)->get($preview)->throw()->body(), 500))->toContain('<h1>Main</h1>');

        // The task changes the app; Main doesn't see it until it's applied.
        expect($sh($copy, 'echo "<h1>Main</h1><p>Dark mode</p>" > public/index.html && echo "body{background:#000}" > public/dark.css')->successful())->toBeTrue()
            ->and(trim($sh($main, 'test -e public/dark.css && echo yes || echo no')->output))->toBe('no');

        expect(app(TaskCopies::class)->apply($task->fresh()))->toBe([]);
        $docker->wake($main);

        expect(trim($sh($main, 'cat public/dark.css')->output))->toBe('body{background:#000}')
            ->and(trim($sh($main, 'git log -1 --format=%s')->output))->toBe('Apply task: Dark mode')
            ->and(trim($sh($main, 'git status --porcelain')->output))->toBe('');
    } finally {
        $docker->destroy($main);

        if ($copy) {
            $docker->destroy($copy);
        }

        File::deleteDirectory($storage);
    }
})->group('TASK-003');

test("a task's copy gets the images Main's own Docker built, without building them again", function () {
    $this->artisan('migrate:fresh');
    $storage = sys_get_temp_dir().'/onedrop-task-images-'.bin2hex(random_bytes(3));
    config([
        'sandbox.provider' => 'docker', 'sandbox.providers.docker.storage_path' => $storage, 'sandbox.providers.docker.nested_docker' => 'privileged',
        'sandbox.task_copies' => true, 'sandbox.snapshot_disk' => 'local', 'filesystems.disks.local.root' => "{$storage}/disk",
    ]);
    $docker = copiesTheLongWay();
    app()->instance(SandboxProvider::class, $docker);

    $project = Project::factory()->create();
    CreateSandbox::dispatchSync($project);
    $main = $project->sandbox()->firstOrFail()->external_id;
    $task = Task::factory()->for($project)->create();
    $task->sandbox()->create(['provider' => 'docker', 'status' => SandboxStatus::Creating]);
    $copy = null;

    try {
        retry(30, fn () => $docker->exec($main, ['docker', 'info'])->exitCode === 0 ?: throw new RuntimeException('Docker not up yet'), 1000);
        $built = $docker->exec($main, ['bash', '-c', 'printf "FROM busybox\nRUN echo built-in-main > /made\n" | docker build -q -t acme/app:local - >/dev/null && docker image inspect --format "{{.Id}}" acme/app:local']);
        expect($built->exitCode)->toBe(0, $built->errorOutput);

        app(TaskCopies::class)->fork($task);
        $copy = $task->sandbox()->firstOrFail()->external_id;
        $docker->wake($copy);

        expect(trim($docker->exec($copy, ['docker', 'image', 'inspect', '--format', '{{.Id}}', 'acme/app:local'])->output))->toBe(trim($built->output))
            ->and(trim($docker->exec($copy, ['docker', 'run', '--rm', 'acme/app:local', 'cat', '/made'])->output))->toBe('built-in-main')
            // busybox came from a registry: the copy pulls it itself when it needs it.
            ->and(File::files("{$storage}/disk/project-snapshots/{$project->id}/images"))->toHaveCount(1);
    } finally {
        $docker->destroy($main);

        if ($copy) {
            $docker->destroy($copy);
        }

        File::deleteDirectory($storage);
    }
})->group('TASK-003');

test('fork send streams the paths to storage in parts, with no copy on the disk, and fork get rebuilds them as they were frozen', function () {
    $script = <<<'SH'
        set -e
        mkdir -p /w/sub /h /store && cd /w
        head -c 20000000 /dev/urandom > big && echo hi > sub/a && echo gone > sub/gone
        mkdir db && echo wired > db/WiredTiger && chown -R 999:999 db && chmod -R go-rwx db && echo home > /h/.bashrc
        for i in 0 1 2; do for n in $(seq 0 49); do export ONEDROP_FORK_URL_${i}_${n}=file:///store/$i.$n; done; done
        # A file deleted once the live pass has sent it (its first part is up) is gone from the copy too.
        (until [ -e /store/0.0 ]; do sleep 0.005; done; rm /w/sub/gone) &
        ONEDROP_FORK_PART_BYTES=1000000 bash /opt/fork send /tmp/s /w /missing /h
        wait
        test -f /tmp/s/.done || { cat /tmp/s/.failed; exit 1; }
        echo "parts $(cat /tmp/s/0.parts) $(ls /store | wc -l)"
        for i in 0 1 2; do for n in $(seq 0 49); do [ -e /store/$i.$n ] || unset ONEDROP_FORK_URL_${i}_${n}; done; done
        bash /opt/fork get /tmp/g /c /cm /ch
        test -f /tmp/g/.done || { cat /tmp/g/.failed; exit 1; }
        cmp /w/big /c/big && echo same
        ls /c/sub && stat -c "owner %u %a" /c/db/WiredTiger && cat /ch/.bashrc
        # Too big for the parts it was given: it says so.
        ONEDROP_FORK_PART_BYTES=100000 bash /opt/fork send /tmp/t /w || true
        cat /tmp/t/.failed
        SH;

    $result = Process::timeout(120)->run(['docker', 'run', '--rm', '-u', 'root', '-v', base_path('docker/sandbox/fork').':/opt/fork:ro', '--entrypoint', 'bash', config('sandbox.providers.docker.image'), '-c', $script]);

    expect($result->exitCode())->toBe(0, $result->errorOutput().$result->output())
        // The 20 MB workspace in 1 MB parts (more if the frozen pass sends a file again), nothing for a path that isn't there.
        ->and($result->output())->toMatch('/^parts \d\d \d\d$/m')
        ->and($result->output())->toContain("same\na\nowner 999 600\nhome\n")
        ->and($result->output())->toContain('The app is too big to copy');
})->group('TASK-003');

test('a fork of Main has its files, data, built images and running database, and goes with its image', function () {
    $this->artisan('migrate:fresh');
    $storage = sys_get_temp_dir().'/onedrop-task-fork-'.bin2hex(random_bytes(3));
    config([
        'sandbox.provider' => 'docker', 'sandbox.providers.docker.storage_path' => $storage, 'sandbox.providers.docker.nested_docker' => 'privileged',
        'sandbox.task_copies' => true,
    ]);
    $docker = new DockerSandboxProvider(config('sandbox.providers.docker'));
    app()->instance(SandboxProvider::class, $docker);

    $project = Project::factory()->create();
    CreateSandbox::dispatchSync($project);
    $main = $project->sandbox()->firstOrFail()->external_id;
    $task = Task::factory()->for($project)->create();
    $task->sandbox()->create(['provider' => 'docker', 'status' => SandboxStatus::Creating]);
    $copy = null;
    $sh = fn (string $id, string $script) => $docker->exec($id, ['bash', '-c', "cd /workspace && {$script}"]);

    try {
        retry(30, fn () => $docker->exec($main, ['docker', 'info'])->exitCode === 0 ?: throw new RuntimeException('Docker not up yet'), 1000);
        $built = $docker->exec($main, ['bash', '-c', 'printf "FROM busybox\nRUN echo built-in-main > /made\n" | docker build -q -t acme/app:local - >/dev/null && docker image inspect --format "{{.Id}}" acme/app:local']);
        expect($built->exitCode)->toBe(0, $built->errorOutput);
        $setup = 'echo tmp/ > .gitignore && mkdir -p .onedrop/data && sqlite3 .onedrop/data/app.db "create table hits (id integer primary key, at text)"'
            .' && echo "Build the app" | /opt/onedrop/checkpoint'
            .' && (setsid bash -c "while true; do sqlite3 .onedrop/data/app.db \"insert into hits (at) values (datetime())\"; done" >/dev/null 2>&1 &)';
        expect($sh($main, $setup)->successful())->toBeTrue();
        expect($docker->exec($main, ['bash', '-c', 'mkdir -p /workspace/tmp/mongo && echo wired > /workspace/tmp/mongo/WiredTiger && chown -R 999:999 /workspace/tmp/mongo && chmod -R go-rwx /workspace/tmp/mongo'], root: true)->successful())->toBeTrue();
        sleep(2);

        expect(app(TaskCopies::class)->canFork($project->sandbox()->firstOrFail(), $project))->toBeTrue();
        app(TaskCopies::class)->fork($task);
        $copy = $task->sandbox()->firstOrFail()->external_id;
        $image = trim(Process::run(['docker', 'inspect', '--format', '{{.Config.Image}}', $copy])->output());
        // Both sleep once the copy's work lets go of them (SBX-007).
        $docker->wake($main);
        $docker->wake($copy);
        retry(30, fn () => $docker->exec($copy, ['docker', 'info'])->exitCode === 0 ?: throw new RuntimeException('Docker not up yet'), 1000);

        expect($image)->toStartWith(DockerSandboxProvider::FORK_IMAGE.':')
            ->and(trim($sh($copy, 'git branch --show-current')->output))->toBe("task-{$task->id}")
            ->and(trim($docker->exec($copy, ['stat', '-c', '%u', '/workspace/tmp/mongo/WiredTiger'], root: true)->output))->toBe('999')
            ->and(trim($sh($copy, 'sqlite3 .onedrop/data/app.db "pragma integrity_check"')->output))->toBe('ok')
            ->and(trim($docker->exec($copy, ['docker', 'image', 'inspect', '--format', '{{.Id}}', 'acme/app:local'])->output))->toBe(trim($built->output))
            ->and($docker->isOutdated($copy))->toBeFalse();

        $docker->destroy($copy);
        $copy = null;

        expect(Process::run(['docker', 'image', 'inspect', $image])->failed())->toBeTrue();
    } finally {
        $docker->destroy($main);

        if ($copy) {
            $docker->destroy($copy);
        }

        File::deleteDirectory($storage);
    }
})->group('TASK-008');
