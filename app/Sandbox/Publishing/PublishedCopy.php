<?php

namespace App\Sandbox\Publishing;

use App\Models\Project;
use App\Sandbox\SandboxException;
use App\Sandbox\SandboxProvider;
use App\Sandbox\SandboxTools;

/**
 * What visitors to a published address get (PUB-005): the app's production copy, never the preview's dev server. The
 * sandbox's `published` tool builds or starts it and its proxy serves it; this asks the tool how the app is published,
 * has it ready before the first visitor, and stops it when the project is unpublished.
 */
class PublishedCopy
{
    public const SCRIPT = SandboxTools::PATH.'/published';

    /** The agent's request when an app with a server has no production start yet. */
    public const START_REQUEST = 'Get this app ready to publish. Published apps never run the dev server (it can be made to run commands, and published addresses are found by scanners), so it needs a production start: write `.onedrop/start` (and `.onedrop/build` if it has a build step) as "Starting it hosted" in /opt/onedrop/guides/hosting.md says, then run `/opt/onedrop/hosting check` and make it pass. Publishing carries on by itself once `.onedrop/start` is there.';

    public function __construct(protected SandboxProvider $provider, protected SandboxTools $tools) {}

    /**
     * How the app is published now, or null when the sandbox can't say (not running, or it didn't answer).
     *
     * @return array{kind: string, why?: string}|null
     */
    public function kind(Project $project): ?array
    {
        $id = $project->sandbox?->external_id;

        if ($id === null) {
            return null;
        }

        try {
            if ($this->tools->available()) {
                $this->tools->ensure($this->provider, $id, ['published', 'hosting']);
            }

            $result = $this->provider->exec($id, [self::SCRIPT, 'kind']);
        } catch (SandboxException) {
            return null;
        }

        $kind = json_decode(trim($result->output), true);

        return $result->successful() && is_array($kind) && is_string($kind['kind'] ?? null) ? $kind : null;
    }

    /**
     * Whether the app can't be published until it has a production start.
     */
    public function needsStart(Project $project): bool
    {
        return ($this->kind($project)['kind'] ?? null) === 'none';
    }

    /**
     * Build or start it now, in the background, so the first visitor needn't wait.
     */
    public function prepare(Project $project): void
    {
        $this->run($project, 'serve');
    }

    /**
     * Stop it: nobody visits an unpublished address.
     */
    public function stop(Project $project): void
    {
        $this->run($project, 'stop');
    }

    protected function run(Project $project, string $command): void
    {
        $id = $project->sandbox?->external_id;

        if ($id === null) {
            return;
        }

        try {
            $this->provider->exec($id, ['bash', '-c', 'nohup "$0" "$1" >/dev/null 2>&1 </dev/null &', self::SCRIPT, $command]);
        } catch (SandboxException) {
            // The proxy builds or starts it for the first visitor anyway.
        }
    }
}
