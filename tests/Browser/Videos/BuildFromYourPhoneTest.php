<?php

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
use App\Sandbox\Providers\FakeSandboxProvider;
use App\Sandbox\Publishing\DomainPublisher;
use App\Sandbox\SandboxProvider;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\Scenarios\PickupSoccer;
use Illuminate\Support\Facades\Route;
use Tests\Browser\Videos\Film;

/*
 * The phone recipe's video (RECIPE-009, VIDEO-001): an app described, built, tried and published on a phone.
 *
 * Storyboard. One idea: your phone is enough; no laptop needed.
 *   1. "Got an idea? Your phone is enough."   OneDrop on a phone: type the pickup-soccer idea and send it.
 *   2. "Watch it build, right there"          The agent thinks, edits, tests and replies in the Chat tab.
 *   3. "Try it with a tap"                    The Preview tab: the app, at a phone's size.
 *   4. "Publish it from your pocket"          Publish, public: it gets its own link.
 *   5. "Send the link to the group"           The live app on a teammate's phone, with the messages.
 *
 * Every scene but the last is the real app at a phone's size (LAYOUT-006, LAYOUT-007), with taps instead of a
 * cursor. The chat is the `soccer` scenario's (FIXTURE-001), played as it would stream. `composer videos:record` runs
 * this; `composer videos:render build-it-from-your-phone` makes the video.
 */

beforeEach(function () {
    config(['sandbox.task_copies' => false]);
    app()->instance(SandboxProvider::class, new FakeSandboxProvider);

    // The agent's run is played by the test, from the scenario, at the video's pace.
    app()->instance(AgentRunner::class, new class implements AgentRunner
    {
        public function start(Project $project, Message $message): void {}

        public function stop(Conversation $conversation): void {}
    });

    // The preview shows the stand-in app directly; publishing goes to the hosted install's domain for apps.
    app()->bind(Gateway::class, fn () => new Gateway(null));
    app()->bind(DomainPublisher::class, fn () => new DomainPublisher(new Gateway('onedrop.dev')));
    Route::get('/film-app/pickup-soccer', fn () => file_get_contents(__DIR__.'/fixtures/pickup-soccer.html'));

    $this->seed(DatabaseSeeder::class);
    $this->dev = User::where('email', 'dev@example.com')->sole();
    AgentConnection::factory()->for($this->dev)->create();
    $this->actingAs($this->dev);
});

test('build it from your phone', function () {
    $film = new Film('build-it-from-your-phone', 'Build it from your phone', 'no laptop needed');
    $film->texts = ['sent' => 'Saturday soccer is on! Tap I’m in so we can pick teams:', 'reply' => 'In! Put me on Blue 💙'];

    $page = visit(orgPath())->on()->iPhone15();
    // Not what the video is about: the desktop app's offer.
    $page->script("localStorage.setItem('onedrop.desktop-app-offer-dismissed', '1'); localStorage.setItem('onedrop.files-open', 'false');");
    $page = $page->navigate(orgPath())->assertSee('what are we working on today?')->wait(1);

    $film->scene('Got an idea? Your phone is enough.', 'Describe', 'mobile')
        ->shot($page, 1200)
        ->type($page, '#composer-prompt', PickupSoccer::PROMPT)
        // Templates like it are suggested; it's sent as typed.
        ->click($page, '@already-built-dismiss', 700, fn ($page) => $page->click('@already-built-dismiss')->assertMissing('@already-built'))
        ->click($page, '@composer-send', 800, fn ($page) => $page->click('@composer-send')->assertPathBeginsWith('/projects/'));

    $project = $this->dev->projects()->latest('id')->firstOrFail();
    $project->update(['name' => 'Pickup Soccer']);
    $film->standIns = [parse_url(url('/'), PHP_URL_HOST).':'.parse_url(url('/'), PHP_URL_PORT) => "preview-{$project->id}.onedrop.dev", '/film-app/pickup-soccer' => ''];
    $page->navigate("/projects/{$project->id}")->assertSee(PickupSoccer::PROMPT)->assertVisible('@mobile-tab-bar');

    $film->scene('Watch it build, right there', 'Build', 'mobile')->shot($page, 1200);

    foreach (PickupSoccer::firstRun() as [$role, $content, $meta, $detail]) {
        if ($role === MessageRole::Assistant) {
            // The reply streams in, a few words at a time, before it's saved.
            $project->sandbox->update(['preview_url' => url('/film-app/pickup-soccer')]);

            foreach (str_split($content, 48) as $piece) {
                app(AgentStream::class)->append($project, 'reply', 'text', $piece);
                $page->wait(1.1);
                $film->shot($page, 260);
            }

            AppendAgentEvent::dispatchSync($project, $role, $content, finished: true);
            $page->wait(1.2);
            $film->shot($page, 2400);

            continue;
        }

        $project->messages()->create(['role' => $role, 'content' => $content, 'meta' => $meta, 'detail' => $detail]);
        $page->wait(1.2);
        $film->shot($page, 1000);
    }

    $film->scene('Try it with a tap', 'Try', 'mobile')
        ->shot($page, 700)
        ->click($page, '@mobile-bar-preview', 4200, fn ($page) => $page->click('@mobile-bar-preview')
            ->assertAttribute('@mobile-bar-preview', 'aria-selected', 'true')
            ->wait(2));

    $film->scene('Publish it from your pocket', 'Publish', 'mobile')
        ->shot($page, 600)
        ->click($page, '@publish-button', 1300, fn ($page) => $page->click('@publish-button')->assertSee('Who can open it'))
        ->click($page, 'label:has([data-test="visibility-public"])', 900, fn ($page) => $page->click('Anyone on the internet with the URL'))
        ->click($page, '@publish-submit', 3200, fn ($page) => $page->click('@publish-submit')->assertSeeIn('@published-url', 'onedrop.dev'));

    $published = $project->fresh()->published_url;
    expect($published)->toBe("https://pickup-soccer-{$project->id}.onedrop.dev");

    $phone = visit('/film-app/pickup-soccer')->on()->iPhone15()->assertSee('Pickup Soccer');
    $film->scene('Send the link to the group', 'Share', 'phone', parse_url($published, PHP_URL_HOST))
        ->shot($phone, 5600);

    $film->save();
})->group('VIDEO-001', 'RECIPE-009');
