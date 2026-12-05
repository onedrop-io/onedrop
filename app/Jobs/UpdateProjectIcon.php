<?php

namespace App\Jobs;

use App\Jobs\Middleware\HoldSandboxAwake;
use App\Models\Project;
use App\Sandbox\Agents\ChatGptSignInFailed;
use App\Sandbox\ProjectIcons;
use App\Sandbox\SandboxException;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\DeleteWhenMissingModels;

#[DeleteWhenMissingModels]
class UpdateProjectIcon implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /** Reading the favicon is quick; drawing one is a single model call. */
    public int $timeout = 120;

    public int $uniqueFor = 120;

    /**
     * @param  bool  $redraw  Draw a new icon even if the app has one.
     */
    public function __construct(public Project $project, public bool $redraw = false) {}

    /**
     * Its sandbox stays awake while it works in it (SBX-014).
     *
     * @return list<object>
     */
    public function middleware(): array
    {
        return [new HoldSandboxAwake(fn () => $this->project->sandbox()->first())];
    }

    public function uniqueId(): string
    {
        return $this->project->id.($this->redraw ? ':redraw' : '');
    }

    /**
     * Pick up the app's favicon (or draw one), or draw a new one when asked.
     */
    public function handle(ProjectIcons $icons): void
    {
        // Its icon comes from the app's own files, which never leave a project kept on its computer (WT-007).
        if ($this->project->local_only) {
            ProjectIcons::doneDrawing($this->project);

            return;
        }

        try {
            $this->redraw ? $icons->draw($this->project) : $icons->sync($this->project);
        } catch (SandboxException|ChatGptSignInFailed $e) {
            report($e);
        } finally {
            ProjectIcons::doneDrawing($this->project);
        }
    }
}
