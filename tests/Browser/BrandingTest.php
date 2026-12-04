<?php

use App\Models\AgentConnection;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;

test('the dev user sees the OneDrop name and links after logging in', function () {
    config(['app.expose_source' => true]);
    $this->seed(DatabaseSeeder::class);
    AgentConnection::factory()->for(User::where('email', 'dev@example.com')->sole())->create();

    visit('/login')
        ->fill('email', 'dev@example.com')
        ->fill('password', 'password')
        ->press('@login-button')
        ->assertPathIs(orgPath())
        ->assertTitleContains('OneDrop')
        ->assertSee('onedrop')
        ->assertPresent('[data-test="sidebar-home"] [data-test="onedrop-mark"]')
        ->assertDontSee('Laravel')
        ->click('@sidebar-menu-button')
        ->click('@help-menu')
        ->assertAttribute('a[href="https://github.com/onedrop-io/onedrop"]', 'target', '_blank')
        ->assertPresent('a[href="https://docs.onedrop.io/introduction"]')
        ->assertNoJavaScriptErrors();
})->group('BRAND-001', 'HOME-007');

test('without the source exposed, Help has no Repository link', function () {
    $this->seed(DatabaseSeeder::class);
    AgentConnection::factory()->for(User::where('email', 'dev@example.com')->sole())->create();
    $this->actingAs(User::where('email', 'dev@example.com')->sole());

    visit(orgPath())
        ->click('@sidebar-menu-button')
        ->click('@help-menu')
        ->assertPresent('a[href="https://docs.onedrop.io/introduction"]')
        ->assertNotPresent('a[href="https://github.com/onedrop-io/onedrop"]')
        ->assertNoJavaScriptErrors();
})->group('BRAND-001', 'HOME-007');

test('the favicon is the OneDrop mark', function () {
    expect(file_get_contents(public_path('favicon.svg')))
        ->toContain('#ff9f2e')
        ->not->toContain('M12 2.5c');

    $this->get('/login')->assertSee('/favicon.svg', false);
})->group('BRAND-001');
