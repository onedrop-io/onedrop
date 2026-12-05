<?php

use App\Actions\Auth\DeviceCodeSignIn;
use App\Enums\SandboxStatus;
use App\Enums\TaskStart;
use App\Enums\TaskSyncStatus;
use App\Jobs\CreateSandbox;
use App\Jobs\FlushWorktree;
use App\Jobs\ForkTaskSandbox;
use App\Jobs\ImportRepository;
use App\Jobs\MakeSpareCopy;
use App\Jobs\MoveSandbox;
use App\Jobs\RestartWorktreeApp;
use App\Jobs\RunAgentTask;
use App\Jobs\UpdateProjectIcon;
use App\Models\AgentConnection;
use App\Models\Organization;
use App\Models\Project;
use App\Models\Sandbox;
use App\Models\Task;
use App\Models\User;
use App\Sandbox\CopySteps;
use App\Sandbox\DesktopTunnel;
use App\Sandbox\Gateway;
use App\Sandbox\ProjectBackups;
use App\Sandbox\Providers\FakeSandboxProvider;
use App\Sandbox\RepositoryImport;
use App\Sandbox\SandboxException;
use App\Sandbox\SandboxProvider;
use App\Sandbox\SpareCopies;
use App\Sandbox\TaskCopies;
use App\Sandbox\Worktrees;
use Database\Seeders\Scenarios\Scenario;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;

beforeEach(function () {
    config(['sandbox.task_copies' => true, 'sandbox.gateway_domain' => 'onedrop.example.com']);
    Http::preventStrayRequests();
    Sleep::fake();
    // A project with worktrees makes a spare copy of Main (WT-011); the tests about it check it's asked for.
    Queue::fake([MakeSpareCopy::class]);
    $this->provider = new FakeSandboxProvider;
    app()->instance(SandboxProvider::class, $this->provider);

    $this->owner = User::factory()->has(AgentConnection::factory())->create();
    $this->computer = $this->owner->createToken('Ada’s MacBook', ['desktop']);
    $this->project = Project::factory()->for($this->owner)->create([
        'name' => 'Platform',
        'git_remote_url' => 'https://github.com/acme/platform.git',
        'linked_device_id' => $this->computer->accessToken->id,
    ]);
    $this->main = Sandbox::factory()->for($this->project)->create(['external_id' => 'main-1', 'status' => SandboxStatus::Running]);
});

/**
 * A call to the API as a computer (the `onedrop` command), with its own token.
 */
function cli(string $method, string $url, array $data = [], ?string $token = null)
{
    app('auth')->forgetGuards();

    return test()->withToken($token ?? test()->computer->plainTextToken)->json($method, $url, $data);
}

/**
 * A worktree's task on the test computer, with a running copy unless told otherwise.
 */
function worktreeTask(Project $project, array $attributes = [], ?array $copy = []): Task
{
    $task = Task::factory()->for($project)->create([
        'title' => 'fix-shares',
        'worktree_device_id' => test()->computer->accessToken->id,
        'worktree_key' => 'wt-fix-shares',
        'worktree_path' => '/Users/ada/platform/.worktrees/fix-shares',
        'worktree_branch' => 'fix-shares',
        ...$attributes,
    ]);

    if ($copy !== null) {
        $task->sandbox()->create(['provider' => 'fake', 'external_id' => 'copy-'.$task->id, 'status' => SandboxStatus::Running, 'preview_url' => 'http://127.0.0.1:41000'])
            ->forceFill($copy)->save();
    }

    return $task;
}

/**
 * The project's spare, made and asleep.
 */
function readySpare(Project $project, array $copy = []): Task
{
    $spare = (new Task(['title' => 'Spare copy of Main', 'base_commit' => 'abc123', 'branch' => 'task-spare']))->forceFill(['spare' => true]);
    $spare->project()->associate($project->fresh())->save();
    $spare->sandbox()->create(['provider' => 'fake', 'external_id' => 'spare-1', 'status' => SandboxStatus::Running, 'preview_url' => 'http://127.0.0.1:42000'])
        ->forceFill($copy)->save();

    return $spare;
}

