<?php

use App\Enums\MessageRole;
use App\Enums\ProjectStatus;
use App\Enums\PublishStatus;
use App\Enums\SandboxStatus;
use App\Models\AgentConnection;
use App\Models\Project;
use App\Models\Sandbox;
use App\Models\User;
use App\Sandbox\Agents\ProjectNamer;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
    $this->seed(DatabaseSeeder::class);
    $this->user = User::where('email', 'dev@example.com')->sole();
    AgentConnection::factory()->for($this->user)->create();
    $this->actingAs($this->user);
});

test('the sidebar menu pins, renames, marks unread, archives, and deletes projects', function () {
    $todo = Project::factory()->for($this->user)->create(['name' => 'Todo App', 'read_at' => now()]);
    $blog = Project::factory()->for($this->user)->create(['name' => 'Blog', 'read_at' => now()]);
    $sidebar = '[data-sidebar="sidebar"]';
    $todoMenu = '[aria-label="Actions for Todo App"]';

    $page = visit('/dashboard')
        ->assertSeeIn($sidebar, 'Todo App')
        ->assertDontSeeIn($sidebar, 'Pinned')
        ->click($todoMenu)
        ->assertSee('Mark as unread')
        ->assertSee('Copy link')
        ->click('@project-menu-pin')
        ->assertSeeIn($sidebar, 'Pinned');

    expect($todo->fresh()->pinned_at)->not->toBeNull();

    // Letters run the matching action while the menu is open.
    $page->click($todoMenu)
        ->keys('[role="menu"]', 'r')
        ->assertVisible('@project-rename-input')
        ->assertScript('document.activeElement?.dataset.test', 'project-rename-input')
        ->fill('@project-rename-input', 'Team Todos')
        ->click('@project-rename-save')
        ->assertSeeIn($sidebar, 'Team Todos')
        ->assertDontSeeIn($sidebar, 'Todo App');

    $page->click('[aria-label="Actions for Team Todos"]')
        ->click('@project-menu-unread')
        ->assertVisible('@sidebar-project-unread')
        ->click('[aria-label="Actions for Team Todos"]')
        ->assertSee('Mark as read')
        ->click('@project-menu-archive')
        ->assertDontSeeIn($sidebar, 'Team Todos')
        ->click('@sidebar-archived-toggle')
        ->assertSeeIn($sidebar, 'Team Todos');

    $page->click('[aria-label="Actions for Blog"]')
        ->click('@project-menu-delete')
        ->assertSee('Delete Blog?')
        // Enter confirms: Delete has the focus, not Cancel.
        ->assertScript('document.activeElement?.dataset.test', 'project-delete-confirm')
        ->keys('@project-delete-confirm', 'Enter')
        ->assertSee('Deleted “Blog”.')
        ->assertDontSeeIn($sidebar, 'Blog')
        ->assertNoJavaScriptErrors();

    expect(Project::find($blog->id))->toBeNull()
        ->and($todo->fresh())->name->toBe('Team Todos')
        ->archived_at->not->toBeNull()
        ->read_at->toBeNull();
})->group('PRJ-003');

test('share shows the live app link, or explains how to get one', function () {
    Project::factory()->for($this->user)->create(['name' => 'Todo App', 'publish_status' => 'live', 'published_url' => 'https://todo.example.ts.net']);
    Project::factory()->for($this->user)->create(['name' => 'Blog']);

    visit('/dashboard')
        ->click('[aria-label="Actions for Todo App"]')
        ->click('@project-menu-share')
        ->assertValue('@project-share-url', 'https://todo.example.ts.net')
        ->keys('@project-share-url', 'Escape')
        ->click('[aria-label="Actions for Blog"]')
        ->click('@project-menu-share')
        ->assertSee('Publish the app to get a link you can share.')
        ->assertNoJavaScriptErrors();
})->group('PRJ-003');

test('regenerating the title shows it is being named until the new title arrives', function () {
    $project = Project::factory()->for($this->user)->create(['name' => 'Untitled Project']);

    $page = visit('/dashboard')
        ->click('[aria-label="Actions for Untitled Project"]')
        ->click('@project-menu-regenerate')
        ->assertVisible('@sidebar-project-naming');

    $project->update(['name' => 'Team Todo Tracker']);
    ProjectNamer::doneNaming($project);

    $page->assertSeeIn('[data-sidebar="sidebar"]', 'Team Todo Tracker')
        ->assertMissing('@sidebar-project-naming')
        ->assertNoJavaScriptErrors();
})->group('PRJ-003');

