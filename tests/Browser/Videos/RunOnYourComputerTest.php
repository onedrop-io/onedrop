<?php

use App\Jobs\MoveSandbox;
use App\Models\AgentConnection;
use App\Models\User;
use App\Sandbox\ExecResult;
use App\Sandbox\Gateway;
use App\Sandbox\Providers\FakeSandboxProvider;
use App\Sandbox\SandboxProvider;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\Scenarios\DeskBooking;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Tests\Browser\Videos\Film;

/*
 * The fourth recipe's video (RECIPE-005, VIDEO-001), for developers: OneDrop Desktop, and a project running in your
 * own computer's Docker.
 *
 * Storyboard. One idea: the same project, now on your own computer, with everything a browser can't reach.
 *   1. "OneDrop, as an app on your computer"            The desktop app's window: the project, its chat and preview.
 *   2. "Move a project onto your own computer"          Tools → This computer → Run it on this computer: the sandbox
 *                                                       image downloads, and it runs in Docker.
 *   3. "Its database, right on localhost"               Forward Postgres to localhost:5432.
 *   4. "Open it with your own tools"                    psql in a terminal, on localhost:5432.
 *   5. "It reaches your network, and costs nothing"     The panel: your network directly, your editor.
 *
 * The page runs in a browser with a stand-in for the desktop app's bridge (window.onedropDesktop, as
 * tests/Browser/ComputerPanelTest.php does) whose requests carry a desktop sign-in's token, so the server sees the
 * desktop app; moving the sandbox (MoveSandbox) is faked. The project is the `desks` scenario's (FIXTURE-001).
 * `composer videos:record` runs this; `composer videos:render run-it-on-your-computer` makes the video.
 */

/**
 * The desktop app's bridge, on this computer: Docker is running, the sandbox image downloads the first time, and forwards
 * listen at once. %s is the desktop sign-in's id, %s its token.
 */
const FILM_DESKTOP = <<<'JS'
(() => {
    const listeners = new Set();
    const forwards = [];
    const changed = () => listeners.forEach((listener) => listener());
    let docker = { state: 'ready', detail: 'Docker Desktop 4.44', progress: null, hasImage: false };

    // The desktop app sends its token with its requests; only the panel's own here, so the page keeps its session.
    const fetch = window.fetch.bind(window);
    window.fetch = (input, init = {}) => {
        const url = new URL(typeof input === 'string' ? input : input.url, location.href);

        if (url.origin === location.origin && /\/projects\/\d+\/(computer|network|device)$/.test(url.pathname)) {
            init = { ...init, credentials: 'omit', headers: { ...(init.headers || {}), Authorization: 'Bearer %s' } };
        }

        return fetch(input, init);
    };

    window.onedropDesktop = {
        version: 'film',
        device: { id: %s, name: 'MacBook Pro' },
        forwards: {
            list: async () => forwards.slice(),
            start: async (projectId, remotePort) => {
                const forward = { projectId, remotePort, localPort: remotePort, state: 'listening', error: null };
                forwards.push(forward);
                changed();
                return forward;
            },
            stop: async () => {},
        },
        editor: { configured: async () => true, open: async () => {} },
        network: {
            status: async () => ({ sharing: false, state: 'off', error: null }),
            setSharing: async () => ({ sharing: false, state: 'off', error: null }),
        },
        docker: {
            status: async () => docker,
            // The image arrives over a few seconds, as the panel shows it.
            prepare: () => new Promise((resolve) => {
                let progress = 0;
                const tick = () => {
                    progress = Math.min(1, progress + 0.17);
                    docker = { ...docker, state: progress < 1 ? 'pulling' : 'ready', progress: progress < 1 ? progress : null, hasImage: progress >= 1 };
                    changed();
                    progress < 1 ? setTimeout(tick, 550) : resolve(docker);
                };
                tick();
            }),
        },
        devices: { status: async () => ({ available: true, state: 'connected', error: null }) },
        onChange: (listener) => {
            listeners.add(listener);
            return () => listeners.delete(listener);
        },
    };
})()
JS;

