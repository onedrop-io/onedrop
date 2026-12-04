<?php

namespace App\Http\Middleware;

use App\Sandbox\Agents\AiCredits;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureAgentConnected
{
    /**
     * Send users without a connected AI to onboarding. Where the install offers AI credits (CREDIT-001) it's asked once,
     * after signing up, and they can choose to start on the credits instead.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && ! $user->agentConnections()->exists() && ($user->ai_onboarded_at === null || ! app(AiCredits::class)->enabled())) {
            return to_route('onboarding.ai');
        }

        return $next($request);
    }
}
