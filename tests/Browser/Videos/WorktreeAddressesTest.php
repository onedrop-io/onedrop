<?php

use App\Enums\SandboxStatus;
use App\Models\AgentConnection;
use App\Models\Sandbox;
use App\Models\Task;
use App\Models\User;
use App\Sandbox\Gateway;
use App\Sandbox\Worktrees;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\Scenarios\LinkedWorktrees;
use Illuminate\Support\Facades\Route;
use Tests\Browser\Videos\Film;
use Tests\Browser\Videos\Terminal;

/*
 * The worktrees recipe's video (RECIPE-010, VIDEO-001), for developers: your coding agents already work in git
 * worktrees; `onedrop` gives each one its own running copy of the app, at its own address.
 *
 * Storyboard. One idea: every worktree gets a live address, without running ten stacks on your laptop.
 *   1. "Link the repo your agents work in"      A terminal: three agents' worktrees, then `onedrop link`.
 *   2. "Every worktree gets its own address"    `onedrop status`: each worktree, awake or asleep, with its address.
 *   3. "The whole stack, live at that address"  The worktree's address in a browser: the app, running.
 *   4. "Run its tests in its own copy"          `onedrop exec` wakes a sleeping copy and runs the tests there.
 *   5. "Your team sees every one"               The project's board in OneDrop: each worktree a task, then one open.
 *   6. "Send the link. Get a review."           The worktree's address on a teammate's phone.
 *
 * The project, its worktrees and their tasks are the `worktrees` scenario's (FIXTURE-001), with their copies set
 * awake, asleep and sending. The terminal scenes show what the `onedrop` command prints (desktop/cli/src/commands.rs,
 * ui.rs) for that data: each worktree as the server sends it to the command (`Worktrees::worktreeJson`), at the
 * address the hosted install gives it. `composer videos:record` runs this; `composer videos:render
 * a-live-address-for-every-worktree` makes the video.
 */

/** The hosted install's domain for previews and worktree addresses. */
const FILM_GATEWAY = 'onedrop.dev';

beforeEach(function () {
    // Previews show the stand-in app directly; the terminal shows the addresses the hosted install would.
    app()->bind(Gateway::class, fn () => new Gateway(null));
    Route::get('/film-app/platform', fn () => file_get_contents(__DIR__.'/fixtures/platform.html'));
    Route::get('/film-app/terminal', fn () => file_get_contents(__DIR__.'/fixtures/terminal.html'));

    $this->seed(DatabaseSeeder::class);
    $this->dev = User::where('email', 'dev@example.com')->sole();
    AgentConnection::factory()->for($this->dev)->create();
    $this->actingAs($this->dev);
});

/**
 * `onedrop status` for one repository (desktop/cli/src/commands.rs, status_table), from what the server sends.
 *
 * @param  list<array<string, mixed>>  $worktrees
 * @return list<string>
 */
function filmStatus(string $project, string $organization, string $root, array $worktrees): array
{
    $width = max(12, min(32, max(array_map(fn ($worktree) => mb_strlen($worktree['title']), $worktrees))));
    $lines = [Terminal::text('◆ onedrop', 'brand').' '.Terminal::text($project, 'b').'  '.Terminal::text("{$organization} · {$root}", 'd'), ''];

    foreach ($worktrees as $worktree) {
        [$dot, $state] = match ($worktree['state']) {
            'awake' => ['g', Terminal::text('awake', 'g')],
            'asleep' => ['d', Terminal::text('asleep', 'd')],
            'starting' => ['y', Terminal::text('starting', 'y')],
            default => ['d', Terminal::text('no copy yet · made when opened', 'd')],
        };
        $sync = match ($worktree['sync']['state']) {
            'synced' => Terminal::text('✓ synced', 'g'),
            'sending' => Terminal::text('↑ sending', 'a'),
            'waiting' => Terminal::text('… changes wait while it sleeps', 'd'),
            default => Terminal::text('not synced yet', 'd'),
        };
        $indent = '    '.str_repeat(' ', $width).'  ';

        $lines[] = '  '.Terminal::text('●', $dot).' '.Terminal::text(str_pad($worktree['title'], $width), 'b').'  '.$state;
        $lines[] = $indent.$sync;
        $lines[] = $indent.Terminal::text($worktree['address'], 'u');
    }

    return [...$lines, '', Terminal::text('✓', 'g').' '.Terminal::text('onedrop daemon', 'brand').Terminal::text(' (pid 48213) keeps worktrees in sync.')];
}