describe('linking a repository', function () {
    test('the command learns who it is and on which computer', function () {
        $organization = Organization::factory()->create(['name' => 'Acme']);
        $organization->members()->attach($this->owner, ['role' => 'member']);

        cli('GET', route('api.me'))
            ->assertOk()
            ->assertJsonPath('user.email', $this->owner->email)
            ->assertJsonPath('computer.id', $this->computer->accessToken->id)
            ->assertJsonPath('computer.name', 'Ada’s MacBook')
            ->assertJsonFragment(['name' => 'Acme']);
    })->group('WT-001');

    test('a remote finds the project for the same repository whichever way it is written', function (string $remote) {
        Project::factory()->for($this->owner)->create(['git_remote_url' => 'https://github.com/acme/other.git']);
        // Someone else's project for the same repository, in an organization the user isn't in.
        Project::factory()->create(['git_remote_url' => 'https://github.com/acme/platform.git']);

        cli('GET', route('api.projects.lookup', ['remote' => $remote]))
            ->assertOk()
            ->assertJsonCount(1, 'projects')
            ->assertJsonPath('projects.0.id', $this->project->id)
            ->assertJsonPath('projects.0.runs_on', 'cloud')
            ->assertJsonPath('projects.0.local_only', false);
    })->with([
        'ssh' => 'git@github.com:acme/platform.git',
        'ssh url' => 'ssh://git@github.com/acme/platform',
        'https with a user and case' => 'https://ada@GitHub.com/acme/platform/',
    ])->group('WT-001');

    test('linking makes a project from the remote, and OneDrop sets Main up once', function () {
        Bus::fake();
        Http::fake(['github.com/*' => Http::response('', 200)]);
        $this->mock(RepositoryImport::class)->shouldReceive('resolve')->once()
            ->with(Mockery::type(User::class), 'https://github.com/acme/new.git')
            ->andReturn(['url' => 'https://github.com/acme/new.git', 'installation_id' => null, 'name' => 'new', 'branch' => 'main']);

        $response = cli('POST', route('api.projects.link.store'), [
            'organization_id' => $this->owner->currentOrganization()->id,
            'name' => 'New',
            'remote' => 'git@github.com:acme/new.git',
            'runs_on' => 'cloud',
        ])->assertCreated()->assertJsonPath('name', 'New')->assertJsonPath('runs_on', 'cloud');

        $project = Project::findOrFail($response->json('id'));

        expect($project->git_remote_url)->toBe('https://github.com/acme/new.git')
            ->and($project->linked_device_id)->toBe($this->computer->accessToken->id)
            ->and($project->main_checkout)->toBeFalse();
        Bus::assertChained([CreateSandbox::class, ImportRepository::class, RunAgentTask::class, UpdateProjectIcon::class]);
    })->group('WT-001');

    test('a repository without a remote gets a project whose Main is the main checkout', function () {
        Bus::fake();

        $response = cli('POST', route('api.projects.link.store'), [
            'organization_id' => $this->owner->currentOrganization()->id,
            'name' => 'Scratch',
            'remote' => null,
            'runs_on' => 'cloud',
        ])->assertCreated()->assertJsonPath('main_checkout', true);

        expect(Project::find($response->json('id'))->git_remote_url)->toBeNull();
        Bus::assertChained([CreateSandbox::class]);
    })->group('WT-001');

    test('linking refuses another organization, local only in the cloud, and a computer the install cannot run', function () {
        $other = Organization::factory()->create();
        $base = ['name' => 'X', 'remote' => null, 'runs_on' => 'cloud'];

        cli('POST', route('api.projects.link.store'), [...$base, 'organization_id' => $other->id])->assertForbidden();
        cli('POST', route('api.projects.link.store'), [...$base, 'organization_id' => $this->owner->currentOrganization()->id, 'local_only' => true])
            ->assertUnprocessable()->assertJsonValidationErrors('local_only');
        cli('POST', route('api.projects.link.store'), [...$base, 'organization_id' => $this->owner->currentOrganization()->id, 'runs_on' => 'computer'])
            ->assertUnprocessable()->assertJsonValidationErrors('runs_on');
    })->group('WT-001', 'WT-006');

    test('the owner moves a linked project to this computer and keeps it there only', function () {
        Queue::fake();
        config(['sandbox.gateway_secret' => 'secret']);

        cli('PATCH', route('api.projects.link.update', $this->project), ['runs_on' => 'computer', 'local_only' => true])
            ->assertOk()->assertJsonPath('runs_on', 'computer')->assertJsonPath('local_only', true)->assertJsonPath('computer.name', 'Ada’s MacBook');

        expect($this->project->fresh()->device_id)->toBe($this->computer->accessToken->id);
        Queue::assertPushed(MoveSandbox::class);

        // Back to the cloud while kept on the computer only is refused.
        cli('PATCH', route('api.projects.link.update', $this->project), ['runs_on' => 'cloud'])->assertUnprocessable();
    })->group('WT-006', 'WT-007');

    test('only the owner may move a project, and others outside it may not link to it at all', function () {
        $member = User::factory()->create();
        $this->project->organization->members()->syncWithoutDetaching([$member->id => ['role' => 'admin']]);
        $token = $member->createToken('Sam’s laptop', ['desktop'])->plainTextToken;

        cli('PATCH', route('api.projects.link.update', $this->project), ['runs_on' => 'computer'], $token)->assertForbidden();

        $stranger = User::factory()->create()->createToken('x', ['desktop'])->plainTextToken;
        cli('GET', route('api.projects.worktrees.index', $this->project), [], $stranger)->assertForbidden();
    })->group('WT-006');

    test('unlinking removes this computer\'s worktree tasks only when asked', function () {
        $mine = worktreeTask($this->project, copy: null);
        $theirs = worktreeTask($this->project, ['worktree_key' => 'other', 'worktree_device_id' => 999], copy: null);

        cli('DELETE', route('api.projects.link.destroy', $this->project))->assertNoContent();
        expect(Task::find($mine->id))->not->toBeNull();

        cli('DELETE', route('api.projects.link.destroy', [$this->project, 'delete_tasks' => 1]))->assertNoContent();
        expect(Task::find($mine->id))->toBeNull()->and(Task::find($theirs->id))->not->toBeNull()
            ->and($this->project->fresh()->linked_device_id)->toBeNull();
    })->group('WT-001');
});

