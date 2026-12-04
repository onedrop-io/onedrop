<?php

use App\Enums\OrganizationRole;
use App\Models\Impersonation;
use App\Models\Organization;
use App\Models\Project;
use App\Models\Sandbox;
use App\Models\User;
use App\Sandbox\Gateway;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * Someone in the install's one organization, which requires two-factor sign-in.
 */
function memberWhoMustUseTwoFactor(array $attributes = []): User
{
    $user = User::factory()->create($attributes);
    $user->currentOrganization()->update(['require_two_factor' => true]);

    return $user;
}

function addPasskey(User $user): void
{
    $user->passkeys()->create(['name' => 'Mac', 'credential_id' => Str::random(32), 'credential' => []]);
}

/**
 * Two-factor columns as Fortify leaves them once an authenticator app is confirmed.
 *
 * @return array<string, mixed>
 */
function confirmedTwoFactor(): array
{
    return [
        'two_factor_secret' => encrypt('secret'),
        'two_factor_recovery_codes' => encrypt(json_encode(['code-1'])),
        'two_factor_confirmed_at' => now(),
    ];
}

test('someone who must use two-factor and has none is sent to set it up, and comes back afterwards', function () {
    $user = memberWhoMustUseTwoFactor();

    $this->actingAs($user)->get(route('usage.index'))->assertRedirect(route('two-factor.required'));

    $this->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('two-factor.required'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('auth/two-factor-required')
            ->where('done', false)
            ->where('organizations', [$user->currentOrganization()->name]));

    // Still sent back here until it's set up.
    $this->post(route('two-factor.required.continue'))->assertRedirect(route('two-factor.required'));

    $user->forceFill(confirmedTwoFactor())->save();

    $this->post(route('two-factor.required.continue'))->assertRedirect(route('usage.index'));
    $this->get(route('usage.index'))->assertOk();
})->group('AUTH-004');

test('a passkey or a confirmed authenticator app counts, an unconfirmed one does not', function () {
    $withPasskey = memberWhoMustUseTwoFactor();
    addPasskey($withPasskey);
    $withApp = memberWhoMustUseTwoFactor(confirmedTwoFactor());
    $unconfirmed = memberWhoMustUseTwoFactor([...confirmedTwoFactor(), 'two_factor_confirmed_at' => null]);

    $this->actingAs($withPasskey)->get(route('usage.index'))->assertOk();
    $this->actingAs($withApp)->get(route('usage.index'))->assertOk();
    $this->actingAs($unconfirmed)->get(route('usage.index'))->assertRedirect(route('two-factor.required'));
})->group('AUTH-004');

test('nobody is asked when their organizations do not require it', function () {
    $this->actingAs(User::factory()->create())->get(route('usage.index'))->assertOk();
})->group('AUTH-004');

test('one organization requiring it is enough, wherever the person goes', function () {
    config(['app.multi_tenant' => true]);
    $user = User::factory()->create();
    Organization::factory()->create()->addMember($user, OrganizationRole::Member);
    Organization::factory()->create(['require_two_factor' => true])->addMember($user, OrganizationRole::Member);

    expect($user->mustUseTwoFactor())->toBeTrue();
})->group('AUTH-004');

test('platform admins must use it on a production install only', function () {
    $admin = User::factory()->admin()->create();

    expect($admin->mustUseTwoFactor())->toBeFalse();

    app()->instance('env', 'production');

    expect($admin->mustUseTwoFactor())->toBeTrue()
        ->and(User::factory()->create()->mustUseTwoFactor())->toBeFalse();
})->group('AUTH-004');

test('an unverified account verifies its email first', function () {
    $this->actingAs(memberWhoMustUseTwoFactor(['email_verified_at' => null]))
        ->get(route('usage.index'))
        ->assertRedirect(route('verification.notice'));
})->group('AUTH-004');

