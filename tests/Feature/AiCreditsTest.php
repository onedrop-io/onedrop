<?php

use App\Enums\AgentProvider;
use App\Enums\MessageRole;
use App\Enums\OrganizationRole;
use App\Enums\ProjectStatus;
use App\Enums\UsagePayer;
use App\Jobs\ChargeAiCredits;
use App\Models\AgentConnection;
use App\Models\Organization;
use App\Models\Project;
use App\Models\Sandbox;
use App\Models\User;
use App\Sandbox\Agents\OpenCodeRunner;
use App\Sandbox\ExecResult;
use App\Sandbox\Providers\FakeSandboxProvider;
use App\Sandbox\SandboxProvider;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * Fakes Autumn (with $cents left, refilling on $resetsAt) and OpenRouter's key management (the key has spent $spent).
 */
function fakeCredits(float $cents, float $spent = 0, ?DateTimeInterface $resetsAt = null): void
{
    Http::fake([
        'autumn.test/v1/customers' => Http::response(['id' => 'org']),
        // The monthly 100 are used before the welcome 500.
        'autumn.test/v1/check' => Http::response(['allowed' => $cents > 0, 'balance' => [
            'remaining' => $cents,
            'next_reset_at' => $resetsAt ? $resetsAt->getTimestamp() * 1000 : null,
            'breakdown' => [
                ['included_grant' => 100, 'remaining' => max(0, $cents - 500), 'reset' => ['interval' => 'month']],
                ['included_grant' => 500, 'remaining' => min($cents, 500), 'reset' => ['interval' => 'one_off']],
            ],
        ]]),
        'autumn.test/v1/track' => Http::response(['value' => 1]),
        'openrouter.ai/api/v1/keys' => Http::response(['key' => 'sk-or-org-key', 'data' => ['hash' => 'hash-1']], 201),
        'openrouter.ai/api/v1/keys/*' => fn (Request $request) => Http::response(['data' => ['hash' => 'hash-1', 'usage' => $spent]]),
    ]);
}

beforeEach(function () {
    config([
        'services.autumn.key' => 'am_sk_test',
        'services.autumn.url' => 'https://autumn.test/v1',
        'services.openrouter.provisioning_key' => 'sk-or-mgmt',
        'sandbox.models.credits' => 'openrouter/deepseek/deepseek-v4.1-flash',
    ]);

    $this->provider = new class extends FakeSandboxProvider
    {
        /** @var list<array<string, string>> */
        public array $envs = [];

        public function exec(string $id, array $command, array $env = [], bool $detach = false, bool $root = false): ExecResult
        {
            if ($command !== ['php', '/opt/onedrop/skills.php']) {
                $this->envs[] = $env;
            }

            return parent::exec($id, $command, $env, $detach, $root);
        }
    };
    app()->instance(SandboxProvider::class, $this->provider);

    $this->user = User::factory()->create();
    $this->project = Project::factory()->for($this->user)->create(['status' => ProjectStatus::Working]);
    $this->organization = $this->project->organization;
    Sandbox::factory()->for($this->project)->create(['external_id' => 'ctr-1']);
});

test('someone without their own AI builds on the organization\'s credits, with a key limited to what is left', function () {
    fakeCredits(600);
    $message = $this->project->messages()->create(['role' => MessageRole::User, 'content' => 'build a timer']);

    app(OpenCodeRunner::class)->start($this->project, $message);

    $env = $this->provider->envs[0];
    expect($env['OPENROUTER_API_KEY'])->toBe('sk-or-org-key')
        ->and($env['APP_MODEL'])->toBe('openrouter/deepseek/deepseek-v4.1-flash')
        ->and($this->organization->fresh()->ai_credits_key)->toBe('sk-or-org-key')
        ->and($this->organization->fresh()->ai_credits_key_hash)->toBe('hash-1');

    Http::assertSent(fn (Request $request) => $request->url() === 'https://openrouter.ai/api/v1/keys'
        && $request->method() === 'POST' && $request['limit'] == 6.0 && $request->hasHeader('Authorization', 'Bearer sk-or-mgmt'));
    Http::assertSent(fn (Request $request) => $request->url() === 'https://autumn.test/v1/customers'
        && $request['id'] === "org_{$this->organization->id}");
})->group('CREDIT-001');

test('before a run, new spending is charged and the key is limited to what it spent plus what is left', function () {
    $this->organization->forceFill(['ai_credits_key' => 'sk-or-org-key', 'ai_credits_key_hash' => 'hash-1', 'ai_credits_charged' => 0.10])->save();
    fakeCredits(400, spent: 0.25);
    $message = $this->project->messages()->create(['role' => MessageRole::User, 'content' => 'add tags']);

    app(OpenCodeRunner::class)->start($this->project, $message);

    Http::assertSent(fn (Request $request) => $request->url() === 'https://autumn.test/v1/track'
        && $request['feature_id'] === 'ai_usage' && abs($request['value'] - 15) < 0.0001
        && $request->hasHeader('Idempotency-Key', "ai-credits:{$this->organization->id}:0.100000"));
    Http::assertSent(fn (Request $request) => $request->url() === 'https://openrouter.ai/api/v1/keys/hash-1'
        && $request->method() === 'PATCH' && abs($request['limit'] - 4.25) < 0.0001);
    expect($this->organization->fresh()->ai_credits_charged)->toBe(0.25)
        ->and($this->provider->envs[0]['OPENROUTER_API_KEY'])->toBe('sk-or-org-key');
})->group('CREDIT-001');

