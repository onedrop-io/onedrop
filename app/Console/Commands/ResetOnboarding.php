<?php

namespace App\Console\Commands;

use App\Models\AgentConnection;
use App\Models\User;
use App\Sandbox\Agents\AiCredits;
use App\Sandbox\GitHubApp;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Put an account back to just signed up, to try the steps after sign-up again (AI-001, GIT-032). Never in production.
 */
#[Signature('onboarding:reset {email=dev@example.com : Email of an existing user} {--disconnect : Also remove their AI connections and GitHub connection, so both steps show}')]
#[Description('Show the steps after sign-up (AI, GitHub) to an account again, for trying them locally')]
class ResetOnboarding extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(AiCredits $credits, GitHubApp $github): int
    {
        if (app()->isProduction()) {
            $this->components->error('Not in production: this is for trying the sign-up steps locally.');

            return self::FAILURE;
        }

        $user = User::where('email', $this->argument('email'))->first();

        if (! $user) {
            $this->components->error("No user with the email {$this->argument('email')}.");

            return self::FAILURE;
        }

        $user->forceFill(['ai_onboarded_at' => null, 'github_onboarded_at' => null])->save();

        if ($this->option('disconnect')) {
            $user->agentConnections()->get()->each(fn (AgentConnection $connection) => $connection->delete());
            $user->githubAuthorization()->delete();
            $user->githubInstallations()->delete();
        }

        $this->components->info("{$user->name} is back to just signed up. Open /dashboard to see the steps.");

        $this->components->twoColumnDetail('Which AI do you use?', match (true) {
            $user->agentConnections()->exists() => '<fg=yellow>skipped: an AI is connected (try --disconnect)</>',
            default => '<fg=green>shows</>'.($credits->enabled() ? ', with "start with free AI credits"' : ''),
        });

        $this->components->twoColumnDetail('Do you use GitHub?', match (true) {
            ! $github->configured() => '<fg=yellow>skipped: no GitHub App set up (GITHUB_APP_*)</>',
            $user->githubInstallations()->exists() && $github->userToken($user) !== null => '<fg=yellow>skipped: already connected to GitHub (try --disconnect)</>',
            default => '<fg=green>shows</>',
        });

        return self::SUCCESS;
    }
}
