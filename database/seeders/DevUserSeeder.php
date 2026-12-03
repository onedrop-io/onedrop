<?php

namespace Database\Seeders;

use App\Enums\AgentProvider;
use App\Enums\BuildMode;
use App\Enums\CredentialType;
use App\Enums\GroupRole;
use App\Enums\OrganizationRole;
use App\Models\AgentConnection;
use App\Models\Group;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Seeder;

/**
 * The known dev logins, their organization and the "Engineering" group. Safe to run again: it only adds what's missing,
 * so scenarios (FIXTURE-001) can build on the dev user in a database that already has data.
 */
class DevUserSeeder extends Seeder
{
    /**
     * Create the dev users if they're missing and return the dev user.
     */
    public function run(): User
    {
        // Without model events, as a new user would otherwise join the organization as a member before being made its owner.
        return Model::withoutEvents(fn () => $this->createDevUsers());
    }

    private function createDevUsers(): User
    {
        // Advanced, since the dev user drives the files, shell and git (PRJ-013).
        $dev = User::query()->where('email', 'dev@example.com')->first() ?? User::factory()->admin()->create([
            'name' => 'Dev User',
            'email' => 'dev@example.com',
            'build_mode' => BuildMode::Advanced,
        ]);

        $member = User::query()->where('email', 'sam@example.com')->first() ?? User::factory()->create([
            'name' => 'Sam Member',
            'email' => 'sam@example.com',
        ]);

        // Everyone on a self-hosted install is in its one organization (ORG-001); the dev user owns it.
        $organization = Organization::install();
        $organization->addMember($dev, OrganizationRole::Owner);
        $organization->addMember($member);

        if (! Group::query()->where('name', 'Engineering')->exists()) {
            Group::factory()
                ->ownedBy($dev)
                ->hasAttached($member, ['role' => GroupRole::Member->value], 'members')
                ->create(['name' => 'Engineering', 'description' => 'Platform builders.']);
        }

        // A subscription token isn't stored (AI-005): the dev user signs in to Claude in the sandbox instead.
        if (($credential = config('sandbox.dev_claude_credential')) && ! $dev->agentConnections()->exists()) {
            $subscription = AgentProvider::Claude->isSubscriptionToken($credential);

            $dev->agentConnections()->create([
                'provider' => AgentProvider::Claude,
                'credential_type' => $subscription ? CredentialType::ClaudeLogin : CredentialType::ApiKey,
                'credential' => $subscription ? '' : $credential,
                'hint' => $subscription ? '' : AgentConnection::hintFor($credential),
                'is_default' => true,
            ]);
        }

        return $dev;
    }
}