test('spending Autumn already took is noted, not charged again', function () {
    $this->organization->forceFill(['ai_credits_key' => 'sk-or-org-key', 'ai_credits_key_hash' => 'hash-1', 'ai_credits_charged' => 0.10])->save();
    // An earlier try charged it and was cut off before noting it (ADMIN-010).
    Http::fake(['autumn.test/v1/track' => Http::response(['message' => 'Duplicate idempotency key'], 409)]);
    fakeCredits(400, spent: 0.25);
    $message = $this->project->messages()->create(['role' => MessageRole::User, 'content' => 'add tags']);

    app(OpenCodeRunner::class)->start($this->project, $message);

    Http::assertSent(fn (Request $request) => $request->url() === 'https://autumn.test/v1/track');
    expect($this->organization->fresh()->ai_credits_charged)->toBe(0.25)
        ->and($this->provider->envs[0]['OPENROUTER_API_KEY'])->toBe('sk-or-org-key');
})->group('CREDIT-001', 'ADMIN-010');

test('a run stops with a message when the credits have run out', function () {
    fakeCredits(0.4, resetsAt: now()->setDate(2026, 11, 2));
    $message = $this->project->messages()->create(['role' => MessageRole::User, 'content' => 'build a timer']);

    app(OpenCodeRunner::class)->start($this->project, $message);

    expect($this->provider->envs)->toBe([])
        ->and($this->project->messages()->reorder()->latest('id')->first()->content)
        ->toContain('AI credits have run out')->toContain('November 2')->toContain('Settings → AI');
    Http::assertNotSent(fn (Request $request) => str_starts_with($request->url(), 'https://openrouter.ai/api/v1/keys'));
})->group('CREDIT-001');

test('after a run, what the key spent is charged to the organization', function () {
    $this->organization->forceFill(['ai_credits_key' => 'sk-or-org-key', 'ai_credits_key_hash' => 'hash-1'])->save();
    fakeCredits(600, spent: 0.05);

    ChargeAiCredits::dispatchSync($this->organization);

    Http::assertSent(fn (Request $request) => $request->url() === 'https://autumn.test/v1/track' && abs($request['value'] - 5) < 0.0001);
    expect($this->organization->fresh()->ai_credits_charged)->toBe(0.05);
})->group('CREDIT-001');

test('nothing new spent means nothing is charged', function () {
    $this->organization->forceFill(['ai_credits_key' => 'sk-or-org-key', 'ai_credits_key_hash' => 'hash-1', 'ai_credits_charged' => 0.05])->save();
    fakeCredits(600, spent: 0.05);

    ChargeAiCredits::dispatchSync($this->organization);

    Http::assertNotSent(fn (Request $request) => $request->url() === 'https://autumn.test/v1/track');
})->group('CREDIT-001');

test('past the AI step, the AI onboarding is skipped only while credits are on', function (bool $creditsOn) {
    if (! $creditsOn) {
        config(['services.openrouter.provisioning_key' => null]);
    }

    $response = $this->actingAs($this->user)->get(route('dashboard'));

    expect($response->headers->get('Location') === route('onboarding.ai'))->toBe(! $creditsOn);
})->with(['credits on' => true, 'credits off' => false])->group('CREDIT-001');

test('a new sign-up is asked about their AI even with credits on, and can start on the credits instead', function () {
    $user = User::factory()->newSignUp()->create();
    $this->actingAs($user);

    $this->get(route('dashboard'))->assertRedirect(route('onboarding.ai'));
    $this->get(route('onboarding.ai'))->assertInertia(fn ($page) => $page->where('creditsEnabled', true));

    $this->post(route('onboarding.ai.skip'))->assertRedirect(route('dashboard'));

    expect($user->fresh()->ai_onboarded_at)->not->toBeNull();
    $this->get(route('dashboard'))->assertRedirect();
    expect($this->get(route('dashboard'))->headers->get('Location'))->not->toBe(route('onboarding.ai'));
})->group('AI-001', 'CREDIT-001');

test('starting on credits isn\'t offered without them', function () {
    config(['services.openrouter.provisioning_key' => null]);
    $user = User::factory()->newSignUp()->create();

    $this->actingAs($user)->post(route('onboarding.ai.skip'))->assertNotFound();
    $this->get(route('onboarding.ai'))->assertInertia(fn ($page) => $page->where('creditsEnabled', false));
    expect($user->fresh()->ai_onboarded_at)->toBeNull();
})->group('AI-001', 'CREDIT-001');