test('the sidebar searches projects and starts new ones', function () {
    Project::factory()->for($this->user)->create(['name' => 'Todo App', 'read_at' => now()]);
    $invoices = Project::factory()->for($this->user)->create(['name' => 'Invoice Tracker', 'read_at' => now(), 'archived_at' => now()]);

    $page = visit('/dashboard')
        // Search is a button on the New project row, not a row of its own.
        ->assertScript("document.querySelector('[data-test=sidebar-search]').closest('li') === document.querySelector('[data-test=sidebar-new-project]').closest('li')", true)
        ->assertAttribute('@sidebar-search', 'aria-label', 'Search projects')
        ->click('@sidebar-search')
        ->assertScript('document.activeElement?.dataset.test', 'project-search-input')
        ->fill('@project-search-input', 'invoice')
        ->assertSeeIn('@project-search-result', 'Invoice Tracker')
        ->assertDontSeeIn('[role="dialog"]', 'Todo App')
        ->keys('@project-search-input', 'Enter')
        ->assertPathIs('/projects/'.$invoices->id);

    $page->assertSeeIn('@sidebar-new-project', 'New project')
        ->click('@sidebar-new-project')
        ->assertPathIs(orgPath())
        ->assertNoJavaScriptErrors();
})->group('PRJ-005');

test('the sidebar shows what each project is doing, also when collapsed', function () {
    $working = Project::factory()->for($this->user)->create(['name' => 'Todo App', 'read_at' => now(), 'status' => ProjectStatus::Working]);
    $working->messages()->create(['role' => MessageRole::User, 'content' => 'Build a todo app']);
    $working->messages()->create(['role' => MessageRole::Activity, 'content' => 'Editing routes/web.php']);
    Project::factory()->for($this->user)->create([
        'name' => 'Blog',
        'read_at' => now(),
        'publish_status' => PublishStatus::Live,
        'published_url' => 'https://blog.example.ts.net',
    ]);
    $broken = Project::factory()->for($this->user)->create(['name' => 'CRM', 'read_at' => now()]);
    Sandbox::factory()->for($broken)->create(['status' => SandboxStatus::Failed]);
    $sidebar = '[data-sidebar="sidebar"]';

    $page = visit('/dashboard')
        ->assertSeeIn($sidebar, 'Connecting the pages')
        ->assertSeeIn($sidebar, 'Sandbox failed')
        ->assertVisible('@sidebar-project-working')
        ->assertVisible('@sidebar-project-live')
        ->assertVisible('@sidebar-project-failed');

    $page->click('[data-sidebar="trigger"]')
        ->assertMissing('@sidebar-project-activity')
        ->assertScript('document.querySelectorAll(\'[data-test="sidebar-project-avatar"]\').length', 3)
        ->assertVisible('@sidebar-project-working')
        ->assertNoJavaScriptErrors();
})->group('PRJ-006');

test('a page still open on a project deleted elsewhere moves to the dashboard, not a 404', function () {
    $blog = Project::factory()->for($this->user)->create(['name' => 'Blog', 'read_at' => now(), 'status' => ProjectStatus::Working]);

    $page = visit('/projects/'.$blog->id)->assertSee('Blog');

    // As if from another tab: the page's background polling finds it gone.
    $blog->delete();

    $page->assertPathIs(orgPath())
        ->assertDontSee('404')
        ->assertDontSeeIn('nav[aria-label="breadcrumb"]', 'Blog')
        ->assertNoJavaScriptErrors();
})->group('PRJ-003');

test('deleting the open project goes to the new-project page without its name left in the header', function () {
    $blog = Project::factory()->for($this->user)->create(['name' => 'Blog', 'read_at' => now()]);

    visit('/projects/'.$blog->id)
        ->assertSeeIn('nav[aria-label="breadcrumb"]', 'Blog')
        ->click('[aria-label="Actions for Blog"]')
        ->click('@project-menu-delete')
        ->click('@project-delete-confirm')
        ->assertSee('Deleted “Blog”.')
        ->assertPathIs(orgPath())
        ->assertDontSeeIn('nav[aria-label="breadcrumb"]', 'Blog')
        ->assertNoJavaScriptErrors();
})->group('PRJ-003');

test('deleting the open project leaves its address even when the next page\'s code can\'t be fetched', function () {
    $blog = Project::factory()->for($this->user)->create(['name' => 'Blog', 'read_at' => now()]);
    $manifest = json_decode(file_get_contents(public_path('build/manifest.json')), true);
    $chunk = public_path('build/'.$manifest['resources/js/pages/projects/create.tsx']['file']);

    $page = visit('/projects/'.$blog->id)->assertSeeIn('nav[aria-label="breadcrumb"]', 'Blog');

    // A deploy replaced the build (or the dev server restarted) while the workspace was open.
    rename($chunk, "{$chunk}.hidden");

    try {
        $page->click('[aria-label="Actions for Blog"]')
            ->click('@project-menu-delete')
            ->click('@project-delete-confirm')
            ->wait(2)
            ->assertPathIs(orgPath());
    } finally {
        rename("{$chunk}.hidden", $chunk);
    }

    expect(Project::find($blog->id))->toBeNull();
})->group('PRJ-003');
