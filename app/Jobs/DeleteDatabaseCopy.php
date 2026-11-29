<?php

namespace App\Jobs;

use App\Concerns\WaitsPastQueueDelayLimit;
use App\Models\Project;
use App\Sandbox\Hosting\ReleaseStorage;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class DeleteDatabaseCopy implements ShouldQueue
{
    use Queueable;
    use WaitsPastQueueDelayLimit;

    public int $tries = 3;

    public int $backoff = 300;

    /**
     * @param  int|null  $due  when to delete it (a Unix timestamp); null for now
     */
    public function __construct(public int $projectId, public string $path, public ?int $due = null) {}

    /**
     * Delete the copy an hour from now, well after its link expires. The queue holds a job back at most 15 minutes,
     * so it waits out the hour in steps.
     */
    public static function inAnHour(int $projectId, string $path): void
    {
        $due = now()->addHour()->getTimestamp();

        self::dispatch($projectId, $path, $due)->delay(self::nextStep($due));
    }

    /**
     * Delete a downloaded database copy (HOST-007) once its link has expired: it's the app's data.
     */
    public function handle(ReleaseStorage $releases): void
    {
        if ($this->due !== null && self::notDueYet($this->due)) {
            self::dispatch($this->projectId, $this->path, $this->due)->delay(self::nextStep($this->due));

            return;
        }

        $project = Project::query()->find($this->projectId);

        if ($project !== null) {
            $releases->disk($project)->delete($this->path);
        }
    }
}
