<?php

use App\Enums\DriveSpaceKind;
use App\Enums\HomeFolder;
use App\Enums\OrganizationRole;
use App\Enums\ProjectKind;
use App\Models\AgentConnection;
use App\Models\DriveItem;
use App\Models\Organization;
use App\Models\Project;
use App\Models\Sandbox;
use App\Models\User;
use App\Sandbox\Drive\Drive;
use App\Sandbox\Drive\DriveSync;
use App\Sandbox\Drive\HomeSync;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('local');

    $this->user = User::factory()->has(AgentConnection::factory())->create();
    $this->organization = $this->user->currentOrganization();
    $this->drive = app(Drive::class);
    $this->homes = app(HomeSync::class);
    $this->home = $this->homes->space($this->user, $this->organization);

    $this->project = Project::factory()->for($this->user)->create(['organization_id' => $this->organization->id]);
    $this->sandbox = Sandbox::factory()->for($this->project)->create();
});

/** A request from a sandbox's home daemon, with its token. */
function fromHomeDaemon(object $test, Sandbox $sandbox): object
{
    return $test->withToken(DriveSync::token($sandbox));
}

/** A file in Home, through Drive's own upload. */
function homeFile(object $test, string $name, string $contents, ?DriveItem $parent = null, ?int $mode = null): DriveItem
{
    $token = $test->drive->startUpload($test->organization, strlen($contents));
    $test->drive->receivePart($token, 0, $contents);

    return $test->drive->finishUpload($token, $test->home, $parent, $name, null, mode: $mode);
}

/** Upload $contents as a home daemon would, and finish it with $fields. */
function sendHomeFile(object $test, Sandbox $sandbox, string $contents, array $fields): object
{
    $upload = fromHomeDaemon($test, $sandbox)->postJson(route('home-sync.uploads', $sandbox), ['size' => strlen($contents)])->json('upload');
    $test->call('PUT', route('home-sync.uploads.part', [$sandbox, 0]), [], [], [], [
        'HTTP_AUTHORIZATION' => 'Bearer '.DriveSync::token($sandbox),
        'HTTP_X_ONEDROP_UPLOAD' => $upload,
    ], $contents)->assertOk();

    return fromHomeDaemon($test, $sandbox)->postJson(route('home-sync.files', $sandbox), ['upload' => $upload, 'space' => 'home', ...$fields]);
}

test("a project's sandbox keeps its owner's whole home folder, and Drive's daemon doesn't see it", function () {
    $settings = homeFile($this, '.gitconfig', "[user]\n");

    fromHomeDaemon($this, $this->sandbox)->getJson(route('home-sync.state', [$this->sandbox, 'after' => 0]))
        ->assertOk()
        ->assertJsonPath('places', [['key' => 'home', 'dir' => '.']])
        ->assertJsonPath('items.0.name', '.gitconfig');

    fromHomeDaemon($this, $this->sandbox)->getJson(route('drive-sync.state', [$this->sandbox, 'after' => 0]))
        ->assertJsonMissing(['name' => '.gitconfig']);
    fromHomeDaemon($this, $this->sandbox)->get(route('drive-sync.items.content', [$this->sandbox, $settings->id]))->assertNotFound();
})->group('DRIVE-005');

test('a task copy keeps the same home folder as Main', function () {
    $task = $this->project->tasks()->create(['title' => 'Fix the header']);
    $copy = Sandbox::factory()->create(['project_id' => $this->project->id, 'task_id' => $task->id]);

    fromHomeDaemon($this, $copy)->getJson(route('home-sync.state', $copy))
        ->assertJsonPath('places.0.key', 'home');
    expect($this->homes->placeFor($copy)['space']->is($this->home))->toBeTrue();
})->group('DRIVE-005');

test("someone else's project never reaches this user's home folder", function () {
    $mine = homeFile($this, '.npmrc', 'token');
    $other = User::factory()->create();
    $this->organization->addMember($other);
    $theirs = Sandbox::factory()->for(Project::factory()->for($other)->create(['organization_id' => $this->organization->id]))->create();

    fromHomeDaemon($this, $theirs)->getJson(route('home-sync.state', [$theirs, 'after' => 0]))
        ->assertJsonMissing(['name' => '.npmrc']);
    fromHomeDaemon($this, $theirs)->get(route('home-sync.items.content', [$theirs, $mine->id]))->assertNotFound();
    fromHomeDaemon($this, $theirs)->deleteJson(route('home-sync.items.destroy', [$theirs, $mine->id]))->assertOk();

    expect($mine->fresh()->trashed_at)->toBeNull();
    $this->getJson(route('home-sync.state', $this->sandbox))->assertForbidden();
})->group('DRIVE-005');

