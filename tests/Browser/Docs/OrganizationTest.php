<?php

use App\Enums\GroupRole;
use App\Enums\OrganizationRole;
use App\Models\AgentConnection;
use App\Models\AgentUsage;
use App\Models\Group;
use App\Models\Invitation;
use App\Models\Organization;
use App\Models\Project;
use App\Models\User;
use App\Sandbox\Agents\AgentRunner;
use App\Sandbox\Agents\FakeAgentRunner;
use App\Sandbox\Providers\FakeSandboxProvider;
use App\Sandbox\SandboxProvider;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\Scenarios\PublishedApps;
use Illuminate\Support\Facades\Storage;

/*
 * The docs' screenshots of the organization's pages (FIXTURE-002): its members, apps, invites, groups and people, and
 * the install's admin settings. Organization-level state that isn't a project is set up here.
 */

beforeEach(function () {
    config(['sandbox.task_copies' => false]);
    app()->instance(SandboxProvider::class, new FakeSandboxProvider);
    app()->instance(AgentRunner::class, new FakeAgentRunner);

    $this->seed(DatabaseSeeder::class);
    $this->dev = User::where('email', 'dev@example.com')->sole();
    $this->sam = User::where('email', 'sam@example.com')->sole();
    AgentConnection::factory()->for($this->dev)->create();
    $this->actingAs($this->dev);
});

/**
 * Two more people in the install's organization, beside the dev user and Sam: Priya, an admin, and Marco, a member.
 *
 * @return array{priya: User, marco: User}
 */
function docsTeam(): array
{
    $organization = Organization::install();
    $priya = User::factory()->create(['name' => 'Priya Patel', 'email' => 'priya@example.com', 'created_at' => now()->subDays(40)]);
    $marco = User::factory()->create(['name' => 'Marco Rossi', 'email' => 'marco@example.com', 'created_at' => now()->subDays(9)]);
    $organization->addMember($marco);
    $organization->members()->updateExistingPivot($priya->id, ['role' => OrganizationRole::Admin->value]);
    $priya->forgetOrganizationRoles();

    // Joined at different times, so the list reads like a real team's.
    foreach (['dev@example.com' => 120, 'sam@example.com' => 75, 'priya@example.com' => 40, 'marco@example.com' => 9] as $email => $daysAgo) {
        $organization->members()->updateExistingPivot(User::where('email', $email)->sole()->id, ['created_at' => now()->subDays($daysAgo)]);
    }

    return ['priya' => $priya, 'marco' => $marco];
}

/**
 * Take focus off whatever the page focused when it opened (a role menu, a button), so the picture shows none.
 */
function docsUnfocused(mixed $page): mixed
{
    $page->script('document.activeElement?.blur()');

    return $page;
}

test('the organization\'s members, with their roles', function () {
    ['priya' => $priya] = docsTeam();

    visitForDocs(orgPath('/settings/members'), 'organization-members', fn ($page) => docsUnfocused($page
        ->assertSelected("@role-{$priya->id}", 'admin')
        ->assertSee('Marco Rossi')
        ->assertSeeIn("@organization-member-{$this->sam->id}", 'Sam Member')
        ->assertNoJavaScriptErrors()));
})->group('FIXTURE-002', 'ORG-004');

test('the Apps page lists the organization\'s published apps, pinned and featured', function () {
    (new PublishedApps)->load($this->dev);

    visitForDocs(orgPath('/apps'), 'apps', fn ($page) => $page
        ->assertSee('Your apps')
        ->assertSeeIn('[data-test="apps-all"] [data-test="app-tile"]:first-child', 'Team Directory')
        ->assertSee('Lunch Orders')
        ->assertSee('Operations')
        ->assertNoJavaScriptErrors());
})->group('FIXTURE-001', 'FIXTURE-002', 'APPS-001', 'APPS-002');

