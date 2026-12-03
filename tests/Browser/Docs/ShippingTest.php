<?php

use App\Jobs\CheckProjectDomain;
use App\Models\AgentConnection;
use App\Models\Project;
use App\Models\User;
use App\Sandbox\Agents\AgentRunner;
use App\Sandbox\Agents\FakeAgentRunner;
use App\Sandbox\Domains\DomainDns;
use App\Sandbox\ExecResult;
use App\Sandbox\Gateway;
use App\Sandbox\Providers\FakeSandboxProvider;
use App\Sandbox\Publishing\DomainPublisher;
use App\Sandbox\Publishing\FakePublisher;
use App\Sandbox\Publishing\Publisher;
use App\Sandbox\SandboxProvider;
use App\Sandbox\SandboxSkills;
use App\Sandbox\ShareCards;
use App\Sandbox\SkillDocument;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\Scenarios\BakerySite;
use Database\Seeders\Scenarios\HikingLog;
use Database\Seeders\Scenarios\HostedApp;
use Database\Seeders\Scenarios\SkillLibrary;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

/*
 * The docs' pictures of shipping an app (FIXTURE-002): Source Control, pull requests, Agent Skills, publishing, custom
 * domains, hosting and the share page, each from its scenario (FIXTURE-001).
 */

beforeEach(function () {
    // An install on a domain, without a GitHub App (whatever the local .env has).
    config(['sandbox.task_copies' => false, 'sandbox.gateway_domain' => 'onedrop.example.com', 'services.github_app' => []]);
    app()->instance(SandboxProvider::class, new FakeSandboxProvider);
    app()->instance(AgentRunner::class, new FakeAgentRunner);
    app()->instance(Publisher::class, new FakePublisher);

    $this->seed(DatabaseSeeder::class);
    $this->dev = User::where('email', 'dev@example.com')->sole();
    AgentConnection::factory()->for($this->dev)->create();
    $this->actingAs($this->dev);
});

afterEach(function () {
    if (isset($this->workspace)) {
        File::deleteDirectory($this->workspace);
    }
});

/**
 * The hiking log's workspace as a real repository the sandbox's git tool (docker/sandbox/git.php) reads: three commits,
 * then the agent's turn adding an elevation chart, saved as a checkpoint and left for the user to commit.
 */
