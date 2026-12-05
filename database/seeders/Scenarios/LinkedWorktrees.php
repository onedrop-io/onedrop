<?php

namespace Database\Seeders\Scenarios;

use App\Actions\Auth\DesktopSignIn;
use App\Enums\TaskStage;
use App\Models\Project;
use App\Models\User;

/**
 * A repository linked from the dev user's computer with `onedrop link` (WT-001), whose three worktrees are tasks in
 * different states (WT-002, WT-003, WT-009): one synced, with its copy running; one sending its changes, with no copy
 * yet; and one whose computer went offline.
 */
class LinkedWorktrees extends Scenario
{
    public const COMPUTER = 'Dev’s MacBook Pro';

    public function name(): string
    {
        return 'worktrees';
    }

    public function description(): string
    {
        return 'A repository linked from your computer, its three worktrees as tasks: synced, sending, and offline.';
    }

    public function projectName(): string
    {
        return 'Platform';
    }

    protected function build(User $dev): Project
    {
        $computer = $dev->tokens()->firstOrCreate(
            ['name' => self::COMPUTER],
            ['token' => hash('sha256', 'scenario-worktrees-'.$dev->id), 'abilities' => [DesktopSignIn::ABILITY]],
        );

        $project = Project::factory()->for($dev)->create([
            'name' => $this->projectName(),
            'prompt' => 'I linked this app from my computer. Get it running in the preview.',
            'git_remote_url' => 'https://github.com/example/platform.git',
            'linked_device_id' => $computer->id,
            'read_at' => now(),
        ]);
        $this->sandbox($project);

        $worktrees = [
            ['fix-shares-report', 'synced', now()->subMinutes(2), true],
            ['new-billing', 'sending', null, false],
            ['search-filters', 'offline', now()->subHours(3), false],
        ];

        foreach ($worktrees as $index => [$branch, $state, $syncedAt, $copy]) {
            $task = $project->tasks()->create([
                'title' => $branch,
                'stage' => TaskStage::InProgress,
                'position' => $index + 1,
                'worktree_device_id' => $computer->id,
                'worktree_key' => "wt-{$branch}",
                'worktree_path' => "/Users/dev/code/platform/.worktrees/{$branch}",
                'worktree_branch' => $branch,
                'worktree_pushed' => $copy,
                'worktree_sync_state' => $state,
                'worktree_synced_at' => $syncedAt,
            ]);

            if ($copy && config('sandbox.provider') === 'fake') {
                $this->sandbox($project, ['task_id' => $task->id]);
            }
        }

        return $project;
    }
}
