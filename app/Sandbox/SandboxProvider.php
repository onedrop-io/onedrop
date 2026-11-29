<?php

namespace App\Sandbox;

/**
 * A sandbox backend (local Docker, E2B, Daytona, ...). Every method is a short
 * API call; nothing here waits on a long-running process (README "the one rule").
 */
interface SandboxProvider
{
    /**
     * Create and start a sandbox, returning the provider's id for it.
     *
     * @throws SandboxException
     */
    public function create(SandboxSpec $spec): string;

    /**
     * Start (resume) a paused sandbox.
     *
     * @throws SandboxException
     */
    public function start(string $id): void;

    /**
     * Pause a sandbox, keeping its disk.
     *
     * @throws SandboxException
     */
    public function pause(string $id): void;

    /**
     * Let an idle sandbox stop using compute until its next request (memory kept where the provider can).
     * Unlike pause(), the app's processes aren't frozen: they carry on when it wakes.
     *
     * @throws SandboxException
     */
    public function suspend(string $id): void;

    /**
     * Wake a suspended (or stopped) sandbox now, carrying on where it was, and say whether it had to: its addresses
     * may have changed. Providers that wake sandboxes by themselves on the next request do nothing. For providers
     * whose idle pause is a deadline the platform sets (E2B), it's someone using it: put the pause off again, only
     * briefly when $briefly (a visit through the gateway with no workspace open, which can't say when it's over).
     *
     * @throws SandboxException
     */
    public function wake(string $id, bool $briefly = false): bool;

    /**
     * Which of these sandboxes are running now, asked without waking any: for providers that pause idle sandboxes by
     * themselves, where the app's own record (suspended_at) can't say. Null when the app's record is all there is.
     *
     * @param  list<string>  $ids
     * @return list<string>|null
     *
     * @throws SandboxException
     */
    public function running(array $ids): ?array;

    /**
     * An agent is at work in it: don't pause it for sitting idle until releaseAwake(), however quiet the run. For
     * providers whose idle pause is a deadline the platform sets (E2B); the others ignore it.
     *
     * @throws SandboxException
     */
    public function holdAwake(string $id): void;

    /**
     * Let it pause for sitting idle again: after the usual idle time, or within a minute when $soon (nobody's
     * watching it). Providers that pause idle sandboxes by themselves ignore it.
     *
     * @throws SandboxException
     */
    public function releaseAwake(string $id, bool $soon): void;

    /**
     * Run a short command. Use $detach for anything long-running (agents, servers). Commands run as the sandbox user
     * unless $root: only the platform's own tools, for files the app's processes own (e.g. a database in a nested
     * container), never anything the agent or user chose.
     *
     * @param  list<string>  $command
     * @param  array<string, string>  $env
     *
     * @throws SandboxException
     */
    public function exec(string $id, array $command, array $env = [], bool $detach = false, bool $root = false): ExecResult;

    /**
     * The URL where the app on the given port can be reached, if running.
     *
     * @throws SandboxException
     */
    public function previewUrl(string $id, int $port): ?string;

    /**
     * Whether the sandbox was made from an older image than new sandboxes get (e.g. before new guides or tools).
     *
     * @throws SandboxException
     */
    public function isOutdated(string $id): bool;

    /**
     * Whether the sandbox was made with settings new sandboxes no longer get (Docker inside, private previews, host
     * folders), which only a new sandbox changes. Part of isOutdated(), but true even when the image is current.
     *
     * @throws SandboxException
     */
    public function settingsChanged(string $id): bool;

    /**
     * Copy a directory's contents out of a sandbox into a local directory.
     *
     * @throws SandboxException
     */
    public function copyOut(string $id, string $path, string $directory): void;

    /**
     * Copy a local directory's contents into a sandbox, owned by the sandbox user.
     *
     * @throws SandboxException
     */
    public function copyIn(string $id, string $directory, string $path): void;

    /**
     * Copy a local directory's contents into a running sandbox as root, owned by root the way the image has them (the
     * platform's tools in /opt/onedrop, SBX-002). Returns false when the provider can't write there.
     *
     * @throws SandboxException
     */
    public function installFiles(string $id, string $directory, string $path): bool;

    /**
     * Check that new sandboxes can be made: the sandbox image is built where they'd run (SBX-005).
     *
     * @throws SandboxException saying what's missing
     */
    public function checkImage(): void;

    /**
     * Permanently delete a sandbox. Deleting one that doesn't exist is not an error.
     *
     * @throws SandboxException
     */
    public function destroy(string $id): void;
}
