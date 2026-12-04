<?php

namespace App\Sandbox\Agents;

use App\Enums\AgentFailure;
use App\Enums\AgentHarness;
use App\Enums\AgentProvider;
use App\Enums\CredentialType;
use App\Enums\MessageRole;
use App\Enums\TaskSyncStatus;
use App\Enums\UsagePayer;
use App\Jobs\AutoDeploy;
use App\Jobs\BackupProject;
use App\Jobs\ChargeAiCredits;
use App\Jobs\CheckPreviewErrors;
use App\Jobs\CheckRequirementsKept;
use App\Jobs\CheckTurnOutcome;
use App\Jobs\ExplainAgentFailure;
use App\Jobs\Middleware\HoldSandboxAwake;
use App\Jobs\SyncPullRequestTask;
use App\Jobs\UpdateProjectIcon;
use App\Models\Message;
use App\Models\Project;
use App\Models\Task;
use App\Sandbox\AbuseCheck;
use App\Sandbox\ProjectIcons;
use App\Sandbox\PullRequestReviews;
use Illuminate\Support\Str;

/**
 * Turns a coding agent's JSON events (plus the forwarder's onedrop.* events) into chat messages.
 * Unknown events are ignored so agent upgrades degrade gracefully.
 */
abstract class AgentEvents
{
    /**
     * The error behind the generic failure message about to be said, for Jev to look at (AGT-010).
     */
    private ?string $unmatchedError = null;

    /**
     * Apply one event to the conversation (the project's main chat or a task) whose run sent it.
     *
     * @param  array<string, mixed>  $event
     */
    abstract public function apply(Conversation $conversation, array $event): void;

    /**
     * Keep the agent's session id so the next run continues the conversation. A run moved to AI credits (GIT-029) is a
     * conversation of its own, so the chat's agent keeps its.
     */
    protected function rememberSession(Conversation $conversation, mixed $sessionId): void
    {
        if (is_string($sessionId) && $sessionId !== '' && $conversation->getAttribute('agent_session_id') !== $sessionId
            && ! $this->runningOnCredits($conversation)) {
            $conversation->update(['agent_session_id' => $sessionId]);
        }
    }

    /**
     * Whether the run is OneDrop's own work for a task moved to AI credits (GIT-029): the run is for the newest
     * message the user's side of the chat has.
     */
    protected function runningOnCredits(Conversation $conversation): bool
    {
        return CreditsFallback::moved($conversation->messages()->reorder()->where('role', MessageRole::User)->latest('id')->first());
    }

    /**
     * Store a chat line, skipping empty ones and repeated "Thinking" lines. A reply the agent streamed ($block, its id
     * for it) replaces the text shown so far (AGT-017).
     */
    protected function say(Conversation $conversation, MessageRole $role, string $content, ?string $block = null): void
    {
        if ($block !== null) {
            app(AgentStream::class)->end($conversation, $block);
        }

        if ($content === '') {
            return;
        }

        $last = $conversation->messages()->reorder()->latest('id')->first();

        if ($role === MessageRole::Activity && $last?->role === $role && $last->content === $content) {
            return;
        }

        $conversation->messages()->create(['role' => $role, 'content' => $content, 'meta' => $block !== null ? ['blocks' => [$block]] : null]);
    }

    /**
     * The agent taking a while to take the message (AGT-020), sent by the forwarder as `onedrop.starting`: a running
     * "Starting OpenCode" step, done once the agent has the message, so a slow start doesn't look like a stuck
     * "Thinking…".
     *
     * @param  array<string, mixed>  $event
     */
    protected function starting(Conversation $conversation, array $event): void
    {
        $agent = is_string($event['agent'] ?? null) && trim($event['agent']) !== '' ? Str::limit(trim($event['agent']), 40) : 'the agent';
        $finished = ($event['state'] ?? null) === 'finished';

        $this->step($conversation, $finished ? "Started {$agent}" : "Starting {$agent}", (string) ($event['id'] ?? ''), $finished ? 'done' : 'running');
    }

    /**
     * A piece of the reply or thinking the agent is writing (AGT-017), sent by the forwarder as `onedrop.delta`.
     *
     * @param  array<string, mixed>  $event
     */
    protected function streamed(Conversation $conversation, array $event): void
    {
        $block = (string) ($event['block'] ?? '');

        if ($block !== '') {
            app(AgentStream::class)->append($conversation, $block, (string) ($event['kind'] ?? ''), (string) ($event['delta'] ?? ''));
        }
    }

