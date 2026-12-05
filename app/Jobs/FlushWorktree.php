<?php

namespace App\Jobs;

use App\Models\Task;
use App\Sandbox\Providers\DeviceSandboxProvider;
use App\Sandbox\SandboxException;
use App\Sandbox\Worktrees;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\DeleteWhenMissingModels;

/**
 * A worktree's copy woke or was made (WT-003): ask the computer the worktree is on to send what's pending for it,
 * through its relay (`POST /rpc/worktrees/flush`), and record that it did. Its address says "Starting…" until then, or
 * until Worktrees::FLUSH_SECONDS pass.
 */
#[DeleteWhenMissingModels]
class FlushWorktree implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public Task $task) {}

    public function handle(Worktrees $worktrees): void
    {
        $task = $this->task;

        if ($task->worktree_device_id === null) {
            return;
        }

        try {
            $answer = DeviceSandboxProvider::fromConfig()->rpc((int) $task->worktree_device_id, 'worktrees/flush', ['task_id' => $task->id], Worktrees::FLUSH_SECONDS);
        } catch (SandboxException $e) {
            // The computer is off or offline: the address shows what was last sent (WT-003).
            $task->update(['worktree_sync_state' => 'offline', 'worktree_flush_until' => null]);

            return;
        }

        if (($answer['ok'] ?? false) === true) {
            $worktrees->report($task, 'synced', null, null);
        } else {
            $worktrees->report($task, 'failed', is_string($answer['error'] ?? null) ? $answer['error'] : __('The computer couldn\'t send the worktree\'s changes.'), null);
            $task->update(['worktree_flush_until' => null]);
        }
    }
}
