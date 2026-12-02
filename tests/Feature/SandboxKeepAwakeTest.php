<?php

use App\Models\AgentConnection;
use App\Models\Project;
use App\Models\Sandbox;
use App\Models\User;
use App\Sandbox\Providers\FakeSandboxProvider;
use App\Sandbox\SandboxProvider;

beforeEach(function () {
    $this->freezeSecond();
    app()->instance(SandboxProvider::class, $this->provider = new FakeSandboxProvider);
    $this->user = User::factory()->has(AgentConnection::factory())->create();
    $this->project = Project::factory()->for($this->user)->create();
    $this->sandbox = Sandbox::factory()->for($this->project)->create(['used_at' => now()->subHour()]);
});

test('someone watching can keep the sandbox awake for an hour, never longer', function () {
    $this->actingAs($this->user)
        ->postJson(route('projects.sandbox.keep-awake', $this->project))
        ->assertOk()
        ->assertJson(['until' => now()->addHour()->toIso8601String()]);

    expect($this->sandbox->awakeUntil()->equalTo(now()->addHour()))->toBeTrue();

    // Asking again starts the hour over; it doesn't add another.
    $this->travel(20)->minutes();
    $this->actingAs($this->user)->postJson(route('projects.sandbox.keep-awake', $this->project))->assertOk();

    expect($this->sandbox->awakeUntil()->equalTo(now()->addHour()))->toBeTrue()
        ->and($this->sandbox->holds()->count())->toBe(1);

    // Then the usual rule again.
    $this->travel(61)->minutes();

    expect($this->sandbox->awakeUntil())->toBeNull();
})->group('SBX-018');

test('letting it sleep again ends the hour at once', function () {
    $this->sandbox->hold(Sandbox::KEPT_AWAKE, Sandbox::KEEP_AWAKE_SECONDS);

    $this->actingAs($this->user)
        ->deleteJson(route('projects.sandbox.keep-awake.destroy', $this->project))
        ->assertOk()
        ->assertJson(['until' => null]);

    expect($this->sandbox->awakeUntil())->toBeNull()
        ->and($this->provider->deadlines)->toContain(['id' => $this->sandbox->external_id, 'until' => null]);
})->group('SBX-018');

test("a task's own copy is kept awake, not the project's sandbox", function () {
    $task = $this->project->tasks()->create(['title' => 'Copy']);
    $copy = Sandbox::factory()->for($this->project)->create(['task_id' => $task->id, 'used_at' => now()->subHour()]);

    $this->actingAs($this->user)->postJson(route('projects.sandbox.keep-awake', $this->project), ['task' => $task->id])->assertOk();

    expect($copy->keptAwakeUntil())->not->toBeNull()
        ->and($this->sandbox->keptAwakeUntil())->toBeNull();
})->group('SBX-018');

test('the workspace shows until when it is kept awake', function () {
    $this->sandbox->hold(Sandbox::KEPT_AWAKE, Sandbox::KEEP_AWAKE_SECONDS);

    $this->actingAs($this->user)->get(route('projects.show', $this->project))
        ->assertInertia(fn ($page) => $page->where('sandbox.kept_awake_until', now()->addHour()->toIso8601String()));
})->group('SBX-018');

test('people who cannot see the project cannot keep its sandbox awake', function () {
    $this->actingAs(User::factory()->has(AgentConnection::factory())->create())
        ->postJson(route('projects.sandbox.keep-awake', $this->project))
        ->assertForbidden();

    expect($this->sandbox->keptAwakeUntil())->toBeNull();
})->group('SBX-018');
