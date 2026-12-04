<?php

namespace App\Http\Middleware;

use App\Models\Impersonation;
use App\Models\User;
use Closure;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Someone who must use two-factor sign-in and doesn't (AUTH-004) is sent to set it up before anything else, and
 * someone who must use it can't remove their last second factor.
 */
class RequireTwoFactor
{
    /**
     * Routes that still work before it's set up: setting it up, confirming a password first, verifying an email,
     * signing out, and an admin going back to their own account.
     */
    public const ALLOWED_ROUTES = [
        'two-factor.required',
        'two-factor.required.continue',
        'logout',
        'password.confirm',
        'password.confirm.store',
        'password.confirmation',
        'verification.notice',
        'verification.verify',
        'verification.send',
        'impersonation.destroy',
        'api.desktop.token.destroy',
    ];

    /**
     * Route name prefixes that still work before it's set up: Fortify's two-factor and passkey routes.
     */
    public const ALLOWED_PREFIXES = ['two-factor.', 'passkey.'];

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof User || $this->impersonating($request)) {
            return $next($request);
        }

        $this->keepLastSecondFactor($request, $user);

        if ($this->allowed($request) || $this->waitingForEmailVerification($user) || ! $user->needsTwoFactorSetup()) {
            return $next($request);
        }

        if ($request->is('api/*') || ($request->expectsJson() && ! $request->inertia())) {
            return response()->json(['message' => __('Set up two-factor sign-in first.')], 403);
        }

        // Come back here once it's set up, unless this was a background request.
        if ($request->isMethod('GET') && ! $request->ajax() && $request->hasSession()) {
            $request->session()->put('url.intended', $request->fullUrl());
        }

        return redirect()->route('two-factor.required');
    }

    /**
     * Refuse turning off the authenticator app or deleting a passkey when it's the last second factor of someone who
     * must use one.
     *
     * @throws ValidationException
     */
    protected function keepLastSecondFactor(Request $request, User $user): void
    {
        $route = $request->route()?->getName();

        $removesLast = match ($route) {
            'two-factor.disable' => $user->hasEnabledTwoFactorAuthentication() && ! $user->passkeys()->exists(),
            'passkey.destroy' => ! $user->hasEnabledTwoFactorAuthentication() && $user->passkeys()->count() <= 1,
            default => false,
        };

        if ($removesLast && $user->mustUseTwoFactor()) {
            throw ValidationException::withMessages([
                $route === 'passkey.destroy' ? 'passkey' : 'two_factor' => __('Your account requires two-factor sign-in. Add another passkey or an authenticator app first.'),
            ]);
        }
    }

    protected function allowed(Request $request): bool
    {
        $name = (string) $request->route()?->getName();

        return in_array($name, self::ALLOWED_ROUTES, true)
            || array_any(self::ALLOWED_PREFIXES, fn (string $prefix) => str_starts_with($name, $prefix));
    }

    /**
     * The email comes first: an unverified account can't reach anything that matters yet.
     */
    protected function waitingForEmailVerification(User $user): bool
    {
        return $user instanceof MustVerifyEmail && ! $user->hasVerifiedEmail();
    }

    /**
     * An admin signed in as someone else (USR-003) already signed in with their own second factor, and can't change
     * the person's anyway.
     */
    protected function impersonating(Request $request): bool
    {
        return $request->hasSession() && $request->session()->has(Impersonation::SESSION_KEY);
    }
}
