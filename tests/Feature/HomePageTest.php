<?php

use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    config(['app.multi_tenant' => true]);
});

test('guests see the home page', function () {
    $this->get(route('home'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('welcome')->where('auth.user', null));
})->group('HOME-001');

test('logged-in users see the home page with their account', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('home'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('welcome')->where('auth.user.id', $user->id));
})->group('HOME-001');

test('pages include link preview tags for social sharing', function () {
    $this->get(route('home'))
        ->assertOk()
        ->assertSee('<meta property="og:title" content="OneDrop: vibe-code apps for production">', false)
        ->assertSee('<meta property="og:image" content="'.asset('images/og.png').'">', false)
        ->assertSee('<meta name="twitter:card" content="summary_large_image">', false);

    expect(public_path('images/og.png'))->toBeFile();
})->group('HOME-002');

test('a self-hosted install has no home page: guests go to log in', function () {
    config(['app.multi_tenant' => false]);

    $this->get(route('home'))->assertRedirect(route('login'));
})->group('HOME-005');

test('a self-hosted install has no home page: signed-in users go to their dashboard', function () {
    config(['app.multi_tenant' => false]);

    $this->actingAs(User::factory()->create())
        ->get(route('home'))
        ->assertRedirect(route('dashboard'));
})->group('HOME-005');

test('the home page animation has its own page, on every install', function (bool $isMultiTenant) {
    config(['app.multi_tenant' => $isMultiTenant]);

    $this->get(route('universe'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('universe'));
})->with(['hosted' => true, 'self-hosted' => false])->group('HOME-006');

test('pages say whether the install exposes its source, off by default', function () {
    $this->get(route('home'))
        ->assertInertia(fn (Assert $page) => $page->where('exposeSource', false));

    config(['app.expose_source' => true]);

    $this->get(route('home'))
        ->assertInertia(fn (Assert $page) => $page->where('exposeSource', true));
})->group('HOME-007');

test('the home page features the first recipes', function () {
    $this->get(route('home'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('welcome')
            ->where('recipes.0.slug', 'first-app-with-your-ai')
            ->where('recipes.0.title', 'Your first app, on the AI you already pay for'));
})->group('HOME-001', 'RECIPE-001');
