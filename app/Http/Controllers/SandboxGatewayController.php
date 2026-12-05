<?php

namespace App\Http\Controllers;

use App\Enums\PublishVisibility;
use App\Enums\SandboxStatus;
use App\Http\Middleware\UseDesktopToken;
use App\Models\Project;
use App\Models\ProjectDomain;
use App\Models\Sandbox;
use App\Models\Task;
use App\Models\User;
use App\Sandbox\CopySteps;
use App\Sandbox\DesktopTunnel;
use App\Sandbox\Gateway;
use App\Sandbox\Providers\DeviceSandboxProvider;
use App\Sandbox\Worktrees;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Cookie;

class SandboxGatewayController extends Controller
{
    /** How long the Worker repeats "asleep" to the workspace's own frame before asking again (SBX-007). */
    public const ASLEEP_REUSE_SECONDS = 3;

    /**
     * From the app: send a logged-in user to a project's preview or shell with a hand-off token.
     * The workspace frames point here, so every page load renews the address's cookie.
     */
    public function open(Request $request, Project $project, string $kind, Gateway $gateway): RedirectResponse
    {
        // A project published privately to the domain opens for anyone in its organization, not just its owners (ORG-007).
        if ($kind === Gateway::APP) {
            $sandbox = $project->sandbox;

            abort_unless($sandbox && $request->user()->belongsToOrganization($project->organization_id) && $gateway->parse((string) parse_url((string) $project->published_url, PHP_URL_HOST)) !== null, 404);

            $path = (string) $request->query('path', '/');

            return redirect()->away($gateway->enterUrl($sandbox, $kind, $request->user(), self::safePath($path)));
        }

        Gate::authorize('view', $project);

        // A worktree's task (WT-002), with or without its copy.
        if ($kind === Gateway::WORKTREE) {
            $task = $project->tasks()->whereNotNull('worktree_key')->find((int) $request->query('task'));

            abort_unless($gateway->enabled() && $task && ! $project->local_only, 404);

            return redirect()->away($gateway->worktreeEnterUrl($task, $request->user(), self::safePath((string) $request->query('path', '/'))));
        }

        // A task's own copy of the app (TASK-003), when asked for one.
        $sandbox = $request->filled('task')
            ? $project->sandboxes()->where('task_id', (int) $request->query('task'))->first()
            : $project->sandbox;

        abort_unless($gateway->enabled() && in_array($kind, Gateway::KINDS, true) && $sandbox, 404);

        $path = (string) $request->query('path', '/');

        // The workspace's own preview or Shell frame asks with `workspace` (SBX-007); a new tab or window doesn't.
        return redirect()->away($gateway->enterUrl($sandbox, $kind, $request->user(), self::safePath($path), workspace: $request->boolean('workspace')));
    }

    /**
     * From the desktop app (DESK-002): a fresh hand-off for a preview or shell link on the page (whose own token may
     * have expired), for the app to open in a window of its own, where the address gets an ordinary cookie; or, with
     * `frame`, for a frame on the page to load, which needs a partitioned one.
     */
    public function desktop(Request $request, Gateway $gateway): JsonResponse
    {
        abort_unless(UseDesktopToken::from($request), 404);

        $link = (string) $request->query('url');
        $target = $gateway->parse((string) parse_url($link, PHP_URL_HOST));
        $sandbox = $target && ! in_array($target['kind'], [Gateway::APP, Gateway::PULL_REQUEST, Gateway::WORKTREE], true) ? Sandbox::with('project')->find($target['sandbox_id']) : null;

        abort_unless($sandbox !== null, 404);
        Gate::authorize('view', $sandbox->project);

        // A hand-off link names its page in `path`; any other link to the address is the page itself.
        $page = (string) parse_url($link, PHP_URL_PATH);
        $search = (string) parse_url($link, PHP_URL_QUERY);
        parse_str($search, $query);
        $path = $page === '/__onedrop/enter'
            ? (is_string($query['path'] ?? null) ? $query['path'] : '/')
            : $page.($search !== '' ? "?{$search}" : '');

        return response()->json(['url' => $gateway->enterUrl($sandbox, $target['kind'], $request->user(), self::safePath($path), partitioned: $request->boolean('frame'), workspace: $request->boolean('workspace'))]);
    }

