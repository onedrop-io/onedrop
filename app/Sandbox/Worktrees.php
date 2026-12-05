<?php

namespace App\Sandbox;

use App\Enums\ProjectStatus;
use App\Enums\SandboxStatus;
use App\Enums\TaskStage;
use App\Enums\TaskStart;
use App\Enums\TaskSyncStatus;
use App\Jobs\FlushWorktree;
use App\Jobs\ForkTaskSandbox;
use App\Jobs\RestartWorktreeApp;
use App\Jobs\SyncTask;
use App\Models\Project;
use App\Models\Sandbox;
use App\Models\Task;
use App\Sandbox\Providers\DeviceSandboxProvider;
use Illuminate\Support\Str;

/**
 * Worktrees on a developer's computer (WT-001..010; docs/plans/worktrees.md): each one a task of the linked project,
 * whose copy of the app (TASK-003) is made the first time it's opened, and whose files only ever come from the
 * worktree, sent by the `onedrop` engine on that computer.
 */
class Worktrees
{
    /** How long a copy that just woke says "Starting…" while the computer sends what's pending. */
    public const FLUSH_SECONDS = 15;

    /** The sync states the computer reports (WT-003). */
    public const SYNC_STATES = ['synced', 'sending', 'waiting', 'offline', 'failed'];

    /**
     * A remote, normalised so the forms one repository goes by compare equal: `git@github.com:a/b.git`,
     * `ssh://git@github.com/a/b`, `https://user@github.com/A/b.git/` are all `github.com/a/b`.
     */
    public static function normaliseRemote(?string $remote): ?string
    {
        $remote = trim((string) $remote);

        if ($remote === '') {
            return null;
        }

        // scp-like: [user@]host:path
        if (! str_contains($remote, '://') && preg_match('#^(?:[^@/]+@)?([^:/]+):(.+)$#', $remote, $match)) {
            $host = $match[1];
            $path = $match[2];
        } else {
            $parts = parse_url($remote);
            $host = $parts['host'] ?? null;
            $path = $parts['path'] ?? '';

            if ($host === null) {
                return strtolower(rtrim($remote, '/'));
            }
        }

        $path = preg_replace('#\.git$#i', '', trim($path, '/'));

        return strtolower($host.'/'.$path);
    }

    /**
     * The project as the `onedrop` command sees it.
     *
     * @return array<string, mixed>
     */
    public function projectJson(Project $project): array
    {
        $project->loadMissing('organization');

        return [
            'id' => $project->id,
            'name' => $project->name,
            'organization' => ['id' => $project->organization->id, 'name' => $project->organization->name, 'slug' => $project->organization->slug],
            'remote' => $project->git_remote_url,
            'runs_on' => $project->device_id ? 'computer' : 'cloud',
            'computer' => $project->device_id ? ['id' => $project->device_id, 'name' => DeviceSandboxProvider::name($project->device_id)] : null,
            'local_only' => $project->local_only,
            'main_checkout' => $project->main_checkout,
            'url' => route('projects.show', $project),
            // Main's own address, as a worktree's (WT-002); none for a project kept on its computer (WT-007).
            'main_url' => $project->local_only || ! $project->sandbox ? null : app(Gateway::class)->url($project->sandbox, 'preview'),
        ];
    }

    /**
     * A worktree's task as the `onedrop` command sees it.
     *
     * @return array<string, mixed>
     */
    public function worktreeJson(Task $task): array
    {
        $project = $task->project;
        $copy = $task->sandbox()->first();
        $device = $copy?->provider === 'device' && $copy->external_id ? DeviceSandboxProvider::parse($copy->external_id) : null;

        return [
            'id' => $task->id,
            'key' => $task->worktree_key,
            'title' => $task->title,
            'branch' => $task->worktree_branch,
            'path' => $task->worktree_path,
            'url' => $project->local_only ? null : $this->url($task),
            'state' => $this->state($task),
            'error' => $copy?->status === SandboxStatus::Failed ? $copy->error : null,
            'sync' => [
                'state' => $task->worktree_sync_state,
                'synced_at' => $task->worktree_synced_at?->toIso8601String(),
                'error' => $task->worktree_sync_error,
            ],
            'runs_on' => $project->device_id ? 'computer' : 'cloud',
            'device' => $device ? ['id' => $device['device'], 'container' => $device['container']] : null,
        ];
    }

