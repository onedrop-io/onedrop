<?php

use App\Enums\MessageRole;
use App\Enums\ProjectStatus;
use App\Enums\SandboxStatus;
use App\Enums\TaskStage;
use App\Enums\TaskSyncStatus;
use App\Jobs\DestroySandbox;
use App\Jobs\ForkTaskSandbox;
use App\Jobs\RunAgentTask;
use App\Jobs\SyncGitRemote;
use App\Jobs\SyncPullRequestTask;
use App\Jobs\SyncTask;
use App\Models\AgentConnection;
use App\Models\Project;
use App\Models\Sandbox;
use App\Models\Task;
use App\Models\User;
use App\Sandbox\Agents\AgentQueue;
use App\Sandbox\Agents\AgentRunner;
use App\Sandbox\Agents\FakeAgentRunner;
use App\Sandbox\CopySteps;
use App\Sandbox\ExecResult;
use App\Sandbox\GitException;
use App\Sandbox\GitRemote;
use App\Sandbox\Providers\FakeSandboxProvider;
use App\Sandbox\SandboxException;
use App\Sandbox\SandboxProvider;
use App\Sandbox\TaskCopies;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

beforeEach(function () {
    config(['sandbox.task_copies' => true]);
    // What a merge brought in: a dependency changed, so the agent sets the app up.
    $this->mergedFiles = "package.json\nsrc/app.ts\n";

    // The sandbox side of docker/sandbox/fork: snapshots finish at once, branches start at "abc123".
    $this->provider = new FakeSandboxProvider;
    $this->mergeResult = new ExecResult(0, '');
    $this->services = '';
    $this->images = '';
    $this->provider->execUsing = fn (array $command) => match (true) {
        $command[0] === 'bash' && ($command[3] ?? null) === 'check' => new ExecResult(0, "done\n"),
        $command[0] === '/opt/onedrop/fork' && $command[1] === 'branch' => new ExecResult(0, "abc123\n"),
        $command[0] === '/opt/onedrop/fork' && $command[1] === 'merge' => $this->mergeResult,
        $command[0] === '/opt/onedrop/fork' && $command[1] === 'services' => new ExecResult(0, $this->services),
        $command[0] === '/opt/onedrop/fork' && $command[1] === 'images' => new ExecResult(0, $this->images),
        $command[0] === '/opt/onedrop/fork' && $command[1] === 'incoming' => new ExecResult(0, str_repeat('f', 40)."\n"),
        $command[0] === 'bash' && ($command[3] ?? null) === 'merged-files' => new ExecResult(0, $this->mergedFiles),
        default => new ExecResult(0, ''),
    };
    app()->instance(SandboxProvider::class, $this->provider);
    app()->instance(AgentRunner::class, new FakeAgentRunner);

    $this->user = User::factory()->has(AgentConnection::factory())->create();
    $this->project = Project::factory()->for($this->user)->create();
    $this->main = Sandbox::factory()->for($this->project)->create(['external_id' => 'main-1', 'status' => SandboxStatus::Running]);
    $this->actingAs($this->user);
});

/**
 * The commands run in a sandbox, by provider id.
 *
 * @return list<list<string>>
 */
function commandsIn(FakeSandboxProvider $provider, string $id): array
{
    return collect($provider->executed)->where('id', $id)->pluck('command')->values()->all();
}

test("a task's first message makes its own copy of the app before its agent runs", function () {
    Bus::fake();

    $this->post(route('projects.tasks.store', $this->project), ['content' => 'Add dark mode']);

    $task = Task::sole();
    expect($task->sandbox->status)->toBe(SandboxStatus::Creating)
        ->and($this->project->sandbox->is($this->main))->toBeTrue();
    Bus::assertChained([ForkTaskSandbox::class, RunAgentTask::class]);
})->group('TASK-003');

test('the copy is Main\'s kept paths at one instant, on its own branch, with its own storage', function () {
    $task = Task::factory()->for($this->project)->create();
    $task->sandbox()->create(['provider' => 'fake', 'status' => SandboxStatus::Creating]);

    (new ForkTaskSandbox($task))->handle(app(TaskCopies::class), app(AgentQueue::class));

    $copy = $task->sandbox()->first();
    // The first after checking Main's tool files (SBX-002).
    $snapshot = collect(commandsIn($this->provider, 'main-1'))->reject(fn (array $command) => str_contains($command[2] ?? '', 'ONEDROP_TOOL_PATHS'))->first();

    expect($snapshot)->toMatchArray([0 => '/opt/onedrop/fork', 1 => 'snapshot'])
        ->and(array_slice($snapshot, 3))->toBe(['/workspace', '/data/storage', '/home/sandbox'])
        ->and(collect($this->provider->executed)->firstWhere('command', $snapshot)['detach'])->toBeTrue()
        // As root: files a database's container owns as its own user are copied too, and cleared up after.
        ->and(collect($this->provider->executed)->firstWhere('command', $snapshot)['root'])->toBeTrue()
        ->and(collect($this->provider->executed)->where('id', 'main-1')->first(fn (array $exec) => $exec['command'][0] === 'rm')['root'])->toBeTrue()
        ->and($copy->status)->toBe(SandboxStatus::Running)
        ->and($copy->project_id)->toBe($this->project->id)
        ->and($this->provider->created[$copy->external_id]->storageKey)->toBe("project-{$this->project->id}-task-{$task->id}")
        ->and(commandsIn($this->provider, $copy->external_id))->toContain(['/opt/onedrop/fork', 'branch', "task-{$task->id}"], ['/opt/onedrop/restart'])
        ->and(collect($this->provider->copied)->where(0, 'in')->where(1, $copy->external_id)->pluck(2)->all())->toBe(['/workspace', '/data/storage', '/home/sandbox'])
        ->and($task->fresh()->base_commit)->toBe('abc123')
        ->and($this->project->fresh()->sandbox->is($this->main))->toBeTrue();
})->group('TASK-003');

test('a Main stopped for sitting idle is woken before its copy is made, before anything runs in it', function () {
    $this->main->forceFill(['suspended_at' => now()->subMinutes(10), 'stopped_at' => now()->subMinutes(5)])->save();
    $this->provider->wakes = true;
    $task = Task::factory()->for($this->project)->create();
    $task->sandbox()->create(['provider' => 'fake', 'status' => SandboxStatus::Creating]);

    (new ForkTaskSandbox($task))->handle(app(TaskCopies::class), app(AgentQueue::class));

    expect($this->provider->woken()[0] ?? null)->toBe('main-1')
        ->and($this->main->fresh()->only('suspended_at', 'stopped_at'))->toBe(['suspended_at' => null, 'stopped_at' => null])
        ->and($task->sandbox()->first()->status)->toBe(SandboxStatus::Running);
})->group('TASK-003', 'SBX-007');

