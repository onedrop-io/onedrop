<?php

use App\Models\AgentConnection;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use PragmaRX\Google2FA\Google2FA;

beforeEach(function () {
    $this->seed(DatabaseSeeder::class);
    $this->dev = User::where('email', 'dev@example.com')->sole();
    AgentConnection::factory()->for($this->dev)->create();
});

test('the dev user turns on required two-factor, and a member sets it up after signing in, then goes on', function () {
    $this->dev->forceFill([
        'two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'),
        'two_factor_recovery_codes' => encrypt(json_encode(['code-1'])),
        'two_factor_confirmed_at' => now(),
    ])->save();
    $organization = $this->dev->currentOrganization();

    $this->actingAs($this->dev);

    visit("/o/{$organization->slug}/settings")
        ->assertSee('Two-factor sign-in')
        ->assertSeeIn('@organization-two-factor-members-without', 'member doesn’t have two-factor sign-in yet')
        ->click('@organization-two-factor')
        ->assertSee('Two-factor sign-in is now required.')
        ->assertNoJavaScriptErrors();

    expect($organization->fresh()->require_two_factor)->toBeTrue();

    auth()->logout();

    $page = visit('/login')
        ->fill('email', 'sam@example.com')
        ->fill('password', 'password')
        ->press('@login-button')
        ->assertPathIs('/two-factor/required')
        ->assertSee('Secure your account')
        ->assertSee("{$organization->name} requires two-factor sign-in.")
        ->press('Enable 2FA')
        ->assertSee('Enable two-factor authentication')
        ->press('Continue');

    $secret = decrypt(User::where('email', 'sam@example.com')->sole()->two_factor_secret);

    $page->type('code', (new Google2FA)->getCurrentOtp($secret))
        ->press('Confirm')
        ->assertSee('Your account is secured')
        ->click('@two-factor-continue')
        // Where signing in was going: Sam has no AI connection yet.
        ->assertPathIs('/onboarding/ai')
        ->assertNoJavaScriptErrors();
})->group('AUTH-004');
