<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Sandbox\Agents\AgentQueue;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class SandboxActivityController extends Controller
{
    /**
     * Someone is using the workspace open on the project (or a task's own copy of it): its page sends this on real
     * input only, so it keeps the sandbox awake a couple of minutes more, waking it if it slept (SBX-007). `woke` says
     * it had been asleep, so the workspace reloads its preview. Someone who can work in a task being there starts what
     * its agent was left to do then (GIT-014).
     */
    public function store(Request $request, Project $project, AgentQueue $queue): JsonResponse
    {
        Gate::authorize('view', $project);

        $sandbox = $request->filled('task')
            ? $project->sandboxes()->where('task_id', $request->integer('task'))->first()
            : $project->sandbox;

        $woke = $sandbox?->used() ?? false;

        if ($sandbox?->task !== null && Gate::allows('update', $project)) {
            $queue->startWaiting($sandbox->task);
        }

        return response()->json(['woke' => $woke]);
    }
}