describe('where the provider forks sandboxes', function () {
    beforeEach(function () {
        $this->provider->forks = true;
        $this->task = Task::factory()->for($this->project)->create();
        $this->task->sandbox()->create(['provider' => 'fake', 'status' => SandboxStatus::Creating]);
    });

    test('the copy is a fork of Main, on its own branch, with its own settings, and nothing goes through storage', function () {
        (new ForkTaskSandbox($this->task))->handle(app(TaskCopies::class), app(AgentQueue::class));

        $copy = $this->task->sandbox()->first();
        $mainCommands = collect(commandsIn($this->provider, 'main-1'))->reject(fn (array $command) => str_contains($command[2] ?? '', 'ONEDROP_TOOL_PATHS'));

        expect($copy->status)->toBe(SandboxStatus::Running)
            ->and($this->provider->forked)->toBe([$copy->external_id => 'main-1'])
            ->and($this->provider->created[$copy->external_id]->storageKey)->toBe("project-{$this->project->id}-task-{$this->task->id}")
            ->and(commandsIn($this->provider, $copy->external_id))->toContain(['/opt/onedrop/fork', 'branch', "task-{$this->task->id}"], ['/opt/onedrop/restart'])
            // No snapshot of Main, no files copied in, no images carried.
            ->and($mainCommands->filter(fn (array $command) => $command[0] === '/opt/onedrop/fork')->all())->toBe([])
            ->and($this->provider->copied)->toBe([])
            ->and($this->task->fresh()->base_commit)->toBe('abc123')
            ->and(CopySteps::current($this->task))->toBeNull();
    })->group('TASK-008');

    test("a fork the provider couldn't make is copied the long way instead, and reported", function () {
        Exceptions::fake();
        $this->provider->forkFails = 'E2B is down';

        (new ForkTaskSandbox($this->task))->handle(app(TaskCopies::class), app(AgentQueue::class));

        $copy = $this->task->sandbox()->first();

        expect($copy->status)->toBe(SandboxStatus::Running)
            ->and($copy->error)->toBeNull()
            ->and($this->provider->forked)->toBe([])
            ->and(collect($this->provider->copied)->where(0, 'in')->where(1, $copy->external_id)->pluck(2)->all())->toBe(['/workspace', '/data/storage', '/home/sandbox']);
        Exceptions::assertReported(fn (SandboxException $e) => str_contains($e->getMessage(), 'E2B is down'));
    })->group('TASK-008');

    test('a copy made on another provider than Main\'s is copied, not forked', function () {
        $this->main->update(['provider' => 'docker']);

        expect(app(TaskCopies::class)->canFork($this->main->fresh(), $this->project))->toBeFalse();
    })->group('TASK-008');

    test("a fork whose branch can't be checked out fails the copy and is deleted, not copied again the long way", function () {
        $this->provider->execUsing = fn (array $command) => $command[0] === '/opt/onedrop/fork' && $command[1] === 'branch'
            ? new ExecResult(1, '', 'not a git repository')
            : new ExecResult(0, '');

        expect(fn () => app(TaskCopies::class)->fork($this->task))->toThrow(SandboxException::class);

        $copy = $this->task->sandbox()->first();

        expect($copy->status)->toBe(SandboxStatus::Failed)
            ->and($copy->external_id)->toBeNull()
            ->and($this->provider->created)->toHaveCount(0)
            ->and($this->provider->copied)->toBe([]);
    })->group('TASK-008');
});

test('a copy a deploy cut off starts over by itself, without a second step in the chat or the half-made copy', function () {
    Queue::fake([DestroySandbox::class]);
    config(['filesystems.disks.local.driver' => 's3', 'sandbox.snapshot_disk' => 'local']);
    Storage::fake('local', ['serve' => true]);
    Storage::disk('local')->buildTemporaryUploadUrlsUsing(fn (string $path) => ['url' => "https://bucket.test/{$path}?upload", 'headers' => []]);
    $task = Task::factory()->for($this->project)->create(['status' => ProjectStatus::Working]);
    $task->messages()->create(['role' => MessageRole::Activity, 'content' => 'Making a copy of the app for this task']);
    // What the attempt the deploy stopped left: a copy started on the provider, and parts it sent up. The task's own
    // saved layers aren't its.
    $task->sandbox()->create(['provider' => 'fake', 'status' => SandboxStatus::Creating, 'external_id' => 'half-made']);
    $folder = "project-snapshots/{$this->project->id}/tasks/{$task->id}";
    Storage::disk('local')->put("{$folder}/copy-oldpart/0.0.tar.zst", 'files');
    Storage::disk('local')->put("{$folder}/workspace-abc.tar.zst", 'layer');

    $job = (new ForkTaskSandbox($task))->withFakeQueueInteractions();
    $job->job->attempts = 2;
    $job->handle(app(TaskCopies::class), app(AgentQueue::class));

    $job->assertNotFailed();
    expect($task->sandbox()->first()->status)->toBe(SandboxStatus::Running)
        ->and($task->sandbox()->first()->external_id)->not->toBe('half-made')
        ->and($task->messages()->where('content', 'Making a copy of the app for this task')->count())->toBe(1)
        ->and(Storage::disk('local')->allFiles($folder))->toBe(["{$folder}/workspace-abc.tar.zst"]);
    Queue::assertPushed(DestroySandbox::class, fn (DestroySandbox $destroy) => $destroy->externalId === 'half-made');
})->group('TASK-003', 'ADMIN-010');

test('a copy the queue gave up on says why in the chat and on the bar, and Try again makes it again without the agent', function () {
    Queue::fake();
    config(['inertia.ssr.enabled' => false]);
    $task = Task::factory()->for($this->project)->create(['status' => ProjectStatus::Working, 'sync_status' => TaskSyncStatus::Forking]);
    $task->sandbox()->create(['provider' => 'fake', 'status' => SandboxStatus::Creating]);

    // Cut off by a deploy every time it was handed out (ADMIN-010).
    (new ForkTaskSandbox($task, checkOutOnly: true))->failed(new MaxAttemptsExceededException('App\\Jobs\\ForkTaskSandbox has been attempted too many times.'));

    $error = $task->sandbox()->first()->error;
    expect($error)->toContain('interrupted too many times')
        ->and($task->fresh()->only('status', 'sync_status'))->toBe(['status' => ProjectStatus::Idle, 'sync_status' => null])
        ->and($task->messages()->where('role', MessageRole::Assistant)->value('content'))->toBe("I couldn't make this task's copy of the app: {$error}");

    $this->get(route('projects.tasks.show', [$this->project, $task]))
        ->assertInertia(fn ($page) => $page->where('task.has_copy', false)->where('task.copy_error', $error));

    $this->post(route('projects.tasks.copy.retry', [$this->project, $task]))->assertRedirect();

    expect($task->fresh()->only('status', 'sync_status'))->toBe(['status' => ProjectStatus::Working, 'sync_status' => TaskSyncStatus::Forking])
        ->and($task->sandbox()->first()->status)->toBe(SandboxStatus::Creating);
    Queue::assertPushed(ForkTaskSandbox::class, fn ($job) => $job->checkOutOnly);

    // Only a copy that failed is made again.
    $this->post(route('projects.tasks.copy.retry', [$this->project, $task]))->assertSessionHas('inertia.flash_data.toast.type', 'error');
    Queue::assertPushed(ForkTaskSandbox::class, 1);
})->group('TASK-003');

