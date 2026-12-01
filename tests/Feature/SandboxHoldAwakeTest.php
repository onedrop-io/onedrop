<?php

use App\Enums\ProjectStatus;
use App\Jobs\Middleware\HoldSandboxAwake;
use App\Jobs\RunAgentTask;
use App\Jobs\UpdateProjectIcon;
use App\Jobs\WatchAgentRun;
use App\Models\AgentConnection;
use App\Models\Project;
use App\Models\Sandbox;
use App\Models\Task;
use App\Models\User;
use App\Sandbox\Agents\AgentQueue;
use App\Sandbox\ExecResult;
use App\Sandbox\Providers\FakeSandboxProvider;
use App\Sandbox\SandboxProvider;
use App\Sandbox\WorkspaceFiles;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;

/*
 * The one rule (SBX-007, SBX-014): a sandbox is awake only while a person used it in the last two minutes, an agent run
 * is going in it, or a platform job is. Sandbox::awakeUntil() says until when; AwakeReconciler hands that to the
 * provider whenever one of them changes, and nothing else does.
 */

beforeEach(function () {
    $this->freezeSecond();
    Cache::flush();
    config(['sandbox.provider' => 'e2b']);
    $this->provider = new FakeSandboxProvider;
    app()->instance(SandboxProvider::class, $this->provider);
    $this->withoutDefer();

    $this->user = User::factory()->has(AgentConnection::factory())->create();
    $this->project = Project::factory()->for($this->user)->create(['status' => ProjectStatus::Working]);
    $this->sandbox = Sandbox::factory()->for($this->project)->asleep()->create(['provider' => 'e2b', 'external_id' => 'e2b-1']);
});

test('nobody using it and nothing holding it, a sandbox may sleep now', function () {
    expect($this->sandbox->awakeUntil())->toBeNull()
        ->and($this->sandbox->isAwake())->toBeFalse();
})->group('SBX-014');

test('a person\'s use keeps it awake two minutes past it', function () {
    $this->actingAs($this->user)->post(route('projects.sandbox.activity', $this->project))->assertOk();

    expect($this->provider->deadline('e2b-1')->timestamp)->toBe(now()->addSeconds(Sandbox::USE_SECONDS)->timestamp)
        ->and($this->sandbox->fresh()->usedRecently())->toBeTrue();

    $this->travel(Sandbox::USE_SECONDS + 1)->seconds();

    expect($this->sandbox->fresh()->awakeUntil())->toBeNull()
        ->and($this->sandbox->fresh()->usedRecently())->toBeFalse();
})->group('SBX-007');

test('a visit through the gateway is a person\'s use like any other', function () {
    $this->sandbox->used();

    expect($this->provider->deadline('e2b-1')->timestamp)->toBe(now()->addSeconds(Sandbox::USE_SECONDS)->timestamp);
})->group('SBX-014');

test('a person\'s use moves the deadline at most every 30 seconds', function () {
    $this->sandbox->used();
    $this->sandbox->fresh()->used();
    $this->sandbox->fresh()->used();

    expect($this->provider->deadlines)->toHaveCount(1);

    $this->travel(Sandbox::USE_EVERY_SECONDS + 1)->seconds();
    $this->sandbox->fresh()->used();

    expect($this->provider->deadlines)->toHaveCount(2);
})->group('SBX-014');

test('an agent run holds its sandbox awake from before it starts until it ends, however quiet', function () {
    Queue::fake();
    $message = $this->project->messages()->create(['role' => 'user', 'content' => 'Build it']);

    app()->call([new RunAgentTask($this->project, $message), 'handle']);

    expect($this->provider->deadline('e2b-1')->timestamp)->toBe(now()->addSeconds(Sandbox::RUN_SECONDS)->timestamp)
        ->and($this->provider->deadlines[0]['until'])->not->toBeNull();

    $this->travel(Sandbox::USE_SECONDS * 5)->seconds();

    expect($this->sandbox->fresh()->awakeUntil())->not->toBeNull();
})->group('SBX-014');

test('a run still going when its safety check looks keeps its hold', function () {
    $this->sandbox->hold(RunAgentTask::hold($this->project), Sandbox::RUN_SECONDS);
    $message = $this->project->messages()->create(['role' => 'user', 'content' => 'Build it']);
    $this->travel(Sandbox::RUN_SECONDS - 60)->seconds();
    Queue::fake();

    app()->call([new WatchAgentRun($this->project, $message), 'handle']);

    expect($this->provider->deadline('e2b-1')->timestamp)->toBe(now()->addSeconds(Sandbox::RUN_SECONDS)->timestamp);
})->group('SBX-014');

test('when the run ends, its sandbox sleeps at once if nobody used it lately, or two minutes after the last use', function (bool $used) {
    $this->sandbox->hold(RunAgentTask::hold($this->project), Sandbox::RUN_SECONDS);

    if ($used) {
        $this->actingAs($this->user)->post(route('projects.sandbox.activity', $this->project))->assertOk();
    }

    app(AgentQueue::class)->finished($this->project);

    $deadline = $this->provider->deadline('e2b-1');
    expect($used ? $deadline->timestamp : $deadline)->toBe($used ? now()->addSeconds(Sandbox::USE_SECONDS)->timestamp : null);
})->with(['nobody using it' => false, 'someone using it' => true])->group('SBX-014');

