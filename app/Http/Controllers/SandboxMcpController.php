<?php

namespace App\Http\Controllers;

use App\Models\McpServer;
use App\Models\Sandbox;
use App\Sandbox\Mcp\McpProxy;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Called by an agent in a sandbox, with its run's events token, to reach one of the project owner's MCP servers
 * (AGT-021); McpProxy adds the server's headers or sign-in on the way.
 */
class SandboxMcpController extends Controller
{
    public function __invoke(Request $request, Sandbox $sandbox, McpServer $server, McpProxy $proxy): Response
    {
        $project = $sandbox->project;

        abort_unless($project !== null && $this->runningTurn($request, $sandbox), 401);
        // Only the owner's own servers, in the project's organization, and only while turned on and connected.
        abort_unless(McpServer::query()->usableIn($project)->whereKey($server->id)->exists(), 404);
        abort_if(strlen($request->getContent()) > McpProxy::MAX_BYTES, 413);

        $sandbox->markActive();

        return $proxy->forward($server, $request);
    }

    /**
     * Whether the caller holds the token of a run in this sandbox: the main chat's (the sandbox's), or a task's.
     */
    protected function runningTurn(Request $request, Sandbox $sandbox): bool
    {
        $token = $request->bearerToken();

        if ($token === null || $token === '') {
            return false;
        }

        return $sandbox->acceptsEventsToken($token)
            || $sandbox->project->tasks()->where('events_token_hash', hash('sha256', $token))->exists();
    }
}
