<?php

use App\Enums\MessageRole;
use App\Enums\MoveSource;
use App\Enums\OldSandboxStatus;
use App\Enums\ProjectStatus;
use App\Enums\SandboxMovePhase;
use App\Enums\SandboxStatus;
use App\Jobs\FinishSnapshot;
use App\Jobs\ForkTaskSandbox;
use App\Jobs\MoveProjectSandbox;
use App\Jobs\RecoverSandbox;
use App\Jobs\RunAgentTask;
use App\Jobs\TakeSnapshot;
use App\Jobs\UpdateSandbox;
use App\Models\AgentConnection;
use App\Models\Project;
use App\Models\ProjectSnapshot;
use App\Models\Sandbox;
use App\Models\SandboxMove;
use App\Models\Task;
use App\Models\User;
use App\Sandbox\Agents\AgentQueue;
use App\Sandbox\ExecResult;
use App\Sandbox\ProjectBackups;
use App\Sandbox\ProjectSnapshots;
use App\Sandbox\Providers\FakeSandboxProvider;
use App\Sandbox\Providers\RoutingSandboxProvider;
use App\Sandbox\Publishing\FakePublisher;
use App\Sandbox\Publishing\Publisher;
use App\Sandbox\SandboxException;
use App\Sandbox\SandboxMover;
use App\Sandbox\SandboxProvider;
use App\Sandbox\SandboxProviders;
use App\Sandbox\SandboxSpec;
use App\Sandbox\SandboxTools;
use App\Sandbox\SandboxUpdater;
use App\Sandbox\SandboxWaitLimit;
use App\Sandbox\TemporarySandboxException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;

/**
 * A provider whose sandboxes answer the snapshot tool, take and unpack snapshots in the background (done by the next
 * status check, or never with $stuck), and stop answering when listed in $dead.
 */
function movingProvider(): FakeSandboxProvider
{
    return new class extends FakeSandboxProvider
    {
        /** @var array<string, string> */
        public array $fingerprints = ['workspace' => 'w1', 'deps' => 'd1', 'home' => 'h1', 'storage' => 's1'];

        /** @var list<string> sandboxes that don't answer */
        public array $dead = [];

        /** Background work never finishes. */
        public bool $stuck = false;

        /** @var array<string, string> status output by work directory */
        public array $work = [];

        /** @var list<array{string, list<string>}> [sandbox, layers] taken */
        public array $taken = [];

        /** @var list<array{string, list<string>}> [sandbox, layers] unpacked */
        public array $unpacked = [];

        /** @var list<string> */
        public array $destroyed = [];

        /** @var list<string> where background work said it was done (ONEDROP_DONE_URL), not yet delivered */
        public array $callbacks = [];

        /** Makes ids as a computer's are ("<computer>:onedrop-…") when set. */
        public ?int $computer = null;

        public function create(SandboxSpec $spec): string
        {
            if ($this->computer === null) {
                return parent::create($spec);
            }

            $id = "{$this->computer}:onedrop-".Str::lower(Str::random(8));
            $this->created[$id] = $spec;

            return $id;
        }

        public function exec(string $id, array $command, array $env = [], bool $detach = false, bool $root = false): ExecResult
        {
            if (in_array($id, $this->dead, true)) {
                throw new TemporarySandboxException("The sandbox didn't answer in time.");
            }

            $this->executed[] = ['id' => $id, 'command' => $command, 'env' => $env, 'detach' => $detach, 'root' => $root];
            $tool = SandboxTools::PATH.'/snapshot';

            if (($command[0] ?? null) !== $tool) {
                return str_contains($command[2] ?? '', 'ONEDROP_TOOL_PATHS')
                    ? new ExecResult(0, collect(app(SandboxTools::class)->expected())->map(fn ($hash, $path) => "{$hash}  {$path}")->implode("\n"))
                    : new ExecResult(0, '');
            }

            return match ($command[1]) {
                'fingerprint' => new ExecResult(0, collect($this->fingerprints)->map(fn ($hash, $layer) => "{$layer} {$hash}")->implode("\n")),
                'compression' => new ExecResult(0, "zst\n"),
                'begin' => tap(new ExecResult(0, ''), fn () => $this->work[$command[2]] = "running\n::error::\n"),
                'take' => $this->background($command[2], $env, function () use ($id, $command) {
                    $this->taken[] = [$id, array_slice($command, 3)];

                    return collect(array_slice($command, 3))->map(fn ($layer) => "{$layer} zst 1048576")->implode("\n");
                }),
                'unpack' => $this->background($command[2], $env, function () use ($id, $command) {
                    $this->unpacked[] = [$id, array_slice($command, 3)];

                    return '';
                }),
                'status' => new ExecResult(0, $this->work[$command[2]] ?? "none\n::error::\n"),
                default => new ExecResult(0, ''),
            };
        }

        /**
         * @param  Closure(): string  $work
         */
        /**
         * @param  array<string, string>  $env
         */
        protected function background(string $directory, array $env, Closure $work): ExecResult
        {
            if (! $this->stuck) {
                $this->work[$directory] = "done\n".$work()."\n::error::\n";

                if (isset($env['ONEDROP_DONE_URL'])) {
                    $this->callbacks[] = $env['ONEDROP_DONE_URL'];
                }
            }

            return new ExecResult(0, '');
        }

        public function destroy(string $id): void
        {
            $this->destroyed[] = $id;
            parent::destroy($id);
        }
    };
}

/**
 * The sandboxes' background work calls the app back, as a real sandbox does once it's done; each call may start more.
 */
function sandboxesCallBack(FakeSandboxProvider ...$providers): void
{
    do {
        $urls = [];

        foreach ($providers as $provider) {
            array_push($urls, ...$provider->callbacks);
            $provider->callbacks = [];
        }

        foreach ($urls as $url) {
            test()->post(Str::after($url, rtrim((string) config('sandbox.callback_url'), '/')))->assertNoContent();
        }
    } while ($urls !== []);
}

