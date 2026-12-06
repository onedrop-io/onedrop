<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `/cli` is a page for browsers and the install script for curl (HOME-008, WT-001), so both answers say they vary by
 * Accept and no cache hands one to the other. It sits outside HandleInertiaRequests, which replaces `Vary`.
 */
class VaryInstallScriptOnAccept
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if ($request->routeIs('install-script')) {
            // One Vary line, kept with what's there (X-Inertia), so caches and tests read it whole.
            $response->setVary(implode(', ', array_unique([...$response->getVary(), 'Accept'])));
        }

        return $response;
    }
}
