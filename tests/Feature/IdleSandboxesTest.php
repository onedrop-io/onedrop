<?php

use App\Enums\PublishStatus;
use App\Enums\PublishTarget;
use App\Enums\SandboxStatus;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\AgentConnection;
use App\Models\Project;
use App\Models\Sandbox;
use App\Models\SandboxMove;
use App\Models\Task;
use App\Models\User;
use App\Sandbox\Gateway;
use App\Sandbox\Providers\FakeSandboxProvider;
use App\Sandbox\SandboxException;
use App\Sandbox\SandboxProvider;
use Carbon\CarbonInterface;

beforeEach(function () {
    $this->freezeSecond();
    // Docker is the configured provider, so its sandboxes don't count as outdated (SBX-005) when a project opens.
    config(['sandbox.provider' => 'docker', 'sandbox.providers.docker.stop_after_minutes' => 5]);

    $this->provider = new FakeSandboxProvider;
    app()->instance(SandboxProvider::class, $this->provider);

    $this->user = User::factory()->has(AgentConnection::factory())->create();
    $this->project = Project::factory()->for($this->user)->create();
    $this->sandbox = Sandbox::factory()->for($this->project)->create([
        'provider' => 'docker',
        'external_id' => 'ctr-1',
        'used_at' => now()->subMinutes(20),
        'last_active_at' => now()->subMinutes(20),
    ]);
});

test('a docker sandbox nobody has used for half a minute, with nothing holding it, is frozen', function () {
    $this->sandbox->forceFill(['used_at' => now()->subSeconds(Sandbox::USE_SECONDS + 1)])->save();

    $this->artisan('sandbox:suspend-idle')->assertSuccessful();

    expect($this->provider->suspended())->toBe(['ctr-1'])
        ->and($this->sandbox->fresh()->suspended_at)->not->toBeNull();
})->group('SBX-007');

test('sandboxes in use, already asleep, or not running are left alone', function (Closure $attributes) {
    $this->sandbox->forceFill($attributes())->save();

    $this->artisan('sandbox:suspend-idle')->assertSuccessful();

    expect($this->provider->deadlines)->toBe([]);
})->with([
    'used in the last half minute' => [fn () => ['used_at' => now()->subSeconds(Sandbox::USE_SECONDS - 5)]],
    'already asleep' => [fn () => ['suspended_at' => now()->subMinutes(10)]],
    'stopped' => [fn () => ['status' => SandboxStatus::Paused]],
    'on a managed provider, which sleeps by itself' => [fn () => ['provider' => 'runtime']],
])->group('SBX-007');

test('an agent run or a platform job holding a sandbox keeps it awake, however long since anyone used it', function (string $reason) {
    $this->sandbox->hold($reason);
    $this->provider->deadlines = [];

    $this->artisan('sandbox:suspend-idle')->assertSuccessful();

    expect($this->provider->deadlines)->toBe([])
        ->and($this->sandbox->fresh()->awakeUntil())->not->toBeNull();
})->with(['agent run' => 'run:main', 'platform job' => 'job:BackupProject'])->group('SBX-007', 'SBX-014');

test('a hold that never ends keeps it awake only until its cap', function () {
    $this->sandbox->holds()->create(['reason' => 'job:Crashed', 'expires_at' => now()->subSecond()]);

    $this->artisan('sandbox:suspend-idle')->assertSuccessful();

    expect($this->provider->suspended())->toBe(['ctr-1'])
        ->and($this->sandbox->holds()->count())->toBe(0);
})->group('SBX-014');

test('an app published from the sandbox over Tailscale keeps it awake, since its visitors never pass the gateway', function () {
    $this->project->update(['publish_status' => PublishStatus::Live, 'publish_target' => PublishTarget::Tailscale]);

    $this->artisan('sandbox:suspend-idle')->assertSuccessful();

    expect($this->provider->deadlines)->toBe([]);
})->group('SBX-007');

