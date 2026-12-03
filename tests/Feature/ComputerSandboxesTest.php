<?php

use App\Enums\OldSandboxStatus;
use App\Enums\SandboxMovePhase;
use App\Enums\SandboxStatus;
use App\Jobs\DestroySandbox;
use App\Models\AgentConnection;
use App\Models\Project;
use App\Models\Sandbox;
use App\Models\SandboxMove;
use App\Models\User;
use App\Sandbox\Providers\DeviceSandboxProvider;
use App\Sandbox\SandboxProvider;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->freezeSecond();
    config(['sandbox.gateway_domain' => 'onedrop.example.com', 'sandbox.gateway_secret' => 'the-secret', 'sandbox.providers.device.stop_after_minutes' => 5]);

    $this->owner = User::factory()->has(AgentConnection::factory())->create();
    $this->computer = $this->owner->createToken('Ada’s MacBook', ['desktop'])->accessToken->id;
    $this->devices = new DeviceSandboxProvider([
        ...config('sandbox.providers.device'),
        'gateway_domain' => config('sandbox.gateway_domain'),
        'gateway_secret' => config('sandbox.gateway_secret'),
    ]);
    app()->instance(SandboxProvider::class, $this->devices);

    $this->project = Project::factory()->for($this->owner)->create(['device_id' => $this->computer]);
    $this->sandbox = Sandbox::factory()->for($this->project)->create([
        'status' => SandboxStatus::Running,
        'provider' => 'device',
        'external_id' => "{$this->computer}:onedrop-project-1-main",
        'used_at' => now()->subMinutes(20),
    ]);
});

/**
 * The computer's answer to `list`: containers and how long ago Docker made them.
 *
 * @param  array<string, int>  $minutesAgo  container name => minutes since it was made
 */
function computerLists(array $minutesAgo): array
{
    return ['containers' => collect($minutesAgo)->map(fn (int $minutes, string $name) => [
        'name' => $name,
        'created' => now()->subMinutes($minutes)->setTimezone('America/Chicago')->format('Y-m-d H:i:s O T'),
    ])->values()->all()];
}

/**
 * The relay's calls to this computer, by operation.
 *
 * @return list<array{operation: string, body: array<string, mixed>}>
 */
function computerCalls(): array
{
    return Http::recorded()
        ->map(fn (array $pair) => ['operation' => basename(parse_url($pair[0]->url(), PHP_URL_PATH)), 'body' => $pair[0]->data()])
        ->values()
        ->all();
}

test('a sandbox on a computer sleeps when nobody uses it, like a hosted one', function () {
    expect($this->sandbox->awakeUntil())->toBeNull()
        ->and($this->sandbox->isAwake())->toBeFalse();

    $this->sandbox->forceFill(['used_at' => now()])->save();

    expect($this->sandbox->fresh()->isAwake())->toBeTrue();
})->group('DESK-010', 'SBX-007');

test('waking a sandbox on a computer tells the desktop app how many seconds it stays awake, and when to stop it after', function () {
    Http::fake(['*/rpc/wake' => Http::response(['woke' => true])]);

    $woke = $this->devices->keepAwakeUntil($this->sandbox->external_id, now()->addSeconds(30));

    expect($woke)->toBeTrue();
    Http::assertSent(fn (HttpRequest $request) => str_ends_with($request->url(), "/devices/{$this->computer}/rpc/wake")
        && $request['id'] === 'onedrop-project-1-main'
        && $request['seconds'] === 30
        && $request['stop_after'] === 300);
})->group('DESK-010', 'SBX-007');

test('putting a sandbox on a computer to sleep freezes it now', function () {
    Http::fake(['*/rpc/suspend' => Http::response([])]);

    expect($this->devices->keepAwakeUntil($this->sandbox->external_id, null))->toBeFalse();

    Http::assertSent(fn (HttpRequest $request) => str_ends_with($request->url(), '/rpc/suspend')
        && $request['id'] === 'onedrop-project-1-main' && $request['stop_after'] === 300);
})->group('DESK-010', 'SBX-007');

test('using the workspace of a sandbox whose time was up says it woke, so its Shell and preview load again', function () {
    // The desktop app hadn't frozen it yet: the gateway had still called it asleep.
    Http::fake(['*/rpc/wake' => Http::response(['woke' => false])]);

    $this->actingAs($this->owner)->post(route('projects.sandbox.activity', $this->project))->assertOk()->assertJson(['woke' => true]);

    expect($this->sandbox->fresh()->isAwake())->toBeTrue();
    Http::assertSent(fn (HttpRequest $request) => str_ends_with($request->url(), '/rpc/wake') && $request['seconds'] === Sandbox::USE_SECONDS);
})->group('DESK-010', 'SBX-007');

