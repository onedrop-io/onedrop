<?php

use App\Enums\ProjectStatus;
use App\Enums\SandboxStatus;
use App\Enums\TaskStage;
use App\Enums\TaskStart;
use App\Enums\TaskSyncStatus;
use App\Jobs\ForkTaskSandbox;
use App\Jobs\RunAgentTask;
use App\Models\AgentConnection;
use App\Models\Project;
use App\Models\Sandbox;
use App\Models\Task;
use App\Models\User;
use App\Sandbox\Agents\AgentQueue;
use App\Sandbox\Agents\AgentRunner;
use App\Sandbox\Agents\FakeAgentRunner;
use App\Sandbox\ExecResult;
use App\Sandbox\GitException;
use App\Sandbox\GitRemote;
use App\Sandbox\Providers\FakeSandboxProvider;
use App\Sandbox\SandboxProvider;
use App\Sandbox\TaskCopies;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    config(['sandbox.task_copies' => true]);

    $this->sha = str_repeat('a', 40);
    $this->provider = new FakeSandboxProvider;
    $this->provider->execUsing = fn (array $command) => match (true) {
        $command[0] === 'bash' && ($command[3] ?? null) === 'check' => new ExecResult(0, "done\n"),
        $command[0] === '/opt/onedrop/fork' && $command[1] === 'branch' => new ExecResult(0, "{$this->sha}\n"),
        default => new ExecResult(0, ''),
    };
    app()->instance(SandboxProvider::class, $this->provider);
    app()->instance(AgentRunner::class, new FakeAgentRunner);

    $this->user = User::factory()->has(AgentConnection::factory())->create();
    $this->project = Project::factory()->for($this->user)->create(['git_remote_url' => 'https://github.com/acme/app.git', 'github_installation_id' => 77]);
    $this->main = Sandbox::factory()->for($this->project)->create(['external_id' => 'main-1', 'status' => SandboxStatus::Running]);
    $this->actingAs($this->user);

    $this->remote = Mockery::mock(GitRemote::class);
    $this->remote->shouldReceive('heads')->andReturn(['default' => '2.x', 'branches' => ['onedrop-dev', '2.x', 'feature']])->byDefault();
    $this->remote->shouldReceive('fetchesInSandbox')->andReturn(true)->byDefault();
    app()->instance(GitRemote::class, $this->remote);
});

/**
 * A task about to make its copy of the app, as AgentQueue leaves it.
 *
 * @param  array<string, mixed>  $attributes
 */
function startingTask(Project $project, array $attributes): Task
{
    $task = Task::factory()->for($project)->create(['status' => ProjectStatus::Working, 'sync_status' => TaskSyncStatus::Forking, ...$attributes]);
    $task->sandbox()->create(['provider' => 'fake', 'status' => SandboxStatus::Creating]);

    return $task;
}

