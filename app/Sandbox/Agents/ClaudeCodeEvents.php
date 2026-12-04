<?php

namespace App\Sandbox\Agents;

use App\Enums\AgentFailure;
use App\Enums\AgentHarness;
use App\Enums\AgentProvider;
use App\Enums\CredentialType;
use App\Enums\MessageRole;
use App\Enums\ProjectStatus;
use App\Sandbox\SandboxException;
use App\Sandbox\SandboxProvider;
use Illuminate\Support\Str;

/**
 * Turns Claude Code `claude -p --output-format stream-json` events (compacted by the forwarder)
 * into chat messages. Bumping Claude Code? Re-check these against its output.
 *
 * @see https://code.claude.com/docs/en/headless
 */
class ClaudeCodeEvents extends AgentEvents
{
    /** The chat line for a run going again after Claude rejected the login. */
    public const RETRYING_SIGN_IN = 'Claude turned down the sign-in, trying again';

    /**
     * {@inheritDoc}
     */
    public function apply(Conversation $conversation, array $event): void
    {
        $this->rememberSession($conversation, $event['session_id'] ?? null);

        match ($event['type'] ?? null) {
            'onedrop.start' => $conversation->update(['status' => ProjectStatus::Working]),
            'assistant' => $this->assistant($conversation, is_array($event['message'] ?? null) ? $event['message'] : []),
            'user' => $this->toolResults($conversation, is_array($event['message'] ?? null) ? $event['message'] : []),
            'onedrop.delta' => $this->streamed($conversation, $event),
            'onedrop.starting' => $this->starting($conversation, $event),
            'system' => match ($event['subtype'] ?? null) {
                'api_retry' => $this->say($conversation, MessageRole::Activity, 'Claude is busy, retrying'),
                // Its slash commands, for the chat's menu (AGT-016).
                'commands_changed' => app(AgentCommands::class)->remember($conversation->ownerProject(), AgentHarness::ClaudeCode, (array) ($event['commands'] ?? [])),
                default => null,
            },
            'result' => $this->result($conversation, $event),
            'onedrop.exit' => $this->finish($conversation, (int) ($event['code'] ?? 0), (string) ($event['stderr'] ?? ''), (bool) ($event['reported'] ?? false)),
            default => null,
        };
    }

    /**
     * A short, plain-language line for a tool call, e.g. "Editing src/App.tsx".
     *
     * @param  array<string, mixed>  $input
     */
    public function describeTool(string $tool, array $input): string
    {
        $path = Str::after((string) ($input['file_path'] ?? $input['notebook_path'] ?? $input['path'] ?? ''), '/workspace/');

        return match ($tool) {
            // A call still being written (AGT-019) may not have its file or command yet.
            'Write' => $path !== '' ? "Creating {$path}" : 'Writing a file',
            'Edit', 'MultiEdit', 'NotebookEdit' => $path !== '' ? "Editing {$path}" : 'Editing files',
            'Read' => $path !== '' ? "Reading {$path}" : 'Reading a file',
            'Bash' => isset($input['description']) || isset($input['command'])
                ? 'Running '.($input['description'] ?? '`'.Str::limit((string) $input['command'], 80).'`')
                : 'Writing a command',
            'Glob', 'Grep', 'LS' => 'Looking through the code',
            'TodoWrite' => 'Planning next steps',
            'WebFetch', 'WebSearch' => 'Looking things up',
            'Task', 'Agent' => 'Working on a subtask',
            default => "Using {$tool}",
        };
    }

    /**
     * What a tool call works on, shown when its step is expanded (AGT-017): the command, the file, or what it searched
     * for or looked up.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function toolDetail(string $tool, array $input): array
    {
        $path = Str::after((string) ($input['file_path'] ?? $input['notebook_path'] ?? $input['path'] ?? ''), '/workspace/');

        return [
            'command' => $tool === 'Bash' ? ($input['command'] ?? null) : null,
            'path' => $path !== '' ? $path : null,
            'query' => $input['pattern'] ?? $input['url'] ?? $input['query'] ?? null,
        ];
    }

    /**
     * One assistant message: its thinking, replies and tool calls, in order. Claude Code's
     * own error notices ("<synthetic>" messages) are skipped; the result event explains them.
     * A block streamed as it was written (AGT-017) carries the forwarder's id for it, `block`.
     *
     * @param  array<string, mixed>  $message
     */
    protected function assistant(Conversation $conversation, array $message): void
    {
        if (($message['model'] ?? null) === '<synthetic>') {
            return;
        }

        foreach ((array) ($message['content'] ?? []) as $block) {
            if (! is_array($block)) {
                continue;
            }

            $streamed = is_string($block['block'] ?? null) ? $block['block'] : null;
            $input = is_array($block['input'] ?? null) ? $block['input'] : [];
            $tool = (string) ($block['name'] ?? 'a tool');

            match ($block['type'] ?? null) {
                'thinking', 'redacted_thinking' => $this->think($conversation, (string) ($block['thinking'] ?? ''), $streamed),
                'text' => $this->say($conversation, MessageRole::Assistant, trim((string) ($block['text'] ?? '')), $streamed),
                'tool_use' => $this->step($conversation, McpToolLine::claude($conversation, $tool) ?? $this->describeTool($tool, $input), is_string($block['id'] ?? null) ? $block['id'] : null, 'running', $this->toolDetail($tool, $input)),
                default => null,
            };
        }
    }

