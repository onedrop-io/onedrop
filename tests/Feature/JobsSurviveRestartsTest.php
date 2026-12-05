<?php

use App\Enums\MessageRole;
use App\Enums\ProjectStatus;
use App\Jobs\RunAgentTask;
use App\Jobs\WatchAgentRun;
use App\Models\Message;
use App\Models\Project;
use App\Models\Sandbox;
use App\Models\User;
use App\Providers\AppServiceProvider;
use App\Sandbox\Agents\AgentRunner;
use App\Sandbox\ExecResult;
use App\Sandbox\Providers\FakeSandboxProvider;
use App\Sandbox\SandboxProvider;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    config(['queue.default' => 'database', 'queue.agents' => null]);
});

/**
 * As a deploy leaves it: a worker took the job and was stopped before it finished, so the queue hands it out again.
 */
function interruptQueuedJob(int $times = 1): void
{
    DB::table('jobs')->update(['attempts' => $times, 'reserved_at' => null]);
}

function workQueue(): void
{
    // --tries=1 is queue:work's default, and what a job without its own tries gets. See QueuedJobsTest for --memory.
    test()->artisan('queue:work', ['--stop-when-empty' => true, '--memory' => 4096, '--tries' => 1]);
}

test('a one-try job a deploy interrupted runs again from the start instead of failing', function () {
    RestartedJob::dispatch();
    interruptQueuedJob();

    workQueue();

    expect(Cache::get('restarted-job-runs'))->toBe(1)
        ->and(DB::table('jobs')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(0);
})->group('ADMIN-010');

test('a job without its own tries survives a restart too', function () {
    RestartedJobWithoutTries::dispatch();
    interruptQueuedJob();

    workQueue();

    expect(Cache::get('restarted-job-runs'))->toBe(1)
        ->and(DB::table('failed_jobs')->count())->toBe(0);
})->group('ADMIN-010');

test('a one-try job still fails on its first error', function () {
    FailingRestartedJob::dispatch();

    workQueue();

    expect(Cache::get('restarted-job-runs'))->toBe(1)
        ->and(DB::table('jobs')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(1);
})->group('ADMIN-010');

test('a job interrupted on every delivery is given up on in the end', function () {
    RestartedJob::dispatch();
    interruptQueuedJob(AppServiceProvider::RESTARTED_JOB_DELIVERIES);

    workQueue();

    expect(Cache::get('restarted-job-runs'))->toBeNull()
        ->and(DB::table('failed_jobs')->count())->toBe(1);
})->group('ADMIN-010');

test('a job keeps its own tries for errors, and unlimited ones stay unlimited', function () {
    expect(AppServiceProvider::runAgainAfterRestart(['maxTries' => 3, 'maxExceptions' => null, 'failOnTimeout' => false, 'retryUntil' => null]))
        ->toBe(['maxTries' => AppServiceProvider::RESTARTED_JOB_DELIVERIES, 'maxExceptions' => 3, 'failOnTimeout' => false])
        ->and(AppServiceProvider::runAgainAfterRestart(['maxTries' => 0, 'retryUntil' => null]))->toBe([])
        ->and(AppServiceProvider::runAgainAfterRestart(['maxTries' => 1, 'retryUntil' => now()->addHour()->getTimestamp()]))->toBe([]);
})->group('ADMIN-010');

/**
 * An agent turn handed out again after a deploy: what the sandbox says about the agent's process.
 *
 * @return array{0: Project, 1: Message, 2: RunAgentTask}
 */
function interruptedAgentTurn(bool $agentRunning): array
{
    Queue::fake();
    $provider = new FakeSandboxProvider;
    $provider->execUsing = fn (array $command) => new ExecResult(($command[3] ?? null) === 'watch-agent' && $agentRunning ? 0 : 1, '');
    app()->instance(SandboxProvider::class, $provider);
    $project = Project::factory()->for(User::factory())->create(['status' => ProjectStatus::Working]);
    Sandbox::factory()->for($project)->create(['external_id' => 'sandbox-1']);
    $message = $project->messages()->create(['role' => MessageRole::User, 'content' => 'Build it']);
    $job = (new RunAgentTask($project, $message))->withFakeQueueInteractions();
    $job->job->attempts = 2;

    return [$project, $message, $job];
}

test('an agent turn a deploy cut off after its agent started leaves that agent running, and watches it', function () {
    [, , $job] = interruptedAgentTurn(agentRunning: true);
    $this->mock(AgentRunner::class)->shouldNotReceive('start');

    app()->call([$job, 'handle']);

    Queue::assertPushed(WatchAgentRun::class);
})->group('ADMIN-010', 'AGT-001');

test('an agent turn a deploy cut off after its agent answered isn\'t run again', function () {
    [$project, , $job] = interruptedAgentTurn(agentRunning: false);
    $project->messages()->create(['role' => MessageRole::Assistant, 'content' => 'Done.']);
    $this->mock(AgentRunner::class)->shouldNotReceive('start');

    app()->call([$job, 'handle']);
})->group('ADMIN-010', 'AGT-001');

test('an agent turn a deploy cut off before its agent started starts it', function () {
    [$project, $message, $job] = interruptedAgentTurn(agentRunning: false);
    $this->mock(AgentRunner::class)->shouldReceive('start')->once()->withArgs(fn ($startedProject, $startedMessage) => $startedMessage->is($message));

    app()->call([$job, 'handle']);
})->group('ADMIN-010', 'AGT-001');

class RestartedJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function handle(): void
    {
        Cache::increment('restarted-job-runs');
    }
}

class RestartedJobWithoutTries implements ShouldQueue
{
    use Queueable;

    public function handle(): void
    {
        Cache::increment('restarted-job-runs');
    }
}

class FailingRestartedJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function handle(): void
    {
        Cache::increment('restarted-job-runs');

        throw new RuntimeException('Broken.');
    }
}
