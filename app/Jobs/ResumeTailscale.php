<?php

namespace App\Jobs;

use App\Enums\PublishStatus;
use App\Enums\PublishTarget;
use App\Models\Project;
use App\Sandbox\Publishing\SandboxTailscalePublisher;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\DeleteWhenMissingModels;

/**
 * Brings a project on the user's computer back on its Tailscale address after its sandbox woke from being stopped
 * (DESK-012): Tailscale runs inside the sandbox, so it stopped with it.
 */
#[DeleteWhenMissingModels]
class ResumeTailscale implements ShouldQueue
{
    use Queueable;

    public function __construct(public Project $project) {}

    /**
     * Whether a woken sandbox's project needs it: published through Tailscale from a computer.
     */
    public static function needed(Project $project): bool
    {
        return $project->device_id !== null
            && $project->publish_status === PublishStatus::Live
            && $project->publish_target === PublishTarget::Tailscale;
    }

    public function handle(SandboxTailscalePublisher $publisher): void
    {
        $project = $this->project->fresh();

        if ($project !== null && self::needed($project)) {
            $publisher->resume($project);
        }
    }
}