test('a new task starts from the remote\'s default branch unless the user picks a branch, Main or another task', function () {
    Queue::fake();

    $this->post(route('projects.tasks.store', $this->project), ['title' => 'Default'])->assertRedirect();
    $this->post(route('projects.tasks.store', $this->project), ['title' => 'Branch', 'start_from' => 'branch', 'start_branch' => 'onedrop-dev']);
    $this->post(route('projects.tasks.store', $this->project), ['title' => 'Main', 'start_from' => 'main', 'start_branch' => 'ignored']);
    $other = Task::factory()->for($this->project)->create();
    $this->post(route('projects.tasks.store', $this->project), ['title' => 'Copy', 'start_from' => 'task', 'start_task_id' => $other->id]);

    expect($this->project->tasks()->whereIn('title', ['Default', 'Branch', 'Main', 'Copy'])->orderBy('id')->get()->map->only('start_from', 'start_branch', 'start_task_id')->all())->toBe([
        ['start_from' => TaskStart::Branch, 'start_branch' => null, 'start_task_id' => null],
        ['start_from' => TaskStart::Branch, 'start_branch' => 'onedrop-dev', 'start_task_id' => null],
        ['start_from' => TaskStart::Main, 'start_branch' => null, 'start_task_id' => null],
        ['start_from' => TaskStart::Task, 'start_branch' => null, 'start_task_id' => $other->id],
    ]);

    // Another project's task, a bad branch name, and a branch without a remote are refused.
    $stranger = Task::factory()->create();
    $this->post(route('projects.tasks.store', $this->project), ['title' => 'X', 'start_from' => 'task', 'start_task_id' => $stranger->id])->assertSessionHasErrors('start_task_id');
    $this->post(route('projects.tasks.store', $this->project), ['title' => 'X', 'start_from' => 'branch', 'start_branch' => 'bad name'])->assertSessionHasErrors('start_branch');

    $this->project->update(['git_remote_url' => null]);
    $this->post(route('projects.tasks.store', $this->project), ['title' => 'X', 'start_from' => 'branch'])->assertSessionHasErrors('start_from');
    $this->post(route('projects.tasks.store', $this->project), ['title' => 'No remote'])->assertRedirect();
    expect($this->project->tasks()->where('title', 'No remote')->value('start_from'))->toBe(TaskStart::Main);
})->group('TASK-005');

test('the start points list the remote\'s branches, default first, with the open task working on each, and the tasks with a copy', function () {
    $busy = Task::factory()->for($this->project)->create(['title' => 'Dark mode', 'branch' => 'onedrop-dev']);
    $busy->sandbox()->create(['provider' => 'fake', 'external_id' => 'copy-1', 'status' => SandboxStatus::Running]);
    Task::factory()->for($this->project)->create(['title' => 'Old', 'branch' => 'feature', 'stage' => TaskStage::Done]);

    $this->getJson(route('projects.tasks.start-points', $this->project))
        ->assertOk()
        ->assertJson([
            'copies' => true,
            'remote' => true,
            'default_branch' => '2.x',
            'branches' => [
                ['name' => '2.x', 'task' => null],
                ['name' => 'feature', 'task' => null],
                ['name' => 'onedrop-dev', 'task' => ['id' => $busy->id, 'title' => 'Dark mode']],
            ],
            'tasks' => [['id' => $busy->id, 'title' => 'Dark mode']],
            'error' => null,
        ]);

    $this->remote->shouldReceive('heads')->andThrow(new GitException("GitHub didn't accept the token."));
    $this->getJson(route('projects.tasks.start-points', $this->project))->assertOk()->assertJsonPath('error', "GitHub didn't accept the token.");
})->group('TASK-005');