beforeEach(function () {
    Sleep::fake(syncWithCarbon: true);
    config(['filesystems.disks.local.driver' => 's3', 'sandbox.snapshot_disk' => 'local', 'sandbox.provider' => 'blaxel']);
    Storage::fake('local', ['serve' => true]);
    Storage::disk('local')->buildTemporaryUploadUrlsUsing(fn (string $path) => ['url' => "https://bucket.test/{$path}?put", 'headers' => []]);
    Storage::disk('local')->buildTemporaryUrlsUsing(fn (string $path) => "https://bucket.test/{$path}?get");
    app()->instance(Publisher::class, new FakePublisher);

    $this->runtime = movingProvider();
    $this->blaxel = movingProvider();
    app()->instance(SandboxProvider::class, new RoutingSandboxProvider([
        'runtime' => fn () => $this->runtime,
        'blaxel' => fn () => $this->blaxel,
    ], 'blaxel'));

    $this->user = User::factory()->has(AgentConnection::factory())->create();
    $this->project = Project::factory()->for($this->user)->create(['agent_session_id' => 'ses_1']);
    $this->sandbox = Sandbox::factory()->for($this->project)->create(['provider' => 'runtime', 'external_id' => 'rt-1', 'last_active_at' => now()->subHour(), 'used_at' => now()->subHour()]);
    $this->runtime->created['rt-1'] = new SandboxSpec('old');
});

test('a sandbox on a provider that is no longer where its project runs moves at once, through a fresh snapshot', function () {
    expect(app(SandboxMover::class)->moveMisplaced())->toBe(1)
        // Waiting on the new sandbox to unpack the files, which says when it's done.
        ->and($this->project->sandboxMoves()->sole()->phase)->toBe(SandboxMovePhase::Restoring);

    sandboxesCallBack($this->runtime, $this->blaxel);

    $move = $this->project->sandboxMoves()->sole();
    $sandbox = $this->sandbox->fresh();

    expect($move->phase)->toBe(SandboxMovePhase::Done)
        ->and($move->source)->toBe(MoveSource::Fresh)
        ->and($move->old_status)->toBe(OldSandboxStatus::Removed)
        ->and($sandbox->provider)->toBe('blaxel')
        ->and($sandbox->status)->toBe(SandboxStatus::Running)
        ->and($this->blaxel->created)->toHaveKey($sandbox->external_id)
        // Packed and uploaded by the old sandbox, unpacked by the new one, both in the background.
        ->and($this->runtime->taken)->toBe([['rt-1', ProjectSnapshots::LAYERS]])
        ->and($this->blaxel->unpacked)->toBe([[$sandbox->external_id, ProjectSnapshots::LAYERS]])
        ->and($this->runtime->paused)->toBe(['rt-1'])
        ->and($this->runtime->destroyed)->toBe(['rt-1'])
        ->and(collect($this->blaxel->executed)->pluck('command')->all())->toContain(['/opt/onedrop/restart'])
        ->and($move->snapshot->status)->toBe(ProjectSnapshot::READY)
        ->and($this->project->fresh()->agent_session_id)->toBe('ses_1')
        // Nobody was using it, so it sleeps once the move lets go of it (SBX-014).
        ->and($this->blaxel->deadline($sandbox->external_id))->toBeNull()
        ->and($sandbox->holds()->count())->toBe(0);
})->group('SBX-005');

test('turning a provider off in Settings moves its sandboxes, without a command', function () {
    Queue::fake();
    fakeSandboxImages();
    config(['sandbox.provider' => 'runtime', 'sandbox.providers.runtime.api_key' => 'rt-key', 'sandbox.providers.blaxel.api_key' => 'bl-key', 'sandbox.providers.blaxel.workspace' => 'acme']);
    $admin = User::factory()->admin()->create();

    $this->actingAs($admin)->put(route('admin.sandboxes.update', 'blaxel'), ['enabled' => true]);
    $this->actingAs($admin)->put(route('admin.sandboxes.reorder'), ['providers' => ['runtime', 'blaxel', 'docker', 'e2b']]);

    expect(SandboxMove::query()->count())->toBe(0);

    $this->actingAs($admin)->put(route('admin.sandboxes.update', 'runtime'), ['enabled' => false])
        ->assertSessionHas('inertia.flash_data.toast.message', 'New projects now run on Blaxel. Moving 1 sandbox to Blaxel.');

    $move = $this->project->sandboxMoves()->sole();

    expect($move->to_provider)->toBe('blaxel')
        ->and($move->from_external_id)->toBe('rt-1');
    Queue::assertPushed(MoveProjectSandbox::class, fn (MoveProjectSandbox $job) => $job->move->is($move));
})->group('SBX-005', 'ADMIN-002');

test('putting another provider first moves sandboxes to it at once', function () {
    Queue::fake();
    fakeSandboxImages();
    config(['sandbox.provider' => 'runtime', 'sandbox.providers.runtime.api_key' => 'rt-key', 'sandbox.providers.blaxel.api_key' => 'bl-key', 'sandbox.providers.blaxel.workspace' => 'acme']);
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin)->put(route('admin.sandboxes.update', 'blaxel'), ['enabled' => true]);
    $this->actingAs($admin)->put(route('admin.sandboxes.reorder'), ['providers' => ['runtime', 'blaxel', 'docker', 'e2b']]);

    $this->actingAs($admin)->put(route('admin.sandboxes.reorder'), ['providers' => ['blaxel', 'runtime', 'docker', 'e2b']]);

    expect($this->project->sandboxMoves()->sole()->to_provider)->toBe('blaxel');
})->group('SBX-005', 'ADMIN-002');

