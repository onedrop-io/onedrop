<?php

use App\Models\AgentConnection;
use App\Models\Message;
use App\Models\Project;
use App\Models\User;
use App\Sandbox\Agents\AgentRunner;
use App\Sandbox\Agents\Conversation;
use App\Sandbox\Gateway;
use App\Sandbox\Publishing\FakePublisher;
use App\Sandbox\Publishing\Publisher;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\Scenarios\DogGroomer;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Tests\Browser\Videos\Film;

/*
 * The fifth recipe's video (RECIPE-006, VIDEO-001), for a team that wants its apps on its own accounts.
 *
 * Storyboard. One idea: connect your accounts once, then one click puts every part of an app where it fits.
 *   1. "Connect your team's accounts, once"          Fly.io, Cloudflare and Neon are connected; connect Upstash too.
 *   2. "Your app has a few parts"                    Pawprint: bookings, dog photos, reminders, in the preview.
 *   3. "Click Publish. That's it."                   Publish, Hosting, Publish: live at its address.
 *   4. "Each part lands where it fits, hooked up"    Manage hosting: the app, its database, reminders and photos,
 *                                                    each at its provider, each in your account.
 *   5. "Live, on your own accounts"                  The live app on a phone.
 *
 * The app and its chat are the `groomer` scenario's (FIXTURE-001). The deploy is the real one, against the faked
 * providers (fakeHostingProviders()) and sandbox (hostingSandbox()). `composer videos:record` runs this;
 * `composer videos:render your-apps-on-your-own-accounts` makes the video.
 */

beforeEach(function () {
    // Nothing of the install's: the organization's own accounts are all there is.
    config([
        'hosting.providers.fly' => ['enabled' => false, 'api_token' => null, 'org_slug' => null, 'region' => 'iad', 'base_image' => 'ghcr.io/onedrop-io/onedrop-sandbox:latest', 'memory_mb' => 1024, 'volume_gb' => 1],
        'hosting.providers.cloudflare' => ['enabled' => false, 'account_id' => null, 'api_token' => null],
        'hosting.providers.neon' => ['enabled' => false, 'api_key' => null, 'region' => 'aws-us-east-1'],
        'hosting.providers.upstash' => ['enabled' => false, 'email' => null, 'api_key' => null, 'region' => 'us-east-1'],
        'hosting.providers.vercel' => ['enabled' => false, 'api_token' => null, 'team_id' => null],
        'sandbox.snapshot_disk' => 'releases',
        'filesystems.disks.releases' => ['driver' => 's3'],
    ]);
    Storage::fake('releases', ['serve' => true]);
    Storage::disk('releases')->buildTemporaryUploadUrlsUsing(fn (string $path) => ['url' => "https://bucket.test/{$path}?signed", 'headers' => ['Content-Type' => 'application/gzip']]);
    Storage::disk('releases')->buildTemporaryUrlsUsing(fn (string $path) => "https://bucket.test/{$path}?read");

    // A Laravel app with a server, its bookings in Postgres, reminders queued on Redis and photos in S3 storage.
    $sandboxes = hostingSandbox();
    $sandboxes->manifest = ['static' => null, 'services' => ['postgres', 'redis', 's3'], 'data' => [], 'sqlite' => [], 'storage' => false];
    $sandboxes->packed = "release 2097152\npostgres 4096";

    app()->instance(AgentRunner::class, new class implements AgentRunner
    {
        public function start(Project $project, Message $message): void {}

        public function stop(Conversation $conversation): void {}
    });
    app()->instance(Publisher::class, new FakePublisher);
    app()->bind(Gateway::class, fn () => new Gateway(null));
    Route::get('/film-app/pawprint', fn () => file_get_contents(__DIR__.'/fixtures/pawprint.html'));
    fakeHostingProviders();

    $this->seed(DatabaseSeeder::class);
    $this->dev = User::where('email', 'dev@example.com')->sole();
    AgentConnection::factory()->for($this->dev)->create();
    $this->actingAs($this->dev);

    $this->dev->currentOrganization()->forceFill(['hosting_accounts' => [
        'fly' => ['api_token' => 'fo1_team-token', 'org_slug' => 'pawprint', 'region' => 'iad'],
        'cloudflare' => ['account_id' => '3f9a2c7e1b4d4a8e9c0f1a2b3c4d5e6f', 'api_token' => 'cf-team-token'],
        'neon' => ['api_key' => 'neon-team-key', 'region' => 'aws-us-east-1'],
    ]])->save();
});