test('an app published through the gateway doesn\'t keep it awake: a visit wakes it', function () {
    $this->project->update(['publish_status' => PublishStatus::Live, 'publish_target' => PublishTarget::Domain]);

    $this->artisan('sandbox:suspend-idle')->assertSuccessful();

    expect($this->provider->suspended())->toBe(['ctr-1']);
})->group('SBX-007');

test('an idle task copy is frozen unless its run holds it', function (bool $running, array $suspended) {
    $task = Task::factory()->for($this->project)->create();
    $this->sandbox->forceFill(['used_at' => now()])->save();
    $copy = Sandbox::factory()->for($this->project)->create([
        'task_id' => $task->id,
        'provider' => 'docker',
        'external_id' => 'copy-1',
        'used_at' => now()->subHour(),
    ]);

    if ($running) {
        $copy->hold('run:task-'.$task->id, Sandbox::RUN_SECONDS);
        $this->provider->deadlines = [];
    }

    $this->artisan('sandbox:suspend-idle')->assertSuccessful();

    expect($this->provider->suspended())->toBe($suspended);
})->with([
    'idle task' => [false, ['copy-1']],
    'working task' => [true, []],
])->group('SBX-007');

test('a sandbox asleep for a while is stopped, freeing its memory', function () {
    $this->sandbox->forceFill(['suspended_at' => now()->subMinutes(6)])->save();

    $this->artisan('sandbox:suspend-idle')->assertSuccessful();

    expect($this->provider->paused)->toBe(['ctr-1'])
        ->and($this->sandbox->fresh()->stopped_at)->not->toBeNull();
})->group('SBX-007');

test('an asleep sandbox is not stopped too soon, twice, or while something keeps it awake', function (Closure $attributes, ?Closure $setUp = null) {
    $this->sandbox->forceFill(['suspended_at' => now()->subMinutes(6), ...$attributes()])->save();
    $setUp && $setUp($this->sandbox);

    $this->artisan('sandbox:suspend-idle')->assertSuccessful();

    expect($this->provider->paused)->toBe([]);
})->with([
    'asleep recently' => [fn () => ['suspended_at' => now()->subMinutes(2)]],
    'already stopped' => [fn () => ['stopped_at' => now()->subMinute()]],
    'used since' => [fn () => ['used_at' => now()->subSeconds(Sandbox::USE_SECONDS - 5)]],
    'held by an agent run' => [fn () => [], fn (Sandbox $sandbox) => $sandbox->holds()->create(['reason' => 'run:main', 'expires_at' => now()->addHour()])],
])->group('SBX-007');

test('stopping can be turned off', function () {
    config(['sandbox.providers.docker.stop_after_minutes' => 0]);
    $this->sandbox->forceFill(['suspended_at' => now()->subHour()])->save();

    $this->artisan('sandbox:suspend-idle')->assertSuccessful();

    expect($this->provider->paused)->toBe([]);
})->group('SBX-007');

test('waking a stopped sandbox clears both marks', function () {
    $this->sandbox->forceFill(['suspended_at' => now()->subHour(), 'stopped_at' => now()->subMinutes(30)])->save();

    $this->actingAs($this->user)->post(route('projects.sandbox.activity', $this->project))->assertOk()->assertJson(['woke' => true]);

    $sandbox = $this->sandbox->fresh();
    expect($sandbox->suspended_at)->toBeNull()->and($sandbox->stopped_at)->toBeNull();
})->group('SBX-007');

test('a stopped sandbox is marked awake before it is woken, so a request cut off mid-wake does not leave it running unwatched', function () {
    $this->sandbox->forceFill(['suspended_at' => now()->subHour(), 'stopped_at' => now()->subMinutes(30)])->save();
    $this->provider = new class extends FakeSandboxProvider
    {
        public ?Sandbox $seen = null;

        public function keepAwakeUntil(string $id, ?CarbonInterface $until): bool
        {
            $this->seen = Sandbox::query()->where('external_id', $id)->first();

            return true;
        }
    };
    app()->instance(SandboxProvider::class, $this->provider);

    $this->sandbox->fresh()->used();

    expect($this->provider->seen->suspended_at)->toBeNull()
        ->and($this->provider->seen->stopped_at)->toBeNull();
})->group('SBX-007');