    /**
     * On a preview or shell address: trade the hand-off token for this address's own cookie.
     */
    public function enter(Request $request, Gateway $gateway): Response|RedirectResponse
    {
        $host = (string) $gateway->requestedHost($request, $request->getHost());
        $target = $gateway->parse($host);

        // A pull request's preview without a copy of the app now: say why, rather than ask for a sign-in.
        if (! $target && $gateway->isPullRequestHost($host)) {
            return $this->previewUnavailable($gateway->pullRequestTask($host));
        }

        // A pull request's preview link (GIT-027): its key, for anyone who has it.
        if ($target && $target['kind'] === Gateway::PULL_REQUEST) {
            return $this->enterPullRequest($request, $gateway, $target);
        }

        // A worktree's task (WT-002): its pass is for the task, whichever copy serves it, or none yet.
        if ($target && $target['kind'] === Gateway::WORKTREE) {
            $userId = $gateway->userFromToken((string) $request->query('token'), $target);
            $task = isset($target['task_id']) ? Task::query()->whereKey($target['task_id'])->first() : null;

            if (! $userId || ! $task) {
                return $this->loginRequired($target, 'expired', $task?->project);
            }

            return redirect()->away('https://'.$gateway->worktreeHost($task).self::safePath((string) $request->query('path', '/')))->withCookie(new Cookie(
                Gateway::COOKIE,
                $gateway->pass($userId, $target),
                now()->addMinutes(Gateway::PASS_MINUTES),
                '/',
                null, // This address only.
                true,
                true,
                false,
                $gateway->onAnotherSite() ? Cookie::SAMESITE_NONE : Cookie::SAMESITE_LAX,
                $gateway->onAnotherSite(),
            ));
        }

        $token = (string) $request->query('token');
        $userId = $target ? $gateway->userFromToken($token, $target) : null;

        if (! $userId) {
            return $this->loginRequired($target, 'expired');
        }

        // Absolute and HTTPS: behind Caddy's internal hop this request looks like plain HTTP.
        $sandbox = Sandbox::findOrFail($target['sandbox_id']);
        $destination = $gateway->url($sandbox, $target['kind']).self::safePath((string) $request->query('path', '/'));

        // In the desktop app the address is a frame on another site, where WebKit keeps only partitioned cookies,
        // and only cross-site (SameSite=None) ones are sent to a frame there. So is the workspace's preview or shell
        // frame when the gateway domain isn't the app's site (GW-002); a published app opens in a tab of its own.
        $partitioned = $gateway->wantsPartitionedPass($token)
            || ($target['kind'] !== Gateway::APP && $gateway->onAnotherSite());

        return redirect()->away($destination)->withCookie(new Cookie(
            Gateway::COOKIE,
            $gateway->pass($userId, $target, workspace: $target['kind'] !== Gateway::APP && $gateway->isForWorkspace($token)),
            now()->addMinutes(Gateway::PASS_MINUTES),
            '/',
            null, // This address only.
            true, // Gateway addresses are always HTTPS.
            true,
            false,
            $partitioned ? Cookie::SAMESITE_NONE : Cookie::SAMESITE_LAX,
            $partitioned,
        ));
    }

    /**
     * Trade a pull request preview link's key for this address's cookie (GIT-027), then land on the page asked for.
     *
     * @param  array{kind: string, sandbox_id: int, task_id?: int}  $target
     */
    protected function enterPullRequest(Request $request, Gateway $gateway, array $target): Response|RedirectResponse
    {
        $task = Task::with('project')->find($target['task_id'] ?? 0);
        $key = (string) $request->query('key');

        if (! $task || $task->preview_key === null || ! hash_equals($task->preview_key, $key)) {
            return $this->previewLinkRequired($task);
        }

        return redirect()->away('https://'.$gateway->pullRequestHost($task).self::safePath((string) $request->query('path', '/')))->withCookie(new Cookie(
            Gateway::COOKIE,
            $gateway->pullRequestPass($task),
            now()->addMinutes(Gateway::PASS_MINUTES),
            '/',
            null, // This address only.
            true,
            true,
            false,
            Cookie::SAMESITE_LAX,
        ));
    }