test('a task started from a branch is a copy of Main with the branch checked out: on that branch, or its own off the default branch or a busy one', function (?string $picked, ?string $busy, string $expected) {
    Queue::fake([RunAgentTask::class]);
    $mainCommit = str_repeat('b', 40);
    $this->provider->execUsing = fn (array $command) => match (true) {
        $command[0] === 'bash' && ($command[3] ?? null) === 'check' => new ExecResult(0, "done\n"),
        // Main's commit, then the files Main had changed but not committed.
        $command[0] === 'bash' && str_contains($command[2] ?? '', 'git clean -fdq') => new ExecResult(0, "{$mainCommit}\nui/pnpm-lock.yaml\n"),
        default => new ExecResult(0, ''),
    };

    if ($busy !== null) {
        Task::factory()->for($this->project)->create(['branch' => $busy]);
    }

    $task = startingTask($this->project, ['title' => 'Dark mode', 'start_from' => TaskStart::Branch, 'start_branch' => $picked]);
    $from = $picked ?? '2.x';
    $branch = $expected === 'own' ? "onedrop/task-{$task->id}-dark-mode" : $expected;
    $this->remote->shouldReceive('checkOutBranchInSandbox')->once()
        ->withArgs(fn (Project $project, Sandbox $sandbox, string $source, string $work) => $sandbox->task_id === $task->id && [$source, $work] === [$from, $branch])
        ->andReturn($this->sha);

    (new ForkTaskSandbox($task))->handle(app(TaskCopies::class), app(AgentQueue::class));

    $copy = $task->sandbox()->first();
    $inCopy = collect($this->provider->executed)->where('id', $copy->external_id)->values();
    $discard = $inCopy->search(fn (array $exec) => str_contains($exec['command'][2] ?? '', 'git clean -fdq'));
    $stale = $inCopy->search(fn (array $exec) => ($exec['command'][3] ?? null) === 'dependencies');
    $restart = $inCopy->search(fn (array $exec) => $exec['command'] === ['/opt/onedrop/restart']);

    expect($task->fresh()->only('branch', 'start_branch', 'base_commit'))->toBe(['branch' => $branch, 'start_branch' => $from, 'base_commit' => $this->sha])
        ->and($copy->status)->toBe(SandboxStatus::Running)
        // Main is copied: its dependencies, data and images come along.
        ->and(collect($this->provider->executed)->where('id', 'main-1')->pluck('command')->contains(fn (array $command) => ($command[1] ?? null) === 'snapshot'))->toBeTrue()
        // Main's work goes before the checkout; stale dependencies after it, as root, against Main's commit; then the app starts.
        ->and($discard)->toBeInt()
        ->and($stale)->toBeGreaterThan($discard)
        ->and($restart)->toBeGreaterThan($stale)
        ->and($inCopy[$stale]['root'])->toBeTrue()
        ->and($inCopy[$stale]['command'][4])->toBe($mainCommit)
        ->and($inCopy[$stale]['env']['ONEDROP_CHANGED'])->toBe("ui/pnpm-lock.yaml\n")
        ->and($task->messages()->pluck('content')->all())->toContain(
            'Copying the app and checking out '.($picked ?? "the repository's default branch").' for this task',
            $branch === $from ? "Working on {$branch}" : "Working on {$branch}, a new branch off {$from}",
        );
})->with([
    'the default branch' => [null, null, 'own'],
    'a free branch' => ['onedrop-dev', null, 'onedrop-dev'],
    'a branch another task works on' => ['onedrop-dev', 'onedrop-dev', 'own'],
])->group('TASK-005');

test('a task started from a branch is a fresh clone when Main isn\'t running to copy', function () {
    Queue::fake([RunAgentTask::class]);
    $this->main->update(['status' => SandboxStatus::Failed]);
    $task = startingTask($this->project, ['title' => 'Dark mode', 'start_from' => TaskStart::Branch, 'start_branch' => 'onedrop-dev']);
    $this->remote->shouldReceive('checkOutBranchInSandbox')->once()->andReturn($this->sha);

    (new ForkTaskSandbox($task))->handle(app(TaskCopies::class), app(AgentQueue::class));

    expect($task->fresh()->only('branch', 'base_commit'))->toBe(['branch' => 'onedrop-dev', 'base_commit' => $this->sha])
        ->and($task->sandbox()->first()->status)->toBe(SandboxStatus::Running)
        ->and(collect($this->provider->executed)->where('id', 'main-1'))->toBeEmpty();
})->group('TASK-005');

