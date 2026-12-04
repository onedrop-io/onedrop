<?php

namespace Database\Factories;

use App\Enums\McpServerStatus;
use App\Models\McpServer;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<McpServer>
 */
class McpServerFactory extends Factory
{
    /**
     * A server that takes no sign-in.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'organization_id' => Organization::factory(),
            'user_id' => User::factory(),
            'name' => 'Docs',
            'slug' => 'docs',
            'url' => 'https://1.1.1.1/mcp',
            'enabled' => true,
            'status' => McpServerStatus::Connected,
        ];
    }

    /**
     * Signed in with OAuth, with a token that's good for another hour.
     */
    public function oauth(): static
    {
        return $this->state(fn () => [
            'name' => 'Sentry',
            'slug' => 'sentry',
            // Addresses, not names, so tests never look anything up (CallsUserServer checks every address).
            'url' => 'https://8.8.8.8/mcp',
            'oauth' => [
                'client_id' => 'client-1',
                'authorization_endpoint' => 'https://8.8.4.4/authorize',
                'token_endpoint' => 'https://8.8.4.4/token',
                'resource' => 'https://8.8.8.8/mcp',
                'scope' => null,
            ],
            'access_token' => 'access-1',
            'refresh_token' => 'refresh-1',
            'token_expires_at' => now()->addHour(),
        ]);
    }

    /**
     * Waiting for the person to sign in.
     */
    public function needsSignIn(): static
    {
        return $this->oauth()->state(fn () => [
            'access_token' => null,
            'refresh_token' => null,
            'token_expires_at' => null,
            'status' => McpServerStatus::NeedsSignIn,
        ]);
    }
}