    /**
     * Called by Caddy (forward_auth) or the Cloudflare Worker: may this browser open the preview or shell? If so, where does it live?
     */
    public function authorize(Request $request, Gateway $gateway, DesktopTunnel $tunnel, Worktrees $worktrees): Response|RedirectResponse
    {
        $host = (string) $gateway->requestedHost($request, $request->header('X-Forwarded-Host'));
        $target = $gateway->parse($host);

        // A worktree's task (WT-002): made or woken here, so it's checked before anything else.
        if ($gateway->isWorktreeHost($host)) {
            return $this->authorizeWorktree($request, $gateway, $target, $worktrees);
        }

        $sandbox = $target ? Sandbox::with('project')->find($target['sandbox_id']) : null;

        // A project kept on its computer only has no address through OneDrop (WT-007).
        if ($sandbox?->project?->local_only) {
            return $this->worktreeUnavailable('local-only', 403);
        }

        // A pull request's preview that's being made, couldn't be made, or is gone says so itself. A 404 would send
        // the Worker on to the domain's own origin, which shows Cloudflare's "connection timed out" (GIT-027).
        if ($gateway->isPullRequestHost($host) && $sandbox?->status !== SandboxStatus::Running) {
            return $this->previewUnavailable($gateway->pullRequestTask($host));
        }

        if (! $sandbox || $sandbox->status !== SandboxStatus::Running) {
            return response('Not found', 404);
        }

        // The project's own address and its other domains send visitors on to its primary domain (DOM-002).
        $redirect = $target['kind'] === Gateway::APP
            ? $gateway->canonicalRedirect($sandbox->project, $host, self::safePath((string) $request->header('X-Forwarded-Uri', '/')))
            : null;

        if ($redirect) {
            return redirect()->away($redirect);
        }

        // A project published publicly to the domain: anyone may open it. The desktop app's tunnel (DESK-007..009)
        // carries a ticket only the app signs, for people who may change the project, instead of a cookie.
        $public = ($target['kind'] === Gateway::APP && $sandbox->project->publish_visibility === PublishVisibility::Public)
            || ($target['kind'] === 'preview' && $tunnel->allows($sandbox, (string) $request->header('X-Forwarded-Uri', '/')));

        // A pull request's preview: anyone with its link, whose cookie names its current key (GIT-027).
        if ($target['kind'] === Gateway::PULL_REQUEST) {
            $pass = $request->cookie(Gateway::COOKIE);
            $task = $sandbox->task;

            if (! $task || ! $gateway->allowsPullRequest(is_string($pass) ? $pass : null, $task)) {
                return $this->previewLinkRequired($task);
            }

            $public = true;
        }

        if (! $public) {
            $pass = $request->cookie(Gateway::COOKIE);
            $userId = $gateway->userFromPass(is_string($pass) ? $pass : null, $target);
            $user = $userId ? User::find($userId) : null;

            // Someone opening a private app's link: sign in to OneDrop, then come back to the page they asked for.
            if (! $user && $target['kind'] === Gateway::APP) {
                return redirect()->away(self::appUrl(route('projects.gateway.open', [
                    $sandbox->project, Gateway::APP, 'path' => self::safePath((string) $request->header('X-Forwarded-Uri', '/')),
                ], false)));
            }

            if (! $user) {
                return $this->loginRequired($target, $pass ? 'expired' : 'no-cookie', $sandbox->project);
            }

            // Someone who must set up two-factor sign-in first (AUTH-004), even with a pass from before it was required.
            if ($user->needsTwoFactorSetup()) {
                return $this->loginRequired($target, 'two-factor', $sandbox->project);
            }

            // Previews and shells are for the project's people; a privately published app for its organization.
            $allowed = $target['kind'] === Gateway::APP
                ? $user->belongsToOrganization($sandbox->project->organization_id)
                : $user->can('view', $sandbox->project);

            if (! $allowed) {
                return response('Forbidden', 403);
            }
        }

        // The workspace's own preview or Shell frame: its traffic (a dev server's reload socket reconnecting, an app
        // polling) isn't someone using the sandbox. Input inside it reaches the workspace's ping instead. So it never
        // wakes the sandbox: asleep, it's told so, and the frame stays as it was until the workspace wakes it (SBX-007).
        $pass = $request->cookie(Gateway::COOKIE);
        $workspace = $target['kind'] !== Gateway::APP && $gateway->passIsForWorkspace(is_string($pass) ? $pass : null);

        if ($workspace && ! $sandbox->isAwake()) {
            // The Worker keeps this a few seconds: a dev server in the frame retries its connection about every second.
            return response()->view('gateway.asleep', [], 503)
                ->header('X-OneDrop-Gateway', 'asleep')
                ->header('X-OneDrop-Reuse-Seconds', (string) self::ASLEEP_REUSE_SECONDS)
                ->header('Cache-Control', 'no-store');
        }

        // Anyone else is someone using it: keep it awake a little longer, waking it if it slept.
        if (! $workspace) {
            $sandbox->used();
        }

        // The Worker reuses this answer only while the sandbox is sure to stay awake, and never so long that a visit
        // stops counting: forwarding to a sleeping E2B sandbox would wake it.
        $until = $sandbox->awakeUntil();
        $reuse = (string) max(0, min(Sandbox::USE_EVERY_SECONDS, $until ? (int) floor(now()->diffInSeconds($until)) : 0));

        // The Worker forwards to the provider's address with its token; Caddy to a published host:port.
        if ($gateway->viaWorker()) {
            $upstream = $gateway->target($sandbox, $target['kind']);

            return $upstream
                ? response('', 200, array_filter([
                    'X-OneDrop-Upstream' => $upstream['url'],
                    'X-OneDrop-Upstream-Header' => $upstream['header'],
                    'X-OneDrop-Upstream-Token' => $upstream['token'],
                    // Named on the page shown while a project's computer is away (DESK-010).
                    'X-OneDrop-Upstream-Computer' => $sandbox->provider === 'device' ? rawurlencode(DeviceSandboxProvider::name(DeviceSandboxProvider::parse((string) $sandbox->external_id)['device'])) : null,
                    'X-OneDrop-Reuse-Seconds' => $reuse,
                    'Cache-Control' => 'no-store',
                ], fn (?string $value): bool => $value !== null))
                : response('Not available', 404);
        }

        $upstream = $gateway->upstream($sandbox, $target['kind']);

        return $upstream
            ? response('', 200, ['X-OneDrop-Upstream' => $upstream])
            : response('Not available', 404);
    }

