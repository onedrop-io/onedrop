<?php

use App\Enums\ProjectKind;
use App\Models\AgentConnection;
use App\Models\Project;
use App\Models\Sandbox;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;

beforeEach(function () {
    $this->seed(DatabaseSeeder::class);
    $this->user = User::where('email', 'dev@example.com')->sole();
    AgentConnection::factory()->for($this->user)->create();
});

test('the dev user opens their Shell from the foot of the sidebar, beside Drive, and sees it start', function () {
    visit('/login')
        ->fill('email', 'dev@example.com')
        ->fill('password', 'password')
        ->press('@login-button')
        ->assertPathIs(orgPath())
        ->assertPresent('@sidebar-drive')
        ->click('@sidebar-shell')
        ->assertPathIs(orgPath('/shell'))
        ->assertSee('Starting your Shell…')
        ->click('@shell-menu')
        ->assertPresent('@shell-home-folder')
        ->click('@shell-reset')
        ->assertSee('Reset your Shell?')
        ->click('@shell-reset-confirm')
        ->assertSee('Your Shell was reset.')
        ->assertNoJavaScriptErrors();

    expect($this->user->shells()->count())->toBe(1);
})->group('DRIVE-006');

test("a running Shell fills the page with its terminal, in the home folder's tmux session", function () {
    $shell = Project::factory()->for($this->user)->create([
        'organization_id' => $this->user->currentOrganization()->id,
        'kind' => ProjectKind::Shell,
        'name' => 'Shell',
    ]);
    Sandbox::factory()->for($shell)->create(['external_id' => 'ctr', 'shell_url' => 'http://127.0.0.1:9/']);

    $this->actingAs($this->user);

    $page = visit(orgPath('/shell'))
        ->assertPresent('@shell-frame')
        ->assertMissing('@shell-placeholder')
        ->assertNoJavaScriptErrors();

    expect($page->script("document.querySelector('[data-test=shell-frame]').getAttribute('src')"))
        ->toContain('arg=session&arg=home');
})->group('DRIVE-006');
