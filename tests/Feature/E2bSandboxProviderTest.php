<?php

use App\Jobs\BuildSandboxTemplate;
use App\Models\Sandbox;
use App\Models\SystemSetting;
use App\Models\User;
use App\Sandbox\ForksSandboxes;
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
        && $request['timeout'] === E2bSandboxProvider::START_SECONDS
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

test('a fork is E2B\'s copy of the running sandbox, given its own settings, rid of what ran for its source, and restarted', function () {
    Http::fake([
        E2B_API.'/sandboxes/main-sandbox/fork' => Http::response([['sandbox' => e2bConnected(), 'error' => null]], 201),
        E2B_ENVD.'/files*' => Http::response([['path' => E2bSandboxProvider::ENV_FILE]]),
        E2B_ENVD.'/process.Process/Start' => Http::response(envdRan()),
    ]);

    $id = $this->e2b->fork('main-sandbox', new SandboxSpec('onedrop-project-1-task-7-x', ['APP_FILES_CHANGED_URL' => 'https://app.test/files/9'], 8000));

    expect($id)->toBe(E2B_ID)
        ->and($this->e2b->canFork('main-sandbox'))->toBeTrue();
    Http::assertSent(fn (Request $request) => $request->url() === E2B_API.'/sandboxes/main-sandbox/fork'
        && $request['count'] === 1 && $request['timeout'] === E2bSandboxProvider::START_SECONDS);
    Http::assertSent(fn (Request $request) => str_starts_with($request->url(), E2B_ENVD.'/files')
        && $request->hasHeader('X-Access-Token', 'envd-secret')
        && str_contains($request->body(), "APP_FILES_CHANGED_URL='https://app.test/files/9'")
        && str_contains($request->body(), "PORT='8000'"));

    $started = collect(Http::recorded())->map(fn (array $pair) => $pair[0])
        ->filter(fn (Request $request) => str_ends_with($request->url(), '/process.Process/Start'))
        ->map(fn (Request $request) => [array_slice(envdProcess($request)['args'], 2), $request->header('Authorization')[0] ?? null])
        ->values();

    // Settings first, so what start.sh starts again reads the fork's; then the source's agents and reporters go, as root.
    expect($started->pluck(0)->all())->toBe([
        ['chmod', '600', E2bSandboxProvider::ENV_FILE],
        ['bash', '-c', ForksSandboxes::AFTER_FORK],
        ['/opt/onedrop/restart'],
    ])->and($started[1][1])->toBe('Basic '.base64_encode('root:'));
})->group('TASK-008');

test("a fork E2B couldn't make says why", function () {
    Http::fake([
        E2B_API.'/sandboxes/main-sandbox/fork' => Http::response([['sandbox' => null, 'error' => 'sandbox is paused']], 201),
    ]);

    expect(fn () => $this->e2b->fork('main-sandbox', new SandboxSpec('copy')))->toThrow(SandboxException::class, 'sandbox is paused');
})->group('TASK-008');

test("a fork that fails once it's made is deleted", function () {
    Http::fake([
        E2B_API.'/sandboxes/main-sandbox/fork' => Http::response([['sandbox' => e2bConnected(), 'error' => null]], 201),
        E2B_ENVD.'/files*' => Http::response(['message' => 'disk full'], 507),
        E2B_API.'/sandboxes/'.E2B_ID => Http::response(),
    ]);

    expect(fn () => $this->e2b->fork('main-sandbox', new SandboxSpec('copy')))->toThrow(SandboxException::class);
    Http::assertSent(fn (Request $request) => $request->method() === 'DELETE' && $request->url() === E2B_API.'/sandboxes/'.E2B_ID);
})->group('TASK-008');

test('a template without a finished build says to build it, and makes no sandbox', function (array $templates, string $message) {
    Http::fake([E2B_API.'/templates' => Http::response($templates)]);

    expect(fn () => $this->e2b->checkImage())->toThrow(SandboxException::class, $message);
    Http::assertSentCount(1);
})->with([
    'none' => [[], "isn't on E2B yet. Run `php artisan sandbox:build-image`."],
    'still building' => [e2bTemplates('building', '00000000-0000-0000-0000-000000000000'), 'has no finished build on E2B yet'],
])->group('SBX-014');

test('a sandbox made while a new image builds starts from the last finished build', function () {
    Http::fake([
        E2B_API.'/templates' => Http::response(e2bTemplates('building', 'build-7')),
        E2B_API.'/v2/sandboxes' => Http::response(e2bConnected()),
        E2B_ENVD.'/files*' => Http::response([['path' => E2bSandboxProvider::ENV_FILE]]),
        E2B_ENVD.'/process.Process/Start' => Http::response(envdRan()),
    ]);

    expect($this->e2b->create(new SandboxSpec('onedrop-project-1-x')))->toBe(E2B_ID);

    Http::assertSent(fn (Request $request) => $request->url() === E2B_API.'/v2/sandboxes'
        && $request['metadata'][E2bSandboxProvider::BUILD_METADATA] === 'build-7');
})->group('SBX-014');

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

