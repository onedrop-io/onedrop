<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\TwoFactorAuthenticationRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Fortify\Features;

/**
 * "Secure your account" (AUTH-004): where someone who must use two-factor sign-in and doesn't is sent to set it up.
 */
class TwoFactorRequiredController extends Controller
{
    /**
     * Offer a passkey or an authenticator app; once one is set up, the recovery codes and a way on.
     */
    public function show(TwoFactorAuthenticationRequest $request): Response
    {
        $user = $request->user();

        $request->ensureStateIsValid();

        return Inertia::render('auth/two-factor-required', [
            'canManageTwoFactor' => Features::canManageTwoFactorAuthentication(),
            'canManagePasskeys' => Features::canManagePasskeys(),
            'requiresConfirmation' => Features::optionEnabled(Features::twoFactorAuthentication(), 'confirm'),
            'twoFactorEnabled' => $user->hasEnabledTwoFactorAuthentication(),
            'passkeys' => SecurityController::passkeys($user),
            'done' => $user->hasTwoFactor(),
            // Who asks for it: the organizations that require it, or the install for a platform admin.
            'organizations' => $user->organizations()->where('require_two_factor', true)->pluck('name')->all(),
        ]);
    }

    /**
     * Go on to the page they were sent here from, once it's set up.
     */
    public function continue(Request $request): RedirectResponse
    {
        if ($request->user()->needsTwoFactorSetup()) {
            return to_route('two-factor.required');
        }

        return redirect()->intended(route('dashboard', absolute: false));
    }
}