    /**
     * The model thought: a "Thinking" line, which expands to the thinking itself (AGT-017). Thinking right after
     * thinking joins the same line, as repeated "Thinking" lines always did.
     */
    protected function think(Conversation $conversation, string $text = '', ?string $block = null): void
    {
        if ($block !== null) {
            app(AgentStream::class)->end($conversation, $block);
        }

        $text = trim($text);
        $last = $conversation->messages()->reorder()->latest('id')->first();

        if ($last?->role === MessageRole::Activity && $last->content === 'Thinking') {
            $joined = trim(($last->detail['text'] ?? '')."\n\n".$text);

            $last->update([
                'meta' => [...$last->meta ?? [], 'step' => ['kind' => 'thinking'], 'blocks' => array_values(array_filter([...$last->meta['blocks'] ?? [], $block]))],
                'detail' => $joined !== '' ? ['text' => self::clip($joined)] : null,
            ]);

            return;
        }

        $conversation->messages()->create([
            'role' => MessageRole::Activity,
            'content' => 'Thinking',
            'meta' => ['step' => ['kind' => 'thinking'], 'blocks' => $block !== null ? [$block] : []],
            'detail' => $text !== '' ? ['text' => self::clip($text)] : null,
        ]);
    }

    /**
     * A tool call: its one-line description, and what it did for the user to expand (AGT-017). $id is the agent's own
     * id for the call, so a call reported again (when it finishes) updates its line instead of adding one. Without an
     * id or details (an older forwarder) it's a plain line, as before.
     *
     * @param  'running'|'done'|'failed'  $status
     * @param  array<string, mixed>  $detail  command, path, query, output, diff, error
     */
    protected function step(Conversation $conversation, string $line, ?string $id = null, string $status = 'done', array $detail = []): void
    {
        $detail = self::cleanDetail($detail);

        if (($id === null || $id === '') && $detail === []) {
            $this->say($conversation, MessageRole::Activity, $line);

            return;
        }

        $existing = $id !== null && $id !== '' ? $this->findStep($conversation, $id) : null;

        if ($existing !== null) {
            $existing->update([
                'content' => $line !== '' ? $line : $existing->content,
                'meta' => [...$existing->meta ?? [], 'step' => [...$existing->meta['step'] ?? [], 'status' => $status]],
                'detail' => [...$existing->detail ?? [], ...$detail] ?: null,
            ]);

            return;
        }

        if ($line === '') {
            return;
        }

        $conversation->messages()->create([
            'role' => MessageRole::Activity,
            'content' => $line,
            'meta' => ['step' => array_filter(['kind' => 'tool', 'id' => $id ?: null, 'status' => $status])],
            'detail' => $detail ?: null,
        ]);
    }

    /**
     * A tool call the agent reported finishing separately from starting it (Claude Code's tool results).
     *
     * @param  array<string, mixed>  $detail
     */
    protected function finishStep(Conversation $conversation, string $id, bool $failed, array $detail = []): void
    {
        $existing = $id !== '' ? $this->findStep($conversation, $id) : null;

        $existing?->update([
            'meta' => [...$existing->meta ?? [], 'step' => [...$existing->meta['step'] ?? [], 'status' => $failed ? 'failed' : 'done']],
            'detail' => [...$existing->detail ?? [], ...self::cleanDetail($detail)] ?: null,
        ]);
    }

    /**
     * The step for the agent's call $id in this chat's current turn (Codex numbers its calls afresh each run).
     */
    protected function findStep(Conversation $conversation, string $id): ?Message
    {
        $turn = (int) $conversation->messages()->reorder()->where('role', MessageRole::User)->max('id');

        return $conversation->messages()->reorder()
            ->where('id', '>', $turn)
            ->where('role', MessageRole::Activity)
            ->where('meta->step->id', $id)
            ->latest('id')
            ->first();
    }

    /**
     * A step's details as strings, empty ones left out, each clipped (the forwarder already clips them; this keeps an
     * older or misbehaving one from filling the database).
     *
     * @param  array<string, mixed>  $detail
     * @return array<string, string>
     */
    protected static function cleanDetail(array $detail): array
    {
        return collect($detail)
            ->only(['command', 'path', 'query', 'output', 'diff', 'error'])
            ->filter(fn ($value) => is_string($value) && trim($value) !== '')
            ->map(fn (string $value) => self::clip($value))
            ->all();
    }

