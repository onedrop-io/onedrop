<?php

namespace App\Sandbox\Agents;

use App\Enums\AgentHarness;
use App\Enums\AgentProvider;
use App\Enums\MessageRole;
use App\Enums\SandboxStatus;
use App\Models\Attachment;
use App\Models\McpServer;
use App\Models\Message;
use App\Models\Project;
use App\Models\Sandbox;
use App\Models\Task;
use App\Sandbox\GitOrigin;
use App\Sandbox\OrganizationSecrets;
use App\Sandbox\Publishing\PublishingSummary;
use App\Sandbox\SandboxCallback;
use App\Sandbox\SandboxException;
use App\Sandbox\SandboxProvider;
use App\Sandbox\SandboxSkills;
use App\Sandbox\WorkspaceBrowser;
use App\Sandbox\WorkspaceFiles;
use Illuminate\Support\Number;

/**
 * Runs a coding agent inside the project's sandbox. A forwarder in the sandbox
 * (docker/sandbox/forwarder.mjs) streams its JSON events back to
 * SandboxEventController; runners only start it and return.
 */
abstract class SandboxAgentRunner implements AgentRunner
{
    /** Where a message's attachments go in the workspace (followed by /{message id}/{file name}). */
    public const ATTACHMENTS_DIR = '.onedrop/attachments';

    public function __construct(protected SandboxProvider $provider, protected ModelCatalog $catalog, protected WorkspaceFiles $files) {}

    public function stop(Conversation $conversation): void
    {
        $sandbox = $conversation->agentSandbox();

        if (! $sandbox?->external_id) {
            return;
        }

        // Anything the stopped run still sends is rejected from now on.
        $conversation->issueEventsToken();

        try {
            // Only this conversation's run: the project's other chats keep working.
            $this->provider->exec($sandbox->external_id, ['/opt/onedrop/stop-agent', $conversation->runKey()]);
        } catch (SandboxException) {
            // The sandbox is gone or unreachable; there's nothing left to stop.
        }
    }

    /**
     * Put the message's attachments in the workspace, where the agent can look at them and move them into the app.
     *
     * @return array<string, Attachment> absolute sandbox path => attachment
     *
     * @throws SandboxException
     */
    protected function copyAttachments(Sandbox $sandbox, Message $message): array
    {
        $attached = [];
        $names = [];

        foreach ($message->attachments as $attachment) {
            $name = $this->fileName($attachment->name, $names);
            $names[] = $name;
            $path = self::ATTACHMENTS_DIR."/{$message->id}/{$name}";

            $this->files->upload($sandbox, $path, $attachment->contents());
            $attached[WorkspaceFiles::ROOT.'/'.$path] = $attachment;
        }

        return $attached;
    }

    /**
     * A safe file name for the sandbox that isn't taken yet ("logo.png", then "logo-2.png").
     *
     * @param  list<string>  $taken
     */
    protected function fileName(string $name, array $taken): string
    {
        $safe = trim((string) preg_replace('/[^A-Za-z0-9._-]+/', '-', $name), '.-') ?: 'file';
        $base = pathinfo($safe, PATHINFO_FILENAME);
        $extension = pathinfo($safe, PATHINFO_EXTENSION);
        $candidate = $safe;

        for ($n = 2; in_array($candidate, $taken, true); $n++) {
            $candidate = $base."-{$n}".($extension !== '' ? ".{$extension}" : '');
        }

        return $candidate;
    }

    /**
     * The user's text (or $text in its place, e.g. a command's details), plus where their attachments are in the workspace.
     *
     * @param  array<string, Attachment>  $attached
     */
    protected function prompt(Message $message, array $attached, ?string $text = null): string
    {
        return $this->withBrowserNote($message, $this->withDecisionNote($message, $this->withAgentContext($message, $this->withAttachments($message, $attached, $text))));
    }

