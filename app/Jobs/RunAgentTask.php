<?php

namespace App\Jobs;

use App\Enums\MessageRole;
use App\Enums\ProjectStatus;
use App\Models\Message;
use App\Models\Project;
use App\Models\Sandbox;
use App\Sandbox\Agents\AgentQueue;
use App\Sandbox\Agents\AgentRunner;
use App\Sandbox\Agents\Conversation;
use App\Sandbox\SandboxException;
use App\Sandbox\SandboxMover;
use App\Sandbox\SandboxProvider;
use App\Sandbox\SandboxUpdater;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\DeleteWhenMissingModels;
use Throwable;

#[DeleteWhenMissingModels]
class RunAgentTask implements ShouldQueue
{
    use Queueable;

    /** Room to update an outdated sandbox before the run starts. */
    public int $timeout = 900;

    /**
     * Create a new job instance.
     */
    public function __construct(public Project $project, public Message $message)
    {
        // Its own workers, so a chat never waits behind a task's copy or other long jobs.
        $this->onQueue(config('queue.agents'));
    }

    /**
     * Mark the message's conversation (the main chat or its task) busy, copy in the sandbox's changed tool files (so the
     * agent has the current guides and tools) unless another of the project's agents is running in it, and hand the message to the agent.
     */
    public function handle(AgentRunner $agent, SandboxUpdater $updater): void
    {
        $conversation = $this->message->conversation();

        // Queued before the project was kept on its computer, or its task became a worktree's (WT-007, WT-009).
        if (AgentQueue::refusal($conversation) !== null) {
            $conversation->update(['status' => ProjectStatus::Idle]);

            return;
        }

        // Handed out again after a deploy cut the last attempt off (ADMIN-010): an agent it started carries on, and one
        // that already answered is done; only a run that never started starts now.
        if ($this->attempts() > 1 && $this->alreadyStarted($conversation)) {
            WatchAgentRun::later($this->project, $this->message);

            return;
        }

        // Whatever it did in a sandbox being moved would miss the new one: the move runs it once it's over.
        if (($sandbox = $conversation->agentSandbox()) && ($move = SandboxMover::moving($sandbox)) && app(SandboxMover::class)->defer($move, $this->message)) {
            return;
        }
        $conversation->update(['status' => ProjectStatus::Working]);

        // However quiet the run, its sandbox doesn't sleep under it, from its tools going in until it ends (SBX-014).
        $conversation->agentSandbox()?->hold(self::hold($conversation), Sandbox::RUN_SECONDS);

        try {
            // Only tool files go in here (seconds): a new sandbox waits until nobody's using it (SBX-002). A task's copy
            // gets them too, since nothing else updates it once it's made.
            $sandbox = $conversation->agentSandbox();

            if ($sandbox?->task_id !== null) {
                $updater->updateTools($sandbox);
            } elseif (! $this->project->mainSandboxBusy(except: $conversation) && $updater->updateIfOutdated($this->project, rebuild: false)) {
                $this->project->unsetRelation('sandbox');
            }
        } catch (SandboxException $e) {
            // Run in the sandbox as it is; the agent reports it if it can't.
            report($e);
        }

        $agent->start($this->project, $this->message);

        // In case the run's end never arrives.
        WatchAgentRun::later($this->project, $this->message);
    }

    /**
     * Whether an earlier attempt already started the agent on this message: it's still running, or it answered.
     */
    protected function alreadyStarted(Conversation $conversation): bool
    {
        if ($conversation->messages()->where('id', '>', $this->message->id)->where('role', MessageRole::Assistant)->exists()) {
            return true;
        }

        $sandbox = $conversation->agentSandbox();

        try {
            return $sandbox?->external_id !== null && WatchAgentRun::running(app(SandboxProvider::class), $conversation, $sandbox);
        } catch (SandboxException) {
            return false;
        }
    }

    /**
     * What an agent run holds its sandbox awake under: one per chat, since a task without its own copy runs in Main's.
     */
    public static function hold(Conversation $conversation): string
    {
        return 'run:'.$conversation->runKey();
    }

    /**
     * Never leave the chat stuck on "Thinking…" if the job itself crashes.
     */
    public function failed(?Throwable $exception): void
    {
        $conversation = $this->message->conversation();

        $conversation->messages()->create([
            'role' => MessageRole::Assistant,
            'content' => "The agent couldn't start. Please try again.",
        ]);
        app(AgentQueue::class)->finished($conversation);
    }
}
