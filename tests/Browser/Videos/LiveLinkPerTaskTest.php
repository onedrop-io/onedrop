<?php

use App\Enums\MessageRole;
use App\Enums\SandboxStatus;
use App\Enums\TaskStage;
use App\Jobs\AppendAgentEvent;
use App\Jobs\ForkTaskSandbox;
use App\Jobs\RunAgentTask;
use App\Jobs\SyncTask;
use App\Models\AgentConnection;
use App\Models\Message;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use App\Sandbox\Agents\AgentRunner;
use App\Sandbox\Agents\AgentStream;
use App\Sandbox\Agents\Conversation;
use App\Sandbox\Gateway;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\Scenarios\ShiftPlanner;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Tests\Browser\Videos\Film;

/*
 * The third recipe's video (RECIPE-004, VIDEO-001), for teams: a live link for every task, which an AI on your laptop
 * doesn't give you.
 *
 * Storyboard. One idea: every card on the board runs in its own copy of the app, at its own address.
 *   1. "Three things to do? Start all three."           Click Start on each card; all three get to work at once.
 *   2. "Each one works in its own copy of the app"      Open Dark mode: its chat, and its own preview, dark.
 *   3. "At its own address"                             Open Color-code shifts: another preview, another address.
 *   4. "Send the link. Get a yes."                      The dark copy on a teammate's phone, at its address.
 *   5. "Ship the one you like"                          Apply to Main: the card moves to Done.
 *
 * The board and the runs are the `shifts` scenario's (FIXTURE-001), played as they would stream. Making each copy
 * (ForkTaskSandbox) and merging it (SyncTask) are faked; the test does what they would. `composer videos:record`
 * runs this; `composer videos:render a-live-link-for-every-task` makes the video.
 */

beforeEach(function () {
    config(['sandbox.task_copies' => true]);
    Queue::fake([ForkTaskSandbox::class, RunAgentTask::class, SyncTask::class]);

    // The agents' runs are played by the test, from the scenario, at the video's pace.
    app()->instance(AgentRunner::class, new class implements AgentRunner
    {
        public function start(Project $project, Message $message): void {}

        public function stop(Conversation $conversation): void {}
    });
    app()->bind(Gateway::class, fn () => new Gateway(null));
    Route::get('/film-app/shift-planner/{look}', fn (string $look) => str_replace('<body>', "<body class=\"{$look}\">", file_get_contents(__DIR__.'/fixtures/shift-planner.html')));

    $this->seed(DatabaseSeeder::class);
    $this->dev = User::where('email', 'dev@example.com')->sole();
    AgentConnection::factory()->for($this->dev)->create();
    $this->actingAs($this->dev);
});

