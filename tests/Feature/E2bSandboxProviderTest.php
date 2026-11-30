<?php

use App\Jobs\BuildSandboxTemplate;
use App\Jobs\SettleSandboxPause;
use App\Models\ProjectSnapshot;
use App\Models\Sandbox;
use App\Models\SystemSetting;
use App\Models\User;
use App\Sandbox\Gateway;
use App\Sandbox\GitHubActionsToken;
use App\Sandbox\Providers\E2bSandboxProvider;
use App\Sandbox\Providers\FakeSandboxProvider;
use App\Sandbox\Providers\RuntimeSandboxProvider;
use App\Sandbox\SandboxException;
use App\Sandbox\SandboxProvider;
use App\Sandbox\SandboxSpec;
use App\Sandbox\SandboxTemplates;
use App\Sandbox\SandboxWaitLimit;
use App\Sandbox\TemporarySandboxException;
use Firebase\JWT\JWT;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Inertia\Testing\AssertableInertia;

const E2B_API = 'https://api.e2b.app';
const E2B_ID = 'i3orqfjc7ynxe7bus57zo';
const E2B_ENVD = 'https://49983-'.E2B_ID.'.e2b.app';

beforeEach(function () {
    Http::preventStrayRequests();

    $this->e2b = new E2bSandboxProvider([
        'api_key' => 'e2b-test-key',
        'url' => E2B_API,
        'domain' => 'e2b.app',
        'image' => 'onedrop-sandbox',
        'idle_seconds' => 120,
        'nested_docker' => 'on',
    ]);
});

/**
 * envd's answer to a process start: Connect frames (a flags byte, a big-endian length, JSON), then the end of stream.
 *
 * @param  list<array<string, mixed>>  $events
 */
function envdStream(array $events, ?array $error = null): string
{
    $frames = '';

    foreach ($events as $event) {
        $json = json_encode(['event' => $event]);
        $frames .= pack('CN', 0, strlen($json)).$json;
    }

    $end = json_encode($error ? ['error' => $error] : (object) []);

    return $frames.pack('CN', 2, strlen($end)).$end;
}

function envdRan(string $stdout = '', string $stderr = '', int $exitCode = 0): string
{
    return envdStream([
        ['start' => ['pid' => 42]],
        ...($stdout !== '' ? [['data' => ['stdout' => base64_encode($stdout)]]] : []),
        ...($stderr !== '' ? [['data' => ['stderr' => base64_encode($stderr)]]] : []),
        // Protobuf's JSON leaves a zero exit code out.
        ['end' => array_filter(['exitCode' => $exitCode, 'exited' => true])],
    ]);
}

function e2bTemplates(string $status = 'ready', string $build = 'build-7'): array
{
    return [['templateID' => 'tpl1', 'buildID' => $build, 'aliases' => ['onedrop-sandbox'], 'buildStatus' => $status]];
}

function e2bConnected(): array
{
    return ['sandboxID' => E2B_ID, 'envdAccessToken' => 'envd-secret', 'trafficAccessToken' => 'traffic-secret'];
}

/**
 * The envd request's process, decoded from its Connect frame.
 *
 * @return array<string, mixed>
 */
function envdProcess(Request $request): array
{
    return json_decode(substr($request->body(), 5), true)['process'];
}

test('create starts a private, auto-pausing sandbox from the current template build and hands it its settings in a private file', function () {
    Http::fake([
        E2B_API.'/templates' => Http::response(e2bTemplates()),
        E2B_API.'/v2/sandboxes' => Http::response(e2bConnected()),
        E2B_ENVD.'/files*' => Http::response([['path' => E2bSandboxProvider::ENV_FILE]]),
        E2B_ENVD.'/process.Process/Start' => Http::response(envdRan()),
    ]);

    $id = $this->e2b->create(new SandboxSpec('onedrop-project-1-x', ['ANTHROPIC_API_KEY' => "sk-it's-secret"], 8000, shellPort: 7681));

    expect($id)->toBe(E2B_ID);

    Http::assertSent(fn (Request $request) => $request->url() === E2B_API.'/v2/sandboxes'
        && $request->hasHeader('X-API-Key', 'e2b-test-key')
        && $request['templateID'] === 'onedrop-sandbox'
        && $request['secure'] === true
        && $request['network'] === ['allowPublicTraffic' => false]
        && $request['autoPause'] === true
        && $request['autoResume'] === ['enabled' => true]
        && $request['timeout'] === 600
        && $request['metadata'][E2bSandboxProvider::BUILD_METADATA] === 'build-7'
        && $request['metadata'][E2bSandboxProvider::DOCKER_METADATA] === 'on'
        && ! str_contains($request->body(), 'sk-it'));

    Http::assertSent(fn (Request $request) => str_starts_with($request->url(), E2B_ENVD.'/files')
        && str_contains(urldecode($request->url()), 'path='.E2bSandboxProvider::ENV_FILE)
        && $request->hasHeader('X-Access-Token', 'envd-secret')
        && $request->hasHeader('Authorization', 'Basic '.base64_encode('sandbox:'))
        && str_contains($request->body(), "ANTHROPIC_API_KEY='sk-it'\\''s-secret'")
        && str_contains($request->body(), "ONEDROP_DOCKER='1'"));

    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/process.Process/Start') && envdProcess($request)['args'] === ['--kill-after=5', '120', 'chmod', '600', E2bSandboxProvider::ENV_FILE]);
    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/process.Process/Start') && envdProcess($request)['args'] === ['--kill-after=5', '120', '/opt/onedrop/restart']);
})->group('SBX-014');

