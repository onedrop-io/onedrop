<?php

namespace App\Sandbox;

use App\Enums\SandboxStatus;
use App\Models\Sandbox;
use Illuminate\Database\Eloquent\Builder;

/**
 * The sandboxes a change meant for every running sandbox (organization secrets, the project's remote, a dev tunnel's
 * address) is sent to now, without waking any (SBX-014): the awake ones, by Sandbox::isAwake(). Sending it to one
 * neither wakes it nor keeps it up. The rest are marked to catch up when they next wake (AwakeReconciler), and every
 * agent run gets them first anyway.
 */
class AwakeSandboxes
{
    /**
     * Call $callback with each awake sandbox $query finds.
     *
     * @param  Builder<Sandbox>  $query
     * @param  callable(Sandbox): void  $callback
     */
    public function each(Builder $query, callable $callback): void
    {
        $sandboxes = $query
            ->where('status', SandboxStatus::Running)
            ->whereNotNull('external_id')
            ->get();

        [$awake, $asleep] = $sandboxes->partition(fn (Sandbox $sandbox): bool => $sandbox->isAwake());

        if ($asleep->isNotEmpty()) {
            Sandbox::query()->whereKey($asleep->modelKeys())->update(['catch_up_at' => now()]);
        }

        $awake->each(fn (Sandbox $sandbox) => $callback($sandbox));
    }
}
