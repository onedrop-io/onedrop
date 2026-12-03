<?php

namespace Database\Seeders\Scenarios;

use App\Enums\DeploymentStatus;
use App\Enums\HostedServiceKind;
use App\Enums\MessageRole;
use App\Models\HostedService;
use App\Models\Message;
use App\Models\Project;
use App\Models\User;

/**
 * The second recipe's app (RECIPE-003): an open-source cookbook imported from GitHub (PRJ-009), changed by the agent
 * into "Nana's Kitchen", and published to Hosting on Vercel (HOST-011). Its chat is what the recipe's video plays as
 * the agent's first run (VIDEO-001), so the two can't drift.
 */
class Cookbook extends Scenario
{
    /** The open-source app it starts from. */
    public const REPOSITORY = 'opencook/cookbook';

    public const PROMPT = 'Make it ours: call it Nana\'s Kitchen, use warm colors, and add a Print button to each recipe.';

    public const REPLY = "It's yours now: **Nana's Kitchen**.\n\n- **The name** is in the header and the browser tab.\n- **Warm colors**: cream pages, terracotta buttons, and a serif for the titles.\n- **Print** on every recipe prints just the ingredients and steps, one page.\n\nThe app's own features are untouched. Click **Publish**, then **Hosting**, to put it online.";

    public function name(): string
    {
        return 'cookbook';
    }

    public function description(): string
    {
        return 'An open-source app imported from GitHub, changed by the agent and hosted on Vercel: the second recipe\'s end state.';
    }

    public function projectName(): string
    {
        return 'Cookbook';
    }

    /**
     * The agent's first run after the prompt, in order: [role, content, meta, detail].
     *
     * @return list<array{0: MessageRole, 1: string, 2: array<string, mixed>|null, 3: array<string, mixed>|null}>
     */
    public static function firstRun(): array
    {
        return [
            [MessageRole::Activity, 'Thinking', ['step' => ['kind' => 'thinking']], ['text' => 'A **Vite + React** app that keeps recipes in the browser. The name lives in `index.html` and the header, the colors in `theme.css`, and each recipe is a `RecipeCard`, so the Print button goes there.']],
            [MessageRole::Activity, 'Editing src/theme.css', ['step' => ['kind' => 'tool', 'id' => 'cookbook-1', 'status' => 'done']], ['path' => 'src/theme.css', 'diff' => "@@ -1,4 +1,4 @@\n :root {\n-  --page: #ffffff;\n-  --accent: #2563eb;\n+  --page: #fbf4ea;\n+  --accent: #c2562f;\n }"]],
            [MessageRole::Activity, 'Editing src/components/Header.tsx', ['step' => ['kind' => 'tool', 'id' => 'cookbook-2', 'status' => 'done']], ['path' => 'src/components/Header.tsx', 'diff' => "@@ -3 +3 @@\n-      <h1>Cookbook</h1>\n+      <h1>Nana's Kitchen</h1>"]],
            [MessageRole::Activity, 'Editing src/components/RecipeCard.tsx', ['step' => ['kind' => 'tool', 'id' => 'cookbook-3', 'status' => 'done']], ['path' => 'src/components/RecipeCard.tsx', 'diff' => "@@ -12,0 +13,3 @@\n+      <button onClick={() => printRecipe(recipe)} className=\"print\">\n+        Print\n+      </button>"]],
            [MessageRole::Activity, 'Running Build and test', ['step' => ['kind' => 'tool', 'id' => 'cookbook-4', 'status' => 'done']], ['command' => 'npm run build && npm test', 'output' => "vite v6 building for production...\n✓ built in 2.1s\n\n✓ src/RecipeCard.test.tsx (3 tests)\nTests  3 passed"]],
            [MessageRole::Assistant, self::REPLY, null, null],
        ];
    }

    protected function build(User $dev): Project
    {
        $url = "https://cookbook-{$dev->id}-k7m2.vercel.app";
        $project = Project::factory()->for($dev)->create([
            'name' => $this->projectName(),
            'prompt' => self::PROMPT,
            'read_at' => now(),
            'git_remote_url' => 'https://github.com/'.self::REPOSITORY.'.git',
            'publish_status' => 'live',
            'publish_target' => 'hosting',
            'publish_visibility' => 'public',
            'published_url' => $url,
            'published_default_url' => $url,
            'published_at' => now()->subMinutes(20),
            'published_by' => $dev->id,
            'hosting_platform' => 'vercel',
        ]);
        $this->sandbox($project);

        $messages = [[MessageRole::User, self::PROMPT, null, null], ...self::firstRun()];

        foreach ($messages as $index => [$role, $content, $meta, $detail]) {
            $message = $project->messages()->create(['role' => $role, 'content' => $content, 'meta' => $meta, 'detail' => $detail]);
            $this->at($message, now()->subMinutes(40 - $index * 2));
        }

        $deployment = $project->deployments()->create([
            'user_id' => $dev->id,
            'number' => 1,
            'kind' => 'static',
            'host' => 'vercel',
            'status' => DeploymentStatus::Live,
            'step' => 'done',
            'commit' => str_pad('4c1d2e9', 40, '0'),
            'url' => $url,
            'log' => "Reading the app… a front end (Vite)\nBuilding it with npm run build\nSending 38 files to Vercel\nVercel is building it\nLive at {$url}.",
            'finished_at' => now()->subMinutes(20),
        ]);
        $deployment->forceFill(['created_at' => now()->subMinutes(22), 'updated_at' => now()->subMinutes(20)])->saveQuietly();

        $project->hostedServices()->create([
            'kind' => HostedServiceKind::Web,
            'provider' => 'vercel',
            'owner' => HostedService::OWNER_PLATFORM,
            'name' => "cookbook-{$dev->id}-k7m2",
            'external_id' => 'prj_cookbook',
        ]);

        return $project;
    }

    private function at(Message $message, \DateTimeInterface $time): void
    {
        $message->forceFill(['created_at' => $time, 'updated_at' => $time])->saveQuietly();
    }
}
