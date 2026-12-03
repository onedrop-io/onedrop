<?php

use App\Models\AgentConnection;
use App\Models\User;
use App\Sandbox\Agents\AgentRunner;
use App\Sandbox\Agents\FakeAgentRunner;
use App\Sandbox\ExecResult;
use App\Sandbox\ProjectIcons;
use App\Sandbox\Providers\FakeSandboxProvider;
use App\Sandbox\SandboxProvider;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\Scenarios\TestedApp;
use Illuminate\Support\Facades\Storage;

/*
 * The docs' screenshots of building an app (FIXTURE-002): the home screen, connecting an AI, and the workspace's
 * Tools, Requirements, Tests and Demo. `composer docs:screenshots` runs these with DOCS_SCREENSHOTS=1.
 */

beforeEach(function () {
    config(['sandbox.task_copies' => false]);
    app()->instance(SandboxProvider::class, new FakeSandboxProvider);
    app()->instance(AgentRunner::class, new FakeAgentRunner);

    $this->seed(DatabaseSeeder::class);
    $this->dev = User::where('email', 'dev@example.com')->sole();
    AgentConnection::factory()->for($this->dev)->create();
    $this->actingAs($this->dev);
});

/**
 * What the Plant Pal scenario's sandbox holds: its .onedrop/REQ.md, its browser tests' last run (one failing) and,
 * with $storyboard, a demo storyboard that hasn't been rendered yet.
 */
function fakeTestedSandbox(bool $storyboard = false): void
{
    $requirements = <<<'MD'
        # Requirements

        ## Plants

        Each plant has a name, a photo and how often it needs water.

        ### REQ-001: Add a plant
        - User should be able to add a plant with its name, photo and watering schedule.
        - User should see an error when the name is missing.

        ### REQ-002: Watering reminders
        - User should see which plants need water today.
        - User should be able to mark a plant as watered.
        - User should be able to snooze a reminder until tomorrow.

        ### Decisions
        - **2026-11-28: Reminders come by email, not push notifications.** Most plants are watered at home, and email needs no app install.
        - **2026-12-02: Snoozing moves a reminder one day only.** Longer trips are rare; no custom dates, to keep it one tap.

        ## Sharing

        ### REQ-003: Share with a housemate
        - User should be able to invite a housemate to water the same plants.

        ### Decisions
        - **2026-11-30: A housemate can water and snooze, but not delete plants.** Deleting a plant also deletes its history.
        MD;

    $result = fn (string $status, string $slug, int $duration, ?string $error = null) => [
        'status' => $status, 'duration' => $duration, 'error' => $error,
        'video' => ".onedrop/tests/runs/20261203090000/{$slug}/video.webm", 'trace' => ".onedrop/tests/runs/20261203090000/{$slug}/trace.zip",
        'run' => '20261203090000', 'ran_at' => now()->subMinutes(6)->toIso8601String(),
    ];
    $tests = [
        'running' => false, 'started_at' => null, 'finished_at' => null, 'error' => null,
        'tests' => [
            ['id' => 't1', 'file' => 'tests/e2e/plants.spec.ts', 'line' => 4, 'title' => 'Plants › User should be able to add a plant', 'tags' => ['REQ-001'], 'result' => $result('passed', 'add', 2140)],
            ['id' => 't2', 'file' => 'tests/e2e/plants.spec.ts', 'line' => 18, 'title' => 'Plants › User should see an error when the name is missing', 'tags' => ['REQ-001'], 'result' => $result('passed', 'name-missing', 980)],
            ['id' => 't3', 'file' => 'tests/e2e/reminders.spec.ts', 'line' => 5, 'title' => 'Reminders › User should be able to mark a plant as watered', 'tags' => ['REQ-002'], 'result' => $result('passed', 'watered', 1760)],
            ['id' => 't4', 'file' => 'tests/e2e/reminders.spec.ts', 'line' => 21, 'title' => 'Reminders › User should be able to snooze a reminder', 'tags' => ['REQ-002'], 'result' => $result('failed', 'snooze', 5310, "Error: expect(locator).toBeVisible() failed\n\nLocator: getByRole('button', { name: 'Snooze' })\nExpected: visible\nReceived: hidden")],
            ['id' => 't5', 'file' => 'tests/e2e/sharing.spec.ts', 'line' => 3, 'title' => 'Sharing › User should be able to invite a housemate', 'tags' => ['REQ-003'], 'result' => $result('passed', 'invite', 2480)],
        ],
    ];
    $demo = [
        'running' => false, 'phase' => null, 'progress' => 0, 'started_at' => null, 'finished_at' => null, 'error' => null,
        'video' => $storyboard ? ['path' => '.onedrop/demo/demo.mp4', 'size' => 12000, 'rendered_at' => now()->subMinutes(3)->toIso8601String(), 'duration_ms' => 42000, 'scenes' => 3] : null,
        'storyboard' => $storyboard ? [
            'title' => 'Plant Pal',
            'tagline' => 'Never forget to water a plant again',
            'accent' => '#16a34a',
            'scenes' => [
                ['file' => 'tests/e2e/plants.spec.ts', 'title' => 'Plants › User should be able to add a plant', 'caption' => 'Add your plants in seconds'],
                ['file' => 'tests/e2e/reminders.spec.ts', 'title' => 'Reminders › User should be able to mark a plant as watered', 'caption' => 'See what needs water today'],
                ['file' => 'tests/e2e/sharing.spec.ts', 'title' => 'Sharing › User should be able to invite a housemate', 'caption' => 'Share the watering with a housemate'],
            ],
        ] : null,
        'storyboard_error' => null,
    ];

    $provider = new FakeSandboxProvider;
    $files = "d app\nd database\nd public\nd resources\nd routes\nd tests\nf .env.example\nf artisan\nf composer.json\nf package.json\nf playwright.config.ts\nf README.md\nf vite.config.ts\n";

    $provider->execUsing = fn (array $command) => match (true) {
        $command[0] === 'find' => new ExecResult(0, $files),
        $command[0] === 'base64' => new ExecResult(0, base64_encode(file_get_contents(__DIR__.'/fixtures/'.(str_ends_with(end($command), '.mp4') ? 'plant-pal-demo.mp4' : 'plant-pal-test.webm')))),
        $command === ['test', '-f', '/workspace/.onedrop/REQ.md'] => new ExecResult(0, ''),
        $command[0] === 'head' && end($command) === '/workspace/.onedrop/REQ.md' => new ExecResult(0, $requirements),
        ($command[1] ?? null) === '/opt/onedrop/tests.mjs' => new ExecResult(0, json_encode($tests)),
        ($command[1] ?? null) === '/opt/onedrop/demo.mjs' => new ExecResult(0, json_encode($demo)),
        default => new ExecResult(0, ''),
    };
    app()->instance(SandboxProvider::class, $provider);
}

