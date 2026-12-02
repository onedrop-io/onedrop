<?php

use App\Enums\CredentialType;
use App\Enums\MessageRole;
use App\Enums\ProjectStatus;
use App\Enums\SandboxStatus;
use App\Jobs\CreateSandbox;
use App\Jobs\RunAgentTask;
use App\Jobs\SignOutOfClaude;
use App\Models\AgentConnection;
use App\Models\Project;
use App\Models\Sandbox;
use App\Models\User;
use App\Sandbox\Drive\Drive;
use App\Sandbox\Drive\HomeSync;
use App\Sandbox\ExecResult;
use App\Sandbox\Providers\FakeSandboxProvider;
use App\Sandbox\SandboxProvider;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    $this->provider = new FakeSandboxProvider;
    app()->instance(SandboxProvider::class, $this->provider);

    $this->user = User::factory()->create();
    AgentConnection::factory()->for($this->user)->claudeLogin()->create();
    $this->project = Project::factory()->for($this->user)->create();
    $this->sandbox = Sandbox::factory()->for($this->project)->create(['external_id' => 'ctr-1', 'shell_url' => 'http://127.0.0.1:7681']);
});

test('the chat can tell whether Claude Code is signed in to the user\'s subscription', function (array $status, ?bool $signedIn, ?string $email) {
    $this->provider->execUsing = fn (array $command) => new ExecResult($status['loggedIn'] ? 0 : 1, json_encode($status));

    $this->actingAs($this->user)
        ->getJson(route('projects.claude-login.show', $this->project))
        ->assertOk()
        ->assertExactJson(['signed_in' => $signedIn, 'email' => $email]);

    expect($this->provider->executed[0]['command'])->toBe(['claude', 'auth', 'status', '--json']);
})->with([
    'signed in' => [['loggedIn' => true, 'authMethod' => 'claude.ai', 'email' => 'dev@example.com'], true, 'dev@example.com'],
    'signed out' => [['loggedIn' => false, 'authMethod' => 'none'], false, null],
    'signed in to an API account instead' => [['loggedIn' => true, 'authMethod' => 'console', 'email' => 'dev@example.com'], false, null],
])->group('AI-005');

test('the sign-in status is unknown while the sandbox is not running', function () {
    $this->sandbox->update(['status' => SandboxStatus::Paused]);

    $this->actingAs($this->user)
        ->getJson(route('projects.claude-login.show', $this->project))
        ->assertExactJson(['signed_in' => null, 'email' => null]);

    expect($this->provider->executed)->toBe([]);
})->group('AI-005');

test('each chat checks its sign-in on its own allowance, so other open chats can\'t use it up', function () {
    $other = Project::factory()->for($this->user)->create();
    $this->actingAs($this->user);

    foreach (range(1, 60) as $check) {
        $this->getJson(route('projects.claude-login.show', $this->project))->assertOk();
    }

    $this->getJson(route('projects.claude-login.show', $this->project))->assertTooManyRequests();
    $this->getJson(route('projects.claude-login.show', $other))->assertOk();
})->group('AI-005');

test('only the owner can see the sign-in status', function () {
    $this->actingAs(User::factory()->has(AgentConnection::factory())->create())
        ->getJson(route('projects.claude-login.show', $this->project))
        ->assertForbidden();
})->group('AI-005');

test('signing in runs the message that failed because Claude Code wasn\'t signed in', function () {
    Queue::fake();
    $this->provider->execUsing = fn (array $command) => new ExecResult(0, json_encode(['loggedIn' => true, 'authMethod' => 'claude.ai']));
    $message = $this->project->messages()->create(['role' => MessageRole::User, 'content' => 'Build a timer']);
    $this->project->messages()->create(['role' => MessageRole::Assistant, 'content' => 'Sign in to Claude…']);
    $this->project->update(['sign_in_retry_message_id' => $message->id]);

    $this->actingAs($this->user)
        ->postJson(route('projects.claude-login.resume', $this->project))
        ->assertExactJson(['resumed' => true, 'waiting' => false]);

    $this->project->refresh();
    expect($this->project->status)->toBe(ProjectStatus::Working)
        ->and($this->project->sign_in_retry_message_id)->toBeNull()
        ->and($this->project->messages()->where('role', MessageRole::User)->count())->toBe(1)
        ->and($this->project->messages()->reorder()->latest('id')->value('content'))->toBe('Signed in to Claude, picking up where it left off');
    Queue::assertPushed(RunAgentTask::class, fn (RunAgentTask $job) => $job->message->is($message));
})->group('AI-005');