describe('signing in with a code', function () {
    test('a computer without a browser signs in with a code someone allows at /device', function () {
        $start = $this->postJson(route('api.device.code.store'), ['name' => 'build-box'])->assertOk();
        $code = $start->json('user_code');

        expect($code)->toMatch('/^[A-Z]{4}-[A-Z]{4}$/')->and($start->json('verification_uri'))->toBe(route('device.show'));
        $this->postJson(route('api.device.token.store'), ['device_code' => $start->json('device_code')])->assertStatus(428)->assertJsonPath('error', 'authorization_pending');

        // Typed in lower case without the dash: the page names the computer before it's allowed.
        $this->actingAs($this->owner)->post(route('device.store'), ['code' => strtolower(str_replace('-', '', $code)), 'allow' => '1'])
            ->assertRedirect(route('device.show', ['code' => $code]));
        $this->get(route('device.show', ['code' => $code]))->assertInertia(fn ($page) => $page->component('auth/device-code')->where('device', 'build-box'));
        $this->post(route('device.store'), ['code' => $code, 'allow' => '1', 'confirmed' => '1'])->assertRedirect(route('device.show'));

        auth()->logout();
        $token = $this->postJson(route('api.device.token.store'), ['device_code' => $start->json('device_code')])->assertOk()->json('token');

        cli('GET', route('api.me'), token: $token)->assertOk()->assertJsonPath('computer.name', 'build-box');
        // Once only.
        $this->postJson(route('api.device.token.store'), ['device_code' => $start->json('device_code')])->assertStatus(410);
    })->group('WT-001');

    test('a refused, wrong or expired code gives no token', function () {
        $start = app(DeviceCodeSignIn::class)->start('box');

        $this->actingAs($this->owner)->post(route('device.store'), ['code' => 'ZZZZ-ZZZZ', 'allow' => '1'])->assertSessionHasErrors('code');
        $this->post(route('device.store'), ['code' => $start['user_code'], 'allow' => '0', 'confirmed' => '1']);

        $this->postJson(route('api.device.token.store'), ['device_code' => $start['device_code']])->assertForbidden();
        $this->postJson(route('api.device.token.store'), ['device_code' => 'nope'])->assertStatus(410);
    })->group('WT-001');
});

describe('worktrees and their tasks', function () {
    test('a new worktree becomes a task with no copy; a branch switch renames it', function () {
        $response = cli('PUT', route('api.projects.worktrees.update', [$this->project, 'wt-1']), [
            'path' => '/Users/ada/platform/.worktrees/one', 'branch' => 'fix-shares', 'head' => 'abc', 'pushed' => true,
        ])->assertCreated()->assertJsonPath('title', 'fix-shares')->assertJsonPath('state', 'no_copy');

        $task = Task::findOrFail($response->json('id'));

        expect($task->sandbox()->exists())->toBeFalse()
            ->and($response->json('url'))->toBe("https://wt-{$task->id}-fix-shares.onedrop.example.com");

        cli('PUT', route('api.projects.worktrees.update', [$this->project, 'wt-1']), ['path' => '/Users/ada/platform/.worktrees/one', 'branch' => 'fix-reports'])
            ->assertOk()->assertJsonPath('id', $task->id)->assertJsonPath('title', 'fix-reports');

        // No branch checked out: named after its folder.
        cli('PUT', route('api.projects.worktrees.update', [$this->project, 'wt-2']), ['path' => '/Users/ada/platform/.worktrees/spike', 'branch' => null])
            ->assertCreated()->assertJsonPath('title', 'spike');

        cli('PUT', route('api.projects.worktrees.update', [$this->project, 'bad key!']), ['path' => '/x'])->assertUnprocessable();
    })->group('WT-002');

    test('each computer only sees and removes its own worktrees', function () {
        $mine = worktreeTask($this->project, copy: null);
        worktreeTask($this->project, ['worktree_key' => 'wt-fix-shares', 'worktree_device_id' => 999], copy: null);

        cli('GET', route('api.projects.worktrees.index', $this->project))->assertOk()->assertJsonCount(1, 'worktrees')->assertJsonPath('worktrees.0.id', $mine->id);

        cli('DELETE', route('api.projects.worktrees.destroy', [$this->project, 'wt-fix-shares']))->assertNoContent();
        expect(Task::find($mine->id))->toBeNull()->and($this->project->tasks()->count())->toBe(1);
    })->group('WT-002');

    test('waking a worktree makes its copy from its branch when it is pushed, else from Main', function () {
        Queue::fake();
        $pushed = worktreeTask($this->project, ['worktree_pushed' => true], copy: null);
        $local = worktreeTask($this->project, ['worktree_key' => 'wt-local', 'worktree_branch' => 'spike'], copy: null);

        cli('POST', route('api.tasks.wake', $pushed))->assertStatus(202)->assertJsonPath('state', 'starting');
        cli('POST', route('api.tasks.wake', $local))->assertStatus(202);

        expect($pushed->fresh()->start_from)->toBe(TaskStart::Branch)->and($pushed->fresh()->start_branch)->toBe('fix-shares')
            ->and($local->fresh()->start_from)->toBe(TaskStart::Main)
            ->and($pushed->sandbox()->first()->status)->toBe(SandboxStatus::Creating);
        Queue::assertPushed(ForkTaskSandbox::class, 2);
    })->group('WT-002');

    test('over the copy limit a worktree waits, and gets a copy when another worktree goes', function () {
        Queue::fake();
        $this->project->organization->update(['max_task_copies' => 1]);
        $first = worktreeTask($this->project);
        $waiting = worktreeTask($this->project, ['worktree_key' => 'wt-2'], copy: null);

        cli('POST', route('api.tasks.wake', $waiting))->assertStatus(202)->assertJsonPath('state', 'waiting');
        Queue::assertNothingPushed();

        cli('DELETE', route('api.projects.worktrees.destroy', [$this->project, 'wt-fix-shares']))->assertNoContent();

        expect($waiting->fresh()->worktree_waiting_since)->toBeNull()
            ->and($waiting->sandbox()->first()?->status)->toBe(SandboxStatus::Creating);
        Queue::assertPushed(ForkTaskSandbox::class, fn ($job) => $job->task->is($waiting));
        expect(Task::find($first->id))->toBeNull();
    })->group('WT-002');

    test('a running copy answers the wake at once', function () {
        $task = worktreeTask($this->project);

        cli('POST', route('api.tasks.wake', $task))->assertOk()->assertJsonPath('state', 'awake');
        cli('GET', route('api.tasks.show', $task))->assertOk()->assertJsonPath('key', 'wt-fix-shares')->assertJsonPath('sync.state', null);
    })->group('WT-002', 'WT-005');

    test('an ordinary task is not a worktree', function () {
        $task = Task::factory()->for($this->project)->create();

        cli('GET', route('api.tasks.show', $task))->assertNotFound();
        cli('POST', route('api.tasks.wake', $task))->assertNotFound();
    })->group('WT-002');
});

