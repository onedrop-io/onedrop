<?php

use App\Enums\MessageRole;
use App\Enums\ProjectStatus;
use App\Enums\SandboxStatus;
use App\Jobs\CreateSandbox;
use App\Jobs\FlushMainCheckout;
use App\Jobs\FlushWorktree;
use App\Jobs\ForkTaskSandbox;
use App\Jobs\RunAgentTask;
use App\Jobs\UpdateProjectIcon;
use App\Models\AgentConnection;
use App\Models\Project;
use App\Models\ProjectSnapshot;
use App\Models\Sandbox;
use App\Models\Task;
use App\Models\User;
use App\Sandbox\Agents\AgentQueue;
use App\Sandbox\Agents\AgentRunner;
use App\Sandbox\ComputerTransfers;
use App\Sandbox\Drive\DriveSync;
use App\Sandbox\ExecResult;
use App\Sandbox\ProjectSnapshots;
use App\Sandbox\Providers\DeviceSandboxProvider;
use App\Sandbox\Providers\FakeSandboxProvider;
use App\Sandbox\SandboxException;
use App\Sandbox\SandboxProvider;
use App\Sandbox\SandboxTools;
use App\Sandbox\SandboxUpdater;
use App\Sandbox\TaskCopies;
use App\Sandbox\Worktrees;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;

/**
 * The computer's runner as the relay hands it calls (docs/plans/worktrees.md, "Transfers that stay on the computer"):
 * each transfer's addresses are on the computer, and what it received is $this->received.
 */
function fakeRunner(array &$calls, array $received = []): void
{
    $next = 0;

    Http::fake(['relay.example.com/*' => function (HttpRequest $request) use (&$calls, &$next, $received) {
        $operation = str($request->url())->after('/rpc/')->toString();
        $calls[] = [$operation, $request->data()];

        return match ($operation) {
            'transfers/open' => Http::response([
                'id' => $id = 't'.(++$next),
                'put' => array_map(fn (int $part) => "http://host.docker.internal:7301/t/{$id}/{$part}?put", range(0, $request['parts'] - 1)),
                'get' => array_map(fn (int $part) => "http://host.docker.internal:7301/t/{$id}/{$part}?get", range(0, $request['parts'] - 1)),
            ]),
            'transfers/urls' => Http::response(['put' => ["http://host.docker.internal:7301/t/{$request['id']}/0?put"], 'get' => ["http://host.docker.internal:7301/t/{$request['id']}/0?get"]]),
            'transfers/status' => Http::response(['received' => $received]),
            'transfers/close' => Http::response(['ok' => true]),
            default => Http::response(['ok' => true]),
        };
    }]);
}

beforeEach(function () {
    config([
        'sandbox.task_copies' => true,
        'sandbox.gateway_domain' => 'onedrop.example.com',
        'sandbox.gateway_secret' => 'secret',
        'sandbox.providers.device.relay_url' => 'https://relay.example.com',
        // Snapshots and copies would otherwise go to an S3-compatible disk through signed links.
        'filesystems.disks.local.driver' => 's3',
        'sandbox.snapshot_disk' => 'local',
    ]);
    Storage::fake('local', ['serve' => true]);
    Storage::disk('local')->buildTemporaryUploadUrlsUsing(fn (string $path) => ['url' => "https://bucket.test/{$path}?upload", 'headers' => []]);
    Http::preventStrayRequests();
    Sleep::fake();
    $this->provider = new FakeSandboxProvider;
    app()->instance(SandboxProvider::class, $this->provider);

    $this->owner = User::factory()->has(AgentConnection::factory())->create();
    $this->computer = $this->owner->createToken('Ada’s MacBook', ['desktop']);
    $this->device = $this->computer->accessToken->id;
    $this->project = Project::factory()->for($this->owner)->create([
        'name' => 'Platform',
        'device_id' => $this->device,
        'linked_device_id' => $this->device,
        'local_only' => true,
    ]);
    $this->main = Sandbox::factory()->for($this->project)->create(['provider' => 'device', 'external_id' => "{$this->device}:onedrop-main", 'status' => SandboxStatus::Running]);
});

