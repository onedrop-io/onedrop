<?php

namespace App\Sandbox\Agents;

use App\Enums\MessageRole;
use App\Enums\ProjectStatus;
use App\Enums\SandboxMovePhase;
use App\Enums\SandboxStatus;
use App\Enums\TaskStage;
use App\Enums\TaskSyncStatus;
use App\Jobs\BackupProject;
use App\Jobs\ForkTaskSandbox;
use App\Jobs\MoveProjectSandbox;
use App\Jobs\RunAgentTask;
use App\Jobs\UpdateProjectIcon;
use App\Models\Attachment;
use App\Models\Message;
use App\Models\SandboxMove;
use App\Models\Task;
use App\Sandbox\ProjectIcons;
use Closure;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;

/**
 * One agent run at a time per conversation (a project's main chat or one of its tasks; the conversations
 * themselves run in parallel). Messages sent while it works wait in a queue and start automatically,
 * in order, when the run finishes.
 */
class AgentQueue
{
    /** A queued message's meta key: it waits for someone to come to its conversation, not for a run to finish. */
    public const WAITS_FOR_VISIT = 'waits_for_visit';

    public function __construct(protected AgentRunner $runner) {}

    /**
     * Queue the platform's own message for when someone's next in the conversation (GIT-014): opens it, or sends a
     * message, which then waits behind it. Nothing runs meanwhile. Only one waits at a time.
     *
     * @param  array<string, mixed>  $meta
     */
    public function later(Conversation $conversation, string $content, array $meta = []): Message
    {
        // One is enough: it brings the copy up to date with everything merged meanwhile.
        $waiting = $conversation->queuedMessages()->get()->first(fn (Message $message) => $message->meta[self::WAITS_FOR_VISIT] ?? false);

        if ($waiting !== null) {
            return $waiting;
        }

        return $conversation->queuedMessages()->create([
            'role' => MessageRole::User,
            'content' => $content,
            'queued' => true,
            'meta' => [...$meta, self::WAITS_FOR_VISIT => true],
        ]);
    }

    /**
     * Someone's in the conversation: start a message left for then (later()), if the agent is free. Returns whether
     * one started.
     */
    public function startWaiting(Conversation $conversation): bool
    {
        // Checked on every ping of an open workspace: one query when nothing's waiting.
        if (! ($conversation->queuedMessages()->first()?->meta[self::WAITS_FOR_VISIT] ?? false)) {
            return false;
        }

        $waiting = DB::transaction(function () use ($conversation) {
            $next = $conversation->queuedMessages()->lockForUpdate()->first();

            if ($conversation->getAttribute('status') === ProjectStatus::Working || ! ($next?->meta[self::WAITS_FOR_VISIT] ?? false)) {
                return null;
            }

            $next->delete();

            return $next;
        });

        if ($waiting === null) {
            return false;
        }

        $meta = array_diff_key($waiting->meta, [self::WAITS_FOR_VISIT => true]);
        $this->run($conversation, $waiting->content, null, $meta === [] ? null : $meta);

        return true;
    }

    /**
     * Send a user message: run it now if the agent is free, otherwise queue it.
     * With $now, stop the current run and start this message instead (the queue stays), saying $nowNote in the chat
     * when given (why it was sent now). $meta is what was decided about the message as it was sent (see Message).
     *
     * @param  list<UploadedFile>  $attachments
     * @param  array<string, mixed>|null  $meta
     */
    public function send(Conversation $conversation, string $content, bool $now = false, array $attachments = [], ?array $meta = null, ?string $nowNote = null): Message
    {
        // Setting the app up after a merge, left for when someone came: it goes first (GIT-014).
        if ($this->startWaiting($conversation)) {
            $conversation->refresh();
        }

        if ($conversation->getAttribute('status') === ProjectStatus::Working) {
            // A pull request's task whose copy is still being made (GIT-014) has no run to stop yet.
            if (! $now || ($conversation instanceof Task && $conversation->sync_status === TaskSyncStatus::Forking)) {
                $message = $conversation->queuedMessages()->create([
                    'role' => MessageRole::User,
                    'content' => $content,
                    'queued' => true,
                    'meta' => $meta,
                ]);

                foreach ($attachments as $file) {
                    Attachment::store($message, $file);
                }

                return $message;
            }

            $this->interrupt($conversation);

            if ($nowNote !== null) {
                $conversation->messages()->create(['role' => MessageRole::Activity, 'content' => $nowNote]);
            }
        }

        return $this->run($conversation, $content, function (Message $message) use ($attachments) {
            foreach ($attachments as $file) {
                Attachment::store($message, $file);
            }
        }, $meta);
    }