test('a live link for every task', function () {
    $film = new Film('a-live-link-for-every-task', 'A live link for every task', 'every fix and feature, running side by side');
    $film->audience = 'for teams';
    $film->texts = ['sent' => 'Dark mode is ready to try. This link is just that change:', 'reply' => 'Looks great at night. Ship it!'];

    $project = (new ShiftPlanner)->load($this->dev);
    /** @var list<Task> $tasks */
    $tasks = $project->tasks()->orderBy('position')->get()->all();
    $host = parse_url(url('/'), PHP_URL_HOST).':'.parse_url(url('/'), PHP_URL_PORT);

    $page = visit(orgPath());
    // Not what the video is about: the desktop app's offer, and the Files panel beside the preview.
    $page->script("localStorage.setItem('onedrop.desktop-app-offer-dismissed', '1'); localStorage.setItem('onedrop.files-open', 'false');");
    $page = $page->resize(1440, 810)->navigate("/projects/{$project->id}/board")->assertSee('Dark mode');

    $start = '[data-test="board-column-todo"] [data-test="board-card-start"]';
    $film->scene('Three things to do? Start all three.', 'Start')->shot($page, 1400);

    foreach ($tasks as $task) {
        $film->click($page, $start, 700, fn ($page) => $page->script("document.querySelector('{$start}').click()"));
        $page->wait(0.8);
        expect($task->fresh()->stage)->toBe(TaskStage::InProgress);
    }

    // Each copy is made (what ForkTaskSandbox does), and each agent gets going.
    $copies = [];

    foreach ($tasks as $card => $task) {
        $copies[$card] = $task->sandbox()->sole();
        $copies[$card]->update(['status' => SandboxStatus::Running, 'external_id' => "copy-{$card}", 'preview_url' => url('/film-app/shift-planner/'.ShiftPlanner::TASKS[$card][2])]);
        [$role, $content, $meta, $detail] = ShiftPlanner::run($card)[0];
        $task->messages()->create(['project_id' => $project->id, 'role' => $role, 'content' => $content, 'meta' => $meta, 'detail' => $detail]);
    }

    $page->navigate("/projects/{$project->id}/board")->assertSee('Styling the app');
    $film->shot($page, 2600);

    // The other two finish while we look at the first.
    foreach ([1, 2] as $card) {
        foreach (array_slice(ShiftPlanner::run($card), 1) as [$role, $content, $meta, $detail]) {
            if ($role === MessageRole::Assistant) {
                AppendAgentEvent::dispatchSync($tasks[$card], $role, $content, finished: true);

                continue;
            }

            $tasks[$card]->messages()->create(['project_id' => $project->id, 'role' => $role, 'content' => $content, 'meta' => $meta, 'detail' => $detail]);
        }
    }

    $film->standIns = [$host => "preview-{$copies[0]->id}.onedrop.dev", '/film-app/shift-planner/dark' => ''];
    $film->scene('Each one works in its own copy of the app', 'Copy')
        ->click($page, '[data-test="board-column-in_progress"] [data-test="board-card-open"]', 1800, function ($page) {
            $page->script("document.querySelector('[data-test=\"board-column-in_progress\"] [data-test=\"board-card-open\"]').click()");
            // Its preview loads before it's pictured.
            $page->assertVisible('@task-copy-status')->wait(2);
        });

    foreach (array_slice(ShiftPlanner::run(0), 1) as [$role, $content, $meta, $detail]) {
        if ($role === MessageRole::Assistant) {
            foreach (str_split($content, 48) as $piece) {
                app(AgentStream::class)->append($tasks[0], 'reply', 'text', $piece);
                $page->wait(1.1);
                $film->shot($page, 260);
            }

            AppendAgentEvent::dispatchSync($tasks[0], $role, $content, finished: true);
            $page->wait(1.2);
            $film->shot($page, 3000);

            continue;
        }

        $tasks[0]->messages()->create(['project_id' => $project->id, 'role' => $role, 'content' => $content, 'meta' => $meta, 'detail' => $detail]);
        $page->wait(1.2);
        $film->shot($page, 900);
    }

    $page->assertSeeIn('@task-copy-status', 'Working in its own copy of the app');

    $film->standIns = [$host => "preview-{$copies[1]->id}.onedrop.dev", '/film-app/shift-planner/colors' => ''];
    $page->navigate("/projects/{$project->id}/tasks/{$tasks[1]->id}")->assertSee('color-coded');
    $page->wait(1.5);
    $film->scene('At its own address, side by side', 'Address')->shot($page, 4200);

    $phone = visit('/film-app/shift-planner/dark')->on()->iPhone15()->assertSee('Shiftly');
    $film->scene('Send the link. Get a yes.', 'Share', 'phone', "preview-{$copies[0]->id}.onedrop.dev")
        ->shot($phone, 5200);

    $film->standIns = [$host => "preview-{$copies[0]->id}.onedrop.dev", '/film-app/shift-planner/dark' => ''];
    $page->navigate("/projects/{$project->id}/tasks/{$tasks[0]->id}")->assertVisible('@task-apply');
    $page->script('window.confirm = () => true;');
    $page->wait(1.2);
    $film->scene('Ship the one you like', 'Ship')
        ->shot($page, 600)
        ->click($page, '@task-apply', 1400, fn ($page) => $page->click('@task-apply')->assertSeeIn('@task-copy-status', 'Applying to Main'));

    // What SyncTask does once the merge is in.
    $tasks[0]->update(['sync_status' => null]);
    $tasks[0]->messages()->create(['project_id' => $project->id, 'role' => MessageRole::Activity, 'content' => 'Applied to Main']);
    $tasks[0]->update(['stage' => TaskStage::Done, 'position' => $project->nextTaskPosition(TaskStage::Done), 'applied_at' => now()]);
    $tasks[0]->destroyCopy();

    $page->navigate("/projects/{$project->id}/board")->assertSeeIn('@board-column-done', 'Dark mode');
    $page->wait(1);
    $film->shot($page, 3600);

    $film->save();
})->group('VIDEO-001', 'RECIPE-004');
