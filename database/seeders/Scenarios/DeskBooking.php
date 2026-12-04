<?php

namespace Database\Seeders\Scenarios;

use App\Enums\MessageRole;
use App\Models\Message;
use App\Models\Project;
use App\Models\User;

/**
 * The fourth recipe's app (RECIPE-005): a desk-booking app with a Postgres database, built by the agent, before it
 * moves to the owner's computer from the desktop app's This computer panel (DESK-006..010). The recipe's video opens
 * it in the desktop app and moves it there.
 */
class DeskBooking extends Scenario
{
    public const PROMPT = 'Desk booking for our office: pick a day, see which desks are free, and book one. Keep it in Postgres.';

    public const REPLY = "**Desk Booking** is running.\n\n- **Pick a day** at the top, and the floor plan shows which desks are free.\n- **Book** a free desk with one click; your bookings are listed on the right.\n- Desks and bookings are kept in **Postgres**, with a few desks to start.\n\nTry it in the preview.";

    public function name(): string
    {
        return 'desks';
    }

    public function description(): string
    {
        return 'A desk-booking app with a Postgres database, ready to move to your computer: the fourth recipe\'s start.';
    }

    public function projectName(): string
    {
        return 'Desk Booking';
    }

    /**
     * The agent's first run after the prompt, in order: [role, content, meta, detail].
     *
     * @return list<array{0: MessageRole, 1: string, 2: array<string, mixed>|null, 3: array<string, mixed>|null}>
     */
    public static function firstRun(): array
    {
        return [
            [MessageRole::Activity, 'Editing database/migrations/create_bookings_table.php', ['step' => ['kind' => 'tool', 'id' => 'desks-1', 'status' => 'done']], ['path' => 'database/migrations/create_bookings_table.php', 'diff' => "@@ -0,0 +1,6 @@\n+Schema::create('bookings', function (Blueprint \$table) {\n+    \$table->id();\n+    \$table->foreignId('desk_id')->constrained();\n+    \$table->string('name');\n+    \$table->date('day');\n+});"]],
            [MessageRole::Activity, 'Editing resources/js/pages/floor.tsx', ['step' => ['kind' => 'tool', 'id' => 'desks-2', 'status' => 'done']], ['path' => 'resources/js/pages/floor.tsx', 'diff' => "@@ -0,0 +1,3 @@\n+export default function Floor({ desks, day }: Props) {\n+  return <FloorPlan desks={desks} day={day} />;\n+}"]],
            [MessageRole::Activity, 'Running Tests', ['step' => ['kind' => 'tool', 'id' => 'desks-3', 'status' => 'done']], ['command' => 'php artisan test', 'output' => "Tests:    18 passed\nDuration: 1.9s"]],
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