test('a move doesn\'t check back on the sandbox\'s background work: the sandbox says when it\'s done', function () {
    $this->runtime->stuck = true;
    $move = app(SandboxMover::class)->start($this->sandbox, 'provider', queue: false);
    $job = (new MoveProjectSandbox($move))->withFakeQueueInteractions();

    app()->call([$job, 'handle']);

    // Not put back to check again: nothing happens until the sandbox calls.
    $job->assertNotReleased();
    expect($move->fresh()->phase)->toBe(SandboxMovePhase::Snapshotting)
        ->and(collect($this->runtime->executed)->where('command.1', 'take')->sole()['detach'])->toBeTrue()
        ->and(collect($this->runtime->executed)->where('command.1', 'take')->sole()['env']['ONEDROP_DONE_URL'])->toContain('/sandbox-events/snapshots/')
        ->and(MoveProjectSandbox::WAIT_SECONDS)->toBeLessThan($job->timeout)
        ->and($job->timeout)->toBeLessThan(90)
        ->and($this->sandbox->fresh()->external_id)->toBe('rt-1');

    // The sandbox finishes and calls; the move carries on from there, and the new sandbox calls once it has the files.
    $this->runtime->stuck = false;
    $this->runtime->work = array_map(fn ($status) => "done\nworkspace zst 1\ndeps zst 1\nhome zst 1\nstorage zst 1\n::error::\n", $this->runtime->work);
    $this->runtime->callbacks[] = collect($this->runtime->executed)->where('command.1', 'take')->sole()['env']['ONEDROP_DONE_URL'];
    sandboxesCallBack($this->runtime, $this->blaxel);

    expect($move->fresh()->phase)->toBe(SandboxMovePhase::Done)
        ->and($this->sandbox->fresh()->provider)->toBe('blaxel');
})->group('SBX-005');

test('a move waits for the agent to finish its turn in a sandbox that answers', function () {
    $this->project->update(['status' => ProjectStatus::Working]);
    $move = app(SandboxMover::class)->start($this->sandbox, 'provider', queue: false);

    expect(app(SandboxMover::class)->step($move))->toBe(SandboxMover::WAIT)
        ->and($move->fresh()->phase)->toBe(SandboxMovePhase::Starting)
        ->and($move->fresh()->messages)->toBe(['Waiting for the agent to finish its turn.'])
        ->and($this->runtime->taken)->toBe([]);

    // The turn ending starts it again: nothing checks back.
    app(AgentQueue::class)->finished($this->project);
    sandboxesCallBack($this->runtime, $this->blaxel);

    expect($move->fresh()->phase)->toBe(SandboxMovePhase::Done);
})->group('SBX-005');

test('a message sent while its sandbox moves runs once the move is done', function () {
    Queue::fake();
    $move = SandboxMove::query()->create(['project_id' => $this->project->id, 'sandbox_id' => $this->sandbox->id, 'reason' => 'provider', 'phase' => SandboxMovePhase::Restoring]);
    $message = $this->project->messages()->create(['role' => MessageRole::User, 'content' => 'Add a page']);

    app()->call([new RunAgentTask($this->project, $message), 'handle']);

    // Held by the move, not put back to check again.
    expect($this->project->fresh()->status)->not->toBe(ProjectStatus::Working)
        ->and($move->fresh()->options['deferred_messages'])->toBe([$message->id]);
    Queue::assertNotPushed(RunAgentTask::class);

    app(SandboxMover::class)->fail($move, new SandboxException('Blaxel: quota exceeded'));

    Queue::assertPushed(RunAgentTask::class, fn (RunAgentTask $job) => $job->message->is($message));
})->group('SBX-005');

test('a sandbox that doesn\'t answer moves from the latest snapshot, and is kept and checked on', function () {
    Queue::fake([RecoverSandbox::class]);
    $earlier = ProjectSnapshot::factory()->for($this->project)->create(['created_at' => now()->subHours(4)]);
    $this->runtime->dead = ['rt-1'];
    $this->project->update(['status' => ProjectStatus::Working]);

    app(SandboxMover::class)->moveMisplaced();
    sandboxesCallBack($this->runtime, $this->blaxel);

    $move = $this->project->sandboxMoves()->sole();
    $sandbox = $this->sandbox->fresh();

    expect($move->phase)->toBe(SandboxMovePhase::Done)
        ->and($move->from_answered)->toBeFalse()
        ->and($move->source)->toBe(MoveSource::Snapshot)
        ->and($move->snapshot_id)->toBe($earlier->id)
        ->and($move->old_status)->toBe(OldSandboxStatus::Waiting)
        ->and($sandbox->provider)->toBe('blaxel')
        ->and($this->blaxel->unpacked)->toBe([[$sandbox->external_id, ProjectSnapshots::LAYERS]])
        // Never deleted while it may hold newer files.
        ->and($this->runtime->destroyed)->toBe([])
        // A turn it never finished is over, and the chat says where the files came from.
        ->and($this->project->fresh()->status)->toBe(ProjectStatus::Idle)
        ->and($this->project->messages()->latest('id')->first()->content)->toContain('Runtime Cloud stopped answering')
        ->and($this->project->messages()->latest('id')->first()->content)->toContain('the snapshot from');

    // No timer checks on it: an admin opening Settings → Sandboxes does (at most every 10 minutes).
    Queue::assertNotPushed(RecoverSandbox::class);
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin)->get(route('admin.sandboxes.index'));
    $this->actingAs($admin)->get(route('admin.sandboxes.index'));
    Queue::assertPushedTimes(RecoverSandbox::class, 1);
})->group('SBX-013');

test('without a snapshot, a sandbox that doesn\'t answer moves with its code backup; with neither it stays', function () {
    Queue::fake([RecoverSandbox::class]);
    $this->runtime->dead = ['rt-1'];

    app(SandboxMover::class)->moveMisplaced();

    $move = $this->project->sandboxMoves()->sole();

    expect($move->phase)->toBe(SandboxMovePhase::Failed)
        ->and($move->error)->toContain('no snapshot or backup')
        ->and($this->sandbox->fresh()->external_id)->toBe('rt-1')
        ->and($this->blaxel->created)->toBe([]);

    Storage::disk('local')->put("backups/projects/{$this->project->id}/repo.bundle", 'bundle');
    app()->instance(ProjectBackups::class, Mockery::mock(ProjectBackups::class, function ($mock) {
        $mock->shouldReceive('exists')->andReturnTrue();
        $mock->shouldReceive('restore')->once()->andReturnTrue();
    }));
    app()->forgetInstance(SandboxMover::class);

    app(SandboxMover::class)->moveMisplaced();

    expect($this->project->sandboxMoves()->latest('id')->first()->source)->toBe(MoveSource::Backup)
        ->and($this->sandbox->fresh()->provider)->toBe('blaxel')
        ->and($this->project->fresh()->agent_session_id)->toBeNull();
})->group('SBX-013');

