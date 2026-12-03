<?php

namespace Database\Seeders\Scenarios;

use App\Enums\MessageRole;
use App\Enums\PublishStatus;
use App\Enums\PublishVisibility;
use App\Models\Message;
use App\Models\Project;
use App\Models\User;

/**
 * A published plant-watering app that tracks its requirements (REQ-001), whose agent wrote and ran a browser test for
 * each (TEST-001). The requirements, the tests' results and the demo's storyboard live in the sandbox, so the docs'
 * tests fake them; with the docker provider the agent makes them when asked.
 */
class TestedApp extends Scenario
{
    public function name(): string
    {
        return 'tested';
    }

    public function description(): string
    {
        return 'A published app with requirements tracking on, and a browser test for each requirement.';
    }

    public function projectName(): string
    {
        return 'Plant Pal';
    }

    protected function build(User $dev): Project
    {
        $project = Project::factory()->for($dev)->create([
            'name' => $this->projectName(),
            'prompt' => 'An app that reminds me when to water each of my houseplants.',
            'track_requirements' => true,
            'publish_status' => PublishStatus::Live,
            'publish_visibility' => PublishVisibility::Public,
            'published_url' => 'https://plant-pal.example.ts.net',
            'published_at' => now()->subDay(),
            'published_by' => $dev->id,
            'read_at' => now(),
        ]);
        $this->sandbox($project, ['shell_url' => null]);

        $messages = [
            [MessageRole::User, $project->prompt, null, null],
            [MessageRole::Activity, 'Editing .onedrop/REQ.md', ['step' => ['kind' => 'tool', 'id' => 'tested-1', 'status' => 'done']], ['path' => '.onedrop/REQ.md']],
            [MessageRole::Activity, 'Editing tests/e2e/plants.spec.ts', ['step' => ['kind' => 'tool', 'id' => 'tested-2', 'status' => 'done']], ['path' => 'tests/e2e/plants.spec.ts']],
            [MessageRole::Activity, 'Running Run the browser tests', ['step' => ['kind' => 'tool', 'id' => 'tested-3', 'status' => 'done']], ['command' => 'npx playwright test', 'output' => "Running 4 tests using 1 worker\n\n  4 passed (9.8s)"]],
            [MessageRole::User, 'Let me snooze a reminder until tomorrow when I\'m away.', null, null],
            [MessageRole::Assistant, "Each plant's reminder now has **Snooze**, which moves it to tomorrow.\n\nI added it to the requirements and wrote a test for it. It fails on a phone-sized screen, where the button is hidden; I'll fix that next.", null, null],
        ];

        foreach ($messages as $index => [$role, $content, $meta, $detail]) {
            $message = $project->messages()->create(['role' => $role, 'content' => $content, 'meta' => $meta, 'detail' => $detail]);
            $this->at($message, now()->subMinutes(30 - $index * 4));
        }

        return $project;
    }

    private function at(Message $message, \DateTimeInterface $time): void
    {
        $message->forceFill(['created_at' => $time, 'updated_at' => $time])->saveQuietly();
    }
}