describe('copies and snapshots on the computer', function () {
    test('a task\'s copy is made through the computer\'s runner, never through OneDrop\'s storage', function () {
        $calls = [];
        fakeRunner($calls, received: [0, 1, 2 * TaskCopies::MAX_PARTS]);
        $task = Task::factory()->for($this->project)->create();
        $task->sandbox()->create(['provider' => 'device', 'status' => SandboxStatus::Creating]);
        $this->provider->execUsing = fn (array $command) => match (true) {
            $command[0] === 'bash' && ($command[3] ?? null) === 'check' => new ExecResult(0, "done\n"),
            $command[0] === '/opt/onedrop/fork' && $command[1] === 'branch' => new ExecResult(0, "abc123\n"),
            default => new ExecResult(0, ''),
        };

        (new ForkTaskSandbox($task))->handle(app(TaskCopies::class), app(AgentQueue::class));

        $send = collect($this->provider->executed)->first(fn (array $exec) => ($exec['command'][1] ?? null) === 'send');
        $get = collect($this->provider->executed)->first(fn (array $exec) => ($exec['command'][1] ?? null) === 'get');

        expect($task->sandbox()->first()->status)->toBe(SandboxStatus::Running)
            ->and(collect($calls)->pluck(0)->all())->toBe(['transfers/open', 'transfers/status', 'transfers/close'])
            ->and($calls[0][1])->toBe(['parts' => 3 * TaskCopies::MAX_PARTS, 'keep' => false])
            ->and($send['env']['ONEDROP_FORK_URL_0_0'])->toBe('http://host.docker.internal:7301/t/t1/0?put')
            ->and($send['env']['ONEDROP_FORK_URL_2_0'])->toBe('http://host.docker.internal:7301/t/t1/'.(2 * TaskCopies::MAX_PARTS).'?put')
            ->and($send['env']['ONEDROP_FORK_HEADERS_0'])->toBe('')
            // Only the parts that arrived, in order.
            ->and($get['env'])->toBe([
                'ONEDROP_FORK_URL_0_0' => 'http://host.docker.internal:7301/t/t1/0?get',
                'ONEDROP_FORK_URL_0_1' => 'http://host.docker.internal:7301/t/t1/1?get',
                'ONEDROP_FORK_URL_2_0' => 'http://host.docker.internal:7301/t/t1/'.(2 * TaskCopies::MAX_PARTS).'?get',
            ])
            ->and(Storage::disk('local')->allFiles())->toBe([])
            ->and($this->provider->copied)->toBe([]);
    })->group('WT-006', 'WT-007');

    test('the images Main built go to the copy through the computer too', function () {
        $calls = [];
        fakeRunner($calls, received: [0]);
        $task = Task::factory()->for($this->project)->create();
        $task->sandbox()->create(['provider' => 'device', 'status' => SandboxStatus::Creating]);
        $this->provider->execUsing = fn (array $command) => match (true) {
            $command[0] === 'bash' && ($command[3] ?? null) === 'check' => new ExecResult(0, "done\n"),
            $command[0] === '/opt/onedrop/fork' && $command[1] === 'images' => new ExecResult(0, "sha256:abc platform-app:latest\n"),
            default => new ExecResult(0, ''),
        };

        (new ForkTaskSandbox($task))->handle(app(TaskCopies::class), app(AgentQueue::class));

        $save = collect($this->provider->executed)->first(fn (array $exec) => ($exec['command'][1] ?? null) === 'save-image');
        $load = collect($this->provider->executed)->first(fn (array $exec) => ($exec['command'][1] ?? null) === 'load-image');

        expect($save['env']['ONEDROP_IMAGE_URL'])->toBe('http://host.docker.internal:7301/t/t2/0?put')
            ->and($load['env']['ONEDROP_IMAGE_URL'])->toBe('http://host.docker.internal:7301/t/t2/0?get')
            ->and(collect($calls)->where(0, 'transfers/close')->pluck('1.id')->all())->toBe(['t2', 't1'])
            ->and(Storage::disk('local')->allFiles())->toBe([]);
    })->group('WT-006', 'WT-007');

    test('a project kept on its computer refuses a copy its Main isn\'t on that computer to make', function () {
        $this->main->update(['provider' => 'runtime', 'external_id' => 'cloud-1']);
        $task = Task::factory()->for($this->project)->create();
        $task->sandbox()->create(['provider' => 'device', 'status' => SandboxStatus::Creating]);

        expect(fn () => app(TaskCopies::class)->fork($task))->toThrow(SandboxException::class, 'kept on its computer only');
        expect(Storage::disk('local')->allFiles())->toBe([]);
    })->group('WT-007');

    test('its snapshots are kept on the computer, restored only there, and closed when dropped', function () {
        $calls = [];
        fakeRunner($calls);
        $work = [];
        $tool = SandboxTools::PATH.'/snapshot';
        $this->provider->execUsing = function (array $command) use ($tool, &$work) {
            return match (true) {
                $command === [$tool, 'fingerprint'] => new ExecResult(0, "workspace w1\ndeps d1\nhome h1\nstorage s1"),
                ($command[0] ?? null) === $tool && $command[1] === 'compression' => new ExecResult(0, "zst\n"),
                ($command[0] ?? null) === $tool && in_array($command[1], ['take', 'unpack'], true) => (function () use ($command, &$work) {
                    $work[$command[2]] = "done\n".collect(array_slice($command, 3))->map(fn ($layer) => "{$layer} zst 100")->implode("\n")."\n::error::\n";

                    return new ExecResult(0, '');
                })(),
                ($command[0] ?? null) === $tool && $command[1] === 'status' => new ExecResult(0, $work[$command[2]] ?? "none\n::error::\n"),
                default => new ExecResult(0, ''),
            };
        };
        $snapshots = app(ProjectSnapshots::class);

        $snapshot = $snapshots->take($this->project, 'update');
        $take = collect($this->provider->executed)->first(fn (array $exec) => ($exec['command'][1] ?? null) === 'take');

        expect($snapshot->status)->toBe(ProjectSnapshot::READY)
            ->and($snapshot->layers['workspace']['path'])->toBe("computer:{$this->device}:t1")
            ->and($take['env']['ONEDROP_SNAPSHOT_URL_WORKSPACE'])->toBe('http://host.docker.internal:7301/t/t1/0?put')
            ->and(collect($calls)->where(0, 'transfers/open')->pluck(1)->unique()->all())->toBe([['parts' => 1, 'keep' => true]])
            ->and(Storage::disk('local')->allFiles())->toBe([]);

        // Back into a sandbox on the same computer, from the computer's own addresses.
        $snapshots->restore($this->project, $this->main, $snapshot);
        $unpack = collect($this->provider->executed)->first(fn (array $exec) => ($exec['command'][1] ?? null) === 'unpack');
        expect($unpack['env']['ONEDROP_SNAPSHOT_URL_WORKSPACE'])->toBe('http://host.docker.internal:7301/t/t1/0?get');

        // Never into one anywhere else.
        $elsewhere = Sandbox::factory()->for($this->project)->create(['provider' => 'device', 'external_id' => '999:onedrop-other', 'status' => SandboxStatus::Running]);
        expect(fn () => $snapshots->startRestore($elsewhere, $snapshot))->toThrow(SandboxException::class, 'can only be restored there');

        $snapshots->forget($snapshot);
        expect(collect($calls)->where(0, 'transfers/close')->pluck('1.id')->sort()->values()->all())->toBe(['t1', 't2', 't3', 't4']);
    })->group('WT-007');

    test('files are never copied out of a project kept on its computer', function () {
        expect(fn () => DeviceSandboxProvider::fromConfig()->copyOut($this->main->external_id, '/workspace', sys_get_temp_dir()))
            ->toThrow(SandboxException::class, 'kept on its computer only');
        Http::assertNothingSent();
    })->group('WT-007');

    test('ComputerTransfers reads a kept layer\'s path and nothing else', function () {
        expect(ComputerTransfers::parsePath('computer:7:t1'))->toBe(['device' => 7, 'id' => 't1'])
            ->and(ComputerTransfers::parsePath('project-snapshots/1/layers/workspace-w1.tar.zst'))->toBeNull()
            ->and(ComputerTransfers::parsePath('computer:x:t1'))->toBeNull();
    })->group('WT-007');
});

