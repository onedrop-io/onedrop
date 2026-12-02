<?php

use App\Enums\SandboxStatus;
use App\Jobs\CreateSandbox;
use App\Models\AgentConnection;
use App\Models\Project;
use App\Models\Sandbox;
use App\Models\User;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    $this->user = User::factory()->has(AgentConnection::factory())->create();
    $this->project = Project::factory()->for($this->user)->create();
});

test('a sandbox that failed to start can be tried again', function () {
    Queue::fake();
    $sandbox = Sandbox::factory()->for($this->project)->create(['status' => SandboxStatus::Failed, 'external_id' => null, 'error' => 'The sandbox image has no finished build.']);

    $this->actingAs($this->user)
        ->post(route('projects.sandbox.retry', $this->project))
        ->assertRedirect();

    expect($sandbox->fresh())
        ->status->toBe(SandboxStatus::Creating)
        ->error->toBeNull();

    Queue::assertPushed(CreateSandbox::class, fn (CreateSandbox $job) => $job->project->is($this->project) && $job->task === null);
})->group('SBX-001');

test('trying again leaves a sandbox that did not fail alone', function () {
    Queue::fake();
    $sandbox = Sandbox::factory()->for($this->project)->create(['status' => SandboxStatus::Running]);

    $this->actingAs($this->user)->post(route('projects.sandbox.retry', $this->project))->assertRedirect();

    expect($sandbox->fresh()->status)->toBe(SandboxStatus::Running);
    Queue::assertNothingPushed();
})->group('SBX-001');

test('only someone who can change the project can try again', function () {
    Queue::fake();
    Sandbox::factory()->for($this->project)->create(['status' => SandboxStatus::Failed]);

    $this->actingAs(User::factory()->has(AgentConnection::factory())->create())
        ->post(route('projects.sandbox.retry', $this->project))
        ->assertForbidden();

    Queue::assertNothingPushed();
})->group('SBX-001');

test('the retried sandbox starts and runs', function () {
    $sandbox = Sandbox::factory()->for($this->project)->create(['status' => SandboxStatus::Failed, 'external_id' => null, 'error' => 'boom']);

    $this->actingAs($this->user)->post(route('projects.sandbox.retry', $this->project));

    expect($sandbox->fresh())
        ->status->toBe(SandboxStatus::Running)
        ->external_id->not->toBeNull();
})->group('SBX-001');
