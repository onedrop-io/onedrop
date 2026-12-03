<?php

namespace App\Sandbox;

use App\Models\Project;
use App\Models\Sandbox;
use App\Models\SandboxSession;
use Illuminate\Support\Facades\Cache;

/**
 * Estimates how long sandboxes run (USAGE-002). Runtime, E2B and Blaxel pause and wake sandboxes by themselves, so the
 * app can't know when one actually runs; each activity it sees keeps the sandbox's current stretch going until the
 * provider's idle wait has passed.
 */
class SandboxTime
{
    /** Sandboxes on a person's own computer (DESK-010) cost the platform nothing. */
    public const UNCOUNTED_PROVIDERS = ['device'];

    /**
     * Note that the sandbox was in use just now: extend its current stretch, or start one if the last has ended.
     */
    public function record(Sandbox $sandbox): void
    {
        if (in_array($sandbox->provider, self::UNCOUNTED_PROVIDERS, true) || $sandbox->external_id === null) {
            return;
        }

        // Two requests at the same moment would start two stretches; the one that loses has nothing to add.
        Cache::lock("sandbox-time:{$sandbox->id}", 5)->get(function () use ($sandbox) {
            $now = now();
            $endsAt = $now->copy()->addSeconds($this->idleSeconds($sandbox->provider));

            $current = SandboxSession::query()
                ->where('sandbox_id', $sandbox->id)
                ->where('ended_at', '>=', $now)
                ->latest('ended_at')
                ->first();

            if ($current !== null) {
                if ($endsAt->gt($current->ended_at)) {
                    $current->update(['ended_at' => $endsAt]);
                }

                return;
            }

            /** @var Project|null $project */
            $project = Project::query()->whereKey($sandbox->project_id)->first(['id', 'user_id', 'organization_id']);

            SandboxSession::query()->create([
                'user_id' => $project?->user_id,
                'organization_id' => $project?->organization_id,
                'project_id' => $sandbox->project_id,
                'task_id' => $sandbox->task_id,
                'sandbox_id' => $sandbox->id,
                'provider' => $sandbox->provider,
                'started_at' => $now,
                'ended_at' => $endsAt,
            ]);
        });
    }

    /**
     * How long a sandbox nobody uses stays running after its last use (SBX-007).
     */
    public function idleSeconds(string $provider): int
    {
        return match ($provider) {
            // The app puts these to sleep itself, Sandbox::USE_SECONDS after a person's last use.
            'docker', 'e2b' => Sandbox::USE_SECONDS,
            // Standby a few seconds after the last connection.
            'blaxel' => 15,
            // Runtime pauses after 60 seconds with nothing happening.
            default => 60,
        };
    }
}
