<?php

use App\Enums\BuildMode;
use App\Enums\MessageRole;
use App\Jobs\AppendAgentEvent;
use App\Models\AgentConnection;
use App\Models\Message;
use App\Models\Project;
use App\Models\User;
use App\Sandbox\Agents\AgentRunner;
use App\Sandbox\Agents\AgentStream;
use App\Sandbox\Agents\Conversation;
use App\Sandbox\Gateway;
use App\Sandbox\GitRemote;
use App\Sandbox\Publishing\FakePublisher;
use App\Sandbox\Publishing\Publisher;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\Scenarios\Cookbook;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Tests\Browser\Videos\Film;

/*
 * The second recipe's video (RECIPE-003, VIDEO-001), for someone who found an app on GitHub and wants their own.
 *
 * Storyboard. One idea: start from an app someone already built, make it yours in plain words, and host it anywhere.
 *   1. "Found an open-source app you like? Start from it."   Something that exists, type the owner, pick the repository.
 *   2. "Say what you'd change, in plain words"               Type the changes and send them.
 *   3. "The AI makes it yours"                                The agent reads the app, edits it, builds it; Nana's Kitchen appears.
 *   4. "Host it where you like"                               Publish, Hosting, Vercel: live at its vercel.app address.
 *   5. "Your own copy, live for everyone"                     The live app on a phone.
 *
 * The chat is the `cookbook` scenario's (FIXTURE-001), played as it would stream. The repository is a stand-in:
 * GitHub's suggestions are faked and FilmGitRemote brings nothing in. `composer videos:record` runs this;
 * `composer videos:render make-an-open-source-app-yours` makes the video.
 */

beforeEach(function () {
    config([
        'sandbox.task_copies' => false,
        'services.github_app.private_key' => null,
        'hosting.providers.fly' => ['enabled' => true, 'api_token' => 'fly-token', 'org_slug' => 'personal', 'region' => 'iad', 'base_image' => 'ghcr.io/onedrop-io/onedrop-sandbox:latest', 'memory_mb' => 1024, 'volume_gb' => 1],
        'hosting.providers.cloudflare' => ['enabled' => true, 'account_id' => 'acct', 'api_token' => 'cf-token'],
        'hosting.providers.vercel' => ['enabled' => true, 'api_token' => 'vercel-token', 'team_id' => null],
    ]);

    // A Vite front end, which Vercel serves as it is.
    $sandboxes = hostingSandbox();
    $sandboxes->manifest = ['static' => 'dist', 'services' => [], 'data' => [], 'sqlite' => [], 'storage' => false, 'vercel' => null];
    $sandboxes->packed = 'static 2048';
    $sandboxes->packedFiles = ['index.html' => '<h1>Nana\'s Kitchen</h1>'];

    // The agent's run is played by the test, from the scenario, at the video's pace.
    app()->instance(AgentRunner::class, new class implements AgentRunner
    {
        public function start(Project $project, Message $message): void {}

        public function stop(Conversation $conversation): void {}
    });
    app()->bind(GitRemote::class, FilmGitRemote::class);
    app()->instance(Publisher::class, new FakePublisher);
    app()->bind(Gateway::class, fn () => new Gateway(null));
    Route::get('/film-app/cookbook', fn () => file_get_contents(__DIR__.'/fixtures/nanas-kitchen.html'));

    // The owner's repositories, as GitHub suggests them while their name is typed (PRJ-009).
    $repository = fn (string $name, int $daysAgo) => [
        'full_name' => "opencook/{$name}", 'private' => false, 'size' => 900,
        'html_url' => "https://github.com/opencook/{$name}", 'pushed_at' => now()->subDays($daysAgo)->toIso8601String(),
    ];
    // Vercel names the live address after the project (HostedServices::name).
    Http::fake([
        'api.github.com/users/opencook/repos*' => Http::response([$repository('cookbook', 2), $repository('meal-planner', 9), $repository('pantry', 30)]),
        'api.github.com/search/repositories*' => Http::response(['items' => []]),
        'api.vercel.com/v13/deployments/*' => fn () => Http::response([
            'id' => 'dpl_1', 'readyState' => 'READY', 'aliasAssigned' => true, 'alias' => [$GLOBALS['filmAlias'] ?? 'cookbook.vercel.app'],
        ]),
    ]);
    fakeHostingProviders();
    fakeVercel();

    $this->seed(DatabaseSeeder::class);
    $this->dev = User::where('email', 'dev@example.com')->sole();
    $this->dev->update(['build_mode' => BuildMode::Advanced]);
    AgentConnection::factory()->for($this->dev)->create();
    $this->actingAs($this->dev);
});

