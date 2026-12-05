<?php

namespace App\Sandbox;

use App\Enums\SandboxStatus;
use App\Jobs\CreateSandbox;
use App\Jobs\OpenTaskPullRequest;
use App\Models\Project;
use App\Models\Sandbox;
use App\Models\Task;
use Illuminate\Http\File as LocalFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use LogicException;
use Throwable;

/**
 * A task's own copy of the app (TASK-003), whatever the app is built with: Main's sandbox is copied at one
 * instant (files, dependencies and any databases kept in it; see docker/sandbox/fork), the task works on a
 * git branch in the copy, and its work goes back to Main (or Main's to it) as a git merge. Whatever the stack
 * needs after a merge (installing dependencies, migrating) is left to the agent.
 */
class TaskCopies
{
    /**
     * The files `fork merge` brought in: from where the branch was (the merge commit's first parent, or HEAD when the
     * merge left its files uncommitted or brought nothing) to what came in.
     */
    protected const MERGED_FILES = <<<'SH'
        cd /workspace || exit 1
        export GIT_CONFIG_COUNT=1 GIT_CONFIG_KEY_0=safe.directory GIT_CONFIG_VALUE_0="*"
        incoming=$(git rev-parse -q --verify refs/onedrop/incoming) || exit 1
        ours=HEAD
        [ "$(git rev-parse -q --verify HEAD^2)" = "$incoming" ] && ours=HEAD^1
        base=$(git merge-base "$ours" "$incoming") || exit 1
        git diff --name-only "$base" "$incoming"
        SH;

    /**
     * In a copy of Main about to take another branch: Main's own work goes (uncommitted changes and new files), and
     * what git ignores (dependencies, databases, settings) stays. Prints Main's commit, then the files that differed
     * from it, for STALE_DEPENDENCIES.
     */
    protected const DISCARD_MAIN_WORK = <<<'SH'
        cd "${ONEDROP_WORKSPACE:-/workspace}" || exit 1
        export GIT_CONFIG_COUNT=1 GIT_CONFIG_KEY_0=safe.directory GIT_CONFIG_VALUE_0="*"
        [ -d .git ] || exit 0
        rm -f .git/index.lock
        git rev-parse -q --verify HEAD || echo
        git rev-parse -q --verify HEAD >/dev/null || exit 0
        git diff --name-only HEAD
        git ls-files --others --exclude-standard
        git merge --abort >/dev/null 2>&1
        git reset -q --hard || exit 1
        git clean -fdq || true
        SH;

