<?php

use App\Models\AgentConnection;
use App\Models\Project;
use App\Models\Sandbox;
use App\Models\User;
use App\Sandbox\Providers\FakeSandboxProvider;
use App\Sandbox\SandboxProvider;

/**
 * Count the workspace's activity pings from now on, in window.__pings.
 */
function countPings(mixed $page): void
{
    $page->script("window.__pings = 0; const realFetch = window.fetch; window.fetch = (url, ...rest) => { if (String(url).includes('/sandbox/activity')) { window.__pings++; } return realFetch(url, ...rest); }");
}

test('the preview reloads when the open workspace wakes its sandbox', function () {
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

    // It falls asleep with the tab still visible and nobody using the page: only the workspace's own ping wakes it.
    $sandbox->forceFill(['suspended_at' => now()])->save();
    $provider->wakes = true;

    $page->wait(22);

    expect($page->script("document.querySelector('[data-test=preview-frame]').dataset.stale ?? null"))->toBeNull();
    expect($sandbox->fresh()->suspended_at)->toBeNull();
})->group('SBX-007');

test('a visible workspace nobody touches for a minute stops keeping its sandbox awake, and using it wakes it', function () {
    app()->instance(SandboxProvider::class, $provider = new FakeSandboxProvider);
    $user = User::factory()->has(AgentConnection::factory())->create();
    $project = Project::factory()->for($user)->create();
    $sandbox = Sandbox::factory()->for($project)->create(['external_id' => 'ctr']);
    $this->actingAs($user);

    $page = visit("/projects/{$project->id}")->assertPresent('@tab-preview');
    countPings($page);

    // Over a minute passes with the window left open: no more pings, so it sleeps two minutes after the last (SBX-014).
    $page->script('const realNow = Date.now; Date.now = () => realNow() + 2 * 60_000');
    $sandbox->forceFill(['suspended_at' => now()])->save();
    $provider->wakes = true;

    $page->wait(22);

    expect($page->script('window.__pings'))->toBe(0)
        ->and($sandbox->fresh()->suspended_at)->not->toBeNull();

    $page->click('@tab-preview')->wait(2);

    expect($sandbox->fresh()->suspended_at)->toBeNull();
})->group('SBX-007', 'SBX-014');

test('hiding or closing the workspace stops its pings and tells the server nothing: the sandbox sleeps two minutes after the last use', function (string $leave) {
    app()->instance(SandboxProvider::class, $provider = new FakeSandboxProvider);
    $user = User::factory()->has(AgentConnection::factory())->create();
    $project = Project::factory()->for($user)->create();
    Sandbox::factory()->for($project)->create(['provider' => 'e2b', 'external_id' => 'e2b-1']);
    $this->actingAs($user);

    $page = visit("/projects/{$project->id}")->assertPresent('@tab-preview');
    countPings($page);
    $provider->deadlines = [];

    $page->script($leave);
    $page->wait(1);

    expect($page->script('window.__pings'))->toBe(0)
        ->and($provider->deadlines)->toBe([]);
})->with([
    'hidden' => "Object.defineProperty(document, 'visibilityState', { value: 'hidden', configurable: true }); document.dispatchEvent(new Event('visibilitychange'))",
    'closed' => "window.dispatchEvent(new PageTransitionEvent('pagehide'))",
])->group('SBX-014');

test('a workspace away long enough for its sandbox to pause unloads the preview, and brings it back on return', function () {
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

    // The 50 seconds away pass at once.
    $page->script('const realTimeout = window.setTimeout; window.setTimeout = (run, ms, ...args) => realTimeout(run, ms === 50_000 ? 50 : ms, ...args)');
    $page->script("Object.defineProperty(document, 'visibilityState', { value: 'hidden', configurable: true }); document.dispatchEvent(new Event('visibilitychange'))");
    $page->wait(1);
    $page->assertMissing('@preview-frame');

    $page->script("Object.defineProperty(document, 'visibilityState', { value: 'visible', configurable: true }); document.dispatchEvent(new Event('visibilitychange'))");
    $page->assertPresent('@preview-frame');
})->group('SBX-014');

test('a workspace away long enough for its sandbox to pause unloads its Shell, and brings the same session back', function () {
    $user = User::factory()->has(AgentConnection::factory())->create();
    $project = Project::factory()->for($user)->create();
    Sandbox::factory()->for($project)->create(['preview_url' => null, 'shell_url' => 'about:blank']);
    $this->actingAs($user);

    $page = visit("/projects/{$project->id}")
        ->click('@tab-shell')
        ->assertPresent('@shell-frame');
    $src = $page->script("document.querySelector('[data-test=shell-frame]').getAttribute('src')");

    $page->script('const realTimeout = window.setTimeout; window.setTimeout = (run, ms, ...args) => realTimeout(run, ms === 50_000 ? 50 : ms, ...args)');
    $page->script("Object.defineProperty(document, 'visibilityState', { value: 'hidden', configurable: true }); document.dispatchEvent(new Event('visibilitychange'))");
    $page->wait(1);
    $page->assertMissing('@shell-frame');

    $page->script("Object.defineProperty(document, 'visibilityState', { value: 'visible', configurable: true }); document.dispatchEvent(new Event('visibilitychange'))");
    $page->assertPresent('@shell-frame');

    expect($page->script("document.querySelector('[data-test=shell-frame]').getAttribute('src')"))->toBe($src);
})->group('SBX-014');

test('moving the mouse over a workspace left untouched brings its preview back at once', function () {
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

    // Left untouched past the cutoff, then the 50 seconds away, all at once.
    $page->script('const realTimeout = window.setTimeout; window.setTimeout = (run, ms, ...args) => realTimeout(run, ms === 50_000 ? 50 : ms, ...args)');
    $page->script('const realNow = Date.now; Date.now = () => realNow() + 2 * 60_000');
    $page->wait(22);
    $page->assertMissing('@preview-frame');

    $page->script("document.dispatchEvent(new PointerEvent('pointermove'))");
    $page->assertPresent('@preview-frame');
})->group('SBX-014');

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

    // Someone typing in the preview: the frame reports it, so it pings and the minute starts over.
    $page->script('const realNow = Date.now; window.__skew = 0; Date.now = () => realNow() + window.__skew');
    $page->script("document.querySelector('[data-test=preview-frame]').focus()");
    $page->script("window.__skew = 2 * 60_000; window.dispatchEvent(new MessageEvent('message', { data: { onedrop: 'activity' }, source: document.querySelector('[data-test=preview-frame]').contentWindow }))");
    $page->wait(22);

    $pings = $page->script('window.__pings');
    expect($pings)->toBeGreaterThan(0);

    // Then the frame stays focused but nobody touches anything: the pings stop, so the sandbox sleeps.
    $page->script('window.__skew = 4 * 60_000');
    $page->wait(22);

    expect($page->script('window.__pings'))->toBe($pings);
})->group('SBX-007', 'SBX-014');