test('a live address for every worktree', function () {
    $film = new Film('a-live-address-for-every-worktree', 'A live address for every worktree', 'your agents\' work, running live');
    $film->audience = 'for developers';
    $film->texts = ['sent' => 'The shares report fix is up, try it here:', 'reply' => 'Totals finally match. Ship it!'];

    $project = (new LinkedWorktrees)->load($this->dev);
    $computer = LinkedWorktrees::COMPUTER;
    /** @var array<string, Task> $tasks */
    $tasks = $project->tasks()->get()->keyBy('title')->all();
    $app = url('/film-app/platform');
    $host = parse_url(url('/'), PHP_URL_HOST).':'.parse_url(url('/'), PHP_URL_PORT);

    // The video shows them healthy (the scenario's third is offline, for the docs): the fix awake with its changes in,
    // new billing awake and sending, and search filters asleep, its changes waiting for it to wake.
    $copies = [
        'fix-shares-report' => [SandboxStatus::Running, 'synced', now()],
        'new-billing' => [SandboxStatus::Running, 'sending', now()->subMinute()],
        'search-filters' => [SandboxStatus::Paused, 'waiting', now()->subHours(2)],
    ];

    foreach ($copies as $title => [$status, $sync, $syncedAt]) {
        $copy = $tasks[$title]->sandbox()->first() ?? Sandbox::factory()->for($project)->create(['task_id' => $tasks[$title]->id]);
        $copy->update(['status' => $status, 'external_id' => "copy-{$title}", 'preview_url' => $app, 'used_at' => $status === SandboxStatus::Running ? now() : null]);
        $tasks[$title]->update(['worktree_sync_state' => $sync, 'worktree_synced_at' => $syncedAt, 'worktree_pushed' => true]);
    }

    // What `onedrop status` gets from the server, at the hosted install's addresses.
    $gateway = new Gateway(FILM_GATEWAY);
    $worktrees = collect($tasks)->map(fn (Task $task) => [
        ...app(Worktrees::class)->worktreeJson($task->fresh()),
        'address' => 'https://'.$gateway->worktreeHost($task),
    ])->values()->all();
    expect(array_column($worktrees, 'state'))->toBe(['awake', 'awake', 'asleep']);
    $address = $worktrees[0]['address'];
    $repository = '~/code/platform';
    $root = '/Users/dev/code/platform';

    // 1. The agents' worktrees, and linking the repository.
    $terminal = visit('/film-app/terminal')->resize(1440, 810);
    $terminal->script('window.show('.json_encode([Terminal::prompt($repository, '', true)]).')');
    $film->scene('Link the repo your agents work in', 'Link', 'app', 'Terminal — platform')->shot($terminal, 500);

    // As git prints it: each path padded to the longest, its commit, its branch.
    $checkouts = [[$root, 'main'], ...array_map(fn ($worktree) => [$worktree['path'], $worktree['branch']], $worktrees)];
    $pathWidth = max(array_map(fn ($checkout) => strlen($checkout[0]), $checkouts));
    $screen = Terminal::type($film, $terminal, [], $repository, 'git worktree list', array_map(
        fn ($checkout) => Terminal::text(str_pad($checkout[0], $pathWidth).' '.substr(sha1($checkout[1]), 0, 7).' ').Terminal::text("[{$checkout[1]}]", 'g'),
        $checkouts,
    ), 2000);
    Terminal::type($film, $terminal, [...$screen, ''], $repository, 'onedrop link', [
        Terminal::text('◆ onedrop', 'brand'),
        '',
        Terminal::text('?', 'a').' '.Terminal::text('Where should it run?', 'b').' '.Terminal::text('›', 'd').' '.Terminal::text('OneDrop\'s cloud (nothing runs on this computer)', 'a'),
        Terminal::text('✓', 'g').' Linked '.Terminal::text($root, 'd').' to '.Terminal::text($project->name, 'b').' '.Terminal::text('(in OneDrop\'s cloud)', 'd'),
        Terminal::text('›', 'd').' Each of its worktrees gets its own copy of the app.',
        Terminal::text('?', 'a').' '.Terminal::text('Keep worktrees in sync in the background (starts when you log in)?', 'b').' '.Terminal::text('(Y/n)', 'd').' y',
        Terminal::text('✓', 'g').' '.Terminal::text('onedrop daemon', 'brand').' now runs in the background and starts when you log in.',
        Terminal::text('?', 'a').' '.Terminal::text('Tell your coding agents (Claude Code, Codex, Cursor) about OneDrop?', 'b').' '.Terminal::text('(Y/n)', 'd').' y',
        Terminal::text('✓', 'g').' Set up Claude Code (OneDrop\'s plugin).',
        Terminal::text('✓', 'g').' Set up Codex (onedrop mcp and the skill).',
    ], 3600);

    // 2. Every worktree, with its address.
    $film->scene('Every worktree gets its own address', 'Address', 'app', 'Terminal — platform')->shot($terminal, 300);
    $terminal->script('window.show('.json_encode([Terminal::prompt($repository, '', true)]).')');
    $screen = Terminal::type($film, $terminal, [], $repository, 'onedrop status', filmStatus($project->name, $project->organization->name, $root, $worktrees), 4200);
    $fix = "{$repository}/.worktrees/fix-shares-report";
    Terminal::type($film, $terminal, [...$screen, Terminal::prompt($repository, 'cd .worktrees/fix-shares-report')], $fix, 'onedrop open', [], 900);

    // 3. The worktree's address, in a browser: the app running there.
    $browser = visit('/film-app/platform')->resize(1440, 810)->assertSee('Shares report');
    $film->standIns = [$host => parse_url($address, PHP_URL_HOST), '/film-app/platform' => ''];
    $film->scene('The whole stack, live at that address', 'Open', 'browser', parse_url($address, PHP_URL_HOST))->shot($browser, 4600);
    $film->standIns = [];

    // 4. Its tests, run in a copy that was asleep: `onedrop exec` wakes it first.
    $search = "{$repository}/.worktrees/search-filters";
    $terminal->script('window.show('.json_encode([Terminal::prompt($search, '', true)]).')');
    $film->scene('Run its tests in its own copy', 'Run', 'app', 'Terminal — search-filters')->shot($terminal, 400);
    Terminal::type($film, $terminal, [], $search, 'onedrop exec -- php artisan test --filter=Search', [
        Terminal::text('✓', 'g').' This worktree\'s copy is awake.',
        '',
        '   '.Terminal::text(' PASS ', 'g').' Tests\Feature\SearchFiltersTest',
        '  '.Terminal::text('✓', 'g').' it filters campaigns by channel                         '.Terminal::text('0.18s', 'd'),
        '  '.Terminal::text('✓', 'g').' it filters by date range                                '.Terminal::text('0.07s', 'd'),
        '  '.Terminal::text('✓', 'g').' it keeps the filters in the address                     '.Terminal::text('0.05s', 'd'),
        '',
        '  '.Terminal::text('Tests:', 'd').'    '.Terminal::text('3 passed', 'g').' (11 assertions)',
        '  '.Terminal::text('Duration:', 'd').' 0.41s',
    ], 4000);

    // 5. The project's board in OneDrop: each worktree a task, then the fix's own page.
    $page = visit(orgPath());
    $page->script("localStorage.setItem('onedrop.desktop-app-offer-dismissed', '1'); localStorage.setItem('onedrop.files-open', 'false');");
    $page = $page->resize(1440, 810)->navigate("/projects/{$project->id}/board")->assertSee('fix-shares-report')->assertSee("fix-shares-report on {$computer}");
    $page->wait(1);
    $film->scene('Your team sees every one', 'Board')->shot($page, 2600);
    $film->standIns = [$host => 'preview-'.$tasks['fix-shares-report']->sandbox()->sole()->id.'.'.FILM_GATEWAY, '/film-app/platform' => ''];
    $film->click($page, '[data-test="board-column-in_progress"] [data-test="board-card-open"]', 4200, function ($page) {
        $page->script("document.querySelector('[data-test=\"board-column-in_progress\"] [data-test=\"board-card-open\"]').click()");
        // Its preview loads before it's pictured.
        $page->assertVisible('@worktree-bar')->wait(2.5);
    });
    // Its code changes in the worktree, so there's nothing to start here (WT-009).
    $page->assertSeeIn('@worktree-sync', 'Up to date')->assertMissing('@task-start');
    $film->standIns = [];

    // 6. The address on a teammate's phone.
    $phone = visit('/film-app/platform')->on()->iPhone15()->assertSee('Shares report');
    $film->scene('Send the link. Get a review.', 'Share', 'phone', parse_url($address, PHP_URL_HOST))->shot($phone, 5200);

    $film->save();
})->group('VIDEO-001', 'RECIPE-010');