    /**
     * After the checkout: a dependency folder whose lockfile changed from Main's (in the new commit, or in Main's
     * discarded work) was installed for Main's code, so it goes and the app's start script installs it again, as for a
     * fresh clone. A manifest counts only where there's no lockfile beside it. $1 is Main's commit; the files Main had
     * changed come in ONEDROP_CHANGED. Prints each folder removed.
     */
    protected const STALE_DEPENDENCIES = <<<'SH'
        cd "${ONEDROP_WORKSPACE:-/workspace}" || exit 1
        export GIT_CONFIG_COUNT=1 GIT_CONFIG_KEY_0=safe.directory GIT_CONFIG_VALUE_0="*"
        has_lock() { for lock in "$@"; do [ -e "$dir/$lock" ] && return 0; done; return 1; }
        { printf '%s\n' "$ONEDROP_CHANGED"; [ -n "$1" ] && git diff --name-only "$1" HEAD; } | sort -u | while IFS= read -r file; do
            [ -n "$file" ] || continue
            dir=$(dirname "$file")
            stale=
            case "$(basename "$file")" in
                package-lock.json|npm-shrinkwrap.json|yarn.lock|pnpm-lock.yaml|bun.lock|bun.lockb) stale=node_modules ;;
                package.json) has_lock package-lock.json npm-shrinkwrap.json yarn.lock pnpm-lock.yaml bun.lock bun.lockb || stale=node_modules ;;
                composer.lock) stale=vendor ;;
                composer.json) has_lock composer.lock || stale=vendor ;;
                poetry.lock|uv.lock|Pipfile.lock) stale=.venv ;;
                pyproject.toml|requirements.txt) has_lock poetry.lock uv.lock Pipfile.lock || stale=.venv ;;
            esac
            [ -n "$stale" ] && [ -d "$dir" ] || continue
            # A workspace's packages each have their own node_modules, all installed from the one lockfile.
            if [ "$stale" = node_modules ]; then
                find "$dir" -path "$dir/.git" -prune -o -type d -name node_modules -prune -print
            else
                [ -d "$dir/$stale" ] && echo "$dir/$stale"
            fi
        done | sort -u | while IFS= read -r folder; do
            rm -rf "$folder" && echo "${folder#./}"
        done
        true
        SH;

    /** How long to wait for Main's sandbox to finish copying itself, in seconds. */
    public const SNAPSHOT_TIMEOUT = 600;

    /** How long Main may take to upload its files to storage, or the copy to download and unpack them, in seconds. */
    public const TRANSFER_TIMEOUT = 900;

    /**
     * The size of each part Main sends its files to storage in: the most of them on Main's disk at once. With
     * MAX_PARTS, a path can be up to 32 GB compressed.
     */
    public const PART_BYTES = 512 * 1024 * 1024;

    /** How many parts each path may take: each gets a signed link up front, since the size isn't known until it's packed. */
    public const MAX_PARTS = 64;

    /** How long to wait for one Docker image to be saved or loaded, in seconds. */
    public const IMAGE_TIMEOUT = 600;

    /** @var array<string, list<string>> the fork tool command to run in each sandbox, by its id */
    protected array $forkTools = [];

    /** @var array{reason: string, sandboxes: array<int, Sandbox>}|null the work under way and the sandboxes it holds awake (held()) */
    protected ?array $holding = null;

    public function __construct(
        protected SandboxProvider $provider,
        protected SandboxUpdater $updater,
        protected ProjectSnapshots $snapshots,
        protected SandboxTools $tools,
        protected GitRemote $remote,
        protected WorkspaceGit $git,
    ) {}

    /**
     * Make the task's copy of the app from Main's sandbox, or from $from's copy (TASK-005), on branch task-<id>. Returns
     * the data services the app's settings point at outside the sandbox, which the copy still shares with Main.
     *
     * @return list<string>
     *
     * @throws SandboxException
     */
    public function fork(Task $task, ?Task $from = null): array
    {
        return $this->held(function () use ($task, $from) {
            // Copied from the other task's copy, its files, uncommitted changes and data as they are now.
            $source = $from !== null ? $this->sourceCopy($from) : $this->mainSandbox($task->project);

            return $this->copyFrom($task, $source, function (Sandbox $copy) use ($task): array {
                $head = trim($this->run($copy, ['/opt/onedrop/fork', 'branch', self::branch($task)]));

                return ['base_commit' => $head ?: null, 'branch' => self::branch($task)];
            });
        });
    }

    /**
     * A copy of $main's sandbox (its files, dependencies, data and Docker images), forked where the provider can
     * (TASK-008), with $checkOut putting the task's code in place before its app starts; $checkOut returns what to
     * record on the task.
     *
     * @param  callable(Sandbox): array<string, mixed>  $checkOut
     * @return list<string> the data services the app's settings point at outside the sandbox
     *
     * @throws SandboxException
     */
    protected function copyFrom(Task $task, Sandbox $main, callable $checkOut): array
    {
        return $this->held(function () use ($task, $main, $checkOut) {
            $project = $task->project;

            $forked = $this->canFork($main, $project) ? $this->forkFrom($task, $main, $checkOut) : null;

            if ($forked !== null) {
                return $forked;
            }

            $local = storage_path('framework/task-copy-'.uniqid());
            $copy = null;
            // With signed links, the files go from Main to storage to the copy, never through the platform: a large app
            // (gigabytes) crashed Laravel Cloud's queue worker on its way through.
            // Between two sandboxes on one computer, the files go through that computer only (WT-006); a project kept on
            // its computer (WT-007) never has them anywhere else.
            $device = ComputerTransfers::sharedDevice($main, $project);
            $links = $device === null && $this->snapshots->transport($main->provider) === 'links' && $this->snapshots->transport($project->sandboxProvider()) === 'links';
            $stored = [];
            $transfer = null;

            if ($device === null && $project->local_only) {
                throw new SandboxException(__('This project is kept on its computer only, so its copies are only made there, and its Main isn\'t running on it.'));
            }

            try {
                CopySteps::record($task, CopySteps::FILES);

                if ($device !== null) {
                    [$transfer, $stored] = $this->sendOnComputer($device, $main);
                } elseif ($links) {
                    $stored = $this->uploadSnapshot($task, $main);
                } else {
                    $this->snapshot($main, $local);
                }

                CopySteps::record($task, CopySteps::SANDBOX);
                CreateSandbox::dispatchSync($project, $task);
                $copy = $task->sandbox()->firstOrFail();

                if ($copy->status !== SandboxStatus::Running) {
                    throw new SandboxException($copy->error ?: "The task's copy didn't start.");
                }

                $this->awake($copy);

                if ($transfer !== null) {
                    $this->downloadSnapshot($copy, $stored);
                } elseif ($links) {
                    $this->downloadSnapshot($copy, array_map(fn (array $parts) => array_map(fn (string $path) => $this->snapshots->disk()->temporaryUrl($path, now()->addSeconds(self::TRANSFER_TIMEOUT)), $parts), $stored));
                } else {
                    foreach (SandboxUpdater::KEPT_PATHS as $index => $path) {
                        $this->provider->copyIn($copy->external_id, "{$local}/{$index}", $path);
                    }
                }

                $this->provider->exec($copy->external_id, ['bash', '-c', SandboxUpdater::USE_IMAGE_SHELL_SETUP]);
                CopySteps::record($task, CopySteps::SERVICES);
                $this->carryImages($project, $main, $copy, $task);
                CopySteps::record($task, CopySteps::APP);
                $attributes = $checkOut($copy);
                // The app's dev server (.onedrop/dev) and its services came with the files; start them.
                $this->provider->exec($copy->external_id, ['/opt/onedrop/restart']);

                $task->update(['applied_at' => null, ...$attributes]);

                return $this->externalServices($copy);
            } catch (Throwable $e) {
                if ($copy?->external_id) {
                    $this->destroy($copy->external_id);
                }

                $copy?->update(['status' => SandboxStatus::Failed, 'error' => $e->getMessage(), 'external_id' => null]);

                throw $e instanceof SandboxException ? $e : new SandboxException($e->getMessage(), previous: $e);
            } finally {
                CopySteps::forget($task);
                File::deleteDirectory($local);

                if ($transfer !== null) {
                    $this->snapshots->transfers()->close($device, $transfer);
                } elseif ($stored !== []) {
                    $this->snapshots->disk()->delete(array_merge(...array_values($stored)));
                }
            }
        });
    }

    /**
     * Whether a copy of $main for a task of $project is made by forking it (TASK-008): its provider forks it, and the
     * copy would be made on that provider too, not on a computer (WT-006, WT-007), whose copies go through it.
     */
    public function canFork(Sandbox $main, Project $project): bool
    {
        try {
            return $main->external_id !== null
                && ! $project->local_only
                && ComputerTransfers::sharedDevice($main, $project) === null
                && $main->provider === $project->sandboxProvider()
                && $this->provider instanceof ForksSandboxes
                && $this->provider->canFork($main->external_id);
        } catch (SandboxException $e) {
            report($e);

            return false;
        }
    }

    /**
     * The task's copy as a fork of $main's sandbox (TASK-008): the provider copies the whole sandbox in one step, its
     * Docker images, containers and data included, and the copy gets its own settings; then $checkOut puts the task's
     * code in place and the app restarts on it. Null when the provider couldn't fork it, so it's copied the long way
     * instead, slower but not depending on the provider's fork; whatever fails after that fails the copy.
     *
     * @param  callable(Sandbox): array<string, mixed>  $checkOut
     * @return list<string>|null the data services the app's settings point at outside the sandbox
     *
     * @throws SandboxException
     */
    protected function forkFrom(Task $task, Sandbox $main, callable $checkOut): ?array
    {
        CopySteps::record($task, CopySteps::FORK);
        CreateSandbox::dispatchSync($task->project, $task, $main->external_id);
        $copy = $task->sandbox()->firstOrFail();

        if ($copy->status !== SandboxStatus::Running || $copy->external_id === null) {
            report(new SandboxException("Couldn't fork sandbox {$main->external_id} for task {$task->id}: ".($copy->error ?: 'it didn\'t start.')));
            // Still being made, the long way, not failed.
            $copy->update(['status' => SandboxStatus::Creating, 'error' => null]);

            return null;
        }

        try {
            $this->awake($copy);
            CopySteps::record($task, CopySteps::APP);
            $attributes = $checkOut($copy);
            $this->provider->exec($copy->external_id, ['/opt/onedrop/restart']);

            $task->update(['applied_at' => null, ...$attributes]);

            return $this->externalServices($copy);
        } catch (Throwable $e) {
            $this->destroy($copy->external_id);
            $copy->update(['status' => SandboxStatus::Failed, 'error' => $e->getMessage(), 'external_id' => null]);

            throw $e instanceof SandboxException ? $e : new SandboxException($e->getMessage(), previous: $e);
        } finally {
            CopySteps::forget($task);
        }
    }

    /**
     * A pull request's task's own sandbox (GIT-014): a copy of Main, so the app's dependencies, data and images are
     * already there, with the pull request's branch checked out at its newest commit in place of Main's code
     * (checkOutOverMain). Without a running Main, a fresh sandbox instead (checkOutFresh). Returns the data services the
     * app's settings point at outside the sandbox.
     *
     * @return list<string>
     *
     * @throws SandboxException
     */
    public function checkOutPullRequest(Task $task): array
    {
        return $this->held(function () use ($task) {
            $main = $this->runningMain($task->project);

            if ($main === null) {
                return $this->checkOutFresh($task);
            }

            return $this->copyFrom($task, $main, fn (Sandbox $copy) => $this->checkOutOverMain($copy, function () use ($task, $copy): string {
                $project = $task->project;

                // The copy fetches it itself from a GitHub App repository, only what Main's history lacks; otherwise the
                // platform fetches the pull request and hands it over.
                return $this->remote->fetchesInSandbox($project)
                    ? $this->remote->checkOutPullRequestInSandbox($project, $copy, (int) $task->pull_request_number, (string) $task->pull_request_branch, (string) $task->pull_request_base)
                    : trim($this->checkOut($task, $copy));
            }, fn (string $sha) => ['base_commit' => $sha ?: null, 'branch' => $task->pull_request_branch, 'pull_request_head_sha' => $sha ?: null]));
        });
    }

    /**
     * A pull request's task's own sandbox, fresh: the pull request's branch checked out into a new, empty sandbox, then
     * its app started (.onedrop/dev sets it up, as after an import), for when Main isn't running to copy (GIT-014).
     *
     * @return list<string>
     *
     * @throws SandboxException
     */
    protected function checkOutFresh(Task $task): array
    {
        return $this->held(function () use ($task) {
            $project = $task->project;
            $copy = null;

            try {
                CreateSandbox::dispatchSync($project, $task);
                $copy = $task->sandbox()->firstOrFail();

                if ($copy->status !== SandboxStatus::Running) {
                    throw new SandboxException($copy->error ?: "The task's copy didn't start.");
                }

                $this->awake($copy);

                // The sandbox fetches it itself from a GitHub App repository; otherwise the platform fetches just the pull
                // request's commits and hands them over.
                $sha = $this->remote->fetchesInSandbox($project)
                    ? $this->remote->checkOutPullRequestInSandbox($project, $copy, (int) $task->pull_request_number, (string) $task->pull_request_branch, (string) $task->pull_request_base)
                    : trim($this->checkOut($task, $copy));

                // The remote as `origin`, now that there's a repository (GIT-021).
                app(GitOrigin::class)->syncQuietly($copy);
                // The app's dev server (.onedrop/dev) sets it up and starts it, in the background.
                $this->provider->exec($copy->external_id, ['/opt/onedrop/restart']);

                $task->update(['base_commit' => $sha ?: null, 'applied_at' => null, 'pull_request_head_sha' => $sha ?: null]);

                return $this->externalServices($copy);
            } catch (Throwable $e) {
                if ($copy?->external_id) {
                    $this->destroy($copy->external_id);
                }

                $copy?->update(['status' => SandboxStatus::Failed, 'error' => $e->getMessage(), 'external_id' => null]);

                throw $e instanceof SandboxException ? $e : new SandboxException($e->getMessage(), previous: $e);
            }
        });
    }

    /**
     * A task's own sandbox on a branch of the project's remote (TASK-005): a copy of Main, so the app's dependencies,
     * data and images are already there, with the task's chosen branch (or the remote's default one) checked out at its
     * newest commit in place of Main's code (checkOutOverMain). Without a running Main, a fresh sandbox instead. The
     * copy works on that branch, or on a branch of its own off it (workBranch). Returns the data services the app's
     * settings point at outside the sandbox.
     *
     * @return list<string>
     *
     * @throws SandboxException
     */
    public function checkOutBranch(Task $task): array
    {
        return $this->held(function () use ($task) {
            $project = $task->project;

            try {
                $heads = $this->remote->heads($project);
                $from = $task->start_branch ?? $heads['default'] ?? throw new GitException(__('The repository has no branches yet. Start the task from Main instead.'));

                if (! in_array($from, $heads['branches'], true)) {
                    throw new GitException(__('The repository has no branch called :branch any more.', ['branch' => $from]));
                }
            } catch (GitException $e) {
                throw new SandboxException($e->getMessage(), previous: $e);
            }

            $branch = self::workBranch($task, $from, $heads['default']);
            $main = $this->runningMain($project);

            if ($main === null) {
                return $this->checkOutBranchFresh($task, $from, $branch);
            }

            return $this->copyFrom($task, $main, fn (Sandbox $copy) => $this->checkOutOverMain($copy, function () use ($project, $copy, $from, $branch): string {
                if ($this->remote->fetchesInSandbox($project)) {
                    return $this->remote->checkOutBranchInSandbox($project, $copy, $from, $branch);
                }

                // A token remote's branch is fetched on the platform and handed over.
                $local = storage_path('framework/task-bundle-'.uniqid());
                $dir = '/tmp/onedrop-bundle-'.Str::lower(Str::random(8));

                try {
                    $this->remote->fetchBranch($project, $from, $local);
                    $this->provider->copyIn($copy->external_id, $local, $dir);

                    return trim($this->run($copy, ['/opt/onedrop/fork', 'checkout', "{$dir}/pull.bundle", $branch]));
                } finally {
                    File::deleteDirectory($local);
                    $this->clearUp($copy, $dir);
                }
            }, fn (string $sha) => ['base_commit' => $sha ?: null, 'start_branch' => $from, 'branch' => $branch]));
        });
    }

    /**
     * A task's own sandbox, fresh from a branch of the remote: $from checked out as $branch into a new, empty sandbox,
     * then its app started (.onedrop/dev sets it up, as after an import), for when Main isn't running to copy.
     *
     * @return list<string>
     *
     * @throws SandboxException
     */
    protected function checkOutBranchFresh(Task $task, string $from, string $branch): array
    {
        return $this->held(function () use ($task, $from, $branch) {
            $project = $task->project;
            $copy = null;

            try {
                CreateSandbox::dispatchSync($project, $task);
                $copy = $task->sandbox()->firstOrFail();

                if ($copy->status !== SandboxStatus::Running) {
                    throw new SandboxException($copy->error ?: "The task's copy didn't start.");
                }

                $this->awake($copy);

                // The sandbox fetches it itself from a GitHub App repository; otherwise the platform fetches it and hands it
                // over, as an import (the branch under its own name), then the copy's branch takes the task's name.
                if ($this->remote->fetchesInSandbox($project)) {
                    $sha = $this->remote->checkOutBranchInSandbox($project, $copy, $from, $branch);
                } else {
                    $this->remote->pull($project, $from, $copy);
                    $sha = ($branch === $from ? $this->git->status($copy) : $this->git->renameBranch($copy, $branch))['head'];
                }

                // The remote as `origin`, now that there's a repository (GIT-021).
                app(GitOrigin::class)->syncQuietly($copy);
                // The app's dev server (.onedrop/dev) sets it up and starts it, in the background.
                $this->provider->exec($copy->external_id, ['/opt/onedrop/restart']);

                $task->update(['base_commit' => $sha ?: null, 'applied_at' => null, 'start_branch' => $from, 'branch' => $branch]);

                return $this->externalServices($copy);
            } catch (Throwable $e) {
                if ($copy?->external_id) {
                    $this->destroy($copy->external_id);
                }

                $copy?->update(['status' => SandboxStatus::Failed, 'error' => $e->getMessage(), 'external_id' => null]);

                throw $e instanceof SandboxException ? $e : new SandboxException($e->getMessage(), previous: $e);
            }
        });
    }

    /**
     * The branch a task started from $from works on: $from itself, unless it's the repository's default branch (a
     * task never pushes there) or another open task already works on it (two copies pushing to one branch race), in
     * which case a branch of its own off it, named as Open pull request names it (GIT-024).
     */
    public static function workBranch(Task $task, string $from, ?string $default): string
    {
        $ownBranch = in_array($from, ['main', 'master'], true) || $from === $default || Task::usingBranch($task->project, $from, $task->id) !== null;

        return $ownBranch ? OpenTaskPullRequest::branch($task) : $from;
    }

    /**
     * The running copy of the task another task starts from (TASK-005).
     *
     * @throws SandboxException
     */
    protected function sourceCopy(Task $from): Sandbox
    {
        $copy = $from->sandbox()->first();

        if ($copy?->status !== SandboxStatus::Running || $copy->external_id === null) {
            throw new SandboxException(__('":title" doesn\'t have a running copy of the app to start from.', ['title' => $from->title]));
        }

        $this->awake($copy);

        return $copy;
    }

    /**
     * The parts of copies this task's earlier attempts sent up and never got to remove: an attempt cut off by a deploy
     * (ADMIN-010) leaves them behind. Only the copies' folders; the task's own saved layers stay.
     */
    public function removeLeftoverParts(Task $task): void
    {
        $disk = $this->snapshots->disk();

        foreach ($disk->directories($this->copiesFolder($task)) as $folder) {
            if (str_starts_with(basename($folder), 'copy-')) {
                $disk->deleteDirectory($folder);
            }
        }
    }

    /**
     * Where a task's copies are sent up to on their way from Main.
     */
    protected function copiesFolder(Task $task): string
    {
        return $this->snapshots->path($task->project_id).'/tasks/'.$task->id;
    }

    /**
     * Main's kept paths at one instant, sent by Main itself straight to the snapshot disk through signed links, in parts
     * (fork send, as root), with no copy of them on Main's own disk: an uncompressed copy there filled a 30 GB sandbox
     * holding a 9 GB app. Returns where each path's parts are, in order, by index.
     *
     * @return array<int, list<string>>
     *
     * @throws SandboxException
     */
    protected function uploadSnapshot(Task $task, Sandbox $main): array
    {
        $dir = '/tmp/onedrop-fork-'.Str::lower(Str::random(8));
        $folder = $this->copiesFolder($task).'/copy-'.Str::lower(Str::random(8));
        $signed = [];
        $env = ['ONEDROP_FORK_PART_BYTES' => (string) self::PART_BYTES];
        $expires = now()->addSeconds(self::SNAPSHOT_TIMEOUT + self::TRANSFER_TIMEOUT);

        foreach (array_keys(SandboxUpdater::KEPT_PATHS) as $index) {
            for ($part = 0; $part < self::MAX_PARTS; $part++) {
                $signed[$index][$part] = "{$folder}/{$index}.{$part}.tar.zst";
                ['url' => $url, 'headers' => $headers] = $this->snapshots->disk()->temporaryUploadUrl($signed[$index][$part], $expires);
                $env["ONEDROP_FORK_URL_{$index}_{$part}"] = $url;
                $env["ONEDROP_FORK_HEADERS_{$index}"] = $this->snapshots->headerLines($headers);
            }
        }

        $this->provider->exec($main->external_id, [...$this->forkTool($main), 'send', $dir, ...SandboxUpdater::KEPT_PATHS], $env, detach: true, root: true);

        try {
            $this->waitFor($main, $dir, self::SNAPSHOT_TIMEOUT + self::TRANSFER_TIMEOUT, "Couldn't copy the app", 'Copying the app took too long.');
        } catch (Throwable $e) {
            // The parts that went up before it failed carry nothing now.
            $this->snapshots->disk()->deleteDirectory($folder);

            throw $e;
        } finally {
            $this->provider->exec($main->external_id, ['rm', '-rf', $dir], root: true);
        }

        // The parts that went up: each path's run, in order, up to the first that didn't.
        return array_map(function (array $parts): array {
            $sent = [];

            foreach ($parts as $path) {
                if (! $this->snapshots->disk()->exists($path)) {
                    break;
                }

                $sent[] = $path;
            }

            return $sent;
        }, $signed);
    }

    /**
     * Main's kept paths at one instant, sent by Main to its own computer's runner (WT-006, WT-007), as uploadSnapshot()
     * sends them to the disk. Returns the transfer and each path's parts' download addresses, up to the first that
     * didn't arrive; the caller closes the transfer.
     *
     * @return array{0: string, 1: array<int, list<string>>}
     *
     * @throws SandboxException
     */
    protected function sendOnComputer(int $device, Sandbox $main): array
    {
        $dir = '/tmp/onedrop-fork-'.Str::lower(Str::random(8));
        $paths = array_keys(SandboxUpdater::KEPT_PATHS);
        $transfer = $this->snapshots->transfers()->open($device, count($paths) * self::MAX_PARTS, keep: false);
        $env = ['ONEDROP_FORK_PART_BYTES' => (string) self::PART_BYTES];

        foreach ($paths as $position => $index) {
            $env["ONEDROP_FORK_HEADERS_{$index}"] = '';

            for ($part = 0; $part < self::MAX_PARTS; $part++) {
                $env["ONEDROP_FORK_URL_{$index}_{$part}"] = $transfer['put'][$position * self::MAX_PARTS + $part];
            }
        }

        try {
            $this->provider->exec($main->external_id, [...$this->forkTool($main), 'send', $dir, ...SandboxUpdater::KEPT_PATHS], $env, detach: true, root: true);
            $this->waitFor($main, $dir, self::SNAPSHOT_TIMEOUT + self::TRANSFER_TIMEOUT, "Couldn't copy the app", 'Copying the app took too long.');
            $received = array_flip($this->snapshots->transfers()->received($device, $transfer['id']));
        } catch (Throwable $e) {
            $this->snapshots->transfers()->close($device, $transfer['id']);

            throw $e;
        } finally {
            $this->provider->exec($main->external_id, ['rm', '-rf', $dir], root: true);
        }

        $stored = [];

        foreach ($paths as $position => $index) {
            $stored[$index] = [];

            for ($part = 0; $part < self::MAX_PARTS && isset($received[$position * self::MAX_PARTS + $part]); $part++) {
                $stored[$index][] = $transfer['get'][$position * self::MAX_PARTS + $part];
            }
        }

        return [$transfer['id'], $stored];
    }

    /**
     * The copy downloads Main's paths itself, part by part, from the given addresses (the snapshot disk's signed links,
     * or its computer's), and unpacks them as root, keeping their owners.
     *
     * @param  array<int, list<string>>  $stored  each path's parts' download addresses, in order
     *
     * @throws SandboxException
     */
    protected function downloadSnapshot(Sandbox $copy, array $stored): void
    {
        $status = '/tmp/onedrop-fork-get-'.Str::lower(Str::random(8));
        $env = [];

        foreach ($stored as $index => $parts) {
            foreach ($parts as $part => $url) {
                $env["ONEDROP_FORK_URL_{$index}_{$part}"] = $url;
            }
        }

        $this->provider->exec($copy->external_id, [...$this->forkTool($copy), 'get', $status, ...SandboxUpdater::KEPT_PATHS], $env, detach: true, root: true);

        try {
            $this->waitFor($copy, $status, self::TRANSFER_TIMEOUT, "Couldn't unpack the copy of the app", 'Unpacking the copy of the app took too long.');
        } finally {
            $this->provider->exec($copy->external_id, ['rm', '-rf', $status], root: true);
        }
    }

    /**
     * Merge the task's work into Main.
     *
     * @return list<string> files left with conflicts in Main (the merge waits there to be finished), or none
     *
     * @throws SandboxException
     */
    public function apply(Task $task): array
    {
        return $this->held(function () use ($task) {
            return $this->merge($this->copySandbox($task), $this->mainSandbox($task->project), "Task: {$task->title}", "Apply task: {$task->title}");
        });
    }

    /**
     * Merge Main's newer work into the task's copy.
     *
     * @return list<string> files left with conflicts in the copy, or none
     *
     * @throws SandboxException
     */
    public function updateFromMain(Task $task): array
    {
        return $this->held(function () use ($task) {
            $copy = $this->copySandbox($task);
            $conflicts = $this->merge($this->mainSandbox($task->project), $copy, 'Checkpoint', 'Update from Main');

            // The task's changes are now shown against Main as it brought it in, not Main's work as the task's (GIT-030).
            $incoming = $this->provider->exec($copy->external_id, ['/opt/onedrop/fork', 'incoming']);

            if ($incoming->successful() && preg_match('/^[0-9a-f]{40}$/', trim($incoming->output))) {
                $task->update(['base_commit' => trim($incoming->output)]);
            }

            return $conflicts;
        });
    }

    /**
     * Commit what's changed in a pull request's task copy and push its branch to the pull request (GIT-014).
     * Returns the pushed commit.
     *
     * @throws SandboxException|GitException
     */
    public function pushPullRequest(Task $task): string
    {
        return $this->held(function () use ($task) {
            if ($task->pull_request_fork) {
                throw new GitException(__('This pull request comes from a fork, so OneDrop can\'t push to it.'));
            }

            return $this->pushBranch($task, (string) $task->pull_request_branch, 'Checkpoint');
        });
    }

    /**
     * Commit what's changed in the task's copy (as $message) and push its branch to $branch on the project's remote,
     * never forcing. Returns the pushed commit. Opening a pull request from a task pushes this way too (GIT-024).
     *
     * @throws SandboxException|GitException
     */
    public function pushBranch(Task $task, string $branch, string $message): string
    {
        return $this->held(function () use ($task, $branch, $message) {
            $copy = $this->copySandbox($task);
            $dir = '/tmp/onedrop-bundle-'.Str::lower(Str::random(8));
            $local = storage_path('framework/task-bundle-'.uniqid());

            try {
                $this->run($copy, ['bash', '-c', 'mkdir -p "$1" && /opt/onedrop/fork bundle "$1/branch.bundle" "$2"', 'bundle', $dir, $message]);
                File::ensureDirectoryExists($local);
                $this->provider->copyOut($copy->external_id, $dir, $local);

                return $this->remote->pushBundle($task->project, "{$local}/branch.bundle", $branch);
            } finally {
                File::deleteDirectory($local);
                $this->clearUp($copy, $dir);
            }
        });
    }

    /**
     * The branch on the remote a task's copy pushes to and pulls from without a pull request (TASK-003): its pull
     * request's branch once it has one, the copy's own branch when the user picked one, or, for the branch every copy
     * starts on (`task-<id>`), the readable name Open pull request uses (GIT-024).
     *
     * @throws SandboxException|GitException
     */
    public function remoteBranch(Task $task): string
    {
        return $this->held(function () use ($task) {
            if ($task->pull_request_branch !== null) {
                return $task->pull_request_branch;
            }

            $current = $this->git->status($this->copySandbox($task))['branch'];

            return match ($current) {
                null => throw new GitException(__('Switch the task\'s copy to a branch first.')),
                self::branch($task) => OpenTaskPullRequest::branch($task),
                default => $current,
            };
        });
    }

    /**
     * Push the commits on a task's copy's branch to its branch on the remote (remoteBranch), never forcing and never to
     * the repository's default branch. Uncommitted changes stay behind, as with Main's Push. The copy's own `task-<id>`
     * branch takes the remote branch's name first, so the copy tracks it. Returns the branch and the pushed commit.
     *
     * @return array{branch: string, sha: string}
     *
     * @throws SandboxException|GitException
     */
    public function pushTaskBranch(Task $task): array
    {
        return $this->held(function () use ($task) {
            $copy = $this->copySandbox($task);
            $status = $this->git->status($copy);

            if ($status['head'] === null) {
                throw new GitException(__('Commit something first.'));
            }

            $branch = $this->remoteBranch($task);

            if (in_array($branch, ['main', 'master'], true) || $branch === $this->remote->remoteDefaultBranch($task->project)) {
                throw new GitException(__('A task doesn\'t push to :branch, the repository\'s default branch. Switch its copy to another branch, or open a pull request.', ['branch' => $branch]));
            }

            if ($status['branch'] !== $branch) {
                $this->git->renameBranch($copy, $branch);
                $task->update(['branch' => $branch]);
            }

            $dir = '/tmp/onedrop-bundle-'.Str::lower(Str::random(8));
            $local = storage_path('framework/task-bundle-'.uniqid());

            try {
                $this->run($copy, ['bash', '-c', 'mkdir -p "$1" && cd "${ONEDROP_WORKSPACE:-/workspace}" && git -c safe.directory="*" bundle create -q "$1/branch.bundle" HEAD', 'bundle', $dir]);
                File::ensureDirectoryExists($local);
                $this->provider->copyOut($copy->external_id, $dir, $local);
                $sha = $this->remote->pushBundle($task->project, "{$local}/branch.bundle", $branch);
            } finally {
                File::deleteDirectory($local);
                $this->clearUp($copy, $dir);
            }

            $this->git->pushed($copy, $branch, $sha);

            return ['branch' => $branch, 'sha' => $sha];
        });
    }

    /**
     * Fast-forward a task's copy to its branch on the remote (remoteBranch), like Main's Pull. Returns the branch.
     *
     * @throws SandboxException|GitException
     */
    public function pullTaskBranch(Task $task): string
    {
        return $this->held(function () use ($task) {
            $branch = $this->remoteBranch($task);
            $this->remote->pull($task->project, $branch, $this->copySandbox($task));

            return $branch;
        });
    }

    /**
     * Merge commits pushed to a pull request since into its task's copy (GIT-014). Nothing is merged when the
     * pull request's newest commit is still the one the task last had. A GitHub App repository's copy fetches them
     * itself, only what's new; otherwise the platform fetches the pull request and hands it over.
     *
     * @return array{sha: string, merged: bool, conflicts: list<string>, files: list<string>|null} the pull request's newest commit, files left with conflicts in the copy, and the files the merge changed (null when they couldn't be told)
     *
     * @throws SandboxException|GitException
     */
    public function pullPullRequest(Task $task): array
    {
        return $this->held(function () use ($task) {
            $copy = $this->copySandbox($task);
            $message = "Merge #{$task->pull_request_number} from GitHub";

            if ($this->remote->fetchesInSandbox($task->project)) {
                return $this->remote->fetchPullRequestInSandbox($task->project, $copy, (int) $task->pull_request_number, function (string $bundle, string $sha) use ($task, $copy, $message): array {
                    if ($sha === $task->pull_request_head_sha) {
                        return ['sha' => $sha, 'merged' => false, 'conflicts' => [], 'files' => []];
                    }

                    $conflicts = $this->mergeIn($copy, $bundle, $message);

                    return ['sha' => $sha, 'merged' => true, 'conflicts' => $conflicts, 'files' => $this->mergedFiles($copy)];
                });
            }

            $local = storage_path('framework/task-bundle-'.uniqid());
            $dir = '/tmp/onedrop-bundle-'.Str::lower(Str::random(8));

            try {
                $sha = $this->remote->fetchPullRequest($task->project, (int) $task->pull_request_number, $local);

                if ($sha === $task->pull_request_head_sha) {
                    return ['sha' => $sha, 'merged' => false, 'conflicts' => [], 'files' => []];
                }

                $this->provider->copyIn($copy->external_id, $local, $dir);
                $conflicts = $this->mergeIn($copy, "{$dir}/pull.bundle", $message);

                return ['sha' => $sha, 'merged' => true, 'conflicts' => $conflicts, 'files' => $this->mergedFiles($copy)];
            } finally {
                File::deleteDirectory($local);
                $this->clearUp($copy, $dir);
            }
        });
    }

    /**
     * Data services (databases, caches, queues) the app's settings point at outside the sandbox.
     *
     * @return list<string>
     */
    public function externalServices(Sandbox $sandbox): array
    {
        try {
            $result = $this->provider->exec($sandbox->external_id, ['/opt/onedrop/fork', 'services']);
        } catch (SandboxException) {
            return [];
        }

        return array_values(array_filter(array_map('trim', explode("\n", $result->output))));
    }

    public static function branch(Task $task): string
    {
        return "task-{$task->id}";
    }

    /**
     * Copy Main's kept paths, as they were at one instant, into a local directory (one numbered folder per path).
     *
     * @throws SandboxException
     */
    protected function snapshot(Sandbox $main, string $local): void
    {
        $dir = '/tmp/onedrop-fork-'.Str::lower(Str::random(8));

        // As root, like an update's copy: a database in one of the app's containers keeps its files as its own user.
        $this->provider->exec($main->external_id, ['/opt/onedrop/fork', 'snapshot', $dir, ...SandboxUpdater::KEPT_PATHS], detach: true, root: true);

        try {
            $this->waitForSnapshot($main, $dir);

            foreach (SandboxUpdater::KEPT_PATHS as $index => $path) {
                File::ensureDirectoryExists("{$local}/{$index}");
                $this->provider->copyOut($main->external_id, "{$dir}/{$index}", "{$local}/{$index}");
            }
        } finally {
            $this->provider->exec($main->external_id, ['rm', '-rf', $dir], root: true);
        }
    }

    /**
     * The command for a fork tool that knows the current subcommands (send, get, save-image, load-image), which a sandbox
     * made from an older image lacks: run there, an unknown one exits at once without marking its status, and the wait
     * for it runs out ("Storing the copy of the app took too long"). The sandbox's own is brought up to date when the
     * provider can write there; otherwise the current script goes to /tmp and runs from there.
     *
     * @return list<string>
     *
     * @throws SandboxException
     */
    protected function forkTool(Sandbox $sandbox): array
    {
        $id = (string) $sandbox->external_id;

        if (isset($this->forkTools[$id])) {
            return $this->forkTools[$id];
        }

        if (! $this->tools->available() || $this->tools->ensure($this->provider, $id, ['fork'])) {
            return $this->forkTools[$id] = ['/opt/onedrop/fork'];
        }

        $local = storage_path('framework/fork-tool-'.uniqid());
        $dir = '/tmp/onedrop-tools-'.Str::lower(Str::random(8));

        try {
            File::ensureDirectoryExists($local);
            File::copy($this->tools->files()['fork'], "{$local}/fork");
            $this->provider->copyIn($id, $local, $dir);
        } finally {
            File::deleteDirectory($local);
        }

        return $this->forkTools[$id] = ['bash', "{$dir}/fork"];
    }

    /**
     * @throws SandboxException
     */
    protected function waitForSnapshot(Sandbox $main, string $dir): void
    {
        $this->waitFor($main, $dir, self::SNAPSHOT_TIMEOUT, "Couldn't copy the app", 'Copying the app took too long.');
    }

    /**
     * Wait for a detached fork command to mark $dir done (or failed, with what it said).
     *
     * @throws SandboxException
     */
    protected function waitFor(Sandbox $sandbox, string $dir, int $seconds, string $failure, string $tooLong): void
    {
        $deadline = now()->addSeconds($seconds);
        // However long it may take, its sandbox stays awake for it.
        $this->awake($sandbox, $seconds + 60);

        do {
            $check = $this->provider->exec($sandbox->external_id, ['bash', '-c', 'if [ -f "$1/.done" ]; then echo done; elif [ -f "$1/.failed" ]; then cat "$1/.failed"; exit 3; fi', 'check', $dir]);

            if ($check->exitCode === 3) {
                if (str_contains($check->output, 'No space left on device')) {
                    throw new SandboxException(__(':failure: its sandbox is out of disk space. Free some in its Shell (`du -sh * | sort -h` shows what takes it), then try again.', ['failure' => $failure]));
                }

                // One line: a copy that fails on every file says so for each of them.
                throw new SandboxException("{$failure}: ".(strtok(trim($check->output), "\n") ?: 'unknown error'));
            }

            if (trim($check->output) === 'done') {
                return;
            }

            sleep(1);
        } while (now()->lessThan($deadline));

        throw new SandboxException($tooLong);
    }

    /**
     * Give the copy the Docker images Main built itself, which no registry has: without them, its compose stack builds
     * them all again (minutes), or can't. Each is kept once on the snapshot disk by image id, so later tasks only load
     * it; the sandboxes upload and download it themselves through signed links when the disk is S3-compatible. Best
     * effort: a copy without them builds them, as before.
     */
    protected function carryImages(Project $project, Sandbox $main, Sandbox $copy, ?Task $task = null): void
    {
        // On one computer, each image goes through that computer only (WT-006, WT-007).
        if (($device = ComputerTransfers::sharedDevice($main, $project)) !== null) {
            $this->carryImagesOnComputer($device, $main, $copy, $task);

            return;
        }

        if ($project->local_only) {
            return;
        }

        $transport = $this->snapshots->transport($main->provider);

        if ($transport === null || $transport !== $this->snapshots->transport($copy->provider)) {
            return;
        }

        try {
            $images = $this->builtImages($main);

            if ($images === []) {
                return;
            }

            $disk = $this->snapshots->disk();
            $folder = $this->snapshots->path($project->id).'/images';
            $paths = [];

            foreach ($images as $id => $tags) {
                // Its address says how many of the app's services are in (WT-011).
                if ($task !== null) {
                    CopySteps::record($task, CopySteps::SERVICES, count($paths), count($images));
                }

                $path = $paths[] = "{$folder}/".Str::after($id, 'sha256:').'.tar.zst';

                if (! $disk->exists($path)) {
                    $this->saveImage($main, $transport, $tags, $path);
                }

                $this->loadImage($copy, $transport, $path);
            }

            // Ones Main no longer has (it built them again since) aren't needed.
            $disk->delete(array_values(array_diff($disk->files($folder), $paths)));
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Each image Main built, saved to its computer's runner and loaded into the copy from there; nothing is kept.
     */
    protected function carryImagesOnComputer(int $device, Sandbox $main, Sandbox $copy, ?Task $task = null): void
    {
        try {
            $images = $this->builtImages($main);
            $loaded = 0;

            foreach ($images as $tags) {
                if ($task !== null) {
                    CopySteps::record($task, CopySteps::SERVICES, $loaded++, count($images));
                }

                $transfer = $this->snapshots->transfers()->open($device, 1, keep: false);

                try {
                    $this->saveImage($main, 'links', $tags, '', $transfer['put'][0]);
                    $this->loadImage($copy, 'links', '', $transfer['get'][0]);
                } finally {
                    $this->snapshots->transfers()->close($device, $transfer['id']);
                }
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * The images Main's Docker built itself: id => tags.
     *
     * @return array<string, list<string>>
     */
    protected function builtImages(Sandbox $main): array
    {
        $images = [];

        foreach (preg_split('/\R/', trim($this->run($main, ['/opt/onedrop/fork', 'images']))) ?: [] as $line) {
            $words = preg_split('/\s+/', trim($line)) ?: [];

            if (count($words) > 1 && str_starts_with($words[0], 'sha256:')) {
                $images[$words[0]] = array_slice($words, 1);
            }
        }

        return $images;
    }

    /**
     * @param  list<string>  $tags
     *
     * @throws SandboxException
     */
    protected function saveImage(Sandbox $main, string $transport, array $tags, string $path, ?string $uploadUrl = null): void
    {
        $dir = '/tmp/onedrop-image-'.Str::lower(Str::random(8));
        $env = [];

        if ($uploadUrl !== null) {
            $env = ['ONEDROP_IMAGE_URL' => $uploadUrl, 'ONEDROP_IMAGE_HEADERS' => ''];
        } elseif ($transport === 'links') {
            ['url' => $url, 'headers' => $headers] = $this->snapshots->disk()->temporaryUploadUrl($path, now()->addMinutes(30));
            $env = [
                'ONEDROP_IMAGE_URL' => $url,
                'ONEDROP_IMAGE_HEADERS' => $this->snapshots->headerLines($headers),
            ];
        }

        $local = storage_path('framework/task-image-'.uniqid());

        try {
            $this->provider->exec($main->external_id, [...$this->forkTool($main), 'save-image', $dir, "{$dir}/image.tar.zst", ...$tags], $env, detach: true);
            $this->waitFor($main, $dir, self::IMAGE_TIMEOUT, "Couldn't save the app's {$tags[0]} image", "Saving the app's {$tags[0]} image took too long.");

            if ($transport === 'copy') {
                File::ensureDirectoryExists($local);
                $this->provider->copyOut($main->external_id, $dir, $local);
                $this->snapshots->disk()->putFileAs(dirname($path), new LocalFile("{$local}/image.tar.zst"), basename($path));
            }
        } finally {
            File::deleteDirectory($local);
            $this->provider->exec($main->external_id, ['rm', '-rf', $dir], root: true);
        }
    }

    /**
     * @throws SandboxException
     */
    protected function loadImage(Sandbox $copy, string $transport, string $path, ?string $downloadUrl = null): void
    {
        $dir = '/tmp/onedrop-image-'.Str::lower(Str::random(8));
        $local = storage_path('framework/task-image-'.uniqid());

        try {
            if ($transport === 'links') {
                $this->provider->exec($copy->external_id, [...$this->forkTool($copy), 'load-image', $dir, 'url'], [
                    'ONEDROP_IMAGE_URL' => $downloadUrl ?? $this->snapshots->disk()->temporaryUrl($path, now()->addMinutes(30)),
                ], detach: true);
            } else {
                File::ensureDirectoryExists($local);
                $this->download($path, "{$local}/image.tar.zst");
                $this->provider->copyIn($copy->external_id, $local, $dir);
                $this->provider->exec($copy->external_id, [...$this->forkTool($copy), 'load-image', $dir, "{$dir}/image.tar.zst"], detach: true);
            }

            $this->waitFor($copy, $dir, self::IMAGE_TIMEOUT, "Couldn't load the app's image", "Loading the app's image took too long.");
        } finally {
            File::deleteDirectory($local);
            $this->provider->exec($copy->external_id, ['rm', '-rf', $dir], root: true);
        }
    }

    /**
     * Commit what's in $from, carry its branch to $to as a git bundle, and merge it there.
     *
     * @return list<string> conflicted files
     *
     * @throws SandboxException
     */
    protected function merge(Sandbox $from, Sandbox $to, string $commitMessage, string $mergeMessage): array
    {
        $dir = '/tmp/onedrop-bundle-'.Str::lower(Str::random(8));
        $local = storage_path('framework/task-bundle-'.uniqid());

        try {
            $this->run($from, ['bash', '-c', 'mkdir -p "$1" && /opt/onedrop/fork bundle "$1/branch.bundle" "$2"', 'bundle', $dir, $commitMessage], $this->forkEnv($from));

            File::ensureDirectoryExists($local);
            $this->provider->copyOut($from->external_id, $dir, $local);
            $this->provider->copyIn($to->external_id, $local, $dir);

            return $this->mergeIn($to, "{$dir}/branch.bundle", $mergeMessage);
        } finally {
            File::deleteDirectory($local);

            foreach ([$from, $to] as $sandbox) {
                $this->clearUp($sandbox, $dir);
            }
        }
    }

    /**
     * The files the last merge into $sandbox brought in (`refs/onedrop/incoming` against where the branch was), so the
     * platform can tell whether the app needs setting up after it; null when git can't say.
     *
     * @return list<string>|null
     */
    public function mergedFiles(Sandbox $sandbox): ?array
    {
        try {
            $result = $this->provider->exec($sandbox->external_id, ['bash', '-c', self::MERGED_FILES, 'merged-files']);
        } catch (SandboxException) {
            return null;
        }

        if (! $result->successful()) {
            return null;
        }

        return array_values(array_filter(array_map('trim', explode("\n", $result->output))));
    }

    /**
     * The files the last merge into Main ($inMain) or into the task's copy brought in; null when they can't be told.
     *
     * @return list<string>|null
     */
    public function mergedFilesFor(Task $task, bool $inMain): ?array
    {
        return $this->held(function () use ($task, $inMain) {
            try {
                return $this->mergedFiles($inMain ? $this->mainSandbox($task->project) : $this->copySandbox($task));
            } catch (SandboxException) {
                return null;
            }
        });
    }

    /**
     * Merge a bundle's HEAD into the sandbox's current branch.
     *
     * @return list<string> files left with conflicts, or none
     *
     * @throws SandboxException
     */
    protected function mergeIn(Sandbox $to, string $bundle, string $mergeMessage): array
    {
        $result = $this->provider->exec($to->external_id, ['/opt/onedrop/fork', 'merge', $bundle, $mergeMessage], $this->forkEnv($to));

        if ($result->exitCode === 3) {
            return array_values(array_filter(array_map('trim', explode("\n", $result->output))));
        }

        if (! $result->successful()) {
            throw new SandboxException("Couldn't merge: ".(strtok(trim($result->errorOutput), "\n") ?: 'git failed'));
        }

        return [];
    }

    protected function clearUp(Sandbox $sandbox, string $dir): void
    {
        try {
            $this->provider->exec($sandbox->external_id, ['rm', '-rf', $dir]);
        } catch (SandboxException) {
            // A leftover in /tmp does no harm.
        }
    }

    /**
     * Switch a new copy to the pull request's branch at its newest commit, fetched on the platform. Returns that commit.
     *
     * @throws SandboxException|GitException
     */
    protected function checkOut(Task $task, Sandbox $copy): string
    {
        $local = storage_path('framework/task-bundle-'.uniqid());
        $dir = '/tmp/onedrop-bundle-'.Str::lower(Str::random(8));

        try {
            $this->remote->fetchPullRequest($task->project, (int) $task->pull_request_number, $local);
            $this->provider->copyIn($copy->external_id, $local, $dir);

            return $this->run($copy, ['/opt/onedrop/fork', 'checkout', "{$dir}/pull.bundle", (string) $task->pull_request_branch]);
        } finally {
            File::deleteDirectory($local);
            $this->clearUp($copy, $dir);
        }
    }

    /**
     * Main's sandbox to copy for a task on another branch, or null when there's none running (a fresh sandbox then).
     *
     * @throws SandboxException
     */
    protected function runningMain(Project $project): ?Sandbox
    {
        $main = $project->sandbox()->first();

        if ($main?->status !== SandboxStatus::Running || $main->external_id === null) {
            return null;
        }

        return $this->mainSandbox($project);
    }

    /**
     * In a copy of Main: drop Main's own work, check the task's branch out with $fetch (which returns its commit),
     * then clear the dependencies its lockfiles no longer match. Returns $attributes for that commit.
     *
     * @param  callable(): string  $fetch
     * @param  callable(string): array<string, mixed>  $attributes
     * @return array<string, mixed>
     *
     * @throws SandboxException|GitException
     */
    protected function checkOutOverMain(Sandbox $copy, callable $fetch, callable $attributes): array
    {
        $lines = explode("\n", $this->run($copy, ['bash', '-c', self::DISCARD_MAIN_WORK]));
        $mainCommit = trim(array_shift($lines));

        $sha = $fetch();

        // As root: a dependency folder installed by one of the app's containers belongs to the container's user.
        $this->provider->exec($copy->external_id, ['bash', '-c', self::STALE_DEPENDENCIES, 'dependencies', $mainCommit], ['ONEDROP_CHANGED' => implode("\n", $lines)], root: true);

        return $attributes($sha);
    }

    /**
     * A worktree sent files that change how its copy's app is set up (WT-004): dependency folders whose lockfile changed
     * go, as after a checkout (STALE_DEPENDENCIES), and the app starts again, which installs them.
     *
     * @param  list<string>  $changed
     *
     * @throws SandboxException
     */
    public function restartForChanges(Sandbox $copy, array $changed): void
    {
        $this->held(function () use ($copy, $changed) {
            $this->awake($copy);
            $this->provider->exec($copy->external_id, ['bash', '-c', self::STALE_DEPENDENCIES, 'dependencies', ''], ['ONEDROP_CHANGED' => implode("\n", $changed)], root: true);
            $this->run($copy, ['/opt/onedrop/restart']);
        });
    }

    /**
     * Main's sandbox, awake, running and with the current tool files (so it has the fork tool).
     *
     * @throws SandboxException
     */
    protected function mainSandbox(Project $project): Sandbox
    {
        // Only the page showing a sandbox wakes it, and a task's page shows its copy: Main may be asleep (SBX-007).
        $this->awake($project->sandbox()->first());

        if (! $project->mainSandboxBusy()) {
            $this->updater->updateIfOutdated($project, rebuild: false);
        }

        $main = $project->sandbox()->first();

        if ($main?->status !== SandboxStatus::Running || $main->external_id === null) {
            throw new SandboxException("The app's main sandbox isn't running.");
        }

        return $main;
    }

    /**
     * @throws SandboxException
     */
    /**
     * Run a command in the task's running copy, waking it first.
     *
     * @param  list<string>  $command
     *
     * @throws SandboxException
     */
    public function execInCopy(Task $task, array $command): ExecResult
    {
        return $this->held(function () use ($task, $command) {
            return $this->provider->exec($this->copySandbox($task)->external_id, $command);
        });
    }

    protected function copySandbox(Task $task): Sandbox
    {
        $copy = $task->sandbox()->first();

        if ($copy?->status !== SandboxStatus::Running || $copy->external_id === null) {
            throw new SandboxException("The task's copy of the app isn't running.");
        }

        $this->awake($copy);

        return $copy;
    }

    /**
     * Do $work with every sandbox it wakes (awake()) held awake until it's done, failure included (SBX-014). Calls
     * inside it share it, so a job doing several things in a row doesn't let a sandbox sleep in between.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    public function held(callable $work): mixed
    {
        if ($this->holding !== null) {
            return $work();
        }

        $this->holding = ['reason' => 'task-copy:'.Str::random(8), 'sandboxes' => []];

        try {
            return $work();
        } finally {
            $this->releaseHeld();
        }
    }

    /**
     * The work under way (held()) is over: every sandbox it held may sleep, unless something else keeps it awake.
     */
    protected function releaseHeld(): void
    {
        ['reason' => $reason, 'sandboxes' => $sandboxes] = $this->holding ?? ['reason' => '', 'sandboxes' => []];
        $this->holding = null;

        foreach ($sandboxes as $sandbox) {
            rescue(fn () => $sandbox->release($reason), report: true);
        }
    }

    /**
     * Hold a sandbox awake for the work under way (held()), for up to $seconds more, waking it if it slept: Docker
     * can't exec in a frozen or stopped container, and E2B would wake it for a command only briefly. Holding can't
     * fail here; the command that follows says what's wrong.
     */
    protected function awake(?Sandbox $sandbox, int $seconds = Sandbox::JOB_SECONDS): void
    {
        if ($sandbox?->external_id === null || $sandbox->status === SandboxStatus::Failed) {
            return;
        }

        if ($this->holding === null) {
            throw new LogicException('TaskCopies::awake() runs inside held().');
        }

        $sandbox->hold($this->holding['reason'], $seconds);
        $this->holding['sandboxes'][$sandbox->id] = $sandbox;
    }

    /**
     * @throws SandboxException
     */
    protected function download(string $path, string $file): void
    {
        $source = $this->snapshots->disk()->readStream($path) ?? throw new SandboxException("Couldn't read {$path}.");
        $target = fopen($file, 'wb') ?: throw new SandboxException("Couldn't write {$file}.");

        try {
            stream_copy_to_stream($source, $target);
        } finally {
            fclose($target);
            fclose($source);
        }
    }

    /**
     * Run a command that must succeed, returning its output.
     *
     * @param  list<string>  $command
     *
     * @throws SandboxException
     */
    /**
     * Main leaves its changes uncommitted when the project doesn't commit each turn (SCM-003): then the fork tool
     * carries its files without committing them, and applies a task's work as uncommitted changes.
     *
     * @return array<string, string>
     */
    protected function forkEnv(Sandbox $sandbox): array
    {
        return $sandbox->task_id === null && $sandbox->project?->commit_turns === false ? ['ONEDROP_COMMIT_TURNS' => '0'] : [];
    }

    /**
     * @param  list<string>  $command
     * @param  array<string, string>  $env
     */
    protected function run(Sandbox $sandbox, array $command, array $env = []): string
    {
        $result = $this->provider->exec($sandbox->external_id, $command, $env);

        if (! $result->successful()) {
            throw new SandboxException(strtok(trim($result->errorOutput), "\n") ?: 'Command failed: '.implode(' ', $command));
        }

        return $result->output;
    }

    protected function destroy(string $externalId): void
    {
        try {
            $this->provider->destroy($externalId);
        } catch (SandboxException $e) {
            report($e);
        }
    }
}