test('setting it up, confirming a password and logging out still work before it is set up', function () {
    $this->actingAs(memberWhoMustUseTwoFactor())
        ->withSession(['auth.password_confirmed_at' => time()])
        ->post(route('two-factor.enable'))
        ->assertRedirect();

    $this->get(route('password.confirm'))->assertOk();
    $this->post(route('logout'))->assertRedirect();
    $this->assertGuest();
})->group('AUTH-004');

test('JSON and API requests are refused, not redirected', function () {
    $user = memberWhoMustUseTwoFactor();

    $this->actingAs($user)->getJson(route('usage.index'))->assertForbidden()->assertJson(['message' => 'Set up two-factor sign-in first.']);

    $token = $user->createToken('Mac', ['desktop'])->plainTextToken;
    $this->withToken($token)->getJson(route('api.desktop.activity'))->assertForbidden();
    // Signing the desktop app out still works.
    $this->withToken($token)->deleteJson(route('api.desktop.token.destroy'))->assertSuccessful();
})->group('AUTH-004');

test('the desktop app cannot be signed in to before it is set up', function () {
    $this->actingAs(memberWhoMustUseTwoFactor())
        ->get(route('desktop.authorize', ['redirect_uri' => 'http://127.0.0.1:5000/callback']))
        ->assertRedirect(route('two-factor.required'));
})->group('AUTH-004');

test('the sandbox gateway refuses a pass from someone who must set it up first', function () {
    config(['sandbox.gateway_domain' => 'onedrop.example.com']);
    $owner = User::factory()->create();
    $sandbox = Sandbox::factory()->for(Project::factory()->for($owner))->create(['preview_url' => 'http://127.0.0.1:32800']);
    $host = "preview-{$sandbox->id}.onedrop.example.com";
    $pass = app(Gateway::class)->pass($owner->id, app(Gateway::class)->parse($host));

    $authorize = fn () => $this->withHeaders(['X-Forwarded-Host' => $host])->withCookie(Gateway::COOKIE, $pass)->get(route('sandbox-gateway.authorize'));

    $authorize()->assertOk();

    $sandbox->project->organization->update(['require_two_factor' => true]);
    $sandbox->project->organization->addMember($owner, OrganizationRole::Member);

    $authorize()->assertUnauthorized()->assertHeader('X-OneDrop-Gateway', 'login-required; reason=two-factor');
})->group('AUTH-004');

test('the last second factor cannot be removed while it is required', function () {
    $appOnly = memberWhoMustUseTwoFactor(confirmedTwoFactor());

    $this->actingAs($appOnly)->withSession(['auth.password_confirmed_at' => time()])
        ->delete(route('two-factor.disable'))
        ->assertSessionHasErrors('two_factor');
    expect($appOnly->fresh()->hasEnabledTwoFactorAuthentication())->toBeTrue();

    $passkeyOnly = memberWhoMustUseTwoFactor();
    addPasskey($passkeyOnly);

    $this->actingAs($passkeyOnly)->withSession(['auth.password_confirmed_at' => time()])
        ->delete(route('passkey.destroy', $passkeyOnly->passkeys()->sole()))
        ->assertSessionHasErrors('passkey');
    expect($passkeyOnly->passkeys()->count())->toBe(1);
})->group('AUTH-004');

test('a second factor can be removed when another remains or none is required', function () {
    $both = memberWhoMustUseTwoFactor(confirmedTwoFactor());
    addPasskey($both);

    $this->actingAs($both)->withSession(['auth.password_confirmed_at' => time()])
        ->delete(route('two-factor.disable'))
        ->assertSessionHasNoErrors();
    expect($both->fresh()->hasEnabledTwoFactorAuthentication())->toBeFalse();

    $both->currentOrganization()->update(['require_two_factor' => false]);
    $notRequired = User::factory()->create(confirmedTwoFactor());

    $this->actingAs($notRequired)->withSession(['auth.password_confirmed_at' => time()])
        ->delete(route('two-factor.disable'))
        ->assertSessionHasNoErrors();
    expect($notRequired->fresh()->hasEnabledTwoFactorAuthentication())->toBeFalse();
})->group('AUTH-004');

