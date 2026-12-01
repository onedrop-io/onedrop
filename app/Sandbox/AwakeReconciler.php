<?php

namespace App\Sandbox;

use App\Enums\SandboxStatus;
use App\Jobs\CreateSandbox;
use App\Models\Sandbox;
use App\Models\SandboxHold;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

/**
 * The one place that tells a provider whether a sandbox stays awake (SBX-007, SBX-014): it hands it
 * Sandbox::awakeUntil() whenever what that reads changes (a person's use, an agent run or platform job starting or
 * ending). Nothing else sets E2B's deadline, pauses a sandbox for sitting idle or freezes a Docker one.
 */
class AwakeReconciler
{
    /** Longest the app waits for another process to finish applying the same sandbox's deadline. */
    public const LOCK_SECONDS = 15;

    public function __construct(protected SandboxProvider $provider) {}

    /**
     * Apply the sandbox's deadline to its provider, and to the new sandbox a move is making for it. Returns whether
     * it had to be woken. One at a time per sandbox, each with what's true when it runs, so the last change wins.
     */
    public function apply(Sandbox $sandbox): bool
    {
        if ($sandbox->external_id === null || $sandbox->status === SandboxStatus::Failed) {
            return false;
        }

        try {
            return (bool) Cache::lock("sandbox-awake:{$sandbox->id}", self::LOCK_SECONDS)
                ->block(self::LOCK_SECONDS, fn () => $this->applyNow($sandbox));
        } catch (LockTimeoutException) {
            // Another process is applying it right now, with what was true then; this change's next one catches up.
        } catch (SandboxGone) {
            // Removed outside the app: it can never wake, so it's replaced (SBX-016).
            app(SandboxMover::class)->replaceLost($sandbox);
        } catch (SandboxException $e) {
            // Its next use or hold tries again; meanwhile the provider's own deadline stands.
            report($e);
        }

        return false;
    }

    /**
     * @throws SandboxException
     */
    protected function applyNow(Sandbox $sandbox): bool
    {
        $sandbox->refresh();
        SandboxHold::query()->where('sandbox_id', $sandbox->id)->where('expires_at', '<=', now())->delete();

        if ($sandbox->external_id === null || $sandbox->status === SandboxStatus::Failed) {
            return false;
        }

        $until = $sandbox->awakeUntil();
        $moving = SandboxMover::moving($sandbox)?->to_external_id;

        if ($moving !== null && $moving !== $sandbox->external_id) {
            $this->provider->keepAwakeUntil($moving, $until);
        }

        if ($until === null) {
            $this->provider->keepAwakeUntil($sandbox->external_id, null);

            if ($sandbox->suspended_at === null) {
                $sandbox->forceFill(['suspended_at' => now(), 'stopped_at' => null])->saveQuietly();
            }

            return false;
        }

        // Marked awake before it's woken: a request cut off while Docker starts it (PHP's time limit, on a busy host)
        // would otherwise leave it running but marked asleep, where the idle sweep never looks again.
        $asleep = $sandbox->only('suspended_at', 'stopped_at');
        $sandbox->forceFill(['suspended_at' => null, 'stopped_at' => null])->saveQuietly();

        try {
            $started = $this->provider->keepAwakeUntil($sandbox->external_id, $until);
        } catch (SandboxException $e) {
            $sandbox->forceFill($asleep)->saveQuietly();

            throw $e;
        }

        if ($started) {
            // A container that had to start again may be on other ports than the saved addresses.
            $sandbox->forceFill(CreateSandbox::addresses($this->provider, $sandbox->external_id))->saveQuietly();
        }

        // Woken by the provider, or asleep by the app's own record (frozen by it, or past an E2B deadline it set).
        $woke = $started || $asleep['suspended_at'] !== null;

        if ($woke || $sandbox->catch_up_at !== null) {
            $sandbox->catchUp();
        }

        return $woke;
    }

    /**
     * For providers that don't pause sandboxes by themselves (Docker; SANDBOX_PROVIDER's scheduler runs it every
     * 15 seconds): put to sleep the ones whose deadline passed, and stop the ones asleep for $stopAfterMinutes,
     * freeing their memory. Returns how many it put to sleep and stopped.
     *
     * @return array{asleep: int, stopped: int}
     */
    public function sweep(string $provider, int $stopAfterMinutes): array
    {
        $asleep = 0;
        $stopped = 0;

        Sandbox::query()
            ->with('project')
            ->where('provider', $provider)
            ->where('status', SandboxStatus::Running)
            ->whereNotNull('external_id')
            ->whereNull('suspended_at')
            ->each(function (Sandbox $sandbox) use (&$asleep) {
                if ($sandbox->awakeUntil() === null) {
                    $this->apply($sandbox);
                    $asleep += $sandbox->fresh()?->suspended_at !== null ? 1 : 0;
                }
            });

        if ($stopAfterMinutes <= 0) {
            return ['asleep' => $asleep, 'stopped' => $stopped];
        }

        Sandbox::query()
            ->with('project')
            ->where('provider', $provider)
            ->where('status', SandboxStatus::Running)
            ->whereNotNull('external_id')
            ->where('suspended_at', '<', now()->subMinutes($stopAfterMinutes))
            ->whereNull('stopped_at')
            ->each(function (Sandbox $sandbox) use (&$stopped) {
                if ($sandbox->awakeUntil() !== null) {
                    return;
                }

                try {
                    // Its processes start afresh on the next wake, with its files.
                    $this->provider->pause((string) $sandbox->external_id);
                    $sandbox->forceFill(['stopped_at' => now()])->saveQuietly();
                    $stopped++;
                } catch (SandboxException $e) {
                    report($e);
                }
            });

        return ['asleep' => $asleep, 'stopped' => $stopped];
    }
}