    /**
     * Its address: the same whichever copy serves it (WT-002), or null without a gateway.
     */
    public function url(Task $task): ?string
    {
        $gateway = app(Gateway::class);

        return $gateway->enabled() ? 'https://'.$gateway->worktreeHost($task) : null;
    }

    /**
     * no_copy, waiting (over the copy limit), starting, asleep, awake or failed.
     */
    public function state(Task $task): string
    {
        $copy = $task->sandbox()->first();

        return match (true) {
            $copy === null => $task->worktree_waiting_since !== null ? 'waiting' : 'no_copy',
            $copy->status === SandboxStatus::Failed => 'failed',
            $copy->status === SandboxStatus::Creating || $copy->external_id === null => 'starting',
            $copy->isAwake() => 'awake',
            default => 'asleep',
        };
    }

    /**
     * Make or update the task for a worktree on $device (WT-002). A new one gets no copy; a branch switch renames it.
     *
     * @param  array{path: string, branch: ?string, head: ?string, pushed: bool}  $worktree
     * @return array{0: Task, 1: bool} the task, and whether it's new
     */
    public function register(Project $project, int $device, string $key, array $worktree): array
    {
        $task = $project->tasks()->where('worktree_device_id', $device)->where('worktree_key', $key)->first();
        $attributes = [
            'worktree_path' => $worktree['path'],
            'worktree_branch' => $worktree['branch'],
            'worktree_head' => $worktree['head'],
            'worktree_pushed' => $worktree['pushed'],
        ];

        if ($task) {
            $title = self::title($worktree);

            $task->update([...$attributes, ...($task->worktree_branch !== $worktree['branch'] ? ['title' => $title] : [])]);

            return [$task, false];
        }

        $task = $project->tasks()->create([
            ...$attributes,
            'title' => self::title($worktree),
            'stage' => TaskStage::InProgress,
            'position' => $project->nextTaskPosition(TaskStage::InProgress),
            'worktree_device_id' => $device,
            'worktree_key' => $key,
        ]);
        // Its copy is made when it's first opened; a spare ready by then makes that seconds (WT-011).
        app(SpareCopies::class)->fill($project);

        return [$task, true];
    }

    /**
     * Named after its branch, or its folder when no branch is checked out.
     *
     * @param  array{path: string, branch: ?string}  $worktree
     */
    public static function title(array $worktree): string
    {
        $name = $worktree['branch'] ?: basename(str_replace('\\', '/', rtrim($worktree['path'], '/\\')));

        return Str::limit($name, 80, '') ?: 'Worktree';
    }

    /**
     * Make the task's copy when it has none that works: the project's spare copy of Main when one is ready (WT-011),
     * else from its branch when the remote has it (TASK-005), else a copy of Main whose files the computer then
     * replaces. False when the project runs as many copies as it may: it waits, and gets one as soon as one frees up
     * (serveWaiting).
     */
    public function makeCopy(Task $task): bool
    {
        $copy = $task->sandbox()->first();

        if ($copy && $copy->status !== SandboxStatus::Failed) {
            return true;
        }

        $project = $task->project;

        if ($copy === null && $project->taskCopyLimitReached()) {
            if ($task->worktree_waiting_since === null) {
                $task->update(['worktree_waiting_since' => now()]);
            }

            return false;
        }

        // A spare is ready: it only needs waking and the worktree's files, which opening it asks for.
        if (app(SpareCopies::class)->claim($task) !== null) {
            return true;
        }

        $fromBranch = $task->worktree_pushed && $task->worktree_branch !== null && $project->git_remote_url !== null;

        $task->update([
            'worktree_waiting_since' => null,
            'start_from' => $fromBranch ? TaskStart::Branch : TaskStart::Main,
            'start_branch' => $fromBranch ? $task->worktree_branch : null,
            'status' => ProjectStatus::Working,
            'sync_status' => TaskSyncStatus::Forking,
            // The computer sends the worktree's files once the copy is up.
            'worktree_flush_until' => now()->addSeconds(self::FLUSH_SECONDS),
        ]);
        $task->sandbox()->updateOrCreate([], ['provider' => $project->sandboxProvider(), 'status' => SandboxStatus::Creating, 'external_id' => null, 'error' => null]);
        ForkTaskSandbox::dispatch($task, checkOutOnly: true);
        // A new worktree took the project's next copy: make the spare for the one after it.
        app(SpareCopies::class)->fill($project);

        return true;
    }

