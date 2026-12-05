<?php

namespace App\Jobs;

use App\Models\Project;
use App\Sandbox\Providers\DeviceSandboxProvider;
use App\Sandbox\SandboxException;
use App\Sandbox\Worktrees;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\DeleteWhenMissingModels;

/**
 * Main woke, and it follows the main checkout (WT-002): ask the computer that linked it to send what's pending,
 * through its relay (`POST /rpc/worktrees/flush` with the project), as FlushWorktree does for a worktree's task.
 */
#[DeleteWhenMissingModels]
class FlushMainCheckout implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public Project $project) {}

    public function handle(): void
    {
        $project = $this->project;

        if (! $project->main_checkout || $project->linked_device_id === null) {
            return;
        }

        try {
            $answer = DeviceSandboxProvider::fromConfig()->rpc((int) $project->linked_device_id, 'worktrees/flush', ['project_id' => $project->id], Worktrees::FLUSH_SECONDS);
        } catch (SandboxException) {
            // The computer is off or offline: Main shows what was last sent.
            $project->update(['main_sync_state' => 'offline']);

            return;
        }

        $project->update(($answer['ok'] ?? false) === true
            ? ['main_sync_state' => 'synced', 'main_synced_at' => now()]
            : ['main_sync_state' => 'failed']);
    }
}