test('the model picker offers AI credits after the user\'s own AI, with what is left', function () {
    AgentConnection::factory()->for($this->user)->provider(AgentProvider::OpenRouter)->create();
    fakeCredits(482);

    $response = $this->actingAs($this->user)->getJson(route('agent-models.index'))->assertOk();

    expect($response->json('harnesses.0.providers'))->toBe(['openrouter', 'credits'])
        ->and(collect($response->json('providers'))->firstWhere('id', 'credits'))
        ->label->toBe('AI credits · $4.82 left');
})->group('CREDIT-001');

test('AI credits offer any OpenRouter model, the cheap default first', function () {
    fakeCredits(482);

    $models = $this->actingAs($this->user)->getJson(route('agent-models.index'))->assertOk()
        ->collect('providers')->firstWhere('id', 'credits')['models'];

    expect(array_column($models, 'id'))->toBe(['deepseek/deepseek-v4.1-flash', 'moonshotai/kimi-k3', 'anthropic/claude-sonnet-5']);

    $this->actingAs($this->user)
        ->patch(route('projects.agent.update', $this->project), ['agent_provider' => 'credits', 'agent_model' => 'anthropic/claude-sonnet-5'])
        ->assertSessionHasNoErrors();

    expect($this->project->fresh()->agent_model)->toBe('anthropic/claude-sonnet-5');
})->group('CREDIT-001');

test('AI credits can not be connected like a provider', function () {
    $this->actingAs($this->user)
        ->post(route('agent-connections.store'), ['provider' => 'credits', 'credential' => 'sk-anything'])
        ->assertSessionHasErrors('provider');
})->group('CREDIT-001');

test('while credits are on, someone can own only one organization', function () {
    config(['app.multi_tenant' => true]);
    Organization::factory()->create()->addMember($this->user, OrganizationRole::Owner);

    $this->actingAs($this->user)->post(route('organizations.store'), ['name' => 'Second'])->assertSessionHasErrors('name');

    expect(Organization::query()->where('name', 'Second')->exists())->toBeFalse();
})->group('CREDIT-001', 'ORG-003');

test('a platform admin can own more than one organization while credits are on', function () {
    config(['app.multi_tenant' => true]);
    $this->user->forceFill(['is_admin' => true])->save();
    Organization::factory()->create()->addMember($this->user, OrganizationRole::Owner);

    $this->actingAs($this->user)->post(route('organizations.store'), ['name' => 'Second'])->assertSessionHasNoErrors();

    expect(Organization::query()->where('name', 'Second')->exists())->toBeTrue();
})->group('CREDIT-001', 'ORG-003');

test('the balance beside the model picker shows what is left of each part, and when more arrives', function () {
    fakeCredits(520, resetsAt: now()->setDate(2026, 11, 2)->startOfDay());

    $this->actingAs($this->user)
        ->getJson(route('organizations.ai-credits', $this->organization))
        ->assertOk()
        ->assertJsonPath('credits.left', 5.2)
        ->assertJsonPath('credits.monthly', ['left' => 0.2, 'granted' => 1])
        ->assertJsonPath('credits.welcome', ['left' => 5, 'granted' => 5])
        ->assertJsonPath('credits.resets_at', now()->setDate(2026, 11, 2)->startOfDay()->toIso8601String());
})->group('CREDIT-001');

test('without credits there is no balance to show', function () {
    config(['services.openrouter.provisioning_key' => null]);
    AgentConnection::factory()->for($this->user)->create();

    $this->actingAs($this->user)
        ->getJson(route('organizations.ai-credits', $this->organization))
        ->assertOk()
        ->assertJsonPath('credits', null);
})->group('CREDIT-001');

test('the balance is only for people in the organization', function () {
    config(['app.multi_tenant' => true]);
    $stranger = User::factory()->create();

    $this->actingAs($stranger)->getJson(route('organizations.ai-credits', $this->organization))->assertNotFound();
})->group('CREDIT-001');

test('the usage page shows the organization\'s credits once they load', function () {
    fakeCredits(482);

    $this->actingAs($this->user)
        ->get(route('usage.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('creditsOn', true)
            ->where('creditsFor', $this->organization->name)
            ->missing('credits')
            ->loadDeferredProps(fn (Assert $reload) => $reload->where('credits.left', 4.82)->where('credits.welcome.left', 4.82)));
})->group('CREDIT-001');

test('runs on AI credits are recorded as paid by them, not by OpenRouter', function () {
    fakeCredits(600);
    $this->project->update(['agent_provider' => AgentProvider::Credits, 'agent_model' => 'deepseek/deepseek-v4.1-flash']);
    $sandbox = $this->project->sandbox;

    $this->withToken($sandbox->issueEventsToken())->postJson(route('sandbox-events.store', $sandbox), ['agent' => 'opencode', 'events' => [
        ['type' => 'step_finish', 'sessionID' => 'ses_1', 'model' => 'openrouter/deepseek/deepseek-v4.1-flash', 'part' => ['type' => 'step-finish', 'tokens' => ['input' => 1000, 'output' => 50], 'cost' => 0.0004]],
    ]])->assertOk();

    $usage = $this->user->agentUsages()->sole();
    expect($usage->provider)->toBe(AgentProvider::Credits)
        ->and($usage->paid_by)->toBe(UsagePayer::Credits);
})->group('CREDIT-001', 'USAGE-001');
