<?php

use App\Enums\AgentProvider;
use App\Enums\McpServerStatus;
use App\Enums\MessageRole;
use App\Enums\ProjectStatus;
use App\Models\AgentConnection;
use App\Models\McpServer;
use App\Models\Organization;
use App\Models\Project;
use App\Models\Sandbox;
use App\Models\Task;
use App\Models\User;
use App\Sandbox\Agents\McpToolLine;
use App\Sandbox\Agents\OpenCodeEvents;
use App\Sandbox\Agents\OpenCodeRunner;
use App\Sandbox\Agents\PlainActivity;
use App\Sandbox\Mcp\McpOAuth;
use App\Sandbox\Providers\FakeSandboxProvider;
use App\Sandbox\SandboxProvider;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->organization = $this->user->currentOrganization();
});

/**
 * One of the user's servers in their organization.
 */
function mcpServer(User $user, array $attributes = [], ?callable $state = null): McpServer
{
    $factory = McpServer::factory()->for($user)->state(['organization_id' => $user->currentOrganization()->id]);

    return ($state ? $state($factory) : $factory)->create($attributes);
}

/**
 * A server that needs a sign-in, with its authorization server on 8.8.4.4, as the MCP spec has it.
 */
function fakeSignInServer(array $registration = ['client_id' => 'onedrop-client']): void
{
    Http::fake([
        '8.8.8.8/mcp' => Http::response(null, 401, ['WWW-Authenticate' => 'Bearer resource_metadata="https://8.8.8.8/.well-known/oauth-protected-resource/mcp"']),
        '8.8.8.8/.well-known/oauth-protected-resource/mcp' => Http::response([
            'resource' => 'https://8.8.8.8/mcp',
            'authorization_servers' => ['https://8.8.4.4'],
            'scopes_supported' => ['read', 'write'],
        ]),
        '8.8.4.4/.well-known/oauth-authorization-server' => Http::response([
            'issuer' => 'https://8.8.4.4',
            'authorization_endpoint' => 'https://8.8.4.4/authorize',
            'token_endpoint' => 'https://8.8.4.4/token',
            ...($registration !== [] ? ['registration_endpoint' => 'https://8.8.4.4/register'] : []),
        ]),
        '8.8.4.4/register' => Http::response($registration, 201),
    ]);
}

