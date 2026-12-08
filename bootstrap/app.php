<?php

use App\Http\Middleware\BlockWhileImpersonating;
use App\Http\Middleware\EnsureAgentConnected;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\KeepOnComputer;
use App\Http\Middleware\LimitSandboxWaits;
use App\Http\Middleware\OnlySandboxCallsThroughTunnel;
use App\Http\Middleware\PreventRequestForgery;
use App\Http\Middleware\RecordUserActivity;
use App\Http\Middleware\RequirePasswordIfSet;
use App\Http\Middleware\RequireTwoFactor;
use App\Http\Middleware\ResolveOrganization;
use App\Http\Middleware\UseBuiltAssetsForRemoteRequests;
use App\Http\Middleware\UseDesktopToken;
use App\Http\Middleware\UseTaskSandbox;
use App\Http\Middleware\VaryInstallScriptOnAccept;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Inertia\Support\Header;
use Sentry\Laravel\Integration;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->encryptCookies(except: ['appearance', 'theme-light', 'theme-dark', 'sidebar_state', 'sidebar_width', 'open_project']);
        $middleware->validateCsrfTokens(except: ['sandbox-events/*']);
        // An agent's events carry text exactly as written: a streamed piece of a reply starts with its space, and
        // command output keeps its blank lines (AGT-017).
        $middleware->trimStrings(except: [fn (Request $request) => $request->is('sandbox-events/*')]);
        $middleware->convertEmptyStringsToNull(except: [fn (Request $request) => $request->is('sandbox-events/*')]);

        // Cloud sandboxes reach a local install through a public tunnel (SBX-015) that serves nothing else.
        $middleware->prepend(OnlySandboxCallsThroughTunnel::class);

        // Saved file contents must reach the sandbox byte for byte (trailing newlines included).
        $middleware->trimStrings(except: [
            fn (Request $request) => $request->isMethod('PUT') && $request->is('projects/*/files'),
            fn (Request $request) => $request->is('projects/*/database/*'),
        ]);

        // Database cells keep the difference between an empty string and NULL.
        $middleware->convertEmptyStringsToNull(except: [
            fn (Request $request) => $request->is('projects/*/database/*'),
        ]);

        // A local reverse proxy (Caddy, `tailscale funnel`) forwards the real scheme and host.
        // On Laravel Cloud, leave it to Laravel, which trusts Cloud's load balancer.
        if (! laravel_cloud()) {
            $middleware->trustProxies(at: ['127.0.0.1', '::1']);
        }

        // The desktop app's token (DESK-001) names the session, so it's read before the session starts.
        $middleware->prependToPriorityList(StartSession::class, UseDesktopToken::class);

        // It needs the address's organization bound to its model first.
        $middleware->appendToPriorityList(SubstituteBindings::class, ResolveOrganization::class);

        $middleware->alias([
            'agent.connected' => EnsureAgentConnected::class,
            'organization' => ResolveOrganization::class,
            // Someone who signs in only with a provider has no password to confirm before setting up two-factor sign-in
            // or a passkey (AUTH-002, AUTH-004).
            'password.confirm' => RequirePasswordIfSet::class,
        ]);

        $middleware->web(replace: [
            Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class => PreventRequestForgery::class,
        ], append: [
            UseDesktopToken::class,
            LimitSandboxWaits::class,
            UseBuiltAssetsForRemoteRequests::class,
            HandleAppearance::class,
            VaryInstallScriptOnAccept::class,
            HandleInertiaRequests::class,
            BlockWhileImpersonating::class,
            RequireTwoFactor::class,
            RecordUserActivity::class,
            UseTaskSandbox::class,
            KeepOnComputer::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Unhandled exceptions go to Sentry when the install sets SENTRY_LARAVEL_DSN (ADMIN-009); without one, nowhere.
        Integration::handles($exceptions);

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // A background reload (polling, live updates) of a page that's gone, like a project just deleted in this
        // or another tab, leaves for the dashboard instead of showing a 404 (PRJ-003).
        $exceptions->render(function (NotFoundHttpException $e, Request $request) {
            if ($request->isMethod('GET') && $request->inertia() && $request->hasHeader(Header::PARTIAL_COMPONENT)) {
                return to_route('dashboard');
            }
        });
    })->create();
