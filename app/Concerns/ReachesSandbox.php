<?php

namespace App\Concerns;

use App\Models\Sandbox;
use Illuminate\Http\JsonResponse;

/**
 * Workspace requests into a project's sandbox (SBX-007, SBX-014). Something a person did (a POST, PUT or DELETE: saving
 * a file, a commit, running the tests) is their use: it keeps the sandbox awake, waking it if it slept. A read (a GET,
 * many of them a panel's polling) never wakes it nor keeps it up: asleep, it answers that it's asleep instead.
 */
trait ReachesSandbox
{
    /**
     * The answer for a read that found the sandbox asleep, or null to go on.
     */
    protected function asleep(Sandbox $sandbox): ?JsonResponse
    {
        if (! request()->isMethodSafe()) {
            $sandbox->used();

            return null;
        }

        return $sandbox->isAwake() ? null : self::asleepResponse();
    }

    /**
     * What a read gets from a sleeping sandbox: the workspace wakes it as soon as someone uses the page.
     */
    public static function asleepResponse(): JsonResponse
    {
        return response()->json(['message' => __('The sandbox is asleep. It wakes as soon as you use the page.'), 'asleep' => true], 409);
    }
}