    protected static function clip(string $text): string
    {
        return mb_strlen($text) > 40_000 ? mb_substr($text, 0, 40_000)."\n…" : $text;
    }

    /**
     * Record the tokens a model used and their estimated cost, charged to the project's owner (USAGE-001).
     *
     * @param  array{input: int, output: int, cache_read: int, cache_write: int}  $tokens
     */
    protected function recordUsage(Conversation $conversation, AgentHarness $harness, ?AgentProvider $provider, string $model, mixed $sessionId, array $tokens, float $cost): void
    {
        if (array_sum($tokens) === 0 && $cost <= 0) {
            return;
        }

        $project = $conversation->ownerProject();

        $project->user->agentUsages()->create([
            'organization_id' => $project->organization_id,
            'project_id' => $project->id,
            'task_id' => $conversation instanceof Task ? $conversation->id : null,
            'harness' => $harness,
            'provider' => $provider,
            'model' => $model,
            'session_id' => is_string($sessionId) && $sessionId !== '' ? $sessionId : $conversation->getAttribute('agent_session_id'),
            'input_tokens' => $tokens['input'],
            'output_tokens' => $tokens['output'],
            'cache_read_tokens' => $tokens['cache_read'],
            'cache_write_tokens' => $tokens['cache_write'],
            'cost' => max(0, $cost),
            'paid_by' => $this->payer($project, $harness, $provider),
        ]);
    }

    /**
     * What pays for a run (USAGE-001): the organization's AI credits, or how the owner connected the provider.
     */
    protected function payer(Project $project, AgentHarness $harness, ?AgentProvider $provider): ?UsagePayer
    {
        if ($provider === AgentProvider::Credits) {
            return UsagePayer::Credits;
        }

        $connection = $provider ? $project->user->agentConnections()->firstWhere('provider', $provider) : null;

        // OpenCode can't use a Claude sign-in, so a Claude run there was on an API key.
        if ($connection?->credential_type === CredentialType::ClaudeLogin && $harness !== AgentHarness::ClaudeCode) {
            return UsagePayer::ApiKey;
        }

        return $connection ? UsagePayer::forCredential($connection->credential_type) : null;
    }

    /**
     * The run is over; explain failures (unless the agent already did), check the preview for errors and that the
     * requirements were kept after a successful main-chat turn (or move a task's card to Review), check whether the
     * agent is waiting for the user, stop showing "working", back up the checkpoint the forwarder committed, and pick
     * up the app's icon.
     */
    protected function finish(Conversation $conversation, int $code, string $stderr, bool $reported = false): void
    {
        $project = $conversation->ownerProject();

        if ($code !== 0 && ! $reported) {
            $this->sayFailure($conversation, $this->explainExit($stderr));
        }

        // A computer or a Shell (CMP-001, DRIVE-006) has no app to check, deploy or back up, no icon, and no place in the sidebar.
        if ($project->isPersonal()) {
            app(AgentQueue::class)->finished($conversation, succeeded: $code === 0);
            ChargeAiCredits::afterRun($project->organization);

            return;
        }

        // Before the next queued message starts, so the check knows which turn it's for.
        if ($code === 0 && $conversation instanceof Project) {
            CheckPreviewErrors::afterTurn($project);
            CheckRequirementsKept::afterTurn($project);
            AbuseCheck::afterTurn($project);
            AutoDeploy::afterTurn($project);
        }

        // Before it goes idle, so the sidebar holds its notification until the outcome is known (PRJ-011).
        if ($conversation instanceof Project || $conversation instanceof Task) {
            CheckTurnOutcome::afterTurn($conversation);
        }

        // What the agent answered about the review threads it was handed becomes draft replies, before the push
        // that carries its fixes (GIT-031).
        if ($conversation instanceof Task && $conversation->isPullRequest() && filled($conversation->pull_request_review_batch)) {
            app(PullRequestReviews::class)->collect($conversation);
        }

        // A pull request's task sends the agent's work to the pull request (GIT-014).
        if ($code === 0 && $conversation instanceof Task && $conversation->isPullRequest() && $conversation->pull_request_push && ! $conversation->pull_request_fork && $conversation->pull_request_state === null) {
            SyncPullRequestTask::start($conversation, TaskSyncStatus::Pushing);
        }

        // The backup and the icon work in the sandbox: it stays awake from the run into them (SBX-014).
        HoldSandboxAwake::reserve($project->sandbox()->first(), BackupProject::class);
        HoldSandboxAwake::reserve($project->sandbox()->first(), UpdateProjectIcon::class);

        app(AgentQueue::class)->finished($conversation, succeeded: $code === 0);

        BackupProject::dispatch($project);
        ChargeAiCredits::afterRun($project->organization);

        if ($project->icon_path === null) {
            ProjectIcons::markDrawing($project);
        }

        UpdateProjectIcon::dispatch($project);
    }

