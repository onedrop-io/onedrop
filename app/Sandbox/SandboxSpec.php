<?php

namespace App\Sandbox;

/**
 * What to start: one app, one sandbox.
 */
final readonly class SandboxSpec
{
    /**
     * @param  string  $name  unique, provider-safe name
     * @param  array<string, string>  $env  secrets and settings injected at start (never baked into the image)
     * @param  int  $port  the port the app's dev server listens on
     * @param  int|null  $shellPort  the port the web terminal listens on, if any
     * @param  int|null  $proxyPort  the port of the host-rewriting proxy in front of the app, if any
     * @param  int|null  $sshPort  the port the SSH server listens on, if any
     * @param  string|null  $storageKey  stable per-project key for files kept outside the sandbox (App Storage), if any
     * @param  string|null  $claudeLoginKey  stable per-user key for Claude Code's sign-in, shared by that user's sandboxes, if any
     * @param  int|null  $deviceId  the computer (desktop app sign-in) to run it on, for the device provider (DESK-010)
     * @param  array<string, string>  $labels  who and what it's for (owner's email, project, task), shown in the provider's own dashboard where it can tag sandboxes (SBX-017)
     */
    public function __construct(
        public string $name,
        public array $env = [],
        public int $port = 8000,
        public ?int $shellPort = null,
        public ?int $proxyPort = null,
        public ?int $sshPort = null,
        public ?string $storageKey = null,
        public ?string $claudeLoginKey = null,
        public ?int $deviceId = null,
        public array $labels = [],
    ) {}
}
