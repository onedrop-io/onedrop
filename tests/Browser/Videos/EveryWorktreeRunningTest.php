<?php

use App\Models\Task;
use App\Models\User;
use App\Sandbox\Gateway;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\Scenarios\LinkedWorktrees;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\Browser\Videos\Film;
use Tests\Browser\Videos\Terminal;

/*
 * The `onedrop local` recipe's video (RECIPE-011, VIDEO-001), for developers, and the first thing anyone sees of
 * OneDrop: coding agents each work in their own git worktree, and `onedrop local` runs each one's whole stack on this
 * computer, at its own address, asleep when nobody uses it. OneDrop's cloud comes in only at the end, for sharing.
 *
 * Storyboard. One idea: every worktree gets its own running app and URL, with one command.
 *   1. "Your agents each work in a worktree"        A terminal: `git worktree list`, three agents' branches.
 *   2. "One command copies the whole stack"         `onedrop local up` in one: its steps, then its address.
 *   3. "Every worktree has its own URL"             `onedrop local ls`: each worktree, running or asleep.
 *   4. "Open one, and it wakes up"                  A sleeping worktree's address: the starting page, then the app.
 *   5. "Compare them side by side"                  The fix's address, then the main checkout's, still with the bug.
 *   6. "Your agent checks its own work"             `onedrop local exec` runs the tests in the fix's stack.
 *   7. "Share it with OneDrop's cloud"              The fix on a teammate's phone, at its OneDrop address.
 *
 * `onedrop local` runs on the developer's computer with no server, so its scenes are stand-ins: the terminal shows
 * what the command prints (desktop/cli/src/local.rs, ui.rs) and the starting page is the address server's own
 * (desktop/local/src/proxy.rs, `page` and `starting`), with the steps `stacks::up` reports. The app is the platform
 * stand-in, and the last scene's address is the `worktrees` scenario's fix (FIXTURE-001) on the hosted install.
 * `composer videos:record` runs this; `composer videos:render every-worktree-running` makes the video.
 */

beforeEach(function () {
    Route::get('/film-app/platform', fn () => file_get_contents(__DIR__.'/fixtures/platform.html'));
    Route::get('/film-app/terminal', fn () => file_get_contents(__DIR__.'/fixtures/terminal.html'));
    // The address server's page while a stack starts, as proxy.rs writes it (without its reload, so it holds still).
    Route::get('/film-app/local-starting', function (Request $request) {
        $step = $request->string('step')->isNotEmpty() ? e($request->string('step')).'…' : 'Its app is starting.';
        $message = e($request->string('worktree')).' of '.e($request->string('repository'))
            .". {$step} This page reloads by itself; <code>onedrop local logs</code> in the worktree shows the app's output.";

        return '<!doctype html><meta charset=utf-8><title>Starting…</title><style>:root{color-scheme:light dark}body{margin:0;min-height:100vh;display:grid;place-items:center;font-family:ui-sans-serif,system-ui,sans-serif}main{text-align:center;max-width:36rem;padding:1rem}h1{font-size:1.1rem;margin:0 0 .5rem}p{margin:0;opacity:.7;font-size:.9rem;line-height:1.5}</style>'
            // Zoomed, so its few words read in the video.
            ."<main style=\"zoom:2.2\"><h1>Starting…</h1><p>{$message}</p></main>";
    });

    $this->seed(DatabaseSeeder::class);
    $this->dev = User::where('email', 'dev@example.com')->sole();
    $this->actingAs($this->dev);
});

/** `onedrop local`'s port (LOCAL-004). */
const LOCAL_PORT = 7400;

/**
 * A worktree's local address (desktop/local/src/stacks.rs, `address`).
 */
function localAddress(string $worktree, string $repository = 'platform'): string
{
    return "http://{$worktree}.{$repository}.localhost:".LOCAL_PORT;
}

/**
 * `onedrop local ls` for one repository (desktop/cli/src/local.rs, `ls`): its name, then each worktree's dot, name,
 * state and address.
 *
 * @param  array<string, string>  $states  worktree → running, asleep, stopped or none
 * @return list<string>
 */
