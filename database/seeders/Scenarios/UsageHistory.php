<?php

namespace Database\Seeders\Scenarios;

use App\Enums\AgentHarness;
use App\Enums\AgentProvider;
use App\Models\AgentUsage;
use App\Models\Project;
use App\Models\SandboxSession;
use App\Models\User;

/**
 * A month of the dev user's AI use and sandbox time on one project, across Claude Code and OpenCode, for the Usage page
 * (USAGE-001, USAGE-002).
 */
class UsageHistory extends Scenario
{
    public function name(): string
    {
        return 'usage';
    }

    public function description(): string
    {
        return 'A month of AI usage on Claude Code and OpenCode, and sandbox time, for the Usage page.';
    }

    public function projectName(): string
    {
        return 'Habit Tracker';
    }

    protected function build(User $dev): Project
    {
        $project = Project::factory()->for($dev)->create([
            'name' => $this->projectName(),
            'prompt' => 'A habit tracker with daily check-ins and streaks.',
            'read_at' => now(),
        ]);

        // A steady month with a few busy days; the same every time it's loaded.
        $busy = [2 => 3.0, 5 => 2.2, 9 => 4.1, 16 => 1.8, 23 => 2.6];

        foreach (range(0, 29) as $daysAgo) {
            $scale = $busy[$daysAgo] ?? 0.6 + ($daysAgo % 4) * 0.15;
            $day = now()->subDays($daysAgo)->setTime(14, 0);

            $this->usage($dev, $project, $day, [
                'harness' => AgentHarness::ClaudeCode,
                'provider' => AgentProvider::Claude,
                'model' => 'claude-opus-5-5',
                'input_tokens' => (int) (4_000 * $scale),
                'output_tokens' => (int) (18_000 * $scale),
                'cache_read_tokens' => (int) (220_000 * $scale),
                'cache_write_tokens' => (int) (24_000 * $scale),
                'cost' => round(1.4 * $scale, 4),
            ]);

            if ($daysAgo % 3 === 0) {
                $this->usage($dev, $project, $day->copy()->addHours(2), [
                    'harness' => AgentHarness::OpenCode,
                    'provider' => AgentProvider::Codex,
                    'model' => 'gpt-5.5',
                    'input_tokens' => 2_500,
                    'output_tokens' => 9_000,
                    'cache_read_tokens' => 60_000,
                    'cache_write_tokens' => 0,
                    'cost' => 0.35,
                ]);
            }

            SandboxSession::factory()->create([
                'user_id' => $dev->id,
                'project_id' => $project->id,
                'started_at' => $day->copy()->subHours(1),
                'ended_at' => $day->copy()->addMinutes((int) (60 * $scale)),
            ]);
        }

        return $project;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function usage(User $dev, Project $project, \DateTimeInterface $at, array $attributes): void
    {
        AgentUsage::factory()->for($dev)->create([
            'project_id' => $project->id,
            'session_id' => "usage-scenario-{$project->id}-{$attributes['harness']->value}-{$at->format('Ymd')}",
            ...$attributes,
        ])->forceFill(['created_at' => $at])->saveQuietly();
    }
}