test('when the old sandbox answers again, its newer files are saved and it is deleted; an admin can restore them', function () {
    ProjectSnapshot::factory()->for($this->project)->create(['layers' => collect(ProjectSnapshots::LAYERS)->mapWithKeys(fn ($layer) => [$layer => ['path' => "p/{$layer}", 'fingerprint' => "{$layer[0]}1", 'compression' => 'zst', 'size' => 1]])->all()]);
    $this->runtime->dead = ['rt-1'];
    app(SandboxMover::class)->moveMisplaced();
    sandboxesCallBack($this->runtime, $this->blaxel);
    $move = $this->project->sandboxMoves()->sole();

    // Still down: nothing to do.
    app(SandboxMover::class)->recover($move);
    expect($move->fresh()->old_status)->toBe(OldSandboxStatus::Waiting);

    // It answers, with newer files: their snapshot is taken in the background, and its call finishes the recovery.
    $this->runtime->dead = [];
    $this->runtime->fingerprints['workspace'] = 'w2';
    app(SandboxMover::class)->recover($move->fresh());
    sandboxesCallBack($this->runtime, $this->blaxel);

    $move->refresh();

    expect($move->old_status)->toBe(OldSandboxStatus::Recovered)
        ->and($move->recoveredSnapshot->reason)->toBe(ProjectSnapshot::RECOVERED)
        ->and($this->runtime->taken)->toBe([['rt-1', ['workspace']]])
        ->and($this->runtime->destroyed)->toBe(['rt-1'])
        // Never what a later move gets by itself.
        ->and(app(ProjectSnapshots::class)->latest($this->project)->id)->not->toBe($move->recovered_snapshot_id);

    $admin = User::factory()->admin()->create();
    $this->actingAs($admin)->get(route('admin.sandboxes.index'))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('moves.0.id', $move->id)->where('moves.0.old_status', 'recovered'));

    $this->actingAs($admin)->post(route('admin.sandboxes.moves.restore', $move))->assertRedirect(route('admin.sandboxes.index'));
    sandboxesCallBack($this->runtime, $this->blaxel);

    $restore = $this->project->sandboxMoves()->latest('id')->first();

    expect($restore->reason)->toBe('restore')
        ->and($restore->snapshot_id)->toBe($move->recovered_snapshot_id)
        ->and($restore->phase)->toBe(SandboxMovePhase::Done);

    $this->actingAs($admin)->get(route('admin.sandboxes.index'))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('moves', fn ($moves) => collect($moves)->doesntContain('old_status', 'recovered')));
})->group('SBX-013');

test('an old sandbox that answers again with nothing newer is just deleted', function () {
    ProjectSnapshot::factory()->for($this->project)->create(['layers' => collect(ProjectSnapshots::LAYERS)->mapWithKeys(fn ($layer) => [$layer => ['path' => "p/{$layer}", 'fingerprint' => "{$layer[0]}1", 'compression' => 'zst', 'size' => 1]])->all()]);
    $this->runtime->dead = ['rt-1'];
    app(SandboxMover::class)->moveMisplaced();
    sandboxesCallBack($this->runtime, $this->blaxel);
    $this->runtime->dead = [];

    $move = $this->project->sandboxMoves()->sole();
    app(SandboxMover::class)->recover($move);

    expect($move->fresh()->old_status)->toBe(OldSandboxStatus::Removed)
        ->and($move->fresh()->recovered_snapshot_id)->toBeNull()
        ->and($this->runtime->taken)->toBe([])
        ->and($this->runtime->destroyed)->toBe(['rt-1']);
})->group('SBX-013');

test('a move that fails leaves the project on its old sandbox, and an admin can try it again', function () {
    $blaxel = $this->blaxel;
    $this->blaxel->dead = ['never'];
    $failing = new class extends FakeSandboxProvider
    {
        public function create(SandboxSpec $spec): string
        {
            throw new SandboxException('Blaxel: quota exceeded');
        }
    };
    app()->instance(SandboxProvider::class, new RoutingSandboxProvider(['runtime' => fn () => $this->runtime, 'blaxel' => fn () => $failing], 'blaxel'));
    app()->forgetInstance(SandboxMover::class);

    app(SandboxMover::class)->moveMisplaced();

    $move = $this->project->sandboxMoves()->sole();

    expect($move->phase)->toBe(SandboxMovePhase::Failed)
        ->and($move->error)->toBe('Blaxel: quota exceeded')
        ->and($this->sandbox->fresh()->external_id)->toBe('rt-1')
        // Its app was stopped for the snapshot, and carries on.
        ->and($this->runtime->started)->toBe(['rt-1']);

    $admin = User::factory()->admin()->create();
    $this->actingAs($admin)->get(route('admin.sandboxes.index'))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('moves.0.phase', 'failed')->where('moves.0.error', 'Blaxel: quota exceeded'));

    app()->instance(SandboxProvider::class, new RoutingSandboxProvider(['runtime' => fn () => $this->runtime, 'blaxel' => fn () => $blaxel], 'blaxel'));
    app()->forgetInstance(SandboxMover::class);
    $this->actingAs($admin)->post(route('admin.sandboxes.moves.retry', $move))->assertRedirect();
    sandboxesCallBack($this->runtime, $blaxel);

    expect($this->sandbox->fresh()->provider)->toBe('blaxel')
        ->and($this->project->sandboxMoves()->latest('id')->first()->phase)->toBe(SandboxMovePhase::Done);

    $this->actingAs($admin)->get(route('admin.sandboxes.index'))
        ->assertInertia(fn (AssertableInertia $page) => $page->has('moves', 0));
})->group('SBX-013');