describe('sending a worktree', function () {
    test('a sync ticket is only given while the copy is awake, and never wakes it', function () {
        $task = worktreeTask($this->project);

        cli('POST', route('api.tasks.tunnel', $task), ['purpose' => 'sync'])->assertOk()->assertJson(['awake' => false, 'ticket' => null]);
        expect($this->provider->executed)->toBe([])->and($task->sandbox()->first()->used_at)->toBeNull();

        $copy = $task->sandbox()->first();
        $copy->forceFill(['used_at' => now()])->save();

        $ticket = cli('POST', route('api.tasks.tunnel', $task), ['purpose' => 'sync'])
            ->assertOk()->assertJsonPath('awake', true)
            ->assertJsonPath('url', fn (string $url) => str_starts_with($url, "wss://preview-{$copy->id}.onedrop.example.com/__onedrop/tunnel?ticket="))
            ->json('ticket');

        expect(DesktopTunnel::verify(DesktopTunnel::key($copy), $ticket))->toMatchArray(['p' => 'sync', 'u' => $this->owner->id]);

        $exec = cli('POST', route('api.tasks.tunnel', $task), ['purpose' => 'exec'])->assertOk()->json('ticket');
        expect(DesktopTunnel::verify(DesktopTunnel::key($copy), $exec)['p'])->toBe('exec')
            ->and(app(DesktopTunnel::class)->allows($copy, '/__onedrop/tunnel?ticket='.$exec))->toBeTrue();
    })->group('WT-003', 'WT-005');

    test('only the computer a worktree is on sends its files', function () {
        $task = worktreeTask($this->project);
        $other = $this->owner->createToken('Other laptop', ['desktop'])->plainTextToken;

        cli('POST', route('api.tasks.tunnel', $task), ['purpose' => 'sync'], $other)->assertForbidden();
        cli('POST', route('api.tasks.sync', $task), ['state' => 'synced'], $other)->assertForbidden();
    })->group('WT-003');

    test('the computer reports its sync, and the app starts again only when what it sent needs it', function () {
        Queue::fake();
        $task = worktreeTask($this->project, ['worktree_flush_until' => now()->addSeconds(10)], ['used_at' => now()]);

        cli('POST', route('api.tasks.sync', $task), ['state' => 'synced', 'files' => 3, 'changed' => ['app/Models/User.php']])
            ->assertOk()->assertJson(['restart' => false]);
        expect($task->fresh()->worktree_sync_state)->toBe('synced')->and($task->fresh()->worktree_flush_until)->toBeNull();
        Queue::assertNotPushed(RestartWorktreeApp::class);

        cli('POST', route('api.tasks.sync', $task), ['state' => 'synced', 'changed' => ['composer.lock']])->assertOk()->assertJson(['restart' => true]);
        Queue::assertPushed(RestartWorktreeApp::class, fn ($job) => $job->changed === ['composer.lock']);

        cli('POST', route('api.tasks.sync', $task), ['state' => 'failed', 'error' => 'disk full'])->assertOk();
        expect($task->fresh()->worktree_sync_error)->toBe('disk full');

        cli('POST', route('api.tasks.sync', $task), ['state' => 'nonsense'])->assertUnprocessable();
    })->group('WT-003', 'WT-004');

    test('restarting drops dependencies whose lockfile changed, then starts the app again', function () {
        $task = worktreeTask($this->project, copy: ['used_at' => now()]);
        $copy = $task->sandbox()->first();

        RestartWorktreeApp::dispatchSync($copy, ['composer.lock']);

        $commands = collect($this->provider->executed)->pluck('command');
        expect($commands->last())->toBe(['/opt/onedrop/restart'])
            ->and(collect($this->provider->executed)->firstWhere('env.ONEDROP_CHANGED', 'composer.lock'))->not->toBeNull();
    })->group('WT-004');

    test('a copy that woke asks the computer to send what is pending through its relay', function () {
        config(['sandbox.gateway_secret' => 'secret', 'sandbox.providers.device.relay_url' => 'https://relay.example.com']);
        $task = worktreeTask($this->project);
        Http::fake(['relay.example.com/*' => Http::response(['ok' => true, 'files' => 4])]);

        FlushWorktree::dispatchSync($task);

        Http::assertSent(fn (HttpRequest $request) => $request->url() === "https://relay.example.com/__onedrop/devices/{$this->computer->accessToken->id}/rpc/worktrees/flush"
            && $request['task_id'] === $task->id
            && $request->hasHeader('X-OneDrop-Gateway-Secret', 'secret'));
        expect($task->fresh()->worktree_sync_state)->toBe('synced');
    })->group('WT-003');

    test('a computer that is offline leaves the copy showing what was last sent', function () {
        config(['sandbox.gateway_secret' => 'secret', 'sandbox.providers.device.relay_url' => 'https://relay.example.com']);
        $task = worktreeTask($this->project, ['worktree_flush_until' => now()->addSeconds(10)]);
        Http::fake(['relay.example.com/*' => Http::response(['error' => 'offline'], 503)]);

        FlushWorktree::dispatchSync($task);

        expect($task->fresh()->worktree_sync_state)->toBe('offline')->and($task->fresh()->worktree_flush_until)->toBeNull();
    })->group('WT-003');

    test('Main follows the main checkout only from the computer that linked it', function () {
        Queue::fake();
        $other = $this->owner->createToken('Other laptop', ['desktop'])->plainTextToken;

        cli('POST', route('api.projects.main.sync', $this->project), ['state' => 'synced'])->assertForbidden();

        $this->project->update(['main_checkout' => true]);
        cli('POST', route('api.projects.main.sync', $this->project), ['state' => 'synced'])->assertOk()->assertJson(['restart' => false]);
        cli('POST', route('api.projects.main.tunnel', $this->project), ['purpose' => 'sync'])->assertOk();
        cli('POST', route('api.projects.main.sync', $this->project), ['state' => 'synced'], $other)->assertForbidden();

        expect($this->project->fresh()->main_sync_state)->toBe('synced');
    })->group('WT-002', 'WT-003');
});

