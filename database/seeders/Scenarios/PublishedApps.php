<?php

namespace Database\Seeders\Scenarios;

use App\Enums\GroupRole;
use App\Models\Group;
use App\Models\Project;
use App\Models\User;

/**
 * The organization's Apps page with a handful of published apps from the dev user and Sam (APPS-001..003): one
 * featured, one pinned, some in groups, private and public.
 */
class PublishedApps extends Scenario
{
    public function name(): string
    {
        return 'apps';
    }

    public function description(): string
    {
        return 'Published apps from the dev user and Sam, featured, pinned and in groups, for the Apps page.';
    }

    public function projectName(): string
    {
        return 'Team Directory';
    }

    protected function build(User $dev): Project
    {
        $sam = User::query()->where('email', 'sam@example.com')->first() ?? $dev;
        $engineering = Group::query()->where('name', 'Engineering')->first();
        $operations = Group::query()->where('name', 'Operations')->first() ?? Group::factory()
            ->ownedBy($dev)
            ->hasAttached($sam, ['role' => GroupRole::Member->value], 'members')
            ->create(['name' => 'Operations', 'description' => 'Office, travel and the money side.']);

        $directory = $this->app($dev, $this->projectName(), 'team.example.com', 'private', daysAgo: 12, groups: [$engineering, $operations]);
        $directory->forceFill(['apps_featured_at' => now()->subDays(10)])->save();

        $this->app($dev, 'Release Notes', 'releases.example.com', 'public', daysAgo: 4, groups: [$engineering]);
        $this->app($dev, 'Status Page', 'status.example.com', 'public', daysAgo: 20, groups: [$engineering]);
        $expenses = $this->app($sam, 'Expense Tracker', 'expenses.example.com', 'private', daysAgo: 6, groups: [$operations]);
        $this->app($sam, 'Lunch Orders', 'lunch.example.com', 'public', daysAgo: 2, groups: [$operations]);
        $this->app($sam, 'Room Booking', 'rooms.example.com', 'private', daysAgo: 15);

        $dev->pinnedApps()->syncWithoutDetaching([$expenses->id]);

        return $directory;
    }

    /**
     * A live app published to the install's domain or hosting.
     *
     * @param  list<Group|null>  $groups
     */
    private function app(User $owner, string $name, string $host, string $visibility, int $daysAgo, array $groups = []): Project
    {
        $project = Project::factory()->for($owner)->create([
            'name' => $name,
            'prompt' => "Build {$name} for the team.",
            'read_at' => now(),
            'publish_status' => 'live',
            'publish_target' => $visibility === 'public' ? 'hosting' : 'domain',
            'publish_visibility' => $visibility,
            'published_url' => "https://{$host}",
            'published_at' => now()->subDays($daysAgo),
            'published_by' => $owner->id,
        ]);

        $project->groups()->attach(collect($groups)->filter()->pluck('id')->all());

        return $project;
    }
}
