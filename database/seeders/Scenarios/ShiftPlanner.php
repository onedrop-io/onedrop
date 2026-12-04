<?php

namespace Database\Seeders\Scenarios;

use App\Enums\MessageRole;
use App\Enums\TaskStage;
use App\Models\Project;
use App\Models\User;

/**
 * The third recipe's app (RECIPE-004): a team's shift planner with three cards to do on its board (TASK-002). Started
 * together, each gets its own copy of the app at its own address (TASK-003). Each card's run is what the recipe's
 * video plays (VIDEO-001), so the two can't drift.
 */
class ShiftPlanner extends Scenario
{
    /**
     * The cards on the board, in order: [title, description, the stand-in page's look, the agent's reply].
     *
     * @var list<array{0: string, 1: string, 2: string, 3: string}>
     */
    public const TASKS = [
        ['Dark mode', 'A dark theme that follows the phone or computer\'s setting.', 'dark', "**Dark mode** is in: the app follows your phone or computer's setting.\n\nTry it in this task's preview. Main hasn't changed."],
        ['Color-code shifts', 'Kitchen, floor and bar shifts each get their own color, with a key above the week.', 'colors', "Shifts are **color-coded** now: orange for the kitchen, green for the floor, blue for the bar, with a key above the week.\n\nMain hasn't changed."],
        ['Fix: swapped shifts show the old name', 'After two people swap a shift, the week still shows the first person.', 'plain', "**Fixed.** A swapped shift now shows the person who took it, and a test makes sure it stays that way.\n\nMain hasn't changed."],
    ];

    public function name(): string
    {
        return 'shifts';
    }

    public function description(): string
    {
        return 'A shift planner with three cards to do, ready to start side by side: the third recipe\'s start.';
    }

    public function projectName(): string
    {
        return 'Shift Planner';
    }

    /**
     * A card's run once started, in order: [role, content, meta, detail].
     *
     * @return list<array{0: MessageRole, 1: string, 2: array<string, mixed>|null, 3: array<string, mixed>|null}>
     */
    public static function run(int $card): array
    {
        $files = [
            ['resources/css/app.css', "@@ -1,3 +1,8 @@\n+@media (prefers-color-scheme: dark) {\n+  :root {\n+    --page: #0f1320;\n+    --ink: #eef1f8;\n+  }\n+}"],
            ['resources/js/components/shift.tsx', "@@ -4 +4 @@\n-  <span className=\"shift\">\n+  <span className={`shift shift-\${role}`}>"],
            ['app/Actions/SwapShift.php', "@@ -18 +18 @@\n-        \$shift->save();\n+        \$shift->update(['user_id' => \$taker->id]);"],
        ];
        [$path, $diff] = $files[$card];

        return [
            [MessageRole::Activity, "Editing {$path}", ['step' => ['kind' => 'tool', 'id' => "shifts-{$card}-1", 'status' => 'done']], ['path' => $path, 'diff' => $diff]],
            [MessageRole::Activity, 'Running Tests', ['step' => ['kind' => 'tool', 'id' => "shifts-{$card}-2", 'status' => 'done']], ['command' => 'php artisan test', 'output' => "Tests:    42 passed\nDuration: 3.1s"]],
            [MessageRole::Assistant, self::TASKS[$card][3], null, null],
        ];
    }

    protected function build(User $dev): Project
    {
        $project = Project::factory()->for($dev)->create([
            'name' => $this->projectName(),
            'prompt' => 'A weekly shift planner for our restaurant: who works the kitchen, floor and bar each day, and shift swaps.',
            'read_at' => now(),
        ]);
        $this->sandbox($project);

        foreach (self::TASKS as $position => [$title, $description]) {
            $project->tasks()->create([
                'title' => $title,
                'description' => $description,
                'stage' => TaskStage::Todo,
                'position' => $position,
                'read_at' => now(),
            ]);
        }

        return $project;
    }
}
