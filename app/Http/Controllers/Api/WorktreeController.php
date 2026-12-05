<?php

namespace App\Http\Controllers\Api;

use App\Enums\SandboxStatus;
use App\Http\Controllers\Controller;
use App\Jobs\CreateSandbox;
use App\Models\Project;
use App\Models\Sandbox;
use App\Models\Task;
use App\Sandbox\DesktopTunnel;
use App\Sandbox\Providers\DeviceSandboxProvider;
use App\Sandbox\SandboxException;
use App\Sandbox\Worktrees;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Sleep;
use Illuminate\Validation\Rule;

/**
 * A computer's worktrees and their tasks (WT-002..005), for the `onedrop` engine on it. The computer is the request's
 * token: a worktree's task is only ever changed or synced by the computer it's on.
 */
class WorktreeController extends Controller
{
    /** How long a wake waits for the copy to be running before answering 202. */
    public const WAKE_WAIT_SECONDS = 50;

    public function __construct(protected Worktrees $worktrees) {}

    /**
     * This computer's worktrees of the project.
     */
    public function index(Request $request, Project $project): JsonResponse
    {
        Gate::authorize('update', $project);

        $tasks = $project->tasks()->reorder()->where('worktree_device_id', $this->device($request))->orderBy('id')->get();

        return response()->json(['worktrees' => $tasks->map(fn (Task $task) => $this->worktrees->worktreeJson($task))->values()]);
    }

    /**
     * A worktree on this computer appeared or changed: its task is made (with no copy) or updated (WT-002).
     */
    public function update(Request $request, Project $project, string $key): JsonResponse
    {
        Gate::authorize('update', $project);
        abort_unless((bool) preg_match('/^[A-Za-z0-9._-]{1,120}$/', $key), 422, __('That worktree key isn\'t valid.'));

        $validated = $request->validate([
            'path' => ['required', 'string', 'max:255'],
            'branch' => ['nullable', 'string', 'max:255'],
            'head' => ['nullable', 'string', 'max:64'],
            'pushed' => ['boolean'],
        ]);

        [$task, $created] = $this->worktrees->register($project, $this->device($request), $key, [
            'path' => $validated['path'],
            'branch' => $validated['branch'] ?? null,
            'head' => $validated['head'] ?? null,
            'pushed' => (bool) ($validated['pushed'] ?? false),
        ]);

        return response()->json($this->worktrees->worktreeJson($task), $created ? 201 : 200);
    }

    /**
     * The worktree is gone (the engine waited out its grace): its task goes, and a waiting one gets its copy.
     */
    public function destroy(Request $request, Project $project, string $key): Response
    {
        Gate::authorize('update', $project);

        $task = $project->tasks()->where('worktree_device_id', $this->device($request))->where('worktree_key', $key)->firstOrFail();
        $this->worktrees->remove($task);

        return response()->noContent();
    }

    /**
     * One worktree's task.
     */
    public function show(Task $task): JsonResponse
    {
        Gate::authorize('view', $task->project);
        abort_unless($task->isWorktree(), 404);

        return response()->json($this->worktrees->worktreeJson($task));
    }

    /**
     * Make the task's copy, or wake it, and wait (a while) until it's running (WT-005: `onedrop exec`, `open`).
     */
    public function wake(Request $request, Task $task): JsonResponse
    {
        Gate::authorize('update', $task->project);
        abort_unless($task->isWorktree(), 404);

        $this->worktrees->open($task);

        for ($waited = 0; ! $this->running($task) && $task->worktree_waiting_since === null && $waited < self::WAKE_WAIT_SECONDS; $waited++) {
            $copy = $task->sandbox()->first();

            if ($copy?->status === SandboxStatus::Failed) {
                break;
            }

            Sleep::for(1)->second();
            $task->refresh();
        }

        $running = $this->running($task);

        // Woken here and running now: it's someone using it, kept awake a little.
        if ($running) {
            $task->sandbox()->first()?->used();
        }

        return response()->json($this->worktrees->worktreeJson($task->fresh()), $running ? 200 : 202);
    }

    /**
     * A ticket for the task's tunnel (`sync` or `exec`), only while its copy is awake: never wakes it (WT-003).
     */
    public function tunnel(Request $request, Task $task, DesktopTunnel $tunnel): JsonResponse
    {
        Gate::authorize('update', $task->project);
        abort_unless($task->isWorktree(), 404);

        $validated = $request->validate(['purpose' => ['required', Rule::in(['sync', 'exec'])]]);

        // Only the computer the worktree is on sends its files.
        if ($validated['purpose'] === 'sync') {
            abort_unless($task->worktree_device_id === $this->device($request), 403, __('Only the computer this worktree is on can send its files.'));
        }

        return $this->ticket($request, $task->sandbox()->first(), $validated['purpose'], $tunnel);
    }

    /**
     * What the computer says about sending the worktree (WT-003), and the app started again when it needs it (WT-004).
     */
    public function sync(Request $request, Task $task): JsonResponse
    {
        Gate::authorize('update', $task->project);
        abort_unless($task->isWorktree(), 404);
        abort_unless($task->worktree_device_id === $this->device($request), 403, __('Only the computer this worktree is on can send its files.'));

        $validated = $this->validateReport($request);

        return response()->json(['restart' => $this->worktrees->report($task, $validated['state'], $validated['error'] ?? null, $validated['changed'] ?? null)]);
    }