test('the chat warns about data services outside the sandbox, which the copy still shares', function () {
    $this->services = "db.example.com\ncache.internal\n";
    $task = Task::factory()->for($this->project)->create();
    $task->sandbox()->create(['provider' => 'fake', 'status' => SandboxStatus::Creating]);

    (new ForkTaskSandbox($task))->handle(app(TaskCopies::class), app(AgentQueue::class));

    expect($task->messages()->pluck('content')->last())->toBe("This copy still uses db.example.com and cache.internal from the app's settings, shared with Main");
})->group('TASK-003');

test('with signed links, Main uploads its files to storage and the copy downloads them itself, never through the platform', function () {
    config(['filesystems.disks.local.driver' => 's3', 'sandbox.snapshot_disk' => 'local']);
    Storage::fake('local', ['serve' => true]);
    Storage::disk('local')->buildTemporaryUploadUrlsUsing(fn (string $path) => ['url' => "https://bucket.test/{$path}?upload", 'headers' => ['Content-Type' => 'application/zstd']]);
    $task = Task::factory()->for($this->project)->create();
    $task->sandbox()->create(['provider' => 'fake', 'status' => SandboxStatus::Creating]);
    $this->provider->execUsing = function (array $command, array $env = []) {
        // Main's parts land in storage, as a real upload's would: two for the workspace, one for the home folder, none
        // for an empty /data/storage.
        if ($command[0] === '/opt/onedrop/fork' && $command[1] === 'send') {
            foreach (['0_0', '0_1', '2_0'] as $part) {
                Storage::disk('local')->put(Str::between($env["ONEDROP_FORK_URL_{$part}"], 'https://bucket.test/', '?upload'), 'files');
            }
        }

        return match (true) {
            $command[0] === 'bash' && ($command[3] ?? null) === 'check' => new ExecResult(0, "done\n"),
            $command[0] === '/opt/onedrop/fork' && $command[1] === 'branch' => new ExecResult(0, "abc123\n"),
            default => new ExecResult(0, ''),
        };
    };

    (new ForkTaskSandbox($task))->handle(app(TaskCopies::class), app(AgentQueue::class));

    $copy = $task->sandbox()->first();
    $put = collect($this->provider->executed)->first(fn (array $exec) => ($exec['command'][1] ?? null) === 'send');
    $get = collect($this->provider->executed)->first(fn (array $exec) => ($exec['command'][1] ?? null) === 'get');
    $folder = "project-snapshots/{$this->project->id}/tasks/{$task->id}/copy-";

    expect($copy->status)->toBe(SandboxStatus::Running)
        // Nothing of the app's files passes through the platform.
        ->and(collect($this->provider->copied)->filter(fn (array $copied) => in_array($copied[2] ?? null, ['/workspace', '/data/storage', '/home/sandbox'], true)))->toBeEmpty()
        ->and($put['id'])->toBe('main-1')
        ->and($put['root'])->toBeTrue()
        ->and($put['detach'])->toBeTrue()
        ->and(array_slice($put['command'], 3))->toBe(['/workspace', '/data/storage', '/home/sandbox'])
        ->and($put['env']['ONEDROP_FORK_URL_0_0'])->toStartWith("https://bucket.test/{$folder}")->toEndWith('/0.0.tar.zst?upload')
        ->and($put['env']['ONEDROP_FORK_URL_2_63'])->toEndWith('/2.63.tar.zst?upload')
        ->and($put['env']['ONEDROP_FORK_PART_BYTES'])->toBe((string) TaskCopies::PART_BYTES)
        ->and($put['env']['ONEDROP_FORK_HEADERS_2'])->toBe('Content-Type: application/zstd')
        ->and($get['id'])->toBe($copy->external_id)
        ->and($get['root'])->toBeTrue()
        ->and(array_slice($get['command'], 3))->toBe(['/workspace', '/data/storage', '/home/sandbox'])
        // Only the parts that went up, in order.
        ->and(array_keys($get['env']))->toBe(['ONEDROP_FORK_URL_0_0', 'ONEDROP_FORK_URL_0_1', 'ONEDROP_FORK_URL_2_0'])
        // Unpacked before the copy goes to its branch and its app starts.
        ->and(commandsIn($this->provider, $copy->external_id))->toContain(['/opt/onedrop/fork', 'branch', "task-{$task->id}"], ['/opt/onedrop/restart'])
        // The stored files only carried the copy.
        ->and(Storage::disk('local')->allFiles("project-snapshots/{$this->project->id}/tasks/{$task->id}"))->toBeEmpty();
})->group('TASK-003');

test('parts Main sent before its copy failed are deleted from storage', function () {
    config(['filesystems.disks.local.driver' => 's3', 'sandbox.snapshot_disk' => 'local']);
    Storage::fake('local', ['serve' => true]);
    Storage::disk('local')->buildTemporaryUploadUrlsUsing(fn (string $path) => ['url' => "https://bucket.test/{$path}?upload", 'headers' => []]);
    $task = Task::factory()->for($this->project)->create();
    $task->sandbox()->create(['provider' => 'fake', 'status' => SandboxStatus::Creating]);
    $this->provider->execUsing = function (array $command, array $env = []) {
        if ($command[0] === '/opt/onedrop/fork' && $command[1] === 'send') {
            Storage::disk('local')->put(Str::between($env['ONEDROP_FORK_URL_0_0'], 'https://bucket.test/', '?upload'), 'files');
        }

        return ($command[3] ?? null) === 'check' ? new ExecResult(3, 'curl: (56) Recv failure') : new ExecResult(0, '');
    };

    $job = (new ForkTaskSandbox($task))->withFakeQueueInteractions();
    $job->handle(app(TaskCopies::class), app(AgentQueue::class));

    $job->assertFailed();
    expect(Storage::disk('local')->allFiles("project-snapshots/{$this->project->id}/tasks/{$task->id}"))->toBeEmpty();
})->group('TASK-003');