    /**
     * The current run ended (finished, failed, or couldn't start): go idle, then start the next queued message.
     * A task whose turn $succeeded goes to Review on the board (TASK-002); a failed one stays In progress.
     */
    public function finished(Conversation $conversation, bool $succeeded = false): void
    {
        if ($succeeded && $conversation instanceof Task && $conversation->stage === TaskStage::InProgress) {
            $conversation->update(['stage' => TaskStage::Review, 'position' => $conversation->project->nextTaskPosition(TaskStage::Review)]);
        }

        $this->settleSteps($conversation, 'done');

        [$next, $attachments] = DB::transaction(function () use ($conversation) {
            $conversation->update(['status' => ProjectStatus::Idle]);

            // A move of its sandbox that waited for this turn to end goes ahead now (SBX-005).
            if ($sandbox = $conversation->agentSandbox()) {
                SandboxMove::query()->active()->where('sandbox_id', $sandbox->id)->where('phase', SandboxMovePhase::Starting)
                    ->each(fn (SandboxMove $move) => MoveProjectSandbox::dispatch($move)->afterCommit());
            }

            $next = $conversation->queuedMessages()->lockForUpdate()->first();
            $attachments = $next?->attachments()->get() ?? collect();

            // The attachments move to the message that runs, so detach them before deleting this one.
            $next?->attachments()->update(['message_id' => null]);
            $next?->delete();

            return [$next, $attachments];
        });

        if ($next) {
            $this->run($conversation, $next->content, fn (Message $message) => $message->attachments()->saveMany($attachments), $next->meta);
        } else {
            // It sleeps now unless someone's using it (SBX-014).
            $conversation->agentSandbox()?->release(RunAgentTask::hold($conversation));
        }
    }

    /**
     * Stop the current run and cancel the queue, returning the queued texts so the user can edit them.
     *
     * @return list<string>
     */
    public function stop(Conversation $conversation): array
    {
        $this->interrupt($conversation);

        $queued = $conversation->queuedMessages()->get();
        // One by one, so their attachments' files go too.
        $queued->each->delete();

        return array_values($queued->map(fn (Message $message) => $message->content)->all());
    }

    /**
     * Run the message whose Claude Code run failed because Claude wasn't signed in, now that the user has
     * signed in (AI-005), with an $activity line in the chat. False when there's none, or the agent is busy.
     */
    public function resumeAfterSignIn(Conversation $conversation, ?string $activity = 'Signed in to Claude, picking up where it left off'): bool
    {
        $messageId = $conversation->getAttribute('sign_in_retry_message_id');

        if ($messageId === null || $conversation->getAttribute('status') === ProjectStatus::Working) {
            return false;
        }

        $conversation->update(['sign_in_retry_message_id' => null]);
        $message = $conversation->messages()->where('role', MessageRole::User)->whereKey($messageId)->first();

        if (! $message) {
            return false;
        }

        $conversation->update(['status' => ProjectStatus::Working]);
        if ($activity !== null) {
            $conversation->messages()->create(['role' => MessageRole::Activity, 'content' => $activity]);
        }

        $this->start($conversation, $message);

        return true;
    }