    /**
     * A ticket for Main's tunnel, for a project whose Main follows the main checkout on this computer (WT-002).
     */
    public function mainTunnel(Request $request, Project $project, DesktopTunnel $tunnel): JsonResponse
    {
        Gate::authorize('update', $project);
        $this->ensureMainCheckout($request, $project);

        $request->validate(['purpose' => ['required', Rule::in(['sync', 'exec'])]]);

        return $this->ticket($request, $project->sandbox, (string) $request->input('purpose'), $tunnel);
    }

    /**
     * What the computer says about sending the main checkout to Main.
     */
    public function mainSync(Request $request, Project $project): JsonResponse
    {
        Gate::authorize('update', $project);
        $this->ensureMainCheckout($request, $project);

        $validated = $this->validateReport($request);
        $project->update(['main_sync_state' => $validated['state'], ...($validated['state'] === 'synced' ? ['main_synced_at' => now()] : [])]);

        return response()->json(['restart' => $this->worktrees->restartIfNeeded($project->sandbox, $validated['changed'] ?? null)]);
    }

    /**
     * Wake Main (or start it), for a project whose Main follows the main checkout on this computer, and wait (a while)
     * until it's running (WT-005 in the main checkout); what's pending is sent once it woke (FlushMainCheckout).
     */
    public function mainWake(Request $request, Project $project): JsonResponse
    {
        Gate::authorize('update', $project);
        $this->ensureMainCheckout($request, $project);

        $main = $project->sandbox()->first();

        if (! $main || $main->status === SandboxStatus::Failed) {
            CreateSandbox::dispatch($project);
        } elseif ($main->status === SandboxStatus::Running) {
            $main->used();
        }

        for ($waited = 0; ! $this->isRunning($project->sandbox()->first()) && $waited < self::WAKE_WAIT_SECONDS; $waited++) {
            if ($project->sandbox()->first()?->status === SandboxStatus::Failed) {
                break;
            }

            Sleep::for(1)->second();
        }

        $running = $this->isRunning($main = $project->sandbox()->first());

        if ($running) {
            $main->used();
        }

        // A Main that couldn't start says so at once, so the command stops waiting (WT-005).
        if ($main?->status === SandboxStatus::Failed) {
            return response()->json([
                'message' => __('Main couldn\'t start. Open the project to see why and try again.'),
                'project' => $this->worktrees->projectJson($project->fresh()),
            ], 409);
        }

        return response()->json($this->worktrees->projectJson($project->fresh()), $running ? 200 : 202);
    }

    protected function isRunning(?Sandbox $sandbox): bool
    {
        return $sandbox !== null && $sandbox->status === SandboxStatus::Running && $sandbox->external_id !== null;
    }

    /**
     * @return array{state: string, files?: int, error?: string|null, changed?: list<string>}
     */
    protected function validateReport(Request $request): array
    {
        return $request->validate([
            'state' => ['required', Rule::in(Worktrees::SYNC_STATES)],
            'files' => ['nullable', 'integer', 'min:0'],
            'error' => ['nullable', 'string', 'max:2000'],
            'changed' => ['nullable', 'array', 'max:10000'],
            'changed.*' => ['string', 'max:1024'],
        ]);
    }

    protected function ensureMainCheckout(Request $request, Project $project): void
    {
        abort_unless($project->main_checkout && $project->linked_device_id === $this->device($request), 403, __('Main follows the main checkout on another computer, or none.'));
    }

    /**
     * A tunnel ticket for a copy that's awake; asleep (or not made yet), it says so and is left asleep.
     */
    protected function ticket(Request $request, ?Sandbox $sandbox, string $purpose, DesktopTunnel $tunnel): JsonResponse
    {
        $asleep = ['awake' => false, 'url' => null, 'ticket' => null, 'device' => null];

        if (! $sandbox || $sandbox->status !== SandboxStatus::Running || $sandbox->external_id === null || ! $sandbox->isAwake()) {
            return response()->json($asleep)->header('Cache-Control', 'no-store');
        }

        $device = $sandbox->provider === 'device' ? DeviceSandboxProvider::parse($sandbox->external_id) : null;

        // A copy on a computer is only reached from that computer, at the container's own port.
        if ($device && $device['device'] !== $this->device($request)) {
            return response()->json(['message' => __('This copy runs on :computer.', ['computer' => DeviceSandboxProvider::name($device['device'])])], 409);
        }

        try {
            $tunnel->ensure($sandbox);
        } catch (SandboxException $e) {
            return response()->json(['message' => $e->getMessage()], 503);
        }

        $ticket = $tunnel->ticket($sandbox, $request->user(), $purpose);

        return response()->json([
            'awake' => true,
            'url' => $device ? null : $tunnel->url($sandbox, $ticket),
            'ticket' => $ticket,
            'device' => $device ? ['id' => $device['device'], 'container' => $device['container']] : null,
        ])->header('Cache-Control', 'no-store');
    }

    protected function running(Task $task): bool
    {
        $copy = $task->sandbox()->first();

        return $copy !== null && $copy->status === SandboxStatus::Running && $copy->external_id !== null;
    }

    /**
     * The computer making the request: its sign-in.
     */
    protected function device(Request $request): int
    {
        return (int) $request->user()->currentAccessToken()->getKey();
    }
}