test("Main on an older image gets the fork tool that knows send before uploading, so the upload can't vanish into a 15-minute wait", function () {
    config(['filesystems.disks.local.driver' => 's3', 'sandbox.snapshot_disk' => 'local']);
    Storage::fake('local', ['serve' => true]);
    Storage::disk('local')->buildTemporaryUploadUrlsUsing(fn (string $path) => ['url' => "https://bucket.test/{$path}?upload", 'headers' => []]);
    $task = Task::factory()->for($this->project)->create();
    $task->sandbox()->create(['provider' => 'fake', 'status' => SandboxStatus::Creating]);

    (new ForkTaskSandbox($task))->handle(app(TaskCopies::class), app(AgentQueue::class));

    $executed = collect($this->provider->executed);
    $put = $executed->search(fn (array $exec) => ($exec['command'][1] ?? null) === 'send');
    $installed = collect($this->provider->installed)->where('id', 'main-1')->filter(fn (array $install) => in_array('fork', $install['files'], true));

    expect($task->sandbox()->first()->status)->toBe(SandboxStatus::Running)
        ->and($installed)->not->toBeEmpty()
        ->and($executed[$put]['command'][0])->toBe('/opt/onedrop/fork');
})->group('TASK-003');

test("where the provider can't install tools, the sandboxes run the current fork tool from /tmp", function () {
    config(['filesystems.disks.local.driver' => 's3', 'sandbox.snapshot_disk' => 'local']);
    Storage::fake('local', ['serve' => true]);
    Storage::disk('local')->buildTemporaryUploadUrlsUsing(fn (string $path) => ['url' => "https://bucket.test/{$path}?upload", 'headers' => []]);
    $this->provider->installs = false;
    $task = Task::factory()->for($this->project)->create();
    $task->sandbox()->create(['provider' => 'fake', 'status' => SandboxStatus::Creating]);

    (new ForkTaskSandbox($task))->handle(app(TaskCopies::class), app(AgentQueue::class));

    $copy = $task->sandbox()->first();
    $put = collect($this->provider->executed)->first(fn (array $exec) => ($exec['command'][2] ?? null) === 'send');
    $get = collect($this->provider->executed)->first(fn (array $exec) => ($exec['command'][2] ?? null) === 'get');
    $tools = collect($this->provider->copied)->filter(fn (array $copied) => str_starts_with($copied[2], '/tmp/onedrop-tools-'));

    expect($copy->status)->toBe(SandboxStatus::Running)
        ->and($put['id'])->toBe('main-1')
        ->and($put['command'][0])->toBe('bash')
        ->and($put['command'][1])->toStartWith('/tmp/onedrop-tools-')->toEndWith('/fork')
        ->and($get['id'])->toBe($copy->external_id)
        ->and($get['command'][1])->toStartWith('/tmp/onedrop-tools-')
        ->and($tools->pluck(1)->all())->toBe(['main-1', $copy->external_id]);
})->group('TASK-003');

test('the copy gets the Docker images Main built itself, each stored once and loaded through signed links', function () {
    config(['filesystems.disks.local.driver' => 's3', 'sandbox.snapshot_disk' => 'local']);
    Storage::fake('local', ['serve' => true]);
    Storage::disk('local')->buildTemporaryUploadUrlsUsing(fn (string $path) => ['url' => "https://bucket.test/{$path}?upload", 'headers' => ['Content-Type' => 'application/zstd']]);
    $folder = "project-snapshots/{$this->project->id}/images";
    // Stored for an earlier task: loaded without saving it again. An image Main has since built again goes.
    Storage::disk('local')->put("{$folder}/bbb.tar.zst", 'api');
    Storage::disk('local')->put("{$folder}/old.tar.zst", 'old');
    $this->images = "sha256:aaa ghcr.io/acme/app:latest ghcr.io/acme/app:dev\nsha256:bbb ghcr.io/acme/api:latest\n";
    $task = Task::factory()->for($this->project)->create();
    $task->sandbox()->create(['provider' => 'fake', 'status' => SandboxStatus::Creating]);

    (new ForkTaskSandbox($task))->handle(app(TaskCopies::class), app(AgentQueue::class));

    $copy = $task->sandbox()->first();
    $saves = collect($this->provider->executed)->filter(fn (array $exec) => ($exec['command'][1] ?? null) === 'save-image');
    $loads = collect($this->provider->executed)->filter(fn (array $exec) => ($exec['command'][1] ?? null) === 'load-image');
    $copyCommands = commandsIn($this->provider, $copy->external_id);

    expect($saves)->toHaveCount(1)
        ->and($saves->first()['id'])->toBe('main-1')
        ->and(array_slice($saves->first()['command'], 4))->toBe(['ghcr.io/acme/app:latest', 'ghcr.io/acme/app:dev'])
        ->and($saves->first()['env'])->toBe(['ONEDROP_IMAGE_URL' => "https://bucket.test/{$folder}/aaa.tar.zst?upload", 'ONEDROP_IMAGE_HEADERS' => 'Content-Type: application/zstd'])
        ->and($saves->first()['detach'])->toBeTrue()
        ->and($loads)->toHaveCount(2)
        ->and($loads->pluck('id')->unique()->all())->toBe([$copy->external_id])
        ->and($loads->pluck('command')->map(fn (array $command) => $command[3])->all())->toBe(['url', 'url'])
        ->and($loads->pluck('env')->map(fn (array $env) => str_contains($env['ONEDROP_IMAGE_URL'], 'bbb.tar.zst'))->all())->toBe([false, true])
        // Loaded before the app starts, so its compose stack finds them.
        ->and(array_search(['/opt/onedrop/restart'], $copyCommands, true))->toBeGreaterThan(collect($copyCommands)->search(fn (array $command) => ($command[1] ?? null) === 'load-image'))
        ->and($copy->status)->toBe(SandboxStatus::Running);
    Storage::disk('local')->assertMissing("{$folder}/old.tar.zst");
    Storage::disk('local')->assertExists("{$folder}/bbb.tar.zst");
})->group('TASK-003');

test("a copy whose images can't be carried still starts, and builds them itself", function () {
    config(['filesystems.disks.local.driver' => 's3', 'sandbox.snapshot_disk' => 'local']);
    Storage::fake('local', ['serve' => true]);
    Storage::disk('local')->buildTemporaryUploadUrlsUsing(fn (string $path) => ['url' => "https://bucket.test/{$path}", 'headers' => []]);
    $this->images = "sha256:aaa ghcr.io/acme/app:latest\n";
    $this->provider->execUsing = fn (array $command) => match (true) {
        ($command[3] ?? null) === 'check' && str_contains($command[4], 'onedrop-image') => new ExecResult(3, 'no space left on device'),
        ($command[3] ?? null) === 'check' => new ExecResult(0, "done\n"),
        $command[0] === '/opt/onedrop/fork' && $command[1] === 'images' => new ExecResult(0, $this->images),
        default => new ExecResult(0, ''),
    };
    $task = Task::factory()->for($this->project)->create();
    $task->sandbox()->create(['provider' => 'fake', 'status' => SandboxStatus::Creating]);

    (new ForkTaskSandbox($task))->handle(app(TaskCopies::class), app(AgentQueue::class));

    expect($task->sandbox()->first()->status)->toBe(SandboxStatus::Running)
        ->and(commandsIn($this->provider, $task->sandbox()->first()->external_id))->toContain(['/opt/onedrop/restart']);
})->group('TASK-003');

