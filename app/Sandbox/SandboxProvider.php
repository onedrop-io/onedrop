<?php

namespace App\Sandbox;

use Carbon\CarbonInterface;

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
     * Have the sandbox awake until $until, or let it sleep now when null (SBX-007, SBX-014). Only AwakeReconciler
     * calls it, with Sandbox::awakeUntil(). Providers whose sleep is a deadline the platform sets (E2B) set it,
     * shortening it too; those that freeze sandboxes on the platform's say (Docker) freeze or wake it; those that pause
     * idle sandboxes by themselves (Runtime, Blaxel) wake on the next request and only pause now where they can.
     * Returns whether it had to be woken: its addresses may have changed, and a preview showing it is stale.
     *
     * @throws SandboxException
     */
    public function keepAwakeUntil(string $id, ?CarbonInterface $until): bool;

    /**
     * Run a short command. Use $detach for anything long-running (agents, servers). Commands run as the sandbox user
     * unless $root: only the platform's own tools, for files the app's processes own (e.g. a database in a nested
     * container), never anything the agent or user chose. Running a command never keeps the sandbox awake: work that
     * needs it awake holds it (Sandbox::holding()), and a read checks Sandbox::isAwake() first, since E2B and Runtime
     * wake a sleeping sandbox for any command.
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