    /**
     * Tool calls finishing (AGT-017): Claude Code sends their results back to the model as a user message. The
     * forwarder keeps a little of each output, and turns a file edit into a diff.
     *
     * @param  array<string, mixed>  $message
     */
    protected function toolResults(Conversation $conversation, array $message): void
    {
        foreach ((array) ($message['content'] ?? []) as $block) {
            if (! is_array($block) || ($block['type'] ?? null) !== 'tool_result' || ! is_string($block['tool_use_id'] ?? null)) {
                continue;
            }

            $failed = (bool) ($block['is_error'] ?? false);
            $output = is_string($block['content'] ?? null) ? $block['content'] : null;

            $this->finishStep($conversation, $block['tool_use_id'], $failed, [
                $failed ? 'error' : 'output' => $output,
                'diff' => $block['diff'] ?? null,
            ]);
        }
    }

    /**
     * The run's result: record what each model used (failed runs cost tokens too), then explain a failure.
     *
     * @param  array<string, mixed>  $event
     */
    protected function result(Conversation $conversation, array $event): void
    {
        foreach ((array) ($event['modelUsage'] ?? []) as $model => $usage) {
            if (! is_array($usage) || $model === '<synthetic>') {
                continue;
            }

            $this->recordUsage($conversation, AgentHarness::ClaudeCode, AgentProvider::Claude, (string) $model, $event['session_id'] ?? null, [
                'input' => (int) ($usage['inputTokens'] ?? 0),
                'output' => (int) ($usage['outputTokens'] ?? 0),
                'cache_read' => (int) ($usage['cacheReadInputTokens'] ?? 0),
                'cache_write' => (int) ($usage['cacheCreationInputTokens'] ?? 0),
            ], (float) ($usage['costUSD'] ?? 0));
        }

        if (! ($event['is_error'] ?? false)) {
            // A command that only shows something (e.g. /context, AGT-016) takes no turns: its output, sent as a
            // "<synthetic>" message, is the reply.
            if (($event['num_turns'] ?? null) === 0) {
                $this->say($conversation, MessageRole::Assistant, trim((string) ($event['result'] ?? '')));
            }

            return;
        }

        $messageId = $conversation->messages()->reorder()->where('role', MessageRole::User)->latest('id')->value('id');
        $rejected = $this->loginRejected($conversation, $event);

        // Claude Code refreshing a shared login elsewhere revokes the token this run started with,
        // so a rejected login gets one more try before the user is asked to sign in again (AI-005).
        if ($rejected && ! $this->retriedAfterRejection($conversation, $messageId)) {
            $this->say($conversation, MessageRole::Activity, self::RETRYING_SIGN_IN);
            $conversation->update(['sign_in_retry_message_id' => $messageId]);

            return;
        }

        [$explanation, $signedOut] = $this->explainResult($conversation, $event);
        $message = $signedOut ? $conversation->messages()->whereKey($messageId)->first() : null;

        if ($signedOut && $rejected) {
            $this->clearRejectedLogin($conversation);
        }

        // OneDrop's own work for a pull request's task runs again on AI credits as soon as this run ends (GIT-029).
        if ($message && app(CreditsFallback::class)->move($conversation, $message, "Claude isn't signed in")) {
            $conversation->update(['sign_in_retry_message_id' => $messageId]);

            return;
        }

        $this->sayFailure($conversation, $explanation);

        // Run the message again once the user signs in (AI-005).
        if ($signedOut) {
            $conversation->update(['sign_in_retry_message_id' => $messageId]);
        }
    }

    /**
     * {@inheritDoc}
     */
    protected function finish(Conversation $conversation, int $code, string $stderr, bool $reported = false): void
    {
        $retryId = $conversation->getAttribute('sign_in_retry_message_id');
        $retrying = $retryId !== null
            && ($conversation->messages()->reorder()->latest('id')->value('content') === self::RETRYING_SIGN_IN
                || CreditsFallback::moved($conversation->messages()->whereKey($retryId)->first()));

        parent::finish($conversation, $code, $stderr, $reported);

        if ($retrying) {
            app(AgentQueue::class)->resumeAfterSignIn($conversation, activity: null);
        }
    }

    /**
     * Whether Claude turned down the user's Claude subscription login (rather than finding none).
     *
     * @param  array<string, mixed>  $event
     */
    protected function loginRejected(Conversation $conversation, array $event): bool
    {
        return $this->authFailed($event)
            && ! Str::contains($this->resultMessage($event), ['Not logged in', 'Please run /login'], ignoreCase: true)
            && $this->usesSubscription($conversation);
    }

