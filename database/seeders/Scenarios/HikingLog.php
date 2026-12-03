<?php

namespace Database\Seeders\Scenarios;

use App\Enums\MessageRole;
use App\Models\Project;
use App\Models\User;

/**
 * A hiking log connected to a GitHub repository (GIT-004), with the agent's last turn not yet committed, for Source
 * Control (SCM-001) and the repository's pull requests (GIT-013). Its files, commits and pull requests come from the
 * sandbox and GitHub, so tests fake those.
 */
class HikingLog extends Scenario
{
    public function name(): string
    {
        return 'github';
    }

    public function description(): string
    {
        return 'A hiking log connected to GitHub, with uncommitted changes from the agent.';
    }

    public function projectName(): string
    {
        return 'Hiking Log';
    }

    protected function build(User $dev): Project
    {
        $project = Project::factory()->for($dev)->create([
            'name' => $this->projectName(),
            'prompt' => 'A hiking log where I record the trails I walk, with distance, elevation and a photo.',
            'read_at' => now(),
            'git_remote_url' => 'https://github.com/trailcrew/hiking-log.git',
        ]);
        $this->sandbox($project);

        $messages = [
            [MessageRole::User, 'Add an elevation chart to each trail.'],
            [MessageRole::Assistant, "Each trail card now has an **elevation chart** under its photo, drawn from the GPX file's points, with the highest point marked.\n\nThe changes are ready to review in Source Control."],
        ];

        foreach ($messages as $index => [$role, $content]) {
            $message = $project->messages()->create(['role' => $role, 'content' => $content]);
            $time = now()->subMinutes(20 - $index * 6);
            $message->forceFill(['created_at' => $time, 'updated_at' => $time])->saveQuietly();
        }

        return $project;
    }
}