function localList(string $repository, array $states): array
{
    $lines = [Terminal::text($repository, 'b')];

    foreach ($states as $worktree => $state) {
        $lines[] = '  '.Terminal::text('●', $state === 'running' ? 'g' : 'd').' '
            .Terminal::text(str_pad($worktree, 24)).' '.Terminal::text(str_pad($state, 8)).' '
            .Terminal::text(localAddress($worktree, $repository), 'u');
    }

    return $lines;
}

test('every worktree, running at its own address', function () {
    $film = new Film('every-worktree-running', 'Every worktree, running', 'its own URL, on your computer');
    $film->audience = 'for developers';
    $film->words = ['promise' => 'Every worktree, running at its own URL.', 'start' => 'Get it at onedrop.io', 'watch' => 'Watch it in a minute.'];
    $film->texts = ['sent' => 'The shares report fix is running, try it:', 'reply' => 'Totals finally match. Ship it!'];

    $host = parse_url(url('/'), PHP_URL_HOST).':'.parse_url(url('/'), PHP_URL_PORT);
    $repository = '~/code/platform';
    $root = '/Users/dev/code/platform';
    // Three agents' worktrees, each on its agent's branch.
    $worktrees = ['fix-shares-report' => 'claude/fix-shares-report', 'new-billing' => 'codex/new-billing', 'search-filters' => 'cursor/search-filters'];

    // 1. The agents' worktrees.
    $terminal = visit('/film-app/terminal')->resize(1440, 810);
    Terminal::show($terminal, [Terminal::prompt($repository, '', true)]);
    $film->scene('Your agents each work in a worktree', 'Worktrees', 'app', 'Terminal — platform')->shot($terminal, 500);

    // As git prints it: each path padded to the longest, its commit, its branch.
    $checkouts = [$root => 'main'];

    foreach ($worktrees as $folder => $branch) {
        $checkouts["{$root}/.worktrees/{$folder}"] = $branch;
    }

    $width = max(array_map('strlen', array_keys($checkouts)));
    $screen = Terminal::type($film, $terminal, [], $repository, 'git worktree list', array_map(
        fn (string $path, string $branch) => Terminal::text(str_pad($path, $width).' '.substr(sha1($branch), 0, 7).' ').Terminal::text("[{$branch}]", 'g'),
        array_keys($checkouts),
        $checkouts,
    ), 2600);

    // 2. `onedrop local up` in the fix's worktree: a copy of the main checkout's stack and data, then its address.
    $fix = "{$repository}/.worktrees/fix-shares-report";
    $film->scene('One command copies the whole stack', 'Up', 'app', 'Terminal — fix-shares-report')->shot($terminal, 300);
    $screen = [Terminal::prompt($repository, 'cd .worktrees/fix-shares-report')];
    $steps = ['Starting fix-shares-report', 'Copying the main checkout\'s dependencies and Docker data', 'Freezing the main checkout\'s stack', 'Copying the main checkout\'s other ignored files', 'Catching up the main checkout\'s Docker data', 'Starting its container'];
    $spinner = ['⠋', '⠹', '⠼', '⠦', '⠇', '⠏'];
    Terminal::type($film, $terminal, $screen, $fix, 'onedrop local up', [], 0);

    foreach ($steps as $index => $step) {
        Terminal::show($terminal, [...$screen, Terminal::prompt($fix, 'onedrop local up'), Terminal::text($spinner[$index], 'a')." {$step}…"]);
        $film->shot($terminal, $index === 0 ? 500 : 750);
    }

    $screen = [...$screen, Terminal::prompt($fix, 'onedrop local up'),
        Terminal::text('✓', 'g').' '.Terminal::text('fix-shares-report', 'b').' is at '.Terminal::text(localAddress('fix-shares-report'), 'u')];
    Terminal::show($terminal, [...$screen, Terminal::prompt($fix, '', true)]);
    $film->shot($terminal, 3000);

    // 3. Every worktree's address, whoever made it: the fix and main running, the others asleep until opened.
    $film->scene('Every worktree has its own URL', 'List', 'app', 'Terminal — fix-shares-report')->shot($terminal, 200);
    Terminal::type($film, $terminal, [...$screen, ''], $fix, 'onedrop local ls', localList('platform', [
        'main' => 'running',
        'fix-shares-report' => 'running',
        'new-billing' => 'asleep',
        'search-filters' => 'none',
    ]), 4200);

    // 4. A worktree nobody has opened yet: its address makes its stack, says which step it's on, then shows the app.
    $search = localAddress('search-filters');
    $address = parse_url($search, PHP_URL_HOST).':'.LOCAL_PORT;
    $browser = visit('/film-app/local-starting?worktree=search-filters&repository=platform&step='.urlencode('Copying the main checkout\'s dependencies and Docker data'))
        ->resize(1440, 810)->assertSee('Starting…');
    $film->scene('Open one, and it wakes up', 'Open', 'browser', $address)->shot($browser, 1500);
    $browser->navigate('/film-app/local-starting?worktree=search-filters&repository=platform&step='.urlencode('Starting its container'))->assertSee('Starting its container');
    $film->shot($browser, 1300);
    $browser->navigate('/film-app/local-starting?worktree=search-filters&repository=platform')->assertSee('Its app is starting');
    $film->shot($browser, 1100);
    $browser->navigate('/film-app/platform')->assertSee('Shares report');
    $film->shot($browser, 2600);

    // 5. The fix's own copy, then the main checkout's, which still has the bug: each worktree runs its own code and data.
    $film->scene('Compare them side by side', 'Compare', 'browser', parse_url(localAddress('fix-shares-report'), PHP_URL_HOST).':'.LOCAL_PORT)->shot($browser, 2800);
    $film->showing(parse_url(localAddress('main'), PHP_URL_HOST).':'.LOCAL_PORT);
    $browser->script(<<<'JS'
        const pill = document.querySelector('.ok');
        pill.textContent = '✗ Totals don’t match';
        pill.style.background = '#fdecea';
        pill.style.color = '#b42318';
        document.querySelector('.total .n').textContent = '49,414';
        JS);
    $browser->assertSee('Totals don’t match');
    $film->shot($browser, 2800);

    // 6. The fix's tests, run in its own stack.
    Terminal::show($terminal, [Terminal::prompt($fix, '', true)]);
    $film->scene('Your agent checks its own work', 'Test', 'app', 'Terminal — fix-shares-report')->shot($terminal, 300);
    Terminal::type($film, $terminal, [], $fix, 'onedrop local exec -- php artisan test --filter=Shares', [
        '',
        '   '.Terminal::text(' PASS ', 'g').' Tests\Feature\SharesReportTest',
        '  '.Terminal::text('✓', 'g').' it totals every channel                                 '.Terminal::text('0.21s', 'd'),
        '  '.Terminal::text('✓', 'g').' it counts a reshare once                                '.Terminal::text('0.06s', 'd'),
        '  '.Terminal::text('✓', 'g').' it matches the channels\' sum                           '.Terminal::text('0.04s', 'd'),
        '',
        '  '.Terminal::text('Tests:', 'd').'    '.Terminal::text('3 passed', 'g').' (12 assertions)',
        '  '.Terminal::text('Duration:', 'd').' 0.38s',
    ], 4000);

    // 7. Shared through OneDrop's cloud: the `worktrees` scenario's fix at the hosted install's worktree address.
    $project = (new LinkedWorktrees)->load($this->dev);
    /** @var Task $task */
    $task = $project->tasks()->where('title', 'fix-shares-report')->sole();
    $cloud = (new Gateway('onedrop.dev'))->worktreeHost($task);
    $phone = visit('/film-app/platform')->on()->iPhone15()->assertSee('Shares report');
    $film->standIns = [$host => $cloud, '/film-app/platform' => ''];
    $film->scene('Share it through OneDrop\'s cloud', 'Share', 'phone', $cloud)->shot($phone, 5000);

    $film->save();
})->group('VIDEO-001', 'RECIPE-011');