test('make an open-source app yours, and host it where you like', function () {
    $film = new Film('make-an-open-source-app-yours', 'Make an open-source app yours', 'and host it where you like');
    $film->audience = 'no code needed';
    $film->texts = ['sent' => 'Made Nana’s recipes into an app! Print any of them from here:', 'reply' => 'The apple cake! Printing it now for Sunday.'];
    $page = visit(orgPath());
    // Not what the video is about: the desktop app's offer, and the Files panel beside the preview.
    $page->script("localStorage.setItem('onedrop.desktop-app-offer-dismissed', '1'); localStorage.setItem('onedrop.files-open', 'false');");
    $page = $page->resize(1440, 810)->navigate(orgPath())->assertVisible('@way-existing');

    $film->scene('Found an open-source app you like? Start from it.', 'Pick')
        ->shot($page, 1000)
        ->click($page, '@way-existing', 1000, fn ($page) => $page->click('@way-existing')->assertVisible('@repository-input'))
        ->type($page, '@repository-input', 'opencook', hold: 300);
    $page->assertSeeIn('@repository-options', 'opencook/cookbook');
    $film->shot($page, 1100)
        ->click($page, '[data-test="repository-options"] li:first-child button', 900, fn ($page) => $page->click('opencook/cookbook')
            ->assertValue('@repository-input', Cookbook::REPOSITORY));

    $film->scene('Say what you\'d change, in plain words', 'Describe')
        ->type($page, '#composer-prompt', Cookbook::PROMPT)
        ->click($page, '@composer-send', 800, fn ($page) => $page->click('@composer-send')->assertPathBeginsWith('/projects/'));

    $project = $this->dev->projects()->latest('id')->firstOrFail();
    expect($project->name)->toBe('Cookbook')
        ->and($project->git_remote_url)->toBe('https://github.com/'.Cookbook::REPOSITORY.'.git');
    $GLOBALS['filmAlias'] = "cookbook-{$project->id}-k7m2.vercel.app";
    $conversation = $project;
    $film->standIns = [parse_url(url('/'), PHP_URL_HOST).':'.parse_url(url('/'), PHP_URL_PORT) => "preview-{$project->id}.onedrop.dev", '/film-app/cookbook' => ''];
    $page->navigate("/projects/{$project->id}")->assertSee(Cookbook::PROMPT);

    $film->scene('The AI makes it yours', 'Change')->shot($page, 1000);

    foreach (Cookbook::firstRun() as [$role, $content, $meta, $detail]) {
        if ($role === MessageRole::Assistant) {
            // The reply streams in, a few words at a time, before it's saved.
            $project->sandbox->update(['preview_url' => url('/film-app/cookbook')]);

            foreach (str_split($content, 48) as $piece) {
                app(AgentStream::class)->append($conversation, 'reply', 'text', $piece);
                $page->wait(1.1);
                $film->shot($page, 240);
            }

            AppendAgentEvent::dispatchSync($conversation, $role, $content, finished: true);
            $page->wait(1.2);
            $film->shot($page, 2600);

            continue;
        }

        $conversation->messages()->create(['role' => $role, 'content' => $content, 'meta' => $meta, 'detail' => $detail]);
        $page->wait(1.2);
        $film->shot($page, 1000);
    }

    $film->scene('Host it where you like', 'Host')
        ->shot($page, 500)
        ->click($page, '@publish-button', 1100, fn ($page) => $page->click('@publish-button')->assertVisible('@publish-panel'))
        ->click($page, 'label:has([data-test="target-hosting"])', 1300, fn ($page) => $page->click('label:has([data-test="target-hosting"])')
            ->assertSeeIn('@publish-panel', 'Host on'))
        ->click($page, 'label:has([data-test="platform-vercel"])', 900, fn ($page) => $page->click('label:has([data-test="platform-vercel"])'))
        ->click($page, '@publish-submit', 3000, fn ($page) => $page->click('@publish-submit')->assertSeeIn('@published-url', 'vercel.app'));

    $published = $project->fresh()->published_url;
    expect($published)->toBe("https://cookbook-{$project->id}-k7m2.vercel.app")
        ->and($project->fresh()->hosting_platform)->toBe('vercel');

    $phone = visit('/film-app/cookbook')->on()->iPhone15()->assertSee('Nana\'s Kitchen');
    $film->scene('Your own copy, live for everyone', 'Share', 'phone', parse_url($published, PHP_URL_HOST))
        ->shot($phone, 5600);

    $film->save();
})->group('VIDEO-001', 'RECIPE-003');

/**
 * The repository as the video shows it: found on GitHub and brought in at once, without fetching anything.
 */
class FilmGitRemote extends GitRemote
{
    public function defaultBranch(string $url): ?string
    {
        return 'main';
    }

    public function pullStep(Project $project, ?string $branch = null, ?string $doneUrl = null): bool
    {
        return true;
    }
}