test('stopping the agent lets its sandbox sleep', function () {
    $this->sandbox->hold(RunAgentTask::hold($this->project), Sandbox::RUN_SECONDS);

    app(AgentQueue::class)->stop($this->project);

    expect($this->provider->deadline('e2b-1'))->toBeNull();
})->group('SBX-014');

test('a task\'s run ending in the shared sandbox doesn\'t let it sleep while the main chat\'s agent still works', function () {
    config(['sandbox.task_copies' => false]);
    $task = Task::factory()->working()->for($this->project)->create();
    $this->sandbox->hold(RunAgentTask::hold($this->project), Sandbox::RUN_SECONDS);
    $this->sandbox->hold(RunAgentTask::hold($task), Sandbox::RUN_SECONDS);

    app(AgentQueue::class)->finished($task);

    expect($this->provider->suspended())->toBe([])
        ->and($this->sandbox->fresh()->awakeUntil())->not->toBeNull();
})->group('SBX-014');

test('a platform job holds it awake while it works, and lets it sleep when it ends, failure included', function (bool $fails) {
    $during = null;

    try {
        $this->sandbox->holding('job:Test', function () use (&$during, $fails) {
            $during = $this->sandbox->fresh()->awakeUntil();

            if ($fails) {
                throw new RuntimeException('Crashed.');
            }
        });
    } catch (RuntimeException) {
    }

    expect($during)->not->toBeNull()
        ->and($this->provider->woken())->toBe(['e2b-1'])
        ->and($this->provider->deadline('e2b-1'))->toBeNull()
        ->and($this->sandbox->holds()->count())->toBe(0);
})->with(['done' => false, 'failed' => true])->group('SBX-014');

test('a job queued as a run ends holds its sandbox from then until it\'s done, so it doesn\'t sleep in between', function () {
    $this->sandbox->hold(RunAgentTask::hold($this->project), Sandbox::RUN_SECONDS);
    HoldSandboxAwake::reserve($this->sandbox, UpdateProjectIcon::class);

    app(AgentQueue::class)->finished($this->project);

    expect($this->provider->suspended())->toBe([]);

    (new HoldSandboxAwake(fn () => $this->sandbox->fresh()))->handle(new UpdateProjectIcon($this->project), fn () => null);

    expect($this->provider->deadline('e2b-1'))->toBeNull()
        ->and($this->sandbox->holds()->count())->toBe(0);
})->group('SBX-014');

test('a hold a crashed job never released ends at its cap', function () {
    $this->sandbox->hold('job:Crashed', 60);
    $this->travel(61)->seconds();

    expect($this->sandbox->fresh()->awakeUntil())->toBeNull();
})->group('SBX-014');

test('reading from a sleeping sandbox doesn\'t wake it or put its sleep off; doing something there does', function () {
    $this->project->update(['status' => ProjectStatus::Idle]);

    $this->actingAs($this->user)->getJson(route('projects.services.index', $this->project))
        ->assertConflict()->assertJson(['asleep' => true]);

    expect($this->provider->executed)->toBe([])
        ->and($this->provider->deadlines)->toBe([]);

    $this->actingAs($this->user)->postJson(route('projects.services.preview.restart', $this->project))->assertOk();

    expect($this->provider->woken())->toBe(['e2b-1'])
        ->and($this->provider->executed)->not->toBe([]);
})->group('SBX-007', 'SBX-014');

test('reading from an awake sandbox doesn\'t put its sleep off', function () {
    $this->sandbox->used();
    $this->provider->deadlines = [];

    $this->actingAs($this->user)->getJson(route('projects.files.index', $this->project))->assertOk();
    app(WorkspaceFiles::class)->list($this->sandbox->fresh());

    expect($this->provider->executed)->not->toBe([])
        ->and($this->provider->deadlines)->toBe([]);
})->group('SBX-014');

test('checking Claude\'s sign-in doesn\'t wake a sleeping sandbox', function () {
    $this->actingAs($this->user)->getJson(route('projects.claude-login.show', $this->project))
        ->assertOk()->assertJson(['signed_in' => null]);

    expect($this->provider->executed)->toBe([])
        ->and($this->provider->deadlines)->toBe([]);

    $this->sandbox->used();
    $this->provider->deadlines = [];
    $this->provider->execUsing = fn () => new ExecResult(0, '{"loggedIn":true,"authMethod":"claude.ai","email":"dev@example.com"}');

    $this->actingAs($this->user)->getJson(route('projects.claude-login.show', $this->project))
        ->assertOk()->assertJson(['signed_in' => true]);

    expect($this->provider->deadlines)->toBe([]);
})->group('AI-005', 'SBX-014');

test('only the reconciler tells a provider how long a sandbox stays awake', function () {
    $callers = collect(File::allFiles(app_path()))
        ->filter(fn ($file) => str_contains($file->getContents(), '->keepAwakeUntil('))
        ->map(fn ($file) => str_replace(app_path().'/', '', $file->getPathname()))
        ->reject(fn (string $path) => str_starts_with($path, 'Sandbox/Providers/'))
        ->values()
        ->all();

    expect($callers)->toBe(['Sandbox/AwakeReconciler.php']);
})->group('SBX-014');