test('a failed move drops off the list once its project no longer runs on the provider it was going to', function () {
    $failing = new class extends FakeSandboxProvider
    {
        public function create(SandboxSpec $spec): string
        {
            throw new SandboxException('Blaxel: quota exceeded');
        }
    };
    app()->instance(SandboxProvider::class, new RoutingSandboxProvider(['runtime' => fn () => $this->runtime, 'blaxel' => fn () => $failing], 'blaxel'));
    app()->forgetInstance(SandboxMover::class);
    app(SandboxMover::class)->moveMisplaced();
    $admin = User::factory()->admin()->create();

    $this->actingAs($admin)->get(route('admin.sandboxes.index'))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('moves.0.phase', 'failed'));

    // Blaxel is turned off: the sandbox is already where its project runs.
    config(['sandbox.provider' => 'runtime']);

    $this->actingAs($admin)->get(route('admin.sandboxes.index'))
        ->assertInertia(fn (AssertableInertia $page) => $page->has('moves', 0));
})->group('SBX-013');

test('a provider that is full is waited on, not failed', function () {
    $full = new class extends FakeSandboxProvider
    {
        public function create(SandboxSpec $spec): string
        {
            throw new TemporarySandboxException('Runtime has no room for the sandbox right now. Try again in a moment.');
        }
    };
    app()->instance(SandboxProvider::class, new RoutingSandboxProvider(['runtime' => fn () => $this->runtime, 'blaxel' => fn () => $full], 'blaxel'));
    app()->forgetInstance(SandboxMover::class);
    $move = app(SandboxMover::class)->start($this->sandbox, 'provider', queue: false);

    // Tried again in a while: a full provider clears by itself.
    expect(app(SandboxMover::class)->step($move))->toBe(SandboxMover::RETRY_SECONDS)
        ->and($move->fresh()->phase)->toBe(SandboxMovePhase::Creating);

    $this->travel(SandboxMover::GIVE_UP_MINUTES + 1)->minutes();

    expect(app(SandboxMover::class)->step($move->fresh()))->toBeNull()
        ->and($move->fresh()->phase)->toBe(SandboxMovePhase::Failed);
})->group('SBX-005');

test('a step makes a sandbox only with enough time left for it', function () {
    $move = app(SandboxMover::class)->start($this->sandbox, 'provider', queue: false);
    app(SandboxWaitLimit::class)->start(SandboxMover::CREATE_SECONDS - 5);

    // A fresh job's time, right away.
    expect(app(SandboxMover::class)->step($move))->toBe(1)
        ->and($move->fresh()->phase)->toBe(SandboxMovePhase::Creating)
        ->and($this->blaxel->created)->toBe([]);
})->group('SBX-005');

test('one step of a move at a time: a second one waits, and then sees the sandbox the first made', function () {
    $move = app(SandboxMover::class)->start($this->sandbox, 'provider', queue: false);
    $stale = SandboxMove::find($move->id);
    $lock = Cache::lock("sandbox-move-step:{$move->id}", 60);
    $lock->get();

    // A command waiting on the move and the queue job its sandbox's callback started, at once.
    expect(app(SandboxMover::class)->step($stale))->toBe(SandboxMover::BUSY_SECONDS)
        ->and($this->blaxel->created)->toBe([]);

    $lock->release();
    app(SandboxMover::class)->step($move);
    $made = array_keys($this->blaxel->created);

    // The other one's copy of the move still says Creating: it makes nothing more.
    app(SandboxMover::class)->step($stale);

    expect($made)->toHaveCount(1)
        ->and(array_keys($this->blaxel->created))->toBe($made)
        ->and($move->fresh()->to_external_id)->toBe($made[0]);
})->group('SBX-005');

test('a task\'s copy moves too, through a snapshot of its own that is deleted afterwards', function () {
    $task = Task::factory()->for($this->project)->create();
    $copy = Sandbox::factory()->for($this->project)->create(['task_id' => $task->id, 'provider' => 'runtime', 'external_id' => 'rt-copy']);

    expect(app(SandboxMover::class)->moveMisplaced())->toBe(2);
    sandboxesCallBack($this->runtime, $this->blaxel);

    $move = SandboxMove::query()->where('sandbox_id', $copy->id)->sole();

    expect($move->phase)->toBe(SandboxMovePhase::Done)
        ->and($copy->fresh()->provider)->toBe('blaxel')
        ->and($this->runtime->taken)->toContain(['rt-copy', ProjectSnapshots::LAYERS])
        ->and($move->snapshot_id)->toBeNull() // carried, then deleted
        ->and(ProjectSnapshot::query()->whereNotNull('task_id')->count())->toBe(0)
        ->and(app(ProjectSnapshots::class)->latest($this->project)->task_id)->toBeNull();
})->group('SBX-005');

test('a project going unused gets a snapshot, so work done only in the Shell is kept', function () {
    Queue::fake([TakeSnapshot::class]);
    config(['sandbox.provider' => 'runtime']);
    $this->sandbox->forceFill(['last_active_at' => now()->subMinutes(11)])->save();

    app()->call([(new UpdateSandbox($this->project))->withFakeQueueInteractions(), 'handle']);

    Queue::assertPushed(TakeSnapshot::class, fn (TakeSnapshot $job) => $job->reason === 'idle');
})->group('SBX-009');

test('a snapshot job only starts it: the sandbox stays awake until it says it\'s done, and sleeps then', function () {
    config(['sandbox.provider' => 'runtime']);
    $this->runtime->stuck = true;
    $job = (new TakeSnapshot($this->project, 'idle'))->withFakeQueueInteractions();

    app()->call([$job, 'handle']);

    $job->assertNotReleased();
    $pending = $this->project->snapshots()->sole();
    expect($pending->status)->toBe(ProjectSnapshot::PENDING)
        ->and($this->runtime->suspended())->toBe([])
        ->and($this->sandbox->fresh()->isAwake())->toBeTrue();

    $this->runtime->stuck = false;
    $this->runtime->work = array_map(fn () => "done\nworkspace zst 5\n::error::\n", $this->runtime->work);
    $this->runtime->callbacks[] = collect($this->runtime->executed)->where('command.1', 'take')->sole()['env']['ONEDROP_DONE_URL'];
    sandboxesCallBack($this->runtime);

    expect($pending->fresh()->status)->toBe(ProjectSnapshot::READY)
        ->and($this->project->snapshots()->count())->toBe(1)
        ->and($this->runtime->deadline('rt-1'))->toBeNull();
})->group('SBX-009');