describe('a worktree\'s address', function () {
    beforeEach(function () {
        $this->gateway = app(Gateway::class);
        $this->authorize = fn (string $host, ?string $pass = null) => $this->withHeaders(['X-Forwarded-Host' => $host])
            ->withCookie(Gateway::COOKIE, (string) $pass)
            ->get(route('sandbox-gateway.authorize'));
    });

    test('it stays the same whichever copy serves it, and only the project\'s people get in', function () {
        Queue::fake();
        $task = worktreeTask($this->project, copy: null);
        $host = $this->gateway->worktreeHost($task);

        expect($host)->toBe("wt-{$task->id}-fix-shares.onedrop.example.com")
            ->and($this->gateway->parse($host))->toBe(['kind' => 'wt', 'sandbox_id' => 0, 'task_id' => $task->id]);

        // Opened from the address the onedrop command gave, without a pass: through OneDrop (signing in if need be),
        // back to the same page.
        $this->withHeaders(['X-Forwarded-Host' => $host, 'X-Forwarded-Uri' => '/reports?week=2'])->get(route('sandbox-gateway.authorize'))
            ->assertRedirect(rtrim(config('app.url'), '/').route('projects.gateway.open', [$this->project, 'wt', 'task' => $task->id, 'path' => '/reports?week=2'], false));

        // Opened from OneDrop: a hand-off for the task, which the address trades for its own cookie.
        $this->actingAs($this->owner)->get(route('projects.gateway.open', [$this->project, 'wt', 'task' => $task->id]))
            ->assertRedirect()->assertRedirectContains("https://{$host}/__onedrop/enter?token=");
        $token = Str::after(urldecode($this->gateway->worktreeEnterUrl($task, $this->owner)), 'token=');
        $token = Str::before($token, '&');
        auth()->logout();
        $this->get("https://{$host}/__onedrop/enter?token=".urlencode($token).'&path=/reports')->assertRedirect("https://{$host}/reports")->assertCookie(Gateway::COOKIE);

        $pass = $this->gateway->pass($this->owner->id, $this->gateway->parse($host));
        $stranger = $this->gateway->pass(User::factory()->create()->id, $this->gateway->parse($host));

        // No copy yet: opening it makes one, and the page says it's starting.
        ($this->authorize)($host, $pass)->assertStatus(503)->assertSee('Starting…')->assertSee('http-equiv="refresh"', false);
        Queue::assertPushed(ForkTaskSandbox::class);
        ($this->authorize)($host, $stranger)->assertForbidden();

        // Running and sent: passed on to the copy's preview; the pass made before the copy still works.
        $task->sandbox()->update(['status' => SandboxStatus::Running, 'external_id' => 'copy-1', 'preview_url' => 'http://127.0.0.1:41000', 'used_at' => now()]);
        $task->update(['worktree_flush_until' => null, 'sync_status' => null]);
        ($this->authorize)($host, $pass)->assertOk()->assertHeader('X-OneDrop-Upstream', '127.0.0.1:41000');
    })->group('WT-002');

    test('a copy that just woke says Starting until the computer has sent what is pending', function () {
        Queue::fake();
        config(['sandbox.gateway_secret' => 'secret']);
        $task = worktreeTask($this->project);
        $host = $this->gateway->worktreeHost($task);
        $pass = $this->gateway->pass($this->owner->id, $this->gateway->parse($host));
        // Through the Cloudflare Worker, as on the hosted install, where computers have a relay.
        $this->authorize = fn (string $host, ?string $pass = null) => $this->withHeaders([Gateway::SECRET_HEADER => 'secret', Gateway::HOST_HEADER => $host])
            ->withCookie(Gateway::COOKIE, (string) $pass)
            ->get(route('sandbox-gateway.authorize'));

        ($this->authorize)($host, $pass)->assertStatus(503)->assertSee('Starting…');
        Queue::assertPushed(FlushWorktree::class);

        cli('POST', route('api.tasks.sync', $task), ['state' => 'synced'])->assertOk();
        app('auth')->forgetGuards();
        ($this->authorize)($host, $pass)->assertOk()->assertHeader('X-OneDrop-Upstream', 'http://127.0.0.1:41000')->assertHeader('X-OneDrop-Reuse-Seconds', '0');
    })->group('WT-003');

    test('a waiting, failed or removed worktree, and a project kept on its computer, say so', function () {
        Queue::fake();
        $task = worktreeTask($this->project, copy: ['status' => SandboxStatus::Failed, 'error' => 'No disk left']);
        $host = $this->gateway->worktreeHost($task);
        $pass = $this->gateway->pass($this->owner->id, $this->gateway->parse($host));

        ($this->authorize)($host, $pass)->assertStatus(503)->assertSee('No disk left');

        $this->project->update(['local_only' => true]);
        ($this->authorize)($host, $pass)->assertForbidden()->assertSee('Only on its computer');
        // Its other addresses too.
        ($this->authorize)("preview-{$this->main->id}.onedrop.example.com")->assertForbidden();

        ($this->authorize)('wt-999999-gone.onedrop.example.com')->assertStatus(410)->assertSee('No worktree here');
    })->group('WT-002', 'WT-007');
});

