<?php

namespace App\Http\Controllers;

use App\Enums\SandboxStatus;
use App\Jobs\CreateSandbox;
use App\Models\Project;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;

class SandboxRetryController extends Controller
{
    /**
     * Make the project's sandbox again after it failed to start (SBX-001). A failed sandbox has nothing left at the
     * provider, so this starts a new one; one that isn't failed is left alone.
     */
    public function store(Project $project): RedirectResponse
    {
        Gate::authorize('update', $project);

        $sandbox = $project->sandbox;

        if ($sandbox?->status === SandboxStatus::Failed) {
            $sandbox->update(['provider' => $project->sandboxProvider(), 'status' => SandboxStatus::Creating, 'error' => null, 'external_id' => null]);
            CreateSandbox::dispatch($project);
        }

        return back();
    }
}
