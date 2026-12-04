<?php

namespace Database\Seeders\Scenarios;

use App\Enums\DomainStatus;
use App\Enums\MessageRole;
use App\Enums\PublishStatus;
use App\Enums\PublishVisibility;
use App\Models\Message;
use App\Models\Project;
use App\Models\User;

/**
 * A shop published at its own domain, whose sandbox has its preview and SSH addresses, for the Tools panel's pages:
 * Domains, Monitoring, Database, Users & Auth, Secrets, Feature Flags, App Storage and Developer (DOM-001, MON-001,
 * DB-001, APPAUTH-001, SECRET-001, FLAG-001, STORE-001, DEVTOOLS-001), the Services tab (SVC-001), and the tools
 * recipe's video (RECIPE-008). What's inside the sandbox (its database, .env, flags and buckets) comes from the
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
        return 'A houseplant shop published at its own domain, to open its Tools panel and Services tab.';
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
            'publish_target' => 'domain',
            'publish_visibility' => PublishVisibility::Public,
            'published_url' => 'https://plantshop.example.com',
            'published_default_url' => "https://plant-shop-{$dev->id}.onedrop.example.com",
            'published_at' => now()->subDays(6),
            'published_by' => $dev->id,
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

        foreach (['plantshop.example.com', 'www.plantshop.example.com'] as $index => $hostname) {
            $project->domains()->create([
                'hostname' => $hostname,
                'primary' => $index === 0,
                'status' => DomainStatus::Active,
                'via' => 'caddy',
                'records' => [['type' => 'CNAME', 'name' => $hostname, 'value' => 'onedrop.example.com']],
                'checked_at' => now()->subDays(6),
                'verified_at' => now()->subDays(6),
            ]);
        }

        return $project;
    }

    private function at(Message $message, \DateTimeInterface $time): void
    {
        $message->forceFill(['created_at' => $time, 'updated_at' => $time])->saveQuietly();
    }
}