describe('what OneDrop leaves to the computer', function () {
    test('a worktree\'s task only changes from its worktree', function () {
        $task = worktreeTask($this->project);
        $this->actingAs($this->owner);

        foreach ([
            route('projects.tasks.messages.store', [$this->project, $task]) => ['content' => 'Fix it'],
            route('projects.tasks.apply', [$this->project, $task]) => [],
            route('projects.tasks.update-from-main', [$this->project, $task]) => [],
        ] as $url => $data) {
            $this->postJson($url, $data)->assertUnprocessable()->assertJsonValidationErrors(['linked' => 'This task follows fix-shares on Ada’s MacBook. Change it there.']);
        }
    })->group('WT-009');

    test('a project kept on its computer turns off what would pass it through OneDrop', function () {
        $this->project->update(['local_only' => true]);
        $this->actingAs($this->owner);

        $this->postJson(route('projects.messages.store', $this->project), ['content' => 'Hi'])->assertUnprocessable()->assertJsonValidationErrors('linked');
        $this->postJson(route('projects.share.store', $this->project))->assertUnprocessable()->assertJsonValidationErrors('linked');
        $this->postJson(route('projects.publication.store', $this->project), ['target' => 'domain'])->assertUnprocessable()->assertJsonValidationErrors('linked');
        $this->postJson(route('projects.tasks.store', $this->project), ['content' => 'Do it'])->assertUnprocessable()->assertJsonValidationErrors('linked');

        expect(app(ProjectBackups::class)->backUp($this->project))->toBeFalse()
            ->and($this->provider->executed)->toBe([]);
    })->group('WT-007');

    test('Main\'s files only change on the computer while it follows the main checkout', function () {
        $this->project->update(['main_checkout' => true]);

        $this->actingAs($this->owner)->putJson(route('projects.files.update', $this->project), ['path' => 'a.txt', 'content' => 'x'])
            ->assertUnprocessable()->assertJsonValidationErrors(['linked' => 'Main follows the main checkout on Ada’s MacBook. Change its files there.']);
    })->group('WT-002');

    test('the task page and the board show where a worktree\'s task comes from', function () {
        $task = worktreeTask($this->project, ['worktree_sync_state' => 'offline', 'worktree_synced_at' => now()->subHour()]);
        $this->actingAs($this->owner);

        $this->get(route('projects.tasks.show', [$this->project, $task]))->assertInertia(fn ($page) => $page
            ->where('task.worktree.computer', 'Ada’s MacBook')
            ->where('task.worktree.folder', 'fix-shares')
            ->where('task.worktree.sync_state', 'offline')
            ->where('task.worktree.read_only', 'This task follows fix-shares on Ada’s MacBook. Change it there.')
            ->where('task.worktree.url', "https://wt-{$task->id}-fix-shares.onedrop.example.com")
            ->where('project.local_only', false));

        $this->get(route('projects.board', $this->project))->assertInertia(fn ($page) => $page
            ->where('tasks.0.worktree.folder', 'fix-shares')
            ->where('tasks.0.worktree.computer', 'Ada’s MacBook'));
    })->group('WT-009');
});

