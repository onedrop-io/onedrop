<?php

namespace App\Jobs;

use App\Enums\MessageRole;
use App\Enums\SandboxStatus;
use App\Enums\TaskSyncStatus;
use App\Models\Task;
use App\Sandbox\Agents\AgentQueue;
use App\Sandbox\Agents\CreditsFallback;
use App\Sandbox\GitException;
use App\Sandbox\PullRequestReviews;
use App\Sandbox\SandboxException;
use App\Sandbox\TaskCopies;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\DeleteWhenMissingModels;
use Throwable;

/**
 * Push a pull request's task to its branch on GitHub, or bring in commits pushed there since (GIT-014). After a
 * push that sent something new, the checks are watched (GIT-015). A task without a pull request pushes its copy's
 * branch and fast-forwards from it instead, like Main's Push and Pull (TASK-003).
 */
#[DeleteWhenMissingModels]
class SyncPullRequestTask implements ShouldQueue
{
    use Queueable;

    public int $timeout = 600;

    public int $tries = 1;

    /**
     * @param  bool  $automatic  Started by the platform noticing new commits (a webhook, or a look at the open pull
     *                           requests), not by someone working in the task.
     */
    public function __construct(public Task $task, public TaskSyncStatus $direction, public bool $automatic = false) {}

    /**
     * Why the task can't push or pull now, or null when it can.
     */
    public static function problem(Task $task, TaskSyncStatus $direction): ?string
    {
        $copy = $task->sandbox()->first();

        if ($task->project->git_remote_url === null) {
            return __('Connect a remote repository first.');
        }

        if ($task->pull_request_state !== null) {
            return __('This pull request was :state on GitHub.', ['state' => $task->pull_request_state]);
        }

        if ($task->sync_status !== null) {
            return __('Wait for the current push or pull to finish.');
        }

        if ($copy?->status !== SandboxStatus::Running || $copy->external_id === null) {
            return __("This task doesn't have its own copy of the app running.");
        }

        if ($direction === TaskSyncStatus::Pushing && $task->pull_request_fork) {
            return __('This pull request comes from a fork, so OneDrop can\'t push to it.');
        }

        if ($direction === TaskSyncStatus::Pulling && $task->isWorking()) {
            return __("Wait for the task's agent to finish, or stop it.");
        }

        return null;
    }

    /**
     * Start pushing or pulling, unless something's in the way; returns why not, or null when started.
     */
    public static function start(Task $task, TaskSyncStatus $direction, bool $automatic = false): ?string
    {
        if (($problem = self::problem($task, $direction)) !== null) {
            return $problem;
        }

        $task->update(['sync_status' => $direction, 'sync_error' => null]);
        self::dispatch($task, $direction, $automatic);

        // Bringing in commits: its preview shows as updating (GIT-028).
        if ($direction === TaskSyncStatus::Pulling) {
            UpdatePullRequestPreview::for($task);
        }

        return null;
    }

    public function handle(TaskCopies $copies, AgentQueue $queue): void
    {
        $task = $this->task;
        $number = $task->pull_request_number;

        if (! $task->isPullRequest()) {
            $this->syncBranch($task, $copies);

            return;
        }

        try {
            if ($this->direction === TaskSyncStatus::Pulling) {
                ['sha' => $sha, 'merged' => $merged, 'conflicts' => $conflicts, 'files' => $files] = $copies->pullPullRequest($task);
                $task->update(['sync_status' => null, 'sync_error' => null, 'pull_request_head_sha' => $sha]);

                UpdatePullRequestPreview::for($task);

                if (! $merged) {
                    $task->messages()->create(['role' => MessageRole::Activity, 'content' => "Already up to date with #{$number}"]);

                    return;
                }

                WatchPullRequestChecks::dispatch($task, $sha);
                $task->messages()->create(['role' => MessageRole::Activity, 'content' => $conflicts === [] ? "Brought in the latest from #{$number}" : "Brought in the latest from #{$number}, with conflicts"]);

                // The running app picks plain code changes up by itself.
                if (! SyncTask::needsAgent($conflicts, $files)) {
                    return;
                }

                $handOff = SyncTask::handOff("#{$number}", $conflicts, fromMain: false, what: "Commits pushed to pull request #{$number} since this copy last had it were just merged in here.");

                // Noticed in the background with nobody in the task: its agent sets the app up once someone opens the
                // task or messages it, rather than running in a sandbox nobody's looking at.
                if ($this->automatic && ! $task->sandbox()->first()?->usedRecently()) {
                    $queue->later($task, $handOff, meta: [CreditsFallback::AUTOMATIC => true]);
                    $task->messages()->create(['role' => MessageRole::Activity, 'content' => 'Its setup runs when this task is next opened']);

                    return;
                }

                // OneDrop's own work: AI credits run it if the task's AI can't (GIT-029).
                $queue->send($task, $handOff, meta: [CreditsFallback::AUTOMATIC => true]);

                return;
            }

            $sha = $copies->pushPullRequest($task);
        } catch (GitException|SandboxException $e) {
            $task->update(['sync_status' => null, 'sync_error' => $e->getMessage()]);
            UpdatePullRequestPreview::for($task);
            $task->messages()->create(['role' => MessageRole::Activity, 'content' => ($this->direction === TaskSyncStatus::Pulling ? "Couldn't pull #{$number}: " : "Couldn't push to #{$number}: ").$e->getMessage()]);

            return;
        }

        $pushed = $sha !== $task->pull_request_head_sha;
        $task->update(['sync_status' => null, 'sync_error' => null, 'pull_request_head_sha' => $sha, ...($pushed ? ['pull_request_checks' => 'pending'] : [])]);

        // Replies about fixes in this push name its commit, and post when they should (GIT-031).
        app(PullRequestReviews::class)->pushed($task, $sha);

        if ($pushed) {
            $task->messages()->create(['role' => MessageRole::Activity, 'content' => "Pushed to #{$number} (".substr($sha, 0, 7).')']);
            // The preview already runs it: a Deployment of the new commit (GIT-028).
            UpdatePullRequestPreview::for($task);
            WatchPullRequestChecks::dispatch($task, $sha)->delay(now()->addSeconds(WatchPullRequestChecks::INTERVAL));
        }
    }

    /**
     * Push the copy's branch, or fast-forward it from the remote, saying how it went in the task's chat.
     */
    protected function syncBranch(Task $task, TaskCopies $copies): void
    {
        try {
            if ($this->direction === TaskSyncStatus::Pulling) {
                $branch = $copies->pullTaskBranch($task);
                $task->update(['sync_status' => null, 'sync_error' => null]);
                $task->messages()->create(['role' => MessageRole::Activity, 'content' => "Pulled {$branch}"]);

                return;
            }

            ['branch' => $branch, 'sha' => $sha] = $copies->pushTaskBranch($task);
        } catch (GitException|SandboxException $e) {
            $task->update(['sync_status' => null, 'sync_error' => $e->getMessage()]);
            $task->messages()->create(['role' => MessageRole::Activity, 'content' => ($this->direction === TaskSyncStatus::Pulling ? "Couldn't pull: " : "Couldn't push: ").$e->getMessage()]);

            return;
        }

        $task->update(['sync_status' => null, 'sync_error' => null]);
        $task->messages()->create(['role' => MessageRole::Activity, 'content' => "Pushed {$branch} (".substr($sha, 0, 7).')']);
    }

    /**
     * Never leave the task showing "Pushing…" if the job itself crashes.
     */
    public function failed(?Throwable $exception): void
    {
        $this->task->update(['sync_status' => null, 'sync_error' => __('Something went wrong. Try again.')]);
    }
}