test('a server that takes a key is added with it in a header, checked first, and kept encrypted', function () {
    Http::fake(['1.1.1.1/mcp' => Http::response(['jsonrpc' => '2.0', 'id' => 1, 'result' => ['protocolVersion' => '2025-06-18']])]);

    $this->actingAs($this->user)
        ->post(route('mcp-servers.store'), [
            'name' => 'Acme Docs',
            'url' => 'https://1.1.1.1/mcp',
            'headers' => [['name' => 'Authorization', 'value' => 'Bearer key-123']],
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $server = McpServer::sole();

    expect($server->name)->toBe('Acme Docs')
        ->and($server->slug)->toBe('acme-docs')
        ->and($server->organization_id)->toBe($this->organization->id)
        ->and($server->status)->toBe(McpServerStatus::Connected)
        ->and($server->usesOAuth())->toBeFalse()
        ->and($server->headers)->toBe(['Authorization' => 'Bearer key-123'])
        ->and(DB::table('mcp_servers')->value('headers'))->not->toContain('key-123');
    Http::assertSent(fn (Request $request) => $request->url() === 'https://1.1.1.1/mcp'
        && $request->hasHeader('Authorization', 'Bearer key-123')
        && $request['method'] === 'initialize');
})->group('AGT-021');

test('a server that needs a sign-in registers OneDrop with its own redirect address and sends the user to sign in', function () {
    fakeSignInServer();

    $response = $this->actingAs($this->user)
        ->post(route('mcp-servers.store'), ['name' => 'Sentry', 'url' => 'https://8.8.8.8/mcp'])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $server = McpServer::sole();
    parse_str((string) parse_url($response->headers->get('Location'), PHP_URL_QUERY), $query);

    expect($response->headers->get('Location'))->toStartWith('https://8.8.4.4/authorize?')
        ->and($query)->toMatchArray([
            'response_type' => 'code',
            'client_id' => 'onedrop-client',
            'redirect_uri' => route('mcp-servers.callback'),
            'code_challenge_method' => 'S256',
            'resource' => 'https://8.8.8.8/mcp',
            'scope' => 'read write',
        ])
        ->and($server->status)->toBe(McpServerStatus::NeedsSignIn)
        ->and($server->oauth['token_endpoint'])->toBe('https://8.8.4.4/token');
    Http::assertSent(fn (Request $request) => $request->url() === 'https://8.8.4.4/register'
        && $request['redirect_uris'] === [route('mcp-servers.callback')]
        && $request['token_endpoint_auth_method'] === 'none');
})->group('AGT-021');

test('a server that only lets apps it knows sign in is refused with a way out', function () {
    fakeSignInServer(registration: []);

    $this->actingAs($this->user)
        ->post(route('mcp-servers.store'), ['name' => 'GitHub', 'url' => 'https://8.8.8.8/mcp'])
        ->assertSessionHasErrors(['url' => "8.8.8.8 only lets apps it already knows sign in, so OneDrop can't. If it takes a key, add it with the key in a header."]);

    expect(McpServer::count())->toBe(0);
})->group('AGT-021');

test('private and internal addresses are refused without calling them', function (string $url) {
    config(['sandbox.ollama_private_servers' => false]);
    Http::fake();

    $this->actingAs($this->user)
        ->post(route('mcp-servers.store'), ['name' => 'Internal', 'url' => $url])
        ->assertSessionHasErrors('url');

    Http::assertNothingSent();
    expect(McpServer::count())->toBe(0);
})->with([
    'plain http' => 'http://8.8.8.8/mcp',
    'loopback' => 'https://127.0.0.1/mcp',
    'cloud metadata' => 'https://169.254.169.254/latest',
    'private network' => 'https://10.0.0.5/mcp',
])->group('AGT-021');

test('coming back from the sign-in trades the code for tokens, with the PKCE verifier, and connects the server', function () {
    $server = mcpServer($this->user, [], fn ($factory) => $factory->needsSignIn());
    parse_str((string) parse_url(app(McpOAuth::class)->authorizationUrl($server), PHP_URL_QUERY), $query);
    Http::fake(['8.8.4.4/token' => Http::response(['access_token' => 'access-9', 'refresh_token' => 'refresh-9', 'expires_in' => 3600])]);

    $this->actingAs($this->user)
        ->get(route('mcp-servers.callback', ['code' => 'code-1', 'state' => $query['state']]))
        ->assertRedirect(route('mcp-servers.index'));

    $server->refresh();

    expect($server->status)->toBe(McpServerStatus::Connected)
        ->and($server->access_token)->toBe('access-9')
        ->and($server->refresh_token)->toBe('refresh-9')
        ->and($server->token_expires_at->isFuture())->toBeTrue()
        ->and(DB::table('mcp_servers')->value('access_token'))->not->toContain('access-9');
    Http::assertSent(function (Request $request) use ($query) {
        return $request->url() === 'https://8.8.4.4/token'
            && $request['grant_type'] === 'authorization_code'
            && $request['code'] === 'code-1'
            && $request['redirect_uri'] === route('mcp-servers.callback')
            && $request['resource'] === 'https://8.8.8.8/mcp'
            && rtrim(strtr(base64_encode(hash('sha256', $request['code_verifier'], true)), '+/', '-_'), '=') === $query['code_challenge'];
    });
})->group('AGT-021');

test('a sign-in started by someone else, or used twice, connects nothing', function () {
    $server = mcpServer($this->user, [], fn ($factory) => $factory->needsSignIn());
    parse_str((string) parse_url(app(McpOAuth::class)->authorizationUrl($server), PHP_URL_QUERY), $query);
    Http::fake();

    $this->actingAs(User::factory()->create())
        ->get(route('mcp-servers.callback', ['code' => 'code-1', 'state' => $query['state']]))
        ->assertRedirect(route('mcp-servers.index'));

    $this->actingAs($this->user)
        ->get(route('mcp-servers.callback', ['code' => 'code-1', 'state' => $query['state']]))
        ->assertRedirect(route('mcp-servers.index'));

    Http::assertNothingSent();
    expect($server->fresh()->status)->toBe(McpServerStatus::NeedsSignIn);
})->group('AGT-021');

test('the user sees their servers, and turns one off, signs in again, or removes it; nobody else can', function () {
    $server = mcpServer($this->user, [], fn ($factory) => $factory->needsSignIn());
    $stranger = User::factory()->create();

    $this->actingAs($this->user)->get(route('mcp-servers.index'))
        ->assertInertia(fn ($page) => $page->component('settings/mcp-servers')
            ->where('servers.0.name', 'Sentry')
            ->where('servers.0.status', 'needs_sign_in')
            ->where('servers.0.signs_in', true)
            ->missing('servers.0.access_token')
            ->has('popular', 5));

    $this->actingAs($stranger)->patch(route('mcp-servers.update', $server), ['enabled' => false])->assertNotFound();
    $this->actingAs($stranger)->delete(route('mcp-servers.destroy', $server))->assertNotFound();

    $this->actingAs($this->user)->patch(route('mcp-servers.update', $server), ['enabled' => false]);
    expect($server->fresh()->enabled)->toBeFalse();

    $location = $this->actingAs($this->user)->post(route('mcp-servers.sign-in', $server))->headers->get('Location');
    expect($location)->toStartWith('https://8.8.4.4/authorize?');

    $this->actingAs($this->user)->delete(route('mcp-servers.destroy', $server));
    expect(McpServer::count())->toBe(0);
})->group('AGT-021');

describe('the proxy', function () {
    beforeEach(function () {
        $this->project = Project::factory()->for($this->user)->create();
        $this->sandbox = Sandbox::factory()->for($this->project)->create(['external_id' => 'ctr-1']);
        $this->token = $this->sandbox->issueEventsToken();
        $this->server = mcpServer($this->user, [], fn ($factory) => $factory->oauth());
        $this->call = ['jsonrpc' => '2.0', 'id' => 7, 'method' => 'tools/call', 'params' => ['name' => 'search_issues']];
    });

    test('carries a running turn\'s call to the server with the sign-in added, and streams the reply back', function () {
        $reply = "event: message\ndata: {\"jsonrpc\":\"2.0\",\"id\":7,\"result\":{}}\n\n";
        Http::fake(['8.8.8.8/mcp' => Http::response($reply, 200, ['Content-Type' => 'text/event-stream', 'Mcp-Session-Id' => 'sess-1'])]);

        $response = $this->withToken($this->token)
            ->withHeaders(['Mcp-Session-Id' => 'sess-1', 'Mcp-Protocol-Version' => '2025-06-18'])
            ->postJson(route('sandbox-mcp.proxy', [$this->sandbox, $this->server]), $this->call)
            ->assertOk()
            ->assertHeader('Mcp-Session-Id', 'sess-1');

        expect($response->streamedContent())->toBe($reply);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://8.8.8.8/mcp'
            && $request->hasHeader('Authorization', 'Bearer access-1')
            && $request->hasHeader('Mcp-Session-Id', 'sess-1')
            && $request->hasHeader('Mcp-Protocol-Version', '2025-06-18')
            && $request['params']['name'] === 'search_issues');
    })->group('AGT-021');

    test('answers only a running turn of a sandbox of the server owner\'s projects', function () {
        Http::fake();
        $url = route('sandbox-mcp.proxy', [$this->sandbox, $this->server]);

        $this->postJson($url, $this->call)->assertUnauthorized();
        $this->withToken('wrong')->postJson($url, $this->call)->assertUnauthorized();

        // Someone else's server, even with a good token.
        $other = mcpServer(User::factory()->create(), [], fn ($factory) => $factory->oauth());
        $this->withToken($this->token)->postJson(route('sandbox-mcp.proxy', [$this->sandbox, $other]), $this->call)->assertNotFound();

        // Turned off, or in another organization.
        $this->server->update(['enabled' => false]);
        $this->withToken($this->token)->postJson($url, $this->call)->assertNotFound();
        $this->server->update(['enabled' => true, 'organization_id' => Organization::factory()->create()->id]);
        $this->withToken($this->token)->postJson($url, $this->call)->assertNotFound();

        // Once the run is over (a new run's token, or the run stopped), its token is refused.
        $this->server->update(['organization_id' => $this->project->organization_id]);
        $this->sandbox->issueEventsToken();
        $this->withToken($this->token)->postJson($url, $this->call)->assertUnauthorized();

        Http::assertNothingSent();
    })->group('AGT-021');

    test('a task\'s run reaches the servers with its own token', function () {
        Http::fake(['8.8.8.8/mcp' => Http::response(['jsonrpc' => '2.0', 'id' => 7, 'result' => []])]);
        $task = Task::factory()->for($this->project)->create();
        $copy = Sandbox::factory()->for($this->project)->create(['task_id' => $task->id, 'external_id' => 'ctr-2']);

        $this->withToken($task->issueEventsToken())
            ->postJson(route('sandbox-mcp.proxy', [$copy, $this->server]), $this->call)
            ->assertOk();
    })->group('AGT-021');

    test('declines the server-to-client stream', function () {
        $this->withToken($this->token)
            ->get(route('sandbox-mcp.proxy', [$this->sandbox, $this->server]))
            ->assertStatus(405);
    })->group('AGT-021');

    test('renews a sign-in about to run out before calling, once at a time', function () {
        $this->server->update(['token_expires_at' => now()->addSeconds(10)]);
        Http::fake([
            '8.8.4.4/token' => Http::response(['access_token' => 'access-2', 'expires_in' => 3600]),
            '8.8.8.8/mcp' => Http::response(['jsonrpc' => '2.0', 'id' => 7, 'result' => []]),
        ]);

        $this->withToken($this->token)->postJson(route('sandbox-mcp.proxy', [$this->sandbox, $this->server]), $this->call)->assertOk();

        expect($this->server->fresh()->access_token)->toBe('access-2')
            ->and($this->server->fresh()->refresh_token)->toBe('refresh-1');
        Http::assertSent(fn (Request $request) => $request->url() === 'https://8.8.4.4/token' && $request['grant_type'] === 'refresh_token' && $request['refresh_token'] === 'refresh-1');
        Http::assertSent(fn (Request $request) => $request->url() === 'https://8.8.8.8/mcp' && $request->hasHeader('Authorization', 'Bearer access-2'));
    })->group('AGT-021');

    test('renews once when the server refuses the token, and tries again', function () {
        Http::fake([
            '8.8.4.4/token' => Http::response(['access_token' => 'access-2', 'refresh_token' => 'refresh-2', 'expires_in' => 3600]),
            '8.8.8.8/mcp' => Http::sequence()->push(null, 401)->push(['jsonrpc' => '2.0', 'id' => 7, 'result' => ['ok' => true]]),
        ]);

        $response = $this->withToken($this->token)->postJson(route('sandbox-mcp.proxy', [$this->sandbox, $this->server]), $this->call)->assertOk();

        expect(json_decode($response->streamedContent(), true)['result'])->toBe(['ok' => true])
            ->and($this->server->fresh()->refresh_token)->toBe('refresh-2');
    })->group('AGT-021');

    test('tells the agent to have the user sign in again when the sign-in can\'t be renewed, never with a 401', function () {
        $this->server->update(['token_expires_at' => now()->subMinute()]);
        Http::fake(['8.8.4.4/token' => Http::response(['error' => 'invalid_grant'], 400)]);

        $this->withToken($this->token)
            ->postJson(route('sandbox-mcp.proxy', [$this->sandbox, $this->server]), $this->call)
            ->assertOk()
            ->assertJsonPath('id', 7)
            ->assertJsonPath('error.message', "The sign-in to Sentry ran out. Ask the user to sign in to it again in OneDrop's Settings → MCP servers.");

        expect($this->server->fresh()->status)->toBe(McpServerStatus::NeedsSignIn);
        Http::assertNotSent(fn (Request $request) => $request->url() === 'https://8.8.8.8/mcp');
    })->group('AGT-021');
});

test('each run gets the owner\'s connected servers through the proxy, and no sign-in or key', function () {
    $provider = new FakeSandboxProvider;
    app()->instance(SandboxProvider::class, $provider);
    AgentConnection::factory()->for($this->user)->provider(AgentProvider::OpenRouter)->create();
    $project = Project::factory()->for($this->user)->create(['status' => ProjectStatus::Working]);
    $sandbox = Sandbox::factory()->for($project)->create(['external_id' => 'ctr-1']);
    $message = $project->messages()->create(['role' => MessageRole::User, 'content' => 'fix the top Sentry issue']);

    $sentry = mcpServer($this->user, ['headers' => ['X-Key' => 'secret-key']], fn ($factory) => $factory->oauth());
    mcpServer($this->user, ['name' => 'Linear', 'slug' => 'linear'], fn ($factory) => $factory->needsSignIn());
    mcpServer($this->user, ['name' => 'Off', 'slug' => 'off', 'enabled' => false]);
    McpServer::factory()->for($this->user)->create(['slug' => 'elsewhere']);
    mcpServer(User::factory()->create(), ['slug' => 'strangers']);

    app(OpenCodeRunner::class)->start($project, $message);

    $env = collect($provider->executed)->last()['env'];

    expect(json_decode($env['APP_MCP'], true))->toBe([
        ['name' => 'sentry', 'url' => "http://host.docker.internal:8000/sandbox-mcp/{$sandbox->id}/{$sentry->id}"],
    ])
        ->and(implode(' ', $env))->not->toContain('access-1')
        ->and(implode(' ', $env))->not->toContain('secret-key');
})->group('AGT-021');

test('a run without servers gets none', function () {
    $provider = new FakeSandboxProvider;
    app()->instance(SandboxProvider::class, $provider);
    AgentConnection::factory()->for($this->user)->provider(AgentProvider::OpenRouter)->create();
    $project = Project::factory()->for($this->user)->create(['status' => ProjectStatus::Working]);
    Sandbox::factory()->for($project)->create(['external_id' => 'ctr-1']);

    app(OpenCodeRunner::class)->start($project, $project->messages()->create(['role' => MessageRole::User, 'content' => 'hi']));

    expect(collect($provider->executed)->last()['env']['APP_MCP'])->toBe('');
})->group('AGT-021');

test('the chat names a call to one of the servers as the user named it, with every agent', function () {
    $project = Project::factory()->for($this->user)->create();
    mcpServer($this->user, ['name' => 'Sentry', 'slug' => 'sentry']);
    mcpServer($this->user, ['name' => 'Sentry EU', 'slug' => 'sentry-eu']);

    expect(McpToolLine::claude($project, 'mcp__sentry__search_issues'))->toBe('Using Sentry: search issues')
        ->and(McpToolLine::claude($project, 'mcp__acme__lookupThing'))->toBe('Using acme: lookup thing')
        ->and(McpToolLine::claude($project, 'Bash'))->toBeNull()
        ->and(app(OpenCodeEvents::class)->describeTool(['tool' => 'sentry-eu_get_issue', 'state' => ['status' => 'running']], $project))->toBe('Using Sentry EU: get issue')
        ->and(app(OpenCodeEvents::class)->describeTool(['tool' => 'sentry_get_issue', 'state' => ['status' => 'running']], $project))->toBe('Using Sentry: get issue')
        ->and(app(OpenCodeEvents::class)->describeTool(['tool' => 'bash', 'state' => ['input' => ['command' => 'ls']]], $project))->toBe('Running `ls`')
        ->and(McpToolLine::codex($project, 'sentry', 'search_issues'))->toBe('Using Sentry: search issues')
        ->and(PlainActivity::describe('Using Sentry: search issues'))->toBe('Using Sentry')
        ->and(PlainActivity::describe('Using mcp__acme__lookup'))->toBe('Working on the app');
})->group('AGT-021');