test('a token remote\'s branch is fetched on the platform, and a branch gone from the remote says so', function () {
    Queue::fake([RunAgentTask::class]);
    $this->remote->shouldReceive('fetchesInSandbox')->andReturn(false);
    $this->provider->execUsing = fn (array $command) => match (true) {
        $command[0] === 'bash' && ($command[3] ?? null) === 'check' => new ExecResult(0, "done\n"),
        $command[0] === '/opt/onedrop/fork' && $command[1] === 'checkout' => new ExecResult(0, "{$this->sha}\n"),
        default => new ExecResult(0, ''),
    };
    $task = startingTask($this->project, ['title' => 'Dark mode', 'start_from' => TaskStart::Branch]);
    $this->remote->shouldReceive('fetchBranch')->once()->withArgs(fn (Project $project, string $branch, string $directory) => $branch === '2.x')
        ->andReturnUsing(function (Project $project, string $branch, string $directory) {
            File::ensureDirectoryExists($directory);
            File::put("{$directory}/pull.bundle", 'bundle');

            return $this->sha;
        });

    (new ForkTaskSandbox($task))->handle(app(TaskCopies::class), app(AgentQueue::class));

    $checkout = collect($this->provider->executed)->where('id', $task->sandbox()->first()->external_id)->pluck('command')
        ->first(fn (array $command) => $command[0] === '/opt/onedrop/fork' && $command[1] === 'checkout');
    expect($task->fresh()->only('branch', 'base_commit'))->toBe(['branch' => "onedrop/task-{$task->id}-dark-mode", 'base_commit' => $this->sha])
        ->and($checkout[2])->toEndWith('/pull.bundle')
        ->and($checkout[3])->toBe("onedrop/task-{$task->id}-dark-mode");

    $gone = startingTask($this->project, ['start_from' => TaskStart::Branch, 'start_branch' => 'deleted']);
    $job = (new ForkTaskSandbox($gone))->withFakeQueueInteractions();
    $job->handle(app(TaskCopies::class), app(AgentQueue::class));

    $job->assertFailed();
    expect($gone->sandbox()->first()->status)->toBe(SandboxStatus::Failed)
        ->and($gone->messages()->pluck('content')->last())->toBe("I couldn't make this task's copy of the app: The repository has no branch called deleted any more.");
})->group('TASK-005');

test('a task can copy another task\'s copy instead of Main, and Main again once its work was applied', function () {
    Queue::fake([RunAgentTask::class]);
    $source = Task::factory()->for($this->project)->create(['title' => 'Dark mode']);
    $source->sandbox()->create(['provider' => 'fake', 'external_id' => 'copy-1', 'status' => SandboxStatus::Running]);
    $task = startingTask($this->project, ['start_from' => TaskStart::Task, 'start_task_id' => $source->id]);

    (new ForkTaskSandbox($task))->handle(app(TaskCopies::class), app(AgentQueue::class));

    $snapshotted = fn (string $id) => collect($this->provider->executed)->where('id', $id)->pluck('command')->contains(fn (array $command) => ($command[1] ?? null) === 'snapshot');
    expect($snapshotted('copy-1'))->toBeTrue()
        ->and($snapshotted('main-1'))->toBeFalse()
        ->and($task->fresh()->branch)->toBe("task-{$task->id}")
        ->and($task->messages()->pluck('content')->first())->toBe('Making a copy of "Dark mode" for this task');

    // Its work was applied to Main: its next copy is Main's, which has it.
    expect(Task::factory()->make(['start_from' => TaskStart::Branch, 'applied_at' => now()])->startsFrom())->toBe(TaskStart::Main)
        ->and(Task::factory()->make(['start_from' => null])->startsFrom())->toBe(TaskStart::Main);

    // A source task without a running copy can't be copied.
    $source->sandbox()->update(['status' => SandboxStatus::Failed]);
    $again = startingTask($this->project, ['start_from' => TaskStart::Task, 'start_task_id' => $source->id]);
    $job = (new ForkTaskSandbox($again))->withFakeQueueInteractions();
    $job->handle(app(TaskCopies::class), app(AgentQueue::class));

    $job->assertFailed();
    expect($again->messages()->pluck('content')->last())->toBe("I couldn't make this task's copy of the app: \"Dark mode\" doesn't have a running copy of the app to start from.");
})->group('TASK-005');

