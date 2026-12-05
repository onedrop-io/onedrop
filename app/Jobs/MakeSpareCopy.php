<?php

namespace App\Jobs;

use App\Enums\ProjectStatus;
use App\Enums\SandboxStatus;
use App\Models\Task;
use App\Sandbox\CopySteps;
use App\Sandbox\SandboxException;
use App\Sandbox\TaskCopies;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\DeleteWhenMissingModels;

/**
 * Make a project's spare copy of Main (WT-011), as a task's copy is made (TASK-003), then leave it to sleep until a new
 * worktree takes it. One that can't be made stays failed, so it isn't tried again for a day (SpareCopies).
 */
#[DeleteWhenMissingModels]
class MakeSpareCopy implements ShouldQueue
{
    use Queueable;

    /** As long as ForkTaskSandbox may take, for the same reasons. */
    public int $timeout = 3300;

    public int $tries = 1;

    public bool $deleteWhenMissingModels = true;

    public function __construct(public Task $spare) {}

    public function handle(TaskCopies $copies): void
    {
        try {
            $copies->fork($this->spare);
        } catch (SandboxException $e) {
            report($e);
            $this->spare->sandbox()->update(['status' => SandboxStatus::Failed, 'error' => $e->getMessage()]);
        } finally {
            CopySteps::forget($this->spare);
            $this->spare->update(['sync_status' => null, 'status' => ProjectStatus::Idle]);
        }
    }

    /**
     * Never leave the spare looking as if it's still being made, which would keep it from being replaced.
     */
    public function failed(?\Throwable $exception): void
    {
        $this->spare->sandbox()->where('status', SandboxStatus::Creating)->update(['status' => SandboxStatus::Failed, 'error' => $exception?->getMessage() ?: __('Something went wrong.')]);
        $this->spare->update(['sync_status' => null, 'status' => ProjectStatus::Idle]);
    }
}
