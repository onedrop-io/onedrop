<?php

use App\Enums\SandboxStatus;
use App\Enums\TaskStage;
use App\Models\AgentUsage;
use App\Models\Project;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DevUserSeeder;
use Database\Seeders\Scenarios\ChatHistory;
use Database\Seeders\Scenarios\Cookbook;
use Database\Seeders\Scenarios\DeskBooking;
use Database\Seeders\Scenarios\DogGroomer;
use Database\Seeders\Scenarios\FailedSandbox;
use Database\Seeders\Scenarios\PickupSoccer;
use Database\Seeders\Scenarios\PotluckSignup;
use Database\Seeders\Scenarios\Scenario;
use Database\Seeders\Scenarios\ShiftPlanner;
use Database\Seeders\Scenarios\TaskBoard;
use Database\Seeders\Scenarios\UsageHistory;

test('every scenario builds its project on the dev user, in the dev user\'s organization', function (Scenario $scenario) {
    $dev = app(DevUserSeeder::class)->run();

    $project = $scenario->load($dev);

    expect($project->user_id)->toBe($dev->id)
        ->and($project->name)->toBe($scenario->projectName())
        ->and($project->organization_id)->toBe($dev->currentOrganization()->id)
        ->and($dev->currentOrganization()->isOwnedBy($dev))->toBeTrue();
})->with(fn () => collect(Scenario::all())->mapWithKeys(fn (Scenario $scenario) => [$scenario->name() => [$scenario]])->all())
    ->group('FIXTURE-001');

test('scenarios have unique names and project names', function () {
    $scenarios = collect(Scenario::all());

    expect($scenarios->map->name()->unique())->toHaveCount($scenarios->count())
        ->and($scenarios->map->projectName()->unique())->toHaveCount($scenarios->count());
})->group('FIXTURE-001');

test('the scenarios hold what they say', function () {
    $dev = app(DevUserSeeder::class)->run();

    $chat = (new ChatHistory)->load($dev);
    expect($chat->messages()->pluck('role')->map->value->all())->toBe(['user', 'activity', 'activity', 'activity', 'activity', 'assistant'])
        ->and($chat->sandboxes()->sole()->status)->toBe(SandboxStatus::Running);

    $board = (new TaskBoard)->load($dev);
    expect($board->tasks()->pluck('stage')->unique()->values()->all())->toBe([TaskStage::Todo, TaskStage::InProgress, TaskStage::Review, TaskStage::Done]);

    $usage = (new UsageHistory)->load($dev);
    expect(AgentUsage::query()->where('project_id', $usage->id)->distinct()->pluck('model')->sort()->values()->all())->toBe(['claude-opus-5-5', 'gpt-5.5']);

    $failed = (new FailedSandbox)->load($dev);
    expect($failed->sandboxes()->sole()->status)->toBe(SandboxStatus::Failed);

    $potluck = (new PotluckSignup)->load($dev);
    expect($potluck->messages()->pluck('role')->map->value->all())->toBe(['user', 'activity', 'activity', 'activity', 'activity', 'assistant'])
        ->and($potluck->publish_visibility->value)->toBe('public')
        ->and($potluck->messages()->where('role', 'assistant')->value('content'))->toBe(PotluckSignup::REPLY);

    $soccer = (new PickupSoccer)->load($dev);
    expect($soccer->messages()->pluck('role')->map->value->all())->toBe(['user', 'activity', 'activity', 'activity', 'activity', 'assistant'])
        ->and($soccer->publish_visibility->value)->toBe('public')
        ->and($soccer->messages()->where('role', 'assistant')->value('content'))->toBe(PickupSoccer::REPLY);

    $cookbook = (new Cookbook)->load($dev);
    expect($cookbook->git_remote_url)->toBe('https://github.com/opencook/cookbook.git')
        ->and($cookbook->hosting_platform)->toBe('vercel')
        ->and($cookbook->published_url)->toEndWith('.vercel.app')
        ->and($cookbook->deployments()->sole()->host)->toBe('vercel')
        ->and($cookbook->messages()->where('role', 'assistant')->value('content'))->toBe(Cookbook::REPLY);

    $shifts = (new ShiftPlanner)->load($dev);
    expect($shifts->tasks()->orderBy('position')->pluck('title')->all())->toBe(array_column(ShiftPlanner::TASKS, 0))
        ->and($shifts->tasks()->where('stage', '!=', 'todo')->exists())->toBeFalse()
        ->and(ShiftPlanner::run(2)[2][1])->toBe(ShiftPlanner::TASKS[2][3]);

    $desks = (new DeskBooking)->load($dev);
    expect($desks->device_id)->toBeNull()
        ->and($desks->messages()->where('role', 'assistant')->value('content'))->toBe(DeskBooking::REPLY);

    $groomer = (new DogGroomer)->load($dev);
    expect($groomer->publish_status)->toBeNull()
        ->and($groomer->hostedServices()->exists())->toBeFalse()
        ->and($groomer->messages()->where('role', 'assistant')->value('content'))->toBe(DogGroomer::REPLY);
})->group('FIXTURE-001');