    /**
     * Whether the message already had its one retry after a rejected login.
     */
    protected function retriedAfterRejection(Conversation $conversation, ?int $messageId): bool
    {
        return $conversation->messages()
            ->where('id', '>', (int) $messageId)
            ->where('role', MessageRole::Activity)
            ->where('content', self::RETRYING_SIGN_IN)
            ->exists();
    }

    /**
     * Sign Claude Code out of a login Claude rejected twice: `claude auth status` only checks that one
     * is saved, so without this the chat would keep showing the user as signed in and never offer to
     * sign in again. Runs before the run ends, so the next status check already sees it.
     */
    protected function clearRejectedLogin(Conversation $conversation): void
    {
        $sandbox = $conversation->agentSandbox();

        if ($sandbox?->external_id === null) {
            return;
        }

        try {
            app(SandboxProvider::class)->exec($sandbox->external_id, ['claude', 'auth', 'logout']);
        } catch (SandboxException) {
            // Unreachable: the status check can't reach it either, and the next run fails the same way.
        }
    }

    /**
     * Plain-language version of a failed run's result, and whether it failed because Claude Code isn't signed in.
     *
     * @param  array<string, mixed>  $event
     * @return array{string, bool}
     */
    protected function explainResult(Conversation $conversation, array $event): array
    {
        $subscription = $this->usesSubscription($conversation);
        $message = $this->resultMessage($event);
        $status = (int) ($event['api_error_status'] ?? 0);

        $retry = " I'll pick up your message as soon as you're signed in.";
        $authFailed = $this->authFailed($event);

        return match (true) {
            Str::contains($message, 'credit balance is too low', ignoreCase: true) => ['Your Anthropic account is out of credits. Add credits at console.anthropic.com, then try again.', false],
            Str::contains($message, ['usage limit', 'hit your limit', 'limit reached', 'out of extra usage'], ignoreCase: true) => ["Your Claude plan's usage limit is used up for now. Try again when it resets, or connect an Anthropic API key in Settings → AI.", false],
            Str::contains($message, ['Not logged in', 'Please run /login'], ignoreCase: true) => ['Sign in to Claude to build on your subscription: click **Sign in to Claude** above the chat box.'.$retry, true],
            $authFailed && $subscription => ['Your Claude sign-in has expired or was signed out. Click **Sign in to Claude** above the chat box to sign in again.'.$retry, true],
            $authFailed => ['Claude rejected your API key. Reconnect Claude in Settings → AI.', false],
            $status === 429 || $status === 529 || Str::contains($message, 'overloaded', ignoreCase: true) => ['Claude is overloaded right now. Try again in a minute.', false],
            default => [$this->unmatched($message, 'Something went wrong: '.Str::limit($message, 300)), false],
        };
    }

    /**
     * {@inheritDoc}
     */
    public function failureMessage(Conversation $conversation, AgentFailure $failure): ?string
    {
        $subscription = $this->usesSubscription($conversation);

        return match ($failure) {
            AgentFailure::BadKey => $subscription
                ? 'Your Claude sign-in has expired or was signed out. Click **Sign in to Claude** above the chat box to sign in again.'
                : 'Claude rejected your API key. Reconnect Claude in Settings → AI.',
            AgentFailure::OutOfCredits => $subscription
                ? "Your Claude plan's usage limit is used up for now. Try again when it resets, or connect an Anthropic API key in Settings → AI."
                : 'Your Anthropic account is out of credits. Add credits at console.anthropic.com, then try again.',
            AgentFailure::RateLimited => 'Claude is overloaded right now. Try again in a minute.',
            default => parent::failureMessage($conversation, $failure),
        };
    }

    /**
     * Whether the user builds on their Claude subscription (Claude Code's own sign-in) rather than an API key.
     */
    protected function usesSubscription(Conversation $conversation): bool
    {
        return $conversation->ownerProject()->user->agentConnections()
            ->where('provider', AgentProvider::Claude)
            ->where('credential_type', CredentialType::ClaudeLogin)
            ->exists();
    }

    /**
     * Whether Claude turned the run's credentials down.
     *
     * @param  array<string, mixed>  $event
     */
    protected function authFailed(array $event): bool
    {
        return in_array((int) ($event['api_error_status'] ?? 0), [401, 403], true)
            || Str::contains($this->resultMessage($event), ['authentication_failed', 'Failed to authenticate', 'invalid api key', 'OAuth token'], ignoreCase: true);
    }

    /**
     * A failed result's error text.
     *
     * @param  array<string, mixed>  $event
     */
    protected function resultMessage(array $event): string
    {
        return trim(implode(' ', array_filter([
            is_string($event['result'] ?? null) ? $event['result'] : null,
            ...array_filter((array) ($event['errors'] ?? []), 'is_string'),
        ]))) ?: (string) ($event['subtype'] ?? 'unknown error');
    }
}
