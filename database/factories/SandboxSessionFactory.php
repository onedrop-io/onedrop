<?php

namespace Database\Factories;

use App\Models\Project;
use App\Models\SandboxSession;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SandboxSession>
 */
class SandboxSessionFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'project_id' => fn (array $attributes) => Project::factory()->create(['user_id' => $attributes['user_id']])->id,
            'organization_id' => fn (array $attributes) => Project::query()->whereKey($attributes['project_id'])->value('organization_id'),
            'provider' => 'docker',
            'started_at' => now()->subHours(2),
            'ended_at' => now()->subHour(),
        ];
    }
}