/**
 * The page again with the files panel closed, so a wide tab gets the room.
 */
function withoutFilesPanel(mixed $page, string $url): mixed
{
    $page->script("localStorage.setItem('onedrop.files-open', 'false')");

    return $page->navigate($url);
}

test('the home screen asks what to build first', function () {
    visitForDocs(orgPath(), 'home-start', fn ($page) => $page
        ->assertSee('Dev, what are we working on today?')
        ->fill('#composer-prompt', 'An app that reminds me when to water each of my houseplants, with a photo of each one.')
        ->assertNoJavaScriptErrors());
})->group('FIXTURE-002', 'PRJ-001');

test('connecting an AI starts with picking the one you use', function () {
    $this->dev->agentConnections()->delete();

    visitForDocs('/onboarding/ai', 'ai-onboarding', fn ($page) => $page
        ->assertSee('Which AI do you use?')
        ->assertVisible('@choose-claude')
        ->assertVisible('@choose-codex')
        ->assertVisible('@choose-ollama')
        ->assertNoJavaScriptErrors());
})->group('FIXTURE-002', 'AI-001');

test('the workspace opens on its Tools tab, next to the chat', function () {
    $project = (new TestedApp)->load($this->dev);
    fakeTestedSandbox();

    visitForDocs("/projects/{$project->id}", 'workspace-tools', fn ($page) => $page
        ->click('@tab-tools')
        ->assertSeeIn('@tool-publishing', 'Publishing')
        ->assertSeeIn('@tool-icon', 'App Icon')
        ->assertSeeIn('@files-panel', 'playwright.config.ts')
        ->assertSee('Snooze')
        ->assertNoJavaScriptErrors());
})->group('FIXTURE-001', 'FIXTURE-002', 'PRJ-002', 'TOOL-001');