test("a copy that can't be made says why and stops the run", function () {
    $this->provider->execUsing = fn (array $command) => ($command[3] ?? null) === 'check'
        ? new ExecResult(3, "No space left on device\nrsync error: some files could not be transferred")
        : new ExecResult(0, '');
    $task = Task::factory()->for($this->project)->working()->create();
    $task->sandbox()->create(['provider' => 'fake', 'status' => SandboxStatus::Creating]);

    $job = (new ForkTaskSandbox($task))->withFakeQueueInteractions();
    $job->handle(app(TaskCopies::class), app(AgentQueue::class));

    $job->assertFailed();
    // Out of disk space, it says so and how to free some, not rsync's words.
    expect($task->messages()->pluck('content')->last())->toBe("I couldn't make this task's copy of the app: Couldn't copy the app: its sandbox is out of disk space. Free some in its Shell (`du -sh * | sort -h` shows what takes it), then try again.")
        ->and($task->fresh()->status)->toBe(ProjectStatus::Idle)
        ->and($task->sandbox()->first()->status)->toBe(SandboxStatus::Failed);
})->group('TASK-003');

test("the task's page shows its own copy, and its tools work on it", function () {
    $task = Task::factory()->for($this->project)->create();
    $task->sandbox()->create(['provider' => 'fake', 'external_id' => 'copy-1', 'status' => SandboxStatus::Running, 'preview_url' => 'http://127.0.0.1:9999']);
    $this->main->update(['preview_url' => 'http://127.0.0.1:1111']);

    $this->get(route('projects.tasks.show', [$this->project, $task]))
        ->assertInertia(fn ($page) => $page
            ->where('sandbox.preview_url', 'http://127.0.0.1:9999')
            ->where('task.own_copy', true)
            ->where('task.has_copy', true));

    $this->get(route('projects.show', $this->project))
        ->assertInertia(fn ($page) => $page->where('sandbox.preview_url', 'http://127.0.0.1:1111'));

    $this->getJson(route('projects.logs.index', $this->project), ['referer' => route('projects.tasks.show', [$this->project, $task])]);
    $this->getJson(route('projects.logs.index', $this->project));

    expect(collect($this->provider->executed)->pluck('id')->unique()->values()->all())->toBe(['copy-1', 'main-1']);
})->group('TASK-003');

test("on a task's page, Source Control acts on the task's copy, and Push and Pull go through its pull request", function () {
    Queue::fake();
    $this->project->update(['git_remote_url' => 'https://github.com/dev/timer.git', 'git_sync_status' => 'failed', 'git_sync_error' => "Main's old error"]);
    $task = Task::factory()->for($this->project)->create(['pull_request_number' => 12, 'pull_request_branch' => 'fix', 'sync_error' => 'The push was rejected.']);
    $task->sandbox()->create(['provider' => 'fake', 'external_id' => 'copy-1', 'status' => SandboxStatus::Running]);
    $this->provider->execUsing = fn (array $command, array $env) => new ExecResult(0, isset($env['APP_GIT_REQUEST'])
        ? json_encode(['ok' => true, 'data' => ['initialized' => true, 'branch' => 'fix', 'branches' => ['fix'], 'head' => str_repeat('a', 40), 'staged' => [], 'changes' => [], 'more_changes' => false, 'tracking' => null, 'state' => null]])
        : '');
    $page = ['referer' => route('projects.tasks.show', [$this->project, $task])];

    $this->postJson(route('projects.git.stage', $this->project), ['paths' => ['a.txt']], $page)->assertOk();
    $this->postJson(route('projects.git.discard', $this->project), [], $page)
        ->assertOk()
        ->assertJsonPath('remote.sync_error', null);

    expect(collect($this->provider->executed)->pluck('id')->unique()->values()->all())->toBe(['copy-1'])
        ->and($task->fresh()->sync_error)->toBeNull()
        ->and($this->project->fresh()->git_sync_error)->toBe("Main's old error");

    $this->postJson(route('projects.git.push', $this->project), [], $page)
        ->assertOk()
        ->assertJsonPath('remote.sync_status', 'pushing');

    expect($task->fresh()->sync_status)->toBe(TaskSyncStatus::Pushing);
    Queue::assertPushed(SyncPullRequestTask::class, fn (SyncPullRequestTask $job) => $job->task->is($task) && $job->direction === TaskSyncStatus::Pushing);
    Queue::assertNotPushed(SyncGitRemote::class);

    // A task without a pull request pulls its copy's own branch, still never Main's.
    $other = Task::factory()->for($this->project)->create();
    $other->sandbox()->create(['provider' => 'fake', 'external_id' => 'copy-2', 'status' => SandboxStatus::Running]);

    $this->postJson(route('projects.git.pull', $this->project), [], ['referer' => route('projects.tasks.show', [$this->project, $other])])
        ->assertOk()
        ->assertJsonPath('remote.sync_status', 'pulling');
    Queue::assertPushed(SyncPullRequestTask::class, fn (SyncPullRequestTask $job) => $job->task->is($other) && $job->direction === TaskSyncStatus::Pulling);
    Queue::assertNotPushed(SyncGitRemote::class);
})->group('TASK-003', 'GIT-004', 'GIT-014');