test('the spec\'s tags go into E2B\'s metadata, without overriding the app\'s own', function () {
    Http::fake([
        E2B_API.'/templates' => Http::response(e2bTemplates()),
        E2B_API.'/v2/sandboxes' => Http::response(e2bConnected()),
        E2B_ENVD.'/files*' => Http::response([['path' => E2bSandboxProvider::ENV_FILE]]),
        E2B_ENVD.'/process.Process/Start' => Http::response(envdRan()),
    ]);

    $this->e2b->create(new SandboxSpec('onedrop-project-1-x', labels: [
        'onedrop_user' => 'owner@example.com',
        'onedrop_project' => '1',
        'onedrop_task' => '7',
        E2bSandboxProvider::BUILD_METADATA => 'spoofed',
    ]));

    Http::assertSent(fn (Request $request) => $request->url() === E2B_API.'/v2/sandboxes'
        && $request['metadata']['onedrop_user'] === 'owner@example.com'
        && $request['metadata']['onedrop_project'] === '1'
        && $request['metadata']['onedrop_task'] === '7'
        && $request['metadata']['name'] === 'onedrop-project-1-x'
        && $request['metadata'][E2bSandboxProvider::BUILD_METADATA] === 'build-7');
})->group('SBX-017');

test('a template without a finished build says to build it, and makes no sandbox', function (array $templates, string $message) {
    Http::fake([E2B_API.'/templates' => Http::response($templates)]);

    expect(fn () => $this->e2b->checkImage())->toThrow(SandboxException::class, $message);
    Http::assertSentCount(1);
})->with([
    'none' => [[], "isn't on E2B yet. Run `php artisan sandbox:build-image`."],
    'still building' => [e2bTemplates('building', '00000000-0000-0000-0000-000000000000'), 'has no finished build on E2B yet'],
])->group('SBX-014');

test('exec runs the command as the sandbox user in the project, with its env in the body, and reads the streamed output', function () {
    Http::fake([
        E2B_API.'/v2/sandboxes/'.E2B_ID.'/connect' => Http::response(e2bConnected()),
        E2B_ENVD.'/process.Process/Start' => Http::response(envdRan('out', 'err', 3)),
    ]);

    $result = $this->e2b->exec(E2B_ID, ['bash', '-c', 'echo "$1"', 'x', "it's"], ['OPENAI_API_KEY' => 'sk-secret']);

    expect($result->exitCode)->toBe(3)->and($result->output)->toBe('out')->and($result->errorOutput)->toBe('err');

    Http::assertSent(function (Request $request) {
        if (! str_ends_with($request->url(), '/process.Process/Start')) {
            return false;
        }

        $process = envdProcess($request);

        return $process['cmd'] === 'timeout'
            && $process['args'] === ['--kill-after=5', '120', 'bash', '-c', 'echo "$1"', 'x', "it's"]
            && $process['envs'] === [...E2bSandboxProvider::IMAGE_ENV, 'HOME' => '/home/sandbox', 'OPENAI_API_KEY' => 'sk-secret']
            && $process['cwd'] === '/workspace'
            && $request->hasHeader('Authorization', 'Basic '.base64_encode('sandbox:'))
            && $request->hasHeader('Content-Type', 'application/connect+json')
            && $request->hasHeader('Keepalive-Ping-Interval', '50');
    });
})->group('SBX-014');

test('every process gets the image\'s ENV, which E2B leaves out of a template made from it', function () {
    preg_match_all('/^ENV ((?:.*\\\\\n)*.*)$/m', file_get_contents(base_path('docker/sandbox/Dockerfile')), $lines);
    preg_match_all('/([A-Z_]+)=(\S+)/', str_replace("\\\n", ' ', implode(' ', $lines[1])), $pairs);

    expect(E2bSandboxProvider::IMAGE_ENV)->toBe(array_combine($pairs[1], $pairs[2]));
})->group('SBX-014', 'GIT-016');

