<?php

use App\Models\AgentConnection;
use App\Models\GitHubAuthorization;
use App\Models\GitHubInstallation;
use App\Models\User;

beforeEach(function () {
    config(['services.github_app' => [
        'id' => '12345', 'slug' => 'onedrop-test', 'client_id' => 'Iv1.client', 'client_secret' => 'app-secret',
        'private_key' => 'unused', 'webhook_secret' => 'hook-secret',
    ]]);

    $this->user = User::factory()->has(AgentConnection::factory())->create(['email' => 'robin@example.com']);
    GitHubInstallation::factory()->for($this->user)->create();
    GitHubAuthorization::factory()->for($this->user)->create();
});

test('it shows the steps after sign-up to an account again, keeping its connections', function () {
    $this->artisan('onboarding:reset', ['email' => 'robin@example.com'])
        ->expectsOutputToContain('skipped: an AI is connected')
        ->expectsOutputToContain('skipped: already connected to GitHub')
        ->assertSuccessful();

    $user = $this->user->fresh();
    expect($user->ai_onboarded_at)->toBeNull()
        ->and($user->github_onboarded_at)->toBeNull()
        ->and($user->agentConnections()->count())->toBe(1);
})->group('AI-001', 'GIT-032');

test('with --disconnect both steps show, and the account lands on the AI one', function () {
    $this->artisan('onboarding:reset', ['email' => 'robin@example.com', '--disconnect' => true])
        ->doesntExpectOutputToContain('skipped')
        ->assertSuccessful();

    expect($this->user->agentConnections()->exists())->toBeFalse()
        ->and($this->user->githubInstallations()->exists())->toBeFalse()
        ->and($this->user->githubAuthorization()->exists())->toBeFalse();

    $this->actingAs($this->user)->get(route('dashboard'))->assertRedirect(route('onboarding.ai'));
})->group('AI-001', 'GIT-032');

test('it refuses in production and for an unknown email', function () {
    $this->artisan('onboarding:reset', ['email' => 'nobody@example.com'])->assertFailed();

    app()->detectEnvironment(fn () => 'production');
    $this->artisan('onboarding:reset', ['email' => 'robin@example.com'])->assertFailed();

    expect($this->user->fresh()->github_onboarded_at)->not->toBeNull();
})->group('AI-001', 'GIT-032');

test('visiting /onboarding/restart locally shows every step again, even with GitHub connected', function () {
    $this->actingAs($this->user)->get(route('onboarding.restart'))
        ->assertRedirect(route('onboarding.ai'));

    expect($this->user->fresh()->ai_onboarded_at)->toBeNull();

    // Connected already, yet asked, and Connect GitHub signs in again rather than opening GitHub's install page.
    $this->actingAs($this->user->fresh())->followingRedirects()->get(route('dashboard'))
        ->assertInertia(fn ($page) => $page->component('onboarding/github'));
    $this->get(route('github-app.install', ['onboarding' => 1]))
        ->assertRedirect('https://github.com/login/oauth/authorize?'.http_build_query(['client_id' => 'Iv1.client', 'state' => session('github_app.state')]));

    // Skipping ends it: a connected account isn't asked again.
    $this->post(route('onboarding.github.skip'));
    expect(session('onboarding_restarted'))->toBeNull();
})->group('AI-001', 'GIT-032');

test('/onboarding/restart doesn\'t exist outside local development', function () {
    app()->detectEnvironment(fn () => 'production');

    $this->actingAs($this->user)->get(route('onboarding.restart'))->assertNotFound();

    expect($this->user->fresh()->github_onboarded_at)->not->toBeNull();
})->group('AI-001', 'GIT-032');