test('a project going unused whose snapshot can\'t be taken sleeps again, not left awake', function () {
    config(['sandbox.provider' => 'runtime']);
    // The sandbox can't read some of its files.
    $this->runtime->fingerprints['workspace'] = '';

    app()->call([(new TakeSnapshot($this->project, 'idle'))->withFakeQueueInteractions(), 'handle']);

    expect($this->project->snapshots()->count())->toBe(0)
        ->and($this->runtime->deadline('rt-1'))->toBeNull()
        ->and($this->sandbox->fresh()->suspended_at)->not->toBeNull();
})->group('SBX-009');

test('a project going unused whose snapshot fails in the sandbox sleeps once it says so, and what it packed is removed', function () {
    config(['sandbox.provider' => 'runtime']);
    $this->runtime->stuck = true;

    app()->call([(new TakeSnapshot($this->project, 'idle'))->withFakeQueueInteractions(), 'handle']);

    $this->runtime->stuck = false;
    $this->runtime->work = array_map(fn () => "failed\n::error::\ntar: Exiting with failure status\n", $this->runtime->work);
    $this->runtime->callbacks[] = collect($this->runtime->executed)->where('command.1', 'take')->sole()['env']['ONEDROP_DONE_URL'];
    sandboxesCallBack($this->runtime);

    $snapshot = $this->project->snapshots()->sole();
    expect($snapshot->status)->toBe(ProjectSnapshot::FAILED)
        ->and($this->runtime->deadline('rt-1'))->toBeNull()
        // Its packed layers are the size of the app: one left behind filled a Main's disk (ADMIN-010).
        ->and(collect($this->runtime->executed)->pluck('command')->all())->toContain(['rm', '-rf', "/tmp/onedrop-snapshot-{$snapshot->id}"]);
})->group('SBX-009', 'ADMIN-010');

test('a sandbox whose call never comes is found out by the safety checks', function () {
    config(['sandbox.provider' => 'runtime']);
    Queue::fake([FinishSnapshot::class]);
    $this->runtime->stuck = true;

    app()->call([(new TakeSnapshot($this->project, 'turn'))->withFakeQueueInteractions(), 'handle']);

    $pending = $this->project->snapshots()->sole();
    Queue::assertPushed(FinishSnapshot::class, fn ($job) => $job->snapshot->is($pending) && $job->check === 1 && $job->delay !== null);

    // Still at it after 15 minutes: one more check, after which it's given up on.
    Queue::fake([FinishSnapshot::class]);
    app()->call([new FinishSnapshot($pending, 1), 'handle']);
    Queue::assertPushed(FinishSnapshot::class, fn ($job) => $job->check === 2);

    $this->travel(31)->minutes();
    app()->call([new FinishSnapshot($pending, 2), 'handle']);

    expect($pending->fresh()->status)->toBe(ProjectSnapshot::FAILED);
})->group('SBX-009');

test('sandbox:update waits for the move and says how it went', function () {
    $this->artisan('sandbox:update', ['project' => $this->project->id])
        ->expectsOutputToContain("Updated project {$this->project->id}.")
        ->assertSuccessful();

    expect($this->sandbox->fresh()->provider)->toBe('blaxel')
        ->and(app(SandboxUpdater::class)->isOutdated($this->project->fresh()))->toBeFalse();
})->group('SBX-005');

test('a move that hasn\'t started is called off when the toggles change back', function () {
    $move = app(SandboxMover::class)->start($this->sandbox, 'provider', queue: false);
    config(['sandbox.provider' => 'runtime']);

    expect(app(SandboxMover::class)->step($move))->toBeNull()
        ->and($move->fresh()->phase)->toBe(SandboxMovePhase::Done)
        ->and($move->fresh()->messages)->toBe(['No longer needed: the project runs on Runtime Cloud again.'])
        ->and($this->runtime->taken)->toBe([])
        ->and($this->blaxel->created)->toBe([])
        ->and($this->sandbox->fresh()->external_id)->toBe('rt-1');
})->group('SBX-005');

test('a provider without its sandbox image can\'t become the one projects move to', function () {
    Queue::fake();
    Http::fake([
        '*/images/sandbox/*' => Http::response(['error' => 'not found'], 404),
        '*/images/resolve*' => Http::response(['id' => 'img-1']),
    ]);
    config(['sandbox.provider' => 'runtime', 'sandbox.providers.runtime.api_key' => 'rt-key', 'sandbox.providers.blaxel.api_key' => 'bl-key', 'sandbox.providers.blaxel.workspace' => 'acme']);
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin)->put(route('admin.sandboxes.update', 'blaxel'), ['enabled' => true]);
    $this->actingAs($admin)->put(route('admin.sandboxes.reorder'), ['providers' => ['runtime', 'blaxel', 'docker', 'e2b']]);

    $this->actingAs($admin)->put(route('admin.sandboxes.reorder'), ['providers' => ['blaxel', 'runtime', 'docker', 'e2b']])
        ->assertSessionHasErrors(['providers' => "Projects can't move to Blaxel yet: The sandbox image [onedrop-sandbox] isn't on Blaxel yet. Run `php artisan sandbox:build-image`."]);
    $this->actingAs($admin)->put(route('admin.sandboxes.update', 'runtime'), ['enabled' => false])
        ->assertSessionHasErrors('enabled');

    expect(config('sandbox.provider'))->toBe('runtime')
        ->and(app(SandboxProviders::class)->enabled())->toBe(['runtime', 'blaxel'])
        ->and(SandboxMove::query()->count())->toBe(0);
})->group('SBX-005', 'ADMIN-002');

test('a move whose new sandbox couldn\'t be made fails before waking or snapshotting the old one', function () {
    $this->blaxel->missingImage = "The sandbox image [onedrop-sandbox] isn't on Blaxel yet.";

    app(SandboxMover::class)->moveMisplaced();

    expect($this->project->sandboxMoves()->sole()->error)->toBe("The sandbox image [onedrop-sandbox] isn't on Blaxel yet.")
        ->and($this->runtime->executed)->toBe([])
        ->and($this->runtime->paused)->toBe([]);
})->group('SBX-005');

