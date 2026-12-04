<?php

use App\Models\User;
use Inertia\Testing\AssertableInertia;

test('pages carry the Sentry browser settings when the install sets a DSN', function () {
    config([
        'services.sentry_frontend.dsn' => 'https://key@o1.ingest.sentry.io/2',
        'sentry.environment' => null,
        'sentry.release' => 'abc123',
        'sentry.traces_sample_rate' => 0.1,
    ]);

    $this->actingAs(User::factory()->create())->get(route('profile.edit'))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('sentry', [
            'dsn' => 'https://key@o1.ingest.sentry.io/2',
            'environment' => 'testing',
            'release' => 'abc123',
            'tracesSampleRate' => 0.1,
        ]));
})->group('ADMIN-009');

test('pages carry no Sentry settings when the install sets no DSN', function () {
    config(['services.sentry_frontend.dsn' => null]);

    $this->get(route('login'))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('sentry', null));
})->group('ADMIN-009');

test('the server sends nothing to Sentry without a DSN', function () {
    expect(config('sentry.dsn'))->toBeNull()
        ->and(app('sentry')->getClient()?->getOptions()->getDsn())->toBeNull();
})->group('ADMIN-009');