test('the Requirements tab lists what was asked for and why, with how each one\'s tests did', function () {
    $project = (new TestedApp)->load($this->dev);
    fakeTestedSandbox();

    visitForDocs("/projects/{$project->id}?tab=requirements", 'requirements', fn ($page) => $page
        ->assertSeeIn('@requirements-content', 'REQ-001: Add a plant')
        ->assertSeeIn('@requirements-content', 'Reminders come by email, not push notifications.')
        ->assertSeeIn('@requirement-tests-REQ-001', 'pass')
        ->assertSeeIn('@requirement-tests-REQ-002', 'failing')
        ->assertAttribute('@requirements-toggle', 'aria-checked', 'true')
        ->assertNoJavaScriptErrors());
})->group('FIXTURE-001', 'FIXTURE-002', 'REQ-001', 'TEST-003');

test('the Tests tab groups the tests by requirement and shows why one failed', function () {
    $project = (new TestedApp)->load($this->dev);
    fakeTestedSandbox();

    visitForDocs("/projects/{$project->id}?tab=tests", 'tests', fn ($page) => withoutFilesPanel($page, "/projects/{$project->id}?tab=tests")
        ->assertSeeIn('@tests-summary', '4 passed · 1 failed')
        ->assertSeeIn('@tests-group-REQ-002', 'REQ-002 · Watering reminders')
        ->assertSeeIn('@test-detail', 'snooze a reminder')
        ->assertSeeIn('@test-error', 'toBeVisible() failed')
        ->assertVisible('@test-video')
        ->assertNoJavaScriptErrors());
})->group('FIXTURE-001', 'FIXTURE-002', 'TEST-001');

test('Tools → Demo shows the storyboard made from the tests', function () {
    $project = (new TestedApp)->load($this->dev);
    fakeTestedSandbox(storyboard: true);

    visitForDocs("/projects/{$project->id}?tool=demo", 'demo', fn ($page) => withoutFilesPanel($page, "/projects/{$project->id}?tool=demo")
        ->assertVisible('@demo-video')
        ->assertSeeIn('@demo-video-info', '0:42 · 3 scenes')
        ->assertValue('@demo-tagline', 'Never forget to water a plant again')
        ->assertValue('@demo-caption-0', 'Add your plants in seconds')
        ->assertValue('@demo-caption-2', 'Share the watering with a housemate')
        ->assertNoJavaScriptErrors());
})->group('FIXTURE-001', 'FIXTURE-002', 'DEMO-001');

test('Tools → App Icon shows the icon the sidebar uses too', function () {
    Storage::fake(ProjectIcons::disk());
    $project = (new TestedApp)->load($this->dev);
    fakeTestedSandbox();
    $icon = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64"><rect width="64" height="64" rx="14" fill="#16a34a"/><path d="M32 50V30" stroke="#fff" stroke-width="4" stroke-linecap="round"/><path d="M32 32c0-9 6-15 16-16 0 10-6 16-16 16z" fill="#fff"/><path d="M32 38c0-7-5-12-13-13 0 8 5 13 13 13z" fill="#dcfce7"/></svg>';
    Storage::disk(ProjectIcons::disk())->put("project-icons/{$project->id}/icon.svg", $icon);
    $project->update(['icon_path' => "project-icons/{$project->id}/icon.svg", 'icon_mime' => 'image/svg+xml', 'icon_hash' => hash('sha256', $icon)]);

    visitForDocs("/projects/{$project->id}?tool=icon", 'app-icon', fn ($page) => withoutFilesPanel($page, "/projects/{$project->id}?tool=icon")
        ->assertSeeIn('@icon-panel-status', "Your app's icon")
        ->assertVisible('@icon-panel-image')
        ->assertVisible('@sidebar-project-icon')
        ->assertNoJavaScriptErrors());
})->group('FIXTURE-001', 'FIXTURE-002', 'PRJ-007');