    /**
     * Called by Caddy (on_demand_tls "ask"): only issue certificates for addresses of existing sandboxes, and for
     * custom domains a project added (DOM-001), so names pointed at the server by anyone else get none.
     */
    public function certificate(Request $request, Gateway $gateway): Response
    {
        $host = strtolower((string) $request->query('domain'));
        $target = $gateway->parse($host);

        $known = ($target && Sandbox::whereKey($target['sandbox_id'])->exists())
            // A pull request's preview, while its copy is being made too, so its page can say so (GIT-027).
            || $gateway->pullRequestTask($host) !== null
            // A worktree's task, before its copy is made too (WT-002).
            || $gateway->worktreeTask($host) !== null
            || ProjectDomain::where('hostname', $host)->where('via', 'caddy')->exists();

        return $known ? response('ok') : response('unknown', 404);
    }

    /**
     * @param  array{kind: string, sandbox_id: int, task_id?: int}|null  $target
     */
    protected function loginRequired(?array $target, string $reason, ?Project $project = null): Response
    {
        $project ??= $target ? Sandbox::find($target['sandbox_id'])?->project : null;

        return response()->view('gateway.login-required', [
            'reason' => $reason,
            'openUrl' => $project && $target
                ? self::appUrl(route('projects.gateway.open', [$project, $target['kind'], ...($target['kind'] === Gateway::WORKTREE ? ['task' => $target['task_id'] ?? null] : [])], false))
                : self::appUrl(route('login', absolute: false)),
        ], 401)->header('X-OneDrop-Gateway', "login-required; reason={$reason}");
    }

