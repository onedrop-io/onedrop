<?php

namespace App\Models;

use App\Enums\McpServerStatus;
use Database\Factories\McpServerFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * A person's remote MCP server in an organization (AGT-021). Their projects' agents reach it through OneDrop's proxy
 * (SandboxMcpController), which adds its headers or OAuth sign-in, so neither is ever in a sandbox.
 *
 * @property int $id
 * @property int $organization_id
 * @property int $user_id
 * @property string $name
 * @property string $slug
 * @property string $url
 * @property array<string, string>|null $headers
 * @property array{client_id: string, client_secret?: string|null, token_endpoint_auth_method?: string|null, authorization_endpoint: string, token_endpoint: string, resource: string, scope?: string|null}|null $oauth
 * @property string|null $access_token
 * @property string|null $refresh_token
 * @property Carbon|null $token_expires_at
 * @property bool $enabled
 * @property McpServerStatus $status
 * @property string|null $error
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['organization_id', 'user_id', 'name', 'slug', 'url', 'headers', 'oauth', 'access_token', 'refresh_token', 'token_expires_at', 'enabled', 'status', 'error'])]
#[Hidden(['headers', 'oauth', 'access_token', 'refresh_token'])]
class McpServer extends Model
{
    /** @use HasFactory<McpServerFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'headers' => 'encrypted:array',
            'oauth' => 'encrypted:array',
            'access_token' => 'encrypted',
            'refresh_token' => 'encrypted',
            'token_expires_at' => 'datetime',
            'enabled' => 'boolean',
            'status' => McpServerStatus::class,
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Organization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /**
     * The servers a project's agent gets: its owner's, in its organization, turned on and connected.
     *
     * @param  Builder<McpServer>  $query
     */
    public function scopeUsableIn(Builder $query, Project $project): void
    {
        $query->where('user_id', $project->user_id)
            ->where('organization_id', $project->organization_id)
            ->where('enabled', true)
            ->where('status', McpServerStatus::Connected);
    }

    /**
     * A name the agents can use for the server in their tools' names ("Sentry" → "sentry", "My API!" → "my-api"),
     * not taken by another of the person's servers.
     */
    public static function slugFor(string $name, int $organizationId, int $userId, ?int $except = null): string
    {
        $base = Str::limit(Str::slug($name), 32, '') ?: 'server';
        $base = trim($base, '-') ?: 'server';
        $slug = $base;

        for ($n = 2; static::query()
            ->where('organization_id', $organizationId)
            ->where('user_id', $userId)
            ->where('slug', $slug)
            ->when($except, fn (Builder $query) => $query->whereKeyNot($except))
            ->exists(); $n++) {
            $slug = "{$base}-{$n}";
        }

        return $slug;
    }

    /**
     * Whether it signs in with OAuth (rather than headers or nothing).
     */
    public function usesOAuth(): bool
    {
        return $this->oauth !== null;
    }
}
