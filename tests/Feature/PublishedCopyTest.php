<?php

use App\Enums\PublishStatus;
use App\Enums\PublishVisibility;
use App\Jobs\ConfirmPublication;
use App\Jobs\PublishProject;
use App\Models\AgentConnection;
use App\Models\Project;
use App\Models\Sandbox;
use App\Models\User;
use App\Sandbox\Agents\AgentQueue;
use App\Sandbox\ExecResult;
use App\Sandbox\Providers\FakeSandboxProvider;
use App\Sandbox\Publishing\FakePublisher;
use App\Sandbox\Publishing\PublishedCopy;
use App\Sandbox\Publishing\Publisher;
use App\Sandbox\Publishing\Publishers;
use App\Sandbox\SandboxProvider;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
    $this->provider = new FakeSandboxProvider;
    app()->instance(SandboxProvider::class, $this->provider);
    $this->publisher = new FakePublisher;
    app()->instance(Publisher::class, $this->publisher);
    $this->queue = $this->mock(AgentQueue::class);

    $this->user = User::factory()->has(AgentConnection::factory())->create();
    $this->project = Project::factory()->for($this->user)->create([
        'publish_status' => PublishStatus::Publishing,
        'publish_visibility' => PublishVisibility::Public,
    ]);
    Sandbox::factory()->for($this->project)->create(['external_id' => 'ctr-1']);

    /** What `published kind` says the app is. */
    $this->kind = 'none';
    $this->provider->execUsing = fn (array $command) => $command === [PublishedCopy::SCRIPT, 'kind']
        ? new ExecResult(0, json_encode(['kind' => $this->kind])."\n")
        : new ExecResult(0, '');

    $this->ran = fn (string $command) => collect($this->provider->executed)
        ->contains(fn ($exec) => ($exec['command'][3] ?? null) === PublishedCopy::SCRIPT && ($exec['command'][4] ?? null) === $command);

    $this->publish = fn () => app()->call([new PublishProject($this->project), 'handle']);
});

test('an app with a server and no production start asks the agent for one, once, and waits for it', function () {
    $this->queue->shouldReceive('send')->once()->with(Mockery::on(fn ($project) => $project->is($this->project)), PublishedCopy::START_REQUEST);

    ($this->publish)();
    ($this->publish)();

    expect($this->project->fresh()->publish_waiting_for)->toBe(ConfirmPublication::WAITING_FOR_START)
        ->and(($this->ran)('serve'))->toBeFalse();
})->group('PUB-005');

test('publishing waits for the production start, then has the copy made and goes live', function () {
    $this->project->update(['publish_waiting_for' => ConfirmPublication::WAITING_FOR_START]);

    (new ConfirmPublication($this->project))->handle(app(Publishers::class));

    Queue::assertPushed(ConfirmPublication::class, fn ($job) => $job->attempt === 2);
    expect($this->project->fresh()->publish_status)->toBe(PublishStatus::Publishing);

    $this->kind = 'server';
    (new ConfirmPublication($this->project, 2))->handle(app(Publishers::class));

    expect($this->project->fresh()->publish_waiting_for)->toBeNull()
        ->and(($this->ran)('serve'))->toBeTrue();
})->group('PUB-005');

test('waiting for the production start eventually gives up and says why', function () {
    $this->project->update(['publish_waiting_for' => ConfirmPublication::WAITING_FOR_START]);

    (new ConfirmPublication($this->project, ConfirmPublication::START_ATTEMPTS))->handle(app(Publishers::class));

    expect($this->project->fresh()->publish_status)->toBe(PublishStatus::Failed)
        ->and($this->project->fresh()->publish_error)->toContain('.onedrop/start');
})->group('PUB-005');

test('an app that can be published has its copy made before the first visitor', function (string $kind) {
    $this->kind = $kind;
    $this->queue->shouldNotReceive('send');

    ($this->publish)();

    expect($this->project->fresh()->publish_waiting_for)->toBeNull()
        ->and(($this->ran)('serve'))->toBeTrue();
})->with(['static', 'server', 'compose', 'files'])->group('PUB-005');

test('unpublishing stops the published copy', function () {
    $this->project->update(['publish_status' => PublishStatus::Live]);

    $this->actingAs($this->user)->delete(route('projects.publication.destroy', $this->project));

    expect(($this->ran)('stop'))->toBeTrue();
})->group('PUB-005');
