<?php

namespace App\Console\Commands;

use App\Enums\SandboxStatus;
use App\Models\Project;
use App\Sandbox\SandboxException;
use App\Sandbox\SandboxUpdater;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('sandbox:update {project? : Project id (default: every project)}')]
#[Description('Bring sandboxes up to date now: copy in changed tool files, or move them to the current image keeping their files. Skips projects the agent is working on.')]
class UpdateSandboxes extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(SandboxUpdater $updater): int
    {
        $projects = Project::query()
            ->when($this->argument('project'), fn ($query, $id) => $query->whereKey($id))
            ->whereHas('sandbox', fn ($query) => $query->where('status', SandboxStatus::Running))
            ->get();
        $updated = 0;
        $failed = 0;

        foreach ($projects as $project) {
            if ($project->mainSandboxBusy()) {
                $this->components->warn("Skipped project {$project->id}: the agent is working on it.");

                continue;
            }

            try {
                // Held awake for it (woken if it slept, or stopped outside the app: Docker restarted), then let sleep
                // again unless someone's using it, so a run of updates doesn't leave every sandbox it touched running.
                $changed = $project->sandbox->holding('update', fn () => $updater->updateIfOutdated($project, wait: true));

                if ($changed) {
                    $updated++;
                    $this->components->info("Updated project {$project->id}.");
                }
            } catch (SandboxException $e) {
                $failed++;
                $this->components->error("Project {$project->id}: {$e->getMessage()}");
            }
        }

        $this->components->info($updated === 0 && $failed === 0 ? 'Every sandbox is up to date.' : "Updated {$updated} sandbox(es).");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