test('a stopped sandbox that fails to wake stays marked stopped', function () {
    $this->sandbox->forceFill(['suspended_at' => now()->subHour(), 'stopped_at' => now()->subMinutes(30)])->save();
    app()->instance(SandboxProvider::class, new class extends FakeSandboxProvider
    {
        public function keepAwakeUntil(string $id, ?CarbonInterface $until): bool
        {
            throw new SandboxException('Docker is not running.');
        }
    });

    expect($this->sandbox->fresh()->used())->toBeFalse();

    $sandbox = $this->sandbox->fresh();
    expect($sandbox->suspended_at)->not->toBeNull()->and($sandbox->stopped_at)->not->toBeNull();
})->group('SBX-007');

test('a sandbox that can\'t be frozen stays marked as running', function () {
    app()->instance(SandboxProvider::class, new class extends FakeSandboxProvider
    {
        public function keepAwakeUntil(string $id, ?CarbonInterface $until): bool
        {
            throw new SandboxException('Docker is not running.');
        }
    });

    $this->artisan('sandbox:suspend-idle')->assertSuccessful();

    expect($this->sandbox->fresh()->suspended_at)->toBeNull();
})->group('SBX-007');

test('a sandbox whose container was removed outside the app is replaced', function () {
    $this->provider->gone = ['ctr-1'];

    $this->artisan('sandbox:suspend-idle')->assertSuccessful();

    expect(SandboxMove::query()->where('sandbox_id', $this->sandbox->id)->value('reason'))->toBe('lost');
})->group('SBX-007', 'SBX-016');

test('opening the project wakes its sleeping sandbox and keeps it awake two minutes more', function () {
    $this->sandbox->forceFill(['suspended_at' => now()->subMinutes(5)])->save();

    $this->actingAs($this->user)->get(route('projects.show', $this->project))->assertOk();

    $sandbox = $this->sandbox->fresh();
    expect($this->provider->woken())->toBe(['ctr-1'])
        ->and($this->provider->deadline('ctr-1')->timestamp)->toBe(now()->addSeconds(Sandbox::USE_SECONDS)->timestamp)
        ->and($sandbox->suspended_at)->toBeNull()
        ->and($sandbox->used_at->isAfter(now()->subMinute()))->toBeTrue();
})->group('SBX-007');

test('the page\'s own reloads don\'t count as using its sandbox, the sandbox\'s included', function (string $only) {
    $this->sandbox->forceFill(['suspended_at' => now()->subMinutes(5)])->save();

    $this->actingAs($this->user)->get(route('projects.show', $this->project), [
        'X-Inertia' => 'true',
        'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()),
        'X-Inertia-Partial-Component' => 'projects/show',
        'X-Inertia-Partial-Data' => $only,
    ])->assertOk();

    expect($this->provider->deadlines)->toBe([])
        ->and($this->sandbox->fresh()->suspended_at)->not->toBeNull()
        ->and($this->sandbox->fresh()->used_at->isBefore(now()->subMinutes(19)))->toBeTrue();
})->with([
    'the sidebar' => 'sidebarProjects,openProject',
    'polling while the agent works' => 'project,sandbox,messages',
])->group('SBX-007', 'LIVE-001');

test('a load from a tab nobody is looking at doesn\'t count as using it', function () {
    $this->sandbox->forceFill(['suspended_at' => now()->subMinutes(5)])->save();

    $this->actingAs($this->user)->get(route('projects.show', $this->project), ['X-Onedrop-Unseen' => '1'])->assertOk();

    expect($this->provider->deadlines)->toBe([])->and($this->sandbox->fresh()->suspended_at)->not->toBeNull();
})->group('SBX-007', 'SBX-014');

test('using the open workspace keeps its sandbox awake and wakes it if it slept', function () {
    $this->sandbox->forceFill(['suspended_at' => now()])->save();

    $this->actingAs($this->user)->post(route('projects.sandbox.activity', $this->project))->assertOk()->assertJson(['woke' => true]);

    $sandbox = $this->sandbox->fresh();
    expect($this->provider->woken())->toBe(['ctr-1'])
        ->and($sandbox->suspended_at)->toBeNull()
        ->and($sandbox->used_at->isAfter(now()->subMinute()))->toBeTrue();
})->group('SBX-007');