    /**
     * Notes that came with the message for the agent only, not shown in the chat (e.g. what each mark on a
     * marked-up picture of the preview points at, AGT-013).
     */
    protected function withAgentContext(Message $message, string $prompt): string
    {
        $context = $message->meta['agent_context'] ?? null;

        return is_string($context) && $context !== '' ? "{$prompt}\n\n{$context}" : $prompt;
    }

    /**
     * When the user confirmed the message changes an earlier decision (REQ-003), tell the agent it's on purpose,
     * so it rewrites that decision instead of pushing back or keeping both.
     */
    protected function withDecisionNote(Message $message, string $prompt): string
    {
        $decision = $message->meta['changes_decision'] ?? null;

        if (! is_string($decision) || $decision === '') {
            return $prompt;
        }

        return "{$prompt}\n\n(The user confirmed this message intentionally changes an earlier decision in .onedrop/REQ.md: \"{$decision}\". Make the change, and rewrite that decision with today's date and the new reason.)";
    }

    /**
     * @param  array<string, Attachment>  $attached
     */
    protected function withAttachments(Message $message, array $attached, ?string $text = null): string
    {
        $text ??= $message->content;

        if ($attached === []) {
            return $text;
        }

        $list = collect($attached)
            ->map(fn (Attachment $attachment, string $path) => "- {$path} ({$attachment->mime_type}, ".Number::fileSize($attachment->size).')')
            ->implode("\n");

        $text = $text !== '' ? $text : '(No message, just the attached files.)';

        return "{$text}\n\n---\nAttached files (see \"Attachments\" in your instructions):\n{$list}";
    }

    /**
     * While the user has a test's page open in the Browser tab (TEST-005), tell the agent: "this" in their message
     * is probably on that page.
     */
    protected function withBrowserNote(Message $message, string $prompt): string
    {
        $sandbox = $message->conversation()->agentSandbox();
        $note = $sandbox ? WorkspaceBrowser::agentNote($sandbox) : null;

        return $note ? "{$prompt}\n\n{$note}" : $prompt;
    }

    /**
     * The selection to use when the message has images: the chosen model if it can see them, otherwise
     * a vision model from the same provider for this message; null when none can. The chat says which.
     *
     * @param  array{provider: AgentProvider, model: string, variant: string|null}  $selection
     * @return array{provider: AgentProvider, model: string, variant: string|null}|null
     */
    protected function selectionForImages(Project $project, Conversation $conversation, array $selection): ?array
    {
        $vision = $this->catalog->visionSelection($selection, $project->user);

        if ($vision === $selection) {
            return $selection;
        }

        $current = $this->catalog->describe($selection)['name'];

        if ($vision === null) {
            $conversation->messages()->create(['role' => MessageRole::Activity, 'content' => "{$current} can't see images, so I'm working from your text"]);

            return null;
        }

        $conversation->messages()->create(['role' => MessageRole::Activity, 'content' => 'Looking at your images with '.$this->catalog->describe($vision)['name']]);

        return $vision;
    }

    /**
     * Tell the user why nothing will happen, then move on to the next queued message.
     */
    protected function fail(Conversation $conversation, string $reason): void
    {
        $conversation->messages()->create(['role' => MessageRole::Assistant, 'content' => $reason]);

        app(AgentQueue::class)->finished($conversation);
    }

    /**
     * Why the sandbox can't take a run right now, if it can't.
     */
    protected function sandboxProblem(?Sandbox $sandbox): ?string
    {
        if ($sandbox?->status === SandboxStatus::Running && $sandbox->external_id !== null) {
            return null;
        }

        return $sandbox?->project?->isComputer()
            ? "Your computer isn't running, so I can't use it right now."
            : "Your app's sandbox isn't running, so I can't work on it right now.";
    }