function docsHikingLogRepository(object $test): void
{
    $test->workspace = sys_get_temp_dir().'/onedrop-docs-hiking-'.uniqid();
    $sandbox = base_path('docker/sandbox');
    $git = fn (string $command) => Process::path($test->workspace)->env(['GIT_CONFIG_GLOBAL' => '/dev/null'])->run($command)->throw();
    $write = function (array $files) use ($test) {
        foreach ($files as $path => $contents) {
            File::ensureDirectoryExists(dirname("{$test->workspace}/{$path}"));
            File::put("{$test->workspace}/{$path}", $contents);
        }
    };
    $commit = fn (string $message) => $git("git add . && git -c user.name='Dev User' -c user.email=dev@example.com commit -q -m ".escapeshellarg($message));

    File::ensureDirectoryExists($test->workspace);
    $git('git init -q -b main');
    $write([
        'package.json' => "{\n  \"name\": \"hiking-log\",\n  \"private\": true,\n  \"dependencies\": {\n    \"react\": \"^19.1.0\",\n    \"react-dom\": \"^19.1.0\"\n  }\n}\n",
        'src/App.tsx' => "import { trails } from './data/trails';\nimport { TrailCard } from './components/TrailCard';\n\nexport function App() {\n    return (\n        <main className=\"trails\">\n            <h1>Hiking Log</h1>\n            {trails.map((trail) => (\n                <TrailCard key={trail.id} trail={trail} />\n            ))}\n        </main>\n    );\n}\n",
        'src/data/trails.ts' => "export const trails = [\n    { id: 1, name: 'Mount Tam Loop', miles: 7.4, photo: '/photos/tam.jpg' },\n    { id: 2, name: 'Lands End', miles: 3.4, photo: '/photos/lands-end.jpg' },\n];\n",
    ]);
    $commit('Start a hiking log');
    $write(['src/components/TrailCard.tsx' => "import type { Trail } from '../types';\n\nexport function TrailCard({ trail }: { trail: Trail }) {\n    return (\n        <article className=\"trail-card\">\n            <img src={trail.photo} alt=\"\" />\n            <h2>{trail.name}</h2>\n            <p className=\"distance\">{trail.miles} miles</p>\n        </article>\n    );\n}\n"]);
    $commit('Show each trail as a card with its photo');
    $write(['src/types.ts' => "export type Trail = {\n    id: number;\n    name: string;\n    miles: number;\n    photo: string;\n};\n"]);
    $commit('Add a Trail type');

    $write([
        'package.json' => "{\n  \"name\": \"hiking-log\",\n  \"private\": true,\n  \"dependencies\": {\n    \"react\": \"^19.1.0\",\n    \"react-dom\": \"^19.1.0\",\n    \"recharts\": \"^2.15.0\"\n  }\n}\n",
        'src/components/TrailCard.tsx' => "import type { Trail } from '../types';\nimport { ElevationChart } from './ElevationChart';\n\nexport function TrailCard({ trail }: { trail: Trail }) {\n    const highest = Math.max(...trail.elevation.map((point) => point.feet));\n\n    return (\n        <article className=\"trail-card\">\n            <img src={trail.photo} alt=\"\" />\n            <h2>{trail.name}</h2>\n            <p className=\"distance\">{trail.miles} miles · {highest} ft at the top</p>\n            <ElevationChart points={trail.elevation} />\n        </article>\n    );\n}\n",
        'src/components/ElevationChart.tsx' => "import { Area, AreaChart, ResponsiveContainer, XAxis, YAxis } from 'recharts';\n\nexport function ElevationChart({ points }: { points: { mile: number; feet: number }[] }) {\n    return (\n        <ResponsiveContainer width=\"100%\" height={120}>\n            <AreaChart data={points}>\n                <XAxis dataKey=\"mile\" unit=\" mi\" />\n                <YAxis dataKey=\"feet\" unit=\" ft\" width={56} />\n                <Area dataKey=\"feet\" stroke=\"#15803d\" fill=\"#bbf7d0\" />\n            </AreaChart>\n        </ResponsiveContainer>\n    );\n}\n",
        'src/types.ts' => "export type Trail = {\n    id: number;\n    name: string;\n    miles: number;\n    photo: string;\n    elevation: { mile: number; feet: number }[];\n};\n",
    ]);
    Process::path($test->workspace)
        ->env(['ONEDROP_WORKSPACE' => $test->workspace, 'ONEDROP_COMMIT_TURNS' => '0'])
        ->input('Add an elevation chart to each trail.')
        ->run(["{$sandbox}/checkpoint"])
        ->throw();

    $provider = new FakeSandboxProvider;
    $provider->execUsing = function (array $command, array $env) use ($test, $sandbox) {
        if (! isset($env['APP_GIT_REQUEST'])) {
            return new ExecResult(0, '');
        }

        $result = Process::env([
            'APP_WORKSPACE' => $test->workspace,
            'APP_CHECKPOINT' => "{$sandbox}/checkpoint",
            'APP_GIT_REQUEST' => $env['APP_GIT_REQUEST'],
            'GIT_CONFIG_GLOBAL' => '/dev/null',
        ])->run(['php', "{$sandbox}/git.php"]);

        return new ExecResult(0, $result->output());
    };
    app()->instance(SandboxProvider::class, $provider);
}

/**
 * Hosting set up on Fly.io, with somewhere to keep releases (HOST-001).
 */
function docsHosting(): void
{
    config([
        'hosting.providers.fly.enabled' => true,
        'hosting.providers.fly.api_token' => 'fly-token',
        'sandbox.snapshot_disk' => 'releases',
        'filesystems.disks.releases' => ['driver' => 's3'],
    ]);
    Storage::fake('releases');
}

/**
 * The workspace without its files panel (the fake sandbox has no files to list), the chat at the given width.
 */