test('the remote\'s branches and default branch come from one ls-remote', function () {
    app()->forgetInstance(GitRemote::class);
    Process::fake(['*ls-remote*' => Process::result("ref: refs/heads/2.x\tHEAD\n{$this->sha}\tHEAD\n{$this->sha}\trefs/heads/2.x\n{$this->sha}\trefs/heads/onedrop-dev\n")]);
    $this->project->update(['github_installation_id' => null, 'git_remote_token' => 't']);

    expect(app(GitRemote::class)->heads($this->project))->toBe(['default' => '2.x', 'branches' => ['2.x', 'onedrop-dev']]);
})->group('TASK-005');

test('a new task can check out where it starts with no message: its copy is made and its app started, without the agent', function () {
    Queue::fake();

    $this->post(route('projects.tasks.store', $this->project), ['check_out' => '1', 'title' => 'onedrop-dev', 'start_from' => 'branch', 'start_branch' => 'onedrop-dev'])
        ->assertRedirect(route('projects.tasks.show', [$this->project, $task = Task::query()->latest('id')->first()]));

    expect($task->only('title', 'stage', 'status', 'sync_status', 'start_from', 'start_branch'))->toBe([
        'title' => 'onedrop-dev',
        'stage' => TaskStage::InProgress,
        'status' => ProjectStatus::Working,
        'sync_status' => TaskSyncStatus::Forking,
        'start_from' => TaskStart::Branch,
        'start_branch' => 'onedrop-dev',
    ])
        ->and($task->sandbox()->first()->status)->toBe(SandboxStatus::Creating)
        ->and($task->messages()->count())->toBe(0);
    Queue::assertPushed(ForkTaskSandbox::class, fn (ForkTaskSandbox $job) => $job->task->is($task) && $job->checkOutOnly);
    Queue::assertNotPushed(RunAgentTask::class);

    // Without a title, it's named after where it starts.
    $other = Task::factory()->for($this->project)->create(['title' => 'Dark mode']);
    $this->post(route('projects.tasks.store', $this->project), ['check_out' => '1', 'start_from' => 'main']);
    $this->post(route('projects.tasks.store', $this->project), ['check_out' => '1', 'start_from' => 'task', 'start_task_id' => $other->id]);
    $this->post(route('projects.tasks.store', $this->project), ['check_out' => '1']);

    expect($this->project->tasks()->reorder()->latest('id')->take(3)->pluck('title')->all())->toBe(['Default branch', 'Copy of Dark mode', 'Copy of Main']);
})->group('TASK-006');

test('checking out a task runs no agent once its copy is made, and the agent waits for a message', function () {
    Queue::fake([RunAgentTask::class]);
    $task = startingTask($this->project, ['title' => 'onedrop-dev', 'start_from' => TaskStart::Branch, 'start_branch' => 'onedrop-dev']);
    $this->remote->shouldReceive('checkOutBranchInSandbox')->once()->andReturn($this->sha);

    (new ForkTaskSandbox($task, checkOutOnly: true))->handle(app(TaskCopies::class), app(AgentQueue::class));

    expect($task->fresh()->only('status', 'sync_status', 'branch'))->toBe(['status' => ProjectStatus::Idle, 'sync_status' => null, 'branch' => 'onedrop-dev'])
        ->and($task->sandbox()->first()->status)->toBe(SandboxStatus::Running)
        // Its app's dev server (.onedrop/dev) is started.
        ->and(collect($this->provider->executed)->pluck('command')->contains(['/opt/onedrop/restart']))->toBeTrue();
    Queue::assertNotPushed(RunAgentTask::class);
})->group('TASK-006');

test('checking out is refused over the copy limit, and where tasks work in Main', function () {
    Queue::fake();
    config(['sandbox.max_task_copies' => 1]);
    Task::factory()->for($this->project)->create()->sandbox()->create(['provider' => 'fake', 'status' => SandboxStatus::Running]);

    $this->post(route('projects.tasks.store', $this->project), ['check_out' => '1'])->assertSessionHasErrors('content');

    config(['sandbox.max_task_copies' => null, 'sandbox.task_copies' => false]);
    $this->post(route('projects.tasks.store', $this->project), ['check_out' => '1'])->assertSessionHasErrors('check_out');

    expect($this->project->tasks()->count())->toBe(1);
    Queue::assertNothingPushed();
})->group('TASK-006');