    /**
     * A copy freed up: the longest-waiting worktree of the project gets one.
     */
    public function serveWaiting(Project $project): void
    {
        $next = $project->tasks()->reorder()->whereNotNull('worktree_waiting_since')->orderBy('worktree_waiting_since')->first();

        if ($next && ! $project->taskCopyLimitReached()) {
            $this->makeCopy($next);
        }
    }

    /**
     * Someone is opening the task (its address, `onedrop exec`): make its copy, or wake it. True when it had to wake or
     * be made, so the computer is asked to send what's pending (FlushWorktree).
     */
    public function open(Task $task): bool
    {
        $copy = $task->sandbox()->first();

        if (! $copy || $copy->status === SandboxStatus::Failed) {
            $this->makeCopy($task);
            $copy = $task->sandbox()->first();

            // Made from scratch: it says "Starting…" until it's made. A spare it took (WT-011) is woken below.
            if ($copy === null || $copy->status !== SandboxStatus::Running || $copy->external_id === null) {
                return true;
            }

            $copy->used();
            $this->flush($task);

            return true;
        }

        if ($copy->status !== SandboxStatus::Running) {
            return false;
        }

        $woke = $copy->used();

        if ($woke) {
            $this->flush($task);
        }

        return $woke;
    }

    /**
     * Ask the computer to send what's pending for the worktree, and say "Starting…" at its address until it has.
     */
    public function flush(Task $task): void
    {
        $task->update(['worktree_flush_until' => now()->addSeconds(self::FLUSH_SECONDS)]);

        if (DeviceSandboxProvider::available()) {
            FlushWorktree::dispatch($task);
        }
    }

    /**
     * Whether its address should still say "Starting…": it just woke or was made, and the computer hasn't said it sent
     * everything yet.
     */
    public function flushing(Task $task): bool
    {
        return $task->worktree_flush_until?->isFuture() === true && $task->worktree_sync_state !== 'synced';
    }

    /**
     * Whether its copy is still being made (WT-011): its sandbox shows as running before Main's files and services are
     * in it, so its address says "Starting…" until it's done.
     */
    public function making(Task $task): bool
    {
        return $task->sync_status === TaskSyncStatus::Forking;
    }

    /**
     * Record what the computer says about the worktree's sync, and start the app again when what it sent needs it
     * (WT-004). Returns whether it does.
     *
     * @param  list<string>|null  $changed
     */
    public function report(Task $task, string $state, ?string $error, ?array $changed): bool
    {
        $task->update([
            'worktree_sync_state' => $state,
            'worktree_sync_error' => $state === 'failed' ? $error : null,
            ...($state === 'synced' ? ['worktree_synced_at' => now(), 'worktree_flush_until' => null] : []),
        ]);

        return $this->restartIfNeeded($task->sandbox()->first(), $changed);
    }

    /**
     * Start the app in $copy again when the files sent change its dependencies, migrations or how it runs (the same
     * rule as after a merge, TASK-003), removing dependency folders whose lockfile changed (TASK-005). No agent runs.
     *
     * @param  list<string>|null  $changed
     */
    public function restartIfNeeded(?Sandbox $copy, ?array $changed): bool
    {
        if ($changed === null || $changed === [] || ! SyncTask::needsAgent([], $changed)) {
            return false;
        }

        if ($copy === null || $copy->status !== SandboxStatus::Running || ! $copy->isAwake()) {
            return false;
        }

        RestartWorktreeApp::dispatch($copy, $changed);

        return true;
    }

    /**
     * Remove a worktree's task, then hand its copy to a worktree waiting for one.
     */
    public function remove(Task $task): void
    {
        $project = $task->project;
        $task->delete();
        $this->serveWaiting($project);
        // The last worktree gone, or a copy freed below the limit (WT-011).
        app(SpareCopies::class)->fill($project);
    }
}
