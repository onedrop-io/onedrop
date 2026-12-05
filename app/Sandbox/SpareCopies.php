<?php

namespace App\Sandbox;

use App\Enums\ProjectStatus;
use App\Enums\SandboxStatus;
use App\Enums\TaskStage;
use App\Enums\TaskStart;
use App\Enums\TaskSyncStatus;
use App\Jobs\MakeSpareCopy;
use App\Models\Project;
use App\Models\Sandbox;
use App\Models\Task;
use Illuminate\Support\Facades\Cache;

/**
 * A project with worktrees keeps one spare copy of Main, made ahead and asleep, which the next new worktree takes
 * instead of waiting minutes for its own (WT-011). The spare belongs to a hidden task (`tasks.spare`), so it's made,
 * moved, updated and destroyed like any task's copy (TASK-003), and taking it moves its sandbox to the worktree's task.
 * Spares are only made or replaced when someone uses the project's worktrees, never on a schedule.
 */
class SpareCopies
{
    /** A spare that couldn't be made is tried again after this, so a project that can't be copied isn't retried on every use. */
    public const RETRY_FAILED_HOURS = 24;

    /**
     * The project's spare's task, being made, ready or failed; null when it has none.
     */
    public function spare(Project $project): ?Task
    {
        return Task::query()->withoutGlobalScope(Task::NOT_SPARE)
            ->where('project_id', $project->id)->where('spare', true)->oldest('id')->first();
    }

    /**
     * Whether the project should have a spare: it has worktrees, isn't kept on its computer only (WT-007), has a
     * running Main to copy, runs fewer task copies than it may, and its copies aren't forks, which take seconds anyway
     * (TASK-008).
     */
    public function wanted(Project $project): bool
    {
        $main = $project->sandbox()->first();

        return ! $project->local_only
            && $main !== null && $main->status === SandboxStatus::Running && $main->external_id !== null
            && $project->tasks()->reorder()->whereNotNull('worktree_device_id')->exists()
            && ! $project->taskCopyLimitReached()
            && ! app(TaskCopies::class)->canFork($main, $project);
    }

    /**
     * Give the project a spare when it should have one, and remove one it shouldn't keep: not wanted any more, or one
     * that couldn't be made, once RETRY_FAILED_HOURS have passed. One still being made is left to finish. Called when the
     * project's worktrees are used (one registered, removed or given a copy), never on a schedule.
     */
    public function fill(Project $project): void
    {
        Cache::lock("spare-copy:{$project->id}", 30)->get(function () use ($project) {
            $spare = $this->spare($project);

            if ($spare !== null && $spare->sync_status !== TaskSyncStatus::Forking && (! $this->wanted($project) || $this->retry($spare))) {
                $spare->delete();
                $spare = null;
            }

            if ($spare === null && $this->wanted($project)) {
                $this->make($project);
            }
        });
    }

    /**
     * Whether it couldn't be made, long enough ago to try again.
     */
    protected function retry(Task $spare): bool
    {
        return $spare->sandbox()->where('status', SandboxStatus::Failed)->exists()
            && $spare->created_at?->lt(now()->subHours(self::RETRY_FAILED_HOURS)) === true;
    }

    /**
     * Hand the project's ready spare to $task, which has no working copy: its sandbox becomes the task's, and the next
     * spare starts. Taken however old it is: the worktree's code comes from the computer either way. Null when there's
     * no ready spare, or the project's copies are forks (TASK-008): a fork has Main as it is now, its images and
     * running containers, as fast, so a spare left from before is never taken, and fill() removes it.
     */
    public function claim(Task $task): ?Sandbox
    {
        $project = $task->project;
        $main = $project->sandbox()->first();

        if ($main !== null && app(TaskCopies::class)->canFork($main, $project)) {
            return null;
        }

        $spare = $this->spare($project);
        $copy = $spare !== null && $spare->sync_status === null ? $spare->sandbox()->first() : null;

        if ($spare === null || $copy === null || $copy->status !== SandboxStatus::Running || $copy->external_id === null) {
            return null;
        }

        // The failed copy it had, if any, makes way.
        $task->destroyCopy();

        // Only one worktree takes it, whoever asks at the same time.
        if (Sandbox::query()->whereKey($copy->id)->where('task_id', $spare->id)->update(['task_id' => $task->id]) !== 1) {
            return null;
        }

        $task->update([
            'base_commit' => $spare->base_commit,
            'branch' => $spare->branch,
            'start_from' => TaskStart::Main,
            'start_branch' => null,
            'applied_at' => null,
            'worktree_waiting_since' => null,
        ]);
        // Its sandbox is the task's now, so this removes only the spare's task.
        $spare->delete();

        $this->fill($project);

        return $copy->fresh();
    }

    /**
     * Start making the project's spare.
     */
    protected function make(Project $project): void
    {
        $spare = new Task([
            'title' => 'Spare copy of Main',
            'stage' => TaskStage::Todo,
            'status' => ProjectStatus::Working,
            'sync_status' => TaskSyncStatus::Forking,
            'start_from' => TaskStart::Main,
        ]);
        $spare->spare = true;
        // As stored: a new task takes Main's agent from it (TASK-007), and an instance made in memory may lack those.
        $spare->project()->associate($project->fresh() ?? $project);
        $spare->save();

        $spare->sandbox()->create(['provider' => $project->sandboxProvider(), 'status' => SandboxStatus::Creating]);
        MakeSpareCopy::dispatch($spare);
    }
}
