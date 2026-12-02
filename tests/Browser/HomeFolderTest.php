<?php

use App\Enums\HomeFolder;
use App\Models\AgentConnection;
use App\Models\Project;
use App\Models\Sandbox;
use App\Models\User;
use App\Sandbox\Drive\Drive;
use App\Sandbox\Drive\HomeSync;
use Illuminate\Support\Facades\Storage;

test('the dev user sees their home folder, picks what a project gets, and deletes an item', function () {
    Storage::fake('local');
    $user = User::factory()->has(AgentConnection::factory())->create(['name' => 'Dev User', 'email' => 'dev@example.com']);
    $organization = $user->currentOrganization();
    $project = Project::factory()->for($user)->create(['organization_id' => $organization->id]);
    Sandbox::factory()->for($project)->create(['preview_url' => null]);

    $drive = app(Drive::class);
    $home = app(HomeSync::class)->space($user, $organization);
    $claude = $drive->createFolder($home, null, '.claude', null);
    $token = $drive->startUpload($organization, 2);
    $drive->receivePart($token, 0, '{}');
    $drive->finishUpload($token, $home, $claude, '.credentials.json', null);
    $token = $drive->startUpload($organization, 6);
    $drive->receivePart($token, 0, '[user]');
    $drive->finishUpload($token, $home, null, '.gitconfig', null);

    $this->actingAs($user);

    $page = visit("/projects/{$project->id}?tool=home")
        ->resize(1500, 1000)
        ->click('@tab-tools')
        ->click('@tool-home')
        ->assertVisible('@home-folder-panel')
        ->assertAttribute('@home-folder-all', 'aria-checked', 'true')
        ->click('@home-folder-some')
        ->assertAttribute('@home-folder-some', 'aria-checked', 'true')
        ->assertSeeIn('@home-folder-items', '.claude')
        ->assertSeeIn('@home-folder-items', '.gitconfig')
        ->click('[data-test="home-folder-item-.claude"]')
        ->assertAttribute('[data-test="home-folder-item-.claude"]', 'data-state', 'checked');

    $page->assertNoJavaScriptErrors();

    expect($project->fresh())->home_folder->toBe(HomeFolder::Some)->home_items->toBe(['.claude']);

    visit('/settings/home-folder')
        ->assertSee('Home folder')
        ->assertSee('.claude')
        ->assertSee('.gitconfig')
        ->click('@home-folder-delete')
        ->click('@home-folder-confirm-delete')
        ->assertSee('Deleted from your home folder')
        ->assertDontSee('.claude')
        ->assertNoJavaScriptErrors();

    expect($claude->fresh()->trashed_at)->not->toBeNull();
})->group('DRIVE-005');