    /**
     * Put the project's skills in place, then start the forwarder with the run's environment, plus where to send events and which run it is,
     * so the conversation's events come back to it and stopping it leaves other runs alone. Whether the agent
     * keeps the project's requirements (REQ-001) goes along too.
     *
     * @param  array<string, string>  $env
     */
    protected function launch(Conversation $conversation, Sandbox $sandbox, array $env): void
    {
        $route = $conversation instanceof Task
            ? route('sandbox-events.tasks.store', [$sandbox, $conversation], absolute: false)
            : route('sandbox-events.store', $sandbox, absolute: false);

        // A sandbox that can't reach the app would leave the chat waiting forever (SBX-015).
        $callback = app(SandboxCallback::class);

        if ($problem = $callback->problem($sandbox->provider)) {
            $this->fail($conversation, $problem);

            return;
        }

        try {
            // So its file watcher, Drive and `ask` reach the app too, if the tunnel changed while it slept.
            $callback->announce($sandbox);
        } catch (SandboxException $e) {
            report($e);
        }

        $env = [
            // A run on AI credits for the task's agent (GIT-029) starts a conversation of its own.
            'APP_SESSION_ID' => $conversation->agent_session_id ?? '',
            ...$env,
            'APP_EVENTS_URL' => $callback->url($sandbox->provider).$route,
            'APP_EVENTS_TOKEN' => $conversation->issueEventsToken(),
            'APP_RUN' => $conversation->runKey(),
            'APP_REQUIREMENTS' => $conversation->ownerProject()->track_requirements && ! $conversation->ownerProject()->isComputer() ? '1' : '',
            // On a computer the agent works the desktop for its owner, not on an app (CMP-002).
            'APP_MODE' => $conversation->ownerProject()->isComputer() ? 'computer' : 'app',
            // Main commits each turn unless the project leaves its changes for the user (SCM-003); a task's own copy
            // always does, since its branch only reaches Main through Apply to Main.
            'APP_COMMIT_TURNS' => $sandbox->task_id === null && ! $conversation->ownerProject()->commit_turns ? '0' : '1',
            // What OneDrop can publish this project to, so the agent steers deploy questions there (PUB-004).
            'APP_PUBLISHING' => $conversation->ownerProject()->isComputer() ? '' : app(PublishingSummary::class)->json($conversation->ownerProject()),
            // The owner's MCP servers (AGT-021), reached through OneDrop with the events token.
            'APP_MCP' => $this->mcpServers($conversation->ownerProject(), $sandbox, $callback->url($sandbox->provider)),
        ];

        try {
            // The organization's secrets (SECRET-003), so the agent has the latest.
            app(OrganizationSecrets::class)->sync($sandbox);
        } catch (SandboxException $e) {
            report($e);
        }

        // `origin`, so the agent can fetch and check out the remote's branches and pull requests (GIT-021).
        app(GitOrigin::class)->syncQuietly($sandbox);

        app(SandboxSkills::class)->install($sandbox, $conversation->ownerProject(), $env['APP_AGENT'] ?? AgentHarness::OpenCode->value);

        try {
            $result = $this->provider->exec($sandbox->external_id, ['node', '/opt/onedrop/forwarder.mjs'], $env, detach: true);
        } catch (SandboxException $e) {
            $this->fail($conversation, $e->getMessage());

            return;
        }

        if (! $result->successful()) {
            $this->fail($conversation, "Couldn't start the agent: ".(strtok(trim($result->errorOutput), "\n") ?: 'unknown error'));
        }
    }

    /**
     * The project owner's connected MCP servers (AGT-021), as JSON for the forwarder: each one's name for the agent's
     * tools and the proxy address that reaches it. No sign-in or key: the proxy adds them.
     */
    protected function mcpServers(Project $project, Sandbox $sandbox, string $base): string
    {
        $servers = McpServer::query()->usableIn($project)->orderBy('slug')->get()
            ->map(fn (McpServer $server) => [
                'name' => $server->slug,
                'url' => $base.route('sandbox-mcp.proxy', [$sandbox, $server], absolute: false),
            ]);

        return $servers->isEmpty() ? '' : $servers->toJson(JSON_UNESCAPED_SLASHES);
    }
}
