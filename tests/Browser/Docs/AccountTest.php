<?php

use App\Enums\HomeFolder;
use App\Models\AgentConnection;
use App\Models\DriveItem;
use App\Models\GitHubAuthorization;
use App\Models\GitHubInstallation;
use App\Models\McpRegistryServer;
use App\Models\McpServer;
use App\Models\User;
use App\Sandbox\Agents\AgentRunner;
use App\Sandbox\Agents\FakeAgentRunner;
use App\Sandbox\Drive\Drive;
use App\Sandbox\Drive\DriveSpace;
use App\Sandbox\Drive\HomeSync;
use App\Sandbox\Providers\FakeSandboxProvider;
use App\Sandbox\SandboxProvider;
use Carbon\CarbonInterface;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\Scenarios\ChatHistory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/*
 * The docs' screenshots of the account's own pages (FIXTURE-002): Drive, the home folder, MCP servers, settings and
 * pricing. Drive, the home folder and MCP servers belong to the user, not a project, so they're made here rather than
 * in a scenario.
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
 * Put a file with the given contents into a Drive place, last changed by $actor a while ago.
 */
function putDocsFile(DriveSpace $space, ?DriveItem $folder, string $name, string $contents, User $actor, ?CarbonInterface $changedAt = null): DriveItem
{
    $drive = app(Drive::class);
    $token = $drive->startUpload($actor->currentOrganization(), strlen($contents));
    $drive->receivePart($token, 0, $contents);
    $item = $drive->finishUpload($token, $space, $folder, $name, $actor);

    if ($changedAt !== null) {
        DriveItem::whereKey($item->id)->update(['created_at' => $changedAt, 'updated_at' => $changedAt]);
    }

    return $item;
}

test('the organization\'s drive holds a team\'s shared folders and files', function () {
    Storage::fake('local');
    $organization = $this->dev->currentOrganization();
    $sam = User::where('email', 'sam@example.com')->sole();
    $drive = app(Drive::class);
    $shared = $drive->pick($drive->spacesFor($this->dev, $organization), 'organization');

    foreach (['Brand' => 12, 'Research' => 5, 'Specs' => 2] as $name => $daysAgo) {
        $folder = $drive->createFolder($shared, null, $name, $this->dev);
        DriveItem::whereKey($folder->id)->update(['updated_at' => now()->subDays($daysAgo)]);
    }

    $survey = "plan,respondents,would_pay,top_request\n";
    foreach (range(1, 240) as $row) {
        $survey .= implode(',', [['Solo', 'Team', 'Business'][$row % 3], 40 + $row % 17, (30 + $row % 41).'%', ['Gift cards', 'Team accounts', 'Apple Pay', 'Dark mode'][$row % 4]])."\n";
    }
    $launch = "# Spring launch\n\n".str_repeat("- Beta invites go out March 3, public launch March 17, press kit in Brand.\n", 40);
    $roadmap = "# Q1 roadmap\n\n".str_repeat("1. Checkout redesign: one page, Apple Pay first.\n2. Team accounts.\n3. Gift cards.\n", 30);
    $macros = str_repeat("Refunds: we refund within 30 days, no questions asked. Shipping: orders leave within two working days.\n", 25);

    putDocsFile($shared, $folder, 'Checkout redesign.md', $roadmap, $this->dev, now()->subDays(2));
    putDocsFile($shared, null, 'Launch plan.md', $launch, $this->dev, now()->subHours(3));
    putDocsFile($shared, null, 'Survey.csv', $survey, $sam, now()->subDays(4));
    putDocsFile($shared, null, 'Q1 roadmap.md', $roadmap, $this->dev, now()->subDays(9));
    putDocsFile($shared, null, 'Replies.txt', $macros, $sam, now()->subMinutes(25));

    visitForDocs(orgPath('/drive/organization'), 'drive', fn ($page) => $page
        ->assertSeeIn('@drive-list', 'Research')
        ->assertSeeIn('@drive-list', 'Launch plan.md')
        ->assertSeeIn('@drive-list', 'Survey.csv')
        ->assertNoJavaScriptErrors());
})->group('FIXTURE-002', 'DRIVE-001');