describe('a spare copy of Main', function () {
    beforeEach(function () {
        Queue::fake();
        // Computers have a relay, so the computer is asked for the worktree's files.
        config(['sandbox.gateway_secret' => 'secret']);
        $this->spares = app(SpareCopies::class);
        $this->gateway = app(Gateway::class);
    });

    test('a project with worktrees gets one, which no task list, page or limit counts', function () {
        cli('PUT', route('api.projects.worktrees.update', [$this->project, 'wt-1']), ['path' => '/Users/ada/platform/.worktrees/one', 'branch' => 'fix-reports'])->assertCreated();

        $spare = $this->spares->spare($this->project);
        expect($spare)->not->toBeNull()
            ->and($spare->sandbox()->first()->status)->toBe(SandboxStatus::Creating)
            ->and($this->project->tasks()->count())->toBe(1)
            ->and(Task::find($spare->id))->toBeNull();
        Queue::assertPushed(MakeSpareCopy::class, fn ($job) => $job->spare->is($spare));

        // Another worktree: still one.
        cli('PUT', route('api.projects.worktrees.update', [$this->project, 'wt-2']), ['path' => '/Users/ada/platform/.worktrees/two', 'branch' => 'spike'])->assertCreated();
        Queue::assertPushed(MakeSpareCopy::class, 1);

        $this->project->organization->update(['max_task_copies' => 1]);
        expect($this->project->taskCopyLimitReached())->toBeFalse();

        $this->actingAs($this->owner)->get(route('projects.board', $this->project))->assertInertia(fn ($page) => $page->has('tasks', 2));
        cli('GET', route('api.projects.worktrees.index', $this->project))->assertOk()->assertJsonCount(2, 'worktrees');
    })->group('WT-011');

    test('only a project that has worktrees, a running Main and room for a copy gets one', function () {
        $this->spares->fill($this->project);
        expect($this->spares->spare($this->project))->toBeNull();

        worktreeTask($this->project, copy: null);
        $this->main->update(['status' => SandboxStatus::Failed]);
        $this->spares->fill($this->project);
        expect($this->spares->spare($this->project))->toBeNull();

        $this->main->update(['status' => SandboxStatus::Running]);
        $this->project->update(['local_only' => true]);
        $this->spares->fill($this->project);
        expect($this->spares->spare($this->project))->toBeNull();

        $this->project->update(['local_only' => false]);
        $this->spares->fill($this->project);
        expect($this->spares->spare($this->project))->not->toBeNull();
    })->group('WT-011');

    test('a project whose copies are forks has none, and one it had goes on the next use', function () {
        worktreeTask($this->project, copy: null);
        $spare = readySpare($this->project);
        $this->provider->forks = true;

        $this->spares->fill($this->project);

        expect($this->spares->spare($this->project))->toBeNull()
            ->and(Sandbox::find($spare->sandbox()->first()?->id))->toBeNull();
        Queue::assertNotPushed(MakeSpareCopy::class);
    })->group('WT-011', 'TASK-008');

    test('a new worktree takes a ready one at once, and the next one starts', function () {
        $task = worktreeTask($this->project, copy: null);
        $spare = readySpare($this->project);
        $copy = $spare->sandbox()->first();
        $host = $this->gateway->worktreeHost($task);
        $pass = $this->gateway->pass($this->owner->id, $this->gateway->parse($host));

        // Woken, and the computer asked for the worktree's files: "Starting…" only until they're in.
        $this->withHeaders([Gateway::SECRET_HEADER => 'secret', Gateway::HOST_HEADER => $host])->withCookie(Gateway::COOKIE, $pass)->get(route('sandbox-gateway.authorize'))
            ->assertStatus(503)->assertSee('Starting…')->assertSee('Bringing in this worktree&#039;s changes', false);

        expect($task->sandbox()->first()->id)->toBe($copy->id)
            ->and($task->fresh()->base_commit)->toBe('abc123')
            ->and($task->fresh()->start_from)->toBe(TaskStart::Main)
            ->and($copy->fresh()->used_at)->not->toBeNull()
            ->and(Task::query()->withoutGlobalScope(Task::NOT_SPARE)->find($spare->id))->toBeNull();
        Queue::assertPushed(FlushWorktree::class);
        Queue::assertNotPushed(ForkTaskSandbox::class);
        Queue::assertPushed(MakeSpareCopy::class, fn ($job) => ! $job->spare->is($spare));
    })->group('WT-011');

    test('where copies are forks, a new worktree forks Main instead of taking one left from before, which goes', function () {
        $task = worktreeTask($this->project, copy: null);
        $spare = readySpare($this->project);
        $this->provider->forks = true;

        app(Worktrees::class)->makeCopy($task);

        Queue::assertPushed(ForkTaskSandbox::class, fn ($job) => $job->task->is($task));
        expect($task->sandbox()->first()?->external_id)->not->toBe('spare-1')
            ->and($this->spares->spare($this->project))->toBeNull()
            ->and(Task::query()->withoutGlobalScope(Task::NOT_SPARE)->find($spare->id))->toBeNull();
    })->group('WT-011', 'TASK-008');

    test('`onedrop exec` takes it too, and wakes it', function () {
        $task = worktreeTask($this->project, copy: null);
        readySpare($this->project);

        cli('POST', route('api.tasks.wake', $task))->assertOk()->assertJsonPath('state', 'awake');
        Queue::assertPushed(FlushWorktree::class);
        Queue::assertNotPushed(ForkTaskSandbox::class);
    })->group('WT-011');

    test('one still being made, or failed, is left alone and the worktree makes its own copy', function () {
        $task = worktreeTask($this->project, copy: null);
        $spare = readySpare($this->project, ['status' => SandboxStatus::Creating, 'external_id' => null]);
        $spare->update(['sync_status' => TaskSyncStatus::Forking]);

        app(Worktrees::class)->makeCopy($task);

        Queue::assertPushed(ForkTaskSandbox::class, fn ($job) => $job->task->is($task));
        expect($this->spares->spare($this->project)?->is($spare))->toBeTrue();
    })->group('WT-011');

    test('an old one is kept and taken, never replaced on its own, and it goes at the copy limit', function () {
        worktreeTask($this->project);
        $spare = readySpare($this->project);

        // Weeks unused: the project's worktrees being used again doesn't replace it.
        $this->travel(30)->days();
        $this->spares->fill($this->project);
        expect($this->spares->spare($this->project)->is($spare))->toBeTrue();
        Queue::assertNotPushed(MakeSpareCopy::class);

        // A task takes the last copy the project may run: the spare goes.
        $this->project->organization->update(['max_task_copies' => 1]);
        $this->spares->fill($this->project);
        expect($this->spares->spare($this->project))->toBeNull()
            ->and(Sandbox::query()->where('external_id', 'spare-1')->exists())->toBeFalse();
    })->group('WT-011');

    test('one that can\'t be made stays failed and isn\'t tried again before it\'s a day old', function () {
        worktreeTask($this->project, copy: null);
        $this->spares->fill($this->project);
        $spare = $this->spares->spare($this->project);

        $copies = $this->mock(TaskCopies::class);
        $copies->shouldReceive('canFork')->andReturn(false);
        $copies->shouldReceive('fork')->andThrow(new SandboxException('Out of disk'));
        (new MakeSpareCopy($spare))->handle(app(TaskCopies::class));

        expect($spare->fresh()->sync_status)->toBeNull()
            ->and($spare->sandbox()->first()->status)->toBe(SandboxStatus::Failed);

        $this->spares->fill($this->project);
        expect($this->spares->spare($this->project)->is($spare))->toBeTrue();
        Queue::assertPushed(MakeSpareCopy::class, 1);

        // A day on, the next use of the project's worktrees tries again.
        $this->travel(SpareCopies::RETRY_FAILED_HOURS + 1)->hours();
        $this->spares->fill($this->project);
        expect($this->spares->spare($this->project)->is($spare))->toBeFalse();
        Queue::assertPushed(MakeSpareCopy::class, 2);
    })->group('WT-011');
});