test('a zero exit code, root, a detached command and a command that ran too long', function () {
    Http::fake([
        E2B_API.'/v2/sandboxes/'.E2B_ID.'/connect' => Http::response(e2bConnected()),
        E2B_ENVD.'/process.Process/Start' => Http::sequence()
            ->push(envdRan('fine'))
            ->push(envdRan())
            ->push(envdRan('partial', '', 124)),
    ]);

    expect($this->e2b->exec(E2B_ID, ['true'], root: true)->exitCode)->toBe(0)
        ->and($this->e2b->exec(E2B_ID, ['node', '/opt/onedrop/forwarder.mjs'], detach: true)->successful())->toBeTrue();

    $slow = $this->e2b->exec(E2B_ID, ['sleep', '999']);

    expect($slow->exitCode)->toBe(124)->and($slow->errorOutput)->toContain('Timed out after 120 seconds');

    $starts = Http::recorded()->map(fn (array $pair) => $pair[0])->filter(fn (Request $request) => str_ends_with($request->url(), '/process.Process/Start'))->values();

    expect($starts[0]->header('Authorization')[0])->toBe('Basic '.base64_encode('root:'))
        ->and(envdProcess($starts[0])['envs']['HOME'])->toBe('/root')
        // Started in the background, so it outlives the call.
        ->and(envdProcess($starts[1]))->toMatchArray(['cmd' => '/bin/bash', 'args' => ['-c', 'setsid nohup "$@" >/dev/null 2>&1 < /dev/null &', 'onedrop-detach', 'node', '/opt/onedrop/forwarder.mjs']]);
    // The sandbox's tokens are asked for once.
    Http::assertSentCount(4);
})->group('SBX-014');

test('envd\'s errors say what failed', function () {
    Http::fake([
        E2B_API.'/v2/sandboxes/'.E2B_ID.'/connect' => Http::response(e2bConnected()),
        E2B_ENVD.'/process.Process/Start' => Http::response(envdStream([], ['code' => 'not_found', 'message' => 'executable file not found'])),
    ]);

    expect(fn () => $this->e2b->exec(E2B_ID, ['nope']))->toThrow(SandboxException::class, 'E2B: executable file not found');
})->group('SBX-014');

test('previews are private links whose token the gateway sends as E2B\'s header; SSH has none', function () {
    Http::fake([E2B_API.'/v2/sandboxes/'.E2B_ID.'/connect' => Http::response(e2bConnected())]);

    $url = $this->e2b->previewUrl(E2B_ID, 8000);

    expect($url)->toBe('https://8000-'.E2B_ID.'.e2b.app/?e2b_traffic_token=traffic-secret')
        ->and($this->e2b->previewUrl(E2B_ID, (int) config('sandbox.ssh_port')))->toBeNull()
        ->and(Gateway::PROVIDER_TOKENS[E2bSandboxProvider::TRAFFIC_TOKEN])->toBe('e2b-traffic-access-token');
})->group('SBX-014');

test('suspend pauses it (an already paused one is fine)', function () {
    Http::fake([E2B_API.'/sandboxes/'.E2B_ID.'/pause' => Http::sequence()->push('', 204)->push(['code' => 409, 'message' => 'already paused'], 409)]);

    $this->e2b->suspend(E2B_ID);
    $this->e2b->suspend(E2B_ID);

    Http::assertSentCount(2);
})->group('SBX-014');

test('someone using it puts its pause off two minutes, a visit with no workspace open only a minute', function () {
    Cache::flush();
    Http::fake([E2B_API.'/sandboxes/'.E2B_ID.'/timeout' => Http::response('', 204)]);

    expect($this->e2b->wake(E2B_ID))->toBeFalse()
        ->and($this->e2b->wake(E2B_ID, briefly: true))->toBeFalse();

    expect(Http::recorded()->map(fn (array $sent) => $sent[0]['timeout'])->all())->toBe([120, 60]);
})->group('SBX-014');

test('someone\'s use never brings the pause sooner than an agent run or a file transfer needs', function () {
    Cache::flush();
    Http::fake([E2B_API.'/sandboxes/'.E2B_ID.'/timeout' => Http::response('', 204)]);

    $this->e2b->holdAwake(E2B_ID);
    $this->e2b->wake(E2B_ID, briefly: true);
    $this->e2b->releaseAwake(E2B_ID, soon: false);
    Cache::put('e2b-transfer:'.E2B_ID, true, 60);
    $this->e2b->wake(E2B_ID, briefly: true);

    expect(Http::recorded()->map(fn (array $sent) => $sent[0]['timeout'])->all())
        ->toBe([3600, 3600, 120, E2bSandboxProvider::TRANSFER_SECONDS + E2bSandboxProvider::EXEC_SECONDS]);
})->group('SBX-014');