describe('what a project kept on its computer refuses', function () {
    test('panels that read its app refuse, and what only shows OneDrop\'s own records answers', function () {
        $this->actingAs($this->owner);

        foreach (['projects.files.index', 'projects.database.tables', 'projects.logs.index', 'projects.git.index', 'projects.tests.index', 'projects.storage.index', 'projects.services.index'] as $route) {
            $this->getJson(route($route, $this->project))->assertStatus(409)->assertJsonPath('message', fn (string $message) => str_contains($message, 'kept on its computer only'));
        }

        $this->postJson(route('projects.hosting.move-to-postgres', $this->project))->assertUnprocessable()->assertJsonValidationErrors('linked');
        $this->patchJson(route('projects.hosting.update', $this->project), [])->assertUnprocessable()->assertJsonValidationErrors('linked');
        $this->get(route('projects.board', $this->project))->assertOk();
        $this->get(route('projects.show', $this->project))->assertOk();
    })->group('WT-007');

    test('the same panels answer for a project that isn\'t kept on its computer', function () {
        $this->project->update(['local_only' => false]);

        expect($this->actingAs($this->owner)->getJson(route('projects.logs.index', $this->project))->status())->not->toBe(409);
    })->group('WT-007');

    test('its sandboxes can\'t send its files to Drive or Home through OneDrop', function () {
        $token = DriveSync::token($this->main);

        $this->withToken($token)->getJson(route('drive-sync.state', $this->main))->assertStatus(409);
        $this->withToken($token)->getJson(route('home-sync.state', $this->main))->assertStatus(409);

        expect(DriveSync::environment($this->main, $this->project))->toBe([]);
    })->group('WT-007');

    test('OneDrop\'s agent never runs on it, however it was asked', function () {
        Queue::fake();

        app(AgentQueue::class)->send($this->project, 'Fix the header');

        Queue::assertNotPushed(RunAgentTask::class);
        expect($this->project->fresh()->status)->toBe(ProjectStatus::Idle)
            ->and($this->project->messages()->where('role', MessageRole::Activity)->latest('id')->value('content'))->toContain('kept on its computer only');
    })->group('WT-007');

    test('a run queued before it was kept on its computer does nothing', function () {
        $message = $this->project->messages()->create(['role' => MessageRole::User, 'content' => 'Fix it']);

        (new RunAgentTask($this->project, $message))->handle(app(AgentRunner::class), app(SandboxUpdater::class));

        expect($this->project->fresh()->status)->toBe(ProjectStatus::Idle)
            ->and($this->provider->executed)->toBe([]);
    })->group('WT-007');

    test('a worktree\'s task never runs OneDrop\'s agent either, even on a project in the cloud', function () {
        Queue::fake();
        $this->project->update(['local_only' => false]);
        $task = Task::factory()->for($this->project)->create(['worktree_key' => 'wt-1', 'worktree_device_id' => $this->device, 'worktree_path' => '/src/fix-shares']);

        app(AgentQueue::class)->send($task, 'Fix it');

        Queue::assertNotPushed(RunAgentTask::class);
        expect($task->messages()->where('role', MessageRole::Activity)->value('content'))->toContain('This task follows fix-shares');
    })->group('WT-009');

    test('its icon isn\'t read from its files', function () {
        UpdateProjectIcon::dispatchSync($this->project);

        expect($this->provider->executed)->toBe([]);
    })->group('WT-007');
});