    /**
     * A worktree's task's address (WT-002): for the project's signed-in people, as a preview is. Its copy is made the
     * first time it's opened; a copy that was asleep or just made says "Starting…" until the computer has sent the
     * worktree's pending changes (WT-003), so the page shows the worktree as it is now.
     *
     * @param  array{kind: string, sandbox_id: int, task_id?: int}|null  $target
     */
    protected function authorizeWorktree(Request $request, Gateway $gateway, ?array $target, Worktrees $worktrees): Response|RedirectResponse
    {
        $task = $target ? Task::with('project')->find($target['task_id'] ?? 0) : null;

        if (! $task) {
            return $this->worktreeUnavailable('missing', 410);
        }

        if ($task->project->local_only) {
            return $this->worktreeUnavailable('local-only', 403);
        }

        $pass = $request->cookie(Gateway::COOKIE);
        $user = ($userId = $gateway->userFromPass(is_string($pass) ? $pass : null, $target)) ? User::find($userId) : null;

        // Someone opening the address the onedrop command gave them, or whose pass ran out: through OneDrop (signing in
        // if need be) and back to the page they asked for, never a page saying to open it from the app.
        if (! $user) {
            return redirect()->away(self::appUrl(route('projects.gateway.open', [
                $task->project, Gateway::WORKTREE, 'task' => $task->id, 'path' => self::safePath((string) $request->header('X-Forwarded-Uri', '/')),
            ], false)));
        }

        if ($user->needsTwoFactorSetup()) {
            return $this->loginRequired($target, 'two-factor', $task->project);
        }

        if (! $user->can('view', $task->project)) {
            return response('Forbidden', 403);
        }

        $copy = $task->sandbox()->first();

        if ($copy?->status === SandboxStatus::Failed) {
            return $this->worktreeUnavailable('failed', 503, $copy->error);
        }

        if (! $copy) {
            // Taking the project's spare (WT-011) gives it a running copy at once, woken just below.
            $worktrees->makeCopy($task);
            $copy = $task->sandbox()->first();
            $task->refresh();
        }

        if (! $copy || $copy->status !== SandboxStatus::Running || $copy->external_id === null || $worktrees->making($task)) {
            return $task->worktree_waiting_since
                ? $this->worktreeUnavailable('waiting', 503)
                : $this->worktreeStarting($task, $worktrees);
        }

        // Someone using it: woken if it slept, and then the computer sends what's pending first.
        if ($copy->used()) {
            $worktrees->flush($task);
        }

        if ($worktrees->flushing($task->fresh())) {
            return $this->worktreeStarting($task->fresh(), $worktrees);
        }

        if ($gateway->viaWorker()) {
            $upstream = $gateway->target($copy, 'preview');

            return $upstream
                ? response('', 200, array_filter([
                    'X-OneDrop-Upstream' => $upstream['url'],
                    'X-OneDrop-Upstream-Header' => $upstream['header'],
                    'X-OneDrop-Upstream-Token' => $upstream['token'],
                    'X-OneDrop-Upstream-Computer' => $copy->provider === 'device' ? rawurlencode(DeviceSandboxProvider::name(DeviceSandboxProvider::parse((string) $copy->external_id)['device'])) : null,
                    // Never reused: whether it's flushing is decided per request.
                    'X-OneDrop-Reuse-Seconds' => '0',
                    'Cache-Control' => 'no-store',
                ], fn (?string $value): bool => $value !== null))
                : response('Not available', 404);
        }

        $upstream = $gateway->upstream($copy, 'preview');

        return $upstream ? response('', 200, ['X-OneDrop-Upstream' => $upstream]) : response('Not available', 404);
    }

