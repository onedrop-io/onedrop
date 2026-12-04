<?php

namespace App\Sandbox\Publishing;

use App\Enums\PublishVisibility;
use App\Models\Project;
use App\Sandbox\ExecResult;
use App\Sandbox\SandboxException;
use App\Sandbox\SandboxProvider;
use App\Sandbox\SandboxTools;

/**
 * Publishes a project on the user's own computer through Tailscale (DESK-012). The platform can't start a Tailscale
 * container beside a sandbox in someone else's Docker, as TailscalePublisher does with its own, so Tailscale runs
 * inside the sandbox instead (docker/sandbox/tailnet), driven through the provider's exec like everything else there.
 * The node always joins the user's own tailnet through the sign-in link: the install's TAILSCALE_AUTHKEY, if any, is
 * for its own Docker sandboxes, and would put other people's apps on its tailnet.
 */
class SandboxTailscalePublisher extends TailscalePublisher
{
    /** The tool files publishing needs, brought up to date first: a sandbox made before them doesn't have them. */
    public const TOOLS = ['tailnet', 'onedrop-tool', 'lazy/tailscale', 'lazy/tailscaled'];

    protected const SCRIPT = SandboxTools::PATH.'/tailnet';

    /**
     * @param  int|null  $targetPort  the sandbox port to publish (the host-rewriting proxy in front of the app); the
     *                                install's proxy port when not given
     */
    public function __construct(protected SandboxProvider $provider, protected SandboxTools $tools, ?int $targetPort = null)
    {
        parent::__construct(['authkey' => null, 'image' => ''], $targetPort ?? (int) config('sandbox.proxy_port'));
    }

    public function unavailableReason(): ?string
    {
        return null;
    }

    public function start(Project $project): void
    {
        $id = $this->sandboxId($project);

        try {
            if ($this->tools->available()) {
                $this->tools->ensure($this->provider, $id, self::TOOLS);
            }

            $result = $this->provider->exec($id, [self::SCRIPT, 'up', $project->publishHostname()]);
        } catch (SandboxException $e) {
            throw new PublishException($e->getMessage());
        }

        if (! $result->successful()) {
            throw new PublishException($this->explain($this->output($result)));
        }
    }

    public function confirm(Project $project, PublishVisibility $visibility): ?string
    {
        try {
            $status = $this->provider->exec($this->sandboxId($project), [self::SCRIPT, 'status']);
        } catch (SandboxException) {
            return null;
        }

        if (! $status->successful()) {
            return null;
        }

        $dnsName = $this->readyName(json_decode($status->output, true) ?: [], $visibility);

        if ($dnsName === null) {
            return null;
        }

        try {
            $result = $this->provider->exec($this->sandboxId($project), [self::SCRIPT, 'serve', $visibility === PublishVisibility::Public ? 'public' : 'private', (string) $this->targetPort]);
        } catch (SandboxException $e) {
            throw new PublishException($e->getMessage());
        }

        if (! $result->successful()) {
            throw new PublishException($this->explain($this->output($result)));
        }

        return "https://{$dnsName}";
    }

    /**
     * Start Tailscale again in a sandbox that restarted (the computer restarted, or the desktop app quit and opened
     * again) while the project was published: its saved state brings the same address back, serving as before.
     */
    public function resume(Project $project): void
    {
        $id = $project->sandbox?->external_id;

        if ($id === null) {
            return;
        }

        try {
            $this->provider->exec($id, [self::SCRIPT, 'resume']);
        } catch (SandboxException) {
            // Offline again: the next wake tries again.
        }
    }

    /**
     * Stop serving and leave the tailnet; the node's identity stays in the sandbox for next time. A sandbox that's
     * gone, or a computer that's offline, has nothing serving to stop.
     */
    public function stop(Project $project): void
    {
        $id = $project->sandbox?->external_id;

        if ($id === null) {
            return;
        }

        try {
            $this->provider->exec($id, [self::SCRIPT, 'down']);
        } catch (SandboxException) {
            // Offline or gone: Tailscale stops with the sandbox.
        }
    }

    /**
     * @throws PublishException
     */
    protected function sandboxId(Project $project): string
    {
        return $project->sandbox->external_id ?? throw new PublishException("The project's sandbox isn't running.");
    }

    protected function output(ExecResult $result): string
    {
        return $result->errorOutput."\n".$result->output;
    }
}
