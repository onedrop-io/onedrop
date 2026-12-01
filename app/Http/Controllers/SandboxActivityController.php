<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Sandbox\Agents\AgentQueue;
use App\Sandbox\SandboxProvider;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class SandboxActivityController extends Controller
{
    /**
     * The workspace is open on the project (or a task's own copy of it): keep its sandbox from being suspended for
     * sitting idle, and wake it if it was (SBX-007). `woke` says it had been asleep, so the workspace reloads its preview.
     * With `left`, the workspace was hidden or closed instead: nobody's watching from there, so it may pause soon (SBX-014).
     * Someone who can work in a task being there starts what its agent was left to do then (GIT-014).
     */
    public function store(Request $request, Project $project, SandboxProvider $provider, AgentQueue $queue): JsonResponse
    {
        Gate::authorize('view', $project);

        $sandbox = $request->filled('task')
            ? $project->sandboxes()->where('task_id', $request->integer('task'))->first()
            : $project->sandbox;

        if ($request->boolean('left')) {
            $sandbox?->left();

            return response()->json(['woke' => false]);
        }

        $woke = $sandbox?->wake($provider) ?? false;

        if ($sandbox?->task !== null && Gate::allows('update', $project)) {
            $queue->startWaiting($sandbox->task);
        }

        return response()->json(['woke' => $woke]);
    }
}
