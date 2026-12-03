<?php

use App\Enums\MessageRole;
use App\Jobs\AppendAgentEvent;
use App\Models\Message;
use App\Models\Project;
use App\Models\User;
use App\Sandbox\Agents\AgentRunner;
use App\Sandbox\Agents\AgentStream;
use App\Sandbox\Agents\Conversation;
use App\Sandbox\ExecResult;
use App\Sandbox\Gateway;
use App\Sandbox\Providers\FakeSandboxProvider;
use App\Sandbox\Publishing\DomainPublisher;
use App\Sandbox\SandboxProvider;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\Scenarios\PotluckSignup;
use Illuminate\Support\Facades\Route;
use Tests\Browser\Videos\Film;

/*
 * The first recipe's video (RECIPE-002, VIDEO-001), for someone who has never coded.
 *
 * Storyboard. One idea: the Claude or ChatGPT plan you already pay for can make a real app you can share today.
 *   1. "Already pay for Claude or ChatGPT? Use it here."   Pick Claude, use your subscription.
 *   2. "Say what you want, in plain words"                  Type the potluck idea and send it.
 *   3. "Watch your app build itself"                        The agent thinks, edits, tests, replies; the app appears.
 *   4. "Put it online with one click"                       Publish, public: it gets its own link.
 *   5. "Anyone can open it, on any phone"                   The live app on a phone.
 *
 * The chat is the `potluck` scenario's (FIXTURE-001), played as it would stream. `composer videos:record` runs this;
 * `composer videos:render first-app-with-your-ai` makes the video.
 */

beforeEach(function () {
    config(['sandbox.task_copies' => false]);

    $provider = new FakeSandboxProvider;
    $provider->execUsing = fn (array $command) => $command === ['claude', 'auth', 'status', '--json']
        ? new ExecResult(0, json_encode(['loggedIn' => true, 'authMethod' => 'claude.ai', 'email' => 'dev@example.com']))
        : new ExecResult(0, '');
    app()->instance(SandboxProvider::class, $provider);

    // The agent's run is played by the test, from the scenario, at the video's pace.
    app()->instance(AgentRunner::class, new class implements AgentRunner
    {
        public function start(Project $project, Message $message): void {}

        public function stop(Conversation $conversation): void {}
    });

    // The preview shows the stand-in app directly; publishing goes to the hosted install's domain for apps.
    app()->bind(Gateway::class, fn () => new Gateway(null));
    app()->bind(DomainPublisher::class, fn () => new DomainPublisher(new Gateway('onedrop.dev')));
    Route::get('/film-app/potluck', fn () => file_get_contents(__DIR__.'/fixtures/potluck.html'));

    $this->seed(DatabaseSeeder::class);
    $this->dev = User::where('email', 'dev@example.com')->sole();
    $this->actingAs($this->dev);
});

test('your first app, on the AI you already pay for', function () {
    $film = new Film('first-app-with-your-ai', 'Your first app', 'on the AI you already pay for');
    $film->texts = ['sent' => 'Sunday potluck! Sign up here so we don’t get five salads:', 'reply' => 'Done! Nobody had drinks, so I’m bringing lemonade.'];
    $page = visit('/onboarding/ai');
    // Not what the video is about: the desktop app's offer, and the Files panel beside the preview.
    $page->script("localStorage.setItem('onedrop.desktop-app-offer-dismissed', '1'); localStorage.setItem('onedrop.files-open', 'false');");
    $page = $page->resize(1440, 810)->navigate('/onboarding/ai')->assertSee('Which AI do you use?');

    $film->scene('Already pay for Claude or ChatGPT? Use it here.', 'Connect')
        ->shot($page, 1400)
        ->click($page, '@choose-claude', 1600, fn ($page) => $page->click('@choose-claude')->assertSee('Connect Claude'))
        ->click($page, '@use-claude-subscription', 1800, fn ($page) => $page->click('@use-claude-subscription')
            ->assertSee('Dev, what are we working on today?'));

    $film->scene('Say what you want, in plain words', 'Describe')
        ->shot($page, 900)
        ->type($page, '#composer-prompt', PotluckSignup::PROMPT)
        ->click($page, '@composer-send', 800, fn ($page) => $page->click('@composer-send')->assertPathBeginsWith('/projects/'));

    $project = $this->dev->projects()->latest('id')->firstOrFail();
    $project->update(['name' => 'Potluck Sign-up']);
    $conversation = $project;
    $film->standIns = [parse_url(url('/'), PHP_URL_HOST).':'.parse_url(url('/'), PHP_URL_PORT) => "preview-{$project->id}.onedrop.dev", '/film-app/potluck' => ''];
    $page->navigate("/projects/{$project->id}")->assertSee(PotluckSignup::PROMPT);

    $film->scene('Watch your app build itself', 'Build')->shot($page, 1200);

    foreach (PotluckSignup::firstRun() as [$role, $content, $meta, $detail]) {
        if ($role === MessageRole::Assistant) {
            // The reply streams in, a few words at a time, before it's saved.
            $project->sandbox->update(['preview_url' => url('/film-app/potluck')]);

            foreach (str_split($content, 48) as $piece) {
                app(AgentStream::class)->append($conversation, 'reply', 'text', $piece);
                $page->wait(1.1);
                $film->shot($page, 260);
            }

            AppendAgentEvent::dispatchSync($conversation, $role, $content, finished: true);
            $page->wait(1.2);
            $film->shot($page, 2600);

            continue;
        }

        $conversation->messages()->create(['role' => $role, 'content' => $content, 'meta' => $meta, 'detail' => $detail]);
        $page->wait(1.2);
        $film->shot($page, 1100);
    }

    $film->scene('Put it online with one click', 'Publish')
        ->shot($page, 600)
        ->click($page, '@publish-button', 1300, fn ($page) => $page->click('@publish-button')->assertSee('Who can open it'))
        ->click($page, 'label:has([data-test="visibility-public"])', 900, fn ($page) => $page->click('Anyone on the internet with the URL'))
        ->click($page, '@publish-submit', 3200, fn ($page) => $page->click('@publish-submit')->assertSeeIn('@published-url', 'onedrop.dev'));

    $published = $project->fresh()->published_url;
    expect($published)->toBe("https://potluck-sign-up-{$project->id}.onedrop.dev");

    $phone = visit('/film-app/potluck')->on()->iPhone15()->assertSee('Sunday Potluck');
    $film->scene('Send the link. It opens on any phone.', 'Share', 'phone', parse_url($published, PHP_URL_HOST))
        ->shot($phone, 5600);

    $film->save();
})->group('VIDEO-001', 'RECIPE-002');
