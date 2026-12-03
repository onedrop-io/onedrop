<?php

use App\Enums\HomeFolder;
use App\Enums\OrganizationRole;
use App\Enums\ProjectKind;
use App\Enums\SandboxStatus;
use App\Jobs\CreateSandbox;
use App\Jobs\DestroySandbox;
use App\Models\AgentConnection;
use App\Models\Organization;
use App\Models\OrganizationSecret;
use App\Models\Project;
use App\Models\Sandbox;
use App\Models\SandboxSession;
use App\Models\User;
use App\Sandbox\Drive\Drive;
use App\Sandbox\Drive\DriveSync;
use App\Sandbox\Providers\FakeSandboxProvider;
use App\Sandbox\SandboxProvider;
use App\Sandbox\WorkspaceSsh;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->provider = new FakeSandboxProvider;
    app()->instance(SandboxProvider::class, $this->provider);

    $this->user = User::factory()->has(AgentConnection::factory())->create();
    $this->organization = $this->user->currentOrganization();
});

/** The user's Shell, made with a running sandbox. */
function shellFor(User $user): Project
{
    $shell = Project::factory()->for($user)->create([
        'organization_id' => $user->currentOrganization()->id,
        'kind' => ProjectKind::Shell,
        'name' => 'Shell',
    ]);
    Sandbox::factory()->for($shell)->create(['external_id' => 'shell-1', 'shell_url' => 'http://127.0.0.1:32901']);

    return $shell;
}

/** Someone else in the organization with the role given. */
function shellColleague(Organization $organization, OrganizationRole $role): User
{
    $user = User::factory()->has(AgentConnection::factory())->create();
    $organization->addMember($user);
    $organization->members()->updateExistingPivot($user->id, ['role' => $role->value]);
    $user->forgetOrganizationRoles();

    return $user;
}

test('opening the Shell the first time makes it, with its sandbox on the way', function () {
    Queue::fake();

    $this->actingAs($this->user)
        ->get(route('shells.show', $this->organization))
        ->assertInertia(fn (Assert $page) => $page
            ->component('shell/show')
            ->where('sandbox.status', 'creating')
            ->where('sandbox.shell_url', null));

    $shell = $this->user->shellIn($this->organization);

    expect($shell)->not->toBeNull()
        ->and($shell->kind)->toBe(ProjectKind::Shell)
        ->and($shell->name)->toBe('Shell')
        ->and($shell->sandbox->status)->toBe(SandboxStatus::Creating);
    Queue::assertPushed(CreateSandbox::class, fn (CreateSandbox $job) => $job->project->is($shell));

    // Opening it again is the same Shell.
    $this->actingAs($this->user)->get(route('shells.show', $this->organization))->assertOk();
    expect($this->user->shells()->count())->toBe(1);
})->group('DRIVE-006');

test('a running Shell shows its terminal', function () {
    $shell = shellFor($this->user);

    $this->actingAs($this->user)
        ->get(route('shells.show', $this->organization))
        ->assertInertia(fn (Assert $page) => $page
            ->where('project.id', $shell->id)
            ->where('sandbox.status', 'running')
            ->where('sandbox.shell_url', 'http://127.0.0.1:32901'));
})->group('DRIVE-006');

test("a Shell's sandbox starts its terminal in the home folder and keeps My Drive in step", function () {
    $shell = Project::factory()->for($this->user)->create(['kind' => ProjectKind::Shell]);
    $app = Project::factory()->for($this->user)->create();

    (new CreateSandbox($shell))->handle($this->provider, app(WorkspaceSsh::class));
    (new CreateSandbox($app))->handle($this->provider, app(WorkspaceSsh::class));

    [$shellSpec, $appSpec] = array_values($this->provider->created);

    expect($shellSpec->name)->toStartWith("onedrop-shell-{$shell->id}-")
        ->and($shellSpec->env['ONEDROP_SHELL_HOME'])->toBe('1')
        ->and($shellSpec->env)->not->toHaveKey('ONEDROP_DESKTOP')
        ->and($shellSpec->env['ONEDROP_DRIVE_DIR'])->toBe(DriveSync::PROJECT_DIR)
        ->and($appSpec->env)->not->toHaveKey('ONEDROP_SHELL_HOME');

    expect(app(Drive::class)->spacesForProject($shell)->pluck('name')->first())->toBe(Drive::MY_DRIVE)
        ->and(app(Drive::class)->spacesForProject($app)->pluck('name'))->not->toContain(Drive::MY_DRIVE);
})->group('DRIVE-006');