test('a sandbox from an older template build, or made before Docker was turned on or off, is outdated', function (array $metadata, bool $outdated) {
    Http::fake([
        E2B_API.'/templates' => Http::response(e2bTemplates()),
        E2B_API.'/sandboxes/'.E2B_ID => Http::response(['sandboxID' => E2B_ID, 'metadata' => $metadata]),
    ]);

    expect($this->e2b->isOutdated(E2B_ID))->toBe($outdated);
})->with([
    'current' => [[E2bSandboxProvider::BUILD_METADATA => 'build-7', E2bSandboxProvider::DOCKER_METADATA => 'on'], false],
    'older build' => [[E2bSandboxProvider::BUILD_METADATA => 'build-6', E2bSandboxProvider::DOCKER_METADATA => 'on'], true],
    'no Docker' => [[E2bSandboxProvider::BUILD_METADATA => 'build-7', E2bSandboxProvider::DOCKER_METADATA => 'off'], true],
])->group('SBX-014');

test('destroy deletes it, and one that is already gone is fine', function () {
    Http::fake([E2B_API.'/sandboxes/'.E2B_ID => Http::sequence()->push('', 204)->push(['code' => 404, 'message' => 'not found'], 404)]);

    $this->e2b->destroy(E2B_ID);
    $this->e2b->destroy(E2B_ID);

    Http::assertSent(fn (Request $request) => $request->method() === 'DELETE');
    Http::assertSentCount(2);
})->group('SBX-014');

test('a busy E2B is waited on, other refusals say what E2B said', function () {
    Http::fake([E2B_API.'/sandboxes/'.E2B_ID.'/pause' => Http::sequence()
        ->push(['code' => 429, 'message' => 'rate limited'], 429)->push(['code' => 429, 'message' => 'rate limited'], 429)
        ->push(['code' => 429, 'message' => 'rate limited'], 429)->push(['code' => 429, 'message' => 'rate limited'], 429)
        ->push(['code' => 403, 'message' => 'Team is blocked'], 403)]);
    Sleep::fake();

    expect(fn () => $this->e2b->suspend(E2B_ID))->toThrow(TemporarySandboxException::class, 'E2B is busy right now')
        ->and(fn () => $this->e2b->suspend(E2B_ID))->toThrow(SandboxException::class, 'E2B: Team is blocked');
})->group('SBX-014');

test('in a web request, nothing waits on E2B once the request has no time left', function () {
    app(SandboxWaitLimit::class)->start(0);
    Http::fake();

    expect(fn () => $this->e2b->suspend(E2B_ID))->toThrow(TemporarySandboxException::class, RuntimeSandboxProvider::NO_ANSWER);
    Http::assertNothingSent();
})->group('SBX-014');

test('E2B\'s list of running sandboxes says which are awake, page by page, without touching any', function () {
    Http::fake([
        E2B_API.'/v2/sandboxes?*' => Http::sequence()
            ->push([['sandboxID' => 'e2b-1', 'state' => 'running'], ['sandboxID' => 'other', 'state' => 'running']], 200, ['x-next-token' => 'page-2'])
            ->push([['sandboxID' => 'e2b-3', 'state' => 'running']]),
    ]);

    expect($this->e2b->running(['e2b-1', 'e2b-2', 'e2b-3']))->toBe(['e2b-1', 'e2b-3']);
    Http::assertSent(fn (Request $request) => str_contains($request->url(), 'state=running') && $request->hasHeader('X-API-Key', 'e2b-test-key'));
    Http::assertSent(fn (Request $request) => str_contains($request->url(), 'nextToken=page-2'));
    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'connect') || str_contains($request->url(), '49983-'));
})->group('SBX-014');

test('using a sandbox on E2B keeps it awake; other providers\' sandboxes aren\'t asked', function () {
    $provider = new class extends FakeSandboxProvider
    {
        /** @var list<string> */
        public array $touched = [];

        public function wake(string $id, bool $briefly = false): bool
        {
            $this->touched[] = $id;

            return false;
        }
    };
    app()->instance(SandboxProvider::class, $provider);
    $this->withoutDefer();
    $e2b = Sandbox::factory()->create(['provider' => 'e2b', 'external_id' => 'e2b-1', 'last_active_at' => now()->subMinute()]);
    $runtime = Sandbox::factory()->create(['provider' => 'runtime', 'external_id' => 'rt-1', 'last_active_at' => now()->subMinute()]);

    $e2b->markActive();
    $runtime->markActive();

    expect($provider->touched)->toBe(['e2b-1']);
})->group('SBX-014');

