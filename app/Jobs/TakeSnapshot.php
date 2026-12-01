<?php

namespace App\Jobs;

use App\Enums\SandboxStatus;
use App\Jobs\Middleware\HoldSandboxAwake;
use App\Models\Project;
use App\Models\SandboxMove;
use App\Sandbox\ProjectSnapshots;
use App\Sandbox\SandboxException;
use App\Sandbox\SandboxWaitLimit;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\DeleteWhenMissingModels;

/**
 * Takes a snapshot of a project's main sandbox (SBX-009): after an agent turn, and once it has gone unused. It only
 * starts it: the sandbox packs and uploads it in the background, held awake until it says it's done (FinishSnapshot),
 * and then sleeps unless someone's using it (SBX-014).
 */
#[DeleteWhenMissingModels]
class TakeSnapshot implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $timeout = 85;

    public int $tries = 2;

    public function __construct(public Project $project, public string $reason) {}

    /**
     * Lets go of the hold the job queuing it reserved (UpdateSandbox); the snapshot holds the sandbox itself.
     *
     * @return list<object>
     */
    public function middleware(): array
    {
        return [new HoldSandboxAwake(fn () => $this->project->sandbox()->first(), fromStart: false)];
    }

    public function uniqueId(): string
    {
        return (string) $this->project->id;
    }

    public function handle(ProjectSnapshots $snapshots, SandboxWaitLimit $limit): void
    {
        // Provider calls end in time for a Flex queue job, even one run inside a request or another job (a sync queue).
        $limit->during(MoveProjectSandbox::WAIT_SECONDS, fn () => $this->run($snapshots));
    }

    protected function run(ProjectSnapshots $snapshots): void
    {
        $sandbox = $this->project->sandbox()->first();

        // A move takes its own (SBX-005).
        if ($sandbox?->status !== SandboxStatus::Running || $sandbox->external_id === null || SandboxMove::query()->active()->where('sandbox_id', $sandbox->id)->exists()) {
            return;
        }

        try {
            // The one already under way, if any. It holds the sandbox awake until it's over (SBX-014).
            $snapshots->begin($sandbox, $this->reason);
        } catch (SandboxException $e) {
            // The next turn, or the next time it goes unused, tries again.
            report($e);
        }
    }
}
