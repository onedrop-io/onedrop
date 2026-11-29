<?php

namespace App\Actions\Auth;

use App\Enums\SocialProvider;
use App\Http\Controllers\AcceptInvitationController;
use App\Jobs\SyncOrganizationSecrets;
use App\Models\Invitation;
use App\Models\SocialAccount;
use App\Models\User;
use App\Sandbox\OrganizationSecrets;
use Illuminate\Auth\Events\Registered;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Features;
use Laravel\Socialite\Contracts\User as SocialiteUser;
use Laravel\Socialite\Two\User as TwoUser;

class ResolveSocialUser
{
    /**
     * Find the users a provider sign-in belongs to: every login already connected to that provider account (several
     * when one person has a login per organization, AUTH-003), else an existing user with the same (verified) email,
     * else a new user when registration is open. Each connected login's connection is refreshed.
     *
     * @return Collection<int, User>
     *
     * @throws ValidationException
     */
    public function handle(SocialProvider $provider, SocialiteUser $identity): Collection
    {
        $connected = SocialAccount::with('user')
            ->where('provider', $provider)
            ->where('provider_id', (string) $identity->getId())
            ->orderBy('user_id')
            ->get()
            ->map(fn (SocialAccount $account) => $account->user);

        if ($connected->isNotEmpty()) {
            $connected->each(fn (User $user) => $this->link($user, $provider, $identity));

            return $connected->values();
        }

        return new Collection([$this->byEmail($provider, $identity)]);
    }

    /**
     * The user with the provider's (verified) email, or a new user when registration is open.
     *
     * @throws ValidationException
     */
    protected function byEmail(SocialProvider $provider, SocialiteUser $identity): User
    {

        $email = $identity->getEmail();

        if (blank($email)) {
            throw $this->failure(__(":provider didn't share an email address with us.", ['provider' => $provider->label()]));
        }

        $verified = $provider->emailIsVerified($identity);
        $existing = User::whereRaw('lower(email) = ?', [Str::lower($email)])->first();

        if ($existing) {
            // Only link when both sides have proven they own the address, so
            // nobody can take over an account with an unverified email.
            if (! $verified || $existing->email_verified_at === null) {
                throw $this->failure(__('An account for :email already exists. Log in to it, then connect :provider from your security settings.', [
                    'email' => $email,
                    'provider' => $provider->label(),
                ]));
            }

            $this->link($existing, $provider, $identity);

            return $existing;
        }

        if (! Features::enabled(Features::registration())) {
            throw $this->failure(__("There's no account for :email.", ['email' => $email]));
        }

        return $this->register($provider, $identity, $verified);
    }

    /**
     * Connect a provider account to a user (or refresh it on a later sign-in).
     */
    public function link(User $user, SocialProvider $provider, SocialiteUser $identity): SocialAccount
    {
        $previous = $user->socialAccounts()->where('provider', $provider)->first();
        $previousAvatar = $previous?->avatar;
        $couldReadPackages = $previous?->canReadPackages() ?? false;
        $previousToken = $previous?->token;

        $account = $user->socialAccounts()->updateOrCreate(
            ['provider' => $provider],
            ['provider_id' => (string) $identity->getId(), 'email' => $identity->getEmail(), 'avatar' => $identity->getAvatar() ?: null, ...$this->token($provider, $identity)],
        );

        // The person's projects download their private packages with it (GIT-016). Gaining or losing package access
        // reaches their running sandboxes now. A sign-in that only brings a new token doesn't touch any: the token
        // they have still works, so each gets the new one on its next use or agent run.
        if ($provider === SocialProvider::GitHub && $account->canReadPackages() !== $couldReadPackages) {
            SyncOrganizationSecrets::dispatch($user);
        } elseif ($provider === SocialProvider::GitHub && $account->token !== $previousToken) {
            app(OrganizationSecrets::class)->catchUpLater($user);
        }

        // Use the picture when the user has none, and keep it current when it came from this provider.
        if ($account->avatar && ($user->avatar === null || $user->avatar === $previousAvatar)) {
            $user->forceFill(['avatar' => $account->avatar])->save();
        }

        return $account;
    }

    /**
     * The token to keep: only GitHub's, and only when it was granted package access (GIT-016). A sign-in through the
     * GitHub App, or one where the person declined, keeps none.
     *
     * @return array{token: string|null, scopes: string|null}
     */
    protected function token(SocialProvider $provider, SocialiteUser $identity): array
    {
        $scopes = $identity instanceof TwoUser ? $identity->approvedScopes : [];

        if ($provider !== SocialProvider::GitHub || ! in_array(SocialProvider::GITHUB_PACKAGES_SCOPE, $scopes, true) || blank($identity->token)) {
            return ['token' => null, 'scopes' => null];
        }

        return ['token' => $identity->token, 'scopes' => implode(',', $scopes)];
    }

    /**
     * Create a password-less user from a provider identity.
     */
    protected function register(SocialProvider $provider, SocialiteUser $identity, bool $verified): User
    {
        if (! User::setupAllowed()) {
            throw $this->failure(__('To create the first account, open the setup link the installer printed.'));
        }

        $email = $identity->getEmail();

        $user = User::create([
            'name' => Str::limit($identity->getName() ?: $identity->getNickname() ?: Str::before($email, '@'), 255, ''),
            'email' => $email,
            'password' => null,
        ]);

        if ($verified || ! User::emailVerificationRequired()) {
            $user->forceFill(['email_verified_at' => now()])->save();
        }

        $user->becomeAdminIfFirst();

        $this->link($user, $provider, $identity);

        $invitationId = session()->pull(AcceptInvitationController::SESSION_KEY);

        if (is_int($invitationId) || is_string($invitationId)) {
            Invitation::find($invitationId)?->acceptFor($user);
        }

        event(new Registered($user));

        return $user;
    }

    /**
     * An error shown next to the provider buttons.
     */
    protected function failure(string $message): ValidationException
    {
        return ValidationException::withMessages(['social' => $message]);
    }
}
