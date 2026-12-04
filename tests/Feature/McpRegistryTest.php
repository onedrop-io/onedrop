<?php

use App\Jobs\SyncMcpRegistry;
use App\Models\McpRegistryServer;
use App\Models\User;
use App\Sandbox\Mcp\McpRegistry;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/**
 * A registry entry, as the registry lists it.
 *
 * @param  list<array<string, mixed>>|null  $remotes
 * @return array<string, mixed>
 */
function registryEntry(string $name, ?array $remotes = null, string $status = 'active', bool $latest = true, array $server = []): array
{
    return [
        'server' => [
            'name' => $name,
            'title' => ucfirst(class_basename(str_replace('/', '\\', $name))),
            'description' => "Tools for {$name}",
            'version' => '1.0.0',
            'remotes' => $remotes ?? [['type' => 'streamable-http', 'url' => 'https://'.str_replace('/', '.', $name).'.example/mcp']],
            ...$server,
        ],
        '_meta' => ['io.modelcontextprotocol.registry/official' => [
            'status' => $status,
            'isLatest' => $latest,
            'updatedAt' => '2026-12-01T10:00:00Z',
        ]],
    ];
}

test('the first sync copies every server the page can add, a page at a time, and nothing else', function () {
    Http::fake([
        'registry.modelcontextprotocol.io/v0.1/servers?limit=100&version=latest' => Http::response([
            'servers' => [
                registryEntry('io.sentry/mcp', server: [
                    'title' => 'Sentry',
                    'websiteUrl' => 'https://sentry.io',
                    'icons' => [['src' => 'https://sentry.io/icon.png']],
                ]),
                registryEntry('com.acme/billing', [[
                    'type' => 'streamable-http',
                    'url' => 'https://mcp.acme.example/mcp',
                    'headers' => [['name' => 'Authorization', 'description' => 'Bearer <your Acme key>', 'isRequired' => true, 'isSecret' => true]],
                ]]),
                // A command to run, an address with parts to fill in, an old protocol, a plain-http address.
                registryEntry('com.local/tool', []),
                registryEntry('com.tenant/api', [['type' => 'streamable-http', 'url' => 'https://{tenant}.example/mcp']]),
                registryEntry('com.old/sse', [['type' => 'sse', 'url' => 'https://old.example/sse']]),
                registryEntry('com.plain/http', [['type' => 'streamable-http', 'url' => 'http://plain.example/mcp']]),
            ],
            'metadata' => ['nextCursor' => 'com.plain/http:1.0.0', 'count' => 6],
        ]),
        'registry.modelcontextprotocol.io/v0.1/servers?limit=100&cursor=com.plain%2Fhttp%3A1.0.0&version=latest' => Http::response([
            'servers' => [registryEntry('app.linear/mcp', server: ['title' => 'Linear'])],
            'metadata' => ['count' => 1],
        ]),
    ]);

    expect(app(McpRegistry::class)->sync())->toBe(['kept' => 3, 'removed' => 0])
        ->and(McpRegistryServer::orderBy('name')->pluck('name')->all())->toBe(['app.linear/mcp', 'com.acme/billing', 'io.sentry/mcp']);

    $sentry = McpRegistryServer::where('name', 'io.sentry/mcp')->sole();
    $acme = McpRegistryServer::where('name', 'com.acme/billing')->sole();

    expect($sentry->only('title', 'url', 'website_url', 'icon_url'))->toBe([
        'title' => 'Sentry',
        'url' => 'https://io.sentry.mcp.example/mcp',
        'website_url' => 'https://sentry.io',
        'icon_url' => 'https://sentry.io/icon.png',
    ])
        ->and($acme->headers)->toBe([['name' => 'Authorization', 'description' => 'Bearer <your Acme key>', 'required' => true, 'secret' => true, 'placeholder' => null]]);
})->group('AGT-021');

