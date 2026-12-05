<?php

use App\Models\AgentConnection;
use App\Models\Project;
use App\Models\Sandbox;
use App\Models\User;
use App\Sandbox\Providers\FakeSandboxProvider;
use App\Sandbox\SandboxProvider;

// The workspace pings every second instead of every 10 (EVERY_MS in use-sandbox-activity.ts), so a tick is a moment.
beforeEach(fn () => config(['testing.timer_scale' => 0.1]));

/**
 * One ping's turn, and a little more.
 */
const PING_SECONDS = 1.5;

/**
 * Wait until a check passes, up to a few seconds.
 */
function eventually(mixed $page, Closure $check, float $seconds = 5): mixed
{
    $deadline = microtime(true) + $seconds;

    while (! ($result = $check()) && microtime(true) < $deadline) {
        $page->wait(0.1);
    }

    return $result;
}

/**
 * Count the workspace's activity pings from now on, in window.__pings.
 */
function countPings(mixed $page): void
{
    $page->script("window.__pings = 0; const realFetch = window.fetch; window.fetch = (url, ...rest) => { if (String(url).includes('/sandbox/activity')) { window.__pings++; } return realFetch(url, ...rest); }");
}

test("waking the sandbox keeps the preview's page as it was; one its dev server reloaded onto the asleep notice reloads", function () {
    // Waking a container may move its ports, so its addresses are read again.
    $provider = new class extends FakeSandboxProvider
    {
        public function previewUrl(string $id, int $port): ?string
        {
            return "http://127.0.0.1:{$port}/";
        }
    };
    app()->instance(SandboxProvider::class, $provider);
    $user = User::factory()->has(AgentConnection::factory())->create();
    $project = Project::factory()->for($user)->create();
    $sandbox = Sandbox::factory()->for($project)->create(['external_id' => 'ctr', 'preview_url' => 'http://127.0.0.1:'.config('sandbox.proxy_port').'/']);
    $this->actingAs($user);

    $page = visit("/projects/{$project->id}")
        ->click('@tab-preview')
        ->assertPresent('@preview-frame');
    $page->script("document.querySelector('[data-test=preview-frame]').dataset.stale = 'yes'");

    // It falls asleep with the tab still visible and the page in use: the workspace's own ping wakes it.
    $sandbox->forceFill(['suspended_at' => now()])->save();
    $provider->wakes = true;

    $page->script("document.dispatchEvent(new PointerEvent('pointerdown'))");

    expect(eventually($page, fn () => $sandbox->fresh()->suspended_at === null))->toBeTrue()
        ->and($page->script("document.querySelector('[data-test=preview-frame]').dataset.stale ?? null"))->toBe('yes');

    // Its page says the sandbox was asleep (the gateway's notice): it reloads, now the sandbox is awake.
    $page->script("window.dispatchEvent(new MessageEvent('message', { data: { onedrop: 'asleep' }, source: document.querySelector('[data-test=preview-frame]').contentWindow }))");

    expect(eventually($page, fn () => $page->script("document.querySelector('[data-test=preview-frame]').dataset.stale ?? null") === null))->toBeTrue();
})->group('SBX-007');

test('a visible workspace nobody touches for half a minute stops keeping its sandbox awake, and using it wakes it', function () {
    app()->instance(SandboxProvider::class, $provider = new FakeSandboxProvider);
    $user = User::factory()->has(AgentConnection::factory())->create();
    $project = Project::factory()->for($user)->create();
    $sandbox = Sandbox::factory()->for($project)->create(['external_id' => 'ctr']);
    $this->actingAs($user);

    $page = visit("/projects/{$project->id}")->assertPresent('@tab-preview');
    countPings($page);

    // Over half a minute passes with the window left open: no more pings, so it sleeps half a minute after the last (SBX-014).
    $page->script('const realNow = Date.now; Date.now = () => realNow() + 2 * 60_000');
    $sandbox->forceFill(['suspended_at' => now()])->save();
    $provider->wakes = true;

    $page->wait(PING_SECONDS);

    expect($page->script('window.__pings'))->toBe(0)
        ->and($sandbox->fresh()->suspended_at)->not->toBeNull();

    $page->click('@tab-preview');

    expect(eventually($page, fn () => $sandbox->fresh()->suspended_at === null))->toBeTrue();
})->group('SBX-007', 'SBX-014');

test('hiding or closing the workspace stops its pings and tells the server nothing: the sandbox sleeps half a minute after the last use', function (string $leave) {
    app()->instance(SandboxProvider::class, $provider = new FakeSandboxProvider);
    $user = User::factory()->has(AgentConnection::factory())->create();
    $project = Project::factory()->for($user)->create();
    Sandbox::factory()->for($project)->create(['provider' => 'e2b', 'external_id' => 'e2b-1']);
    $this->actingAs($user);

    $page = visit("/projects/{$project->id}")->assertPresent('@tab-preview');
    countPings($page);
    $provider->deadlines = [];

    $page->script($leave);
    $page->wait(PING_SECONDS);

    expect($page->script('window.__pings'))->toBe(0)
        ->and($provider->deadlines)->toBe([]);
})->with([
    'hidden' => "Object.defineProperty(document, 'visibilityState', { value: 'hidden', configurable: true }); document.dispatchEvent(new Event('visibilitychange'))",
    'closed' => "window.dispatchEvent(new PageTransitionEvent('pagehide'))",
])->group('SBX-014');

