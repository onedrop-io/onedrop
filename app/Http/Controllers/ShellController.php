<?php

namespace App\Http\Controllers;

use App\Concerns\RendersWorkspace;
use App\Enums\ProjectKind;
use App\Enums\SandboxStatus;
use App\Http\Middleware\ResolveOrganization;
use App\Http\Middleware\UseDesktopToken;
use App\Jobs\CreateSandbox;
use App\Jobs\DestroySandbox;
use App\Models\Organization;
use App\Models\Project;
use App\Models\User;
use App\Sandbox\Agents\ModelCatalog;
use App\Sandbox\Gateway;
use App\Sandbox\ProjectSnapshots;
use App\Sandbox\SandboxProvider;
use App\Sandbox\SandboxUpdater;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Each person's own Shell (DRIVE-006): a project of kind `shell` whose sandbox is just a terminal in their home folder,
 * which follows them into every project, task and their computer (DRIVE-005).
 */
class ShellController extends Controller
{
    use RendersWorkspace;

    /**
     * Open the user's Shell in the organization, making it the first time.
     */
    public function show(Request $request, Gateway $gateway, ModelCatalog $catalog): Response
    {
        $organization = ResolveOrganization::current($request);
        $user = $request->user();
        // Two tabs opening it for the first time make one Shell, not two.
        $shell = $user->shellIn($organization)
            ?? Cache::lock("shell:{$user->id}:{$organization->id}", 10)->block(5, fn () => $user->shellIn($organization) ?? $this->create($user, $organization, $catalog));

        $this->renewSandboxAddresses($shell, app(SandboxProvider::class));
        $sandbox = $shell->sandbox;

        // Only opening the page counts as using it (SBX-007), not its own reloads or a tab nobody's looking at.
        if (! $request->hasHeader('X-Inertia-Partial-Data') && ! $request->hasHeader('X-Onedrop-Unseen')) {
            $sandbox?->used();
        }

        return Inertia::render('shell/show', [
            'project' => ['id' => $shell->id],
            'sandbox' => fn () => $sandbox ? [
                ...$sandbox->only('status', 'error'),
                'updating' => SandboxUpdater::isUpdating($shell),
                'kept_awake_until' => $sandbox->keptAwakeUntil()?->toIso8601String(),
                // On servers the browser goes through the gateway, which signs it in to the shell's own address.
                'shell_url' => $sandbox->shell_url ? match (true) {
                    ! $gateway->enabled() => $sandbox->shell_url,
                    UseDesktopToken::from($request) => $gateway->enterUrl($sandbox, 'shell', $user, partitioned: true),
                    default => route('projects.gateway.open', [$shell, 'shell']),
                } : null,
                // Whether shell_url is the gateway's address, which takes the shell's own address as its `path`.
                'shell_via_gateway' => $gateway->enabled(),
            ] : null,
        ]);
    }

    /**
     * Start the Shell again after it failed to start.
     */
    public function retry(Request $request): RedirectResponse
    {
        $organization = ResolveOrganization::current($request);
        $shell = $request->user()->shellIn($organization) ?? abort(404);
        $sandbox = $shell->sandbox;

        if ($sandbox === null || $sandbox->status === SandboxStatus::Failed) {
            $shell->sandbox()->updateOrCreate([], ['provider' => $shell->sandboxProvider(), 'status' => SandboxStatus::Creating, 'error' => null]);
            CreateSandbox::dispatch($shell);
        }

        return to_route('shells.show', $organization);
    }

    /**
     * Throw the Shell's sandbox away and make a new one. The home folder and Drive live outside it, so they stay; the
     * Shell itself stays too, so its usage keeps its name (USAGE-002).
     */
    public function destroy(Request $request, ProjectSnapshots $snapshots): RedirectResponse
    {
        $organization = ResolveOrganization::current($request);
        $shell = $request->user()->shellIn($organization) ?? abort(404);

        foreach ($shell->sandboxes()->get() as $sandbox) {
            $sandbox->delete();

            if ($sandbox->external_id) {
                DestroySandbox::dispatch($sandbox->external_id, $sandbox->provider);
            }
        }

        // A new sandbox must not start from the old one's saved state (SBX-009).
        $snapshots->delete($shell);

        $shell->sandbox()->create(['provider' => $shell->sandboxProvider(), 'status' => SandboxStatus::Creating]);
        CreateSandbox::dispatch($shell);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Your Shell was reset.')]);

        return to_route('shells.show', $organization);
    }

    /**
     * The user's new Shell, on the AI they'd use for a new project (for `ask`, SBX-012), with its sandbox on the way.
     */
    protected function create(User $user, Organization $organization, ModelCatalog $catalog): Project
    {
        $shell = $user->shells()->create([
            'organization_id' => $organization->id,
            'kind' => ProjectKind::Shell,
            // Its usage shows on the Usage page under this name (USAGE-002).
            'name' => __('Shell'),
            'prompt' => '',
            'track_requirements' => false,
            'autofix' => false,
            ...($catalog->newProjectAgent($user) ?? []),
        ]);

        $shell->sandbox()->create([
            'provider' => $shell->sandboxProvider(),
            'status' => SandboxStatus::Creating,
        ]);

        CreateSandbox::dispatch($shell);

        return $shell;
    }
}