test('nothing runs again while Claude Code is still signed out, or when nothing failed', function (bool $pending, array $status) {
    Queue::fake();
    $this->provider->execUsing = fn (array $command) => new ExecResult(1, json_encode($status));
    $message = $this->project->messages()->create(['role' => MessageRole::User, 'content' => 'Build a timer']);
    $this->project->update(['sign_in_retry_message_id' => $pending ? $message->id : null]);

    $this->actingAs($this->user)
        ->postJson(route('projects.claude-login.resume', $this->project))
        ->assertExactJson(['resumed' => false, 'waiting' => $pending]);

    expect($this->project->fresh()->sign_in_retry_message_id)->toBe($pending ? $message->id : null);
    Queue::assertNothingPushed();
})->with([
    'still signed out' => [true, ['loggedIn' => false, 'authMethod' => 'none']],
    'nothing failed' => [false, ['loggedIn' => true, 'authMethod' => 'claude.ai']],
])->group('AI-005');

test('sending another message drops the one waiting for sign-in', function () {
    Queue::fake();
    $message = $this->project->messages()->create(['role' => MessageRole::User, 'content' => 'Build a timer']);
    $this->project->update(['sign_in_retry_message_id' => $message->id]);

    $this->actingAs($this->user)->post(route('projects.messages.store', $this->project), ['content' => 'Build a clock instead']);

    expect($this->project->fresh()->sign_in_retry_message_id)->toBeNull();
})->group('AI-005');

test('only the owner can pick the chat back up', function () {
    $this->actingAs(User::factory()->has(AgentConnection::factory())->create())
        ->postJson(route('projects.claude-login.resume', $this->project))
        ->assertForbidden();
})->group('AI-005');

test('every sandbox of the user syncs their home folder, which carries the Claude sign-in', function () {
    $other = Project::factory()->for($this->user)->create();

    CreateSandbox::dispatchSync($other);

    $sandbox = $other->fresh()->sandbox;

    expect(collect($this->provider->created)->last()->env)->toHaveKey('ONEDROP_DRIVE_URL')
        ->and(app(HomeSync::class)->placeFor($sandbox)['space']->userId)->toBe($this->user->id);
})->group('AI-005', 'DRIVE-005');

test('the workspace offers Claude Code\'s own sign-in in the Shell tab', function (string $shellUrl, string $loginUrl) {
    $this->sandbox->update(['shell_url' => $shellUrl]);

    $this->actingAs($this->user)
        ->get(route('projects.show', $this->project))
        ->assertInertia(fn ($page) => $page->component('projects/show')
            ->where('claudeSubscription', true)
            ->where('sandbox.claude_login_url', $loginUrl));
})->with([
    'docker' => ['http://127.0.0.1:7681', 'http://127.0.0.1:7681/?arg=claude-login'],
    'runtime, whose address carries its token' => ['https://7681-abc.runtimehost.com/?runtime_preview_token=t', 'https://7681-abc.runtimehost.com/?runtime_preview_token=t&arg=claude-login'],
])->group('AI-005');

test('the workspace tells the chat when a message is waiting for a Claude sign-in', function (bool $waiting) {
    $message = $this->project->messages()->create(['role' => MessageRole::User, 'content' => 'Build a timer']);
    $this->project->update(['sign_in_retry_message_id' => $waiting ? $message->id : null]);

    $this->actingAs($this->user)
        ->get(route('projects.show', $this->project))
        ->assertInertia(fn ($page) => $page->where('project.waiting_for_sign_in', $waiting));
})->with(['waiting' => true, 'not waiting' => false])->group('AI-005');

