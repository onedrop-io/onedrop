<?php

namespace Database\Seeders\Scenarios;

use App\Enums\DomainStatus;
use App\Enums\MessageRole;
use App\Models\Project;
use App\Models\User;

/**
 * A bakery's ordering site, published publicly to the install's domain (PUB-001, PUB-002), served at a domain of its
 * own with a second one waiting for DNS (DOM-001, DOM-002), and shared on a public page (SHARE-001). The share page's
 * screenshot comes from the sandbox, so it has none until the card is taken (tests put one in).
 */
class BakerySite extends Scenario
{
    public function name(): string
    {
        return 'bakery';
    }

    public function description(): string
    {
        return 'A published bakery site with its own domains and a public share page.';
    }

    public function projectName(): string
    {
        return 'Corner Bakery';
    }

    protected function build(User $dev): Project
    {
        $project = Project::factory()->for($dev)->create([
            'name' => $this->projectName(),
            'prompt' => 'A website for our neighborhood bakery: today\'s bread and pastries, opening hours, and pre-orders for pickup.',
            'read_at' => now(),
            'publish_status' => 'live',
            'publish_target' => 'domain',
            'publish_visibility' => 'public',
            'published_url' => 'https://bakery.example.com',
            'published_default_url' => "https://corner-bakery-{$dev->id}.onedrop.example.com",
            'published_at' => now()->subDays(3),
            'published_by' => $dev->id,
        ]);
        $this->sandbox($project);

        $messages = [
            [MessageRole::User, $project->prompt],
            [MessageRole::Assistant, "Your bakery site is ready.\n\n- **Today's bake** lists the bread and pastries, with what's sold out.\n- **Pre-order** takes a name, a pickup time and what to set aside.\n- **Hours and directions** are in the footer.\n\nPublish it when you're happy with it."],
            [MessageRole::User, 'Add a banner for the holiday hours.'],
            [MessageRole::Assistant, 'Done: a banner across the top says **Closed Dec 25–26**, and it hides itself after the 26th.'],
        ];

        foreach ($messages as $index => [$role, $content]) {
            $message = $project->messages()->create(['role' => $role, 'content' => $content]);
            $time = now()->subDays(3)->subMinutes(40 - $index * 10);
            $message->forceFill(['created_at' => $time, 'updated_at' => $time])->saveQuietly();
        }

        $project->domains()->create([
            'hostname' => 'bakery.example.com',
            'primary' => true,
            'status' => DomainStatus::Active,
            'via' => 'caddy',
            'records' => [['type' => 'CNAME', 'name' => 'bakery.example.com', 'value' => 'onedrop.example.com']],
            'checked_at' => now()->subDays(3),
            'verified_at' => now()->subDays(3),
        ]);
        $project->domains()->create([
            'hostname' => 'order.example.com',
            'primary' => false,
            'status' => DomainStatus::Pending,
            'via' => 'caddy',
            'records' => [['type' => 'CNAME', 'name' => 'order.example.com', 'value' => 'onedrop.example.com']],
            'checked_at' => now()->subMinutes(5),
        ]);

        $project->share()->create([
            'slug' => 'corner-bakery-k3m9q2xa',
            'prompt' => $project->prompt,
            'page_path' => '/',
            'views' => 214,
            'remixes' => 9,
        ]);

        return $project;
    }
}
