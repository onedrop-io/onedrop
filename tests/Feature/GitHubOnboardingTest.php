<?php

use App\Models\AgentConnection;
use App\Models\GitHubAuthorization;
use App\Models\GitHubInstallation;
use App\Models\SocialAccount;
use App\Models\User;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Http::preventStrayRequests();

    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($key, $pem);

    config(['services.github_app' => [
        'id' => '12345', 'slug' => 'onedrop-test', 'client_id' => 'Iv1.client', 'client_secret' => 'app-secret',
        'private_key' => $pem, 'webhook_secret' => 'hook-secret',
    ]]);

    $this->user = User::factory()->newSignUp()->has(AgentConnection::factory())->create();
    $this->actingAs($this->user);
});

test('a new sign-up is asked about GitHub before the new-project page, once', function () {
    $this->followingRedirects()->get(route('dashboard'))
        ->assertInertia(fn ($page) => $page
            ->component('onboarding/github')
            ->where('connectUrl', route('github-app.install', ['onboarding' => 1]))
            ->where('signedInWithGitHub', false)
            ->where('error', null));

    $this->post(route('onboarding.github.skip'))->assertRedirect(route('dashboard'));

    expect($this->user->fresh()->github_onboarded_at)->not->toBeNull();
    $this->followingRedirects()->get(route('dashboard'))
        ->assertInertia(fn ($page) => $page->component('projects/create'));
})->group('GIT-032');

test('nobody is asked without a GitHub App, nor anyone already past the step', function () {
    config(['services.github_app' => []]);
    $this->followingRedirects()->get(route('dashboard'))
        ->assertInertia(fn ($page) => $page->component('projects/create'));

    $this->get(route('onboarding.github'))->assertRedirect(route('dashboard'));
})->group('GIT-032');

test('someone already connected to the GitHub App skips the step without seeing it', function () {
    GitHubInstallation::factory()->for($this->user)->create(['installation_id' => 777]);
    GitHubAuthorization::factory()->for($this->user)->create(['access_token' => 'ghu_user']);

    $this->followingRedirects()->get(route('dashboard'))
        ->assertInertia(fn ($page) => $page->component('projects/create'));

    expect($this->user->fresh()->github_onboarded_at)->not->toBeNull();
})->group('GIT-032');

test('someone who signed in with GitHub is told it takes one more click', function () {
    SocialAccount::factory()->for($this->user)->create(['provider' => 'github']);

    $this->get(route('onboarding.github'))
        ->assertInertia(fn ($page) => $page->where('signedInWithGitHub', true));
})->group('GIT-032');

test('connecting from the step finishes it and asks whether to start from one of their repositories', function () {
    $this->get(route('github-app.install', ['onboarding' => 1]));
    expect(session('github_app.onboarding'))->toBeTrue();

    Http::fake([
        'github.com/login/oauth/access_token' => Http::response(['access_token' => 'ghu_new']),
        'api.github.com/user' => Http::response(['login' => 'dev']),
        'api.github.com/user/installations*' => Http::response(['installations' => [
            ['id' => 777, 'account' => ['login' => 'dev', 'type' => 'User', 'avatar_url' => null], 'repository_selection' => 'all'],
        ]]),
    ]);

    $this->get(route('github-app.callback', ['state' => session('github_app.state'), 'code' => 'oauth-code']))
        ->assertRedirect(route('onboarding.repository'));

    expect($this->user->fresh()->github_onboarded_at)->not->toBeNull()
        ->and(session('github_app'))->toBeNull();

});

test('the repository step lists the repositories they can start from, newest first, without empty ones', function () {
    GitHubInstallation::factory()->for($this->user)->create(['installation_id' => 777]);
    GitHubAuthorization::factory()->for($this->user)->create(['access_token' => 'ghu_user']);
    Http::fake([
        'api.github.com/user/installations/777/repositories*' => Http::response(['repositories' => [
            ['full_name' => 'dev/old-site', 'name' => 'old-site', 'default_branch' => 'main', 'clone_url' => 'https://github.com/dev/old-site.git', 'private' => false, 'size' => 10, 'html_url' => 'https://github.com/dev/old-site', 'pushed_at' => '2025-01-01T00:00:00Z'],
            ['full_name' => 'dev/empty', 'name' => 'empty', 'default_branch' => 'main', 'clone_url' => 'https://github.com/dev/empty.git', 'private' => false, 'size' => 0, 'html_url' => 'https://github.com/dev/empty', 'pushed_at' => '2026-10-01T00:00:00Z'],
            ['full_name' => 'dev/timer', 'name' => 'timer', 'default_branch' => 'main', 'clone_url' => 'https://github.com/dev/timer.git', 'private' => true, 'size' => 10, 'html_url' => 'https://github.com/dev/timer', 'pushed_at' => '2026-09-20T10:00:00Z'],
        ]]),
    ]);

    $this->get(route('onboarding.repository'))
        ->assertInertia(fn ($page) => $page
            ->component('onboarding/repository')
            ->missing('repositories')
            ->loadDeferredProps(fn ($page) => $page
                ->where('repositories.error', null)
                ->where('repositories.list.0.full_name', 'dev/timer')
                ->where('repositories.list.0.private', true)
                ->where('repositories.list.1.full_name', 'dev/old-site')
                ->count('repositories.list', 2)));
})->group('GIT-032', 'PRJ-009');

test('the repository step is only for someone connected to GitHub', function () {
    $this->get(route('onboarding.repository'))->assertRedirect(route('dashboard'));
})->group('GIT-032');

test('a cancelled connection asks again, with the reason, and can still be skipped', function () {
    $this->get(route('github-app.install', ['onboarding' => 1]));

    $this->get(route('github-app.callback', ['state' => session('github_app.state'), 'error' => 'access_denied']))
        ->assertRedirect(route('onboarding.github'));

    expect($this->user->fresh()->github_onboarded_at)->toBeNull();
    $this->get(route('onboarding.github'))
        ->assertInertia(fn ($page) => $page->where('error', 'GitHub sign-in was cancelled.'));
})->group('GIT-032');
