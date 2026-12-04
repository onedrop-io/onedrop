<?php

namespace App\Models;

use App\Concerns\BroadcastsProjectChanges;
use App\Enums\AgentHarness;
use App\Enums\AgentProvider;
use App\Enums\MessageRole;
use App\Enums\ProjectStatus;
use App\Enums\SandboxStatus;
use App\Enums\TaskStage;
use App\Enums\TaskStart;
use App\Enums\TaskSyncStatus;
use App\Enums\TurnOutcome;
use App\Jobs\DestroySandbox;
use App\Sandbox\Agents\Conversation;
use App\Sandbox\Agents\PlainActivity;
use Database\Factories\TaskFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * A piece of work in a project with its own agent and chat, shown as a card on the project's board
 * (TASK-001, TASK-002). It runs alongside the main chat and other tasks, in the same sandbox.
 *
 * @property int $id
 * @property int $project_id
 * @property string $title
 * @property string|null $description
 * @property TaskStage $stage
 * @property int $position
 * @property ProjectStatus $status
 * @property string|null $agent_session_id
 * @property AgentHarness|null $agent_harness Its own agent, model and reasoning level (TASK-007), copied from the project's when it's made.
 * @property AgentProvider|null $agent_provider
 * @property string|null $agent_model
 * @property string|null $agent_variant
 * @property bool $agent_auto
 * @property int|null $sign_in_retry_message_id
 * @property string|null $events_token_hash
 * @property string|null $base_commit
 * @property TaskSyncStatus|null $sync_status
 * @property string|null $sync_error
 * @property Carbon|null $applied_at
 * @property Carbon|null $read_at
 * @property TurnOutcome|null $turn_outcome
 * @property int|null $pull_request_number The GitHub pull request it was checked out from (GIT-014).
 * @property string|null $pull_request_branch The pull request's own branch, which the task's copy works on and pushes to.
 * @property string|null $pull_request_base
 * @property bool $pull_request_fork Its branch is in a fork, so it can't be pushed to.
 * @property bool $pull_request_push Push the agent's work to the pull request after each turn.
 * @property bool $pull_request_address_reviews Hand new review comments to the agent by themselves (GIT-031).
 * @property int $pull_request_review_rounds Review comments handed over by themselves in a row (GIT-031).
 * @property array<string, array{thread_id: string, comment_id: int, path: ?string, line: ?int}>|null $pull_request_review_batch Review threads handed to the agent and not yet answered, by the key the agent knows them by (GIT-031).
 * @property int|null $pull_request_open_threads Its pull request's review threads waiting on someone, as last seen (GIT-031).
 * @property bool $pull_request_autofix Send failed checks to the agent after each push (GIT-015).
 * @property int $pull_request_fix_attempts Fixes sent in a row without the checks passing.
 * @property string|null $pull_request_head_sha The newest commit pushed or checked out, whose checks are watched.
 * @property string|null $pull_request_checks Those checks as last seen: pending, success or failure.
 * @property string|null $pull_request_state merged or closed once GitHub says so, after which it's moved to Done once (GIT-023).
 * @property string|null $preview_key The pull request's preview link's key (GIT-027); a new one stops the old link.
 * @property int|null $preview_deployment_id Its GitHub Deployment (GIT-028), for preview_deployment_sha.
 * @property string|null $preview_deployment_sha
 * @property int|null $preview_comment_id The pull request comment kept up to date with the preview (GIT-028).
 * @property string|null $preview_error Why GitHub last refused the Deployment or comment.
 * @property array{title: string, body: string, url: string}|null $pull_request_draft A pull request being opened from the task (GIT-024): its pushed branch's text and GitHub link.
 * @property TaskStart|null $start_from Where its copy of the app starts (TASK-005); null, from before, is Main.
 * @property string|null $start_branch The remote branch the task's copy checks out; null is the remote's default branch.
 * @property int|null $start_task_id The task whose copy it copies.
 * @property string|null $branch The branch its copy works on, once it has one.
 * @property string|null $last_reply_at From withLastReply().
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['title', 'description', 'stage', 'position', 'status', 'agent_session_id', 'agent_harness', 'agent_provider', 'agent_model', 'agent_variant', 'agent_auto', 'sign_in_retry_message_id', 'events_token_hash', 'base_commit', 'sync_status', 'sync_error', 'applied_at', 'read_at', 'turn_outcome', 'pull_request_number', 'pull_request_branch', 'pull_request_base', 'pull_request_fork', 'pull_request_push', 'pull_request_autofix', 'pull_request_fix_attempts', 'pull_request_address_reviews', 'pull_request_review_rounds', 'pull_request_review_batch', 'pull_request_open_threads', 'pull_request_head_sha', 'pull_request_checks', 'pull_request_state', 'pull_request_draft', 'preview_key', 'preview_deployment_id', 'preview_deployment_sha', 'preview_comment_id', 'preview_error', 'start_from', 'start_branch', 'start_task_id', 'branch'])]
#[Hidden(['events_token_hash', 'preview_key'])]
class Task extends Model implements Conversation
{
    use BroadcastsProjectChanges;