test('a project gets all, some or none of the home folder; a computer always gets all of it', function () {
    $this->project->update(['home_folder' => HomeFolder::Some, 'home_items' => ['.claude', '.gitconfig']]);
    fromHomeDaemon($this, $this->sandbox)->getJson(route('home-sync.state', $this->sandbox))
        ->assertJsonPath('places.0.only', ['.claude', '.gitconfig']);

    $this->project->update(['home_folder' => HomeFolder::None, 'home_items' => null]);
    fromHomeDaemon($this, $this->sandbox)->getJson(route('home-sync.state', $this->sandbox))->assertJsonPath('places', []);

    // Only its owner can open a computer, so a project's choice doesn't apply to it (DRIVE-006).
    $computer = Sandbox::factory()->for(Project::factory()->for($this->user)->create(['organization_id' => $this->organization->id, 'kind' => ProjectKind::Computer, 'home_folder' => HomeFolder::None]))->create();
    fromHomeDaemon($this, $computer)->getJson(route('home-sync.state', $computer))
        ->assertJsonPath('places.0.key', $this->home->key())
        ->assertJsonPath('places.0.only', null);
})->group('DRIVE-005', 'DRIVE-006');

test('in the home folder the newest change wins, with no conflicted copy, and a file keeps its permissions', function () {
    $claude = $this->drive->createFolder($this->home, null, '.claude', null);
    $credentials = homeFile($this, '.credentials.json', 'old', $claude, 0600);

    // Another sandbox refreshed it meanwhile: this sandbox's version, based on the older revision, still replaces it.
    $this->drive->finishUpload(tap($this->drive->startUpload($this->organization, 7), fn ($token) => $this->drive->receivePart($token, 0, 'refresh')), $this->home, $claude, '.credentials.json', null, replacing: $credentials, baseRevision: $credentials->revision);

    sendHomeFile($this, $this->sandbox, 'newest', [
        'parent_id' => $claude->id, 'name' => '.credentials.json', 'item_id' => $credentials->id, 'base_revision' => $credentials->revision, 'mode' => 0600,
    ])->assertOk()
        ->assertJsonPath('id', $credentials->id)
        ->assertJsonPath('name', '.credentials.json')
        ->assertJsonPath('mode', 0600);

    expect(DriveItem::query()->where('parent_id', $claude->id)->live()->pluck('name')->all())->toBe(['.credentials.json'])
        ->and(Storage::disk('local')->get($credentials->fresh()->blob))->toBe('newest');

    // A file made in two sandboxes at once: the later one replaces it too.
    sendHomeFile($this, $this->sandbox, 'mine', ['name' => '.bashrc'])->assertOk();
    sendHomeFile($this, $this->sandbox, 'later', ['name' => '.bashrc'])->assertOk()->assertJsonPath('name', '.bashrc');
    expect(DriveItem::query()->in($this->home)->live()->whereNull('parent_id')->pluck('name')->sort()->values()->all())->toBe(['.bashrc', '.claude']);
})->group('DRIVE-005');

test('the home folder counts toward the organization\'s Drive limit and never shows in Drive', function () {
    homeFile($this, '.zshrc', str_repeat('x', 10));

    expect($this->drive->usage($this->organization))->toBe(10)
        ->and($this->drive->spacesFor($this->user, $this->organization)->contains(fn ($space) => $space->kind === DriveSpaceKind::Home))->toBeFalse();
})->group('DRIVE-005');