test("a Shell gets all of its owner's home folder, and none of the organization's secrets", function () {
    $shell = shellFor($this->user);
    // A project's choice doesn't apply: only its owner can open it.
    $shell->update(['home_folder' => HomeFolder::None]);
    OrganizationSecret::factory()->create(['organization_id' => $this->organization->id]);

    $this->withToken(DriveSync::token($shell->sandbox))
        ->getJson(route('home-sync.state', $shell->sandbox))
        ->assertJsonPath('places.0.only', null);

    expect(OrganizationSecret::query()->reaching($shell)->count())->toBe(0);
})->group('DRIVE-006', 'DRIVE-005');

test('a Shell is not a project in lists, search or the sidebar', function () {
    $shell = shellFor($this->user);
    $app = Project::factory()->for($this->user)->create(['name' => 'Shell scripts']);

    expect($this->user->projects()->pluck('id')->all())->toBe([$app->id])
        ->and($this->organization->projects()->pluck('id')->all())->toBe([$app->id]);

    $this->actingAs($this->user)
        ->getJson(route('projects.search', [$this->organization, 'q' => 'Shell']))
        ->assertJsonMissing(['id' => $shell->id]);

    $this->actingAs($this->user)
        ->get(route('shells.show', $this->organization))
        ->assertInertia(fn (Assert $page) => $page
            ->has('sidebarProjects.recent', 1)
            ->where('sidebarProjects.recent.0.id', $app->id));
})->group('DRIVE-006');

test("a Shell's project address opens the Shell page", function () {
    $shell = shellFor($this->user);

    $this->actingAs($this->user)
        ->get(route('projects.show', $shell))
        ->assertRedirect(route('shells.show', $this->organization));
})->group('DRIVE-006');

test("only its owner can open a Shell, not other members or the organization's owners and admins", function () {
    $shell = shellFor($this->user);

    foreach ([OrganizationRole::Owner, OrganizationRole::Admin, OrganizationRole::Member] as $role) {
        $other = shellColleague($this->organization, $role);

        $this->actingAs($other)->get(route('projects.show', $shell))->assertNotFound();
        $this->actingAs($other)->get(route('projects.gateway.open', [$shell, 'shell']))->assertNotFound();
        $this->actingAs($other)->postJson(route('projects.sandbox.activity', $shell))->assertNotFound();
        expect($other->can('view', $shell))->toBeFalse();

        // Their own Shell page is their own Shell.
        $this->actingAs($other)->get(route('shells.show', $this->organization))
            ->assertInertia(fn (Assert $page) => $page->whereNot('project.id', $shell->id));
    }

    expect($this->user->can('view', $shell))->toBeTrue();
})->group('DRIVE-006');

test('resetting the Shell gives it a new sandbox and keeps the Shell', function () {
    Queue::fake();
    $shell = shellFor($this->user);
    $old = $shell->sandbox;

    $this->actingAs($this->user)
        ->delete(route('shells.destroy', $this->organization))
        ->assertRedirect(route('shells.show', $this->organization));

    expect(Sandbox::query()->find($old->id))->toBeNull()
        ->and($shell->fresh()->sandbox->status)->toBe(SandboxStatus::Creating)
        ->and($this->user->shells()->count())->toBe(1);
    Queue::assertPushed(DestroySandbox::class, fn (DestroySandbox $job) => $job->externalId === 'shell-1');
    Queue::assertPushed(CreateSandbox::class, fn (CreateSandbox $job) => $job->project->is($shell));
})->group('DRIVE-006');

test('a Shell that failed to start can be tried again', function () {
    Queue::fake();
    $shell = shellFor($this->user);
    $shell->sandbox->update(['status' => SandboxStatus::Failed, 'error' => 'No room']);

    $this->actingAs($this->user)->post(route('shells.retry', $this->organization))->assertRedirect();

    expect($shell->sandbox->fresh()->status)->toBe(SandboxStatus::Creating);
    Queue::assertPushed(CreateSandbox::class);
})->group('DRIVE-006');

test('leaving an organization deletes the Shell there', function () {
    config(['app.multi_tenant' => true]);
    $owner = User::factory()->create();
    $organization = Organization::createNamed('Acme');
    $organization->addMember($owner, OrganizationRole::Owner);
    $organization->addMember($this->user);
    $this->user->switchOrganization($organization);
    $shell = shellFor($this->user);

    $organization->removeMember($this->user);

    expect(Project::query()->find($shell->id))->toBeNull();
})->group('DRIVE-006');

test("the Shell's sandbox time shows on the Usage page as Shell", function () {
    $shell = shellFor($this->user);
    SandboxSession::factory()->create(['user_id' => $this->user->id, 'organization_id' => $this->organization->id, 'project_id' => $shell->id, 'started_at' => now()->subHours(2), 'ended_at' => now()->subHour()]);

    $this->actingAs($this->user)->get(route('usage.index', ['range' => '24h']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('sandboxes.projects.0.name', 'Shell')
            ->where('sandboxes.projects.0.seconds', 3600));
})->group('DRIVE-006', 'USAGE-002');