    /**
     * "Starting…" at a worktree's address, with the step its copy is on while it's made (WT-011), or that the computer
     * is sending the worktree's changes once it's running.
     */
    protected function worktreeStarting(Task $task, Worktrees $worktrees): Response
    {
        $copy = $task->sandbox()->first();
        $making = $copy === null || $copy->status !== SandboxStatus::Running || $copy->external_id === null || $worktrees->making($task);
        $current = $making ? CopySteps::current($task) : null;
        // A fork copies the whole sandbox in one step (TASK-008).
        $order = ($current['forked'] ?? false)
            ? [CopySteps::FORK, CopySteps::APP, 'changes']
            : [CopySteps::FILES, CopySteps::SANDBOX, CopySteps::SERVICES, CopySteps::APP, 'changes'];
        $at = array_search($making ? ($current['step'] ?? $order[0]) : 'changes', $order, true);
        $labels = [
            CopySteps::FORK => __('Copying Main as it runs'),
            CopySteps::FILES => __("Copying Main's files"),
            CopySteps::SANDBOX => __('Starting the copy and unpacking them'),
            CopySteps::SERVICES => $current !== null && $current['step'] === CopySteps::SERVICES && $current['of'] !== null
                ? __("Loading the app's services (:done of :of)", ['done' => min($current['done'] + 1, $current['of']), 'of' => $current['of']])
                : __("Loading the app's services"),
            CopySteps::APP => __('Starting the app'),
            'changes' => __("Bringing in this worktree's changes"),
        ];
        $steps = array_map(fn (string $step, int $index) => [
            'label' => $labels[$step],
            'state' => $index < $at ? 'done' : ($index === $at ? 'current' : 'next'),
        ], $order, array_keys($order));

        return $this->worktreeUnavailable('starting', 503, steps: $making ? $steps : [end($steps)], minutes: $current !== null ? intdiv(now()->getTimestamp() - $current['started_at'], 60) : null);
    }

    /**
     * A worktree's address that can't show the app right now: starting (the page reloads itself), waiting for a free
     * copy, failed, gone, or a project kept on its computer only (WT-007).
     *
     * @param  list<array{label: string, state: string}>  $steps  where a starting copy is (WT-011)
     */
    protected function worktreeUnavailable(string $reason, int $status, ?string $error = null, array $steps = [], ?int $minutes = null): Response
    {
        return response()->view('gateway.worktree-unavailable', ['reason' => $reason, 'error' => $error, 'steps' => $steps, 'minutes' => $minutes], $status)
            ->header('X-OneDrop-Gateway', "worktree-unavailable; reason={$reason}")
            ->header('Cache-Control', 'no-store');
    }

    /**
     * A pull request's preview address without a running copy of the app: being made (the page reloads itself until
     * it's ready), couldn't be made, or there's none (GIT-027).
     */
    protected function previewUnavailable(?Task $task): Response
    {
        $copy = $task?->sandbox()->first();
        $reason = match (true) {
            $copy?->status === SandboxStatus::Creating => 'starting',
            $copy?->status === SandboxStatus::Failed => 'failed',
            $task !== null && $task->pull_request_state !== null => 'closed',
            default => 'missing',
        };

        return response()->view('gateway.preview-unavailable', [
            'reason' => $reason,
            'pullRequest' => $task?->pull_request_number,
            'state' => $task?->pull_request_state,
        ], $reason === 'starting' ? 503 : 410)
            ->header('X-OneDrop-Gateway', "preview-unavailable; reason={$reason}")
            ->header('Cache-Control', 'no-store');
    }

    /**
     * A pull request's preview without its link's key, or with an old one: open the link from the pull request again.
     */
    protected function previewLinkRequired(?Task $task): Response
    {
        return response()->view('gateway.preview-link-required', [
            'pullRequest' => $task?->pull_request_number,
        ], 401)->header('X-OneDrop-Gateway', 'preview-link-required');
    }

    /**
     * A link back to the app itself (these responses are served on preview and shell hosts).
     */
    protected static function appUrl(string $path): string
    {
        return rtrim((string) config('app.url'), '/').$path;
    }

    /**
     * Only same-site paths, so the hand-off can't be used to redirect elsewhere.
     */
    protected static function safePath(string $path): string
    {
        return str_starts_with($path, '/') && ! str_starts_with($path, '//') && ! str_contains($path, '\\')
            ? $path
            : '/';
    }
}