test('signing out logs Claude Code out in the user\'s running sandboxes and deletes the sign-in from their home folder', function () {
    Storage::fake('local');
    $home = app(HomeSync::class);
    $space = $home->space($this->user, $this->user->currentOrganization());
    $drive = app(Drive::class);
    $claude = $drive->createFolder($space, null, '.claude', null);
    $upload = $drive->startUpload($this->user->currentOrganization(), 2);
    $drive->receivePart($upload, 0, '{}');
    $credentials = $drive->finishUpload($upload, $space, $claude, '.credentials.json', null);
    $upload = $drive->startUpload($this->user->currentOrganization(), 2);
    $drive->receivePart($upload, 0, '{}');
    $settings = $drive->finishUpload($upload, $space, $claude, 'settings.json', null);
    Sandbox::factory()->for(Project::factory())->create(['external_id' => 'someone-else']);
    Sandbox::factory()->for(Project::factory()->for($this->user))->create(['external_id' => 'paused', 'status' => SandboxStatus::Paused]);

    (new SignOutOfClaude($this->user->id))->handle($this->provider, $home);

    expect($this->provider->executed)->toBe([['id' => 'ctr-1', 'command' => ['claude', 'auth', 'logout'], 'env' => [], 'detach' => false, 'root' => false]])
        ->and($credentials->fresh()->trashed_at)->not->toBeNull()
        ->and($settings->fresh()->trashed_at)->toBeNull();
})->group('AI-005', 'DRIVE-005');

test('tests never sign the developer out of their real Claude login', function () {
    expect(config('sandbox.providers.docker.storage_path'))
        ->toStartWith(sys_get_temp_dir())
        ->not->toStartWith(storage_path());
})->group('AI-005');

test('a rejected API key is explained without mentioning signing in', function () {
    $user = User::factory()->has(AgentConnection::factory())->create();
    $project = Project::factory()->for($user)->create(['status' => ProjectStatus::Working]);
    $sandbox = Sandbox::factory()->for($project)->create();

    $this->withToken($sandbox->issueEventsToken())
        ->postJson(route('sandbox-events.store', $sandbox), ['agent' => 'claude_code', 'events' => [
            ['type' => 'result', 'is_error' => true, 'api_error_status' => 401, 'result' => 'Failed to authenticate. API Error: 401 API key is invalid.'],
        ]])
        ->assertOk();

    expect($project->messages()->where('role', MessageRole::Assistant)->sole()->content)->toBe('Claude rejected your API key. Reconnect Claude in Settings → AI.');
})->group('AI-005');

