<?php

namespace App\Sandbox\Providers;

use App\Sandbox\ExecResult;
use App\Sandbox\SandboxException;
use App\Sandbox\SandboxGone;
use App\Sandbox\SandboxProvider;
use App\Sandbox\SandboxSpec;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/**
 * In-memory provider for tests: every sandbox "runs" instantly.
 */
class FakeSandboxProvider implements SandboxProvider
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

    /** @var list<string> ids suspended, in order */
    public array $suspended = [];

    public function suspend(string $id): void
    {
        $this->suspended[] = $id;
    }

    /** @var list<string> ids woken, in order */
    public array $woken = [];

    /** @var list<bool> for each wake(), in order: whether its pause was put off only briefly (a visit, SBX-014) */
    public array $wokenBriefly = [];

    /** What wake() answers: whether the sandbox had to be woken. */
    public bool $wakes = false;

    /** @var list<string> ids the provider no longer has (removed outside the app): wake() says so */
    public array $gone = [];

    public function wake(string $id, bool $briefly = false): bool
    {
        if (in_array($id, $this->gone, true)) {
            throw new SandboxGone("The sandbox's container no longer exists in Docker.");
        }

        $this->woken[] = $id;
        $this->wokenBriefly[] = $briefly;

        return $this->wakes;
    }

    /** @var list<string>|null the ids running() reports as running; null: it can't tell, like Docker */
    public ?array $running = null;

    public function running(array $ids): ?array
    {
        return $this->running === null ? null : array_values(array_intersect($ids, $this->running));
    }

    /** @var list<string> ids held awake for an agent run, in order */
    public array $held = [];

    public function holdAwake(string $id): void
    {
        $this->held[] = $id;
    }

    /** @var list<array{0: string, 1: bool}> [id, soon] for each releaseAwake(), in order */
    public array $released = [];

    public function releaseAwake(string $id, bool $soon): void
    {
        $this->released[] = [$id, $soon];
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
