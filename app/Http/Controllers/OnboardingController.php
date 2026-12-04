<?php

namespace App\Http\Controllers;

use App\Enums\SocialProvider;
use App\Http\Controllers\Settings\AgentConnectionController;
use App\Models\User;
use App\Sandbox\Agents\AiCredits;
use App\Sandbox\GitException;
use App\Sandbox\GitHubApp;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class OnboardingController extends Controller
{
    /**
     * Ask a new user to connect their AI.
     */
    public function ai(Request $request, AiCredits $credits): Response
    {
        return Inertia::render('onboarding/ai', [
            'connections' => AgentConnectionController::connectionsFor($request->user()),
            // Where the install offers AI credits, they can start on those instead (CREDIT-001).
            'creditsEnabled' => $credits->enabled(),
        ]);
    }

    /**
     * Start on the install's AI credits instead of connecting their own AI; it stays a choice in Settings → AI.
     */
    public function skipAi(Request $request, AiCredits $credits): RedirectResponse
    {
        abort_unless($credits->enabled(), 404);

        $request->user()->forceFill(['ai_onboarded_at' => now()])->save();

        return to_route('dashboard');
    }

    /**
     * Whether a new user should be asked about GitHub before the new-project page (GIT-032): once, and only when the
     * install has a GitHub App. Someone already connected to it is marked done without being asked, except after
     * `/onboarding/restart`, which shows every step.
     */
    public static function needsGitHub(User $user, GitHubApp $github): bool
    {
        if ($user->github_onboarded_at !== null || ! $github->configured()) {
            return false;
        }

        if (! session('onboarding_restarted') && $user->githubInstallations()->exists() && $github->userToken($user) !== null) {
            static::finishGitHub($user);

            return false;
        }

        return true;
    }

    /**
     * Past the GitHub step: connected, or skipped.
     */
    public static function finishGitHub(User $user): void
    {
        $user->forceFill(['github_onboarded_at' => now()])->save();
        session()->forget('onboarding_restarted');
    }

    /**
     * Ask a new user to connect GitHub, in words someone who's never heard of it can skip past (GIT-032).
     */
    public function github(Request $request, GitHubApp $github): Response|RedirectResponse
    {
        if (! static::needsGitHub($request->user(), $github)) {
            return to_route('dashboard');
        }

        return Inertia::render('onboarding/github', [
            'connectUrl' => route('github-app.install', ['onboarding' => 1]),
            'signedInWithGitHub' => $request->user()->socialAccounts()->where('provider', SocialProvider::GitHub)->exists(),
            'error' => $request->session()->get('github_onboarding_error'),
        ]);
    }

    /**
     * Just connected GitHub in the step before: start from one of their repositories, or not now (GIT-032).
     */
    public function repository(Request $request, GitHubApp $github): Response|RedirectResponse
    {
        $user = $request->user();

        if (! $github->configured() || $user->githubInstallations()->doesntExist() || $github->userToken($user) === null) {
            return to_route('dashboard');
        }

        return Inertia::render('onboarding/repository', [
            // After the page shows, since it asks GitHub about each installation.
            'repositories' => Inertia::defer(function () use ($user, $github) {
                try {
                    return ['list' => GitHubAppController::importableFor($user, $github), 'error' => null];
                } catch (GitException $e) {
                    return ['list' => [], 'error' => $e->getMessage()];
                }
            }),
            'addUrl' => route('github-app.install'),
        ]);
    }

    /**
     * Not now: GitHub can still be connected later, from the new-project page or a project's Source Control.
     */
    public function skipGitHub(Request $request): RedirectResponse
    {
        static::finishGitHub($request->user());

        return to_route('dashboard');
    }

    /**
     * Local only: go through the steps after sign-up again, to try them without signing up each time. Every step
     * shows, even with an AI or GitHub already connected, so Connect GitHub leads on to the repository step;
     * `php artisan onboarding:reset --disconnect` makes it a real new sign-up instead.
     */
    public function restart(Request $request): RedirectResponse
    {
        abort_unless(app()->environment('local', 'testing'), 404);

        $request->user()->forceFill(['ai_onboarded_at' => null, 'github_onboarded_at' => null])->save();
        $request->session()->put('onboarding_restarted', true);

        // Straight to the AI step, which shows even with an AI connected; its Continue leads on to GitHub's.
        return to_route('onboarding.ai');
    }
}
