<?php

namespace App\Http\Controllers;

use App\Enums\HomeFolder;
use App\Enums\OrganizationRole;
use App\Models\Project;
use App\Models\User;
use App\Sandbox\Drive\HomeSync;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * What of its owner's home folder a project's sandboxes get (DRIVE-005): all of it, some top-level items, or none.
 * Only the owner can change it, since it's their home folder.
 */
class ProjectHomeFolderController extends Controller
{
    public function __construct(protected HomeSync $home) {}

    /**
     * The project's choice, what's in its owner's Home to pick from, and who else can open the project.
     */
    public function show(Request $request, Project $project): JsonResponse
    {
        Gate::authorize('view', $project);

        return response()->json($this->state($request->user(), $project));
    }

    /**
     * Change it; the project's sandboxes follow on their next sync.
     */
    public function update(Request $request, Project $project): JsonResponse
    {
        Gate::authorize('update', $project);
        abort_unless($project->user_id === $request->user()->id, 403, __("Only the project's owner can choose what of their home folder it gets."));

        $data = $request->validate([
            'home_folder' => ['required', Rule::enum(HomeFolder::class)],
            'home_items' => ['nullable', 'array'],
            'home_items.*' => ['string', 'max:255', 'distinct'],
        ]);

        $project->update([
            'home_folder' => $data['home_folder'],
            // Only some, with nothing picked yet, gets nothing until something is.
            'home_items' => $data['home_folder'] === HomeFolder::Some->value ? array_values($data['home_items'] ?? []) : null,
        ]);

        return response()->json($this->state($request->user(), $project));
    }

    /**
     * @return array{home_folder: string, home_items: list<string>, available: list<string>, owner: bool, others: list<string>}
     */
    protected function state(User $viewer, Project $project): array
    {
        $owner = $project->user;
        $organization = $project->organization;

        return [
            'home_folder' => $project->home_folder->value,
            'home_items' => $project->home_items ?? [],
            'available' => $viewer->is($owner) ? $this->home->names($owner, $organization) : [],
            'owner' => $viewer->is($owner),
            // The organization's owners and admins can open any of its projects, Shell included.
            'others' => array_values($organization->members()
                ->wherePivotIn('role', [OrganizationRole::Owner->value, OrganizationRole::Admin->value])
                ->whereKeyNot($project->user_id)
                ->orderBy('name')
                ->pluck('name')
                ->map(fn (mixed $name): string => (string) $name)
                ->all()),
        ];
    }
}
