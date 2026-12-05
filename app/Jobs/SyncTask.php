<?php

namespace App\Jobs;

use App\Enums\MessageRole;
use App\Enums\TaskStage;
use App\Enums\TaskSyncStatus;
use App\Models\Task;
use App\Sandbox\Agents\AgentQueue;
use App\Sandbox\SandboxException;
use App\Sandbox\TaskCopies;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\DeleteWhenMissingModels;

/**
 * Apply a task's work to Main, or bring Main's newer work into the task (TASK-003), as a git merge. What the
 * app then needs (dependencies, migrations, restarting) is handed to the receiving side's agent, which knows its stack.
 */
#[DeleteWhenMissingModels]
class SyncTask implements ShouldQueue
{
    use Queueable;

    public int $timeout = 600;

    public int $tries = 1;

    public function __construct(public Task $task, public TaskSyncStatus $direction) {}

    public function handle(TaskCopies $copies, AgentQueue $queue): void
    {
        // Main and the copy stay awake from the merge to reading what it changed, then sleep unless used (SBX-014).
        $copies->held(fn () => $this->sync($copies, $queue));
    }

    protected function sync(TaskCopies $copies, AgentQueue $queue): void
    {
        $task = $this->task;
        $project = $task->project;
        $applying = $this->direction === TaskSyncStatus::Applying;

        // Applied by an attempt a deploy cut off just after (ADMIN-010): nothing's left to do.
        if ($applying && $this->attempts() > 1 && $task->stage === TaskStage::Done && $task->applied_at !== null) {
            $task->update(['sync_status' => null]);

            return;
        }

        try {
            $conflicts = $applying ? $copies->apply($task) : $copies->updateFromMain($task);
        } catch (SandboxException $e) {
            report($e);
            $task->update(['sync_status' => null, 'sync_error' => $e->getMessage()]);

            return;
        }

        $task->update(['sync_status' => null, 'sync_error' => null]);

        if (! $applying) {
            $task->messages()->create(['role' => MessageRole::Activity, 'content' => $conflicts === [] ? 'Brought in the latest from Main' : 'Brought in the latest from Main, with conflicts']);

            if (self::needsAgent($conflicts, $copies->mergedFilesFor($task, inMain: false))) {
                $queue->send($task, self::handOff('Main', $conflicts, fromMain: true));
            }

            return;
        }

        $task->messages()->create(['role' => MessageRole::Activity, 'content' => $conflicts === [] ? 'Applied to Main' : 'Applied to Main; Main\'s agent is resolving conflicts']);
        $needsAgent = self::needsAgent($conflicts, $copies->mergedFilesFor($task, inMain: true));
        $project->messages()->create(['role' => MessageRole::Activity, 'content' => "Applied task “{$task->title}”"]);
        $task->update(['stage' => TaskStage::Done, 'position' => $project->nextTaskPosition(TaskStage::Done), 'applied_at' => now()]);

        // Its work is in Main now; a later message makes a fresh copy from there.
        $task->destroyCopy();

        if ($needsAgent) {
            $queue->send($project, self::handOff("the task “{$task->title}”", $conflicts, fromMain: false, uncommitted: ! $project->commit_turns));
        }
    }

    /**
     * Files whose change means the app may need setting up after a merge: dependencies, the database's schema, how it
     * runs (Docker, the dev script, the toolchain's version) and the build's own config. Anything else, the dev
     * server's file watching picks up by itself.
     */
    protected const SETUP_FILES = [
        'package.json', 'package-lock.json', 'npm-shrinkwrap.json', 'pnpm-lock.yaml', 'pnpm-workspace.yaml', 'yarn.lock', 'bun.lock', 'bun.lockb', '.npmrc', '.yarnrc.yml',
        'composer.json', 'composer.lock', 'Gemfile', 'Gemfile.lock', 'requirements*.txt', 'pyproject.toml', 'poetry.lock', 'uv.lock', 'Pipfile', 'Pipfile.lock', 'setup.py', 'setup.cfg',
        'go.mod', 'go.sum', 'Cargo.toml', 'Cargo.lock', 'mix.exs', 'mix.lock', 'pubspec.yaml', 'pubspec.lock', 'pom.xml', 'build.gradle*', 'settings.gradle*', '*.csproj', 'deno.json', 'deno.lock',
        'Dockerfile*', '*.dockerfile', 'docker-compose*.y*ml', 'compose*.y*ml', 'Procfile', '.nvmrc', '.node-version', '.python-version', '.ruby-version', '.tool-versions', '.env.example',
        'schema.prisma', 'schema.rb', 'structure.sql', '*.config.js', '*.config.cjs', '*.config.mjs', '*.config.ts', '*.config.mts',
    ];

    /**
     * Whether the receiving side's agent is needed after a merge (TASK-003, GIT-014): to resolve conflicts, or to set
     * the app up when what came in changed its dependencies, migrations or how it runs. Otherwise the running app
     * picks the files up by itself, and an agent run would only cost time and money (one ran a 4-CPU sandbox's whole
     * test suite twice to confirm a clean merge needed nothing). $files is null when they couldn't be told: the agent
     * looks, to be safe.
     *
     * @param  list<string>  $conflicts
     * @param  list<string>|null  $files
     */
    public static function needsAgent(array $conflicts, ?array $files): bool
    {
        if ($conflicts !== [] || $files === null) {
            return true;
        }

        foreach ($files as $file) {
            $segments = explode('/', $file);

            if ($segments[0] === '.onedrop' || array_intersect($segments, ['migrations', 'migrate', 'migration']) !== []) {
                return true;
            }

            foreach (self::SETUP_FILES as $pattern) {
                if (fnmatch($pattern, end($segments))) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * What the receiving agent is asked to do after the merge. Nothing here knows the stack: the agent does.
     *
     * @param  list<string>  $conflicts
     * @param  string|null  $what  What was merged, in place of Main's or a task's work.
     * @param  bool  $uncommitted  Whether it landed as uncommitted changes (Main, when the project leaves its changes for the user to commit, SCM-003).
     */
    public static function handOff(string $source, array $conflicts, bool $fromMain, ?string $what = null, bool $uncommitted = false): string
    {
        $what ??= $fromMain
            ? 'The latest work from Main was just merged into this task\'s copy of the app.'
            : "The work from {$source} (done by another agent in a separate copy of the app) was just merged in here".($uncommitted ? ', as uncommitted changes for the user to review and commit.' : '.');

        $resolve = match (true) {
            $conflicts === [] => '',
            $uncommitted => "\n\nSome files have conflicts, marked with <<<<<<< / ======= / >>>>>>> lines: ".implode(', ', $conflicts).'. Resolve them so both sides\' changes work together and remove the markers. Don\'t commit: the user commits these changes.',
            default => "\n\nThe merge stopped with conflicts in: ".implode(', ', $conflicts).'. Resolve them so both sides\' changes work together, then finish the merge with `git add -A && git commit --no-edit`.',
        };

        return $what.$resolve."\n\nBring this copy up to date with it: install dependencies if lockfiles or manifests changed, apply any database migrations or schema changes it added, and restart the dev server with /opt/onedrop/restart if it needs it. Then check the preview loads and fix anything the merge broke. Don't run whole test suites for this: run only tests for what you change. If nothing needed doing, say so in one line.";
    }
}