    /**
     * End the current run without touching the queue.
     */
    protected function interrupt(Conversation $conversation): void
    {
        if ($conversation->getAttribute('status') !== ProjectStatus::Working) {
            return;
        }

        $this->runner->stop($conversation);
        $project = $conversation->ownerProject();

        // A computer or a Shell has no code to back up and no icon (CMP-001, DRIVE-006).
        if (! $project->isPersonal()) {
            // The forwarder commits the stopped turn's changes as it exits.
            BackupProject::dispatch($project)->delay(now()->addSeconds(15));

            // A stopped run sends no exit event, so pick up the app's icon (or draw one) here too (PRJ-007).
            if ($project->icon_path === null) {
                ProjectIcons::markDrawing($project);
            }
            UpdateProjectIcon::dispatch($project)->delay(now()->addSeconds(15));
        }

        $this->settleSteps($conversation, 'stopped');
        $conversation->messages()->create(['role' => MessageRole::Activity, 'content' => 'Stopped']);
        $conversation->update(['status' => ProjectStatus::Idle]);
        $conversation->agentSandbox()?->release(RunAgentTask::hold($conversation));
    }

    /**
     * The run is over: steps it never reported finishing stop showing as running, and the reply it was writing is
     * dropped (what it finished is already saved) (AGT-017).
     */
    protected function settleSteps(Conversation $conversation, string $status): void
    {
        app(AgentStream::class)->end($conversation);

        $conversation->messages()->reorder()
            ->where('role', MessageRole::Activity)
            ->where('meta->step->status', 'running')
            ->get()
            ->each(fn (Message $step) => $step->update(['meta' => [...$step->meta, 'step' => [...$step->meta['step'], 'status' => $status]]]));
    }

    /**
     * Add the message to the chat, attach its files ($attach), and start the agent on it. When Auto picked its
     * model (AGT-011), the chat says which.
     *
     * @param  (Closure(Message): mixed)|null  $attach
     * @param  array<string, mixed>|null  $meta
     */
    protected function run(Conversation $conversation, string $content, ?Closure $attach = null, ?array $meta = null): Message
    {
        // A new message replaces one waiting to run again after a Claude sign-in (AI-005).
        $conversation->update(['status' => ProjectStatus::Working, 'sign_in_retry_message_id' => null]);

        $message = $conversation->messages()->create(['role' => MessageRole::User, 'content' => $content, 'meta' => $meta]);

        if ($attach) {
            $attach($message);
        }

        if (is_string($meta['auto_note'] ?? null)) {
            $conversation->messages()->create(['role' => MessageRole::Activity, 'content' => $meta['auto_note']]);
        }

        $this->start($conversation, $message);

        return $message;
    }

    /**
     * Why OneDrop's agent can't run in this chat, or null when it can: a worktree's task only changes from its worktree
     * (WT-009), and a project kept on its computer never passes its code through OneDrop (WT-007).
     */
    public static function refusal(Conversation $conversation): ?string
    {
        if ($conversation instanceof Task && ($reason = $conversation->readOnlyReason()) !== null) {
            return $reason;
        }

        if (! $conversation->ownerProject()->local_only) {
            return null;
        }

        return __('This project is kept on its computer only, so OneDrop\'s agent doesn\'t run on it.');
    }

    /**
     * Start the agent on a message already in the chat (the conversation is marked working).
     */
    protected function start(Conversation $conversation, Message $message): void
    {
        // Nothing runs OneDrop's agent on work that lives on someone's computer (WT-007, WT-009), whatever started it.
        if (($refusal = self::refusal($conversation)) !== null) {
            $conversation->update(['status' => ProjectStatus::Idle]);
            $conversation->messages()->create(['role' => MessageRole::Activity, 'content' => $refusal]);

            return;
        }

        // A card starting (or going again) moves to In progress on the board (TASK-002).
        if ($conversation instanceof Task && $conversation->stage !== TaskStage::InProgress) {
            $conversation->update(['stage' => TaskStage::InProgress, 'position' => $conversation->project->nextTaskPosition(TaskStage::InProgress)]);
        }

        // A task's first run (or its first since it was applied) makes its own copy of the app first (TASK-003).
        if ($conversation instanceof Task && $conversation->needsCopy()) {
            $conversation->sandbox()->updateOrCreate([], ['provider' => $conversation->project->sandboxProvider(), 'status' => SandboxStatus::Creating, 'external_id' => null, 'error' => null]);

            Bus::chain([
                new ForkTaskSandbox($conversation),
                new RunAgentTask($conversation->ownerProject(), $message),
            ])->dispatch();

            return;
        }

        RunAgentTask::dispatch($conversation->ownerProject(), $message);
    }
}