test('a sandbox deleted outside the app is replaced from its latest snapshot when its project is opened', function () {
    $earlier = ProjectSnapshot::factory()->for($this->project)->create(['created_at' => now()->subHours(2)]);
    $this->sandbox->forceFill(['suspended_at' => now()->subHour()])->save();
    $this->runtime->gone = ['rt-1'];

    expect($this->sandbox->fresh()->used())->toBeFalse();
    sandboxesCallBack($this->runtime, $this->blaxel);

    $move = $this->project->sandboxMoves()->sole();
    $sandbox = $this->sandbox->fresh();

    expect($move->reason)->toBe('lost')
        ->and($move->phase)->toBe(SandboxMovePhase::Done)
        ->and($move->source)->toBe(MoveSource::Snapshot)
        ->and($move->snapshot_id)->toBe($earlier->id)
        // Nothing left to ask, keep or check on.
        ->and($move->from_external_id)->toBeNull()
        ->and($move->old_status)->toBeNull()
        ->and($this->runtime->executed)->toBe([])
        ->and($sandbox->status)->toBe(SandboxStatus::Running)
        ->and($sandbox->external_id)->not->toBe('rt-1')
        ->and($this->blaxel->unpacked)->toBe([[$sandbox->external_id, ProjectSnapshots::LAYERS]])
        ->and($this->project->messages()->get()->last()->content)->toContain('deleted outside onedrop')
        ->and($this->project->messages()->get()->last()->content)->toContain('its snapshot from')
        // Said as soon as it started, too: the move takes a while.
        ->and($this->project->messages()->where('role', MessageRole::Activity)->sole()->content)->toContain('Rebuilding it');
})->group('SBX-016');

test('a deleted sandbox with no snapshot or backup shows as failed, saying why', function () {
    $this->sandbox->forceFill(['suspended_at' => now()->subHour()])->save();
    $this->runtime->gone = ['rt-1'];

    $this->sandbox->fresh()->used();

    $sandbox = $this->sandbox->fresh();

    expect($this->project->sandboxMoves()->sole()->phase)->toBe(SandboxMovePhase::Failed)
        ->and($sandbox->status)->toBe(SandboxStatus::Failed)
        ->and($sandbox->external_id)->toBeNull()
        ->and($sandbox->error)->toContain('deleted outside onedrop')
        ->and($this->blaxel->created)->toBe([]);
})->group('SBX-016');

test('a pull request task whose copy was deleted checks its branch out again in a fresh sandbox', function () {
    Queue::fake([ForkTaskSandbox::class]);
    $task = Task::factory()->for($this->project)->create(['pull_request_number' => 12, 'pull_request_branch' => 'fix', 'pull_request_base' => 'main']);
    $copy = Sandbox::factory()->for($this->project)->create(['task_id' => $task->id, 'provider' => 'runtime', 'external_id' => 'rt-copy', 'suspended_at' => now()]);
    $this->runtime->gone = ['rt-copy'];

    $copy->used();

    expect($copy->fresh()->status)->toBe(SandboxStatus::Creating)
        ->and($copy->fresh()->external_id)->toBeNull()
        ->and($task->messages()->latest('id')->first()->content)->toContain('Checking out #12 again')
        ->and($this->project->sandboxMoves()->count())->toBe(0);
    Queue::assertPushed(ForkTaskSandbox::class, fn (ForkTaskSandbox $job) => $job->task->is($task) && $job->checkOutOnly);
})->group('SBX-016');

test('any other task whose copy was deleted shows it as failed, with Try again', function () {
    Queue::fake([ForkTaskSandbox::class]);
    $task = Task::factory()->for($this->project)->create();
    $copy = Sandbox::factory()->for($this->project)->create(['task_id' => $task->id, 'provider' => 'runtime', 'external_id' => 'rt-copy', 'suspended_at' => now()]);
    $this->runtime->gone = ['rt-copy'];

    $copy->used();

    expect($copy->fresh()->status)->toBe(SandboxStatus::Failed)
        ->and($copy->fresh()->external_id)->toBeNull()
        ->and($copy->fresh()->error)->toContain('deleted outside onedrop')
        ->and($task->messages()->latest('id')->first()->content)->toContain('Try again');
    Queue::assertNotPushed(ForkTaskSandbox::class);
})->group('SBX-016');

/**
 * The project's routing with a computer beside the cloud providers, its sandboxes' ids naming the computer.
 */
function withComputer(): int
{
    $token = test()->user->createToken('Ada’s MacBook', ['desktop'])->accessToken;
    test()->device = movingProvider();
    test()->device->computer = $token->id;
    app()->instance(SandboxProvider::class, new RoutingSandboxProvider([
        'runtime' => fn () => test()->runtime,
        'blaxel' => fn () => test()->blaxel,
        'device' => fn () => test()->device,
    ], 'blaxel'));
    config(['sandbox.provider' => 'runtime']);

    return $token->id;
}

