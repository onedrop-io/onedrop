<?php

namespace App\Models;

use App\Concerns\BroadcastsProjectChanges;
use App\Enums\PublishStatus;
use App\Enums\PublishTarget;
use App\Enums\SandboxStatus;
use App\Jobs\FlushMainCheckout;
use App\Jobs\ResumeTailscale;
use App\Jobs\SyncGitOrigin;
use App\Jobs\SyncOrganizationSecrets;
use App\Jobs\UpdateSandbox;
use App\Sandbox\AwakeReconciler;
use App\Sandbox\Providers\DeviceSandboxProvider;
use App\Sandbox\SandboxException;
use App\Sandbox\SandboxTime;
use Carbon\CarbonImmutable;
use Database\Factories\SandboxFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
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
 * @property Carbon|null $used_at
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
            'used_at' => 'datetime',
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
                $sandbox->project_id = Task::query()->withoutGlobalScope(Task::NOT_SPARE)->whereKey($sandbox->task_id)->value('project_id');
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
        // A spare copy's too (WT-011), so moving or updating it works as for any copy.
        return $this->belongsTo(Task::class)->withoutGlobalScope(Task::NOT_SPARE);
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

    /** How long a person's use (SBX-007) keeps the sandbox awake after it: input in its workspace, a visit through the gateway. */
    public const USE_SECONDS = 30;

    /** How long a computer keeps a sandbox published through Tailscale awake (DESK-012): past the hourly sweep. */
    public const PUBLISHED_ON_COMPUTER_SECONDS = 2 * 3600;

    /** How often a person's use is written down, and so how often it moves the sandbox's deadline (one provider call). */
    public const USE_EVERY_SECONDS = 10;

    /** Longest a platform job holds the sandbox awake if it never says it's done (a worker killed mid-job). */
    public const JOB_SECONDS = 900;

    /** How long an agent run holds it awake, renewed while the run goes on (WatchAgentRun): E2B's longest deadline. */
    public const RUN_SECONDS = 3600;

    /** The hold someone asked for to keep it awake with nobody touching it (SBX-018), and how long it lasts at most. */
    public const KEPT_AWAKE = 'kept-awake';

    public const KEEP_AWAKE_SECONDS = 3600;

    /**
     * The work keeping it awake: agent runs and platform jobs (SBX-014).
     *
     * @return HasMany<SandboxHold, $this>
     */
    public function holds(): HasMany
    {
        return $this->hasMany(SandboxHold::class);
    }

    /**
     * Until when the sandbox stays awake; null when it may sleep now (SBX-007, SBX-014). The whole rule: awake while
     * a person used it in the last USE_SECONDS (input in its workspace, a visit through the gateway), an agent run is
     * going in it, or a platform job is (a hold, until it ends or its cap passes). Nothing else, so reading from it
     * never keeps it up. AwakeReconciler hands this to the provider whenever one of them changes.
     */
    public function awakeUntil(): ?CarbonImmutable
    {
        // A computer its organization turned off sleeps until it's turned on again (CMP-003).
        if ($this->project?->isComputer() && ! $this->project->organization->computersEnabled()) {
            return null;
        }

        // An app published from it over Tailscale is served straight from it, past the gateway, so its visitors could
        // never wake it: it stays awake while that's live. Published through the gateway (a domain), a visit wakes it.
        // On a computer the desktop app keeps the time, and only hears it again when something changes or the hourly
        // sweep comes round (DESK-012), so it's told longer than that; Docker's sweep asks every few seconds anyway.
        if ($this->task_id === null && $this->project?->publish_status === PublishStatus::Live && $this->project->publish_target === PublishTarget::Tailscale) {
            return CarbonImmutable::now()->addSeconds($this->provider === 'device' ? self::PUBLISHED_ON_COMPUTER_SECONDS : self::USE_SECONDS);
        }

        $until = collect([
            $this->used_at?->toImmutable()->addSeconds(self::USE_SECONDS),
            $this->holds()->max('expires_at'),
        ])->filter()->map(fn ($time) => CarbonImmutable::parse($time))->max();

        return $until?->isFuture() ? $until : null;
    }

    /**
     * Whether it should be awake now. Reads (a status check, a listing, a change pushed into running sandboxes) run
     * only when it is, so they never wake one; asleep, they say they don't know, or catch up on its next wake.
     */
    public function isAwake(): bool
    {
        // Put to sleep and not woken since (a frozen Docker container): asleep, whatever the deadline says.
        return $this->external_id !== null && $this->status === SandboxStatus::Running && $this->suspended_at === null
            && $this->awakeUntil() !== null;
    }

    /**
     * Whether a person used it in the last USE_SECONDS: its workspace, or a visit through the gateway.
     */
    public function usedRecently(): bool
    {
        return $this->used_at?->gt(now()->subSeconds(self::USE_SECONDS)) ?? false;
    }

    /**
     * A person used it just now: input in its open workspace (its ping, a page load) or a visit through the gateway
     * (SBX-007). Keeps it awake USE_SECONDS from now, waking it if it slept, and says whether it had to, so a preview
     * showing it can reload. Written at most every USE_EVERY_SECONDS; asleep, it's woken before the request goes on.
     */
    public function used(): bool
    {
        // Used moments ago, so awake: the gateway asks on every request a page makes.
        if ($this->suspended_at === null && $this->catch_up_at === null && $this->used_at?->gt(now()->subSeconds(self::USE_EVERY_SECONDS))) {
            $this->markActive();

            return false;
        }

        $asleep = $this->suspended_at !== null || $this->awakeUntil() === null;

        $this->forceFill(['used_at' => now()])->saveQuietly();
        $this->markActive();

        // Docker's is checked on the spot too: a container stopped outside the app (Docker restarted) starts again,
        // on new ports, before the page shows it. One that missed a change catches up now.
        // Asleep by the app's own rule, the gateway turned the workspace's frames away whether or not the provider had
        // paused it yet (a computer's app freezes it on its next check): once it's awake, say it woke, so they load
        // again. Not when waking failed, or it's gone and being replaced.
        if ($asleep || $this->provider === 'docker' || $this->catch_up_at !== null) {
            $woke = app(AwakeReconciler::class)->apply($this);

            return $woke || ($asleep && $this->refresh()->status === SandboxStatus::Running && $this->isAwake());
        }

        // Awake already: the page doesn't wait on moving its deadline.
        $sandbox = $this;
        defer(fn () => app(AwakeReconciler::class)->apply($sandbox));

        return false;
    }

    /**
     * Hold it awake for work under way (an agent run, a platform job) until release($reason), or until $seconds from
     * now if that never comes. Wakes it if it slept. Holding it again under the same reason renews the hold.
     */
    public function hold(string $reason, int $seconds = self::JOB_SECONDS): void
    {
        // One that's no record of the project's (an old sandbox a move left, being recovered) has no deadline to set.
        if (! $this->exists) {
            return;
        }

        $this->holds()->updateOrCreate(['reason' => $reason], ['expires_at' => now()->addSeconds($seconds)]);
        app(AwakeReconciler::class)->apply($this);
    }

    /**
     * Until when someone asked to keep it awake with nobody touching it (SBX-018), or null.
     */
    public function keptAwakeUntil(): ?CarbonImmutable
    {
        $until = $this->holds()->where('reason', self::KEPT_AWAKE)->where('expires_at', '>', now())->value('expires_at');

        return $until ? CarbonImmutable::parse($until) : null;
    }

    /**
     * The work held under $reason is done: it sleeps now unless something else keeps it awake.
     */
    public function release(string $reason): void
    {
        if ($this->exists && $this->holds()->where('reason', $reason)->delete() > 0) {
            app(AwakeReconciler::class)->apply($this);
        }
    }

    /**
     * Do platform work in it, held awake from start to end, failure included.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    public function holding(string $reason, callable $work, int $seconds = self::JOB_SECONDS): mixed
    {
        $reason .= ':'.Str::random(8);
        $this->hold($reason, $seconds);

        try {
            return $work();
        } finally {
            rescue(fn () => $this->release($reason));
        }
    }

    /**
     * Note that someone or something did something in the sandbox (a person, the agent's events), for what goes by
     * how long it has gone unused: the idle update and snapshot (SBX-002, SBX-009). It doesn't keep it awake.
     */
    public function markActive(): void
    {
        // The gateway asks on every request a page makes: every 15 seconds is plenty.
        if ($this->last_active_at?->gt(now()->subSeconds(15))) {
            return;
        }

        $this->forceFill(['last_active_at' => now()])->saveQuietly();
        app(SandboxTime::class)->record($this);
        $this->updateWhenIdle();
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
     * Bring it up to date with what may have changed while it slept: the organization's secrets (SECRET-003) and the
     * project's remote (GIT-021). Changes sent while it slept passed it by and marked it (AwakeSandboxes).
     */
    public function catchUp(): void
    {
        $this->forceFill(['catch_up_at' => null])->saveQuietly();
        SyncOrganizationSecrets::dispatch($this->project->organization, $this);
        SyncGitOrigin::dispatch($this);

        if ($this->task_id === null && $this->project && ResumeTailscale::needed($this->project)) {
            ResumeTailscale::dispatch($this->project);
        }

        // Main follows the main checkout on a computer (WT-002): what changed there while it slept comes in now.
        if ($this->task_id === null && $this->project?->main_checkout && $this->project->linked_device_id !== null && DeviceSandboxProvider::available()) {
            FlushMainCheckout::dispatch($this->project);
        }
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
