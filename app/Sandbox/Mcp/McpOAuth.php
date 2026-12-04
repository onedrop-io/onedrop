<?php

namespace App\Sandbox\Mcp;

use App\Enums\McpServerStatus;
use App\Models\McpServer;
use App\Sandbox\Agents\CallsUserServer;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Signing in to a person's remote MCP server (AGT-021), as the MCP authorization spec has it: find the server's
 * authorization server (protected resource metadata, then its OAuth metadata), register OneDrop with it (dynamic client
 * registration, with OneDrop's own redirect address), sign in with PKCE and the resource indicator, and renew the
 * token before it runs out. Every address goes through CallsUserServer's guard, discovered ones too.
 */
class McpOAuth
{
    use CallsUserServer;

    /** Renew a token this long before it runs out. */
    protected const RENEW_SECONDS = 60;

    protected function serverName(): string
    {
        return __('MCP server');
    }

    /**
     * Whether the server needs a sign-in, and if so, OneDrop registered with its authorization server: what to keep
     * in `oauth`. Null when it answers without one (with the given headers, if any).
     *
     * @param  array<string, string>  $headers
     * @return array{client_id: string, client_secret: string|null, token_endpoint_auth_method: string|null, authorization_endpoint: string, token_endpoint: string, resource: string, scope: string|null}|null
     *
     * @throws ValidationException when it can't be reached, refuses the headers, or can't be signed in to
     */
    public function discover(string $url, array $headers = []): ?array
    {
        $probe = $this->send(fn () => $this->guarded($url)->withHeaders([
            ...$headers,
            'Accept' => 'application/json, text/event-stream',
        ])->post($url, McpProxy::probe()), $url);

        if ($probe->status() !== 401 && $probe->status() !== 403) {
            if ($probe->successful()) {
                return null;
            }

            throw ValidationException::withMessages([
                'url' => __(':host answered :status. Check the address is the server\'s MCP address (it often ends in /mcp).', [
                    'host' => parse_url($url, PHP_URL_HOST), 'status' => $probe->status(),
                ]),
            ]);
        }

        if ($headers !== []) {
            throw ValidationException::withMessages(['headers' => __(':host refused those headers.', ['host' => parse_url($url, PHP_URL_HOST)])]);
        }

        $challenge = $this->challenge($probe->header('WWW-Authenticate'));
        $resource = $this->protectedResource($url, $challenge['resource_metadata'] ?? null);
        $issuer = is_string($resource['authorization_servers'][0] ?? null) ? $resource['authorization_servers'][0] : $this->origin($url);
        $metadata = $this->authorizationServer($issuer);

        if (! is_string($metadata['registration_endpoint'] ?? null)) {
            throw ValidationException::withMessages([
                'url' => __(':host only lets apps it already knows sign in, so OneDrop can\'t. If it takes a key, add it with the key in a header.', ['host' => parse_url($url, PHP_URL_HOST)]),
            ]);
        }

        $client = $this->register($metadata['registration_endpoint'], $url);
        $scope = $challenge['scope'] ?? (is_array($resource['scopes_supported'] ?? null) ? implode(' ', $resource['scopes_supported']) : null);

        return [
            'client_id' => $client['client_id'],
            'client_secret' => $client['client_secret'] ?? null,
            'token_endpoint_auth_method' => $client['token_endpoint_auth_method'] ?? null,
            'authorization_endpoint' => $metadata['authorization_endpoint'],
            'token_endpoint' => $metadata['token_endpoint'],
            'resource' => is_string($resource['resource'] ?? null) ? $resource['resource'] : $url,
            'scope' => $scope !== '' ? $scope : null,
        ];
    }

    /**
     * Where to send the person to sign in, remembering what the callback needs under a one-time state.
     */
    public function authorizationUrl(McpServer $server): string
    {
        $state = Str::random(40);
        $verifier = Str::random(64);

        Cache::put("mcp-oauth:{$state}", ['server' => $server->id, 'user' => $server->user_id, 'verifier' => $verifier], now()->addMinutes(15));

        $query = http_build_query(array_filter([
            'response_type' => 'code',
            'client_id' => $server->oauth['client_id'],
            'redirect_uri' => self::redirectUri(),
            'state' => $state,
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
            'resource' => $server->oauth['resource'],
            'scope' => $server->oauth['scope'] ?? null,
        ]), '', '&', PHP_QUERY_RFC3986);

        $endpoint = $server->oauth['authorization_endpoint'];

        return $endpoint.(str_contains($endpoint, '?') ? '&' : '?').$query;
    }

    /**
     * The sign-in a callback's state stands for, once: the server and the PKCE verifier.
     *
     * @return array{server: int, user: int, verifier: string}|null
     */
    public function pull(string $state): ?array
    {
        return Cache::pull("mcp-oauth:{$state}");
    }

    /**
     * Trade the callback's code for tokens and keep them; the server is connected.
     *
     * @throws ValidationException when the authorization server refuses the code
     */
    public function exchange(McpServer $server, string $code, string $verifier): void
    {
        $response = $this->tokenRequest($server, [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => self::redirectUri(),
            'code_verifier' => $verifier,
        ]);

        if (! $response->successful() || ! is_string($response->json('access_token'))) {
            throw ValidationException::withMessages([
                'url' => __(':host didn\'t accept the sign-in: :error', [
                    'host' => parse_url($server->url, PHP_URL_HOST),
                    'error' => $response->json('error_description') ?? $response->json('error') ?? $response->status(),
                ]),
            ]);
        }

        $this->keep($server, $response);
    }

    /**
     * The server's current access token, renewed first when it's about to run out; null when it can't be (the server
     * then needs a sign-in again). Renewals are one at a time, so a rotating refresh token is only used once.
     */
    public function accessToken(McpServer $server): ?string
    {
        if (! $this->expiring($server)) {
            return $server->access_token;
        }

        return Cache::lock("mcp-oauth-renew:{$server->id}", 30)->block(20, function () use ($server) {
            $server->refresh();

            // Another request renewed it while this one waited.
            if (! $this->expiring($server)) {
                return $server->access_token;
            }

            return $this->renew($server) ? $server->access_token : null;
        });
    }

    /**
     * Renew the sign-in now (the server refused the current token), or mark the server as needing a sign-in.
     */
    public function renew(McpServer $server): bool
    {
        if ($server->refresh_token === null) {
            $this->signedOut($server);

            return false;
        }

        try {
            $response = $this->tokenRequest($server, ['grant_type' => 'refresh_token', 'refresh_token' => $server->refresh_token]);
        } catch (ValidationException) {
            return false;
        }

        if (! $response->successful() || ! is_string($response->json('access_token'))) {
            // A refused refresh token won't work later either; a server error might.
            if ($response->clientError()) {
                $this->signedOut($server);
            }

            return false;
        }

        $this->keep($server, $response);

        return true;
    }

    /**
     * Where authorization servers send the person back: OneDrop's own address (never `localhost`).
     */
    public static function redirectUri(): string
    {
        return route('mcp-servers.callback');
    }

    /**
     * A guarded request to an address of the server's (or its authorization server's).
     *
     * @throws ValidationException
     */
    protected function guarded(string $url, int $timeout = 15): PendingRequest
    {
        if (! in_array(parse_url($url, PHP_URL_SCHEME), ['https', 'http'], true)) {
            throw ValidationException::withMessages(['url' => __('Use an https:// address.')]);
        }

        return $this->request($url, null, $timeout);
    }

    /**
     * @param  callable(): Response  $call
     *
     * @throws ValidationException when it can't be reached
     */
    protected function send(callable $call, string $url): Response
    {
        try {
            return $call();
        } catch (ConnectionException) {
            throw ValidationException::withMessages([
                'url' => __("Couldn't reach :host.", ['host' => parse_url($url, PHP_URL_HOST)]),
            ]);
        }
    }

    /**
     * The parameters of a `WWW-Authenticate: Bearer …` challenge (resource_metadata, scope…).
     *
     * @return array<string, string>
     */
    protected function challenge(?string $header): array
    {
        preg_match_all('/([a-z_]+)="([^"]*)"/i', (string) $header, $matches, PREG_SET_ORDER);

        return collect($matches)->mapWithKeys(fn (array $match) => [strtolower($match[1]) => $match[2]])->all();
    }

    /**
     * The server's protected resource metadata (RFC 9728): from the challenge, else its well-known addresses. Empty
     * when it has none (older servers are their own authorization server).
     *
     * @return array<string, mixed>
     */
    protected function protectedResource(string $url, ?string $metadataUrl): array
    {
        $path = rtrim((string) parse_url($url, PHP_URL_PATH), '/');
        $candidates = array_values(array_unique(array_filter([
            $metadataUrl,
            $path !== '' ? $this->origin($url).'/.well-known/oauth-protected-resource'.$path : null,
            $this->origin($url).'/.well-known/oauth-protected-resource',
        ])));

        return $this->firstJson($candidates, 'authorization_servers') ?? [];
    }

    /**
     * The authorization server's metadata (RFC 8414, or OpenID's), else the endpoints the 2025-03-26 MCP spec assumes.
     *
     * @return array<string, mixed>
     */
    protected function authorizationServer(string $issuer): array
    {
        $origin = $this->origin($issuer);
        $path = rtrim((string) parse_url($issuer, PHP_URL_PATH), '/');
        $candidates = $path !== ''
            ? ["{$origin}/.well-known/oauth-authorization-server{$path}", "{$origin}/.well-known/openid-configuration{$path}", "{$origin}{$path}/.well-known/openid-configuration"]
            : ["{$origin}/.well-known/oauth-authorization-server", "{$origin}/.well-known/openid-configuration"];

        $metadata = $this->firstJson($candidates, 'authorization_endpoint');

        if ($metadata !== null && is_string($metadata['token_endpoint'] ?? null)) {
            return $metadata;
        }

        return [
            'authorization_endpoint' => "{$origin}/authorize",
            'token_endpoint' => "{$origin}/token",
            'registration_endpoint' => "{$origin}/register",
        ];
    }

    /**
     * Register OneDrop as a client of the authorization server, with its own redirect address.
     *
     * @return array{client_id: string, client_secret?: string, token_endpoint_auth_method?: string}
     *
     * @throws ValidationException when it refuses
     */
    protected function register(string $endpoint, string $url): array
    {
        $response = $this->send(fn () => $this->guarded($endpoint)->post($endpoint, [
            'client_name' => config('app.name'),
            'client_uri' => config('app.url'),
            'redirect_uris' => [self::redirectUri()],
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'none',
        ]), $endpoint);

        if (! $response->successful() || ! is_string($response->json('client_id'))) {
            throw ValidationException::withMessages([
                'url' => __(':host wouldn\'t let OneDrop sign in: :error', [
                    'host' => parse_url($url, PHP_URL_HOST),
                    'error' => $response->json('error_description') ?? $response->json('error') ?? $response->status(),
                ]),
            ]);
        }

        return array_filter([
            'client_id' => $response->json('client_id'),
            'client_secret' => $response->json('client_secret'),
            'token_endpoint_auth_method' => $response->json('token_endpoint_auth_method'),
        ], fn ($value) => is_string($value));
    }

    /**
     * The first of the addresses that answers with JSON holding $key.
     *
     * @param  list<string>  $urls
     * @return array<string, mixed>|null
     */
    protected function firstJson(array $urls, string $key): ?array
    {
        foreach ($urls as $url) {
            try {
                $response = $this->guarded($url, 10)->get($url);
            } catch (ConnectionException|ValidationException) {
                continue;
            }

            if ($response->successful() && is_array($response->json()) && $response->json($key) !== null) {
                return $response->json();
            }
        }

        return null;
    }

    /**
     * A request to the token endpoint, authenticated as the registered client.
     *
     * @param  array<string, string>  $fields
     *
     * @throws ValidationException when it can't be reached
     */
    protected function tokenRequest(McpServer $server, array $fields): Response
    {
        $oauth = $server->oauth;
        $endpoint = $oauth['token_endpoint'];
        $secret = $oauth['client_secret'] ?? null;
        $request = $this->guarded($endpoint)->asForm();
        $fields = [...$fields, 'client_id' => $oauth['client_id'], 'resource' => $oauth['resource']];

        if ($secret !== null) {
            if (($oauth['token_endpoint_auth_method'] ?? null) === 'client_secret_post') {
                $fields['client_secret'] = $secret;
            } else {
                $request = $request->withBasicAuth($oauth['client_id'], $secret);
            }
        }

        return $this->send(fn () => $request->post($endpoint, $fields), $endpoint);
    }

    /**
     * Keep a token response's tokens (a refresh that sends no new refresh token keeps the old one).
     */
    protected function keep(McpServer $server, Response $response): void
    {
        $expiresIn = $response->json('expires_in');

        $server->update([
            'access_token' => $response->json('access_token'),
            'refresh_token' => $response->json('refresh_token') ?? $server->refresh_token,
            'token_expires_at' => is_numeric($expiresIn) ? now()->addSeconds((int) $expiresIn) : null,
            'status' => McpServerStatus::Connected,
            'error' => null,
        ]);
    }

    protected function signedOut(McpServer $server): void
    {
        $server->update([
            'access_token' => null,
            'status' => McpServerStatus::NeedsSignIn,
            'error' => __('Your sign-in ran out. Sign in again.'),
        ]);
    }

    protected function expiring(McpServer $server): bool
    {
        return $server->access_token === null
            || ($server->token_expires_at !== null && $server->token_expires_at->lt(now()->addSeconds(self::RENEW_SECONDS)));
    }

    protected function origin(string $url): string
    {
        $parts = parse_url($url);
        $port = isset($parts['port']) ? ":{$parts['port']}" : '';

        return ($parts['scheme'] ?? 'https').'://'.($parts['host'] ?? '').$port;
    }
}
