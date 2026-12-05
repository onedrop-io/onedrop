<?php

namespace App\Http\Controllers\Api;

use App\Enums\GitSyncStatus;
use App\Enums\MessageRole;
use App\Enums\ProjectStatus;
use App\Enums\SandboxStatus;
use App\Http\Controllers\Controller;
use App\Jobs\CreateSandbox;
use App\Jobs\ImportRepository;
use App\Jobs\MoveSandbox;
use App\Jobs\RunAgentTask;
use App\Jobs\UpdateProjectIcon;
use App\Models\Organization;
use App\Models\Project;
use App\Sandbox\Agents\ModelCatalog;
use App\Sandbox\GitException;
use App\Sandbox\Providers\DeviceSandboxProvider;
use App\Sandbox\RepositoryImport;
use App\Sandbox\Worktrees;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Linking a repository on a computer to a project (WT-001, WT-006, WT-007), for the `onedrop` command and the desktop
 * app. The computer is the request's token.
 */
class WorktreeLinkController extends Controller
{
    public function __construct(protected Worktrees $worktrees) {}

    /**
     * Who's signed in, on which computer, and the organizations they can link projects in.
     */
    public function me(Request $request): JsonResponse
    {
        $user = $request->user();
        $token = $user->currentAccessToken();

        return response()->json([
            'user' => ['id' => $user->id, 'name' => $user->name, 'email' => $user->email],
            'computer' => ['id' => $token->getKey(), 'name' => $token->name],
            'organizations' => $user->organizations()->orderBy('name')->get(['organizations.id', 'organizations.name', 'organizations.slug'])
                ->map(fn (Organization $organization) => ['id' => $organization->id, 'name' => $organization->name, 'slug' => $organization->slug])
                ->values(),
        ]);
    }

    /**
     * The user's projects for the same repository as a remote, in any of their organizations.
     */
    public function lookup(Request $request): JsonResponse
    {
        $validated = $request->validate(['remote' => ['required', 'string', 'max:500']]);
        $wanted = Worktrees::normaliseRemote($validated['remote']);
        $user = $request->user();

        $projects = Project::query()
            ->whereIn('organization_id', $user->organizations()->pluck('organizations.id'))
            ->whereNotNull('git_remote_url')
            ->with('organization')
            ->get()
            ->filter(fn (Project $project) => Worktrees::normaliseRemote($project->git_remote_url) === $wanted && $user->can('view', $project))
            ->map(fn (Project $project) => $this->worktrees->projectJson($project))
            ->values();

        return response()->json(['projects' => $projects]);
    }

    /**
     * Make a project for a repository on this computer: from its remote as an import does (PRJ-009), or, without one,
     * an empty project whose Main is the main checkout. Kept on this computer only, OneDrop's agent doesn't set it up.
     */
    public function store(Request $request, RepositoryImport $import, ModelCatalog $catalog): JsonResponse
    {
        $user = $request->user();
        $validated = $request->validate([
            'organization_id' => ['required', 'integer'],
            'name' => ['required', 'string', 'max:255'],
            'remote' => ['nullable', 'string', 'max:500'],
            'runs_on' => ['required', Rule::in(['cloud', 'computer'])],
            'local_only' => ['boolean'],
            'main_checkout' => ['boolean'],
        ]);

        $organization = Organization::query()->whereKey($validated['organization_id'])->first();
        abort_unless($organization && $user->belongsToOrganization($organization->id), 403, __('You\'re not in that organization.'));

        $onComputer = $validated['runs_on'] === 'computer';
        $localOnly = (bool) ($validated['local_only'] ?? false);
        $remote = filled($validated['remote'] ?? null) ? self::cloneUrl((string) $validated['remote']) : null;

        if ($localOnly && ! $onComputer) {
            throw ValidationException::withMessages(['local_only' => __('Only a project that runs on this computer can be kept on it only.')]);
        }

        if ($onComputer && ! DeviceSandboxProvider::available()) {
            throw ValidationException::withMessages(['runs_on' => __('This OneDrop can\'t run projects on computers.')]);
        }

        $repository = null;

        if ($remote !== null) {
            try {
                $repository = $import->resolve($user, $remote);
            } catch (GitException $e) {
                throw ValidationException::withMessages(['remote' => $e->getMessage()]);
            }
        }

        $prompt = __('I linked this app from my computer. Get it running in the preview.');
        $device = $user->currentAccessToken()->getKey();

        $project = $user->projects()->create([
            'organization_id' => $organization->id,
            'name' => $validated['name'],
            'prompt' => $prompt,
            ...($catalog->newProjectAgent($user) ?? []),
            'device_id' => $onComputer ? $device : null,
            'linked_device_id' => $device,
            'local_only' => $localOnly,
            // Without a remote, Main is the main checkout's files.
            'main_checkout' => $repository === null || (bool) ($validated['main_checkout'] ?? false),
            ...($repository ? [
                'git_remote_url' => $repository['url'],
                'github_installation_id' => $repository['installation_id'],
                'git_sync_status' => GitSyncStatus::Pulling,
            ] : []),
        ]);

        $project->sandbox()->create(['provider' => $project->sandboxProvider(), 'status' => SandboxStatus::Creating]);

        // OneDrop's agent sets Main up once, from the remote's code; never for a project kept on its computer (WT-007),
        // and not before a project without a remote has any files (the main checkout sends them).
        $runAgent = $repository !== null && ! $localOnly;
        $message = $repository ? $project->messages()->create(['role' => MessageRole::User, 'content' => $prompt]) : null;

        if ($runAgent) {
            $project->update(['status' => ProjectStatus::Working]);
        }

        Bus::chain(array_values(array_filter([
            new CreateSandbox($project),
            $repository ? new ImportRepository($project, $message, $repository['branch']) : null,
            $runAgent ? new RunAgentTask($project, $message) : null,
            $runAgent ? new UpdateProjectIcon($project) : null,
        ])))->dispatch();

        return response()->json($this->worktrees->projectJson($project->fresh()), 201);
    }

