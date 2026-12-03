<?php

use App\Enums\BuildMode;
use App\Enums\MessageRole;
use App\Models\AgentConnection;
use App\Models\Project;
use App\Models\Sandbox;
use App\Models\User;
use App\Sandbox\Agents\AgentRunner;
use App\Sandbox\Agents\FakeAgentRunner;
use App\Sandbox\Providers\FakeSandboxProvider;
use App\Sandbox\SandboxProvider;
use Database\Seeders\DatabaseSeeder;

beforeEach(function () {
    app()->instance(SandboxProvider::class, new FakeSandboxProvider);
    app()->instance(AgentRunner::class, new FakeAgentRunner);
});

test('a first-time user picks Simple and starts with less, but nothing is out of reach, then switches to Advanced', function () {
    $user = User::factory()->has(AgentConnection::factory())->create();
    $project = Project::factory()->for($user)->create(['name' => 'Orders']);
    Sandbox::factory()->for($project)->create();
    $project->messages()->create(['role' => MessageRole::User, 'content' => 'Add an orders page']);
    $project->messages()->create(['role' => MessageRole::Activity, 'content' => 'Editing resources/js/pages/orders/index.tsx']);
    $project->messages()->create(['role' => MessageRole::Activity, 'content' => 'Creating resources/js/pages/orders/show.tsx']);
    $this->actingAs($user);

    visit(orgPath())
        ->assertSeeIn('@mode-chooser', 'How do you like to build?')
        ->assertVisible('@agent-pickers')
        ->click('@mode-simple')
        ->assertMissing('@mode-chooser')
        ->assertAttribute('@mode-switch-simple', 'aria-pressed', 'true')
        ->assertVisible('@agent-pickers')
        ->assertDontSee('Sales CRM')
        ->click('@way-template')
        ->assertSee('Sales CRM')
        ->click('@way-existing')
        ->assertDontSee('Sales CRM')
        ->assertMissing('@repository-input')
        ->assertMissing('#composer-prompt')
        ->assertNoJavaScriptErrors();

    expect($user->fresh()->build_mode)->toBe(BuildMode::Simple);

    $page = visit("/projects/{$project->id}")
        ->assertSee('Building the orders page')
        ->assertDontSee('resources/js/pages/orders')
        ->assertVisible('@git-actions')
        ->assertVisible('@agent-pickers')
        // The workspace's Shell tab; the sidebar's own Shell (DRIVE-006) is always there.
        ->assertMissing('@tab-shell')
        ->assertMissing('@files-panel');

    // Not open to begin with, but never out of reach, and remembered (PRJ-013).
    $page->click('@add-tab')
        ->click('@add-tab-shell')
        ->assertVisible('@tab-shell')
        ->click('@toggle-files')
        ->assertVisible('@files-panel');

    $page->navigate("/projects/{$project->id}")
        ->assertVisible('@tab-shell')
        ->assertVisible('@files-panel');

    // Both steps are "Building the orders page", so it shows once.
    expect($page->script("document.querySelectorAll('[data-test=message-activity]').length"))->toBe(1);

    $page->click('@sidebar-menu-button')
        ->click('@mode-menu')
        ->click('@mode-menu-advanced')
        ->assertVisible('@git-actions')
        ->assertVisible('@tab-shell')
        ->assertSee('Editing resources/js/pages/orders/index.tsx')
        ->assertNoJavaScriptErrors();

    expect($user->fresh()->build_mode)->toBe(BuildMode::Advanced);
})->group('PRJ-013');

test('in Advanced mode, "Something that exists" offers their own repository above the free apps', function () {
    $this->seed(DatabaseSeeder::class);
    AgentConnection::factory()->for(User::where('email', 'dev@example.com')->sole())->create();

    visit('/login')
        ->fill('email', 'dev@example.com')
        ->fill('password', 'password')
        ->press('@login-button')
        ->assertMissing('@mode-chooser')
        ->assertAttribute('@mode-switch-advanced', 'aria-pressed', 'true')
        ->assertVisible('@agent-pickers')
        ->click('@way-existing')
        ->assertVisible('@repository-input')
        ->assertSee('Or install a free app')
        ->assertNoJavaScriptErrors();
})->group('PRJ-013', 'PRJ-009');

test('switching to Simple shows the chat once, then hiding it is remembered', function () {
    $user = User::factory()->has(AgentConnection::factory())->create(['build_mode' => BuildMode::Advanced]);
    $project = Project::factory()->for($user)->create();
    Sandbox::factory()->for($project)->create();
    $this->actingAs($user);

    $page = visit("/projects/{$project->id}")
        ->click('@toggle-chat')
        ->assertMissing('#composer-content')
        ->click('@sidebar-menu-button')
        ->click('@mode-menu')
        ->click('@mode-menu-simple')
        ->assertVisible('#composer-content');

    expect($user->fresh()->build_mode)->toBe(BuildMode::Simple);

    $page->click('@toggle-chat')
        ->assertMissing('#composer-content');

    $page->navigate("/projects/{$project->id}")
        ->assertMissing('#composer-content')
        ->assertAttribute('@toggle-chat', 'aria-label', 'Show chat')
        ->assertNoJavaScriptErrors();
})->group('PRJ-013', 'LAYOUT-001');
