<?php

namespace App\Http\Middleware;

use App\Models\Project;
use App\Models\Task;
use App\Sandbox\Providers\DeviceSandboxProvider;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * What OneDrop can't do for work that lives on someone's computer, saying why:
 * - `task`: a worktree's task only changes from its worktree (WT-009): no chat, no Apply or Update from Main;
 * - `local`: a project kept on its computer only (WT-007): nothing that carries its code or data through OneDrop;
 * - `main`: Main follows the main checkout (WT-002), so its files only change there.
 */
class RefuseLinkedChanges
{
    public function handle(Request $request, Closure $next, string $what): Response
    {
        $project = $request->route('project');
        $task = $request->route('task');
        $project = $project instanceof Project ? $project : ($task instanceof Task ? $task->project : null);

        $reason = match ($what) {
            'task' => $task instanceof Task ? $task->readOnlyReason() : null,
            'local' => $project?->local_only ? __('This project is kept on its computer only, so this would pass its app through OneDrop. Turn that off in the project\'s This computer panel first.') : null,
            'main' => $project?->main_checkout ? __('Main follows the main checkout on :computer. Change its files there.', ['computer' => DeviceSandboxProvider::name((int) $project->linked_device_id)]) : null,
            default => null,
        };

        if ($reason !== null) {
            throw ValidationException::withMessages(['linked' => $reason]);
        }

        return $next($request);
    }
}