test('the owner chooses what of their home folder the project gets', function () {
    homeFile($this, '.gitconfig', '[user]');
    $this->drive->createFolder($this->home, null, '.claude', null);

    $this->actingAs($this->user)->getJson(route('projects.home-folder.show', $this->project))
        ->assertOk()
        ->assertJson(['home_folder' => 'all', 'home_items' => [], 'available' => ['.claude', '.gitconfig'], 'owner' => true]);

    $this->patchJson(route('projects.home-folder.update', $this->project), ['home_folder' => 'some', 'home_items' => ['.claude']])
        ->assertOk()
        ->assertJson(['home_folder' => 'some', 'home_items' => ['.claude']]);
    expect($this->project->fresh()->home_items)->toBe(['.claude']);

    // Picking "only some" before ticking anything gets nothing yet.
    $this->patchJson(route('projects.home-folder.update', $this->project), ['home_folder' => 'some'])->assertOk()->assertJson(['home_items' => []]);
    expect(app(HomeSync::class)->placeFor($this->sandbox->fresh()))->toBeNull();
    $this->patchJson(route('projects.home-folder.update', $this->project), ['home_folder' => 'all', 'home_items' => ['../etc']])->assertOk()->assertJson(['home_items' => []]);

    $this->patchJson(route('projects.home-folder.update', $this->project), ['home_folder' => 'none', 'home_items' => ['.claude']])->assertOk();
    expect($this->project->fresh())->home_folder->toBe(HomeFolder::None)->home_items->toBeNull();
})->group('DRIVE-005');

test("only the owner can change it, and it names the organization's owners and admins who can open the project", function () {
    $admin = User::factory()->has(AgentConnection::factory())->create(['name' => 'Avery Admin']);
    $this->organization->members()->syncWithoutDetaching([$admin->id => ['role' => OrganizationRole::Admin->value]]);
    $admin->forgetOrganizationRoles();
    $this->organization->members()->syncWithoutDetaching([User::factory()->create(['name' => 'Morgan Member'])->id => ['role' => OrganizationRole::Member->value]]);

    $this->actingAs($this->user)->getJson(route('projects.home-folder.show', $this->project))
        ->assertJsonPath('others', ['Avery Admin']);

    $this->actingAs($admin)->getJson(route('projects.home-folder.show', $this->project))
        ->assertOk()
        ->assertJson(['owner' => false, 'available' => []]);
    $this->actingAs($admin)->patchJson(route('projects.home-folder.update', $this->project), ['home_folder' => 'all'])->assertForbidden();
})->group('DRIVE-005');

test('settings list what is in the home folder with sizes, and deleting an item takes it from every sandbox', function () {
    $claude = $this->drive->createFolder($this->home, null, '.claude', null);
    homeFile($this, 'settings.json', str_repeat('s', 30), $claude);
    homeFile($this, '.credentials.json', str_repeat('c', 12), $claude);
    $gitconfig = homeFile($this, '.gitconfig', str_repeat('g', 5));

    $this->actingAs($this->user)->get(route('home-folder.index'))
        ->assertInertia(fn ($page) => $page->component('settings/home-folder')
            ->where('items.0.name', '.claude')
            ->where('items.0.size', 42)
            ->where('items.0.folder', true)
            ->where('items.1.name', '.gitconfig')
            ->where('items.1.size', 5));

    $this->delete(route('home-folder.destroy', $gitconfig->id))->assertRedirect();
    expect($gitconfig->fresh()->trashed_at)->not->toBeNull();

    $feed = fromHomeDaemon($this, $this->sandbox)->getJson(route('home-sync.state', [$this->sandbox, 'after' => $gitconfig->revision - 1]))->json('items');
    expect(collect($feed)->firstWhere('id', $gitconfig->id)['trashed'])->toBeTrue();
})->group('DRIVE-005');

test("nobody else can delete from someone's home folder", function () {
    $gitconfig = homeFile($this, '.gitconfig', 'x');
    $other = User::factory()->create();
    $this->organization->members()->syncWithoutDetaching([$other->id => ['role' => OrganizationRole::Admin->value]]);

    $this->actingAs($other)->delete(route('home-folder.destroy', $gitconfig->id))->assertNotFound();

    expect($gitconfig->fresh()->trashed_at)->toBeNull();
})->group('DRIVE-005');

test('a home folder belongs to one organization', function () {
    config(['app.multi_tenant' => true]);
    homeFile($this, '.gitconfig', 'x');
    $acme = Organization::createNamed('Acme');
    $acme->addMember($this->user);
    $project = Project::factory()->for($this->user)->create(['organization_id' => $acme->id]);
    $sandbox = Sandbox::factory()->for($project)->create();

    fromHomeDaemon($this, $sandbox)->getJson(route('home-sync.state', [$sandbox, 'after' => 0]))
        ->assertJsonPath('places.0.key', 'home')
        ->assertJsonMissing(['name' => '.gitconfig']);
})->group('DRIVE-005');
