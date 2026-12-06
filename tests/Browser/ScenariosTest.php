<?php

use App\Models\AgentConnection;
use App\Models\User;
use App\Sandbox\Agents\AgentRunner;
use App\Sandbox\Agents\FakeAgentRunner;
use App\Sandbox\Providers\FakeSandboxProvider;
use App\Sandbox\SandboxProvider;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\Scenarios\ChatHistory;
use Database\Seeders\Scenarios\FailedSandbox;
use Database\Seeders\Scenarios\TaskBoard;
use Database\Seeders\Scenarios\UsageHistory;

/*
 * The scenarios as the dev user sees them (FIXTURE-001), and the docs' screenshots of them (FIXTURE-002):
 * `composer docs:screenshots` runs these with DOCS_SCREENSHOTS=1 to write docs/images/screenshots.
 */

beforeEach(function () {
    config(['sandbox.task_copies' => false]);
    app()->instance(SandboxProvider::class, new FakeSandboxProvider);
    app()->instance(AgentRunner::class, new FakeAgentRunner);

    $this->seed(DatabaseSeeder::class);
    $this->dev = User::where('email', 'dev@example.com')->sole();
    AgentConnection::factory()->for($this->dev)->create();
    $this->actingAs($this->dev);
});

test('the chat scenario shows the agent\'s finished run, whose steps expand', function () {
    $project = (new ChatHistory)->load($this->dev);

    visitForDocs("/projects/{$project->id}", 'project-chat', fn ($page) => $page
        ->assertSee('Your time tracker is ready.')
        ->assertSee('Editing app/Models/Timer.php')
        ->assertSeeIn('@chat-divider', 'Yesterday · 4:00 PM')
        ->assertSeeIn('@message-time', '4:00 PM')
        ->assertSeeIn('@turn-duration', '4:04 PM · Worked for 4m 12s')
        ->click('Running Run the tests')
        ->assertSeeIn('@step-detail', 'php artisan test')
        ->assertSeeIn('@step-detail', '2 passed')
        ->assertNoJavaScriptErrors());
})->group('FIXTURE-001', 'FIXTURE-002', 'AGT-017', 'AGT-023');

test('the tasks scenario fills every column of the board', function () {
    $project = (new TaskBoard)->load($this->dev);

    visitForDocs("/projects/{$project->id}", 'task-board', fn ($page) => $page
        ->click('@project-menu')
        ->click('@project-menu-open')
        ->click('@open-project-board')
        ->assertSeeIn('@board-column-todo', 'Import recipes from a link')
        ->assertSeeIn('@board-column-in_progress', 'Plan the week\'s meals')
        ->assertSeeIn('@board-column-review', 'Add tags and a tag filter')
        ->assertSeeIn('@board-column-done', 'Photo for each recipe')
        ->assertNoJavaScriptErrors());
})->group('FIXTURE-001', 'FIXTURE-002', 'TASK-002');

test('the usage scenario fills the Usage page with a month of both agents', function () {
    (new UsageHistory)->load($this->dev);

    visitForDocs('/usage', 'usage', fn ($page) => $page
        ->assertSeeIn('@usage-agent-claude_code', 'Claude Code')
        ->assertSeeIn('@usage-agent-opencode', 'OpenCode')
        ->assertSeeIn('@usage-breakdown', 'claude-opus-5-5')
        ->assertSeeIn('@usage-breakdown', 'gpt-5.5')
        ->assertSeeIn('@usage-sandboxes', 'Habit Tracker')
        ->assertSee('Daily cost')
        ->assertNoJavaScriptErrors());
})->group('FIXTURE-001', 'FIXTURE-002', 'USAGE-001', 'USAGE-002');

test('the failed-sandbox scenario shows why and Try again', function () {
    $project = (new FailedSandbox)->load($this->dev);

    visitForDocs("/projects/{$project->id}", 'sandbox-failed', fn ($page) => $page
        ->assertSeeIn('@sandbox-message', 'longer than 120 seconds')
        ->assertVisible('@sandbox-retry')
        ->assertNoJavaScriptErrors());
})->group('FIXTURE-001', 'FIXTURE-002', 'SBX-001');