test('the sweep removes containers on a computer that nothing names any more', function () {
    Http::fake([
        '*/rpc/list' => Http::response(computerLists([
            'onedrop-project-1-main' => 600,
            // Its task was deleted while the app was closed.
            'onedrop-project-1-task-16-orphan' => 600,
        ])),
        '*/rpc/*' => Http::response([]),
    ]);

    $this->artisan('sandbox:sweep-computers')->assertSuccessful();

    $destroyed = collect(computerCalls())->where('operation', 'destroy')->pluck('body.id')->all();
    expect($destroyed)->toBe(['onedrop-project-1-task-16-orphan']);
})->group('DESK-010');

test('the sweep keeps containers a move still needs, and ones made in the last hour', function () {
    $new = SandboxMove::query()->create(['project_id' => $this->project->id, 'sandbox_id' => $this->sandbox->id, 'reason' => 'computer', 'keep_files' => true, 'phase' => SandboxMovePhase::Restoring, 'to_provider' => 'device', 'to_external_id' => "{$this->computer}:onedrop-project-1-moving"]);
    SandboxMove::query()->create(['project_id' => $this->project->id, 'sandbox_id' => $this->sandbox->id, 'reason' => 'update', 'keep_files' => true, 'phase' => SandboxMovePhase::Done, 'from_provider' => 'device', 'from_external_id' => "{$this->computer}:onedrop-project-1-waiting", 'old_status' => OldSandboxStatus::Waiting, 'finished_at' => now()]);
    Http::fake([
        '*/rpc/list' => Http::response(computerLists([
            'onedrop-project-1-main' => 600,
            'onedrop-project-1-moving' => 90,
            'onedrop-project-1-waiting' => 600,
            'onedrop-project-1-just-made' => 10,
        ])),
        '*/rpc/*' => Http::response([]),
    ]);

    $this->artisan('sandbox:sweep-computers')->assertSuccessful();

    expect(collect(computerCalls())->where('operation', 'destroy')->all())->toBe([])
        ->and($new->fresh()->to_external_id)->toEndWith('moving');
})->group('DESK-010');

test('the sweep hands each sandbox on the computer its deadline again, so one a restarted app forgot still sleeps', function () {
    $others = collect(['onedrop-project-1-task-1-a', 'onedrop-project-1-task-2-b'])->map(fn (string $name) => Sandbox::factory()->for($this->project)->create([
        'status' => SandboxStatus::Running,
        'provider' => 'device',
        'external_id' => "{$this->computer}:{$name}",
        'used_at' => now()->subMinutes(20),
    ]));
    Http::fake([
        '*/rpc/list' => Http::response(computerLists(['onedrop-project-1-main' => 600, 'onedrop-project-1-task-1-a' => 600, 'onedrop-project-1-task-2-b' => 600])),
        '*/rpc/*' => Http::response([]),
    ]);

    $this->artisan('sandbox:sweep-computers')->assertSuccessful();

    // Every one of them, not just the first.
    expect(collect(computerCalls())->where('operation', 'suspend')->pluck('body.id')->sort()->values()->all())
        ->toBe(['onedrop-project-1-main', 'onedrop-project-1-task-1-a', 'onedrop-project-1-task-2-b'])
        ->and($others)->toHaveCount(2);
})->group('DESK-010', 'SBX-007');

test('the sweep skips a computer whose app is closed, or too old to list its containers', function (int $status, array $body) {
    Http::fake(['*/rpc/*' => Http::response($body, $status)]);

    $this->artisan('sandbox:sweep-computers')->assertSuccessful();

    expect(collect(computerCalls())->pluck('operation')->all())->toBe(['list']);
})->with([
    'closed' => [503, ['error' => 'offline']],
    'too old' => [404, ['message' => 'No such call: list']],
])->group('DESK-010');

test('the sweep never touches another sign-in\'s containers, or a sign-in that isn\'t a desktop app\'s', function () {
    $this->owner->createToken('API');
    Http::fake([
        '*/rpc/list' => Http::response(computerLists(['onedrop-project-1-main' => 600])),
        '*/rpc/*' => Http::response([]),
    ]);

    $this->artisan('sandbox:sweep-computers')->assertSuccessful();

    expect(collect(Http::recorded())->map(fn (array $pair) => $pair[0]->url())->filter(fn (string $url) => ! str_contains($url, "/devices/{$this->computer}/"))->all())->toBe([]);
})->group('DESK-010');

test('removing a sandbox on a computer whose app is closed is left to the sweep, not failed', function () {
    Http::fake(['*' => Http::response(['error' => 'offline'], 503)]);

    (new DestroySandbox("{$this->computer}:onedrop-project-1-main", 'device'))->handle($this->devices);

    Http::assertSentCount(1);
})->group('DESK-010');

test('when docker made a container is read the way docker ps prints it', function () {
    expect(DeviceSandboxProvider::createdAt('2026-12-02 13:34:59 -0600 CST')?->utc()->toIso8601String())->toBe('2026-12-02T19:34:59+00:00')
        ->and(DeviceSandboxProvider::createdAt('yesterday'))->toBeNull();
})->group('DESK-010');
