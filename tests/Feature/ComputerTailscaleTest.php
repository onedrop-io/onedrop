<?php

use App\Enums\PublishStatus;
use App\Enums\PublishTarget;
use App\Enums\PublishVisibility;
use App\Enums\SandboxStatus;
use App\Jobs\ConfirmPublication;
use App\Jobs\ResumeTailscale;
use App\Models\AgentConnection;
use App\Models\Project;
use App\Models\Sandbox;
use App\Models\User;
use App\Sandbox\ExecResult;
use App\Sandbox\Providers\FakeSandboxProvider;
use App\Sandbox\Publishing\Publisher;
use App\Sandbox\Publishing\Publishers;
use App\Sandbox\Publishing\SandboxTailscalePublisher;
use App\Sandbox\Publishing\TailscalePublisher;
use App\Sandbox\SandboxProvider;
use App\Sandbox\SandboxTools;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    // The hosted install: cloud sandboxes, where Tailscale beside a sandbox isn't possible.
    config(['sandbox.provider' => 'e2b', 'sandbox.proxy_port' => 8081]);
    app()->instance(Publisher::class, new TailscalePublisher(['authkey' => 'tskey-install', 'image' => 'tailscale/tailscale:stable'], 8081));

    // What `tailnet status` says: $this->state; every tailnet command is recorded.
    $this->state = ['BackendState' => 'Running', 'Self' => ['DNSName' => 'pawprint-1.tail1234.ts.net.', 'Capabilities' => ['https', 'funnel']]];
    $this->tailnet = [];
    $this->sandboxes = new FakeSandboxProvider;
    $this->sandboxes->execUsing = function (array $command, array $env) {
        if (isset($env['ONEDROP_TOOL_PATHS'])) {
            return new ExecResult(0, collect(app(SandboxTools::class)->expected())->map(fn ($hash, $path) => "{$hash}  {$path}")->implode("\n"));
        }

        if (($command[0] ?? null) !== SandboxTools::PATH.'/tailnet') {
            return new ExecResult(0, '');
        }

        $this->tailnet[] = array_slice($command, 1);

        return $command[1] === 'status' ? new ExecResult(0, json_encode($this->state)) : new ExecResult(0, '');
    };
    app()->instance(SandboxProvider::class, $this->sandboxes);
    // Checking on it is run once by hand: on the sync queue its retries would never end while it waits for a sign-in.
    Queue::fake([ConfirmPublication::class]);

    $this->owner = User::factory()->has(AgentConnection::factory())->create();
    $this->computer = $this->owner->createToken('Ada’s MacBook', ['desktop'])->accessToken->id;
    $this->project = Project::factory()->for($this->owner)->create(['name' => 'Pawprint', 'device_id' => $this->computer]);
    $this->sandbox = Sandbox::factory()->for($this->project)->create([
        'status' => SandboxStatus::Running,
        'provider' => 'device',
        'external_id' => "{$this->computer}:onedrop-project-1-main",
    ]);
});

/**
 * Publish the project through Tailscale as its owner, then check on it once, as ConfirmPublication would.
 */
function publishOnTailnet(string $visibility): void
{
    test()->actingAs(test()->owner)
        ->post(route('projects.publication.store', test()->project), ['target' => 'tailscale', 'visibility' => $visibility])
        ->assertSessionHasNoErrors();

    (new ConfirmPublication(test()->project))->handle(app(Publishers::class));
}

test('a project on a computer can be published through Tailscale where cloud projects can\'t', function () {
    $cloud = Project::factory()->for($this->owner)->create();
    $tailscale = fn (Project $project) => collect(app(Publishers::class)->options($project))->firstWhere('target', 'tailscale');

    expect($tailscale($this->project)['unavailable'])->toBeNull()
        ->and(app(Publishers::class)->forProject($this->project))->toBeInstanceOf(SandboxTailscalePublisher::class)
        ->and($tailscale($cloud)['unavailable'])->toContain('only works with local Docker')
        ->and(app(Publishers::class)->forProject($cloud))->not->toBeInstanceOf(SandboxTailscalePublisher::class);
})->group('DESK-012');