test('moving a project to a computer takes its tasks\' copies along once Main is there, asleep ones included', function () {
    $computer = withComputer();
    // Its owner is using it as they move it.
    $this->sandbox->forceFill(['used_at' => now()])->save();
    $busy = Task::factory()->for($this->project)->create();
    $asleep = Task::factory()->for($this->project)->create();
    $copy = Sandbox::factory()->for($this->project)->create(['task_id' => $busy->id, 'provider' => 'runtime', 'external_id' => 'rt-copy', 'last_active_at' => now()]);
    $sleeping = Sandbox::factory()->for($this->project)->asleep()->create(['task_id' => $asleep->id, 'provider' => 'runtime', 'external_id' => 'rt-asleep', 'last_active_at' => now()->subHour(), 'suspended_at' => now()->subHour()]);
    $this->runtime->created += ['rt-copy' => new SandboxSpec('copy'), 'rt-asleep' => new SandboxSpec('asleep')];

    $this->project->update(['device_id' => $computer]);
    app(SandboxUpdater::class)->updateIfOutdated($this->project->fresh(), reason: 'computer', options: ['revert_device_id' => null]);
    sandboxesCallBack($this->runtime, $this->device);

    $main = SandboxMove::query()->where('sandbox_id', $this->sandbox->id)->sole();
    $copies = SandboxMove::query()->whereIn('sandbox_id', [$copy->id, $sleeping->id])->get();

    expect($main->phase)->toBe(SandboxMovePhase::Done)
        ->and($main->messages)->toContain('Moving its 2 tasks\' copies next, a few at a time.')
        ->and($copies)->toHaveCount(2)
        ->and($copies->pluck('phase')->unique()->all())->toBe([SandboxMovePhase::Done])
        ->and($copies->pluck('reason')->unique()->all())->toBe(['computer'])
        // Each copy only after Main got there.
        ->and($copies->min('id'))->toBeGreaterThan($main->id);

    foreach ([$this->sandbox, $copy, $sleeping] as $sandbox) {
        expect($sandbox->fresh()->provider)->toBe('device')
            ->and($sandbox->fresh()->external_id)->toStartWith("{$computer}:onedrop-")
            ->and($sandbox->fresh()->isMisplaced())->toBeFalse();
    }

    expect($this->runtime->taken)->toContain(['rt-copy', ProjectSnapshots::LAYERS], ['rt-asleep', ProjectSnapshots::LAYERS])
        ->and($this->runtime->destroyed)->toContain('rt-1', 'rt-copy', 'rt-asleep')
        // On a computer an unused copy sleeps, as it did in the cloud.
        ->and($this->device->deadline($sleeping->fresh()->external_id))->toBeNull();
})->group('DESK-010');

test('a task\'s copy that can\'t move stays where it was and keeps working, and Main stays on the computer', function () {
    $computer = withComputer();
    $task = Task::factory()->for($this->project)->create();
    $copy = Sandbox::factory()->for($this->project)->create(['task_id' => $task->id, 'provider' => 'runtime', 'external_id' => 'rt-copy']);
    $this->runtime->created['rt-copy'] = new SandboxSpec('copy');
    // The copy doesn't answer, and has no snapshot or backup to move from.
    $this->runtime->dead = ['rt-copy'];

    $this->project->update(['device_id' => $computer]);
    app(SandboxUpdater::class)->updateIfOutdated($this->project->fresh(), reason: 'computer', options: ['revert_device_id' => null]);
    sandboxesCallBack($this->runtime, $this->device);

    expect(SandboxMove::query()->where('sandbox_id', $copy->id)->sole()->phase)->toBe(SandboxMovePhase::Failed)
        ->and($copy->fresh()->provider)->toBe('runtime')
        ->and($copy->fresh()->external_id)->toBe('rt-copy')
        ->and($this->sandbox->fresh()->provider)->toBe('device')
        ->and($this->project->fresh()->device_id)->toBe($computer);
})->group('DESK-010');

test('a task\'s copy whose project moved back before its move started stays put', function () {
    $computer = withComputer();
    $task = Task::factory()->for($this->project)->create();
    $copy = Sandbox::factory()->for($this->project)->create(['task_id' => $task->id, 'provider' => 'runtime', 'external_id' => 'rt-copy']);
    $this->project->update(['device_id' => $computer]);

    $move = app(SandboxMover::class)->start($copy, 'computer', queue: false);
    $this->project->update(['device_id' => null]);

    expect(app(SandboxMover::class)->step($move))->toBeNull()
        ->and($move->fresh()->phase)->toBe(SandboxMovePhase::Done)
        ->and($this->device->created)->toBe([])
        ->and($copy->fresh()->external_id)->toBe('rt-copy');
})->group('DESK-010');

test('a sandbox on another computer than its project\'s is misplaced, so moving between computers moves it', function () {
    $computer = withComputer();
    $this->project->update(['device_id' => $computer]);
    $this->sandbox->update(['provider' => 'device', 'external_id' => ($computer + 1).':onedrop-project-1-abc']);

    expect($this->sandbox->fresh()->isMisplaced())->toBeTrue();

    $this->sandbox->update(['external_id' => "{$computer}:onedrop-project-1-abc"]);

    expect($this->sandbox->fresh()->isMisplaced())->toBeFalse();
})->group('DESK-010');

test('a project\'s task copies move a few at a time, and one that failed waits to be tried again', function () {
    Queue::fake();
    $computer = withComputer();
    $this->project->update(['device_id' => $computer]);
    $this->sandbox->update(['provider' => 'device', 'external_id' => "{$computer}:onedrop-project-1-main"]);
    $copies = collect(range(1, 5))->map(fn (int $n) => Sandbox::factory()->for($this->project)->create([
        'task_id' => Task::factory()->for($this->project)->create()->id, 'provider' => 'runtime', 'external_id' => "rt-copy-{$n}",
    ]));

    expect(app(SandboxMover::class)->moveMisplaced())->toBe(5)
        ->and(SandboxMove::query()->active()->count())->toBe(SandboxMover::TASK_COPIES_AT_ONCE);
    Queue::assertPushed(MoveProjectSandbox::class, SandboxMover::TASK_COPIES_AT_ONCE);

    [$done, $failed] = SandboxMove::query()->orderBy('id')->get()->all();
    $done->update(['phase' => SandboxMovePhase::Done]);
    $failed->update(['phase' => SandboxMovePhase::Failed]);

    expect(app(SandboxMover::class)->moveTaskCopies($this->project->fresh()))->toBe(2)
        ->and(SandboxMove::query()->where('sandbox_id', $failed->sandbox_id)->count())->toBe(1);

    // Saving the providers again tries it again.
    SandboxMove::query()->active()->update(['phase' => SandboxMovePhase::Done]);
    app(SandboxMover::class)->moveMisplaced();

    expect(SandboxMove::query()->where('sandbox_id', $failed->sandbox_id)->count())->toBe(2)
        ->and($copies)->toHaveCount(5);
})->group('DESK-010');