test('building on E2B asks E2B to make the template from the published sandbox image as it is now, at the configured size', function () {
    config(['sandbox.provider' => 'e2b', 'sandbox.providers.e2b.api_key' => 'e2b-secret', 'sandbox.providers.e2b.vcpu' => 4, 'sandbox.providers.e2b.memory_mib' => 8192]);
    Http::fake([
        E2B_API.'/v3/templates' => Http::response(['templateID' => 'tpl1', 'buildID' => 'build-8']),
        E2B_API.'/v2/templates/tpl1/builds/build-8' => Http::response('', 202),
    ]);

    $this->artisan('sandbox:build-image')->assertSuccessful()->expectsOutputToContain('E2B is building onedrop-sandbox');

    Http::assertSent(fn (Request $request) => $request->url() === E2B_API.'/v3/templates'
        && $request->hasHeader('X-API-Key', 'e2b-secret')
        && $request['name'] === 'onedrop-sandbox' && $request['cpuCount'] === 4 && $request['memoryMB'] === 8192);
    Http::assertSent(fn (Request $request) => $request->url() === E2B_API.'/v2/templates/tpl1/builds/build-8'
        && $request['fromImage'] === 'ghcr.io/onedrop-io/onedrop-sandbox:latest'
        && str_starts_with($request['startCmd'], "env 'LANG=C.UTF-8' ")
        && str_contains($request['startCmd'], " 'PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin:/opt/onedrop/lazy' ")
        && str_ends_with($request['startCmd'], ' /opt/onedrop/start.sh')
        && $request['steps'][0] === ['type' => 'USER', 'args' => ['sandbox'], 'force' => false]
        && $request['force'] === true);
    expect(SystemSetting::group(SandboxTemplates::SETTING)['e2b']['build_id'])->toBe('build-8');
})->group('SBX-014');

test('saving a new E2B size builds its image again; saving the same doesn\'t; Settings shows how the build is doing', function () {
    Queue::fake([BuildSandboxTemplate::class]);
    fakeSandboxImages();
    config(['sandbox.provider' => 'runtime', 'sandbox.providers.runtime.api_key' => 'rt-key']);
    // This file stops requests nothing fakes; the page would otherwise ask Vite's SSR server.
    config(['inertia.ssr.enabled' => false]);
    $admin = User::factory()->admin()->create();

    $this->actingAs($admin)->put(route('admin.sandboxes.update', 'e2b'), ['enabled' => true, 'api_key' => 'e2b-key', 'vcpu' => 4, 'memory_mib' => 8192]);
    Queue::assertPushed(BuildSandboxTemplate::class, fn ($job) => $job->provider === 'e2b');

    // Built with these settings: saving them again builds nothing.
    SystemSetting::put(SandboxTemplates::SETTING, ['e2b' => ['template_id' => 'tpl1', 'build_id' => 'build-8', 'status' => 'building', 'settings' => (fn () => $this->settings('e2b'))->call(app(SandboxTemplates::class))]]);
    Queue::fake([BuildSandboxTemplate::class]);
    $this->actingAs($admin)->put(route('admin.sandboxes.update', 'e2b'), ['enabled' => true, 'vcpu' => 4, 'memory_mib' => 8192]);
    Queue::assertNotPushed(BuildSandboxTemplate::class);

    Http::fake([E2B_API.'/templates/tpl1/builds/build-8/status*' => Http::response(['status' => 'error', 'reason' => ['message' => 'cpuCount above your plan']])]);
    $this->actingAs($admin)->get(route('admin.sandboxes.index'))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('templateBuilds.e2b.status', 'error')->where('templateBuilds.e2b.reason', 'cpuCount above your plan'));

    // A failed build is tried again by saving.
    $this->actingAs($admin)->put(route('admin.sandboxes.update', 'e2b'), ['enabled' => true]);
    Queue::assertPushed(BuildSandboxTemplate::class);
})->group('SBX-014', 'ADMIN-002');

