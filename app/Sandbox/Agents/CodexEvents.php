<?php

namespace App\Sandbox\Agents;

use App\Enums\AgentFailure;
use App\Enums\AgentHarness;
use App\Enums\AgentProvider;
use App\Enums\CredentialType;
use App\Enums\MessageRole;
use App\Enums\ProjectStatus;
use Illuminate\Support\Str;

/**
 * Turns Codex CLI `codex exec --json` events into chat messages. The forwarder runs Codex's app server (for replies
 * as they're written, AGT-017) and turns its notifications into these events, with items' output, diffs and
 * thinking added; older forwarders ran `codex exec --json` itself. Bumping Codex? Re-check the forwarder's
 * translation (docker/sandbox/agent-stream.mjs) against `codex app-server`.
 *
 * @see https://developers.openai.com/codex/noninteractive
 * @see https://developers.openai.com/codex/app-server
 */
class CodexEvents extends AgentEvents
{
    /**
     * {@inheritDoc}
     */
    public function apply(Conversation $conversation, array $event): void
    {
        $item = is_array($event['item'] ?? null) ? $event['item'] : [];

        match ($event['type'] ?? null) {
            'onedrop.start' => $conversation->update(['status' => ProjectStatus::Working]),
            'thread.started' => $this->rememberSession($conversation, $event['thread_id'] ?? null),
            'item.started' => $this->started($conversation, $item),
            'item.completed' => $this->completed($conversation, $item),
            'onedrop.delta' => $this->streamed($conversation, $event),
            'onedrop.starting' => $this->starting($conversation, $event),
            // Codex retries a failed request a few times before giving up with turn.failed.
            'error' => str_starts_with((string) ($event['message'] ?? ''), 'Reconnecting') ? $this->say($conversation, MessageRole::Activity, 'Reconnecting to OpenAI') : null,
            'turn.completed' => $this->turnCompleted($conversation, is_array($event['usage'] ?? null) ? $event['usage'] : [], $event['model'] ?? null),
            'turn.failed' => $this->sayFailure($conversation, $this->explainError($conversation, $this->errorMessage($event['error']['message'] ?? null))),
            'onedrop.exit' => $this->finish($conversation, (int) ($event['code'] ?? 0), (string) ($event['stderr'] ?? ''), (bool) ($event['reported'] ?? false)),
            default => null,
        };
    }

    /**
     * A step starting: commands and lookups are shown as they begin, since they can take a while.
     *
     * @param  array<string, mixed>  $item
     */
    protected function started(Conversation $conversation, array $item): void
    {
        if (($item['type'] ?? null) === 'todo_list') {
            $this->say($conversation, MessageRole::Activity, 'Planning next steps');

            return;
        }

        $line = $this->describeItem($item, $conversation);

        if ($line !== null) {
            $this->step($conversation, $line, $this->itemId($item), 'running', $this->itemDetail($item));
        }
    }

    /**
     * A finished step: replies, thinking, file changes, and the commands and lookups started earlier, now with what
     * they did (AGT-017).
     *
     * @param  array<string, mixed>  $item
     */
    protected function completed(Conversation $conversation, array $item): void
    {
        $id = $this->itemId($item);

        match ($item['type'] ?? null) {
            'agent_message' => $this->say($conversation, MessageRole::Assistant, trim((string) ($item['text'] ?? '')), $id),
            'reasoning' => $this->think($conversation, (string) ($item['text'] ?? ''), $id),
            'file_change' => collect((array) ($item['changes'] ?? []))
                ->filter(fn ($change) => is_array($change))
                ->values()
                ->each(fn (array $change, int $index) => $this->step($conversation, $this->describeChange($change), $id !== null ? "{$id}:{$index}" : null, ($item['status'] ?? null) === 'failed' ? 'failed' : 'done', [
                    'path' => Str::after((string) ($change['path'] ?? ''), '/workspace/'),
                    'diff' => $change['diff'] ?? null,
                ])),
            // Without an id it can't be matched to its line from when it started.
            'command_execution', 'mcp_tool_call', 'web_search' => $id !== null
                ? $this->step($conversation, (string) $this->describeItem($item, $conversation), $id, $this->failed($item) ? 'failed' : 'done', $this->itemDetail($item))
                : null,
            default => null,
        };
    }

    /**
     * The line for a command, tool call or lookup.
     *
     * @param  array<string, mixed>  $item
     */
    protected function describeItem(array $item, Conversation $conversation): ?string
    {
        return match ($item['type'] ?? null) {
            'command_execution' => 'Running `'.Str::limit($this->command((string) ($item['command'] ?? '')), 80).'`',
            'mcp_tool_call' => McpToolLine::codex($conversation, is_string($item['server'] ?? null) ? $item['server'] : null, is_string($item['tool'] ?? null) ? $item['tool'] : null),
            'web_search' => 'Looking things up',
            default => null,
        };
    }

    /**
     * What a command, tool call or lookup did, for its step's details.
     *
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    protected function itemDetail(array $item): array
    {
        return match ($item['type'] ?? null) {
            'command_execution' => [
                'command' => $this->command((string) ($item['command'] ?? '')),
                'output' => $item['aggregated_output'] ?? null,
            ],
            'mcp_tool_call' => ['error' => $item['error'] ?? null],
            'web_search' => ['query' => $item['query'] ?? null],
            default => [],
        };
    }

    /**
     * Whether a command or tool call failed: a command's non-zero exit, or a failed status.
     *
     * @param  array<string, mixed>  $item
     */
    protected function failed(array $item): bool
    {
        return ($item['status'] ?? null) === 'failed' || (isset($item['exit_code']) && (int) $item['exit_code'] !== 0);
    }

