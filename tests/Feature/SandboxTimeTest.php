<?php

use App\Models\Project;
use App\Models\Sandbox;
use App\Models\SandboxSession;
use App\Models\Task;
use App\Models\User;
use App\Sandbox\SandboxTime;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Queue::fake();
    $this->user = User::factory()->create();
    $this->project = Project::factory()->for($this->user)->create();
    $this->sandbox = Sandbox::factory()->for($this->project)->create(['provider' => 'runtime']);
});

test('activity within the idle wait extends one stretch; activity after it starts another', function () {
    $this->freezeTime();
    $start = now()->toImmutable();

    $this->sandbox->markActive();
    $this->travel(30)->seconds();
    $this->sandbox->markActive();

    expect(SandboxSession::query()->sole()->only(['user_id', 'organization_id', 'project_id', 'task_id', 'sandbox_id', 'provider']))->toBe([
        'user_id' => $this->user->id,
        'organization_id' => $this->project->organization_id,
        'project_id' => $this->project->id,
        'task_id' => null,
        'sandbox_id' => $this->sandbox->id,
        'provider' => 'runtime',
    ])->and(SandboxSession::query()->sole()->ended_at->toIso8601String())->toBe($start->addSeconds(90)->toIso8601String());

    // Runtime pauses a minute after the last activity: the next use is a new stretch.
    $this->travel(5)->minutes();
    $this->sandbox->markActive();

    expect(SandboxSession::query()->count())->toBe(2);
})->group('USAGE-002');

test('a task copy is recorded against its task and project', function () {
    $task = Task::factory()->for($this->project)->create();
    $copy = Sandbox::factory()->create(['task_id' => $task->id, 'project_id' => $this->project->id, 'provider' => 'runtime']);

    app(SandboxTime::class)->record($copy);

    expect(SandboxSession::query()->sole()->only(['project_id', 'task_id']))->toBe(['project_id' => $this->project->id, 'task_id' => $task->id]);
})->group('USAGE-002');

test("a sandbox on a person's own computer isn't counted", function () {
    $this->sandbox->forceFill(['provider' => 'device'])->save();

    app(SandboxTime::class)->record($this->sandbox);

    expect(SandboxSession::query()->count())->toBe(0);
})->group('USAGE-002');

test('the idle wait follows each provider', function () {
    $time = app(SandboxTime::class);

    expect($time->idleSeconds('runtime'))->toBe(60)
        ->and($time->idleSeconds('e2b'))->toBe(Sandbox::USE_SECONDS)
        ->and($time->idleSeconds('docker'))->toBe(Sandbox::USE_SECONDS)
        ->and($time->idleSeconds('blaxel'))->toBe(15);
})->group('USAGE-002');

test('the usage page shows sandbox time per project, clipped to the range, deleted projects kept', function () {
    $this->travelTo(now()->setTime(12, 45));
    $other = Project::factory()->for($this->user)->create(['name' => 'Other']);
    $gone = Project::factory()->for($this->user)->create();

    SandboxSession::factory()->create(['user_id' => $this->user->id, 'project_id' => $this->project->id, 'started_at' => now()->subHours(5), 'ended_at' => now()->subHours(2)]);
    SandboxSession::factory()->create(['user_id' => $this->user->id, 'project_id' => $other->id, 'started_at' => now()->subMinutes(30), 'ended_at' => now()->addMinute()]);
    SandboxSession::factory()->create(['user_id' => $this->user->id, 'project_id' => $gone->id, 'started_at' => now()->subHours(25), 'ended_at' => now()->subHours(23)]);
    // Someone else's project.
    SandboxSession::factory()->create(['started_at' => now()->subHour(), 'ended_at' => now()]);
    $gone->delete();

    $this->actingAs($this->user)->get(route('usage.index', ['range' => '24h']))
        ->assertInertia(fn (Assert $page) => $page
            ->component('usage/index')
            // The past day starts at 13:00 yesterday: 45 minutes of the deleted project's two hours are in it, and a
            // stretch still going counts up to now.
            ->where('sandboxes.seconds', 3 * 3600 + 45 * 60 + 30 * 60)
            ->where('sandboxes.projects.0.name', $this->project->name)
            ->where('sandboxes.projects.0.seconds', 3 * 3600)
            ->where('sandboxes.projects.1.name', 'Deleted project')
            ->where('sandboxes.projects.1.seconds', 45 * 60)
            ->where('sandboxes.projects.2.name', 'Other')
            ->where('sandboxes.projects.2.seconds', 30 * 60));
})->group('USAGE-002');