test('saved Claude subscription tokens become sign-ins and the tokens are deleted', function () {
    $user = User::factory()->create();
    DB::table('agent_connections')->insert([
        'user_id' => $user->id,
        'provider' => 'claude',
        'credential_type' => 'oauth_token',
        'credential' => Crypt::encryptString('sk-ant-oat01-saved-token'),
        'hint' => 'oken',
        'is_default' => true,
        'verified_at' => null,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    (require database_path('migrations/2026_09_29_151005_convert_claude_subscription_tokens_to_sign_ins.php'))->up();

    $connection = $user->agentConnections()->sole();
    expect($connection->credential_type)->toBe(CredentialType::ClaudeLogin)
        ->and($connection->credential)->toBe('')
        ->and($connection->hint)->toBe('')
        ->and(DB::table('agent_connections')->where('user_id', $user->id)->value('credential'))->not->toContain('sk-ant-oat');
})->group('AI-005');

test('the chat starts Claude Code\'s own sign-in in the sandbox and gets Claude\'s sign-in page', function () {
    $url = 'https://claude.com/cai/oauth/authorize?code=true&client_id=abc&state=xyz';
    $this->provider->execUsing = fn (array $command) => new ExecResult(0, "{$url}\n");

    $this->actingAs($this->user)
        ->postJson(route('projects.claude-login.start', $this->project))
        ->assertOk()
        ->assertExactJson(['url' => $url]);

    expect(collect($this->provider->executed)->pluck('command'))->toContain(['/opt/onedrop/claude-login', 'start']);
})->group('AI-005');

test('a sandbox on an older image gets the sign-in script copied in before the sign-in starts', function () {
    $url = 'https://claude.com/cai/oauth/authorize?code=true&client_id=abc&state=xyz';
    // The sandbox's tools hash to nothing: claude-login is missing, as on an image built before it.
    $this->provider->execUsing = fn (array $command) => new ExecResult(0, $command[0] === '/opt/onedrop/claude-login' ? "{$url}\n" : '');

    $this->actingAs($this->user)
        ->postJson(route('projects.claude-login.start', $this->project))
        ->assertOk()
        ->assertExactJson(['url' => $url]);

    expect($this->provider->installed)->toHaveCount(1)
        ->and($this->provider->installed[0]['id'])->toBe('ctr-1')
        ->and($this->provider->installed[0]['files'])->toBe(['claude-login']);
})->group('AI-005');

test('a sign-in page that isn\'t Claude\'s is never passed on', function (string $output, int $exitCode) {
    $this->provider->execUsing = fn () => new ExecResult($exitCode, $output);

    $this->actingAs($this->user)
        ->postJson(route('projects.claude-login.start', $this->project))
        ->assertStatus(503)
        ->assertJsonPath('message', 'Claude Code\'s sign-in didn\'t start. Sign in in the Shell instead.');
})->with([
    'another site' => ['https://claude.com.evil.test/oauth/authorize?x=1', 0],
    'not https' => ['http://claude.com/cai/oauth/authorize?x=1', 0],
    'not the sign-in page' => ['https://claude.com/download', 0],
    'didn\'t start' => ['', 1],
])->group('AI-005');

test('the sign-in panel waits for the sandbox to be running', function () {
    $this->sandbox->update(['status' => SandboxStatus::Paused]);

    $this->actingAs($this->user)
        ->postJson(route('projects.claude-login.start', $this->project))
        ->assertConflict();

    expect($this->provider->executed)->toBe([]);
})->group('AI-005');

test('the code from Claude\'s sign-in page is typed into Claude Code\'s sign-in, passed in its environment', function () {
    $this->provider->execUsing = fn (array $command) => $command[1] === 'code'
        ? new ExecResult(0, "signed-in\n")
        : new ExecResult(0, json_encode(['loggedIn' => true, 'authMethod' => 'claude.ai', 'email' => 'dev@example.com']));

    $this->actingAs($this->user)
        ->postJson(route('projects.claude-login.code', $this->project), ['code' => ' abc_123-X#state-456 '])
        ->assertOk()
        ->assertExactJson(['signed_in' => true, 'email' => 'dev@example.com']);

    expect($this->provider->executed[0])->toMatchArray([
        'command' => ['/opt/onedrop/claude-login', 'code'],
        'env' => ['CLAUDE_LOGIN_CODE' => 'abc_123-X#state-456'],
    ]);
})->group('AI-005');

test('a code Claude rejects, or a sign-in that expired, shows an error to try again', function (string $output, string $error) {
    $this->provider->execUsing = fn () => new ExecResult(1, $output);

    $this->actingAs($this->user)
        ->postJson(route('projects.claude-login.code', $this->project), ['code' => 'abc#def'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['sign_in' => $error]);
})->with([
    'rejected' => ['failed Login failed: Request failed with status code 400', 'Claude didn\'t accept that code'],
    'expired' => ['expired', 'This sign-in has expired'],
    'no answer' => ['', 'didn\'t answer'],
])->group('AI-005');

test('only a code from Claude\'s sign-in page is typed into the sandbox', function () {
    $this->actingAs($this->user)
        ->postJson(route('projects.claude-login.code', $this->project), ['code' => "abc; rm -rf /\n"])
        ->assertJsonValidationErrors(['code' => 'doesn\'t look like the code']);

    expect($this->provider->executed)->toBe([]);
})->group('AI-005');

test('only people who can change the project can sign its sandbox in', function () {
    $this->actingAs(User::factory()->has(AgentConnection::factory())->create())
        ->postJson(route('projects.claude-login.start', $this->project))
        ->assertForbidden();
})->group('AI-005');