    /**
     * Codex's id for an item.
     *
     * @param  array<string, mixed>  $item
     */
    protected function itemId(array $item): ?string
    {
        return is_string($item['id'] ?? null) && $item['id'] !== '' ? $item['id'] : null;
    }

    /**
     * A short line for a changed file, e.g. "Editing src/App.tsx".
     *
     * @param  array<string, mixed>  $change
     */
    public function describeChange(array $change): string
    {
        $path = Str::after((string) ($change['path'] ?? ''), '/workspace/');

        return match ($change['kind'] ?? null) {
            'add' => "Creating {$path}",
            'delete' => "Deleting {$path}",
            default => $path !== '' ? "Editing {$path}" : 'Editing files',
        };
    }

    /**
     * The command Codex ran, without the shell it wraps it in ("/bin/bash -lc 'npm install'").
     */
    protected function command(string $command): string
    {
        if (! preg_match('/^\S*\b(?:ba|z)?sh -lc (.*)$/s', $command, $match)) {
            return $command;
        }

        $inner = $match[1];

        return strlen($inner) > 1 && in_array($inner[0], ["'", '"'], true) && str_ends_with($inner, $inner[0]) ? substr($inner, 1, -1) : $inner;
    }

    /**
     * Record the turn's tokens (USAGE-001). Codex counts cached input inside the input and reasoning inside
     * the output, and doesn't price them, so the cost is estimated from the catalog's API prices (cached
     * input at a tenth of the input price), on a ChatGPT sign-in too.
     *
     * @param  array<string, mixed>  $usage
     */
    protected function turnCompleted(Conversation $conversation, array $usage, mixed $model): void
    {
        $model = is_string($model) && $model !== '' ? $model : ($conversation->agentChoice()->agent_model ?? 'unknown');
        $cached = (int) ($usage['cached_input_tokens'] ?? 0);
        $cacheWrite = (int) ($usage['cache_write_input_tokens'] ?? 0);
        $input = max(0, (int) ($usage['input_tokens'] ?? 0) - $cached - $cacheWrite);
        $output = (int) ($usage['output_tokens'] ?? 0);

        $price = app(ModelCatalog::class)->find(AgentProvider::Codex, $model)['cost'] ?? null;
        $cost = $price ? (($input + $cacheWrite) * $price['input'] + $cached * $price['input'] / 10 + $output * $price['output']) / 1_000_000 : 0.0;

        $this->recordUsage($conversation, AgentHarness::Codex, AgentProvider::Codex, $model, null, [
            'input' => $input,
            'output' => $output,
            'cache_read' => $cached,
            'cache_write' => $cacheWrite,
        ], $cost);
    }

    /**
     * Plain-language version of a failed turn's error.
     */
    protected function explainError(Conversation $conversation, string $message): string
    {
        $chatGpt = $this->signedInWithChatGpt($conversation);

        return match (true) {
            Str::contains($message, ['usage limit', 'hit your limit'], ignoreCase: true) => "Your ChatGPT plan's Codex usage limit is used up for now. Try again when it resets, or connect an OpenAI API key in Settings → AI.",
            Str::contains($message, ['insufficient_quota', 'exceeded your current quota'], ignoreCase: true) => 'Your OpenAI account is out of credits. Add credits at platform.openai.com, then try again.',
            Str::contains($message, 'not supported when using Codex with a ChatGPT account', ignoreCase: true) => "That model isn't included with ChatGPT. Choose another model under the chat box.",
            Str::contains($message, ['Unauthorized', 'invalid_api_key', 'Incorrect API key'], ignoreCase: true) => $chatGpt
                ? 'OpenAI turned down your ChatGPT sign-in. Sign in with ChatGPT again in Settings → AI.'
                : 'OpenAI rejected your API key. Reconnect Codex in Settings → AI.',
            Str::contains($message, ['Too Many Requests', 'rate limit', 'overloaded', 'Service Unavailable'], ignoreCase: true) => 'OpenAI is busy right now. Try again in a minute.',
            default => $this->unmatched($message, 'Something went wrong: '.Str::limit($message, 300)),
        };
    }

    /**
     * {@inheritDoc}
     */
    public function failureMessage(Conversation $conversation, AgentFailure $failure): ?string
    {
        $chatGpt = $this->signedInWithChatGpt($conversation);

        return match ($failure) {
            AgentFailure::BadKey => $chatGpt
                ? 'OpenAI turned down your ChatGPT sign-in. Sign in with ChatGPT again in Settings → AI.'
                : 'OpenAI rejected your API key. Reconnect Codex in Settings → AI.',
            AgentFailure::OutOfCredits => $chatGpt
                ? "Your ChatGPT plan's Codex usage limit is used up for now. Try again when it resets, or connect an OpenAI API key in Settings → AI."
                : 'Your OpenAI account is out of credits. Add credits at platform.openai.com, then try again.',
            AgentFailure::RateLimited => 'OpenAI is busy right now. Try again in a minute.',
            default => parent::failureMessage($conversation, $failure),
        };
    }

    /**
     * A failed turn's error text. Codex passes API errors on as their JSON body.
     */
    protected function errorMessage(mixed $message): string
    {
        $message = is_string($message) && $message !== '' ? $message : 'unknown error';
        $body = json_decode($message, true);

        return is_array($body) && is_string($body['error']['message'] ?? null) ? $body['error']['message'] : $message;
    }

    /**
     * Whether the project's owner runs Codex on their ChatGPT sign-in rather than an API key.
     */
    protected function signedInWithChatGpt(Conversation $conversation): bool
    {
        return $conversation->ownerProject()->user->agentConnections()
            ->where('provider', AgentProvider::Codex)
            ->where('credential_type', CredentialType::ChatGpt)
            ->exists();
    }
}