test('someone without a password can set up two-factor sign-in without confirming one', function () {
    $this->actingAs(User::factory()->withoutPassword()->create())
        ->post(route('two-factor.enable'))
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $this->get(route('two-factor.qr-code'))->assertOk();
})->group('AUTH-002', 'AUTH-004');

test('owners can require it once they have it themselves, and see who does not', function () {
    config(['app.multi_tenant' => true]);
    $owner = User::factory()->create();
    $organization = Organization::factory()->create();
    $organization->addMember($owner, OrganizationRole::Owner);
    $organization->addMember(User::factory()->create(), OrganizationRole::Member);

    $this->actingAs($owner)->get(route('organizations.edit', $organization))
        ->assertInertia(fn (Assert $page) => $page
            ->where('twoFactor.required', false)
            ->where('twoFactor.you_have_it', false)
            ->where('twoFactor.members_without', 2));

    $this->put(route('organizations.two-factor.update', $organization), ['required' => true])->assertSessionHasErrors('required');
    expect($organization->fresh()->require_two_factor)->toBeFalse();

    $owner->forceFill(confirmedTwoFactor())->save();

    $this->put(route('organizations.two-factor.update', $organization), ['required' => true])->assertRedirect(route('organizations.edit', $organization));
    expect($organization->fresh()->require_two_factor)->toBeTrue();

    $this->get(route('organizations.edit', $organization))->assertInertia(fn (Assert $page) => $page->where('twoFactor.members_without', 1));

    $this->put(route('organizations.two-factor.update', $organization), ['required' => false]);
    expect($organization->fresh()->require_two_factor)->toBeFalse();
})->group('AUTH-004', 'ORG-005');

test('members cannot change it', function () {
    config(['app.multi_tenant' => true]);
    $organization = Organization::factory()->create();
    $member = User::factory()->create(confirmedTwoFactor());
    $organization->addMember($member, OrganizationRole::Member);

    $this->actingAs($member)->put(route('organizations.two-factor.update', $organization), ['required' => true])->assertForbidden();
})->group('AUTH-004', 'ORG-005');

test('resetting the two-factor of someone who must use it signs them out everywhere', function () {
    config(['session.driver' => 'database']);
    $admin = User::factory()->admin()->create(confirmedTwoFactor());
    $user = memberWhoMustUseTwoFactor([...confirmedTwoFactor(), 'remember_token' => 'old-token']);
    DB::table('sessions')->insert(['id' => 'abc', 'user_id' => $user->id, 'payload' => '', 'last_activity' => now()->getTimestamp()]);

    $this->actingAs($admin)->delete(route('users.two-factor.destroy', $user))->assertRedirect(route('users.show', $user));

    expect($user->fresh()->hasEnabledTwoFactorAuthentication())->toBeFalse()
        ->and($user->fresh()->remember_token)->not->toBe('old-token')
        ->and(DB::table('sessions')->where('user_id', $user->id)->exists())->toBeFalse();
})->group('AUTH-004', 'USR-002');

test('resetting it for someone who need not use it leaves them signed in', function () {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create([...confirmedTwoFactor(), 'remember_token' => 'old-token']);

    $this->actingAs($admin)->delete(route('users.two-factor.destroy', $user));

    expect($user->fresh()->remember_token)->toBe('old-token');
})->group('AUTH-004', 'USR-002');

test('an admin impersonating someone is not asked to set it up for them', function () {
    $admin = User::factory()->admin()->create(confirmedTwoFactor());
    $user = memberWhoMustUseTwoFactor();

    $this->actingAs($admin)->post(route('users.impersonate', $user));

    expect(session(Impersonation::SESSION_KEY))->not->toBeNull();
    $this->get(route('usage.index'))->assertOk();
})->group('AUTH-004', 'USR-003');

test('signing in with a password goes straight to setting it up, without confirming the password again', function () {
    $user = memberWhoMustUseTwoFactor();

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password']);

    $this->get(route('two-factor.required'))->assertOk();
})->group('AUTH-004');
