<?php

namespace App\Sandbox;

/**
 * A provider that copies a whole sandbox in one step (TASK-008), which a task's copy of the app is made with instead of
 * packing Main's files, sending them through storage and loading its Docker images one at a time (TASK-003).
 */
interface ForksSandboxes
{
    /**
     * Run as root in a new fork, after its own settings are written and before its app restarts: whatever of the
     * source sandbox's still runs in it and reports back to the platform for the source (agent runs, Drive, the file
     * watcher, the desktop app's tunnel) or was the source's own work (Shell sessions) stops, killed so nothing it does
     * on its way out reaches the source's chat. start.sh's loops start the services again with the fork's settings;
     * the app's own Docker containers keep running.
     */
    public const AFTER_FORK = <<<'SH'
        for pid in $(pgrep -f '/opt/onedrop/forwarder[.]mjs'); do kill -KILL -- "-$pid" "$pid" 2>/dev/null; done
        pkill -KILL -f '/opt/onedrop/(file-watcher|drive|tunnel)[.]mjs'
        pkill -KILL -f '^tmux -L onedrop'
        rm -f /tmp/onedrop-agent.pid /tmp/onedrop-agent-*.pid
        true
        SH;

    /**
     * Whether $id can be forked now. A provider may fork only some of its sandboxes, or only with some settings.
     *
     * @throws SandboxException
     */
    public function canFork(string $id): bool;

    /**
     * A new running sandbox that starts as a copy of $id at this instant (its files, its own Docker's data and, where
     * the provider can, its memory), made with $spec's name, settings and ports, with its app restarted on them. $id
     * keeps running.
     *
     * @throws SandboxException
     */
    public function fork(string $id, SandboxSpec $spec): string;
}
