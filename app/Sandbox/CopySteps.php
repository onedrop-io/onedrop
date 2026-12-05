<?php

namespace App\Sandbox;

use App\Models\Task;
use Illuminate\Support\Facades\Cache;

/**
 * The step a task's copy of the app is on while it's made (WT-011), for its address's "Starting…" page. Kept in the
 * cache, since it only matters while the copy is made.
 */
class CopySteps
{
    /** The provider copies Main's whole sandbox in one step (TASK-008), in place of FILES, SANDBOX and SERVICES. */
    public const FORK = 'fork';

    /** Main's files are packed and sent to storage. */
    public const FILES = 'files';

    /** The copy's sandbox starts and unpacks them. */
    public const SANDBOX = 'sandbox';

    /** The Docker images Main built are loaded into it, one at a time. */
    public const SERVICES = 'services';

    /** Its code is checked out and its app started. */
    public const APP = 'app';

    /** Longest a step is kept, past the longest a copy may take (ForkTaskSandbox's timeout). */
    protected const TTL_SECONDS = 3600;

    /**
     * The copy of $task is on $step now; $done and $of count its parts (the services loaded so far).
     */
    public static function record(Task $task, string $step, ?int $done = null, ?int $of = null): void
    {
        $previous = self::current($task);
        $started = $previous['started_at'] ?? now()->getTimestamp();
        // Forked, unless the fork failed and it went on the long way (FILES).
        $forked = $step === self::FORK || ($step === self::APP && ($previous['forked'] ?? false));

        Cache::put(self::key($task), ['step' => $step, 'done' => $done, 'of' => $of, 'started_at' => $started, 'forked' => $forked], self::TTL_SECONDS);
    }

    /**
     * The copy is made, or couldn't be.
     */
    public static function forget(Task $task): void
    {
        Cache::forget(self::key($task));
    }

    /**
     * @return array{step: string, done: ?int, of: ?int, started_at: int, forked: bool}|null
     */
    public static function current(Task $task): ?array
    {
        $step = Cache::get(self::key($task));

        return is_array($step) && is_string($step['step'] ?? null) && is_int($step['started_at'] ?? null)
            ? [
                'step' => $step['step'],
                'done' => is_int($step['done'] ?? null) ? $step['done'] : null,
                'of' => is_int($step['of'] ?? null) ? $step['of'] : null,
                'started_at' => $step['started_at'],
                'forked' => ($step['forked'] ?? false) === true,
            ]
            : null;
    }

    protected static function key(Task $task): string
    {
        return "task-copy-step:{$task->id}";
    }
}
