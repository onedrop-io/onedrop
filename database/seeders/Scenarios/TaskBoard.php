<?php

namespace Database\Seeders\Scenarios;

use App\Enums\MessageRole;
use App\Enums\TaskStage;
use App\Models\Project;
use App\Models\User;

/**
 * A project with tasks in every column of its board: to do, one the agent is working on, one waiting for review with
 * its chat, and a finished one (TASK-001, TASK-002).
 */
class TaskBoard extends Scenario
{
    public function name(): string
    {
        return 'tasks';
    }

    public function description(): string
    {
        return 'A project with tasks to do, in progress, waiting for review and done.';
    }

    public function projectName(): string
    {
        return 'Recipe Box';
    }

    protected function build(User $dev): Project
    {
        $project = Project::factory()->for($dev)->create([
            'name' => $this->projectName(),
            'prompt' => 'A recipe box where I save recipes, tag them and plan the week\'s meals.',
            'read_at' => now(),
        ]);
        $this->sandbox($project);

        $tasks = [
            ['Import recipes from a link', TaskStage::Todo, 'Paste a recipe page\'s address and fill in the title, ingredients and steps.'],
            ['Print a shopping list', TaskStage::Todo, null],
            ['Plan the week\'s meals', TaskStage::InProgress, null],
            ['Add tags and a tag filter', TaskStage::Review, null],
            ['Photo for each recipe', TaskStage::Done, null],
        ];

        foreach ($tasks as $position => [$title, $stage, $description]) {
            $task = $project->tasks()->create([
                'title' => $title,
                'description' => $description,
                'stage' => $stage,
                'position' => $position,
                'read_at' => now(),
            ]);

            if ($stage === TaskStage::Review) {
                $task->messages()->create(['project_id' => $project->id, 'role' => MessageRole::User, 'content' => 'Let me tag recipes (vegetarian, quick, dessert…) and filter the list by tag.']);
                $task->messages()->create(['project_id' => $project->id, 'role' => MessageRole::Activity, 'content' => 'Editing resources/js/pages/recipes/index.tsx', 'meta' => ['step' => ['kind' => 'tool', 'id' => 'tasks-1', 'status' => 'done']], 'detail' => ['path' => 'resources/js/pages/recipes/index.tsx']]);
                $task->messages()->create(['project_id' => $project->id, 'role' => MessageRole::Assistant, 'content' => "Recipes have tags now, and the list has a tag filter above it.\n\nReview the changes, then merge them into Main."]);
            }

            if ($stage === TaskStage::InProgress) {
                $task->messages()->create(['project_id' => $project->id, 'role' => MessageRole::User, 'content' => 'Plan a week of dinners from my saved recipes, one per day.']);
            }
        }

        return $project;
    }
}
