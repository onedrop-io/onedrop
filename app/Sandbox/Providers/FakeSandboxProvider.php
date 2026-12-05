<?php

namespace App\Sandbox\Providers;

use App\Sandbox\ExecResult;
use App\Sandbox\ForksSandboxes;
use App\Sandbox\SandboxException;
use App\Sandbox\SandboxGone;
use App\Sandbox\SandboxProvider;
use App\Sandbox\SandboxSpec;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/**
 * In-memory provider for tests: every sandbox "runs" instantly.
 */
class FakeSandboxProvider implements ForksSandboxes, SandboxProvider
{
    /** @var array<string, SandboxSpec> */
    public array $created = [];

    /** @var list<array{id: string, command: list<string>, env: array<string, string>, detach: bool, root: bool}> */
    public array $executed = [];

    /**
     * Optional stub for exec results: fn (list<string> $command, array<string, string> $env): ExecResult.
     *
     * @var (callable(list<string>, array<string, string>): ExecResult)|null
     */
    public $execUsing = null;

    /** @var list<string> ids isOutdated() reports as outdated */
    public array $outdated = [];

    /** @var list<string> ids settingsChanged() reports (and isOutdated() with them) */
    public array $settingsChanged = [];

    /** @var list<array{string, string, string, string}> [direction, id, path, directory] */
    public array $copied = [];

    public function create(SandboxSpec $spec): string
    {
        $id = 'fake-'.Str::random(8);
        $this->created[$id] = $spec;

        return $id;
    }

    /** Whether canFork() says yes (TASK-008); off by default, so task copies are made as on providers that can't. */
    public bool $forks = false;

    /** @var array<string, string> each fork's id => the id it was forked from */
    public array $forked = [];

    /** What fork() fails with, when set: canFork() said yes but the provider couldn't. */
    public ?string $forkFails = null;

    public function canFork(string $id): bool
    {
        return $this->forks;
    }

    public function fork(string $id, SandboxSpec $spec): string
    {
        if (! $this->forks || $this->forkFails !== null) {
            throw new SandboxException($this->forkFails ?? "This sandbox can't be forked.");
        }

        $copy = $this->create($spec);
        $this->forked[$copy] = $id;

        return $copy;
    }

    /** @var list<string> ids paused, in order */
    public array $paused = [];

    /** @var list<string> ids started again, in order */
    public array $started = [];

    public function start(string $id): void
    {
        $this->started[] = $id;
    }

    public function pause(string $id): void
    {
        $this->paused[] = $id;
    }

    /** @var list<array{id: string, until: ?CarbonInterface}> each keepAwakeUntil(), in order */
    public array $deadlines = [];

    /** What keepAwakeUntil() answers when it keeps one awake: whether the sandbox had to be woken. */
    public bool $wakes = false;

    /** @var list<string> ids the provider no longer has (removed outside the app): keepAwakeUntil() says so */
    public array $gone = [];

    public function keepAwakeUntil(string $id, ?CarbonInterface $until): bool
    {
        if (in_array($id, $this->gone, true)) {
            throw new SandboxGone("The sandbox's container no longer exists in Docker.");
        }

        $this->deadlines[] = ['id' => $id, 'until' => $until];

        return $until !== null && $this->wakes;
    }

    /**
     * The deadline last set for a sandbox: a time, null for "sleep now", or false when none was ever set.
     */
    public function deadline(string $id): CarbonInterface|false|null
    {
        $last = collect($this->deadlines)->where('id', $id)->last();

        return $last === null ? false : $last['until'];
    }

    /**
     * The ids put to sleep, in order.
     *
     * @return list<string>
     */
    public function suspended(): array
    {
        return array_values(array_map(fn (array $set): string => $set['id'], array_filter($this->deadlines, fn (array $set): bool => $set['until'] === null)));
    }

    /**
     * The ids kept awake (woken if asleep), in order.
     *
     * @return list<string>
     */
    public function woken(): array
    {
        return array_values(array_map(fn (array $set): string => $set['id'], array_filter($this->deadlines, fn (array $set): bool => $set['until'] !== null)));
    }

    public function exec(string $id, array $command, array $env = [], bool $detach = false, bool $root = false): ExecResult
    {
        $this->executed[] = ['id' => $id, 'command' => $command, 'env' => $env, 'detach' => $detach, 'root' => $root];

        return $this->execUsing ? ($this->execUsing)($command, $env) : new ExecResult(0, '');
    }

    public function previewUrl(string $id, int $port): ?string
    {
        return null;
    }

    public function isOutdated(string $id): bool
    {
        return in_array($id, $this->outdated, true) || $this->settingsChanged($id);
    }

    public function settingsChanged(string $id): bool
    {
        return in_array($id, $this->settingsChanged, true);
    }

    public function copyOut(string $id, string $path, string $directory): void
    {
        $this->copied[] = ['out', $id, $path, $directory];
    }

    public function copyIn(string $id, string $directory, string $path): void
    {
        $this->copied[] = ['in', $id, $path, $directory];
    }

    /** What installFiles() answers: whether the provider can write the platform's tools. */
    public bool $installs = true;

    /** @var list<array{id: string, path: string, files: list<string>}> */
    public array $installed = [];

    public function installFiles(string $id, string $directory, string $path): bool
    {
        if (! $this->installs) {
            return false;
        }

        $files = array_values(collect(File::allFiles($directory))->map(fn ($file) => $file->getRelativePathname())->sort()->all());
        $this->installed[] = ['id' => $id, 'path' => $path, 'files' => $files];

        return true;
    }

    /** What checkImage() says is missing, if anything. */
    public ?string $missingImage = null;

    public function checkImage(): void
    {
        if ($this->missingImage !== null) {
            throw new SandboxException($this->missingImage);
        }
    }

    public function destroy(string $id): void
    {
        unset($this->created[$id]);
    }
}
