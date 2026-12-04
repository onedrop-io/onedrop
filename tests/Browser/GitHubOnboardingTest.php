<?php

use App\Models\AgentConnection;
use App\Models\GitHubAuthorization;
use App\Models\GitHubInstallation;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->seed(DatabaseSeeder::class);

    // A GitHub App is set up; only its settings matter here, nothing is sent to GitHub.
    config(['services.github_app' => [
        'id' => '12345', 'slug' => 'onedrop-test', 'client_id' => 'Iv1.client', 'client_secret' => 'app-secret',
        'private_key' => 'unused', 'webhook_secret' => 'hook-secret',
    ]]);
});

test('a new sign-up is asked about GitHub, and can skip it to the new-project prompt', function () {
    $user = User::factory()->newSignUp()->has(AgentConnection::factory())->create(['name' => 'Robin Lee']);

    visit('/login')
        ->fill('email', $user->email)
        ->fill('password', 'password')
        ->press('@login-button')
        ->assertPathIs('/onboarding/github')
        ->assertSee('Do you use GitHub?')
        ->assertSee('Not sure what GitHub is?')
        ->assertAttributeContains('@connect-github', 'href', '/github/install?onboarding=1')
        ->press('@skip-github')
        ->assertPathIs(orgPath())
        ->assertSee('Robin, what are we working on today?')
        ->assertNoJavaScriptErrors();

    expect($user->fresh()->github_onboarded_at)->not->toBeNull();
})->group('AUTH-002', 'GIT-032');

test('just connected to GitHub, they\'re asked whether to start from one of their repositories, and can say not now', function () {
    $user = User::factory()->has(AgentConnection::factory())->create(['name' => 'Robin Lee']);
    GitHubInstallation::factory()->for($user)->create(['installation_id' => 777]);
    GitHubAuthorization::factory()->for($user)->create(['access_token' => 'ghu_user']);
    Http::fake([
        'api.github.com/user/installations/777/repositories*' => Http::response(['repositories' => collect([
            ['team-timer', true, '2026-12-03T10:00:00Z'], ['bakery-site', false, '2026-11-28T10:00:00Z'], ['dotfiles', false, '2026-10-02T10:00:00Z'],
        ])->map(fn (array $repository) => [
            'full_name' => "robin/{$repository[0]}", 'name' => $repository[0], 'private' => $repository[1], 'pushed_at' => $repository[2],
            'size' => 10, 'default_branch' => 'main', 'clone_url' => "https://github.com/robin/{$repository[0]}.git", 'html_url' => "https://github.com/robin/{$repository[0]}",
        ])->all()]),
    ]);

    $this->actingAs($user);

    visit('/onboarding/repository')
        ->assertSee('Start from one of your repositories?')
        ->assertSeeIn('@onboarding-repositories', 'robin/team-timer')
        ->assertSeeIn('@onboarding-repositories', 'robin/dotfiles')
        ->click('@skip-repository')
        ->assertPathIs(orgPath())
        ->assertSee('Robin, what are we working on today?')
        ->assertNoJavaScriptErrors();
})->group('GIT-032');