test('the invites page lists invites in every status', function () {
    ['marco' => $marco] = docsTeam();

    // Oldest first, as the list shows the newest at the top.
    Invitation::issue($this->dev, 'marco@example.com')->forceFill([
        'accepted_by' => $marco->id, 'accepted_at' => now()->subDays(9), 'created_at' => now()->subDays(10),
    ])->save();
    Invitation::issue($this->dev, 'alex@example.com')->forceFill([
        'expires_at' => now()->subDays(2), 'created_at' => now()->subDays(9),
    ])->save();
    Invitation::issue($this->dev, 'taylor@example.com')->forceFill([
        'revoked_at' => now()->subDays(1), 'created_at' => now()->subDays(4),
    ])->save();
    Invitation::issue($this->dev)->forceFill(['created_at' => now()->subHours(3)])->save();
    Invitation::issue($this->dev, 'jordan@example.com');

    visitForDocs(orgPath('/invitations'), 'invitations', fn ($page) => $page
        ->assertSee('jordan@example.com')
        ->assertSee('Marco Rossi')
        ->assertSee('Expired')
        ->assertSee('Revoked')
        ->assertNoJavaScriptErrors());
})->group('FIXTURE-002', 'INV-001');

test('a group\'s page lists its members and their roles', function () {
    ['priya' => $priya, 'marco' => $marco] = docsTeam();
    $engineering = Group::where('name', 'Engineering')->sole();
    $engineering->members()->attach([
        $priya->id => ['role' => GroupRole::Owner->value],
        $marco->id => ['role' => GroupRole::Member->value],
    ]);

    visitForDocs(orgPath("/groups/{$engineering->id}"), 'group', fn ($page) => docsUnfocused($page
        ->assertSee('Platform builders.')
        ->assertSeeIn("@member-{$priya->id}", 'owner')
        ->assertSeeIn("@member-{$marco->id}", 'member')
        ->assertNoJavaScriptErrors()));
})->group('FIXTURE-002', 'GRP-001', 'GRP-002');

test('an admin sees everything about a user', function () {
    $recipes = Project::factory()->for($this->sam)->create(['name' => 'Recipe Box', 'read_at' => now()]);
    $this->sam->forceFill([
        'created_at' => now()->subDays(75)->setTime(9, 12),
        'email_verified_at' => now()->subDays(75)->setTime(9, 14),
        'last_login_at' => now()->subDays(1)->setTime(8, 41),
        'last_login_method' => 'password',
        'last_active_at' => now()->subHours(2),
    ])->save();

    // Two weeks of agent runs on the project, the same every time.
    foreach (range(1, 14) as $daysAgo) {
        AgentUsage::factory()->for($this->sam)->create([
            'project_id' => $recipes->id,
            'model' => 'claude-opus-5-5',
            'session_id' => "docs-user-details-{$daysAgo}",
            'input_tokens' => 3_000 + $daysAgo * 150,
            'output_tokens' => 12_000 + $daysAgo * 400,
            'cache_read_tokens' => 180_000,
            'cache_write_tokens' => 20_000,
            'cost' => round(0.8 + ($daysAgo % 5) * 0.35, 2),
        ])->forceFill(['created_at' => now()->subDays($daysAgo)->setTime(15, 0)])->saveQuietly();
    }

    visitForDocs("/users/{$this->sam->id}", 'user-details', fn ($page) => docsUnfocused($page
        ->assertSeeIn('@user-details', 'sam@example.com')
        ->assertSee('$21.70')
        ->assertSeeIn('@user-details', 'Engineering')
        ->assertNoJavaScriptErrors()));
})->group('FIXTURE-002', 'USR-002');

test('an admin sees the sandbox providers', function () {
    Storage::fake('local');
    config(['sandbox.provider' => 'docker', 'sandbox.providers.blaxel.api_key' => null, 'sandbox.providers.blaxel.workspace' => null]);
    fakeSandboxImages();

    visitForDocs('/admin/sandboxes', 'admin-sandboxes', fn ($page) => docsUnfocused($page
        ->assertSeeIn('@provider-docker', 'Active')
        ->assertNoJavaScriptErrors()));
})->group('FIXTURE-002', 'ADMIN-002');
