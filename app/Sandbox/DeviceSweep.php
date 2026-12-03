<?php

namespace App\Sandbox;

use App\Actions\Auth\DesktopSignIn;
use App\Enums\OldSandboxStatus;
use App\Enums\SandboxStatus;
use App\Models\Sandbox;
use App\Models\SandboxMove;
use App\Sandbox\Providers\DeviceSandboxProvider;
use App\Sandbox\Providers\RoutingSandboxProvider;
use Illuminate\Support\Collection;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * The hourly look at every computer running sandboxes (DESK-010). Removes the containers nothing names any more: a
 * project or task deleted, or a move finished, while the desktop app was closed, so the removal never reached it.
 * And hands each sandbox there its deadline again, so one the app forgot (it crashed and started again) still sleeps.
 */
class DeviceSweep
{
    /** A container younger than this is left alone: a create may still be saving its name. Moves fail after an hour. */
    public const GRACE_MINUTES = 60;

    /** A computer whose sign-in went unused this long is skipped: its app connects (and uses it) whenever it runs. */
    public const IDLE_DAYS = 30;

    public function __construct(protected SandboxProvider $sandboxes, protected AwakeReconciler $reconciler) {}

    /**
     * @return array{computers: int, removed: list<string>}
     */
    public function sweep(): array
    {
        $provider = $this->provider();

        if ($provider === null || ! DeviceSandboxProvider::available()) {
            return ['computers' => 0, 'removed' => []];
        }

        $computers = 0;
        $removed = [];

        foreach ($this->devices() as $device) {
            try {
                $containers = $provider->containers($device);
            } catch (SandboxException) {
                // Not connected, or an app too old to list them: next hour.
                continue;
            }

            $computers++;
            $named = $this->named($device);

            foreach ($containers as $container) {
                $id = "{$device}:{$container['name']}";

                if ($named->contains($id) || $container['created_at'] === null || $container['created_at']->gt(now()->subMinutes(self::GRACE_MINUTES))) {
                    continue;
                }

                try {
                    $provider->destroy($id);
                    $removed[] = $id;
                } catch (SandboxException $e) {
                    report($e);
                }
            }

            $listed = collect($containers)->map(fn (array $container) => "{$device}:{$container['name']}");

            Sandbox::query()
                ->where('provider', 'device')
                ->where('status', SandboxStatus::Running)
                ->whereIn('external_id', $listed->all())
                // A block, not an arrow: apply() returns false when nothing woke, and false stops each().
                ->each(function (Sandbox $sandbox): void {
                    $this->reconciler->apply($sandbox);
                });
        }

        return ['computers' => $computers, 'removed' => $removed];
    }

    /**
     * Desktop app sign-ins in use, each a computer.
     *
     * @return Collection<int, int>
     */
    protected function devices(): Collection
    {
        return PersonalAccessToken::query()
            ->where('abilities', 'like', '%"'.DesktopSignIn::ABILITY.'"%')
            ->where(fn ($query) => $query->whereNull('last_used_at')->orWhere('last_used_at', '>', now()->subDays(self::IDLE_DAYS)))
            ->get()
            ->filter(fn (PersonalAccessToken $token) => $token->can(DesktopSignIn::ABILITY))
            ->map(fn (PersonalAccessToken $token) => (int) $token->getKey())
            ->values();
    }

    /**
     * Every container on the computer something still names: a sandbox, the new sandbox of a move under way, or an
     * old one a move is waiting on for its newer files (SBX-013).
     *
     * @return Collection<int, string>
     */
    protected function named(int $device): Collection
    {
        $prefix = "{$device}:%";

        return Sandbox::query()->where('provider', 'device')->where('external_id', 'like', $prefix)->pluck('external_id')
            ->merge(SandboxMove::query()->where('to_provider', 'device')->whereNull('finished_at')->where('to_external_id', 'like', $prefix)->pluck('to_external_id'))
            ->merge(SandboxMove::query()->where('from_provider', 'device')->where('old_status', OldSandboxStatus::Waiting)->where('from_external_id', 'like', $prefix)->pluck('from_external_id'))
            ->filter()
            ->values();
    }

    protected function provider(): ?DeviceSandboxProvider
    {
        $provider = $this->sandboxes instanceof RoutingSandboxProvider ? $this->sandboxes->provider('device') : $this->sandboxes;

        return $provider instanceof DeviceSandboxProvider ? $provider : null;
    }
}