test('later syncs read only what changed since the last one: new versions, and servers deprecated or deleted', function () {
    McpRegistryServer::create(['name' => 'io.sentry/mcp', 'title' => 'Sentry', 'url' => 'https://old.sentry.example/mcp']);
    McpRegistryServer::create(['name' => 'com.gone/mcp', 'title' => 'Gone', 'url' => 'https://gone.example/mcp']);
    McpRegistryServer::create(['name' => 'com.kept/mcp', 'title' => 'Kept', 'url' => 'https://kept.example/mcp']);
    Cache::forever('mcp-registry:synced-at', '2026-12-03T00:00:00+00:00');

    Http::fake(['registry.modelcontextprotocol.io/*' => Http::response([
        'servers' => [
            registryEntry('io.sentry/mcp', latest: false),
            registryEntry('io.sentry/mcp', [['type' => 'streamable-http', 'url' => 'https://mcp.sentry.dev/mcp']]),
            registryEntry('com.gone/mcp', status: 'deprecated'),
        ],
        'metadata' => ['count' => 3],
    ])]);

    expect(app(McpRegistry::class)->sync())->toBe(['kept' => 1, 'removed' => 1])
        ->and(McpRegistryServer::where('name', 'io.sentry/mcp')->value('url'))->toBe('https://mcp.sentry.dev/mcp')
        ->and(McpRegistryServer::where('name', 'com.kept/mcp')->exists())->toBeTrue()
        ->and(McpRegistryServer::where('name', 'com.gone/mcp')->exists())->toBeFalse();
    Http::assertSent(fn (Request $request) => str_contains($request->url(), 'updated_since=2026-12-03T00%3A00%3A00Z') && ! str_contains($request->url(), 'version='));
})->group('AGT-021');

test('a full sync drops servers the registry no longer lists', function () {
    McpRegistryServer::create(['name' => 'com.gone/mcp', 'title' => 'Gone', 'url' => 'https://gone.example/mcp']);
    Http::fake(['registry.modelcontextprotocol.io/*' => Http::response(['servers' => [registryEntry('io.sentry/mcp')], 'metadata' => ['count' => 1]])]);

    $this->artisan('mcp:sync-registry', ['--full' => true])->assertSuccessful();

    expect(McpRegistryServer::pluck('name')->all())->toBe(['io.sentry/mcp']);
})->group('AGT-021');

test('the user searches the registry by name or by what a server does, every word counting, best matches first', function () {
    foreach ([
        ['com.acme/errors', 'Acme Errors', 'Error tracking for Acme apps'],
        ['io.sentry/mcp', 'Sentry', 'Errors, issues and performance'],
        ['com.cal/mcp', 'Calendar', 'Your calendar'],
        ['com.pay/mcp', 'Payments', 'Card payments 100% online'],
    ] as [$name, $title, $description]) {
        McpRegistryServer::create(['name' => $name, 'title' => $title, 'description' => $description, 'url' => "https://{$title}.example/mcp"]);
    }
    $user = User::factory()->create();

    $search = fn (string $words) => $this->actingAs($user)->getJson(route('mcp-servers.registry', ['q' => $words]))->assertOk()->json('servers.*.title');

    expect($search('sentry'))->toBe(['Sentry'])
        ->and($search('ERROR'))->toBe(['Acme Errors', 'Sentry'])
        ->and($search('tracking error'))->toBe(['Acme Errors'])
        ->and($search('100%'))->toBe(['Payments'])
        ->and($search('x'))->toBe([]);
})->group('AGT-021');

test('an install that never copied the registry starts copying it, once', function () {
    Queue::fake();
    $user = User::factory()->create();

    $this->actingAs($user)->getJson(route('mcp-servers.registry', ['q' => 'sentry']))->assertJson(['servers' => [], 'loading' => true]);
    $this->actingAs($user)->getJson(route('mcp-servers.registry', ['q' => 'sentry']))->assertJson(['loading' => true]);

    Queue::assertPushed(SyncMcpRegistry::class, 1);
})->group('AGT-021');