test("a task without a pull request pushes its copy's branch under a readable name, and never to the default branch", function () {
    $this->project->update(['git_remote_url' => 'https://github.com/dev/timer.git']);
    $task = Task::factory()->for($this->project)->create(['title' => 'Dark mode']);
    $copy = $task->sandbox()->create(['provider' => 'fake', 'external_id' => 'copy-1', 'status' => SandboxStatus::Running]);
    $this->branch = "task-{$task->id}";
    $this->gitOps = [];
    $this->provider->execUsing = function (array $command, array $env) {
        if (! isset($env['APP_GIT_REQUEST'])) {
            return new ExecResult(0, '');
        }

        $request = json_decode($env['APP_GIT_REQUEST'], true);
        $this->gitOps[] = $request;

        return new ExecResult(0, json_encode(['ok' => true, 'data' => ['initialized' => true, 'branch' => $this->branch, 'branches' => [$this->branch], 'head' => str_repeat('a', 40), 'staged' => [], 'changes' => [], 'more_changes' => false, 'tracking' => null, 'state' => null]]));
    };
    $readable = "onedrop/task-{$task->id}-dark-mode";

    $remote = Mockery::mock(GitRemote::class);
    $remote->shouldReceive('remoteDefaultBranch')->andReturn('2.x');
    $remote->shouldReceive('pushBundle')->once()->with(Mockery::type(Project::class), Mockery::type('string'), $readable)->andReturn(str_repeat('b', 40));
    $remote->shouldReceive('pull')->once()->with(Mockery::type(Project::class), 'feature', Mockery::on(fn ($sandbox) => $sandbox->is($copy)));
    app()->instance(GitRemote::class, $remote);
    $copies = app(TaskCopies::class);

    expect($copies->pushTaskBranch($task))->toBe(['branch' => $readable, 'sha' => str_repeat('b', 40)])
        ->and(collect($this->gitOps)->whereIn('op', ['rename_branch', 'pushed'])->values()->all())->toBe([
            ['op' => 'rename_branch', 'branch' => $readable],
            ['op' => 'pushed', 'branch' => $readable, 'sha' => str_repeat('b', 40)],
        ]);

    // A branch the user picked keeps its name, both ways.
    $this->branch = 'feature';
    expect($copies->pullTaskBranch($task))->toBe('feature');

    // The repository's default branch is never pushed to from a task.
    foreach (['2.x', 'main'] as $default) {
        $this->branch = $default;
        expect(fn () => $copies->pushTaskBranch($task))->toThrow(GitException::class, "A task doesn't push to {$default}, the repository's default branch.");
    }
})->group('TASK-003');

test("applying merges the task into Main, hands the rest to Main's agent, and removes the copy", function () {
    Queue::fake();
    $task = Task::factory()->for($this->project)->create(['title' => 'Dark mode', 'stage' => TaskStage::Review]);
    $task->sandbox()->create(['provider' => 'fake', 'external_id' => 'copy-1', 'status' => SandboxStatus::Running]);

    $this->post(route('projects.tasks.apply', [$this->project, $task]))->assertRedirect();

    expect($task->fresh()->sync_status)->toBe(TaskSyncStatus::Applying);
    Queue::assertPushed(SyncTask::class);

    (new SyncTask($task->fresh(), TaskSyncStatus::Applying))->handle(app(TaskCopies::class), app(AgentQueue::class));

    $task->refresh();
    expect(commandsIn($this->provider, 'copy-1')[0][2])->toContain('/opt/onedrop/fork bundle')
        ->and(collect(commandsIn($this->provider, 'main-1'))->first(fn ($command) => $command[0] === '/opt/onedrop/fork'))->toMatchArray([1 => 'merge', 3 => 'Apply task: Dark mode'])
        ->and($task->stage)->toBe(TaskStage::Done)
        ->and($task->applied_at)->not->toBeNull()
        ->and($task->sync_status)->toBeNull()
        ->and($task->sandbox()->exists())->toBeFalse()
        ->and($this->project->fresh()->status)->toBe(ProjectStatus::Working)
        ->and($this->project->messages()->where('role', MessageRole::User)->sole()->content)->toContain('The work from the task “Dark mode”')
        ->and($this->project->messages()->where('role', MessageRole::User)->sole()->content)->not->toContain('conflicts');
    Queue::assertPushed(DestroySandbox::class, fn (DestroySandbox $job) => $job->externalId === 'copy-1');
    Queue::assertPushed(RunAgentTask::class, fn (RunAgentTask $job) => $job->message->task_id === null);
})->group('TASK-003');

test("conflicts are left for Main's agent to resolve", function () {
    Queue::fake();
    $this->mergeResult = new ExecResult(3, "app.css\nroutes/web.php\n");
    $task = Task::factory()->for($this->project)->create(['title' => 'Dark mode']);
    $task->sandbox()->create(['provider' => 'fake', 'external_id' => 'copy-1', 'status' => SandboxStatus::Running]);

    (new SyncTask($task, TaskSyncStatus::Applying))->handle(app(TaskCopies::class), app(AgentQueue::class));

    expect($this->project->messages()->where('role', MessageRole::User)->sole()->content)
        ->toContain('conflicts in: app.css, routes/web.php')
        ->toContain('git commit --no-edit');
})->group('TASK-003');

test("updating from Main merges Main into the copy and hands it to the task's agent", function () {
    Queue::fake();
    $task = Task::factory()->for($this->project)->create();
    $task->sandbox()->create(['provider' => 'fake', 'external_id' => 'copy-1', 'status' => SandboxStatus::Running]);

    (new SyncTask($task, TaskSyncStatus::Updating))->handle(app(TaskCopies::class), app(AgentQueue::class));

    expect(collect(commandsIn($this->provider, 'copy-1'))->first(fn ($command) => $command[0] === '/opt/onedrop/fork'))->toMatchArray([1 => 'merge'])
        ->and($task->fresh()->status)->toBe(ProjectStatus::Working)
        ->and($task->messages()->where('role', MessageRole::User)->sole()->content)->toContain('latest work from Main')
        ->and($task->sandbox()->exists())->toBeTrue();
})->group('TASK-003');

test('a clean merge of plain code changes starts no agent, either way', function () {
    Queue::fake();
    $this->mergedFiles = "src/app.ts\nREADME.md\n";
    $task = Task::factory()->for($this->project)->create(['title' => 'Dark mode', 'stage' => TaskStage::Review]);
    $task->sandbox()->create(['provider' => 'fake', 'external_id' => 'copy-1', 'status' => SandboxStatus::Running]);

    (new SyncTask($task, TaskSyncStatus::Updating))->handle(app(TaskCopies::class), app(AgentQueue::class));

    expect($task->fresh()->status)->toBe(ProjectStatus::Idle)
        ->and($task->messages()->pluck('content')->all())->toBe(['Brought in the latest from Main']);

    (new SyncTask($task->fresh(), TaskSyncStatus::Applying))->handle(app(TaskCopies::class), app(AgentQueue::class));

    expect($this->project->fresh()->status)->toBe(ProjectStatus::Idle)
        ->and($this->project->messages()->where('role', MessageRole::User)->exists())->toBeFalse()
        ->and($task->fresh()->stage)->toBe(TaskStage::Done);
    Queue::assertNotPushed(RunAgentTask::class);
})->group('TASK-003');

test("updating from Main shows the task's changes against Main as it was brought in", function () {
    Queue::fake();
    $task = Task::factory()->for($this->project)->create(['base_commit' => str_repeat('a', 40)]);
    $task->sandbox()->create(['provider' => 'fake', 'external_id' => 'copy-1', 'status' => SandboxStatus::Running]);

    (new SyncTask($task, TaskSyncStatus::Updating))->handle(app(TaskCopies::class), app(AgentQueue::class));

    expect($task->fresh()->base_commit)->toBe(str_repeat('f', 40));
})->group('GIT-030');