    /**
     * Say why the run failed. When the explanation is the generic one (the error matched no known cause, see
     * unmatched()), Jev gets a look at the error and may replace it with a known cause's message (AGT-010).
     */
    protected function sayFailure(Conversation $conversation, string $explanation): void
    {
        $error = $this->unmatchedError;
        $this->unmatchedError = null;

        $this->say($conversation, MessageRole::Assistant, $explanation);

        if ($error === null || ! ($conversation instanceof Project || $conversation instanceof Task)) {
            return;
        }

        $message = $conversation->messages()->reorder()->latest('id')->first();

        if ($message !== null && $message->role === MessageRole::Assistant && $message->content === $explanation) {
            ExplainAgentFailure::afterFailure($conversation, $message, $error, static::class);
        }
    }

    /**
     * The generic $explanation for an $error that matched no known cause, noted so sayFailure() asks Jev about it.
     */
    protected function unmatched(string $error, string $explanation): string
    {
        $this->unmatchedError = $error;

        return $explanation;
    }

    /**
     * What to tell the user when Jev finds a failure's cause (AGT-010); null keeps the generic message. Harnesses
     * with their own wording for a cause override this.
     */
    public function failureMessage(Conversation $conversation, AgentFailure $failure): ?string
    {
        return $failure === AgentFailure::Other ? null : self::genericFailureMessage($failure);
    }

    /**
     * Each cause's message for any harness.
     */
    protected static function genericFailureMessage(AgentFailure $failure): string
    {
        return match ($failure) {
            AgentFailure::BadKey => 'Your AI provider rejected the key. Reconnect it in Settings → AI.',
            AgentFailure::OutOfCredits => 'Your AI account is out of credits. Top it up and try again.',
            AgentFailure::ModelUnavailable => "The AI model isn't available on your account. Ask an admin to change SANDBOX_MODEL_* in .env.",
            AgentFailure::RateLimited => 'Your AI provider is busy or limiting requests right now. Try again in a minute.',
            AgentFailure::ContextTooLong => 'The conversation got too long for the AI model. Start a new task for your next change.',
            AgentFailure::Network => "The agent couldn't reach your AI provider. Try again in a minute.",
            AgentFailure::Other => 'The agent stopped unexpectedly.',
        };
    }

    /**
     * Turn the tail of the agent's stderr into something the user can act on.
     */
    protected function explainExit(string $stderr): string
    {
        return match (true) {
            Str::contains($stderr, ['401', 'Unauthorized', 'invalid x-api-key', 'invalid_api_key', 'No auth credentials'], ignoreCase: true) => self::genericFailureMessage(AgentFailure::BadKey),
            Str::contains($stderr, ['402', 'insufficient', 'credits'], ignoreCase: true) => self::genericFailureMessage(AgentFailure::OutOfCredits),
            Str::contains($stderr, ['ModelNotFound', 'model not found', 'not a valid model'], ignoreCase: true) => self::genericFailureMessage(AgentFailure::ModelUnavailable),
            default => $this->unmatched($stderr, 'The agent stopped unexpectedly.'.(($line = $this->errorLine($stderr)) !== null ? ' Error: '.Str::limit($line, 200) : '')),
        };
    }

    /**
     * The most useful line of a crash: the first that names an error, skipping
     * runtime banners like "Bun v1.3.14 (Linux arm64)".
     */
    protected function errorLine(string $stderr): ?string
    {
        $lines = collect(explode("\n", $stderr))
            ->map(fn (string $line) => trim($line))
            ->reject(fn (string $line) => $line === '' || preg_match('/^(Bun|Node\.js) v\d/', $line));

        return $lines->first(fn (string $line) => Str::contains($line, ['error', 'Error', 'EACCES', 'ENOENT', 'denied', 'panic']))
            ?? $lines->last();
    }
}
