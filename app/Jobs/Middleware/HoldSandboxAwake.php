<?php

namespace App\Jobs\Middleware;

use App\Models\Sandbox;
use Closure;

/**
 * A platform job working in a sandbox holds it awake from when it starts until it ends, failure included (SBX-014):
 * woken if it slept, and let sleep afterwards unless something else keeps it up. One queued at the end of an agent run
 * reserves its hold when it's queued (reserve()), so the sandbox doesn't sleep in between only to wake for it.
 */
class HoldSandboxAwake
{
    /**
     * @param  Closure(): ?Sandbox  $sandbox  the sandbox the job works in, found when it runs
     * @param  bool  $fromStart  false for a job that holds it itself only when a step needs it (hold()): this only
     *                           lets it go at the end
     */
    public function __construct(protected Closure $sandbox, protected bool $fromStart = true) {}

    /**
     * Hold $sandbox awake from now for a $job (a class name) about to be queued; the job's run releases it.
     */
    public static function reserve(?Sandbox $sandbox, string $job): void
    {
        $sandbox?->hold(self::reason($job), self::seconds(get_class_vars($job)['timeout'] ?? null));
    }

    /**
     * Hold $sandbox awake for a $job running now that needs it only for some of its steps; the job's end releases it.
     */
    public static function hold(Sandbox $sandbox, string $job): void
    {
        $sandbox->hold(self::reason($job), self::seconds(get_class_vars($job)['timeout'] ?? null));
    }

    /**
     * How long a job's hold lasts if it never ends (a worker killed mid-job): as long as the job may run.
     */
    protected static function seconds(mixed $timeout): int
    {
        return max(Sandbox::JOB_SECONDS, (int) $timeout + 60);
    }

    public static function reason(string $job): string
    {
        return 'job:'.class_basename($job);
    }

    public function handle(object $job, Closure $next): mixed
    {
        $sandbox = ($this->sandbox)();

        if ($sandbox === null) {
            return $next($job);
        }

        $reason = self::reason($job::class);

        if ($this->fromStart) {
            $sandbox->hold($reason, self::seconds($job->timeout ?? null));
        }

        try {
            return $next($job);
        } finally {
            rescue(fn () => $sandbox->release($reason));
        }
    }
}
