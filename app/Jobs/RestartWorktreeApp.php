<?php

namespace App\Jobs;

use App\Models\Sandbox;
use App\Sandbox\SandboxException;
use App\Sandbox\TaskCopies;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\DeleteWhenMissingModels;

/**
 * A worktree sent files that change how its app is set up (WT-004): its copy drops dependency folders whose lockfile
 * changed and starts the app again (`.onedrop/dev` installs and migrates). No agent runs.
 */
#[DeleteWhenMissingModels]
class RestartWorktreeApp implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 600;

    /**
     * @param  list<string>  $changed
     */
    public function __construct(public Sandbox $copy, public array $changed) {}

    public function handle(TaskCopies $copies): void
    {
        try {
            $copies->restartForChanges($this->copy, $this->changed);
        } catch (SandboxException $e) {
            $this->copy->task?->update(['worktree_sync_state' => 'failed', 'worktree_sync_error' => __('The app didn\'t start again: :message', ['message' => $e->getMessage()])]);
        }
    }
}
