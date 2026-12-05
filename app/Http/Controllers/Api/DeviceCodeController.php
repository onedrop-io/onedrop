<?php

namespace App\Http\Controllers\Api;

use App\Actions\Auth\DeviceCodeSignIn;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Laravel\Sanctum\NewAccessToken;

/**
 * `onedrop login --device` (WT-001): a code to enter in any browser, then a token once it's allowed.
 */
class DeviceCodeController extends Controller
{
    public function store(Request $request, DeviceCodeSignIn $signIn): JsonResponse
    {
        $validated = $request->validate(['name' => ['nullable', 'string', 'max:200']]);
        $name = Str::limit(Str::squish((string) ($validated['name'] ?? '')), 80, '') ?: __('A computer');

        return response()->json([
            ...$signIn->start($name),
            'verification_uri' => route('device.show'),
        ])->header('Cache-Control', 'no-store');
    }

    public function token(Request $request, DeviceCodeSignIn $signIn): JsonResponse
    {
        $validated = $request->validate(['device_code' => ['required', 'string', 'max:200']]);
        $result = $signIn->exchange($validated['device_code']);

        if ($result instanceof NewAccessToken) {
            return response()->json(['token' => $result->plainTextToken])->header('Cache-Control', 'no-store');
        }

        return match ($result) {
            'pending' => response()->json(['error' => 'authorization_pending'], 428),
            'denied' => response()->json(['error' => 'access_denied'], 403),
            default => response()->json(['error' => 'expired_token'], 410),
        };
    }
}
