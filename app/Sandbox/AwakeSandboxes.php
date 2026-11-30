<?php

namespace App\Sandbox;

use App\Enums\SandboxStatus;
use App\Models\Sandbox;
use Illuminate\Database\Eloquent\Builder;

/**
 * The sandboxes a change meant for every running sandbox (organization secrets, the project's remote, a dev tunnel's
 * address) is sent to now, without waking any (SBX-014). The app's record (suspended_at) only knows the sandboxes it
 * suspended itself; E2B and Runtime pause idle ones by themselves and resume them on the next command, so they're
 * asked which are running. The rest are marked to catch up on their next use (Sandbox::wake()) or agent run.
 */
class AwakeSandboxes
{
    public function __construct(protected SandboxProvider $provider) {}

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
            ->whereNull('suspended_at')
            ->get();

        if ($sandboxes->isEmpty()) {
            return;
        }

        try {
            $running = $this->provider->running(array_values($sandboxes->map(fn (Sandbox $sandbox): string => $sandbox->external_id)->all()));
        } catch (SandboxException $e) {
            // Unsure which are awake: none are woken, and all of them catch up instead.
            report($e);
            $running = [];
        }

        $isAwake = fn (Sandbox $sandbox): bool => $running === null || in_array($sandbox->external_id, $running, true);
        $asleep = $sandboxes->reject($isAwake);

        if ($asleep->isNotEmpty()) {
            Sandbox::query()->whereKey($asleep->modelKeys())->update(['catch_up_at' => now()]);
        }

        $sandboxes->filter($isAwake)->each(fn (Sandbox $sandbox) => $callback($sandbox));
    }
}