test("a task can't be applied while an agent works, or without its own copy", function (Closure $setup, string $message) {
    Queue::fake();
    $task = Task::factory()->for($this->project)->create();
    $task->sandbox()->create(['provider' => 'fake', 'external_id' => 'copy-1', 'status' => SandboxStatus::Running]);
    $setup($this, $task);

    $this->post(route('projects.tasks.apply', [$this->project, $task]))->assertInertiaFlash('toast.message', $message);

    Queue::assertNotPushed(SyncTask::class);
})->with([
    "the task's agent" => [fn ($test, Task $task) => $task->update(['status' => ProjectStatus::Working]), "Wait for the task's agent to finish, or stop it."],
    "Main's agent" => [fn ($test) => $test->project->update(['status' => ProjectStatus::Working]), "Wait for Main's agent to finish, or stop it."],
    'no copy' => [fn ($test, Task $task) => $task->sandbox()->delete(), "This task doesn't have its own copy of the app."],
])->group('TASK-003');

test('with no limit set anywhere, a project runs as many task copies as it has tasks', function () {
    Queue::fake();
    config(['sandbox.max_task_copies' => null]);

    foreach (range(1, 5) as $index) {
        $busy = Task::factory()->for($this->project)->create();
        $busy->sandbox()->create(['provider' => 'fake', 'external_id' => "copy-{$index}", 'status' => SandboxStatus::Running]);
    }

    $this->post(route('projects.tasks.store', $this->project), ['content' => 'Another one'])->assertSessionHasNoErrors();

    expect(Task::count())->toBe(6);
})->group('TASK-003');

test('the lower of the install\'s and the organization\'s task copy limits applies', function (?int $install, ?int $organization, ?int $limit) {
    config(['sandbox.max_task_copies' => $install]);
    $this->project->organization->update(['max_task_copies' => $organization]);

    expect($this->project->fresh()->taskCopyLimit())->toBe($limit);
})->with([
    'neither' => [null, null, null],
    'the install only' => [4, null, 4],
    'the organization only' => [null, 2, 2],
    'the organization lower' => [5, 2, 2],
    'the install lower' => [2, 5, 2],
])->group('TASK-003');

test('a project at its limit can\'t start another task copy', function () {
    Queue::fake();
    config(['sandbox.max_task_copies' => null]);
    $this->project->organization->update(['max_task_copies' => 1]);
    $busy = Task::factory()->for($this->project)->create();
    $busy->sandbox()->create(['provider' => 'fake', 'external_id' => 'copy-1', 'status' => SandboxStatus::Running]);

    $this->post(route('projects.tasks.store', $this->project), ['content' => 'Another one'])
        ->assertSessionHasErrors(['content' => 'This project already runs 1 task copy of the app, as many as it may. Apply or delete a task first.']);

    expect(Task::count())->toBe(1);
})->group('TASK-003');

test('a task applied to a Main that leaves its changes uncommitted lands as uncommitted changes, and the agent is told not to commit', function () {
    Queue::fake();
    $this->project->update(['commit_turns' => false]);
    $this->mergeResult = new ExecResult(3, "app.css\n");
    $task = Task::factory()->for($this->project)->create(['title' => 'Dark mode']);
    $task->sandbox()->create(['provider' => 'fake', 'external_id' => 'copy-1', 'status' => SandboxStatus::Running]);

    (new SyncTask($task, TaskSyncStatus::Applying))->handle(app(TaskCopies::class), app(AgentQueue::class));

    $merge = collect($this->provider->executed)->first(fn (array $run) => $run['id'] === 'main-1' && $run['command'][0] === '/opt/onedrop/fork');
    $bundle = collect($this->provider->executed)->first(fn (array $run) => $run['id'] === 'copy-1' && str_contains(implode(' ', $run['command']), 'fork bundle'));

    expect($merge['env'])->toBe(['ONEDROP_COMMIT_TURNS' => '0'])
        ->and($bundle['env'])->toBe([])
        ->and($this->project->messages()->where('role', MessageRole::User)->sole()->content)
        ->toContain('as uncommitted changes')
        ->toContain('marked with <<<<<<<')
        ->toContain("Don't commit")
        ->not->toContain('git commit --no-edit');
})->group('TASK-003', 'SCM-003');

test("deleting a task or its project removes the task's copy", function () {
    Queue::fake();
    $task = Task::factory()->for($this->project)->create();
    $task->sandbox()->create(['provider' => 'fake', 'external_id' => 'copy-1', 'status' => SandboxStatus::Running]);
    $other = Task::factory()->for($this->project)->create();
    $other->sandbox()->create(['provider' => 'fake', 'external_id' => 'copy-2', 'status' => SandboxStatus::Running]);

    $this->delete(route('projects.tasks.destroy', [$this->project, $task]));

    Queue::assertPushed(DestroySandbox::class, fn (DestroySandbox $job) => $job->externalId === 'copy-1');
    expect(Sandbox::where('external_id', 'copy-1')->exists())->toBeFalse();

    $this->delete(route('projects.destroy', $this->project));

    Queue::assertPushed(DestroySandbox::class, fn (DestroySandbox $job) => $job->externalId === 'copy-2');
    Queue::assertPushed(DestroySandbox::class, fn (DestroySandbox $job) => $job->externalId === 'main-1');
})->group('TASK-003');