test('a docker container stopped outside the app starts again when its project is opened, on its new ports', function () {
    $this->provider = new class extends FakeSandboxProvider
    {
        public bool $wakes = true;

        public function previewUrl(string $id, int $port): ?string
        {
            return "http://127.0.0.1:4{$port}";
        }
    };
    app()->instance(SandboxProvider::class, $this->provider);
    $this->sandbox->forceFill(['preview_url' => 'http://127.0.0.1:33457'])->save();

    $this->actingAs($this->user)->get(route('projects.show', $this->project))->assertOk();

    expect($this->provider->woken())->toBe(['ctr-1'])
        ->and($this->sandbox->fresh()->preview_url)->toBe('http://127.0.0.1:4'.config('sandbox.proxy_port'));
})->group('SBX-007');

test('using a workspace whose sandbox is awake says it didn\'t need waking, so the preview isn\'t reloaded', function () {
    $this->sandbox->forceFill(['used_at' => now()->subSeconds(Sandbox::USE_SECONDS - 5)])->save();

    $this->actingAs($this->user)->post(route('projects.sandbox.activity', $this->project))->assertOk()->assertJson(['woke' => false]);
})->group('SBX-007');

test('a docker container stopped outside the app counts as woken, so the preview reloads', function () {
    $this->provider->wakes = true;

    $this->actingAs($this->user)->post(route('projects.sandbox.activity', $this->project))->assertOk()->assertJson(['woke' => true]);
})->group('SBX-007');

test('a person\'s use moves the deadline at most every 30 seconds', function () {
    $this->actingAs($this->user)->post(route('projects.sandbox.activity', $this->project));
    $this->actingAs($this->user)->post(route('projects.sandbox.activity', $this->project));
    $this->travel(Sandbox::USE_EVERY_SECONDS + 1)->seconds();
    $this->actingAs($this->user)->post(route('projects.sandbox.activity', $this->project));

    expect($this->provider->woken())->toBe(['ctr-1', 'ctr-1']);
})->group('SBX-007');

test('using a task\'s workspace wakes the task\'s own copy', function () {
    $task = Task::factory()->for($this->project)->create();
    Sandbox::factory()->for($this->project)->create(['task_id' => $task->id, 'external_id' => 'copy-1', 'suspended_at' => now()]);

    $this->actingAs($this->user)->post(route('projects.sandbox.activity', $this->project), ['task' => $task->id])->assertJson(['woke' => true]);

    expect($this->provider->woken())->toBe(['copy-1']);
})->group('SBX-007');

test('only people who can see the project can keep its sandbox awake', function () {
    $this->actingAs(User::factory()->has(AgentConnection::factory())->create())->post(route('projects.sandbox.activity', $this->project))->assertForbidden();

    expect($this->sandbox->fresh()->used_at->isBefore(now()->subMinutes(15)))->toBeTrue();
})->group('SBX-007');

test('the gateway wakes a sleeping sandbox before sending someone to it', function () {
    config(['sandbox.gateway_domain' => 'onedrop.example.com']);
    $this->sandbox->forceFill(['suspended_at' => now(), 'preview_url' => 'http://127.0.0.1:32800'])->save();
    $host = "preview-{$this->sandbox->id}.onedrop.example.com";
    $pass = app(Gateway::class)->pass($this->user->id, app(Gateway::class)->parse($host));

    $this->withHeaders(['X-Forwarded-Host' => $host])->withCookie(Gateway::COOKIE, $pass)
        ->get(route('sandbox-gateway.authorize'))
        ->assertOk();

    expect($this->provider->woken())->toBe(['ctr-1'])
        ->and($this->sandbox->fresh()->suspended_at)->toBeNull()
        ->and($this->sandbox->fresh()->used_at->isAfter(now()->subMinute()))->toBeTrue();
})->group('SBX-007');