test('your apps on your own accounts', function () {
    $film = new Film('your-apps-on-your-own-accounts', 'Your apps, on your own accounts', 'one click, every part in its place');
    $film->audience = 'for teams';
    $film->texts = ['sent' => 'Bookings are open! Grab a slot for your pup:', 'reply' => 'Booked Biscuit for Thursday at 9 🐾'];

    $project = (new DogGroomer)->load($this->dev);
    $project->sandbox->update(['preview_url' => url('/film-app/pawprint')]);
    $host = parse_url(url('/'), PHP_URL_HOST).':'.parse_url(url('/'), PHP_URL_PORT);

    $page = visit(orgPath());
    // Not what the video is about: the desktop app's offer, and the Files panel beside the preview.
    $page->script("localStorage.setItem('onedrop.desktop-app-offer-dismissed', '1'); localStorage.setItem('onedrop.files-open', 'false');");
    $page = $page->resize(1440, 810)->navigate(orgPath('/settings/hosting'))->assertSeeIn('@organization-hosting-neon', 'Connected');

    $film->scene('Connect your team\'s accounts, once', 'Connect')
        ->shot($page, 1800)
        ->click($page, '@organization-hosting-upstash-open', 900, fn ($page) => $page->click('@organization-hosting-upstash-open')->assertVisible('#hosting-upstash-email'))
        ->type($page, '#hosting-upstash-email', 'hello@pawprint.dog', hold: 200)
        ->type($page, '#hosting-upstash-api_key', 'up-team-key-7f3a9c', hold: 300)
        ->click($page, '@organization-hosting-upstash-save', 2200, fn ($page) => $page->click('@organization-hosting-upstash-save')
            ->assertSeeIn('@organization-hosting-upstash', 'Connected'));

    $film->standIns = [$host => "preview-{$project->id}.onedrop.dev", '/film-app/pawprint' => ''];
    $page->navigate("/projects/{$project->id}")->assertSee('Pawprint is ready')->wait(1.5);
    $film->scene('Your app has a few parts', 'Build')->shot($page, 3600);

    $film->scene('Click Publish. That\'s it.', 'Publish')
        ->shot($page, 400)
        ->click($page, '@publish-button', 1100, fn ($page) => $page->click('@publish-button')->assertVisible('@publish-panel'))
        ->click($page, 'label:has([data-test="target-hosting"])', 1200, fn ($page) => $page->click('label:has([data-test="target-hosting"])'))
        ->click($page, '@publish-submit', 2600, fn ($page) => $page->click('@publish-submit')->assertSeeIn('@published-url', 'fly.dev'));

    $project->refresh();
    $services = $project->hostedServices()->get();
    expect($project->publish_status->value)->toBe('live')
        ->and($services->pluck('provider', 'kind.value')->all())->toEqualCanonicalizing(['app' => 'fly', 'postgres' => 'neon', 'redis' => 'upstash', 'bucket' => 'cloudflare'])
        ->and($services->pluck('owner')->unique()->all())->toBe(['organization']);

    $film->scene('Each part lands where it fits, already hooked up', 'Wire')
        ->click($page, '@manage-hosting', 1000, fn ($page) => $page->click('@manage-hosting')->assertVisible('@hosted-services'));
    $page->script("document.querySelector('[data-test=hosted-services]').scrollIntoView({ block: 'center' })");
    $page->assertSeeIn('@hosted-services', 'Upstash, your account');
    $film->shot($page, 4200);

    $published = $project->published_url;
    $phone = visit('/film-app/pawprint')->on()->iPhone15()->assertSee('Pawprint Grooming');
    $film->scene('Live, on your own accounts', 'Live', 'phone', parse_url($published, PHP_URL_HOST))
        ->shot($phone, 5200);

    $film->save();
})->group('VIDEO-001', 'RECIPE-006');