test('a workspace left alone keeps its preview and Shell as they are, since their own traffic never wakes the sandbox', function () {
    $provider = new class extends FakeSandboxProvider
    {
        public function previewUrl(string $id, int $port): ?string
        {
            return "http://127.0.0.1:{$port}/";
        }
    };
    app()->instance(SandboxProvider::class, $provider);
    $user = User::factory()->has(AgentConnection::factory())->create();
    $project = Project::factory()->for($user)->create();
    Sandbox::factory()->for($project)->create(['external_id' => 'ctr', 'preview_url' => 'http://127.0.0.1:'.config('sandbox.proxy_port').'/', 'shell_url' => 'about:blank']);
    $this->actingAs($user);

    $page = visit("/projects/{$project->id}")
        ->click('@tab-preview')
        ->assertPresent('@preview-frame')
        ->click('@tab-shell')
        ->assertPresent('@shell-frame');
    $page->script("document.querySelector('[data-test=preview-frame]').dataset.kept = 'yes'; document.querySelector('[data-test=shell-frame]').dataset.kept = 'yes'");

    // Hidden, then untouched far past the cutoff.
    $page->script("Object.defineProperty(document, 'visibilityState', { value: 'hidden', configurable: true }); document.dispatchEvent(new Event('visibilitychange'))");
    $page->script('const realNow = Date.now; Date.now = () => realNow() + 10 * 60_000');
    $page->wait(PING_SECONDS);

    expect($page->script("document.querySelector('[data-test=preview-frame]')?.dataset.kept ?? null"))->toBe('yes')
        ->and($page->script("document.querySelector('[data-test=shell-frame]')?.dataset.kept ?? null"))->toBe('yes');
})->group('SBX-007');

test('a focused preview with no input lets its sandbox sleep, and input reported from inside it keeps it awake', function () {
    $provider = new class extends FakeSandboxProvider
    {
        public function previewUrl(string $id, int $port): ?string
        {
            return "http://127.0.0.1:{$port}/";
        }
    };
    app()->instance(SandboxProvider::class, $provider);
    $user = User::factory()->has(AgentConnection::factory())->create();
    $project = Project::factory()->for($user)->create();
    Sandbox::factory()->for($project)->create(['external_id' => 'ctr', 'preview_url' => 'http://127.0.0.1:'.config('sandbox.proxy_port').'/']);
    $this->actingAs($user);

    $page = visit("/projects/{$project->id}")
        ->click('@tab-preview')
        ->assertPresent('@preview-frame');

    countPings($page);

    // Someone typing in the preview: the frame reports it, so it pings and the half minute starts over.
    $page->script('const realNow = Date.now; window.__skew = 0; Date.now = () => realNow() + window.__skew');
    $page->script("document.querySelector('[data-test=preview-frame]').focus()");
    $page->script("window.__skew = 2 * 60_000; window.dispatchEvent(new MessageEvent('message', { data: { onedrop: 'activity' }, source: document.querySelector('[data-test=preview-frame]').contentWindow }))");

    $pings = eventually($page, fn () => $page->script('window.__pings'));
    expect($pings)->toBeGreaterThan(0);

    // Then the frame stays focused but nobody touches anything: the pings stop, so the sandbox sleeps.
    $page->script('window.__skew = 4 * 60_000');
    $page->wait(PING_SECONDS);
    $pings = $page->script('window.__pings');
    $page->wait(PING_SECONDS);

    expect($page->script('window.__pings'))->toBe($pings);
})->group('SBX-007', 'SBX-014');

test('a workspace left untouched says its sandbox is going to sleep, and can keep it awake for an hour', function () {
    app()->instance(SandboxProvider::class, new FakeSandboxProvider);
    $user = User::factory()->has(AgentConnection::factory())->create();
    $project = Project::factory()->for($user)->create();
    $sandbox = Sandbox::factory()->for($project)->create(['external_id' => 'ctr']);
    $this->actingAs($user);

    $page = visit("/projects/{$project->id}")->assertPresent('@tab-preview')->assertMissing('@sleep-notice');

    // Untouched past the cutoff: at the next ping's turn it says so instead of pinging.
    $page->script('const realNow = Date.now; Date.now = () => realNow() + 2 * 60_000');
    $page->assertPresent('@sleep-notice');

    $page->click('@keep-awake')
        ->assertPresent('@kept-awake')
        ->assertMissing('@sleep-notice');

    expect($sandbox->fresh()->keptAwakeUntil())->not->toBeNull();

    $page->click('@let-sleep')->assertMissing('@kept-awake');

    expect($sandbox->fresh()->keptAwakeUntil())->toBeNull();
})->group('SBX-018');