test('a project gets only some of the home folder: the Claude sign-in and the Git settings', function () {
    Storage::fake('local');
    $organization = $this->dev->currentOrganization();
    $drive = app(Drive::class);
    $home = app(HomeSync::class)->space($this->dev, $organization);

    foreach (['.claude', '.codex', '.config', '.ssh'] as $name) {
        $folder = $drive->createFolder($home, null, $name, null);
        putDocsFile($home, $folder, 'settings.json', '{"theme": "dark"}', $this->dev);
    }
    putDocsFile($home, null, '.gitconfig', "[user]\n\tname = Dev User\n\temail = dev@example.com\n", $this->dev);
    putDocsFile($home, null, '.bashrc', "export EDITOR=vim\nalias gs='git status'\n", $this->dev);

    $project = (new ChatHistory)->load($this->dev);
    $project->update(['home_folder' => HomeFolder::Some, 'home_items' => ['.claude', '.gitconfig']]);

    visitForDocs("/projects/{$project->id}?tool=home", 'home-folder', fn ($page) => $page
        ->assertVisible('@home-folder-panel')
        ->assertAttribute('@home-folder-some', 'aria-checked', 'true')
        ->assertAttribute('[data-test="home-folder-item-.claude"]', 'data-state', 'checked')
        ->assertAttribute('[data-test="home-folder-item-.gitconfig"]', 'data-state', 'checked')
        ->assertSeeIn('@home-folder-items', '.ssh')
        ->assertNoJavaScriptErrors());
})->group('FIXTURE-001', 'FIXTURE-002', 'DRIVE-005');

test('MCP servers: Sentry and Linear connected, Notion waiting for a sign-in', function () {
    $organization = $this->dev->currentOrganization();
    $servers = [
        ['Sentry', 'https://mcp.sentry.dev/mcp', 'oauth', 'connected'],
        ['Linear', 'https://mcp.linear.app/mcp', 'oauth', 'connected'],
        ['Notion', 'https://mcp.notion.com/mcp', 'oauth', 'needs_sign_in'],
        ['Acme Docs', 'https://docs.acme.example/mcp', 'headers', 'connected'],
    ];

    foreach ($servers as [$name, $url, $auth, $status]) {
        McpServer::factory()->for($this->dev)->create([
            'organization_id' => $organization->id,
            'name' => $name,
            'slug' => McpServer::slugFor($name, $organization->id, $this->dev->id),
            'url' => $url,
            'oauth' => $auth === 'oauth' ? ['client_id' => 'onedrop', 'authorization_endpoint' => "{$url}/authorize", 'token_endpoint' => "{$url}/token", 'resource' => $url] : null,
            'headers' => $auth === 'headers' ? ['Authorization' => 'Bearer docs-key'] : null,
            'status' => $status,
            'error' => $status === 'needs_sign_in' ? 'Your sign-in ran out. Sign in again.' : null,
        ]);
    }

    visitForDocs('/settings/mcp-servers', 'mcp-servers', fn ($page) => tap($page
        ->assertVisible('@settings-modal')
        ->assertSeeIn('@mcp-servers', 'https://mcp.linear.app/mcp')
        ->assertSeeIn('@mcp-servers', 'Needs sign-in')
        ->assertVisible('@mcp-server-sign-in')
        ->assertSeeIn('@mcp-add', 'Supabase')
        ->assertNoJavaScriptErrors(), fn ($page) => $page->script('document.activeElement?.blur()')));
})->group('FIXTURE-002', 'AGT-021');

test('MCP servers: searching the MCP Registry for error tracking', function () {
    foreach ([
        ['io.sentry/mcp', 'Sentry', 'Search Sentry issues, errors and performance data, and let Seer explain them.', 'https://mcp.sentry.dev/mcp', null],
        ['com.honeybadger/mcp', 'Honeybadger', 'Error tracking and uptime monitoring: list faults, notices and check-ins.', 'https://mcp.honeybadger.io/mcp', [['name' => 'Authorization', 'description' => 'Bearer <your Honeybadger personal auth token>', 'required' => true, 'secret' => true, 'placeholder' => null]]],
        ['io.rollbar/mcp', 'Rollbar', 'Error tracking for your apps: items, occurrences and deploys.', 'https://mcp.rollbar.com/mcp', null],
        ['dev.bugsink/mcp', 'Bugsink', 'Self-contained error tracking, read your issues and events.', 'https://mcp.bugsink.example/mcp', null],
    ] as [$name, $title, $description, $url, $headers]) {
        McpRegistryServer::create(['name' => $name, 'title' => $title, 'description' => $description, 'url' => $url, 'website_url' => 'https://'.parse_url($url, PHP_URL_HOST), 'headers' => $headers]);
    }

    visitForDocs('/settings/mcp-servers', 'mcp-registry', fn ($page) => tap($page
        ->assertVisible('@settings-modal')
        ->type('@mcp-registry-search', 'error tracking')
        ->assertSeeIn('@mcp-registry-results', 'Self-contained error tracking')
        ->assertSeeIn('@mcp-registry-results', 'needs a key')
        ->assertNoJavaScriptErrors(), fn ($page) => $page->script('document.activeElement?.blur()')));
})->group('FIXTURE-002', 'AGT-021');

