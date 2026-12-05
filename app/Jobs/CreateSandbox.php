<?php

namespace App\Jobs;

use App\Enums\SandboxStatus;
use App\Models\Project;
use App\Models\Sandbox;
use App\Models\Task;
use App\Sandbox\Drive\DriveSync;
use App\Sandbox\ForksSandboxes;
use App\Sandbox\GitOrigin;
use App\Sandbox\OrganizationSecrets;
use App\Sandbox\SandboxCallback;
use App\Sandbox\SandboxException;
use App\Sandbox\SandboxProvider;
use App\Sandbox\SandboxSpec;
use App\Sandbox\WorkspaceSsh;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\DeleteWhenMissingModels;
use Illuminate\Support\Facades\URL;

#[DeleteWhenMissingModels]
class CreateSandbox implements ShouldQueue
{
    use Queueable;

    /**
     * Create a new job instance.
     */
    public function __construct(public Project $project, public ?Task $task = null, public ?string $forkOf = null) {}

    /**
     * Start the project's sandbox (or, with a task, the task's own copy's; TASK-003) with the owner's AI credential
     * injected: a new one, or with $forkOf a fork of that sandbox (TASK-008).
     */
    public function handle(SandboxProvider $provider, WorkspaceSsh $ssh): void
    {
        // The computer the project runs on (DESK-010), else the install's provider.
        $providerName = $this->project->sandboxProvider();
        $sandbox = ($this->task?->sandbox() ?? $this->project->sandbox())->firstOrCreate([], [
            'provider' => $providerName,
            'status' => SandboxStatus::Creating,
        ]);

        // One this record had before, or one an attempt cut off by a deploy made (ADMIN-010), would be lost once
        // replaced, and keep running on the provider.
        if ($sandbox->external_id !== null) {
            DestroySandbox::dispatch($sandbox->external_id, $sandbox->provider);
            $sandbox->update(['external_id' => null]);
        }

        $spec = $this->spec($sandbox);

        try {
            $id = match (true) {
                $this->forkOf === null => $provider->create($spec),
                $provider instanceof ForksSandboxes => $provider->fork($this->forkOf, $spec),
                default => throw new SandboxException("This install's sandboxes can't be forked."),
            };
            // Saved at once, so if this attempt is cut off the next one finds it and removes it.
            $sandbox->update(['provider' => $providerName, 'external_id' => $id]);

            // The organization's secrets (SECRET-003) are in place before it shows as running, so a Shell opened
            // straight away has them.
            try {
                app(OrganizationSecrets::class)->sync($sandbox);
            } catch (SandboxException $e) {
                // The agent's next run tries again.
                report($e);
            }

            // The project's remote as `origin` (GIT-021), for a sandbox that starts with its repository, or none for one
            // whose files came from a project that had one.
            app(GitOrigin::class)->syncQuietly($sandbox, evenWithoutRemote: true);

            $sandbox->update([
                // The provider it was made on, even when this reuses a record from another one.
                'provider' => $providerName,
                'external_id' => $id,
                'status' => SandboxStatus::Running,
                ...self::addresses($provider, $id),
                'error' => null,
            ]);
        } catch (SandboxException $e) {
            $sandbox->update([
                'status' => SandboxStatus::Failed,
                'error' => $e->getMessage(),
            ]);

            return;
        }

        try {
            $ssh->sync($sandbox);
        } catch (SandboxException) {
            // SSH is optional; the Developer → SSH page syncs the keys again when opened.
        }
    }

    /**
     * What the sandbox for this record is made with: the owner's AI credential and the addresses it reports to. A
     * move (SandboxMover) makes the record's next sandbox with it too.
     */
    public function spec(Sandbox $sandbox): SandboxSpec
    {
        $port = config('sandbox.port');
        $callback = app(SandboxCallback::class)->url($this->project->sandboxProvider());
        $connection = $this->project->user->agentConnections()->firstWhere('is_default', true);

        return new SandboxSpec(
            name: match (true) {
                $this->project->isComputer() => 'onedrop-computer-',
                $this->project->isShell() => 'onedrop-shell-',
                default => 'onedrop-project-',
            }."{$this->project->id}-".($this->task ? "task-{$this->task->id}-" : '').strtolower(str()->random(6)),
            env: [
                'APP_PROJECT_NAME' => $this->project->name,
                // Where the file watcher reports added, removed or renamed files (FILE-004).
                'APP_FILES_CHANGED_URL' => $callback.URL::signedRoute('sandbox-events.files', $sandbox, absolute: false),
                // Where `ask` in the shell gets the project's AI for each question (SBX-012).
                'ONEDROP_AI_URL' => $callback.URL::signedRoute('sandbox-ai.show', $sandbox, absolute: false),
                ...($connection?->sandboxEnvironment() ?? []),
                // Keeps the sandbox's copy of Drive in step (DRIVE-003, DRIVE-004).
                ...DriveSync::environment($sandbox, $this->project),
                // A computer runs a desktop (CMP-001).
                ...($this->project->isComputer() ? ['ONEDROP_DESKTOP' => '1'] : []),
                // A Shell's terminal starts in the home folder: it has no app (DRIVE-006).
                ...($this->project->isShell() ? ['ONEDROP_SHELL_HOME' => '1'] : []),
            ],
            port: $port,
            shellPort: config('sandbox.shell_port'),
            proxyPort: config('sandbox.proxy_port'),
            sshPort: config('sandbox.ssh_port'),
            // A task's copy keeps its App Storage buckets apart from Main's.
            storageKey: "project-{$this->project->id}".($this->task ? "-task-{$this->task->id}" : ''),
            deviceId: $this->project->device_id,
        );
    }

    /**
     * Where the browser reaches a sandbox's preview and shell, and SSH clients its SSH server.
     *
     * @return array{preview_url: ?string, shell_url: ?string, ssh_address: ?string}
     *
     * @throws SandboxException
     */
    public static function addresses(SandboxProvider $provider, string $id): array
    {
        return [
            // Through the host-rewriting proxy, so any framework accepts the request as localhost.
            'preview_url' => $provider->previewUrl($id, config('sandbox.proxy_port')) ?? $provider->previewUrl($id, config('sandbox.port')),
            'shell_url' => $provider->previewUrl($id, config('sandbox.shell_port')),
            'ssh_address' => self::address($provider->previewUrl($id, config('sandbox.ssh_port'))),
        ];
    }

    /**
     * "host:port" from a published port's URL.
     */
    protected static function address(?string $url): ?string
    {
        $host = $url ? parse_url($url, PHP_URL_HOST) : null;
        $port = $url ? parse_url($url, PHP_URL_PORT) : null;

        return $host && $port ? "{$host}:{$port}" : null;
    }
}
