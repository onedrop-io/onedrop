<?php

use App\Enums\ProjectStatus;
use App\Jobs\RunAgentTask;
use App\Models\AgentConnection;
use App\Models\Project;
use App\Models\Sandbox;
use App\Models\Task;
use App\Models\User;
use App\Sandbox\Agents\AgentQueue;
use App\Sandbox\Providers\FakeSandboxProvider;
use App\Sandbox\SandboxProvider;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Cache::flush();
    config(['sandbox.provider' => 'e2b']);
    $this->provider = new FakeSandboxProvider;
    app()->instance(SandboxProvider::class, $this->provider);
    $this->withoutDefer();

    $this->user = User::factory()->has(AgentConnection::factory())->create();
    $this->project = Project::factory()->for($this->user)->create(['status' => ProjectStatus::Working]);
    $this->sandbox = Sandbox::factory()->for($this->project)->create(['provider' => 'e2b', 'external_id' => 'e2b-1']);
});

test('an agent run holds its sandbox awake', function () {
    Queue::fake();
    $message = $this->project->messages()->create(['role' => 'user', 'content' => 'Build it']);

    app()->call([new RunAgentTask($this->project, $message), 'handle']);

    expect($this->provider->held)->toBe(['e2b-1']);
})->group('SBX-014');

test('when the run ends, its sandbox pauses soon if nobody is watching, or after the usual idle time if someone is', function (bool $watched) {
    if ($watched) {
        $this->actingAs($this->user)->post(route('projects.sandbox.activity', $this->project))->assertOk();
    }

    app(AgentQueue::class)->finished($this->project);

    expect($this->provider->released)->toBe([['e2b-1', ! $watched]]);
})->with(['nobody watching' => false, 'workspace open' => true])->group('SBX-014');

test('leaving the workspace lets its sandbox pause soon, but not while the agent works', function () {
    $this->actingAs($this->user)->post(route('projects.sandbox.activity', $this->project), ['left' => true])->assertOk();

    expect($this->provider->released)->toBe([]);

    $this->project->update(['status' => ProjectStatus::Idle]);
    $this->actingAs($this->user)->post(route('projects.sandbox.activity', $this->project))->assertOk();
    $this->actingAs($this->user)->post(route('projects.sandbox.activity', $this->project), ['left' => true])->assertOk();

    expect($this->provider->released)->toBe([['e2b-1', true]]);
})->group('SBX-014');

test('coming back after leaving puts the usual pause back at once', function () {
    $this->project->update(['status' => ProjectStatus::Idle]);
    $this->actingAs($this->user)->post(route('projects.sandbox.activity', $this->project));
    $this->actingAs($this->user)->post(route('projects.sandbox.activity', $this->project), ['left' => true]);
    $this->actingAs($this->user)->post(route('projects.sandbox.activity', $this->project));

    expect($this->provider->woken)->toBe(['e2b-1', 'e2b-1']);
})->group('SBX-014');

test('stopping the agent lets its sandbox pause soon', function () {
    app(AgentQueue::class)->stop($this->project);

    expect($this->provider->released)->toBe([['e2b-1', true]]);
})->group('SBX-014');

test('a task\'s run ending in the shared sandbox doesn\'t let it pause while the main chat\'s agent still works', function () {
    config(['sandbox.task_copies' => false]);
    $task = Task::factory()->working()->for($this->project)->create();

    app(AgentQueue::class)->finished($task);

    expect($this->provider->released)->toBe([]);
})->group('SBX-014');

test('someone using it from the app counts as watching, so a run ending then leaves the usual idle time', function () {
    $this->sandbox->markActive();

    app(AgentQueue::class)->finished($this->project);

    expect($this->provider->released)->toBe([['e2b-1', false]])
        ->and($this->provider->wokenBriefly)->toBe([false]);
})->group('SBX-014');

test('a visit through the gateway with no workspace open puts the pause off only briefly, and isn\'t watching', function () {
    $this->sandbox->wake($this->provider, viaGateway: true);

    app(AgentQueue::class)->finished($this->project);

    expect($this->provider->woken)->toBe(['e2b-1'])
        ->and($this->provider->wokenBriefly)->toBe([true])
        ->and($this->provider->released)->toBe([['e2b-1', true]]);
})->group('SBX-014');

test('use puts the pause off at most every 20 seconds', function () {
    $this->sandbox->markActive();
    $this->sandbox->markActive();
    $this->sandbox->wake($this->provider, viaGateway: true);

    expect($this->provider->woken)->toBe(['e2b-1']);

    $this->travel(Sandbox::TOUCH_SECONDS + 1)->seconds();
    $this->sandbox->markActive();

    expect($this->provider->woken)->toBe(['e2b-1', 'e2b-1']);
})->group('SBX-014');

test('the platform running commands in a task\'s copy isn\'t anyone using it', function () {
    $this->project->update(['status' => ProjectStatus::Idle]);
    $this->actingAs($this->user)->post(route('projects.sandbox.activity', $this->project), ['left' => true]);
    $this->provider->woken = [];

    $this->sandbox->fresh()->wake($this->provider, byPlatform: true);
    $this->sandbox->fresh()->wake($this->provider, viaGateway: true);

    expect($this->provider->woken)->toBe([])
        ->and($this->sandbox->fresh()->isWatched())->toBeFalse();
})->group('SBX-014');

test('after the workspace is left, its hidden frames\' requests through the gateway don\'t count as watching', function () {
    $this->project->update(['status' => ProjectStatus::Idle]);
    $this->actingAs($this->user)->post(route('projects.sandbox.activity', $this->project), ['left' => true]);
    $this->provider->woken = [];

    $this->sandbox->fresh()->wake($this->provider, viaGateway: true);
    app(AgentQueue::class)->finished($this->project);

    expect($this->provider->woken)->toBe([])
        ->and($this->provider->released)->toBe([['e2b-1', true], ['e2b-1', true]]);
})->group('SBX-014');

test('once the workspace is back, its frames\' gateway requests put the usual pause off again', function () {
    $this->project->update(['status' => ProjectStatus::Idle]);
    $this->actingAs($this->user)->post(route('projects.sandbox.activity', $this->project), ['left' => true]);
    $this->actingAs($this->user)->post(route('projects.sandbox.activity', $this->project));
    $this->provider->woken = $this->provider->wokenBriefly = [];
    $this->travel(Sandbox::TOUCH_SECONDS + 1)->seconds();

    $this->sandbox->fresh()->wake($this->provider, viaGateway: true);

    expect($this->provider->woken)->toBe(['e2b-1'])
        ->and($this->provider->wokenBriefly)->toBe([false]);
})->group('SBX-014');