function docsWorkspace(mixed $page, string $url, int $chatWidth = 448): mixed
{
    $page->script("localStorage.setItem('onedrop.files-open', 'false'); localStorage.setItem('onedrop.chat-width', '{$chatWidth}');");

    return $page->navigate($url);
}

/**
 * The bakery site itself, as its sandbox would serve it, at /docs-app/corner-bakery; returns the page showing it.
 */
function docsBakeryApp(): mixed
{
    Route::get('/docs-app/corner-bakery', fn () => <<<'HTML'
        <!doctype html>
        <html><head><meta charset="utf-8"><title>Corner Bakery</title>
        <style>
            body { margin: 0; font-family: Georgia, serif; background: #fdf8f1; color: #3b2a1a; }
            .banner { background: #7c2d12; color: #fff7ed; text-align: center; padding: 10px; font: 600 15px system-ui, sans-serif; }
            header { display: flex; justify-content: space-between; align-items: center; padding: 28px 64px; }
            header h1 { margin: 0; font-size: 34px; letter-spacing: .5px; }
            nav a { margin-left: 28px; color: #7c2d12; font: 500 16px system-ui, sans-serif; text-decoration: none; }
            .hero { margin: 0 64px; padding: 56px; border-radius: 24px; background: linear-gradient(120deg, #fde7c8, #f9d3a5); }
            .hero h2 { margin: 0 0 12px; font-size: 46px; }
            .hero p { margin: 0 0 28px; font: 18px system-ui, sans-serif; color: #6b4a2b; }
            .button { display: inline-block; padding: 14px 26px; border-radius: 999px; background: #7c2d12; color: #fff7ed; font: 600 16px system-ui, sans-serif; }
            .bake { display: grid; grid-template-columns: repeat(4, 1fr); gap: 24px; margin: 40px 64px; }
            .item { background: #fff; border-radius: 18px; padding: 18px; box-shadow: 0 1px 3px rgba(60, 30, 10, .12); }
            .loaf { height: 120px; border-radius: 14px; margin-bottom: 14px; }
            .item h3 { margin: 0 0 6px; font-size: 20px; }
            .item p { margin: 0; font: 15px system-ui, sans-serif; color: #6b4a2b; }
            .sold { color: #b91c1c !important; font-weight: 600; }
        </style></head>
        <body>
            <div class="banner">Holiday hours: closed Dec 25–26</div>
            <header><h1>Corner Bakery</h1><nav><a href="#">Today's bake</a><a href="#">Pre-order</a><a href="#">Hours</a></nav></header>
            <section class="hero"><h2>Baked this morning, around the corner.</h2><p>Sourdough, croissants and seasonal pastries. Pre-order by 8pm for pickup tomorrow.</p><span class="button">Pre-order for pickup</span></section>
            <section class="bake">
                <div class="item"><div class="loaf" style="background: radial-gradient(circle at 40% 40%, #e0a96d, #a0612b)"></div><h3>Country sourdough</h3><p>$9 · 12 left</p></div>
                <div class="item"><div class="loaf" style="background: radial-gradient(circle at 40% 40%, #f6cf7f, #c98a2e)"></div><h3>Butter croissant</h3><p>$4.50 · 30 left</p></div>
                <div class="item"><div class="loaf" style="background: radial-gradient(circle at 40% 40%, #c98a5a, #6b3a1c)"></div><h3>Rye with caraway</h3><p class="sold">Sold out</p></div>
                <div class="item"><div class="loaf" style="background: radial-gradient(circle at 40% 40%, #f3b6a0, #c2563a)"></div><h3>Pear galette</h3><p>$6 · 8 left</p></div>
            </section>
        </body></html>
        HTML);

    return visit('/docs-app/corner-bakery')->resize(1280, 800)->assertSee('Country sourdough');
}

/**
 * The book club app, as its sandbox would serve it, at /docs-app/book-club; returns the page showing it.
 */
function docsBookClubApp(): mixed
{
    Route::get('/docs-app/book-club', fn () => <<<'HTML'
        <!doctype html>
        <html><head><meta charset="utf-8"><title>Book Club</title>
        <style>
            body { margin: 0; font-family: system-ui, sans-serif; background: #f5f3ff; color: #1e1b4b; }
            header { display: flex; justify-content: space-between; align-items: center; padding: 24px 48px; background: #312e81; color: #eef2ff; }
            header h1 { margin: 0; font: 700 26px Georgia, serif; }
            header span { font-size: 15px; opacity: .85; }
            main { display: grid; grid-template-columns: 1.2fr 1fr; gap: 28px; padding: 36px 48px; }
            .card { background: #fff; border-radius: 18px; padding: 26px; box-shadow: 0 1px 3px rgba(30, 27, 75, .12); }
            .book { display: flex; gap: 22px; }
            .cover { width: 120px; height: 180px; border-radius: 8px; background: linear-gradient(160deg, #0f766e, #134e4a); color: #ccfbf1; font: 700 15px Georgia, serif; padding: 14px; box-sizing: border-box; }
            h2 { margin: 0 0 6px; font: 700 24px Georgia, serif; }
            .muted { color: #6366f1; font-size: 15px; margin: 0 0 14px; }
            p { line-height: 1.5; margin: 0 0 10px; }
            h3 { margin: 0 0 14px; font-size: 18px; }
            .row { display: flex; justify-content: space-between; padding: 12px 0; border-top: 1px solid #e0e7ff; font-size: 15px; }
            .votes { color: #4338ca; font-weight: 600; }
        </style></head>
        <body>
            <header><h1>Book Club</h1><span>Next meeting: Thursday, 7pm at Priya's</span></header>
            <main>
                <section class="card"><div class="book"><div class="cover">The Overstory</div><div><h2>This month: The Overstory</h2><p class="muted">Richard Powers · Chapters 1–8</p><p>Hosted by Priya. Bring a snack to share; tea is on her.</p><p>Chapter threads: <b>Roots</b> (14 replies), <b>Trunk</b> (6 replies).</p></div></div></section>
                <section class="card"><h3>Vote for next month</h3>
                    <div class="row"><span>Tomorrow, and Tomorrow, and Tomorrow</span><span class="votes">5 votes</span></div>
                    <div class="row"><span>The Remains of the Day</span><span class="votes">3 votes</span></div>
                    <div class="row"><span>Piranesi</span><span class="votes">2 votes</span></div>
                </section>
            </main>
        </body></html>
        HTML);

    return visit('/docs-app/book-club')->resize(1280, 800)->assertSee('Vote for next month');
}

/**
 * Show the app at the given /docs-app page in the project's preview: the preview loads it directly, not through the
 * gateway (which would point at a sandbox that doesn't exist), while publishing to the domain stays on offer.
 */
function docsPreview(Project $project, string $path): void
{
    app()->bind(Gateway::class, fn () => new Gateway(null));
    app()->bind(DomainPublisher::class, fn () => new DomainPublisher(new Gateway('onedrop.example.com')));
    $project->sandbox->update(['preview_url' => url($path)]);
}

/**
 * The bakery site as its share page shows it: a picture the sandbox would have taken of the app, put where the share
 * card's capture leaves it.
 */
function docsBakeryScreenshot(): string
{
    $page = docsBakeryApp();
    $page->screenshot(false, 'docs-corner-bakery-app');
    $path = base_path('tests/Browser/Screenshots/docs-corner-bakery-app.png');
    $png = File::get($path);
    File::delete($path);

    return $png;
}

test('Source Control shows the agent\'s uncommitted turn, with a file\'s diff open', function () {
    $project = (new HikingLog)->load($this->dev);
    docsHikingLogRepository($this);

    visitForDocs("/projects/{$project->id}?tab=source-control", 'source-control', fn ($page) => docsWorkspace($page, "/projects/{$project->id}?tab=source-control", 320)
        ->assertVisible('@source-control')
        ->assertSeeIn('@git-branch', 'main')
        ->assertSeeIn('@git-changes', 'TrailCard.tsx')
        ->assertSeeIn('@git-changes', 'ElevationChart.tsx')
        ->assertSeeIn('@scm-timeline', 'Add an elevation chart to each trail.')
        ->click('[data-test="git-change"]:has-text("TrailCard.tsx") [data-test="git-change-open"]')
        ->assertAttribute('@scm-diff', 'aria-label', 'Changes to src/components/TrailCard.tsx')
        ->assertSeeIn('@scm-diff', 'ft at the top')
        ->assertNoJavaScriptErrors());
})->group('FIXTURE-001', 'FIXTURE-002', 'SCM-001');

test('a pull request\'s page shows its conversation beside the repository\'s pull requests', function () {
    config(['sandbox.task_copies' => true]);
    $project = (new HikingLog)->load($this->dev);
    $project->update(['git_remote_token' => 'docs-token']);
    $sha = str_repeat('c', 40);
    $pull = fn (int $number, string $title, string $branch, string $author, string $updated, ?string $review, string $checks, bool $draft = false, int $comments = 0) => [
        'number' => $number, 'title' => $title, 'state' => 'OPEN', 'isDraft' => $draft, 'url' => "https://github.com/trailcrew/hiking-log/pull/{$number}",
        'updatedAt' => $updated, 'headRefName' => $branch, 'baseRefName' => 'main', 'reviewDecision' => $review,
        'author' => ['login' => $author, 'avatarUrl' => null], 'headRepository' => ['nameWithOwner' => 'trailcrew/hiking-log'],
        'comments' => ['totalCount' => $comments], 'commits' => ['nodes' => [['commit' => ['oid' => $sha, 'statusCheckRollup' => ['state' => $checks]]]]],
    ];

    Http::fake([
        'api.github.com/graphql' => Http::response(['data' => ['repository' => ['pullRequests' => ['nodes' => [
            $pull(24, 'Add an elevation chart to each trail', 'elevation-chart', 'dev', now()->subMinutes(20)->toIso8601String(), 'REVIEW_REQUIRED', 'FAILURE', comments: 2),
            $pull(23, 'Filter trails by distance', 'distance-filter', 'sam', now()->subHours(5)->toIso8601String(), 'APPROVED', 'SUCCESS', comments: 1),
            $pull(21, 'Offline map tiles', 'offline-maps', 'sam', now()->subDays(2)->toIso8601String(), null, 'PENDING', draft: true),
        ]]]]]),
        'api.github.com/repos/trailcrew/hiking-log/pulls/24' => Http::response([
            'number' => 24, 'title' => 'Add an elevation chart to each trail', 'state' => 'open', 'draft' => false, 'merged' => false,
            'body' => "Each trail card gets an elevation chart under its photo, drawn from the GPX points.\n\n- Marks the highest point\n- Adds `recharts`",
            'html_url' => 'https://github.com/trailcrew/hiking-log/pull/24', 'user' => ['login' => 'dev', 'avatar_url' => null],
            'created_at' => now()->subHour()->toIso8601String(), 'updated_at' => now()->subMinutes(20)->toIso8601String(),
            'head' => ['ref' => 'elevation-chart', 'sha' => $sha, 'repo' => ['full_name' => 'trailcrew/hiking-log']], 'base' => ['ref' => 'main'],
            'mergeable' => true, 'commits' => 1, 'additions' => 34, 'deletions' => 2, 'changed_files' => 4, 'comments' => 2, 'review_comments' => 0,
        ]),
        'api.github.com/repos/trailcrew/hiking-log/issues/24/comments*' => Http::response([
            ['user' => ['login' => 'sam', 'avatar_url' => null], 'body' => 'Looks great. Can the chart show feet and meters?', 'created_at' => now()->subMinutes(40)->toIso8601String()],
            ['user' => ['login' => 'dev', 'avatar_url' => null], 'body' => 'Good idea, I\'ll follow the user\'s units setting.', 'created_at' => now()->subMinutes(25)->toIso8601String()],
        ]),
        'api.github.com/repos/trailcrew/hiking-log/pulls/24/reviews*' => Http::response([]),
        'api.github.com/repos/trailcrew/hiking-log/pulls/24/comments*' => Http::response([]),
        "api.github.com/repos/trailcrew/hiking-log/commits/{$sha}/check-runs*" => Http::response(['check_runs' => [
            ['id' => 701, 'name' => 'tests', 'status' => 'completed', 'conclusion' => 'failure', 'app' => ['slug' => 'github-actions'], 'started_at' => now()->subMinutes(18)->toIso8601String(), 'completed_at' => now()->subMinutes(16)->toIso8601String(), 'html_url' => null, 'output' => []],
            ['id' => 702, 'name' => 'lint', 'status' => 'completed', 'conclusion' => 'success', 'app' => ['slug' => 'github-actions'], 'started_at' => null, 'completed_at' => null, 'html_url' => null, 'output' => []],
        ]]),
        "api.github.com/repos/trailcrew/hiking-log/commits/{$sha}/status" => Http::response(['statuses' => []]),
    ]);

    visitForDocs("/projects/{$project->id}?tab=tools&tool=pulls&pr=24", 'pull-requests', fn ($page) => docsWorkspace($page, "/projects/{$project->id}?tab=tools&tool=pulls&pr=24", 320)
        ->assertSeeIn('@pull-title', 'Add an elevation chart to each trail')
        ->assertSeeIn('@pull-state', 'Open')
        ->assertSeeIn('@pull-conversation', 'drawn from the GPX points')
        ->assertSeeIn('@pull-conversation', 'Can the chart show feet and meters?')
        ->assertNoJavaScriptErrors());
})->group('FIXTURE-001', 'FIXTURE-002', 'GIT-013', 'GIT-014');

test('Agent Skills lists your skills, shared ones and the project\'s, each with its switch', function () {
    $project = (new SkillLibrary)->load($this->dev);
    $provider = new FakeSandboxProvider;
    $provider->execUsing = function (array $command, array $env) {
        $request = json_decode($env['APP_SKILLS_REQUEST'] ?? '{}', true);

        return new ExecResult(0, json_encode($command === ['php', SandboxSkills::SCRIPT] && ($request['op'] ?? null) === 'list'
            ? ['ok' => true, 'data' => ['skills' => [
                ['folder' => 'triage', 'path' => '.agents/skills/triage', 'head' => SkillDocument::compose('triage', 'Sorts new tickets by urgency and product area. Use when a ticket comes in untagged.', 'Steps')],
            ]]]
            : []));
    };
    app()->instance(SandboxProvider::class, $provider);

    visitForDocs("/projects/{$project->id}?tab=tools&tool=skills", 'agent-skills', fn ($page) => docsWorkspace($page, "/projects/{$project->id}?tab=tools&tool=skills", 320)
        ->click('@skills-view-list')
        ->assertVisible('@skills-panel')
        ->assertSeeIn('@skill-release-notes', 'Yours')
        ->assertSeeIn('@skill-code-review', 'Shared by Sam')
        ->assertSeeIn('@skill-triage', 'In the project')
        ->assertAttribute('@skill-switch-code-review', 'aria-checked', 'true')
        ->assertAttribute('@skill-switch-accessibility-check', 'aria-checked', 'false')
        ->assertNoJavaScriptErrors());
})->group('FIXTURE-001', 'FIXTURE-002', 'SKILL-001', 'SKILL-002', 'SKILL-003');

test('the Publish panel shows the live app at its domain, public, and who published it', function () {
    $project = (new BakerySite)->load($this->dev);
    docsBakeryApp();
    docsPreview($project, '/docs-app/corner-bakery');

    visitForDocs("/projects/{$project->id}", 'publish', fn ($page) => docsWorkspace($page, "/projects/{$project->id}")
        ->assertSeeIn('@publish-button', 'Republish')
        ->click('@publish-button')
        ->assertSeeIn('@publish-status', 'published')
        ->assertSeeIn('@published-url', 'bakery.example.com')
        ->assertSeeIn('@published-target', 'Your domain')
        ->assertNoJavaScriptErrors());
})->group('FIXTURE-001', 'FIXTURE-002', 'PUB-001', 'PUB-002');

test('Domains shows the primary domain serving the app and another waiting for its DNS record', function () {
    Queue::fake([CheckProjectDomain::class]);
    $dns = Mockery::mock(DomainDns::class);
    $dns->shouldReceive('addresses')->andReturn([]);
    app()->instance(DomainDns::class, $dns);
    $project = (new BakerySite)->load($this->dev);

    visitForDocs("/projects/{$project->id}?tool=domains", 'domains', fn ($page) => docsWorkspace($page, "/projects/{$project->id}?tool=domains")
        ->click('@tab-tools')
        ->assertVisible('@domains-panel')
        ->assertSeeIn('@domain-bakery-example-com', 'Primary')
        ->assertSeeIn('@domain-status-bakery-example-com', 'Active')
        ->assertSeeIn('@domain-status-order-example-com', 'Waiting for DNS')
        ->assertSeeIn('@domain-records', 'CNAME')
        ->assertNoJavaScriptErrors());
})->group('FIXTURE-001', 'FIXTURE-002', 'DOM-001', 'DOM-002');

test('a hosted app\'s Publish panel lists what changed since it was published, ready to Update', function () {
    docsHosting();
    $project = (new HostedApp)->load($this->dev);
    docsBookClubApp();
    docsPreview($project, '/docs-app/book-club');

    visitForDocs("/projects/{$project->id}", 'hosting', fn ($page) => docsWorkspace($page, "/projects/{$project->id}")
        ->click('@publish-button')
        ->assertSeeIn('@published-url', 'book-club.fly.dev')
        ->assertSeeIn('@hosting-changes', '2 changes since you published')
        ->assertSeeIn('@hosting-changes', 'Let members vote on next month\'s book')
        ->assertSeeIn('@publish-submit', 'Update')
        ->assertNoJavaScriptErrors());
})->group('FIXTURE-001', 'FIXTURE-002', 'HOST-001', 'HOST-004');

test('Tools → Publishing shows a hosted app\'s earlier deploys, machine size and what it has at each provider', function () {
    docsHosting();
    $project = (new HostedApp)->load($this->dev);

    visitForDocs("/projects/{$project->id}?tab=tools&tool=publishing", 'hosting-tools', function ($page) use ($project) {
        $page = docsWorkspace($page, "/projects/{$project->id}?tab=tools&tool=publishing", 320)
            ->assertVisible('@tool-page-publishing')
            ->assertSeeIn('@hosted-services', 'Data volume')
            ->assertSelected('@machine-size', 'small')
            ->assertSeeIn('@hosting-details', 'SQLite (database/database.sqlite)');

        // Past the status the Publish menu shows too, to the deploys, the machine and the services.
        $page->script("document.querySelector('[data-test=hosted-services]').scrollIntoView({ block: 'end' })");

        return $page->assertNoJavaScriptErrors();
    });
})->group('FIXTURE-001', 'FIXTURE-002', 'HOST-002', 'HOST-005', 'HOST-010');

test('the share page shows the app, the prompt it was built from and Remix', function () {
    Storage::fake(ShareCards::disk());
    $project = (new BakerySite)->load($this->dev);
    $png = docsBakeryScreenshot();
    Storage::disk(ShareCards::disk())->put("project-shares/{$project->id}/corner-bakery-app.png", $png);
    Storage::disk(ShareCards::disk())->put("project-shares/{$project->id}/corner-bakery-card.png", $png);
    $project->share->update([
        'card_status' => 'ready',
        'screenshot_file' => "project-shares/{$project->id}/corner-bakery-app.png",
        'card_file' => "project-shares/{$project->id}/corner-bakery-card.png",
        'captured_at' => now()->subDays(2),
    ]);

    visitForDocs('/s/corner-bakery-k3m9q2xa', 'share', fn ($page) => $page
        ->assertSeeIn('@share-name', 'Corner Bakery')
        ->assertSeeIn('@share-prompt', 'neighborhood bakery')
        ->assertVisible('@share-screenshot')
        ->assertVisible('@remix')
        ->assertNoJavaScriptErrors());
})->group('FIXTURE-001', 'FIXTURE-002', 'SHARE-001');
