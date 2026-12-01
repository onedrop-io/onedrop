<?php

use App\Models\User;
use Inertia\Testing\AssertableInertia;

test('pages carry the LogRocket app ID in production when the install sets one', function () {
    config(['services.logrocket.app_id' => 'nnm/onedropio']);
    app()->detectEnvironment(fn () => 'production');

    $this->actingAs(User::factory()->create())->get(route('profile.edit'))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('logRocket', ['appId' => 'nnm/onedropio', 'proxyUrl' => null]));
})->group('ADMIN-008');

test('pages carry the proxy address when the install sends recordings through one', function () {
    config(['services.logrocket.app_id' => 'nnm/onedropio', 'services.logrocket.proxy_url' => 'https://edge.onedrop.io/']);
    app()->detectEnvironment(fn () => 'production');

    $this->get(route('login'))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('logRocket', ['appId' => 'nnm/onedropio', 'proxyUrl' => 'https://edge.onedrop.io']));
})->group('ADMIN-008');

test('pages carry no LogRocket settings when the install sets none', function () {
    config(['services.logrocket.app_id' => null]);

    $this->get(route('login'))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('logRocket', null));
})->group('ADMIN-008');

test('pages carry no LogRocket settings outside production, even with an app ID', function () {
    config(['services.logrocket.app_id' => 'nnm/onedropio']);

    $this->get(route('login'))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('logRocket', null));
})->group('ADMIN-008');