beforeEach(function () {
    // Projects can run on computers where the gateway is on Cloudflare (DeviceSandboxProvider::available).
    config(['sandbox.gateway_secret' => 'film-secret', 'sandbox.gateway_domain' => 'onedrop.dev']);
    Queue::fake([MoveSandbox::class]);

    $provider = new FakeSandboxProvider;
    // What's listening in the sandbox, for the panel's suggestions: the app and its Postgres.
    $provider->execUsing = fn () => new ExecResult(0, json_encode([
        ['address' => '0.0.0.0', 'port' => 8081, 'process' => 'node'],
        ['address' => '127.0.0.1', 'port' => 5432, 'process' => 'postgres'],
    ]));
    app()->instance(SandboxProvider::class, $provider);
    app()->bind(Gateway::class, fn () => new Gateway(null));
    Route::get('/film-app/desk-booking', fn () => file_get_contents(__DIR__.'/fixtures/desk-booking.html'));
    Route::get('/film-app/terminal', fn () => file_get_contents(__DIR__.'/fixtures/terminal-psql.html'));

    $this->seed(DatabaseSeeder::class);
    $this->dev = User::where('email', 'dev@example.com')->sole();
    AgentConnection::factory()->for($this->dev)->create();
    $this->actingAs($this->dev);
});

test('run it on your computer', function () {
    $film = new Film('run-it-on-your-computer', 'Run it on your computer', 'with OneDrop Desktop');
    $film->audience = 'for developers';

    $project = (new DeskBooking)->load($this->dev);
    $project->sandbox->update(['preview_url' => url('/film-app/desk-booking')]);
    // The desktop app's sign-in on this computer (DESK-001): its id names the computer a project runs on.
    $signIn = $this->dev->createToken('MacBook Pro');
    $film->standIns = [parse_url(url('/'), PHP_URL_HOST).':'.parse_url(url('/'), PHP_URL_PORT) => "preview-{$project->id}.onedrop.dev", '/film-app/desk-booking' => ''];

    $page = visit(orgPath());
    $page->script("localStorage.setItem('onedrop.desktop-app-offer-dismissed', '1'); localStorage.setItem('onedrop.files-open', 'false');");
    $page = $page->resize(1440, 810)->navigate("/projects/{$project->id}")->assertSee('Desk Booking');
    $page->script(sprintf(FILM_DESKTOP, $signIn->plainTextToken, $signIn->accessToken->getKey()));
    $page->wait(1.5);

    $film->scene('OneDrop, as an app on your computer', 'Desktop', 'app', 'OneDrop')
        ->shot($page, 2200)
        ->click($page, '@tab-tools', 900)
        ->click($page, '@tool-computer', 1600, fn ($page) => $page->click('@tool-computer')->assertVisible('@computer-where'));

    $film->scene('Move a project onto your own computer', 'Move', 'app', 'OneDrop')
        ->click($page, '@computer-move-here', 300, fn ($page) => $page->script("document.querySelector('[data-test=\"computer-move-here\"]').click()"));

    // The sandbox image downloads, then the project moves into Docker.
    foreach (range(1, 6) as $tick) {
        $page->wait(0.55);
        $film->shot($page, 450);
    }

    $page->assertSeeIn('@computer-where', 'On this computer (MacBook Pro), in Docker.');
    expect($project->fresh()->device_id)->toBe($signIn->accessToken->getKey());
    Queue::assertPushed(MoveSandbox::class);
    $film->shot($page, 2600);

    $film->scene('Its database, right on localhost', 'Ports', 'app', 'OneDrop')
        ->click($page, '@computer-forward-5432', 2200, fn ($page) => $page->click('@computer-forward-5432')
            ->assertSeeIn('@computer-forward', 'localhost:5432'));

    $terminal = visit('/film-app/terminal')->resize(1440, 810)->assertSee('psql');
    $film->scene('Open it with your own tools', 'Tools', 'app', 'Terminal')->shot($terminal, 900);

    foreach ([2, 4, 11, 13] as $lines) {
        $terminal->script("window.show({$lines})");
        $film->shot($terminal, $lines === 13 ? 3200 : 900);
    }

    $page->script("document.querySelector('[data-test=\"computer-network\"]').scrollIntoView({ block: 'center' })");
    $page->assertSeeIn('@computer-network', 'reaches your network directly');
    $page->wait(0.5);
    $film->scene('It reaches your network, and costs nothing to run', 'Network', 'app', 'OneDrop')
        ->shot($page, 4800);

    $film->save();
})->group('VIDEO-001', 'RECIPE-005');
