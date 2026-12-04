<?php

namespace Database\Seeders\Scenarios;

use App\Enums\MessageRole;
use App\Models\Message;
use App\Models\Project;
use App\Models\User;

/**
 * The phone recipe's app (RECIPE-009): a sign-up for a Saturday pickup game, described, built and published from a
 * phone (PUB-001). Its chat is what the recipe's video plays as the agent's first run (VIDEO-001), so the two can't
 * drift.
 */
class PickupSoccer extends Scenario
{
    public const PROMPT = 'Our Saturday pickup soccer: tap I\'m in, see who\'s coming, and split us into two even teams.';

    public function name(): string
    {
        return 'soccer';
    }

    public function description(): string
    {
        return 'An app described, built and published from a phone: the phone recipe\'s end state.';
    }

    public function projectName(): string
    {
        return 'Pickup Soccer';
    }

    /**
     * The agent's first run after the prompt, in order: [role, content, meta, detail].
     *
     * @return list<array{0: MessageRole, 1: string, 2: array<string, mixed>|null, 3: array<string, mixed>|null}>
     */
    public static function firstRun(): array
    {
        return [
            [MessageRole::Activity, 'Thinking', ['step' => ['kind' => 'thinking']], ['text' => 'A one-screen **sign-up for Saturday\'s game**, made for phones: a big **I\'m in** button, who\'s coming, and two even teams once enough people are in.']],
            [MessageRole::Activity, 'Editing app/Models/Player.php', ['step' => ['kind' => 'tool', 'id' => 'soccer-1', 'status' => 'done']], ['path' => 'app/Models/Player.php', 'diff' => "@@ -0,0 +1,5 @@\n+class Player extends Model\n+{\n+    protected \$fillable = ['name', 'game_id'];\n+}"]],
            [MessageRole::Activity, 'Editing resources/js/pages/game.tsx', ['step' => ['kind' => 'tool', 'id' => 'soccer-2', 'status' => 'done']], ['path' => 'resources/js/pages/game.tsx', 'diff' => "@@ -0,0 +1,4 @@\n+export default function Game({ players }: Props) {\n+    const [blue, orange] = splitTeams(players);\n+    return <SignUp players={players} teams={[blue, orange]} />;\n+}"]],
            [MessageRole::Activity, 'Running Run the tests', ['step' => ['kind' => 'tool', 'id' => 'soccer-3', 'status' => 'done']], ['command' => 'php artisan test', 'output' => "PASS  Tests\\Feature\\GameTest\n✓ a player can say they're in\n✓ players are split into two even teams\n\nTests:  2 passed"]],
            [MessageRole::Assistant, self::REPLY, null, null],
        ];
    }

    public const REPLY = "Your pickup soccer sign-up is ready.\n\n- **Tap I'm in** with your name, and you're on the list.\n- **Two even teams** are picked once eight are in, and change as people join.\n- **Made for phones:** one screen, big buttons.\n\nTry it in the Preview tab, then tap **Publish** to send the link to the group.";

    protected function build(User $dev): Project
    {
        $project = Project::factory()->for($dev)->create([
            'name' => $this->projectName(),
            'prompt' => self::PROMPT,
            'read_at' => now(),
            'publish_status' => 'live',
            'publish_target' => 'domain',
            'publish_visibility' => 'public',
            'published_url' => "https://pickup-soccer-{$dev->id}.onedrop.example.com",
            'published_default_url' => "https://pickup-soccer-{$dev->id}.onedrop.example.com",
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
