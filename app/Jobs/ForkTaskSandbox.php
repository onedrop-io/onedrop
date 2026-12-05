<?php

namespace App\Jobs;

use App\Enums\MessageRole;
use App\Enums\SandboxStatus;
use App\Enums\TaskStart;
use App\Enums\TaskSyncStatus;
use App\Models\Task;
use App\Sandbox\Agents\AgentQueue;
use App\Sandbox\SandboxException;
use App\Sandbox\SpareCopies;
use App\Sandbox\TaskCopies;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\DeleteWhenMissingModels;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Support\Arr;

/**
 * Make a task's own copy of the app before its first run (TASK-003): a copy of Main's sandbox on a branch of the remote,
 * or a copy of Main or another task as they are (TASK-005); for a pull request's task, a copy of Main on the pull
 * request's branch (GIT-014). Chained before
 * RunAgentTask; if the copy can't be made, the chain stops and the task's chat says why. A pull request's task
 * (GIT-014) is switched to the pull request's branch; checked out without a message ($checkOutOnly), the task
 * shows as working while its copy is made, so messages sent meanwhile wait for it, then it goes idle.
 */
#[DeleteWhenMissingModels]
class ForkTaskSandbox implements ShouldQueue
{
    use Queueable;

    /**
     * Copying a large workspace out and back in, and the app's Docker images, takes a while. Under the queue's 3700
     * seconds before it hands a job to another worker (retry_after, or Laravel Cloud's visibility timeout).
     */
    public int $timeout = 3300;

    /** One try that ends in an error; a deploy cutting it off doesn't count (ADMIN-010). */
    public int $tries = 1;

    /** A task deleted before its copy was made needs none. */
    public bool $deleteWhenMissingModels = true;

    public function __construct(public Task $task, public bool $checkOutOnly = false) {}

    public function handle(TaskCopies $copies, AgentQueue $queue): void
    {
        $task = $this->task;
        $task->update(['sync_status' => TaskSyncStatus::Forking, 'sync_error' => null]);
        $start = $task->isPullRequest() ? null : $task->startsFrom();

        // Handed out again after a deploy cut the last attempt off (ADMIN-010): it starts over, quietly, without what
        // that attempt sent up. Its half-made copy is replaced when the copy is made (CreateSandbox).
        if ($this->attempts() > 1) {
            $copies->removeLeftoverParts($task);
        } else {
            $task->messages()->create(['role' => MessageRole::Activity, 'content' => match ($start) {
                null => "Copying the app and checking out #{$task->pull_request_number} ({$task->pull_request_branch}) for this task",
                TaskStart::Branch => 'Copying the app and checking out '.($task->start_branch ?? "the repository's default branch").' for this task',
                TaskStart::Task => 'Making a copy of "'.($task->startTask->title ?? 'another task').'" for this task',
                TaskStart::Main => 'Making a copy of the app for this task',
            }]);
            UpdatePullRequestPreview::for($task);
        }

        try {
            // A pull request's task gets a copy of Main on the pull request's branch; any other task where it was told to.
            $shared = match ($start) {
                null => $copies->checkOutPullRequest($task),
                TaskStart::Branch => $copies->checkOutBranch($task),
                TaskStart::Task => $task->startTask
                    ? $copies->fork($task, $task->startTask)
                    : throw new SandboxException(__('The task this one starts from was deleted.')),
                TaskStart::Main => $copies->fork($task),
            };
        } catch (SandboxException $e) {
            report($e);
            $task->sandbox()->update(['status' => SandboxStatus::Failed, 'error' => $e->getMessage()]);
            $task->update(['sync_status' => null]);
            $task->messages()->create([
                'role' => MessageRole::Assistant,
                'content' => "I couldn't make this task's copy of the app: {$e->getMessage()}",
            ]);
            $queue->finished($task->fresh());
            UpdatePullRequestPreview::for($task);
            $this->fail($e);

            return;
        }

        $task->update(['sync_status' => null]);
        // One more copy running: the project's spare (WT-011) goes if that reached the limit.
        app(SpareCopies::class)->fill($task->project);

        if ($task->isPullRequest()) {
            $task->messages()->create(['role' => MessageRole::Activity, 'content' => "Checked out #{$task->pull_request_number} at ".substr((string) $task->pull_request_head_sha, 0, 7)]);
            WatchPullRequestChecks::dispatch($task, (string) $task->pull_request_head_sha);
            // Its preview is running (GIT-028).
            UpdatePullRequestPreview::for($task);
        }

        if ($start === TaskStart::Branch) {
            $task->refresh();
            $task->messages()->create(['role' => MessageRole::Activity, 'content' => $task->branch === $task->start_branch
                ? "Working on {$task->branch}"
                : "Working on {$task->branch}, a new branch off {$task->start_branch}"]);
        }

        if ($shared !== []) {
            $task->messages()->create([
                'role' => MessageRole::Activity,
                'content' => 'This copy still uses '.Arr::join($shared, ', ', ' and ').' from the app\'s settings, shared with Main',
            ]);
        }

        // Nothing was asked yet: go idle, or run what was sent while the copy was made.
        if ($this->checkOutOnly) {
            $queue->finished($task->fresh());
        }
    }

    /**
     * Never leave the task's copy stuck on "creating" or the chat on "Thinking…".
     */
    public function failed(?\Throwable $exception): void
    {
        // Cut off by a deploy or a restart every time it was handed out (ADMIN-010).
        $message = $exception instanceof MaxAttemptsExceededException
            ? __('Making the copy was interrupted too many times (the app was being updated). Try again.')
            : ($exception?->getMessage() ?: __('Something went wrong.'));

        $this->task->update(['sync_status' => null]);
        $failed = $this->task->sandbox()->where('status', SandboxStatus::Creating)->update(['status' => SandboxStatus::Failed, 'error' => $message]);

        // handle() says so itself when the copy fails inside it; here the job never got to.
        if ($failed > 0) {
            $this->task->messages()->create(['role' => MessageRole::Assistant, 'content' => "I couldn't make this task's copy of the app: {$message}"]);
            UpdatePullRequestPreview::for($this->task->fresh());
        }

        if ($this->task->fresh()?->isWorking()) {
            app(AgentQueue::class)->finished($this->task->fresh());
        }
    }
}