test('a build E2B won\'t start is a failed build, and Settings says why', function () {
    fakeSandboxImages();
    config(['sandbox.provider' => 'e2b', 'sandbox.providers.e2b.api_key' => 'e2b-key', 'sandbox.providers.e2b.disk_mib' => 40000, 'inertia.ssr.enabled' => false]);
    SystemSetting::put(SandboxTemplates::SETTING, ['e2b' => ['template_id' => 'tpl1', 'build_id' => 'build-7', 'status' => 'ready', 'settings' => []]]);
    Http::fake([E2B_API.'/v3/templates' => Http::response(['message' => "Minimum free disk can't be higher than 25600 MiB"], 400)]);

    expect(fn () => (new BuildSandboxTemplate('e2b'))->handle(app(SandboxTemplates::class)))->toThrow(SandboxException::class);

    $this->actingAs(User::factory()->admin()->create())->get(route('admin.sandboxes.index'))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('templateBuilds.e2b.status', 'error')
            ->where('templateBuilds.e2b.reason', fn (string $reason) => str_contains($reason, '25600 MiB')));
    expect(app(SandboxTemplates::class)->needsBuild('e2b'))->toBeTrue();
})->group('SBX-014', 'ADMIN-002');

test('GitHub\'s workflow saying a sandbox image was published builds E2B\'s again, if it proves it\'s this repository\'s', function () {
    Queue::fake([BuildSandboxTemplate::class]);
    config(['sandbox.providers.e2b.api_key' => 'e2b-key', 'app.url' => 'https://onedrop.test', 'sandbox.images_repository' => 'onedrop-io/onedrop']);
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($key, $pem);
    $public = openssl_pkey_get_details($key)['rsa'];
    $b64 = fn (string $bytes) => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    Http::fake([GitHubActionsToken::ISSUER.'/.well-known/jwks' => Http::response(['keys' => [['kty' => 'RSA', 'alg' => 'RS256', 'use' => 'sig', 'kid' => 'k1', 'n' => $b64($public['n']), 'e' => $b64($public['e'])]]])]);
    $token = fn (array $claims) => JWT::encode([
        'iss' => GitHubActionsToken::ISSUER, 'aud' => 'https://onedrop.test', 'repository' => 'onedrop-io/onedrop', 'ref' => 'refs/heads/main', 'exp' => time() + 300, 'iat' => time(), ...$claims,
    ], $pem, 'RS256', 'k1');

    $this->postJson(route('api.sandbox-images.published'), [], ['Authorization' => 'Bearer '.$token([])])
        ->assertAccepted()->assertJson(['building' => ['e2b']]);
    Queue::assertPushed(BuildSandboxTemplate::class, 1);

    foreach ([['repository' => 'someone/fork'], ['ref' => 'refs/heads/feature'], ['aud' => 'https://elsewhere.test']] as $claims) {
        $this->postJson(route('api.sandbox-images.published'), [], ['Authorization' => 'Bearer '.$token($claims)])->assertUnauthorized();
    }

    $this->postJson(route('api.sandbox-images.published'))->assertUnauthorized();
    Queue::assertPushed(BuildSandboxTemplate::class, 1);
})->group('SBX-014');

test('building on E2B without a key says what to set', function () {
    config(['sandbox.provider' => 'e2b', 'sandbox.providers.e2b.api_key' => null]);

    $this->artisan('sandbox:build-image')->assertFailed()->expectsOutputToContain('E2B_API_KEY');

    Http::assertNothingSent();
})->group('SBX-014');

test('without the Cloudflare gateway, which alone can send the token as a header, sandboxes\' ports are public and their links carry none', function () {
    $public = new E2bSandboxProvider(['api_key' => 'e2b-test-key', 'url' => E2B_API, 'domain' => 'e2b.app', 'image' => 'onedrop-sandbox', 'idle_seconds' => 600, 'private_previews' => false]);
    Http::fake([
        E2B_API.'/templates' => Http::response(e2bTemplates()),
        E2B_API.'/v2/sandboxes' => Http::response(e2bConnected()),
        E2B_ENVD.'/files*' => Http::response([['path' => E2bSandboxProvider::ENV_FILE]]),
        E2B_ENVD.'/process.Process/Start' => Http::response(envdRan()),
    ]);

    $id = $public->create(new SandboxSpec('onedrop-project-1-x', [], 8000));

    expect($public->previewUrl($id, 8000))->toBe('https://8000-'.E2B_ID.'.e2b.app/');
    Http::assertSent(fn (Request $request) => $request->url() === E2B_API.'/v2/sandboxes'
        && $request['network'] === ['allowPublicTraffic' => true]
        && $request['metadata'][E2bSandboxProvider::PRIVATE_METADATA] === 'no');
})->group('SBX-014');

