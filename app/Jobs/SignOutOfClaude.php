<?php

namespace App\Jobs;

use App\Enums\SandboxStatus;
use App\Models\Sandbox;
use App\Models\User;
use App\Sandbox\Drive\HomeSync;
use App\Sandbox\SandboxException;
use App\Sandbox\SandboxProvider;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Sign Claude Code out for a user who stopped using their Claude subscription (or deleted their account): delete
 * Claude Code's sign-in from their home folder (DRIVE-005), so no sandbox gets it again, then `claude auth logout` in
 * their running sandboxes. The platform never reads the login; it only removes it.
 */
class SignOutOfClaude implements ShouldQueue
{
    use Queueable;

    /**
     * Create a new job instance.
     */
    public function __construct(public int $userId) {}

    /**
     * Execute the job.
     */
    public function handle(SandboxProvider $provider, HomeSync $home): void
    {
        $user = User::query()->find($this->userId);

        if ($user !== null) {
            $home->forgetClaudeSignIn($user);
        }

        $sandboxes = Sandbox::query()
            ->whereHas('project', fn ($projects) => $projects->where('user_id', $this->userId))
            ->where('status', SandboxStatus::Running)
            ->whereNotNull('external_id')
            ->get();

        foreach ($sandboxes as $sandbox) {
            try {
                // The sign-in mustn't outlive the sign-out in a sleeping one: each is woken for it, held only while it's
                // done (SBX-014).
                $sandbox->holding('claude-sign-out', fn () => $provider->exec($sandbox->external_id, ['claude', 'auth', 'logout']));
            } catch (SandboxException) {
                // Unreachable: nothing to sign out of there right now; its home daemon removes the sign-in when it's back.
            }
        }
    }
}
