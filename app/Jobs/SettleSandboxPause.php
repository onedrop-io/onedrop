<?php

namespace App\Jobs;

use App\Enums\SandboxStatus;
use App\Models\ProjectSnapshot;
use App\Models\Sandbox;
use App\Sandbox\Providers\E2bSandboxProvider;
use App\Sandbox\Providers\RoutingSandboxProvider;
use App\Sandbox\SandboxMover;
use App\Sandbox\SandboxProvider;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * The platform's commands in an E2B sandbox are done (SBX-014): a minute after the last one, put its pause back where
 * people's use left it, so a job that woke a sandbox nobody uses doesn't keep it awake for the ten minutes connecting
 * gave it. Waits on while commands keep coming.
 */
class SettleSandboxPause implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $externalId) {}

    /**
     * Released for as long as the platform keeps running commands in it.
     */
    public function retryUntil(): DateTimeInterface
    {
        return now()->addHours(2);
    }

    public function handle(SandboxProvider $provider): void
    {
        $e2b = $provider instanceof RoutingSandboxProvider ? $provider->provider('e2b') : $provider;

        if (! $e2b instanceof E2bSandboxProvider) {
            return;
        }

        if (($wait = $e2b->quietFor($this->externalId)) > 0) {
            $this->release($wait);

            return;
        }

        $sandbox = Sandbox::query()->with('project')->where('provider', 'e2b')->where('external_id', $this->externalId)->first();

        // One a move is making or left behind is the move's to look after.
        if ($sandbox === null || $sandbox->status !== SandboxStatus::Running) {
            $e2b->settle($this->externalId, null, working: true);

            return;
        }

        if ($e2b->settle($this->externalId, $sandbox->last_active_at, working: $this->working($sandbox))) {
            // Stopped later like any suspended one (SBX-007).
            $sandbox->forceFill(['suspended_at' => now(), 'stopped_at' => null])->saveQuietly();
        }
    }

    /**
     * Work still under way in it ends in its own time: an agent run, a move, a snapshot being uploaded.
     */
    protected function working(Sandbox $sandbox): bool
    {
        return $sandbox->project->busyIn($sandbox)
            || SandboxMover::isMoving($sandbox)
            || $sandbox->project->snapshots()->where('status', ProjectSnapshot::PENDING)->exists();
    }
}