test('a sandbox made with private ports is outdated once the gateway that sends their token is gone, and the other way round', function () {
    Http::fake([
        E2B_API.'/templates' => Http::response(e2bTemplates()),
        E2B_API.'/sandboxes/'.E2B_ID => Http::response(['sandboxID' => E2B_ID, 'metadata' => [E2bSandboxProvider::BUILD_METADATA => 'build-7', E2bSandboxProvider::DOCKER_METADATA => 'on', E2bSandboxProvider::PRIVATE_METADATA => 'yes']]),
    ]);
    $public = new E2bSandboxProvider(['api_key' => 'e2b-test-key', 'url' => E2B_API, 'domain' => 'e2b.app', 'image' => 'onedrop-sandbox', 'idle_seconds' => 600, 'private_previews' => false]);

    expect($this->e2b->isOutdated(E2B_ID))->toBeFalse()
        ->and($public->isOutdated(E2B_ID))->toBeTrue()
        ->and($this->e2b->settingsChanged(E2B_ID))->toBeFalse()
        ->and($public->settingsChanged(E2B_ID))->toBeTrue();
})->group('SBX-014');

test('the install\'s E2B previews are private only behind the Cloudflare gateway', function (array $gateway, bool $private) {
    config(['sandbox.provider' => 'e2b', 'sandbox.providers.e2b.api_key' => 'k', ...$gateway]);
    app()->forgetInstance(SandboxProvider::class);
    $e2b = app(SandboxProvider::class)->provider('e2b');

    expect((new ReflectionMethod($e2b, 'privatePreviews'))->invoke($e2b))->toBe($private);
})->with([
    'Cloudflare Worker' => [['sandbox.gateway_domain' => 'onedrop.io', 'sandbox.gateway_secret' => 's'], true],
    'Caddy on a server' => [['sandbox.gateway_domain' => 'onedrop.example', 'sandbox.gateway_secret' => null], false],
    'no gateway' => [['sandbox.gateway_domain' => null, 'sandbox.gateway_secret' => null], false],
])->group('SBX-014');

test('an agent run holds it awake for an hour, renewed as it is used; releasing it pauses it soon, or after the usual idle time', function () {
    Cache::flush();
    Http::fake([E2B_API.'/sandboxes/'.E2B_ID.'/timeout' => Http::response('', 204)]);
    $timeouts = fn () => Http::recorded()->map(fn (array $sent) => $sent[0]['timeout'])->all();

    $this->e2b->holdAwake(E2B_ID);
    $this->e2b->wake(E2B_ID);
    $this->e2b->releaseAwake(E2B_ID, soon: true);
    // The next use puts the usual pause back at once, not a minute later.
    $this->e2b->wake(E2B_ID);
    $this->e2b->releaseAwake(E2B_ID, soon: false);

    expect($timeouts())->toBe([3600, 3600, 60, 120, 120]);
})->group('SBX-014');

test('agent events don\'t put an E2B sandbox\'s pause off: the run holds it awake', function () {
    $provider = new FakeSandboxProvider;
    app()->instance(SandboxProvider::class, $provider);
    $this->withoutDefer();
    $sandbox = Sandbox::factory()->create(['provider' => 'e2b', 'external_id' => 'e2b-1']);

    $sandbox->markActive(byPlatform: true);

    expect($provider->woken)->toBe([])
        ->and($sandbox->fresh()->last_active_at)->not->toBeNull();
})->group('SBX-014');

test('commands the platform runs during an agent run connect with the run\'s hold, not the usual idle time', function () {
    Cache::flush();
    Http::fake([
        E2B_API.'/sandboxes/'.E2B_ID.'/timeout' => Http::response('', 204),
        E2B_API.'/v2/sandboxes/'.E2B_ID.'/connect' => Http::response(['sandboxID' => E2B_ID, 'envdAccessToken' => 'envd-secret', 'trafficAccessToken' => 'traffic-secret']),
        E2B_ENVD.'/*' => Http::response(envdStream([['start' => ['pid' => 1]], ['end' => ['exitCode' => 0, 'exited' => true]]])),
    ]);

    $this->e2b->holdAwake(E2B_ID);
    $this->e2b->exec(E2B_ID, ['true']);

    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/connect') && $request['timeout'] === 3600);
})->group('SBX-014');