test('publishing joins the tailnet from inside the sandbox and serves the app at its ts.net address', function () {
    publishOnTailnet('public');

    $project = $this->project->fresh();
    expect($project->publish_status)->toBe(PublishStatus::Live)
        ->and($project->publish_target)->toBe(PublishTarget::Tailscale)
        ->and($project->published_url)->toBe('https://pawprint-1.tail1234.ts.net')
        ->and($this->tailnet)->toBe([['up', $project->publishHostname()], ['status'], ['serve', 'public', '8081']]);
})->group('DESK-012', 'PUB-001');

test('the node joins the user\'s own tailnet through the sign-in link, never with the install\'s auth key', function () {
    $this->state = ['BackendState' => 'NeedsLogin', 'AuthURL' => 'https://login.tailscale.com/a/abc123'];

    publishOnTailnet('private');

    $project = $this->project->fresh();
    expect($project->publish_status)->toBe(PublishStatus::Publishing)
        ->and($project->publish_login_url)->toBe('https://login.tailscale.com/a/abc123')
        ->and(collect($this->sandboxes->executed)->pluck('env')->flatten()->implode(' '))->not->toContain('tskey-install');
})->group('DESK-012', 'PUB-001');

test('publishing publicly waits for Funnel when the tailnet has it off, and privately serves to the tailnet only', function () {
    $this->state['Self']['Capabilities'] = ['https'];

    publishOnTailnet('public');

    expect($this->project->fresh()->publish_waiting_for)->toBe('funnel');

    $this->tailnet = [];
    publishOnTailnet('private');

    expect($this->project->fresh()->publish_status)->toBe(PublishStatus::Live)
        ->and($this->tailnet)->toContain(['serve', 'private', '8081']);
})->group('DESK-012');

test('unpublishing stops serving and leaves the tailnet', function () {
    $this->project->update(['publish_status' => PublishStatus::Live, 'publish_target' => PublishTarget::Tailscale, 'publish_visibility' => PublishVisibility::Public, 'published_url' => 'https://pawprint-1.tail1234.ts.net']);

    $this->actingAs($this->owner)->delete(route('projects.publication.destroy', $this->project));

    expect($this->tailnet)->toContain(['down'])
        ->and($this->project->fresh()->published_url)->toBeNull();
})->group('DESK-012');

test('a published project on a computer stays awake past the hourly sweep, and comes back on Tailscale when it wakes', function () {
    Queue::fake([ResumeTailscale::class]);
    $this->project->update(['publish_status' => PublishStatus::Live, 'publish_target' => PublishTarget::Tailscale, 'publish_visibility' => PublishVisibility::Public]);
    $sandbox = $this->sandbox->fresh();

    expect($sandbox->awakeUntil()->diffInMinutes(now(), true))->toBeGreaterThan(60);

    $sandbox->catchUp();
    Queue::assertPushed(ResumeTailscale::class);

    (new ResumeTailscale($this->project))->handle(app(SandboxTailscalePublisher::class));
    expect($this->tailnet)->toBe([['resume']]);
})->group('DESK-012');

test('a project published on Your domain doesn\'t resume Tailscale when it wakes', function () {
    Queue::fake([ResumeTailscale::class]);
    $this->project->update(['publish_status' => PublishStatus::Live, 'publish_target' => PublishTarget::Domain, 'publish_visibility' => PublishVisibility::Public]);

    $this->sandbox->fresh()->catchUp();

    Queue::assertNotPushed(ResumeTailscale::class);
})->group('DESK-012');

test('moved back to the cloud, a project published through Tailscale is left unpublished and says why', function () {
    $this->project->update(['device_id' => null]);

    expect(app(Publishers::class)->unavailableReason(PublishTarget::Tailscale, $this->project->fresh()))->toContain('only works with local Docker');
})->group('DESK-012');
