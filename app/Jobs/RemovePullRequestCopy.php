<?php

namespace App\Jobs;

use App\Concerns\WaitsPastQueueDelayLimit;
use App\Models\Task;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\DeleteWhenMissingModels;

/**
 * A day after its pull request was merged or closed, remove its task's copy of the app (GIT-026), unless the pull
 * request was reopened, or the agent is working in it. The queue holds a job back at most 15 minutes, so it waits
 * out the day in steps.
 */
#[DeleteWhenMissingModels]
class RemovePullRequestCopy implements ShouldQueue
{
    use Queueable;
    use WaitsPastQueueDelayLimit;

    /** How long a merged or closed pull request's copy is kept, in hours. */
    public const AFTER_HOURS = 24;

    public int $tries = 1;

    /**
     * @param  int|null  $due  when to remove it (a Unix timestamp); null for now
     */
    public function __construct(public Task $task, public ?int $due = null) {}

    /**
     * Remove the task's copy a day from now.
     */
    public static function inADay(Task $task): void
    {
        $due = now()->addHours(self::AFTER_HOURS)->getTimestamp();

        self::dispatch($task, $due)->delay(self::nextStep($due));
    }

    public function handle(): void
    {
        if ($this->due !== null && self::notDueYet($this->due)) {
            self::dispatch($this->task, $this->due)->delay(self::nextStep($this->due));

            return;
        }

        $task = $this->task->fresh();

        if ($task === null || $task->pull_request_state === null || $task->isWorking()) {
            return;
        }

        $task->destroyCopy();
    }
}
