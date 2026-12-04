<?php

namespace App\Sandbox\Mcp;

use App\Enums\McpServerStatus;
use App\Models\McpServer;
use App\Sandbox\Agents\CallsUserServer;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response as HttpResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Carries an agent's MCP requests (Streamable HTTP) to a person's server, adding its headers or OAuth sign-in on the
 * way, so neither is ever in a sandbox (AGT-021). POST and DELETE pass through and the reply streams back as it comes;
 * the optional server-to-client GET stream is declined, which the MCP spec allows.
 */
class McpProxy
{
    use CallsUserServer;

    /** The request headers an MCP client sends that the server needs. */
    protected const REQUEST_HEADERS = ['Content-Type', 'Accept', 'Mcp-Session-Id', 'Mcp-Protocol-Version', 'Last-Event-ID'];

    /** The response headers the client needs back. */
    protected const RESPONSE_HEADERS = ['Content-Type', 'Mcp-Session-Id', 'Mcp-Protocol-Version'];

    /** How long one request may take: a tool call can run a while. */
    protected const TIMEOUT_SECONDS = 300;

    /** The largest request an agent sends: a tool call's arguments, with room to spare. */
    public const MAX_BYTES = 4_000_000;

    public function __construct(protected McpOAuth $oauth) {}

    protected function serverName(): string
    {
        return __('MCP server');
    }

    /**
     * An `initialize` request, to see whether a server answers and whether it needs a sign-in.
     *
     * @return array<string, mixed>
     */
    public static function probe(): array
    {
        return [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => [
                'protocolVersion' => '2025-06-18',
                'capabilities' => (object) [],
                'clientInfo' => ['name' => config('app.name'), 'version' => '1'],
            ],
        ];
    }

    public function forward(McpServer $server, Request $request): HttpResponse
    {
        if ($request->isMethod('GET')) {
            return response('', 405, ['Allow' => 'POST, DELETE']);
        }

        $token = $server->usesOAuth() ? $this->oauth->accessToken($server) : null;

        if ($server->usesOAuth() && $token === null) {
            return $this->signInAgain($server, $request);
        }

        try {
            $response = $this->send($server, $request, $token);

            // The server refused a token that looked good: renew it once and try again.
            if ($response->status() === 401 && $server->usesOAuth()) {
                if (! $this->oauth->renew($server->fresh())) {
                    return $this->signInAgain($server, $request);
                }

                $response = $this->send($server, $request, $server->fresh()->access_token);
            }
        } catch (ConnectionException|ValidationException) {
            return $this->failure($request, __("Couldn't reach :name. Try again in a minute.", ['name' => $server->name]), 502);
        }

        return $this->relay($response);
    }

    /**
     * @throws ConnectionException
     * @throws ValidationException
     */
    protected function send(McpServer $server, Request $request, ?string $token): Response
    {
        $headers = collect(self::REQUEST_HEADERS)
            ->mapWithKeys(fn (string $name) => [$name => $request->header($name)])
            ->filter(fn ($value) => is_string($value) && $value !== '')
            ->all();

        $pending = $this->request($server->url, $token, self::TIMEOUT_SECONDS)
            ->withHeaders([...$headers, ...($server->headers ?? [])])
            ->withOptions(['stream' => true]);

        return $pending->send($request->method(), $server->url, ['body' => $request->getContent()]);
    }

    /**
     * The server's reply, streamed back as it arrives (a tool's progress and result come as server-sent events).
     */
    protected function relay(Response $response): StreamedResponse
    {
        $headers = collect(self::RESPONSE_HEADERS)
            ->mapWithKeys(fn (string $name) => [$name => $response->header($name)])
            ->filter(fn (string $value) => $value !== '')
            ->all();

        if (str_starts_with($headers['Content-Type'] ?? '', 'text/event-stream')) {
            $headers['Cache-Control'] = 'no-cache';
            $headers['X-Accel-Buffering'] = 'no';
        }

        $body = $response->toPsrResponse()->getBody();

        return response()->stream(function () use ($body) {
            while (! $body->eof()) {
                $chunk = $body->read(8192);

                if ($chunk === '') {
                    continue;
                }

                echo $chunk;

                if (ob_get_level() > 0) {
                    ob_flush();
                }

                flush();
            }
        }, $response->status(), $headers);
    }

    /**
     * The sign-in can't be renewed: tell the agent, as a JSON-RPC error rather than a 401, which would start its own
     * OAuth against OneDrop's address.
     */
    protected function signInAgain(McpServer $server, Request $request): JsonResponse
    {
        if ($server->status !== McpServerStatus::NeedsSignIn) {
            $server->update(['status' => McpServerStatus::NeedsSignIn, 'error' => __('Your sign-in ran out. Sign in again.')]);
        }

        return $this->failure($request, __("The sign-in to :name ran out. Ask the user to sign in to it again in OneDrop's Settings → MCP servers.", ['name' => $server->name]));
    }

    /**
     * A JSON-RPC error for the request's id, which the agent reports as the tool's failure.
     */
    protected function failure(Request $request, string $message, int $status = 200): JsonResponse
    {
        $id = json_decode($request->getContent(), true)['id'] ?? null;

        return response()->json(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => -32001, 'message' => $message]], $status);
    }
}