    /**
     * Move the project to this computer or the cloud (DESK-010), keep it on this computer only (WT-007), or have Main
     * follow the main checkout.
     */
    public function update(Request $request, Project $project): JsonResponse
    {
        Gate::authorize('update', $project);
        $user = $request->user();

        $validated = $request->validate([
            'runs_on' => ['sometimes', Rule::in(['cloud', 'computer'])],
            'local_only' => ['sometimes', 'boolean'],
            'main_checkout' => ['sometimes', 'boolean'],
        ]);

        if (isset($validated['runs_on']) || isset($validated['local_only'])) {
            abort_unless($project->user_id === $user->id, 403, __('Only the project\'s owner can move it or keep it on a computer.'));
        }

        $device = $user->currentAccessToken()->getKey();
        $to = match ($validated['runs_on'] ?? null) {
            'computer' => $device,
            'cloud' => null,
            default => $project->device_id,
        };

        if ($to !== null && $to !== $project->device_id && ! DeviceSandboxProvider::available()) {
            throw ValidationException::withMessages(['runs_on' => __('This OneDrop can\'t run projects on computers.')]);
        }

        $localOnly = (bool) ($validated['local_only'] ?? $project->local_only);

        if ($localOnly && $to === null) {
            throw ValidationException::withMessages(['local_only' => __('Only a project that runs on a computer can be kept on it only.')]);
        }

        $from = $project->device_id;

        $project->update([
            'device_id' => $to,
            'local_only' => $localOnly,
            'main_checkout' => (bool) ($validated['main_checkout'] ?? $project->main_checkout),
            // The computer whose main checkout Main follows changes only when one asks for it.
            ...(($validated['main_checkout'] ?? false) === true ? ['linked_device_id' => $device] : []),
        ]);

        if ($to !== $from) {
            MoveSandbox::dispatch($project, $from);
        }

        return response()->json($this->worktrees->projectJson($project->fresh()));
    }

    /**
     * Unlink the repository on this computer: its worktrees' tasks go when asked; otherwise they stay as they are.
     */
    public function destroy(Request $request, Project $project): Response
    {
        Gate::authorize('update', $project);
        $device = $request->user()->currentAccessToken()->getKey();

        if ($request->boolean('delete_tasks')) {
            $project->tasks()->where('worktree_device_id', $device)->get()->each(fn ($task) => $this->worktrees->remove($task));
        }

        if ($project->linked_device_id === $device) {
            $project->update(['linked_device_id' => null, 'main_checkout' => false]);
        }

        return response()->noContent();
    }

    /**
     * An address the import can clone: an SSH remote (`git@host:owner/name.git`) becomes its HTTPS form.
     */
    public static function cloneUrl(string $remote): string
    {
        $remote = trim($remote);

        if (! str_contains($remote, '://') && preg_match('#^(?:[^@/]+@)?([^:/]+):(.+)$#', $remote, $match)) {
            return 'https://'.$match[1].'/'.preg_replace('#\.git$#', '', trim($match[2], '/')).'.git';
        }

        if (str_starts_with($remote, 'ssh://')) {
            $parts = parse_url($remote);

            return 'https://'.($parts['host'] ?? '').'/'.preg_replace('#\.git$#', '', trim($parts['path'] ?? '', '/')).'.git';
        }

        return $remote;
    }
}
