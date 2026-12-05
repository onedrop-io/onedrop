<?php

namespace App\Http\Middleware;

use App\Models\Project;
use App\Models\Sandbox;
use App\Models\Task;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * A project kept on its computer only (WT-007): of the routes that name it (its project, one of its tasks, or one of
 * its sandboxes calling in), only those that never carry its app's code, files or data through OneDrop answer. The
 * rest (Files, Database, Git, logs, tests, Storage, the agent's proxies, Drive and Home sync…) refuse, saying why.
 * Allow-listed, so a panel added later is refused until someone decides it's safe.
 */
class KeepOnComputer
{
    /**
     * Routes that only show or change what OneDrop itself keeps about the project (names, tasks, where and whether it
     * runs, the secrets people typed in), or turn something off.
     */
    public const ALLOWED = [
        'projects.show', 'projects.update', 'projects.destroy', 'projects.board',
        'projects.tasks.show', 'projects.tasks.update', 'projects.tasks.destroy', 'projects.tasks.copy.retry', 'projects.tasks.stop',
        'projects.computer.show', 'projects.computer.device', 'projects.computer.network', 'projects.gateway.open',
        'projects.sandbox.activity', 'projects.sandbox.keep-awake', 'projects.sandbox.keep-awake.destroy', 'projects.sandbox.retry',
        'projects.services.preview.restart', 'projects.developer.usage', 'projects.developer.ssh', 'projects.developer.networking',
        'projects.secrets.index', 'projects.secrets.store', 'projects.secrets.update', 'projects.secrets.destroy', 'projects.secrets.show',
        'projects.icon.show', 'projects.agent.update', 'projects.agent.stop',
        'projects.share.destroy', 'projects.publication.destroy', 'projects.hosting.destroy', 'projects.domains.destroy',
        'projects.messages.destroy', 'projects.tasks.messages.destroy',
        // From its sandboxes: a "files changed" ping (no content), its agent's sign-in, a git token for its own pushes.
        'sandbox-events.files', 'sandbox-ai.show', 'sandbox-git.token',
        // Background work saying it's over (a snapshot kept on the computer, a move, a fetch): no content.
        'sandbox-events.snapshots.done', 'sandbox-events.moves.done', 'sandbox-events.fetched',
        // The computer's own API: linking, worktrees, sync tickets and reports (WT-001..005) carry no app data.
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $route = $request->route();
        $name = $route?->getName();

        if ($route === null || $name === null || str_starts_with($name, 'api.') || in_array($name, self::ALLOWED, true)) {
            return $next($request);
        }

        if ($this->project($route->parameters())?->local_only) {
            $message = __('This project is kept on its computer only, so this would pass its app through OneDrop. Turn that off in the project\'s This computer panel first.');

            // A change says why where the form is, as RefuseLinkedChanges does; a read can't be had at all.
            if (! $request->isMethod('GET')) {
                throw ValidationException::withMessages(['linked' => $message]);
            }

            if ($request->expectsJson()) {
                return response()->json(['message' => $message], 409);
            }

            abort(409, $message);
        }

        return $next($request);
    }

    /**
     * The project a route is about, from its project, task or sandbox, bound or not yet.
     *
     * @param  array<string, mixed>  $parameters
     */
    protected function project(array $parameters): ?Project
    {
        $project = $parameters['project'] ?? null;
        $task = $parameters['task'] ?? null;
        $sandbox = $parameters['sandbox'] ?? null;

        return match (true) {
            $project instanceof Project => $project,
            is_numeric($project) => Project::find((int) $project),
            $task instanceof Task => $task->project,
            is_numeric($task) => Task::find((int) $task)?->project,
            $sandbox instanceof Sandbox => $sandbox->project,
            is_numeric($sandbox) => Sandbox::find((int) $sandbox)?->project,
            default => null,
        };
    }
}