test("the fork tool switches a pull request's task copy to its branch at the bundle's HEAD, keeping ignored files", function () {
    $root = sys_get_temp_dir().'/onedrop-fork-'.uniqid();
    $sh = fn (string $command, string $path) => trim(Process::path($path)->env(['GIT_CONFIG_GLOBAL' => '/dev/null'])->run($command)->throw()->output());
    $commit = '-c user.name=Me -c user.email=me@example.com commit -q';
    File::ensureDirectoryExists("{$root}/workspace");
    File::ensureDirectoryExists("{$root}/pr");
    // Main's copy: committed work, an uncommitted change, and an ignored .env.
    $sh("git init -q -b main && printf '.env\\n' > .gitignore && echo main > a.txt && git add . && git {$commit} -m Main && echo SECRET=1 > .env && echo edited > a.txt", "{$root}/workspace");
    // The pull request: its own history.
    $sh("git init -q -b fix && echo pr > a.txt && echo new > b.txt && git add . && git {$commit} -m PR && git bundle create -q ../pull.bundle HEAD fix", "{$root}/pr");
    $head = $sh('git rev-parse HEAD', "{$root}/pr");

    // Stands in for the checkpoint tool: commit everything.
    file_put_contents("{$root}/checkpoint", "#!/bin/sh\ngit add -A && git -c user.name=Me -c user.email=me@example.com commit -q -m Checkpoint\n");
    chmod("{$root}/checkpoint", 0755);

    $output = $sh(implode(' ', [
        'ONEDROP_WORKSPACE='.escapeshellarg("{$root}/workspace"),
        'ONEDROP_CHECKPOINT='.escapeshellarg("{$root}/checkpoint"),
        'bash', base_path('docker/sandbox/fork'), 'checkout', escapeshellarg("{$root}/pull.bundle"), 'fix-login',
    ]), "{$root}/workspace");

    expect($output)->toBe($head)
        ->and($sh('git branch --show-current', "{$root}/workspace"))->toBe('fix-login')
        ->and(file_get_contents("{$root}/workspace/a.txt"))->toBe("pr\n")
        ->and(file_get_contents("{$root}/workspace/.env"))->toBe("SECRET=1\n")
        // Main's uncommitted change was kept on Main's branch, not lost.
        ->and($sh('git show main:a.txt', "{$root}/workspace"))->toBe('edited');

    File::deleteDirectory($root);
})->group('GIT-014');

/**
 * Run the fork tool in $workspace with the real checkpoint tool, as Main or a task's copy.
 *
 * @param  list<string>  $args
 */
function forkTool(string $workspace, array $args, bool $uncommitted): ProcessResult
{
    return Process::path($workspace)->env([
        'GIT_CONFIG_GLOBAL' => '/dev/null',
        'ONEDROP_WORKSPACE' => $workspace,
        'ONEDROP_CHECKPOINT' => base_path('docker/sandbox/checkpoint'),
        ...($uncommitted ? ['ONEDROP_COMMIT_TURNS' => '0'] : []),
    ])->run(['bash', base_path('docker/sandbox/fork'), ...$args]);
}

test('a Main that leaves its changes uncommitted gets a task\'s work as uncommitted changes, and sends its own without committing', function () {
    $root = sys_get_temp_dir().'/onedrop-fork-'.uniqid();
    $sh = fn (string $command, string $path) => trim(Process::path($path)->env(['GIT_CONFIG_GLOBAL' => '/dev/null'])->run($command)->throw()->output());
    $commit = '-c user.name=Me -c user.email=me@example.com commit -q';
    File::ensureDirectoryExists("{$root}/main");
    // Main: a commit, then uncommitted work (an edit, a new file, something staged).
    $sh("git init -q -b main && printf 'one\\ntwo\\nthree\\n' > a.txt && echo keep > gone.txt && git add . && git {$commit} -m Main", "{$root}/main");
    $sh('cp -a main copy', $root);
    $sh("printf 'one\\ntwo\\nthree, edited on Main\\n' > a.txt && echo staged > staged.txt && git add staged.txt", "{$root}/main");
    // The task's copy: its own commits on its branch.
    forkTool("{$root}/copy", ['branch', 'task-1'], uncommitted: false)->throw();
    $sh("printf 'one, edited by the task\\ntwo\\nthree\\n' > a.txt && echo task > task.txt && rm gone.txt && git add -A && git {$commit} -m Task", "{$root}/copy");
    forkTool("{$root}/copy", ['bundle', "{$root}/branch.bundle", 'Task: Edit'], uncommitted: false)->throw();

    $applied = forkTool("{$root}/main", ['merge', "{$root}/branch.bundle", 'Apply task: Edit'], uncommitted: true);

    expect($applied->exitCode())->toBe(0)
        ->and($sh('git log --format=%s', "{$root}/main"))->toBe('Main')
        ->and(file_get_contents("{$root}/main/a.txt"))->toBe("one, edited by the task\ntwo\nthree, edited on Main\n")
        ->and(file_get_contents("{$root}/main/task.txt"))->toBe("task\n")
        ->and(File::exists("{$root}/main/gone.txt"))->toBeFalse()
        ->and($sh('git diff --cached --name-only', "{$root}/main"))->toBe('staged.txt')
        ->and($sh("git log -2 --format='%s|%(trailers:key=Onedrop-Kind,valueonly,separator=)' refs/onedrop/checkpoints", "{$root}/main"))->toBe("Apply task: Edit|apply\nChanges outside the agent|edits");

    // Update from Main: Main's files travel without a commit on its branch.
    forkTool("{$root}/main", ['bundle', "{$root}/main.bundle", 'Checkpoint'], uncommitted: true)->throw();
    $updated = forkTool("{$root}/copy", ['merge', "{$root}/main.bundle", 'Update from Main'], uncommitted: false);

    expect($updated->exitCode())->toBe(0)
        ->and($sh('git log --format=%s', "{$root}/main"))->toBe('Main')
        ->and(file_get_contents("{$root}/copy/a.txt"))->toBe("one, edited by the task\ntwo\nthree, edited on Main\n")
        ->and(file_get_contents("{$root}/copy/staged.txt"))->toBe("staged\n");

    File::deleteDirectory($root);
})->group('TASK-003', 'SCM-003');

test('conflicts applied to an uncommitted Main are left as conflict markers, with nothing committed', function () {
    $root = sys_get_temp_dir().'/onedrop-fork-'.uniqid();
    $sh = fn (string $command, string $path) => trim(Process::path($path)->env(['GIT_CONFIG_GLOBAL' => '/dev/null'])->run($command)->throw()->output());
    $commit = '-c user.name=Me -c user.email=me@example.com commit -q';
    File::ensureDirectoryExists("{$root}/main");
    $sh("git init -q -b main && echo start > a.txt && git add . && git {$commit} -m Main", "{$root}/main");
    $sh('cp -a main copy', $root);
    $sh('echo main > a.txt', "{$root}/main");
    forkTool("{$root}/copy", ['branch', 'task-1'], uncommitted: false)->throw();
    $sh("echo task > a.txt && git {$commit} -am Task", "{$root}/copy");
    forkTool("{$root}/copy", ['bundle', "{$root}/branch.bundle", 'Task: Edit'], uncommitted: false)->throw();

    $applied = forkTool("{$root}/main", ['merge', "{$root}/branch.bundle", 'Apply task: Edit'], uncommitted: true);

    expect($applied->exitCode())->toBe(3)
        ->and(trim($applied->output()))->toBe('a.txt')
        ->and(file_get_contents("{$root}/main/a.txt"))->toContain('<<<<<<<')->toContain('main')->toContain('task')
        ->and(File::exists("{$root}/main/.git/MERGE_HEAD"))->toBeFalse()
        ->and($sh('git log --format=%s', "{$root}/main"))->toBe('Main');

    File::deleteDirectory($root);
})->group('TASK-003', 'SCM-003');
