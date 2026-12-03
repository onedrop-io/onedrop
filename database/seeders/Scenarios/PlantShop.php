<?php

namespace Database\Seeders\Scenarios;

use App\Enums\MessageRole;
use App\Enums\PublishStatus;
use App\Enums\PublishVisibility;
use App\Models\Message;
use App\Models\Project;
use App\Models\User;

/**
 * A published shop whose sandbox has its preview and SSH addresses, for the Tools panel's pages: Users & Auth,
 * Secrets, Feature Flags, App Storage and Developer (APPAUTH-001, SECRET-001, FLAG-001, STORE-001, DEVTOOLS-001), and
 * the Services tab (SVC-001). What's inside the sandbox (its database, .env, flags and buckets) comes from the
 * sandbox itself: a real one locally, the tests' fakes in the docs' screenshots.
 */
class PlantShop extends Scenario
{
    public function name(): string
    {
        return 'tools';
    }

    public function description(): string
    {
        return 'A published houseplant shop, to open its Tools panel and Services tab.';
    }

    public function projectName(): string
    {
        return 'Plant Shop';
    }

    protected function build(User $dev): Project
    {
        $project = Project::factory()->for($dev)->create([
            'name' => $this->projectName(),
            'prompt' => 'An online shop for houseplants: a catalog with care tips, a cart and checkout with Stripe, and customer accounts.',
            'read_at' => now(),
            'publish_status' => PublishStatus::Live,
            'publish_visibility' => PublishVisibility::Private,
            'published_url' => 'https://plant-shop.tail4c2e.ts.net',
        ]);
        $this->sandbox($project, ['preview_url' => 'http://127.0.0.1:49152', 'ssh_address' => '127.0.0.1:49222']);

        $messages = [
            [MessageRole::User, $project->prompt],
            [MessageRole::Assistant, "Your plant shop is ready.\n\n- **Catalog**: every plant has photos, light and watering tips, and a price.\n- **Checkout** uses Stripe: add your `STRIPE_SECRET_KEY` in **Tools → Secrets**.\n- **Accounts**: customers sign up with email and password or Google, and see their past orders."],
        ];

        foreach ($messages as $index => [$role, $content]) {
            $message = $project->messages()->create(['role' => $role, 'content' => $content]);
            $this->at($message, now()->subMinutes(20 - $index * 8));
        }

        return $project;
    }

    private function at(Message $message, \DateTimeInterface $time): void
    {
        $message->forceFill(['created_at' => $time, 'updated_at' => $time])->saveQuietly();
    }
}
