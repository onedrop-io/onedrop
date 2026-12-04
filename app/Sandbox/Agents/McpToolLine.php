<?php

namespace App\Sandbox\Agents;

use App\Models\McpServer;
use Illuminate\Support\Str;

/**
 * The chat's line for an agent's call to an MCP server's tool (AGT-021), e.g. "Using Sentry: search issues": the
 * server by the name the person gave it in Settings → MCP servers, else as the agent named it.
 */
class McpToolLine
{
    /**
     * Claude Code names a server's tools `mcp__<server>__<tool>`.
     */
    public static function claude(Conversation $conversation, string $tool): ?string
    {
        if (preg_match('/^mcp__(.+?)__(.+)$/', $tool, $match) !== 1) {
            return null;
        }

        return self::line($conversation, $match[1], $match[2]);
    }

    /**
     * OpenCode names them `<server>_<tool>`, which only the person's own servers' names can tell from its own tools.
     */
    public static function opencode(Conversation $conversation, string $tool): ?string
    {
        $slug = collect(self::names($conversation))->keys()
            ->sortByDesc(fn (string $slug) => strlen($slug))
            ->first(fn (string $slug) => str_starts_with($tool, "{$slug}_"));

        return $slug !== null ? self::line($conversation, $slug, Str::after($tool, "{$slug}_")) : null;
    }

    /**
     * Codex says the server and the tool.
     */
    public static function codex(Conversation $conversation, ?string $server, ?string $tool): string
    {
        return $server ? self::line($conversation, $server, (string) $tool) : 'Using '.($tool ?: 'a tool');
    }

    protected static function line(Conversation $conversation, string $server, string $tool): string
    {
        $name = self::names($conversation)[$server] ?? $server;
        $words = trim(str_replace(['_', '-'], ' ', Str::snake($tool)));

        return $words !== '' ? "Using {$name}: {$words}" : "Using {$name}";
    }

    /**
     * The project owner's servers, slug => name.
     *
     * @return array<string, string>
     */
    protected static function names(Conversation $conversation): array
    {
        $project = $conversation->ownerProject();

        return McpServer::query()
            ->where('user_id', $project->user_id)
            ->where('organization_id', $project->organization_id)
            ->pluck('name', 'slug')
            ->all();
    }
}