test('copying files in puts its pause off past the upload first, then back to the usual', function () {
    Cache::flush();
    Http::fake([
        E2B_API.'/v2/sandboxes/'.E2B_ID.'/connect' => Http::response(e2bConnected()),
        E2B_API.'/sandboxes/'.E2B_ID.'/timeout' => Http::response('', 204),
        E2B_ENVD.'/files*' => Http::response([['path' => '/tmp/onedrop-copy.tgz']]),
        E2B_ENVD.'/process.Process/Start' => Http::response(envdRan()),
    ]);
    $directory = sys_get_temp_dir().'/e2b-copy-'.uniqid();
    mkdir($directory);
    file_put_contents("{$directory}/app.txt", 'hello');

    try {
        $this->e2b->copyIn(E2B_ID, $directory, '/workspace');
    } finally {
        @unlink("{$directory}/app.txt");
        @rmdir($directory);
    }

    $sent = Http::recorded()->map(fn (array $pair) => $pair[0])
        ->filter(fn (Request $request) => str_ends_with($request->url(), '/timeout') || str_contains($request->url(), '/files'))
        ->map(fn (Request $request) => str_ends_with($request->url(), '/timeout') ? $request['timeout'] : 'upload')
        ->values()->all();

    expect($sent)->toBe([E2bSandboxProvider::TRANSFER_SECONDS + E2bSandboxProvider::EXEC_SECONDS, 'upload', 600]);
})->group('SBX-014');

test('a minute after the platform\'s last command, a check puts its pause back; background work keeps the long deadline', function () {
    $this->freezeSecond();
    Cache::flush();
    Queue::fake([SettleSandboxPause::class]);
    Http::fake([
        E2B_API.'/v2/sandboxes/'.E2B_ID.'/connect' => Http::response(e2bConnected()),
        E2B_ENVD.'/process.Process/Start' => Http::response(envdRan()),
    ]);

    $this->e2b->exec(E2B_ID, ['true']);
    $this->e2b->exec(E2B_ID, ['true']);

    // One check waits per sandbox.
    Queue::assertPushed(SettleSandboxPause::class, 1);
    Queue::assertPushed(SettleSandboxPause::class, fn (SettleSandboxPause $job) => $job->externalId === E2B_ID
        && $job->delay->eq(now()->addSeconds(E2bSandboxProvider::EXEC_SECONDS + E2bSandboxProvider::SOON_SECONDS)));

    $this->e2b->exec(E2B_ID, ['sleep', '300'], detach: true);

    expect($this->e2b->quietFor(E2B_ID))->toBe(E2bSandboxProvider::COMMAND_SECONDS + E2bSandboxProvider::SOON_SECONDS);
})->group('SBX-014');

test('once the platform is done, a sandbox nobody used for the idle time pauses; otherwise its pause goes where people\'s use left it', function () {
    Cache::flush();
    app()->instance(SandboxProvider::class, $this->e2b);
    Http::fake([
        E2B_API.'/sandboxes/'.E2B_ID.'/timeout' => Http::response('', 204),
        E2B_API.'/sandboxes/'.E2B_ID.'/pause' => Http::response('', 204),
    ]);
    $sandbox = Sandbox::factory()->create(['provider' => 'e2b', 'external_id' => E2B_ID, 'last_active_at' => now()->subMinutes(10)]);
    $settle = fn () => app()->call([(new SettleSandboxPause(E2B_ID))->withFakeQueueInteractions(), 'handle']);

    $settle();
    expect(Http::recorded()->map(fn (array $sent) => class_basename(parse_url($sent[0]->url(), PHP_URL_PATH)))->all())->toBe(['pause'])
        ->and($sandbox->fresh()->suspended_at)->not->toBeNull();

    // Used 30 seconds ago: the rest of its two minutes.
    $sandbox->forceFill(['last_active_at' => now()->subSeconds(30), 'suspended_at' => null])->save();
    $settle();
    expect(Http::recorded()->last()[0]['timeout'])->toBe(90)
        ->and($sandbox->fresh()->suspended_at)->toBeNull();
})->group('SBX-014');

test('the check waits while the platform\'s commands keep coming, and leaves a snapshot or an agent run to finish', function () {
    Cache::flush();
    app()->instance(SandboxProvider::class, $this->e2b);
    Http::fake();
    $sandbox = Sandbox::factory()->create(['provider' => 'e2b', 'external_id' => E2B_ID, 'last_active_at' => now()->subMinutes(10)]);

    Cache::put('e2b-platform:'.E2B_ID, now()->getTimestamp() - 10, 600);
    $job = (new SettleSandboxPause(E2B_ID))->withFakeQueueInteractions();
    app()->call([$job, 'handle']);
    $job->assertReleased(delay: E2bSandboxProvider::SOON_SECONDS - 10);

    $this->travel(2)->minutes();
    ProjectSnapshot::factory()->for($sandbox->project)->create(['status' => ProjectSnapshot::PENDING]);
    app()->call([(new SettleSandboxPause(E2B_ID))->withFakeQueueInteractions(), 'handle']);

    Http::assertNothingSent();
    expect($sandbox->fresh()->suspended_at)->toBeNull();
})->group('SBX-014');
