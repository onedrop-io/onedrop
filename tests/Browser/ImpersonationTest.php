<?php

use App\Enums\OrganizationRole;
use App\Models\AgentConnection;
use App\Models\Organization;
use App\Models\Project;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;

beforeEach(function () {
    $this->seed(DatabaseSeeder::class);
});

test('an admin can impersonate a user from their page and stop', function () {
    AgentConnection::factory()->for(User::where('email', 'dev@example.com')->sole())->create();
    $sam = User::where('email', 'sam@example.com')->sole();

    visit('/login')
        ->fill('email', 'dev@example.com')
        ->fill('password', 'password')
        ->press('@login-button')
        ->assertPathIs(orgPath())
        ->navigate("/users/{$sam->id}")
        ->click('@impersonate')
        ->click('@impersonate-confirm')
        ->assertSeeIn('@impersonation-banner', "signed in as {$sam->name}")
        ->click('@stop-impersonating')
        ->assertPathIs("/users/{$sam->id}")
        ->assertSee('You are signed in as yourself again.')
        ->assertSeeIn('@user-details', 'Impersonations (1)')
        ->assertNoJavaScriptErrors();
})->group('USR-003');

test('closing settings after impersonating goes to the dashboard, not the user\'s project', function () {
    AgentConnection::factory()->for(User::where('email', 'dev@example.com')->sole())->create();
    $sam = User::where('email', 'sam@example.com')->sole();
    AgentConnection::factory()->for($sam)->create();

    // Sam's project is in an organization the admin isn't in, so it's theirs to open only while impersonating.
    $organization = Organization::createNamed("Sam's organization");
    $organization->addMember($sam, OrganizationRole::Owner);
    $sam->switchOrganization($organization);
    $project = Project::factory()->for($sam)->create(['organization_id' => $organization->id, 'name' => 'Sam app']);

    visit('/login')
        ->fill('email', 'dev@example.com')
        ->fill('password', 'password')
        ->press('@login-button')
        ->assertPathIs(orgPath())
        ->navigate("/users/{$sam->id}")
        ->click('@impersonate')
        ->click('@impersonate-confirm')
        ->click('Sam app')
        ->assertPathIs("/projects/{$project->id}")
        ->click('@stop-impersonating')
        ->assertPathIs("/users/{$sam->id}")
        ->keys('@settings-modal', 'Escape')
        ->assertPathIs(orgPath())
        ->assertMissing('@settings-modal')
        ->assertNoJavaScriptErrors();
})->group('USR-003', 'SET-001');
