<?php

namespace App\Http\Controllers;

use App\Actions\Auth\DeviceCodeSignIn;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Where someone enters the code `onedrop login --device` shows (WT-001), and allows that computer in.
 */
class DeviceCodeController extends Controller
{
    public function show(Request $request, DeviceCodeSignIn $signIn): Response
    {
        $code = DeviceCodeSignIn::normalise((string) $request->query('code', ''));

        return Inertia::render('auth/device-code', [
            'email' => $request->user()->email,
            'code' => $code !== '' ? $code : null,
            'device' => $code !== '' ? $signIn->pending($code) : null,
            'done' => $request->session()->get('device_done'),
        ]);
    }

    public function store(Request $request, DeviceCodeSignIn $signIn): RedirectResponse
    {
        $validated = $request->validate(['code' => ['required', 'string', 'max:20'], 'allow' => ['required', 'boolean']]);
        $code = DeviceCodeSignIn::normalise($validated['code']);

        if ($signIn->pending($code) === null) {
            throw ValidationException::withMessages(['code' => __('That code didn\'t work. Check it, or run onedrop login --device again.')]);
        }

        // Only a code that came from a computer is asked about: the person first sees which one.
        if (! $request->boolean('confirmed')) {
            return to_route('device.show', ['code' => $code]);
        }

        $signIn->decide($code, $request->user(), (bool) $validated['allow']);

        return to_route('device.show')->with('device_done', $validated['allow'] ? 'allowed' : 'denied');
    }
}