test('a new sign-up is asked about GitHub, with a way past it for anyone who doesn\'t use it', function () {
    config(['services.github_app' => [
        'id' => '12345', 'slug' => 'onedrop-test', 'client_id' => 'Iv1.client', 'client_secret' => 'app-secret',
        'private_key' => 'unused', 'webhook_secret' => 'hook-secret',
    ]]);
    $this->dev->forceFill(['github_onboarded_at' => null])->save();

    visitForDocs('/onboarding/github', 'onboarding-github', fn ($page) => $page
        ->assertSee('Do you use GitHub?')
        ->assertVisible('@connect-github')
        ->assertVisible('@skip-github')
        ->assertNoJavaScriptErrors());
})->group('FIXTURE-002', 'GIT-032');

test('just connected to GitHub, a new sign-up is asked whether to start from one of their repositories', function () {
    config(['services.github_app' => [
        'id' => '12345', 'slug' => 'onedrop-test', 'client_id' => 'Iv1.client', 'client_secret' => 'app-secret',
        'private_key' => 'unused', 'webhook_secret' => 'hook-secret',
    ]]);
    GitHubInstallation::factory()->for($this->dev)->create(['installation_id' => 777]);
    GitHubAuthorization::factory()->for($this->dev)->create(['access_token' => 'ghu_user']);
    Http::fake([
        'api.github.com/user/installations/777/repositories*' => Http::response(['repositories' => collect([
            ['team-timer', true, '2026-12-03T10:00:00Z'], ['bakery-site', false, '2026-11-28T10:00:00Z'], ['dotfiles', false, '2026-10-02T10:00:00Z'],
        ])->map(fn (array $repository) => [
            'full_name' => "dev/{$repository[0]}", 'name' => $repository[0], 'private' => $repository[1], 'pushed_at' => $repository[2],
            'size' => 10, 'default_branch' => 'main', 'clone_url' => "https://github.com/dev/{$repository[0]}.git", 'html_url' => "https://github.com/dev/{$repository[0]}",
        ])->all()]),
    ]);

    visitForDocs('/onboarding/repository', 'onboarding-repository', fn ($page) => $page
        ->assertSee('Start from one of your repositories?')
        ->assertSeeIn('@onboarding-repositories', 'dev/team-timer')
        ->assertNoJavaScriptErrors());
})->group('FIXTURE-002', 'GIT-032');

test('settings open in a window over the page, with its sections on the left', function () {
    visitForDocs('/settings/profile', 'settings', fn ($page) => tap($page
        ->assertVisible('@settings-modal')
        ->assertSeeIn('@settings-modal', 'Update your name and email address')
        ->assertSeeIn('@settings-modal', 'Groups')
        ->assertSeeIn('@settings-modal', 'Users')
        ->assertNoJavaScriptErrors(), fn ($page) => $page->script('document.activeElement?.blur()')));
})->group('FIXTURE-002', 'SET-001');

test('Appearance lists the dark and light color themes', function () {
    visitForDocs('/settings/appearance', 'color-themes', fn ($page) => tap($page
        ->assertVisible('@settings-modal')
        ->assertSee('Dark themes')
        ->assertSee('Light themes')
        ->assertVisible('@theme-dracula')
        ->assertVisible('@theme-github-light')
        ->assertNoJavaScriptErrors(), fn ($page) => $page->script('document.activeElement?.blur()')));
})->group('FIXTURE-002', 'SET-002');

test('the pricing page compares the plans', function () {
    config(['app.multi_tenant' => true]);
    auth()->logout();

    visitForDocs('/pricing', 'pricing', fn ($page) => $page
        ->assertSee('Bring your own AI. We never mark it up.')
        ->assertSeeIn('@plan-team', '$50 in AI credits')
        ->assertSeeIn('@team-price', '$79')
        ->assertSeeIn('@solo-price', '$16')
        ->assertNoJavaScriptErrors());
})->group('FIXTURE-002', 'PRICE-001');

test('the pricing page compares the plans, with the Self-hosted plan where the source is exposed', function () {
    config(['app.multi_tenant' => true, 'app.expose_source' => true]);
    auth()->logout();

    visitForDocs('/pricing', 'pricing-source', fn ($page) => $page
        ->assertSee('Bring your own AI. We never mark it up.')
        ->assertPresent('@plan-self-hosted')
        ->assertSeeIn('@team-price', '$79')
        ->assertNoJavaScriptErrors());
})->group('FIXTURE-002', 'PRICE-001', 'HOME-007');
