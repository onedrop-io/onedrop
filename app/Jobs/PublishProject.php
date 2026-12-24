<?php

namespace App\Jobs;

use App\Enums\PublishStatus;
use App\Enums\PublishVisibility;
use App\Jobs\Middleware\HoldSandboxAwake;
use App\Models\Project;
use App\Sandbox\AbuseCheck;
use App\Sandbox\Agents\AgentQueue;
use App\Sandbox\Publishing\HostingPublisher;
use App\Sandbox\Publishing\PublishedCopy;
use App\Sandbox\Publishing\Publishers;
use App\Sandbox\Publishing\PublishException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\DeleteWhenMissingModels;
use Illuminate\Support\Facades\Cache;
use Throwable;

#[DeleteWhenMissingModels]
class PublishProject implements ShouldQueue
{
    use Queueable;

    /**
     * Create a new job instance.
     */
    public function __construct(public Project $project) {}

    /**
     * Its sandbox stays awake while it works in it (SBX-014).
     *
     * @return list<object>
     */
    public function middleware(): array
    {
        return [new HoldSandboxAwake(fn () => $this->project->sandbox()->first())];
    }

    /** How long the agent is asked for a production start only once, however often it's published meanwhile. */
    public const START_REQUEST_SECONDS = 1800;

    /**
     * On the hosted install, check a public app for abuse first (PUB-003): one that looks like it waits for a
     * platform admin instead. Visitors get the app's production copy, never its dev server (PUB-005): an app with a
     * server and no production start waits for the agent to write one. Then start the endpoint, and let
     * ConfirmPublication wait for it to come up.
     */
    public function handle(Publishers $publishers, AbuseCheck $abuse, PublishedCopy $copy, AgentQueue $queue): void
    {
        if ($this->project->publish_visibility === PublishVisibility::Public && $abuse->enabled()
            && $abuse->run($this->project, 'publish')->blocksPublic()) {
            return;
        }

        $publisher = $publishers->forProject($this->project);

        if (! $publisher instanceof HostingPublisher) {
            if ($copy->needsStart($this->project)) {
                if (Cache::add("publish-start-request:{$this->project->id}", true, self::START_REQUEST_SECONDS)) {
                    $queue->send($this->project, PublishedCopy::START_REQUEST);
                }

                $this->project->update(['publish_waiting_for' => ConfirmPublication::WAITING_FOR_START]);
            } else {
                $copy->prepare($this->project);
            }
        }

        try {
            $publisher->start($this->project);
        } catch (PublishException $e) {
            $this->project->update(['publish_status' => PublishStatus::Failed, 'publish_error' => $e->getMessage()]);

            return;
        }

        ConfirmPublication::dispatch($this->project)->delay(now()->addSeconds(2));
    }

    /**
     * Something crashed while starting (e.g. a command timed out): fail visibly rather than stay "Publishing…" forever.
     */
    public function failed(?Throwable $exception): void
    {
        $project = $this->project->fresh();

        if ($project?->publish_status !== PublishStatus::Publishing) {
            return;
        }

        $project->update([
            'publish_status' => PublishStatus::Failed,
            'publish_error' => 'Publishing stopped unexpectedly. Try again.',
        ]);
    }
}
