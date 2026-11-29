<?php

namespace App\Concerns;

use Carbon\CarbonInterface;

/**
 * For a queued job due later than the queue can hold it back: Laravel Cloud's managed queue is SQS, which delays a job
 * at most 15 minutes (a merged pull request's copy, due a day later, was never removed). The job carries when it's due, and until then queues itself again,
 * at most 15 minutes ahead each time.
 */
trait WaitsPastQueueDelayLimit
{
    /** The longest the queue holds a job back, in seconds. */
    public const MAX_DELAY_SECONDS = 900;

    /**
     * When to run next for a job due at $due (a Unix timestamp): then, or 15 minutes from now if that's sooner.
     */
    protected static function nextStep(int $due): CarbonInterface
    {
        return now()->addSeconds(max(0, min($due - now()->getTimestamp(), self::MAX_DELAY_SECONDS)));
    }

    /**
     * Whether a job due at $due isn't due yet.
     */
    protected static function notDueYet(int $due): bool
    {
        return $due > now()->getTimestamp();
    }
}
