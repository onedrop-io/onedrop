<?php

use App\Enums\SandboxStatus;
use App\Jobs\ConfirmPublication;
use App\Models\AgentConnection;
use App\Models\User;
use App\Sandbox\ExecResult;
use App\Sandbox\Gateway;
use App\Sandbox\Providers\FakeSandboxProvider;
use App\Sandbox\Publishing\Publishers;
use App\Sandbox\SandboxProvider;
use App\Sandbox\SandboxTools;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\Scenarios\DeskBooking;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Tests\Browser\Videos\Film;

/*
 * The sixth recipe's video (RECIPE-007, VIDEO-001): a project on your own computer, published through Tailscale.
 *
 * Storyboard. One idea: it already runs on your computer, so share it from there; no hosting.
 *   1. "It already runs on your computer"          The desktop app's window: Desk Booking, its chat and preview.
 *   2. "Publish it through Tailscale"              Publish, Tailscale, Private, Publish: Approve in Tailscale.
 *   3. "Approve it once. It's live."               Approved: live at its ts.net address.
 *   4. "Your team opens it. No hosting needed."    The app on a teammate's phone, at that address.
 *
 * The project is the `desks` scenario's (FIXTURE-001), put on this computer as Run it on this computer would leave it
 * (DESK-010). Publishing is the real one (SandboxTailscalePublisher, DESK-012) against a fake sandbox that answers the
 * tailnet script as Tailscale would; checking on it (ConfirmPublication) is run by the test, once waiting for the
 * approval and once approved. Tailscale's own approval page isn't shown: it's another company's product.
 * `composer videos:record` runs this; `composer videos:render share-it-from-your-computer` makes the video.
 */

beforeEach(function () {
    config(['sandbox.gateway_secret' => 'film-secret', 'sandbox.gateway_domain' => 'onedrop.dev']);
    Queue::fake([ConfirmPublication::class]);

    // What the tailnet script says: waiting for the approval until $GLOBALS['filmApproved'].
    $provider = new FakeSandboxProvider;
    $provider->execUsing = function (array $command, array $env) {
        if (isset($env['ONEDROP_TOOL_PATHS'])) {
            return new ExecResult(0, collect(app(SandboxTools::class)->expected())->map(fn ($hash, $path) => "{$hash}  {$path}")->implode("\n"));
        }

        if (($command[0] ?? null) === SandboxTools::PATH.'/tailnet' && ($command[1] ?? null) === 'status') {
            return new ExecResult(0, json_encode(($GLOBALS['filmApproved'] ?? false)
                ? ['BackendState' => 'Running', 'Self' => ['DNSName' => $GLOBALS['filmTailnetName'].'.', 'Capabilities' => ['https', 'funnel']]]
                : ['BackendState' => 'NeedsLogin', 'AuthURL' => 'https://login.tailscale.com/a/7f3c21d9e4b8']));
        }

        return new ExecResult(0, '');
    };
    app()->instance(SandboxProvider::class, $provider);
    app()->bind(Gateway::class, fn () => new Gateway(null));
    Route::get('/film-app/desk-booking', fn () => file_get_contents(__DIR__.'/fixtures/desk-booking.html'));

    $this->seed(DatabaseSeeder::class);
    $this->dev = User::where('email', 'dev@example.com')->sole();
    AgentConnection::factory()->for($this->dev)->create();
    $this->actingAs($this->dev);
});

test('share it from your computer', function () {
    $film = new Film('share-it-from-your-computer', 'Share it from your computer', 'no hosting needed');
    $film->audience = 'for developers';
    $film->texts = ['sent' => 'Desk booking is up. Grab your desk for tomorrow:', 'reply' => 'Got A4 by the window. So easy!'];

    // On this computer, as Run it on this computer leaves it (DESK-010).
    $project = (new DeskBooking)->load($this->dev);
    $computer = $this->dev->createToken('MacBook Pro', ['desktop'])->accessToken->getKey();
    $project->update(['device_id' => $computer]);
    $project->sandbox->update(['provider' => 'device', 'status' => SandboxStatus::Running, 'external_id' => "{$computer}:onedrop-project-{$project->id}-main", 'preview_url' => url('/film-app/desk-booking')]);
    $GLOBALS['filmTailnetName'] = "{$project->publishHostname()}.tail4f2a9c.ts.net";
    $film->standIns = [parse_url(url('/'), PHP_URL_HOST).':'.parse_url(url('/'), PHP_URL_PORT) => "preview-{$project->id}.onedrop.dev", '/film-app/desk-booking' => ''];

    $page = visit(orgPath());
    $page->script("localStorage.setItem('onedrop.desktop-app-offer-dismissed', '1'); localStorage.setItem('onedrop.files-open', 'false');");
    $page = $page->resize(1440, 810)->navigate("/projects/{$project->id}")->assertSee('Desk Booking')->wait(1.5);

    $film->scene('It already runs on your computer', 'Run', 'app', 'OneDrop')->shot($page, 5500);

    $film->scene('Publish it through Tailscale', 'Publish', 'app', 'OneDrop')
        ->click($page, '@publish-button', 1100, fn ($page) => $page->click('@publish-button')->assertVisible('@publish-panel'))
        ->click($page, 'label:has([data-test="visibility-private"])', 1100, fn ($page) => $page->click('label:has([data-test="visibility-private"])')->assertSeeIn('@publish-panel', 'tailnet'))
        ->click($page, '@publish-submit', 900, fn ($page) => $page->click('@publish-submit'));

    // Checked on once: it waits for the approval, with the sign-in link.
    (new ConfirmPublication($project))->handle(app(Publishers::class));
    expect($project->fresh()->publish_login_url)->toBe('https://login.tailscale.com/a/7f3c21d9e4b8');
    $page->assertVisible('@publish-login');
    $film->shot($page, 5500);

    // Approved in Tailscale: checked on again, it's live.
    $GLOBALS['filmApproved'] = true;
    (new ConfirmPublication($project))->handle(app(Publishers::class));
    $published = $project->fresh()->published_url;
    expect($published)->toBe("https://{$GLOBALS['filmTailnetName']}");
    $page->assertSeeIn('@published-url', 'ts.net');
    $film->scene('Approve it once. It\'s live.', 'Live', 'app', 'OneDrop')->shot($page, 6500);

    $phone = visit('/film-app/desk-booking')->on()->iPhone15()->assertSee('Desk Booking');
    $film->scene('Your team opens it. No hosting needed.', 'Share', 'phone', parse_url($published, PHP_URL_HOST))
        ->shot($phone, 9000);

    $film->save();
})->group('VIDEO-001', 'RECIPE-007');
