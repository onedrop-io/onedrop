<?php

namespace Database\Seeders\Scenarios;

use App\Enums\SandboxStatus;
use App\Models\Project;
use App\Models\Sandbox;
use App\Models\User;

/**
 * A project whose sandbox failed to start, with the error and Try again (SBX-001).
 */
class FailedSandbox extends Scenario
{
    public function name(): string
    {
        return 'failed-sandbox';
    }

    public function description(): string
    {
        return 'A project whose sandbox failed to start, showing the error and Try again.';
    }

    public function projectName(): string
    {
        return 'Weather Station';
    }

    protected function build(User $dev): Project
    {
        $project = Project::factory()->for($dev)->create([
            'name' => $this->projectName(),
            'prompt' => 'A dashboard for my backyard weather station\'s temperature and rain readings.',
            'read_at' => now(),
        ]);

        // On the install's own provider, so a real one starts in its place when Try again is clicked.
        Sandbox::factory()->for($project)->create([
            'provider' => config('sandbox.provider'),
            'external_id' => null,
            'status' => SandboxStatus::Failed,
            'preview_url' => null,
            'error' => 'The sandbox didn\'t start in time: the image took longer than 120 seconds to pull.',
        ]);

        return $project;
    }
}
