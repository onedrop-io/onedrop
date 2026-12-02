<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\Sandbox;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class SandboxKeepAwakeController extends Controller
{
    /**
     * Keep the workspace's sandbox (or a task's own copy) awake with nobody touching it, for someone watching it work
     * (a game in the preview, a long build in the Shell): an hour at most, then the usual rule again (SBX-018).
     */
    public function store(Request $request, Project $project): JsonResponse
    {
        $sandbox = $this->sandbox($request, $project);
        $sandbox->hold(Sandbox::KEPT_AWAKE, Sandbox::KEEP_AWAKE_SECONDS);

        return response()->json(['until' => $sandbox->keptAwakeUntil()?->toIso8601String()]);
    }

    /**
     * Let it sleep again by the usual rule.
     */
    public function destroy(Request $request, Project $project): JsonResponse
    {
        $this->sandbox($request, $project)->release(Sandbox::KEPT_AWAKE);

        return response()->json(['until' => null]);
    }

    protected function sandbox(Request $request, Project $project): Sandbox
    {
        Gate::authorize('view', $project);

        $sandbox = $request->filled('task')
            ? $project->sandboxes()->where('task_id', $request->integer('task'))->first()
            : $project->sandbox;

        abort_unless($sandbox !== null, 404);

        return $sandbox;
    }
}