test('a scenario builds the same thing every time', function () {
    $dev = app(DevUserSeeder::class)->run();
    $first = (new UsageHistory)->load($dev);
    $costs = AgentUsage::query()->where('project_id', $first->id)->orderBy('created_at')->pluck('cost')->all();

    $first->delete();
    $second = (new UsageHistory)->load($dev);

    expect(AgentUsage::query()->where('project_id', $second->id)->orderBy('created_at')->pluck('cost')->all())->toBe($costs);
})->group('FIXTURE-001');

test('with a real sandbox provider, scenarios leave the sandbox for the app to make', function () {
    config(['sandbox.provider' => 'docker']);

    $project = (new ChatHistory)->load(app(DevUserSeeder::class)->run());

    expect($project->sandboxes()->exists())->toBeFalse();
})->group('FIXTURE-001');

test('scenario:load adds scenarios to an existing database and loading again changes nothing', function () {
    $this->seed(DatabaseSeeder::class);
    $other = Project::factory()->create(['name' => 'Someone else\'s']);

    $this->artisan('scenario:load', ['names' => ['chat', 'tasks']])
        ->expectsOutputToContain('chat: loaded "Time Tracker"')
        ->assertSuccessful();
    $this->artisan('scenario:load', ['names' => ['chat']])
        ->expectsOutputToContain('already loaded')
        ->assertSuccessful();

    $dev = User::where('email', 'dev@example.com')->sole();
    expect($dev->projects()->pluck('name')->sort()->values()->all())->toBe(['Recipe Box', 'Time Tracker'])
        ->and($other->fresh())->not->toBeNull()
        ->and(User::where('email', 'dev@example.com')->count())->toBe(1);
})->group('FIXTURE-001');

test('scenario:load with no names loads them all', function () {
    $this->artisan('scenario:load')->assertSuccessful();

    $dev = User::where('email', 'dev@example.com')->sole();
    expect(collect(Scenario::all())->every(fn (Scenario $scenario) => $scenario->existing($dev) !== null))->toBeTrue();
})->group('FIXTURE-001');

test('scenario:load rejects a name it doesn\'t know and lists the scenarios', function () {
    $this->artisan('scenario:load', ['names' => ['nope']])
        ->expectsOutputToContain('No scenario named [nope]')
        ->assertFailed();

    $this->artisan('scenario:load', ['--list' => true])
        ->expectsOutputToContain('failed-sandbox')
        ->assertSuccessful();
})->group('FIXTURE-001');

test('scenario:load does nothing outside local and testing', function () {
    app()->detectEnvironment(fn () => 'production');

    $this->artisan('scenario:load')->assertFailed();

    expect(User::count())->toBe(0);
})->group('FIXTURE-001');

test('the testing seed loads no scenarios, so tests start empty', function () {
    $this->seed(DatabaseSeeder::class);

    expect(Project::count())->toBe(0);
})->group('FIXTURE-001');

test('the local seed loads every scenario', function () {
    app()->detectEnvironment(fn () => 'local');
    $this->seed(DatabaseSeeder::class);

    $dev = User::where('email', 'dev@example.com')->sole();
    expect(collect(Scenario::all())->every(fn (Scenario $scenario) => $scenario->existing($dev) !== null))->toBeTrue();
})->group('FIXTURE-001');