describe('a copy being made', function () {
    test('its address says Starting with the step it is on until it is fully made', function () {
        Queue::fake();
        $task = worktreeTask($this->project, ['sync_status' => TaskSyncStatus::Forking]);
        $gateway = app(Gateway::class);
        $host = $gateway->worktreeHost($task);
        $pass = $gateway->pass($this->owner->id, $gateway->parse($host));
        $open = fn () => $this->withHeaders(['X-Forwarded-Host' => $host])->withCookie(Gateway::COOKIE, $pass)->get(route('sandbox-gateway.authorize'));

        CopySteps::record($task, CopySteps::SERVICES, 2, 7);
        $this->travel(4)->minutes();
        CopySteps::record($task, CopySteps::SERVICES, 3, 7);

        // Its sandbox is running, but Main's files and services aren't all in it yet.
        $open()->assertStatus(503)
            ->assertSeeInOrder(['4 min so far', '<li class="done">Copying Main', '<li class="current">Loading the app&#039;s services (4 of 7)', '<li class="next">Starting the app'], false);
        Queue::assertNotPushed(FlushWorktree::class);

        CopySteps::forget($task);
        $task->update(['sync_status' => null]);
        $task->sandbox()->update(['used_at' => now()]);
        $task->update(['worktree_flush_until' => null]);
        $open()->assertOk();
    })->group('WT-011');

    test("a fork's address lists the fork's steps", function () {
        $task = worktreeTask($this->project, ['sync_status' => TaskSyncStatus::Forking]);
        $gateway = app(Gateway::class);
        $host = $gateway->worktreeHost($task);
        $pass = $gateway->pass($this->owner->id, $gateway->parse($host));
        $open = fn () => $this->withHeaders(['X-Forwarded-Host' => $host])->withCookie(Gateway::COOKIE, $pass)->get(route('sandbox-gateway.authorize'));

        CopySteps::record($task, CopySteps::FORK);
        $open()->assertStatus(503)->assertSeeInOrder(['<li class="current">Copying Main as it runs', '<li class="next">Starting the app'], false)
            ->assertDontSee('Loading the app&#039;s services', false);

        CopySteps::record($task, CopySteps::APP);
        $open()->assertStatus(503)->assertSeeInOrder(['<li class="done">Copying Main as it runs', '<li class="current">Starting the app'], false);
    })->group('WT-011', 'TASK-008');
});

test('the worktrees scenario loads a linked project with three worktrees', function () {
    $dev = User::factory()->create();
    $project = Scenario::find('worktrees')->load($dev);

    expect($project->tasks()->whereNotNull('worktree_key')->pluck('worktree_sync_state')->sort()->values()->all())->toBe(['offline', 'sending', 'synced'])
        ->and(app(Worktrees::class)->state($project->tasks()->where('worktree_branch', 'fix-shares-report')->first()))->not->toBe('no_copy');
})->group('FIXTURE-001', 'WT-009');
