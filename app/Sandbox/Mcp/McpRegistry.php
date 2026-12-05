<?php

namespace App\Sandbox\Mcp;

use App\Models\McpRegistryServer;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * OneDrop's copy of the official MCP Registry (AGT-021), as the registry asks apps to keep: every server whose newest
 * active version has an address (Streamable HTTP) with no parts to fill in. The first run reads it all and drops what's
 * gone; later runs read what changed since the last one.
 */
class McpRegistry
{
    public const URL = 'https://registry.modelcontextprotocol.io/v0.1/servers';

    /** When the last run started, so the next one reads what changed since. */
    protected const SYNCED_KEY = 'mcp-registry:synced-at';

    /** A safety stop: the registry has some 30,000 servers, at 100 a page. */
    protected const MAX_PAGES = 2000;

    /**
     * Bring the copy up to date: everything when $full or never run, otherwise what changed since the last run.
     *
     * @return array{kept: int, removed: int}
     */
    public function sync(bool $full = false): array
    {
        $startedAt = now();
        $since = $full || McpRegistryServer::query()->doesntExist() ? null : Cache::get(self::SYNCED_KEY);
        $seen = [];
        $kept = 0;
        $removed = 0;
        $cursor = null;

        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $response = Http::timeout(30)->retry(3, 2000)->acceptJson()->get(self::URL, array_filter([
                'limit' => 100,
                'cursor' => $cursor,
                // Every version comes when reading changes, since a server's newest one can be the one that changed.
                'version' => $since === null ? 'latest' : null,
                'updated_since' => $since !== null ? Carbon::parse($since)->toIso8601ZuluString() : null,
            ]))->throw();

            $rows = [];
            $gone = [];

            foreach ((array) $response->json('servers') as $entry) {
                $official = $entry['_meta']['io.modelcontextprotocol.registry/official'] ?? [];
                $name = $entry['server']['name'] ?? null;

                if (! is_string($name) || ! ($official['isLatest'] ?? false)) {
                    continue;
                }

                $row = ($official['status'] ?? null) === 'active' ? $this->row($entry['server'], $official) : null;

                if ($row === null) {
                    $gone[] = $name;
                } else {
                    $rows[$name] = $row;
                    $seen[$name] = true;
                }
            }

            if ($rows !== []) {
                McpRegistryServer::upsert(array_values($rows), ['name'], ['title', 'description', 'url', 'website_url', 'icon_url', 'headers', 'registry_updated_at', 'updated_at']);
                $kept += count($rows);
            }

            if ($gone !== []) {
                $removed += McpRegistryServer::whereIn('name', $gone)->delete();
            }

            $cursor = $response->json('metadata.nextCursor');

            if (! is_string($cursor) || $cursor === '') {
                break;
            }
        }

        // A full read saw everything still listed: the rest is gone.
        if ($since === null && $cursor === null) {
            $removed += McpRegistryServer::query()->whereNotIn('name', array_keys($seen))->delete();
        }

        Cache::forever(self::SYNCED_KEY, $startedAt->toIso8601String());

        return ['kept' => $kept, 'removed' => $removed];
    }

    /**
     * The row for a server's version, or null when it has no address OneDrop can add as it is.
     *
     * @param  array<string, mixed>  $server
     * @param  array<string, mixed>  $official
     * @return array<string, mixed>|null
     */
    protected function row(array $server, array $official): ?array
    {
        $remote = collect(is_array($server['remotes'] ?? null) ? $server['remotes'] : [])->first(fn ($remote) => is_array($remote)
            && ($remote['type'] ?? null) === 'streamable-http'
            && is_string($remote['url'] ?? null)
            && str_starts_with($remote['url'], 'https://')
            && ! str_contains($remote['url'], '{'));

        if ($remote === null) {
            return null;
        }

        $headers = collect(is_array($remote['headers'] ?? null) ? $remote['headers'] : [])
            ->filter(fn ($header) => is_array($header) && is_string($header['name'] ?? null) && preg_match('/^[A-Za-z0-9-]+$/', $header['name']))
            ->map(fn (array $header) => [
                'name' => $header['name'],
                'description' => is_string($header['description'] ?? null) ? Str::limit($header['description'], 300) : null,
                'required' => (bool) ($header['isRequired'] ?? false),
                'secret' => (bool) ($header['isSecret'] ?? false),
                'placeholder' => is_string($header['placeholder'] ?? null) ? $header['placeholder'] : (is_string($header['value'] ?? null) ? $header['value'] : null),
            ])
            ->take(10)
            ->values()
            ->all();

        $icon = collect(is_array($server['icons'] ?? null) ? $server['icons'] : [])->first(fn ($icon) => is_array($icon) && is_string($icon['src'] ?? null) && str_starts_with($icon['src'], 'https://'));
        $website = is_string($server['websiteUrl'] ?? null) && str_starts_with($server['websiteUrl'], 'https://') ? $server['websiteUrl'] : null;
        $title = is_string($server['title'] ?? null) && trim($server['title']) !== '' ? $server['title'] : Str::afterLast($server['name'], '/');

        return [
            'name' => Str::limit($server['name'], 250, ''),
            'title' => Str::limit($title, 250, ''),
            'description' => is_string($server['description'] ?? null) ? Str::limit($server['description'], 1000) : null,
            'url' => Str::limit($remote['url'], 2048, ''),
            'website_url' => $website !== null ? Str::limit($website, 2048, '') : null,
            'icon_url' => $icon !== null ? Str::limit($icon['src'], 2048, '') : null,
            'headers' => $headers !== [] ? json_encode($headers, JSON_UNESCAPED_SLASHES) : null,
            'registry_updated_at' => isset($official['updatedAt']) ? Carbon::parse($official['updatedAt']) : null,
            'created_at' => now(),
            'updated_at' => now(),
        ];
    }
}