describe('Main following the main checkout', function () {
    beforeEach(function () {
        $this->project->update(['local_only' => false, 'main_checkout' => true]);
    });

    test('the link says Main\'s address, and none for a project kept on its computer', function () {
        $this->withToken($this->computer->plainTextToken)->getJson(route('api.projects.lookup', ['remote' => 'none']))->assertOk();
        $json = app(Worktrees::class)->projectJson($this->project->fresh());

        expect($json['main_url'])->toBe("https://preview-{$this->main->id}.onedrop.example.com");

        $this->project->update(['local_only' => true]);
        expect(app(Worktrees::class)->projectJson($this->project->fresh())['main_url'])->toBeNull();
    })->group('WT-002');

    test('another computer changing the link doesn\'t take over the main checkout', function () {
        $other = $this->owner->createToken('Other laptop', ['desktop']);

        $this->withToken($other->plainTextToken)->patchJson(route('api.projects.link.update', $this->project), ['main_checkout' => false])->assertOk();
        expect($this->project->fresh()->linked_device_id)->toBe($this->device);

        app('auth')->forgetGuards();
        $this->withToken($other->plainTextToken)->patchJson(route('api.projects.link.update', $this->project), ['main_checkout' => true])->assertOk();
        expect($this->project->fresh()->linked_device_id)->toBe($other->accessToken->id);
    })->group('WT-002');

    test('Main waking asks the computer to send the main checkout, and records how it went', function () {
        Bus::fake([FlushMainCheckout::class]);

        $this->main->catchUp();

        Bus::assertDispatched(FlushMainCheckout::class, fn (FlushMainCheckout $job) => $job->project->is($this->project));
    })->group('WT-002', 'WT-003');

    test('the flush records synced, failed (the computer answered it couldn\'t) and offline', function (array|int $answer, string $state) {
        Http::fake(['relay.example.com/*' => is_int($answer) ? Http::response(['error' => 'offline'], $answer) : Http::response($answer)]);

        FlushMainCheckout::dispatchSync($this->project);

        Http::assertSent(fn (HttpRequest $request) => str_ends_with($request->url(), "/devices/{$this->device}/rpc/worktrees/flush") && $request['project_id'] === $this->project->id);
        expect($this->project->fresh()->main_sync_state)->toBe($state);
    })->with([
        'sent' => [['ok' => true, 'files' => 3], 'synced'],
        'failed' => [['ok' => false, 'error' => 'disk full'], 'failed'],
        'offline' => [503, 'offline'],
    ])->group('WT-003');

    test('a worktree\'s flush that the computer answers with ok false is recorded as failed, with its error', function () {
        Http::fake(['relay.example.com/*' => Http::response(['ok' => false, 'error' => 'disk full'])]);
        $task = Task::factory()->for($this->project)->create(['worktree_key' => 'wt-1', 'worktree_device_id' => $this->device, 'worktree_path' => '/src/a']);

        FlushWorktree::dispatchSync($task);

        expect($task->fresh()->worktree_sync_state)->toBe('failed')->and($task->fresh()->worktree_sync_error)->toBe('disk full');
    })->group('WT-003');

    test('main/wake wakes Main for the computer that linked it, and says when it is still starting', function () {
        $this->withToken($this->computer->plainTextToken)->postJson(route('api.projects.main.wake', $this->project))->assertOk()->assertJsonPath('id', $this->project->id);

        $this->main->update(['status' => SandboxStatus::Creating]);
        app('auth')->forgetGuards();
        $this->withToken($this->computer->plainTextToken)->postJson(route('api.projects.main.wake', $this->project))->assertAccepted();

        $other = $this->owner->createToken('Other laptop', ['desktop'])->plainTextToken;
        app('auth')->forgetGuards();
        $this->withToken($other)->postJson(route('api.projects.main.wake', $this->project))->assertForbidden();
    })->group('WT-002', 'WT-005');

    test('main/wake says at once when Main failed, and makes it again', function () {
        Queue::fake();
        $this->main->update(['status' => SandboxStatus::Failed]);

        $this->withToken($this->computer->plainTextToken)->postJson(route('api.projects.main.wake', $this->project))
            ->assertConflict()
            ->assertJsonPath('project.id', $this->project->id);

        Queue::assertPushed(CreateSandbox::class);
    })->group('WT-005');
});
