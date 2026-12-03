<?php

namespace Database\Seeders\Scenarios;

use App\Enums\MessageRole;
use App\Models\Message;
use App\Models\Project;
use App\Models\User;

/**
 * The first recipe's app (RECIPE-002): a potluck sign-up sheet built from one sentence on a Claude subscription and
 * published publicly to the install's domain (PUB-001). Its chat is what the recipe's video plays as the agent's
 * first run (VIDEO-001), so the two can't drift.
 */
class PotluckSignup extends Scenario
{
    public const PROMPT = 'A sign-up sheet for our street\'s potluck on Sunday: people add their name and what they\'re bringing, so we don\'t end up with five salads.';

    public function name(): string
    {
        return 'potluck';
    }

    public function description(): string
    {
        return 'A beginner\'s first app from one sentence, published publicly: the first recipe\'s end state.';
    }

    public function projectName(): string
    {
        return 'Potluck Sign-up';
    }

    /**
     * The agent's first run after the prompt, in order: [role, content, meta, detail].
     *
     * @return list<array{0: MessageRole, 1: string, 2: array<string, mixed>|null, 3: array<string, mixed>|null}>
     */
    public static function firstRun(): array
    {
        return [
            [MessageRole::Activity, 'Thinking', ['step' => ['kind' => 'thinking']], ['text' => 'A one-page **sign-up sheet**: each neighbor adds their name and a dish, and the dishes are grouped into mains, sides, desserts and drinks, so it\'s easy to see what\'s missing.']],
            [MessageRole::Activity, 'Editing app/Models/Dish.php', ['step' => ['kind' => 'tool', 'id' => 'potluck-1', 'status' => 'done']], ['path' => 'app/Models/Dish.php', 'diff' => "@@ -0,0 +1,5 @@\n+class Dish extends Model\n+{\n+    protected \$fillable = ['guest', 'name', 'course'];\n+}"]],
            [MessageRole::Activity, 'Editing resources/js/pages/potluck.tsx', ['step' => ['kind' => 'tool', 'id' => 'potluck-2', 'status' => 'done']], ['path' => 'resources/js/pages/potluck.tsx', 'diff' => "@@ -0,0 +1,4 @@\n+export default function Potluck({ dishes }: Props) {\n+    const courses = ['Mains', 'Sides', 'Desserts', 'Drinks'];\n+    return <SignUpSheet courses={courses} dishes={dishes} />;\n+}"]],
            [MessageRole::Activity, 'Running Run the tests', ['step' => ['kind' => 'tool', 'id' => 'potluck-3', 'status' => 'done']], ['command' => 'php artisan test', 'output' => "PASS  Tests\\Feature\\PotluckTest\n✓ a neighbor can add a dish\n✓ dishes are grouped by course\n\nTests:  2 passed"]],
            [MessageRole::Assistant, self::REPLY, null, null],
        ];
    }

    public const REPLY = "Your potluck sign-up sheet is ready.\n\n- **Add yourself** with your name and the dish you're bringing.\n- **Dishes are grouped** into mains, sides, desserts and drinks, so gaps are easy to spot.\n- **A heads-up** shows when a course already has three dishes.\n\nTry adding a dish in the preview, then click **Publish** to share it with your neighbors.";

    protected function build(User $dev): Project
    {
        $project = Project::factory()->for($dev)->create([
            'name' => $this->projectName(),
            'prompt' => self::PROMPT,
            'read_at' => now(),
            'publish_status' => 'live',
            'publish_target' => 'domain',
            'publish_visibility' => 'public',
            'published_url' => "https://potluck-sign-up-{$dev->id}.onedrop.example.com",
            'published_default_url' => "https://potluck-sign-up-{$dev->id}.onedrop.example.com",
            'published_at' => now()->subHour(),
            'published_by' => $dev->id,
        ]);
        $this->sandbox($project);

        $messages = [[MessageRole::User, self::PROMPT, null, null], ...self::firstRun()];

        foreach ($messages as $index => [$role, $content, $meta, $detail]) {
            $message = $project->messages()->create(['role' => $role, 'content' => $content, 'meta' => $meta, 'detail' => $detail]);
            $this->at($message, now()->subMinutes(80 - $index * 2));
        }

        return $project;
    }

    private function at(Message $message, \DateTimeInterface $time): void
    {
        $message->forceFill(['created_at' => $time, 'updated_at' => $time])->saveQuietly();
    }
}
