<?php

namespace Database\Seeders\Scenarios;

use App\Enums\DeploymentStatus;
use App\Enums\HostedServiceKind;
use App\Enums\MessageRole;
use App\Models\HostedService;
use App\Models\Project;
use App\Models\User;

/**
 * A book club app published to Hosting on Fly.io (HOST-001): three deploys to roll back to (HOST-005), its machine,
 * volume and SQLite backups (HOST-002), and two changes in the sandbox that the hosted app doesn't have yet (HOST-004).
 */
class HostedApp extends Scenario
{
    public function name(): string
    {
        return 'hosted';
    }

    public function description(): string
    {
        return 'A book club app hosted on Fly.io, with earlier deploys and changes waiting to go out.';
    }

    public function projectName(): string
    {
        return 'Book Club';
    }

    protected function build(User $dev): Project
    {
        $project = Project::factory()->for($dev)->create([
            'name' => $this->projectName(),
            'prompt' => 'A book club app: this month\'s book, who\'s hosting, and a thread to talk about each chapter.',
            'read_at' => now(),
            'publish_status' => 'live',
            'publish_target' => 'hosting',
            'publish_visibility' => 'public',
            'published_url' => 'https://book-club.fly.dev',
            'published_default_url' => 'https://book-club.fly.dev',
            'published_at' => now()->subDay(),
            'published_by' => $dev->id,
            'hosting_platform' => 'fly-cloudflare',
            'hosting_changes' => ['count' => 2, 'commits' => [
                ['sha' => 'c41e9a7', 'message' => 'Let members vote on next month\'s book'],
                ['sha' => '8b02d5f', 'message' => 'Show the meeting address on a map'],
            ]],
        ]);
        $this->sandbox($project);

        $messages = [
            [MessageRole::User, $project->prompt],
            [MessageRole::Assistant, "Your book club app is ready: **This month** shows the book and the host, and each chapter has its own thread.\n\nPublish it to Hosting so it keeps running when your sandbox sleeps."],
            [MessageRole::User, 'Let members vote on next month\'s book, and show the meeting address on a map.'],
            [MessageRole::Assistant, "Both are in:\n\n- **Vote** lists the suggestions; each member gets one vote, and the winner is picked on the 25th.\n- **Meeting** shows the host's address on a map.\n\nClick **Update** in the Publish menu to send them to the hosted app."],
        ];

        foreach ($messages as $index => [$role, $content]) {
            $message = $project->messages()->create(['role' => $role, 'content' => $content]);
            $time = now()->subMinutes(90 - $index * 20);
            $message->forceFill(['created_at' => $time, 'updated_at' => $time])->saveQuietly();
        }

        $deploys = [
            [1, 'e1f2a3b', 9, "Reading the app… Laravel with SQLite\nBuilding the image\nStarting it\nLive at https://book-club.fly.dev."],
            [2, '5d6c7b8', 4, "Reading the app… Laravel with SQLite\nBuilding the image (cached)\nStarting it\nLive at https://book-club.fly.dev."],
            [3, '9a8b7c6', 1, "Reading the app… Laravel with SQLite\nBuilding the image (cached)\nStarting it\nLive at https://book-club.fly.dev."],
        ];

        foreach ($deploys as [$number, $commit, $daysAgo, $log]) {
            $deployment = $project->deployments()->create([
                'user_id' => $dev->id,
                'number' => $number,
                'kind' => 'server',
                'host' => 'fly',
                'status' => DeploymentStatus::Live,
                'step' => 'done',
                'state' => ['manifest' => ['sqlite' => ['database/database.sqlite']]],
                'image' => "registry.fly.io/book-club:deployment-{$number}",
                'commit' => str_pad($commit, 40, '0'),
                'url' => 'https://book-club.fly.dev',
                'log' => $log,
                'finished_at' => now()->subDays($daysAgo),
            ]);
            $deployment->forceFill(['created_at' => now()->subDays($daysAgo)->subMinutes(3), 'updated_at' => now()->subDays($daysAgo)])->saveQuietly();
        }

        $services = [
            [HostedServiceKind::App, 'fly', 'book-club', 'iad'],
            [HostedServiceKind::Volume, 'fly', 'book_club_data', 'iad'],
            [HostedServiceKind::Backup, 'cloudflare', 'book-club-sqlite-backups', null],
        ];

        foreach ($services as [$kind, $provider, $name, $region]) {
            $project->hostedServices()->create([
                'kind' => $kind,
                'provider' => $provider,
                'owner' => HostedService::OWNER_PLATFORM,
                'name' => $name,
                'region' => $region,
            ]);
        }

        return $project;
    }
}