test('keeping it awake sets its deadline exactly, sooner too, up to E2B\'s longest', function () {
    Http::fake([E2B_API.'/sandboxes/'.E2B_ID.'/timeout' => Http::response('', 204)]);

    expect($this->e2b->keepAwakeUntil(E2B_ID, now()->addSeconds(120)))->toBeFalse();
    $this->e2b->keepAwakeUntil(E2B_ID, now()->addSeconds(30));
    $this->e2b->keepAwakeUntil(E2B_ID, now()->addDay());

    expect(Http::recorded()->map(fn (array $sent) => $sent[0]['timeout'])->all())->toBe([120, 30, E2bSandboxProvider::MAX_SECONDS]);
})->group('SBX-014');

test('with no deadline it pauses now', function () {
    Http::fake([E2B_API.'/sandboxes/'.E2B_ID.'/pause' => Http::response('', 204)]);

    expect($this->e2b->keepAwakeUntil(E2B_ID, null))->toBeFalse();

    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/sandboxes/'.E2B_ID.'/pause'));
    Http::assertSentCount(1);
})->group('SBX-014');

test('a paused one is woken with its deadline, and says it was woken', function () {
    Http::fake([
        E2B_API.'/sandboxes/'.E2B_ID.'/timeout' => Http::response(['code' => 404, 'message' => 'paused'], 404),
        E2B_API.'/v2/sandboxes/'.E2B_ID.'/connect' => Http::response(e2bConnected(), 201),
    ]);

    expect($this->e2b->keepAwakeUntil(E2B_ID, now()->addSeconds(120)))->toBeTrue();

    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/connect') && $request['timeout'] === 120);
})->group('SBX-014');

test('a sandbox E2B paused while hung is rebooted from its disk, and its start.sh started again', function () {
    $refused = ['code' => 409, 'error_code' => 'sandbox_snapshot_guest_agent_unresponsive', 'message' => "Sandbox '".E2B_ID."' cannot be resumed with its memory: its snapshot was taken while the sandbox guest agent was not responding, and resuming the memory would bring that back. Resume it without memory (memory: false) to cold-boot it from its disk"];

    Http::fake([
        E2B_API.'/v2/sandboxes/'.E2B_ID.'/connect' => Http::sequence()->push($refused, 409)->push(e2bConnected(), 201),
        E2B_ENVD.'/process.Process/Start' => Http::response(envdRan()),
    ]);

    expect($this->e2b->exec(E2B_ID, ['true'])->successful())->toBeTrue();

    $connects = Http::recorded()->map(fn (array $pair) => $pair[0])->filter(fn (Request $request) => str_ends_with($request->url(), '/connect'))->values();
    $starts = Http::recorded()->map(fn (array $pair) => $pair[0])->filter(fn (Request $request) => str_ends_with($request->url(), '/process.Process/Start'))->values();

    expect($connects)->toHaveCount(2)
        ->and($connects[0]->data())->not->toHaveKey('memory')
        // Long enough for start.sh to come up; AwakeReconciler sets the real deadline.
        ->and($connects[1]->data())->toMatchArray(['memory' => false, 'timeout' => E2bSandboxProvider::START_SECONDS])
        ->and(envdProcess($starts[0])['args'])->toContain('/opt/onedrop/start.sh')
        ->and(envdProcess($starts[1])['args'])->toContain('true');
})->group('SBX-014');

test('any other refusal to wake is an error, with no reboot', function () {
    Http::fake([E2B_API.'/v2/sandboxes/'.E2B_ID.'/connect' => Http::response(['code' => 409, 'message' => 'Sandbox is being paused'], 409)]);

    expect(fn () => $this->e2b->exec(E2B_ID, ['true']))->toThrow(SandboxException::class, 'E2B: Sandbox is being paused');

    Http::assertSentCount(1);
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
    $public = new E2bSandboxProvider(['api_key' => 'e2b-test-key', 'url' => E2B_API, 'domain' => 'e2b.app', 'image' => 'onedrop-sandbox', 'private_previews' => false]);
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
    $public = new E2bSandboxProvider(['api_key' => 'e2b-test-key', 'url' => E2B_API, 'domain' => 'e2b.app', 'image' => 'onedrop-sandbox', 'private_previews' => false]);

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

test('agent events don\'t put an E2B sandbox\'s sleep off: the run holds it awake', function () {
    $provider = new FakeSandboxProvider;
    app()->instance(SandboxProvider::class, $provider);
    $this->withoutDefer();
    $sandbox = Sandbox::factory()->create(['provider' => 'e2b', 'external_id' => 'e2b-1']);

    $sandbox->markActive();

    expect($provider->deadlines)->toBe([])
        ->and($sandbox->fresh()->last_active_at)->not->toBeNull();
})->group('SBX-014');

test('running a command never moves its deadline: connecting for one leaves it as it is', function () {
    Http::fake([
        E2B_API.'/v2/sandboxes/'.E2B_ID.'/connect' => Http::response(e2bConnected()),
        E2B_ENVD.'/*' => Http::response(envdRan()),
    ]);

    $this->e2b->exec(E2B_ID, ['true']);
    $this->e2b->exec(E2B_ID, ['sleep', '300'], detach: true);

    // Connecting only ever puts the deadline off; a second keeps it where it is.
    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/connect') && $request['timeout'] === 1);
    Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/timeout'));
})->group('SBX-014');

test('copying files in doesn\'t move its deadline: the job doing it holds it awake', function () {
    Http::fake([
        E2B_API.'/v2/sandboxes/'.E2B_ID.'/connect' => Http::response(e2bConnected()),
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

    Http::assertSent(fn (Request $request) => str_contains($request->url(), '/files'));
    Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/timeout'));
})->group('SBX-014');
