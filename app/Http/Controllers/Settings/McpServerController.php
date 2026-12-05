<?php

namespace App\Http\Controllers\Settings;

use App\Enums\McpServerStatus;
use App\Http\Controllers\Controller;
use App\Jobs\SyncMcpRegistry;
use App\Models\McpRegistryServer;
use App\Models\McpServer;
use App\Sandbox\Mcp\McpOAuth;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * The person's MCP servers in their current organization (AGT-021): adding one (signing in to it when it needs it),
 * turning it off or on, signing in again, and removing it.
 */
class McpServerController extends Controller
{
    /**
     * Popular hosted servers that let any app register itself, so OneDrop can sign in to them.
     *
     * @var list<array{name: string, url: string, description: string}>
     */
    public const POPULAR = [
        ['name' => 'Sentry', 'url' => 'https://mcp.sentry.dev/mcp', 'description' => 'Errors and issues'],
        ['name' => 'Linear', 'url' => 'https://mcp.linear.app/mcp', 'description' => 'Issues and projects'],
        ['name' => 'Notion', 'url' => 'https://mcp.notion.com/mcp', 'description' => 'Pages and databases'],
        ['name' => 'Stripe', 'url' => 'https://mcp.stripe.com', 'description' => 'Payments and customers'],
        ['name' => 'Supabase', 'url' => 'https://mcp.supabase.com/mcp', 'description' => 'Databases and projects'],
    ];

    public function __construct(protected McpOAuth $oauth) {}

    public function index(Request $request): Response
    {
        $user = $request->user();
        $organization = $user->currentOrganization();

        return Inertia::render('settings/mcp-servers', [
            'organization' => $organization->name,
            'servers' => McpServer::query()
                ->where('organization_id', $organization->id)
                ->where('user_id', $user->id)
                ->orderBy('name')
                ->get()
                ->map(fn (McpServer $server) => [
                    'id' => $server->id,
                    'name' => $server->name,
                    'url' => $server->url,
                    'enabled' => $server->enabled,
                    'status' => $server->status->value,
                    'error' => $server->error,
                    'signs_in' => $server->usesOAuth(),
                    'headers' => array_keys($server->headers ?? []),
                ]),
            'popular' => self::POPULAR,
        ]);
    }

    /**
     * Search OneDrop's copy of the MCP Registry. An install that has never copied it starts copying it now.
     */
    public function registry(Request $request): JsonResponse
    {
        $words = trim((string) $request->query('q'));

        if (McpRegistryServer::query()->doesntExist()) {
            if (Cache::add('mcp-registry:first-sync', true, now()->addHour())) {
                SyncMcpRegistry::dispatch();
            }

            return response()->json(['servers' => [], 'loading' => true]);
        }

        if (mb_strlen($words) < 2) {
            return response()->json(['servers' => [], 'loading' => false]);
        }

        return response()->json([
            'loading' => false,
            'servers' => McpRegistryServer::query()->search($words)->limit(20)->get()
                ->map(fn (McpRegistryServer $server) => [
                    'name' => $server->name,
                    'title' => $server->title,
                    'description' => $server->description,
                    'url' => $server->url,
                    'website_url' => $server->website_url,
                    'icon_url' => $server->icon_url,
                    'headers' => $server->headers ?? [],
                ]),
        ]);
    }

    /**
     * Add a server: check it answers, and when it needs a sign-in, register OneDrop with it and go sign in.
     */
    public function store(Request $request): HttpResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:60'],
            'url' => ['required', 'url:https,http', 'max:2048'],
            'headers' => ['nullable', 'array', 'max:10'],
            'headers.*.name' => ['required', 'string', 'max:100', 'regex:/^[A-Za-z0-9-]+$/'],
            'headers.*.value' => ['required', 'string', 'max:4000'],
        ], [
            'headers.*.name.regex' => __('A header name has only letters, digits and dashes.'),
        ]);

        $user = $request->user();
        $organization = $user->currentOrganization();
        $url = trim($validated['url']);
        $headers = collect(is_array($validated['headers'] ?? null) ? $validated['headers'] : [])->mapWithKeys(fn (array $header) => [$header['name'] => $header['value']])->all();

        if (! str_starts_with($url, 'https://') && ! config('sandbox.ollama_private_servers')) {
            throw ValidationException::withMessages(['url' => __('Use an https:// address.')]);
        }

        $oauth = $this->oauth->discover($url, $headers);

        $server = McpServer::create([
            'organization_id' => $organization->id,
            'user_id' => $user->id,
            'name' => trim($validated['name']),
            'slug' => McpServer::slugFor($validated['name'], $organization->id, $user->id),
            'url' => $url,
            'headers' => $headers !== [] ? $headers : null,
            'oauth' => $oauth,
            'status' => $oauth ? McpServerStatus::NeedsSignIn : McpServerStatus::Connected,
        ]);

        if ($oauth) {
            return Inertia::location($this->oauth->authorizationUrl($server));
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __(':name connected. Your agents can use it from their next message.', ['name' => $server->name])]);

        return back();
    }

    /**
     * Turn a server off or on.
     */
    public function update(Request $request, McpServer $server): RedirectResponse
    {
        $this->authorizeServer($request, $server);

        $server->update(['enabled' => $request->validate(['enabled' => ['required', 'boolean']])['enabled']]);

        return back();
    }

    /**
     * Sign in to a server again.
     */
    public function signIn(Request $request, McpServer $server): HttpResponse
    {
        $this->authorizeServer($request, $server);
        abort_unless($server->usesOAuth(), 404);

        return Inertia::location($this->oauth->authorizationUrl($server));
    }

    /**
     * Where the server's sign-in page sends the person back.
     */
    public function callback(Request $request): RedirectResponse
    {
        $pending = $this->oauth->pull((string) $request->query('state'));
        $server = $pending ? McpServer::find($pending['server']) : null;

        if ($server === null || $pending['user'] !== $request->user()->id) {
            return $this->backWith('error', __('That sign-in expired. Try again.'));
        }

        if ($request->filled('error')) {
            $server->update(['status' => McpServerStatus::NeedsSignIn, 'error' => (string) ($request->query('error_description') ?: $request->query('error'))]);

            return $this->backWith('error', __("You didn't finish signing in to :name.", ['name' => $server->name]));
        }

        try {
            $this->oauth->exchange($server, (string) $request->query('code'), $pending['verifier']);
        } catch (ValidationException $e) {
            $server->update(['status' => McpServerStatus::NeedsSignIn, 'error' => collect($e->errors())->flatten()->first()]);

            return $this->backWith('error', collect($e->errors())->flatten()->first());
        }

        return $this->backWith('success', __(':name connected. Your agents can use it from their next message.', ['name' => $server->name]));
    }

    public function destroy(Request $request, McpServer $server): RedirectResponse
    {
        $this->authorizeServer($request, $server);

        $server->delete();

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Removed :name.', ['name' => $server->name])]);

        return back();
    }

    protected function authorizeServer(Request $request, McpServer $server): void
    {
        abort_unless($server->user_id === $request->user()->id, 404);
    }

    protected function backWith(string $type, string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => $type, 'message' => $message]);

        return to_route('mcp-servers.index');
    }
}
