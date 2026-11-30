<?php

namespace App\Models;

use App\Concerns\BroadcastsProjectChanges;
use App\Enums\SandboxStatus;
use App\Jobs\CreateSandbox;
use App\Jobs\SyncGitOrigin;
use App\Jobs\SyncOrganizationSecrets;
use App\Jobs\UpdateSandbox;
use App\Sandbox\Providers\DeviceSandboxProvider;
use App\Sandbox\SandboxException;
use App\Sandbox\SandboxGone;
use App\Sandbox\SandboxMover;
use App\Sandbox\SandboxProvider;
use Database\Factories\SandboxFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property int $project_id
 * @property int|null $task_id
 * @property string $provider
 * @property string|null $external_id
 * @property SandboxStatus $status
 * @property string|null $preview_url
 * @property string|null $shell_url
 * @property string|null $ssh_address
 * @property int $files_version
 * @property string|null $error
 * @property string|null $events_token_hash
 * @property Carbon|null $last_active_at
 * @property Carbon|null $suspended_at
 * @property Carbon|null $stopped_at
 * @property Carbon|null $catch_up_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['provider', 'external_id', 'status', 'preview_url', 'shell_url', 'ssh_address', 'error', 'events_token_hash'])]
#[Hidden(['events_token_hash'])]
class Sandbox extends Model
{
    use BroadcastsProjectChanges;