    /** @use HasFactory<TaskFactory> */
    use HasFactory;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = ['stage' => 'todo', 'status' => 'idle', 'position' => 0, 'pull_request_fork' => false, 'pull_request_push' => true, 'pull_request_autofix' => false, 'pull_request_fix_attempts' => 0, 'pull_request_address_reviews' => false, 'pull_request_review_rounds' => 0];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'stage' => TaskStage::class,
            'status' => ProjectStatus::class,
            'agent_harness' => AgentHarness::class,
            'agent_provider' => AgentProvider::class,
            'agent_auto' => 'boolean',
            'position' => 'integer',
            'sync_status' => TaskSyncStatus::class,
            'applied_at' => 'datetime',
            'read_at' => 'datetime',
            'turn_outcome' => TurnOutcome::class,
            'pull_request_number' => 'integer',
            'pull_request_fork' => 'boolean',
            'pull_request_push' => 'boolean',
            'pull_request_autofix' => 'boolean',
            'pull_request_fix_attempts' => 'integer',
            'pull_request_address_reviews' => 'boolean',
            'pull_request_review_rounds' => 'integer',
            'pull_request_review_batch' => 'array',
            'pull_request_open_threads' => 'integer',
            'pull_request_draft' => 'array',
            'preview_deployment_id' => 'integer',
            'preview_comment_id' => 'integer',
            'start_from' => TaskStart::class,
            'start_task_id' => 'integer',
        ];
    }

    /**
     * Remove the chat one message at a time, so attachments' files go too (the database cascade alone would leave them),
     * and the task's copy of the app.
     */
    protected static function booted(): void
    {
        // A new task starts on the agent and model Main uses (TASK-007), unless it was given its own.
        static::creating(function (self $task) {
            if ($task->agent_harness === null && $task->agent_provider === null) {
                $task->fill($task->project->only(['agent_harness', 'agent_provider', 'agent_model', 'agent_variant', 'agent_auto']));
            }
        });

        static::deleting(function (self $task) {
            $task->hasMany(Message::class)->get()->each->delete();
            $task->destroyCopy();
        });
    }

    /**
     * A short title from the first thing the user asked.
     */
    public static function titleFromPrompt(string $prompt): string
    {
        $title = Str::of($prompt)->squish()->words(8, '')->rtrim('.,!?;:')->toString();

        return Str::limit(Str::ucfirst($title), 80, '') ?: 'New task';
    }

    /**
     * The project the task belongs to.
     *
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function ownerProject(): Project
    {
        return $this->project;
    }

    /**
     * Its own choice (TASK-007); the project's for a task made without one, which only a project that had none could do.
     */
    public function agentChoice(): Project|self
    {
        return $this->agent_harness !== null || $this->agent_provider !== null ? $this : $this->project;
    }

    /**
     * The task's own copy of the project's sandbox (TASK-003), if it has one.
     *
     * @return HasOne<Sandbox, $this>
     */
    public function sandbox(): HasOne
    {
        return $this->hasOne(Sandbox::class);
    }

    /**
     * The task whose copy this one's starts from (TASK-005).
     *
     * @return BelongsTo<Task, $this>
     */
    public function startTask(): BelongsTo
    {
        return $this->belongsTo(Task::class, 'start_task_id');
    }

    /**
     * Where its next copy of the app comes from. After its work was applied, Main has it, so Main again (TASK-003). A
     * pull request's task is checked out from its pull request instead (GIT-014).
     */
    public function startsFrom(): TaskStart
    {
        return $this->applied_at === null && $this->start_from !== null ? $this->start_from : TaskStart::Main;
    }

    /**
     * Another open task of the project working on $branch (its copy's, or its pull request's), so a new task gets a
     * branch of its own off it rather than two copies pushing to one branch (TASK-005).
     */
    public static function usingBranch(Project $project, string $branch, ?int $except = null): ?self
    {
        return $project->tasks()
            ->where('stage', '!=', TaskStage::Done)
            ->whereNull('pull_request_state')
            ->when($except, fn (Builder $query) => $query->whereKeyNot($except))
            ->where(fn (Builder $query) => $query->where('branch', $branch)->orWhere('pull_request_branch', $branch))
            ->first();
    }

    /**
     * The task's own copy when tasks get one, otherwise the project's main sandbox (TASK-001).
     */
    public function agentSandbox(): ?Sandbox
    {
        return self::getsCopies() ? $this->sandbox()->first() : $this->project->sandbox()->first();
    }

    /**
     * Whether the task was checked out from a pull request (GIT-014).
     */
    public function isPullRequest(): bool
    {
        return $this->pull_request_number !== null;
    }

    /**
     * Whether its work was pushed to a branch for a pull request that GitHub doesn't have yet (GIT-024).
     */
    public function isOpeningPullRequest(): bool
    {
        return $this->pull_request_number === null && $this->pull_request_branch !== null;
    }

    /**
     * Whether tasks get their own copy of the app (config sandbox.task_copies).
     */
    public static function getsCopies(): bool
    {
        return (bool) config('sandbox.task_copies');
    }

    /**
     * Whether the task's next run needs a copy of the app made first: it gets one, and has none that works
     * (none yet, none since it was applied, or the last one failed to start).
     */
    public function needsCopy(): bool
    {
        return self::getsCopies() && ! $this->sandbox()->where('status', '!=', SandboxStatus::Failed)->exists();
    }

    /**
     * Delete the task's copy of the app, if it has one: its record now, the sandbox itself in the background.
     */
    public function destroyCopy(): void
    {
        $sandbox = $this->sandbox()->first();

        if ($sandbox?->external_id) {
            DestroySandbox::dispatch($sandbox->external_id, $sandbox->provider);
        }

        $sandbox?->delete();
    }

    /**
     * @return HasMany<Message, $this>
     */
    /**
     * What its agent said about the review threads it was handed (GIT-031).
     *
     * @return HasMany<ReviewReply, $this>
     */
    public function reviewReplies(): HasMany
    {
        return $this->hasMany(ReviewReply::class);
    }

    public function messages(): HasMany
    {
        return $this->hasMany(Message::class)->where('queued', false)->orderBy('id');
    }

    /**
     * Adds `last_reply_at`: when the task's agent last replied, for its unread dot (PRJ-008).
     *
     * @param  Builder<Task>  $query
     */
    public function scopeWithLastReply(Builder $query): void
    {
        $query->withMax(['messages as last_reply_at' => fn (Builder $query) => $query->where('role', MessageRole::Assistant)], 'created_at');
    }

    /**
     * @return HasMany<Message, $this>
     */
    public function queuedMessages(): HasMany
    {
        return $this->hasMany(Message::class)->where('queued', true)->orderBy('id');
    }

    public function runKey(): string
    {
        return "task-{$this->id}";
    }

    public function issueEventsToken(): string
    {
        $token = Str::random(48);
        $this->update(['events_token_hash' => hash('sha256', $token)]);

        return $token;
    }

    /**
     * Whether the given token is the secret of this task's current run.
     */
    public function acceptsEventsToken(?string $token): bool
    {
        return $token !== null && $this->events_token_hash !== null
            && hash_equals($this->events_token_hash, hash('sha256', $token));
    }

    /**
     * Whether the task's agent is running.
     */
    public function isWorking(): bool
    {
        return $this->status === ProjectStatus::Working;
    }

    /**
     * The agent's latest step in its current run, in plain words (PlainActivity), or null before its first one.
     */
    public function currentActivity(): ?string
    {
        $lastPromptId = $this->messages()->reorder()->where('role', MessageRole::User)->max('id') ?? 0;

        return PlainActivity::describe($this->messages()->reorder()
            ->where('role', MessageRole::Activity)
            ->where('id', '>', $lastPromptId)
            ->latest('id')
            ->value('content'));
    }
}
