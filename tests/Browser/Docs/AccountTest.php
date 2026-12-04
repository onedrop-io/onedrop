<?php

use App\Enums\HomeFolder;
use App\Models\AgentConnection;
use App\Models\DriveItem;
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
use Illuminate\Support\Facades\Storage;

/*
 * The docs' screenshots of the account's own pages (FIXTURE-002): Drive, the home folder, settings and pricing.
 * Drive and the home folder belong to the user, not a project, so their files are made here rather than in a scenario.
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
