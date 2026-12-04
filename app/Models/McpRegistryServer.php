<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A server listed in the MCP Registry that has an address OneDrop can add (AGT-021), from OneDrop's copy of the
 * registry (McpRegistry). Listed, not checked.
 *
 * @property int $id
 * @property string $name The registry's name for it, e.g. "io.sentry/mcp".
 * @property string $title
 * @property string|null $description
 * @property string $url
 * @property string|null $website_url
 * @property string|null $icon_url
 * @property list<array{name: string, description: string|null, required: bool, secret: bool, placeholder: string|null}>|null $headers
 * @property Carbon|null $registry_updated_at
 */
#[Fillable(['name', 'title', 'description', 'url', 'website_url', 'icon_url', 'headers', 'registry_updated_at'])]
class McpRegistryServer extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'headers' => 'array',
            'registry_updated_at' => 'datetime',
        ];
    }

    /**
     * Servers whose title, name or description has every one of the words, best matches first: the title starting
     * with them, then holding them, then the name holding them, then the rest.
     *
     * @param  Builder<McpRegistryServer>  $query
     */
    public function scopeSearch(Builder $query, string $words): void
    {
        $like = fn (string $text) => '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower(trim($text))).'%';

        foreach (array_slice(preg_split('/\s+/', trim($words)) ?: [], 0, 8) as $word) {
            $query->where(fn (Builder $query) => $query
                ->whereRaw("lower(title) like ? escape '\\'", [$like($word)])
                ->orWhereRaw("lower(name) like ? escape '\\'", [$like($word)])
                ->orWhereRaw("lower(description) like ? escape '\\'", [$like($word)]));
        }

        $phrase = $like($words);

        $query->orderByRaw("case when lower(title) like ? escape '\\' then 0 when lower(title) like ? escape '\\' then 1 when lower(name) like ? escape '\\' then 2 else 3 end", [substr($phrase, 1), $phrase, $phrase])
            ->orderBy('title');
    }
}
