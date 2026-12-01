<?php

namespace App\Console\Commands;

use App\Models\Project;
use App\Sandbox\ProjectSnapshots;
use App\Sandbox\SandboxException;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('sandbox:snapshot {project? : Project id (default: every project whose sandbox was used in the last day)} {--prune : Only delete old snapshots}')]
#[Description('Take a snapshot of projects\' whole state (SBX-009), then delete snapshots no longer kept.')]
class SnapshotProjects extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(ProjectSnapshots $snapshots): int
    {
        $projects = Project::query()
            ->when(
                $this->argument('project'),
                fn ($query, $id) => $query->whereKey($id),
                // Nothing changes in a sandbox nobody used, and snapshotting it would wake it. A computer's Home isn't
                // backed up (CMP-001): what people keep goes in Drive.
                fn ($query) => $query->apps()->whereHas('sandbox', fn ($sandbox) => $sandbox->where('last_active_at', '>', now()->subDay())),
            )
            ->get();
        $failed = 0;

        foreach ($projects as $project) {
            if (! $this->option('prune') && ! $this->snapshot($snapshots, $project)) {
                $failed++;
            }

            if ($deleted = $snapshots->prune($project)) {
                $this->components->info("Project {$project->id}: deleted {$deleted} old snapshot(s).");
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Snapshot the project, unless the daily run finds it unused since its latest snapshot. False when it failed.
     */
    protected function snapshot(ProjectSnapshots $snapshots, Project $project): bool
    {
        $sandbox = $project->sandbox()->first();
        $latest = $snapshots->latest($project);

        // Unused since its latest snapshot (taken once it went unused): nothing new to keep, and taking one would wake it.
        if (! $this->argument('project') && $latest && $sandbox?->last_active_at?->lte($latest->created_at)) {
            $this->components->info("Project {$project->id}: unused since snapshot {$latest->id}.");

            return true;
        }

        try {
            $snapshot = $snapshots->take($project, $this->argument('project') ? 'manual' : 'daily');
            $this->components->info($snapshot
                ? "Project {$project->id}: snapshot {$snapshot->id} (".number_format($snapshot->size / 1048576, 1).' MB).'
                : "Project {$project->id}: nothing to snapshot.");
        } catch (SandboxException $e) {
            // Either way the snapshot's hold on the sandbox is over, so one it woke sleeps again (SBX-014).
            $this->components->error("Project {$project->id}: {$e->getMessage()}");

            return false;
        }

        return true;
    }
}