    /** @use HasFactory<SandboxFactory> */
    use HasFactory;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => SandboxStatus::class,
            'files_version' => 'integer',
            'last_active_at' => 'datetime',
            'suspended_at' => 'datetime',
            'stopped_at' => 'datetime',
            'catch_up_at' => 'datetime',
        ];
    }

    /**
     * A task's copy of the project's sandbox belongs to the project too.
     */
    protected static function booted(): void
    {
        static::creating(function (self $sandbox) {
            if ($sandbox->task_id !== null && $sandbox->getAttribute('project_id') === null) {
                $sandbox->project_id = Task::query()->whereKey($sandbox->task_id)->value('project_id');
            }
        });
    }

    /**
     * The task this sandbox is a copy for (TASK-003), or null for the project's main sandbox.
     *
     * @return BelongsTo<Task, $this>
     */
    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    /**
     * The project running in this sandbox.
     *
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /** How long a person's use counts as someone watching the sandbox (the open workspace pings every 20 seconds). */
    public const WATCHED_SECONDS = 60;

    /**
     * How often a person's use puts an E2B sandbox's pause off again (one E2B call): well inside the shortest pause
     * it's given (E2bSandboxProvider::SOON_SECONDS), so a sandbox in use never reaches it (SBX-014).
     */
    public const TOUCH_SECONDS = 20;

    /**
     * Note that someone or something used the sandbox just now, so it isn't suspended for sitting idle (SBX-007).
     * $byPlatform: the agent's own events or a command the platform runs, which put no E2B pause off: holdAwake()
     * keeps it awake while the agent works, and the platform's commands set their own (SBX-014).
     * $viaGateway: a request to its preview or shell. With the workspace open it's the person there; without it, a
     * visit (a pull request's preview link, a preview in its own tab) that can't say when it's over, so its pause is
     * put off only briefly. After the workspace was left it comes from that hidden page's own frames, so it doesn't
     * count at all until the workspace is back.
     */
    public function markActive(bool $byPlatform = false, bool $viaGateway = false): void
    {
        if (! $byPlatform && ! ($viaGateway && $this->wasLeft())) {
            $this->markWatched($viaGateway);
        }

        // The gateway asks on every request a page makes: every 15 seconds is plenty.
        if ($this->last_active_at?->gt(now()->subSeconds(15))) {
            return;
        }

        $this->forceFill(['last_active_at' => now()])->saveQuietly();
        $this->updateWhenIdle();
    }

    /**
     * Note that a person is using an E2B sandbox (see isWatched()), and put its pause off: E2B pauses a sandbox by
     * itself once its deadline passes. At most every TOUCH_SECONDS, and after the response, so a page never waits on
     * it (SBX-014).
     */
    protected function markWatched(bool $viaGateway): void
    {
        if ($this->provider !== 'e2b' || $this->external_id === null) {
            return;
        }

        $briefly = $viaGateway && ! $this->isWatched();

        if (! Cache::add("sandbox-touch:{$this->id}:".($briefly ? 'visit' : 'workspace'), true, self::TOUCH_SECONDS)) {
            return;
        }

        if (! $briefly) {
            Cache::put("sandbox-watched:{$this->id}", true, self::WATCHED_SECONDS);
        }

        $id = $this->external_id;
        defer(fn () => rescue(fn () => app(SandboxProvider::class)->wake($id, briefly: $briefly)));
    }

    /**
     * Whether a person used the sandbox from the app in the last minute: its open workspace (or its preview and Shell
     * while it's open). A visit through the gateway alone doesn't count, since nothing says when it's over.
     */
    public function isWatched(): bool
    {
        return Cache::has("sandbox-watched:{$this->id}");
    }

    /**
     * The next use puts the pause off at once, not up to TOUCH_SECONDS later.
     */
    protected function forgetTouches(): void
    {
        Cache::forget("sandbox-touch:{$this->id}:workspace");
        Cache::forget("sandbox-touch:{$this->id}:visit");
    }

    /**
     * An agent run started in it: keep it awake however quiet the run, until releaseAwake() (SBX-014).
     */
    public function holdAwake(): void
    {
        if ($this->external_id !== null) {
            rescue(fn () => app(SandboxProvider::class)->holdAwake($this->external_id));
        }
    }

    /**
     * The agent stopped, or the last person watching left: let it pause for sitting idle again, within a minute when
     * nobody's watching. Never while an agent still works in it (another task's, without task copies).
     */
    public function releaseAwake(): void
    {
        if ($this->external_id !== null && ! $this->project->busyIn($this)) {
            $this->forgetTouches();
            rescue(fn () => app(SandboxProvider::class)->releaseAwake($this->external_id, soon: ! $this->isWatched()));
        }
    }

    /**
     * The workspace showing it was hidden or closed: nobody's watching from there any more, so it may pause soon.
     */
    public function left(): void
    {
        Cache::forget("sandbox-watched:{$this->id}");
        Cache::put("sandbox-left:{$this->id}", true, now()->addDay());
        $this->forgetTouches();
        $this->releaseAwake();
    }

    /**
     * Whether its workspace said it was left and hasn't come back since (its ping, or a load of the page).
     */
    protected function wasLeft(): bool
    {
        return Cache::has("sandbox-left:{$this->id}");
    }

    /**
     * Whether it runs somewhere other than its project should: on another provider, or on another computer than the
     * one the project was moved to (DESK-010).
     */
    public function isMisplaced(): bool
    {
        $project = $this->project;

        if ($this->provider !== $project->sandboxProvider()) {
            return true;
        }

        if ($this->provider !== 'device' || $this->external_id === null) {
            return false;
        }

        try {
            return DeviceSandboxProvider::parse($this->external_id)['device'] !== $project->device_id;
        } catch (SandboxException) {
            return true;
        }
    }

    /**
     * Have the project's main sandbox brought up to date once nobody uses it (SBX-002). One job waits per project;
     * a sandbox nobody uses never gets one, so it's never woken for an update.
     */
    public function updateWhenIdle(): void
    {
        if ($this->task_id === null) {
            UpdateSandbox::dispatch($this->project)->delay(now()->addSeconds(UpdateSandbox::IDLE_SECONDS));
        }
    }

    /**
     * Wake the sandbox if it was suspended for sitting idle, and note that it's in use (SBX-007). A Docker container
     * can also be stopped outside the app (Docker Desktop, a restart), so it's checked too, at most every 30 seconds.
     * Returns whether it had been asleep, so a preview showing it can reload. $byPlatform: the platform is about to run
     * commands in it, which isn't anyone using it (SBX-014).
     */
    public function wake(SandboxProvider $provider, bool $viaGateway = false, bool $byPlatform = false): bool
    {
        // The workspace (or another page of it) is back.
        if (! $viaGateway && ! $byPlatform) {
            Cache::forget("sandbox-left:{$this->id}");
        }

        $check = $this->suspended_at !== null
            || ($this->provider === 'docker' && Cache::add("sandbox-awake-check:{$this->id}", true, 30));

        if (! $check || $this->external_id === null || $this->status !== SandboxStatus::Running) {
            if ($this->catch_up_at !== null && $this->external_id !== null && $this->status === SandboxStatus::Running) {
                $this->catchUp();
            }

            $this->markActive(byPlatform: $byPlatform, viaGateway: $viaGateway);

            return false;
        }

        $asleep = ['suspended_at' => $this->suspended_at, 'stopped_at' => $this->stopped_at];

        // Marked awake before it's woken: a request cut off while Docker starts it (PHP's time limit, on a busy host)
        // would otherwise leave it running but marked stopped, where the idle check never looks again.
        $this->forceFill(['suspended_at' => null, 'stopped_at' => null, 'last_active_at' => now()])->save();

        try {
            // A container that had to start again may be on other ports than the saved addresses.
            $started = $provider->wake($this->external_id);
            $addresses = $started ? CreateSandbox::addresses($provider, $this->external_id) : [];
        } catch (SandboxGone) {
            // Removed outside the app: it can never wake, so it's replaced (SBX-016).
            app(SandboxMover::class)->replaceLost($this);

            return false;
        } catch (SandboxException) {
            // The workspace shows the sandbox as it is; the next visit tries again.
            $this->forceFill($asleep)->save();

            return false;
        }

        // Something else (a command the platform ran in it) may have woken a suspended one first.
        $wasAsleep = $started || $asleep['suspended_at'] !== null;
        $this->forceFill($addresses)->save();
        $this->updateWhenIdle();

        if (! $byPlatform && ! ($viaGateway && $this->wasLeft())) {
            $this->markWatched($viaGateway);
        }

        if ($wasAsleep || $this->catch_up_at !== null) {
            $this->catchUp();
        }

        return $wasAsleep;
    }

    /**
     * Bring it up to date with what may have changed while it slept: the organization's secrets (SECRET-003) and the
     * project's remote (GIT-021). A sandbox its provider paused by itself was passed by and marked (AwakeSandboxes).
     */
    protected function catchUp(): void
    {
        $this->forceFill(['catch_up_at' => null])->saveQuietly();
        SyncOrganizationSecrets::dispatch($this->project->organization, $this);
        SyncGitOrigin::dispatch($this);
    }

    /**
     * Issue a fresh secret for the agent's event forwarder, replacing any old one.
     */
    public function issueEventsToken(): string
    {
        $token = Str::random(48);
        $this->update(['events_token_hash' => hash('sha256', $token)]);

        return $token;
    }

    /**
     * Whether the given token is this sandbox's current events secret.
     */
    public function acceptsEventsToken(?string $token): bool
    {
        return $token !== null && $this->events_token_hash !== null
            && hash_equals($this->events_token_hash, hash('sha256', $token));
    }
}