test("the new task page shows no sandbox until the task's copy is made, never Main's", function () {
    $this->get(route('projects.tasks.create', $this->project))
        ->assertInertia(fn ($page) => $page->where('newTask', true)->where('newTaskCopy', true)->where('sandbox', null));

    config(['sandbox.task_copies' => false]);

    $this->get(route('projects.tasks.create', $this->project))
        ->assertInertia(fn ($page) => $page->where('newTaskCopy', false)->where('sandbox.status', 'running'));
})->group('TASK-006');

test("over a copy of Main, Main's own work goes and only the dependencies a changed lockfile no longer matches are removed", function () {
    $root = sys_get_temp_dir().'/onedrop-task-start-'.bin2hex(random_bytes(4));
    mkdir($root, 0777, true);
    register_shutdown_function(fn () => exec('rm -rf '.escapeshellarg($root)));
    $git = fn (string $commands) => exec('cd '.escapeshellarg($root).' && export GIT_AUTHOR_NAME=t GIT_AUTHOR_EMAIL=t@t GIT_COMMITTER_NAME=t GIT_COMMITTER_EMAIL=t@t GIT_CONFIG_GLOBAL=/dev/null && '.$commands.' 2>&1', $output, $status) === false || $status !== 0
        ? throw new RuntimeException(implode("\n", $output))
        : null;
    $script = fn (string $name, array $arguments = [], array $env = []) => shell_exec(collect(['ONEDROP_WORKSPACE' => $root, ...$env])->map(fn ($value, $key) => $key.'='.escapeshellarg($value))->join(' ')
        .' bash -c '.escapeshellarg((new ReflectionClassConstant(TaskCopies::class, $name))->getValue()).' '.$name.' '.implode(' ', array_map('escapeshellarg', $arguments)));

    // Main: a workspace's lockfile, Composer's, and what git ignores (installed dependencies, a database).
    $git('git init -q -b main . && mkdir -p ui/pkg && printf "node_modules/\nvendor/\ndata/\n" > .gitignore'
        .' && echo v1 > ui/pnpm-lock.yaml && echo {} > ui/package.json && echo v1 > composer.lock && echo one > app.txt'
        .' && git add -A && git commit -qm main'
        .' && git checkout -qb feature && echo v2 > ui/pnpm-lock.yaml && echo two > app.txt && git commit -qam feature && git checkout -q main'
        .' && mkdir -p ui/node_modules/a ui/pkg/node_modules/b vendor/c data && echo rows > data/db'
        .' && echo mine > app.txt && echo new > new.txt');
    $mainCommit = trim(shell_exec('git -C '.escapeshellarg($root).' rev-parse HEAD'));

    $lines = explode("\n", trim($script('DISCARD_MAIN_WORK')));

    expect($lines)->toBe([$mainCommit, 'app.txt', 'new.txt'])
        ->and(file_get_contents("{$root}/app.txt"))->toBe("one\n")
        ->and(file_exists("{$root}/new.txt"))->toBeFalse()
        ->and(file_get_contents("{$root}/data/db"))->toBe("rows\n");

    $git('git checkout -q -f -B feature feature');
    $removed = trim($script('STALE_DEPENDENCIES', [$mainCommit], ['ONEDROP_CHANGED' => implode("\n", array_slice($lines, 1))]));

    expect(explode("\n", $removed))->toBe(['ui/node_modules', 'ui/pkg/node_modules'])
        ->and(is_dir("{$root}/ui/node_modules"))->toBeFalse()
        ->and(is_dir("{$root}/vendor/c"))->toBeTrue()
        ->and(file_get_contents("{$root}/data/db"))->toBe("rows\n")
        ->and(file_get_contents("{$root}/app.txt"))->toBe("two\n");
})->group('TASK-005');
