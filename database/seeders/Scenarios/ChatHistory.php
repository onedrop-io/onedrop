<?php

namespace Database\Seeders\Scenarios;

use App\Enums\MessageRole;
use App\Models\Message;
use App\Models\Project;
use App\Models\User;

/**
 * A project whose agent finished its first run: the prompt, its thinking, the files it read and changed, the tests it
 * ran and its reply (AGT-017), yesterday afternoon (AGT-023).
 */
class ChatHistory extends Scenario
{
    public function name(): string
    {
        return 'chat';
    }

    public function description(): string
    {
        return 'A project after the agent\'s first run: thinking, edits, a test run and its reply.';
    }

    public function projectName(): string
    {
        return 'Time Tracker';
    }

    protected function build(User $dev): Project
    {
        $project = Project::factory()->for($dev)->create([
            'name' => $this->projectName(),
            'prompt' => 'Build a time tracker where I start and stop timers per client and see this week\'s hours.',
            'read_at' => now(),
        ]);
        $this->sandbox($project);

        $messages = [
            [MessageRole::User, $project->prompt, null, null],
            [MessageRole::Activity, 'Thinking', ['step' => ['kind' => 'thinking']], ['text' => 'A **Laravel** app with a `timers` table: each timer belongs to a client and has a start and an end. The week view sums them per client.']],
            [MessageRole::Activity, 'Reading routes/web.php', ['step' => ['kind' => 'tool', 'id' => 'chat-1', 'status' => 'done']], ['path' => 'routes/web.php']],
            [MessageRole::Activity, 'Editing app/Models/Timer.php', ['step' => ['kind' => 'tool', 'id' => 'chat-2', 'status' => 'done']], ['path' => 'app/Models/Timer.php', 'diff' => "@@ -0,0 +1,6 @@\n+class Timer extends Model\n+{\n+    public function minutes(): int\n+    {\n+        return (int) \$this->started_at->diffInMinutes(\$this->stopped_at ?? now());\n+    }"]],
            [MessageRole::Activity, 'Running Run the tests', ['step' => ['kind' => 'tool', 'id' => 'chat-3', 'status' => 'done']], ['command' => 'php artisan test', 'output' => "PASS  Tests\\Feature\\TimerTest\n✓ a timer counts its minutes\n✓ the week view sums hours per client\n\nTests:  2 passed"]],
            [MessageRole::Assistant, "Your time tracker is ready.\n\n- **Start and stop** a timer from each client's card.\n- **This week** shows the hours per client, with a total.\n\nTry starting a timer in the preview.", null, null],
        ];

        // Yesterday at a fixed time of day, so the chat's divider and "Worked for 4m 12s" (AGT-023) look the same in
        // every screenshot.
        $started = now()->subDay()->setTime(16, 0);
        $secondsIn = [0, 8, 40, 95, 160, 252];

        foreach ($messages as $index => [$role, $content, $meta, $detail]) {
            $message = $project->messages()->create(['role' => $role, 'content' => $content, 'meta' => $meta, 'detail' => $detail]);
            $this->at($message, $started->copy()->addSeconds($secondsIn[$index]));
        }

        return $project;
    }

    private function at(Message $message, \DateTimeInterface $time): void
    {
        $message->forceFill(['created_at' => $time, 'updated_at' => $time])->saveQuietly();
    }
}
