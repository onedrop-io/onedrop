<?php

namespace Database\Seeders\Scenarios;

use App\Enums\MessageRole;
use App\Models\Message;
use App\Models\Project;
use App\Models\User;

/**
 * The fifth recipe's app (RECIPE-006): a dog groomer's booking app with a few parts (its bookings in Postgres, reminders
 * on Redis, the dogs' photos in S3 storage), built by the agent and not published yet. The recipe's video publishes it
 * to Hosting on the organization's own accounts (HOST-003), which puts each part with the provider that does it
 * (HOST-002).
 */
class DogGroomer extends Scenario
{
    public const PROMPT = 'A booking app for my dog grooming shop: customers book a slot, upload a photo of their dog, and get a reminder the day before.';

    public const REPLY = "**Pawprint** is ready.\n\n- **Book a slot**: customers pick a day and a time, and the bookings are kept in a database.\n- **A photo of the dog** goes with each booking, so you know who's coming.\n- **Reminders** go out the day before, by email.\n\nTry it in the preview. When you're happy, click **Publish**.";

    public function name(): string
    {
        return 'groomer';
    }

    public function description(): string
    {
        return 'A booking app with a database, reminders and photo storage, ready to publish: the fifth recipe\'s start.';
    }

    public function projectName(): string
    {
        return 'Pawprint';
    }

    /**
     * The agent's run after the prompt, in order: [role, content, meta, detail].
     *
     * @return list<array{0: MessageRole, 1: string, 2: array<string, mixed>|null, 3: array<string, mixed>|null}>
     */
    public static function firstRun(): array
    {
        return [
            [MessageRole::Activity, 'Editing app/Models/Booking.php', ['step' => ['kind' => 'tool', 'id' => 'groomer-1', 'status' => 'done']], ['path' => 'app/Models/Booking.php', 'diff' => "@@ -0,0 +1,5 @@\n+class Booking extends Model\n+{\n+    protected \$fillable = ['dog', 'owner', 'email', 'starts_at', 'photo'];\n+}"]],
            [MessageRole::Activity, 'Editing app/Jobs/SendReminder.php', ['step' => ['kind' => 'tool', 'id' => 'groomer-2', 'status' => 'done']], ['path' => 'app/Jobs/SendReminder.php', 'diff' => "@@ -0,0 +1,3 @@\n+public function handle(): void\n+{\n+    Mail::to(\$this->booking->email)->send(new SeeYouTomorrow(\$this->booking));"]],
            [MessageRole::Activity, 'Running Tests', ['step' => ['kind' => 'tool', 'id' => 'groomer-3', 'status' => 'done']], ['command' => 'php artisan test', 'output' => "Tests:    24 passed\nDuration: 2.3s"]],
            [MessageRole::Assistant, self::REPLY, null, null],
        ];
    }

    protected function build(User $dev): Project
    {
        $project = Project::factory()->for($dev)->create([
            'name' => $this->projectName(),
            'prompt' => self::PROMPT,
            'read_at' => now(),
        ]);
        $this->sandbox($project);

        $messages = [[MessageRole::User, self::PROMPT, null, null], ...self::firstRun()];

        foreach ($messages as $index => [$role, $content, $meta, $detail]) {
            $message = $project->messages()->create(['role' => $role, 'content' => $content, 'meta' => $meta, 'detail' => $detail]);
            $this->at($message, now()->subMinutes(30 - $index * 2));
        }

        return $project;
    }

    private function at(Message $message, \DateTimeInterface $time): void
    {
        $message->forceFill(['created_at' => $time, 'updated_at' => $time])->saveQuietly();
    }
}
