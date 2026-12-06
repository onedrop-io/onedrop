<?php

use App\Marketing\Media;
use App\Marketing\Recipe;
use App\Marketing\Recipes;
use App\Models\User;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Inertia\Testing\AssertableInertia as Assert;

function recipeForTest(string $slug = 'test-recipe-xyz'): Recipe
{
    return new Recipe(
        slug: $slug,
        title: 'A test recipe',
        summary: 'One sentence.',
        level: 'Beginner',
        time: 'About 5 minutes',
        description: 'More words.',
        needs: ['Something'],
        steps: [['title' => 'Do it', 'body' => 'Like this.']],
    );
}

test('guests see every recipe on the Recipes page', function () {
    $slugs = array_map(fn (Recipe $recipe) => $recipe->slug, app(Recipes::class)->all());

    $this->get(route('recipes.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('recipes/index')
            ->where('auth.user', null)
            ->has('recipes', count($slugs))
            ->where('recipes.0.slug', 'every-worktree-running')
            ->where('recipes.1.slug', 'first-app-with-your-ai')
            ->where('recipes.0.level', 'Beginner'));
})->group('RECIPE-001');

test('a recipe\'s page shows its steps and what you need, with its picture as the link preview', function () {
    $recipe = app(Recipes::class)->find('first-app-with-your-ai');

    $response = $this->get(route('recipes.show', 'first-app-with-your-ai'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('recipes/show')
            ->where('recipe.title', 'Your first app, on the AI you already pay for')
            ->has('recipe.steps', 4)
            ->where('recipe.steps.3.title', 'Publish it')
            ->where('recipe.needs.0', 'A Claude Pro or Max plan, or ChatGPT Plus or Pro'))
        ->assertSee('<meta property="og:title" content="Your first app, on the AI you already pay for · OneDrop recipes">', false)
        ->assertSee('<meta property="og:description" content="'.e($recipe->summary).'">', false);

    if ($recipe->card() !== null) {
        $response->assertSee('<meta property="og:image" content="'.$recipe->card().'">', false);
    }
})->group('RECIPE-001', 'RECIPE-002');

test('the second recipe starts from an open-source app and hosts it where you like', function () {
    $this->get(route('recipes.show', 'make-an-open-source-app-yours'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('recipes/show')
            ->where('recipe.level', 'Intermediate')
            ->has('recipe.steps', 4)
            ->where('recipe.steps.3.title', 'Host it where you like')
            ->where('recipe.video', fn (?string $video) => $video === null || str_starts_with($video, config('services.marketing_media.url'))));
})->group('RECIPE-003');

test('the third recipe gives every task its own copy of the app at its own address', function () {
    $this->get(route('recipes.show', 'a-live-link-for-every-task'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('recipes/show')
            ->where('recipe.title', 'A live link for every task')
            ->has('recipe.steps', 4)
            ->where('recipe.steps.1.title', 'Start them all')
            ->where('recipe.steps.3.title', 'Ship the one you like'));
})->group('RECIPE-004');

test('the fourth recipe moves a project to your computer with the desktop app', function () {
    $this->get(route('recipes.show', 'run-it-on-your-computer'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('recipes/show')
            ->where('recipe.level', 'Advanced')
            ->has('recipe.steps', 4)
            ->where('recipe.steps.1.title', 'Run it on this computer')
            ->where('recipe.needs.1', 'Docker on your computer: Docker Desktop, OrbStack, Colima or Docker Engine'));
})->group('RECIPE-005');

test('the fifth recipe publishes an app to the team\'s own hosting accounts', function () {
    $this->get(route('recipes.show', 'your-apps-on-your-own-accounts'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('recipes/show')
            ->where('recipe.title', 'Your apps, on your own accounts')
            ->has('recipe.steps', 4)
            ->where('recipe.steps.0.title', 'Connect your accounts, once')
            ->where('recipe.steps.2.title', 'Click Publish'));
})->group('RECIPE-006');

test('logged-in users see a recipe with their account', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('recipes.show', 'first-app-with-your-ai'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('recipes/show')->where('auth.user.id', $user->id));
})->group('RECIPE-001');

test('a recipe lists its video in each language it was published in, English first, for the page\'s switcher', function () {
    $manifest = tempnam(sys_get_temp_dir(), 'published');
    $media = new Media($manifest, 'https://media.example.com');
    app()->instance(Media::class, $media);
    $recipe = recipeForTest();

    try {
        // A French version alone shows nothing: the English one is the recipe's own.
        $media->record('test-recipe-xyz-fr', ['video' => 'recipes/fr.mp4', 'poster' => 'recipes/fr.jpg', 'card' => 'recipes/fr-card.jpg']);
        expect($recipe->videos())->toBe([]);

        $media->record('test-recipe-xyz', ['video' => 'recipes/en.mp4', 'poster' => 'recipes/en.jpg', 'card' => 'recipes/en-card.jpg']);
        // Neither another recipe that starts with the same name nor a language with no button is listed.
        $media->record('test-recipe-xyz-more', ['video' => 'recipes/more.mp4', 'poster' => 'recipes/more.jpg', 'card' => 'recipes/more-card.jpg']);
        $media->record('test-recipe-xyz-zz', ['video' => 'recipes/zz.mp4', 'poster' => 'recipes/zz.jpg', 'card' => 'recipes/zz-card.jpg']);

        expect($recipe->videos())->toBe([
            ['code' => 'en', 'label' => 'English', 'flag' => '🇬🇧', 'title' => 'A test recipe', 'video' => 'https://media.example.com/recipes/en.mp4', 'poster' => 'https://media.example.com/recipes/en.jpg', 'card' => 'https://media.example.com/recipes/en-card.jpg'],
            ['code' => 'fr', 'label' => 'Français', 'flag' => '🇫🇷', 'title' => 'A test recipe', 'video' => 'https://media.example.com/recipes/fr.mp4', 'poster' => 'https://media.example.com/recipes/fr.jpg', 'card' => 'https://media.example.com/recipes/fr-card.jpg'],
        ]);
    } finally {
        File::delete($manifest);
    }
})->group('VIDEO-002');

test('the live-link recipe\'s page offers its French video, which has its own address', function () {
    $this->get(route('recipes.show', 'a-live-link-for-every-task'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('language', 'en')
            ->where('recipe.videos.0.code', 'en')
            ->where('recipe.videos.1.code', 'fr')
            ->where('recipe.videos.2.code', 'es')
            ->where('recipe.videos.3.code', 'zh')
            ->where('recipe.videos.1.video', fn (string $video) => str_contains($video, 'a-live-link-for-every-task-fr')));

    // Opens in French, with the French title and card as its link preview.
    $this->get(route('recipes.show', ['recipe' => 'a-live-link-for-every-task', 'language' => 'fr']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('recipes/show')->where('language', 'fr'))
        ->assertSee('Un lien en direct pour chaque tâche · OneDrop recipes', false)
        ->assertSee('a-live-link-for-every-task-fr-card-', false);
})->group('VIDEO-002');

test('a recipe\'s own address plays the video in the browser\'s language when it has one, English otherwise', function () {
    $opens = fn (string $slug, ?string $accept) => $this->withHeaders($accept === null ? [] : ['Accept-Language' => $accept])
        ->get(route('recipes.show', $slug))
        ->assertOk()
        ->assertHeader('Vary')
        ->viewData('page')['props']['language'];

    expect($opens('a-live-link-for-every-task', 'fr-FR,fr;q=0.9,en;q=0.8'))->toBe('fr')
        ->and($opens('a-live-link-for-every-task', 'de-DE,de;q=0.9,fr;q=0.5'))->toBe('fr')
        ->and($opens('a-live-link-for-every-task', 'en-US,en;q=0.9,fr;q=0.8'))->toBe('en')
        ->and($opens('a-live-link-for-every-task', 'de-DE'))->toBe('en')
        ->and($opens('a-live-link-for-every-task', null))->toBe('en')
        ->and($opens('first-app-with-your-ai', 'zh-CN'))->toBe('en');
})->group('VIDEO-002');

test('a recipe\'s address in a language it has no video in is not found, and /en is the recipe\'s own address', function () {
    $this->get('/recipes/a-live-link-for-every-task/de')->assertNotFound();
    $this->get('/recipes/first-app-with-your-ai/zh')->assertNotFound();
    $this->get('/recipes/a-live-link-for-every-task/en')->assertRedirect(route('recipes.show', 'a-live-link-for-every-task'));
})->group('VIDEO-002');

test('a recipe that doesn\'t exist is not found', function () {
    $this->get(route('recipes.show', 'no-such-recipe'))->assertNotFound();
})->group('RECIPE-001');

test('a recipe has no video or picture until they\'re published, then points at them in the marketing bucket', function () {
    $manifest = tempnam(sys_get_temp_dir(), 'published');
    $media = new Media($manifest, 'https://media.example.com/');
    app()->instance(Media::class, $media);
    $recipe = recipeForTest();

    expect($recipe->video())->toBeNull()
        ->and($recipe->poster())->toBeNull()
        ->and($recipe->card())->toBeNull();

    $media->record('test-recipe-xyz', ['video' => 'recipes/a-1.mp4', 'poster' => 'recipes/a-2.jpg', 'card' => 'recipes/a-card-3.jpg']);

    try {
        expect($recipe->toArray())->toMatchArray([
            'video' => 'https://media.example.com/recipes/a-1.mp4',
            'poster' => 'https://media.example.com/recipes/a-2.jpg',
        ])->and($recipe->card())->toBe('https://media.example.com/recipes/a-card-3.jpg')
            // Read again from the file, as the next request would.
            ->and((new Media($manifest, 'https://media.example.com'))->url('test-recipe-xyz', 'video'))->toBe('https://media.example.com/recipes/a-1.mp4');
    } finally {
        File::delete($manifest);
    }
})->group('RECIPE-001', 'VIDEO-001');

test('publishing uploads each rendered file under a name from its contents, and lists it', function () {
    $rendered = storage_path('app/videos/rendered');
    $manifest = tempnam(sys_get_temp_dir(), 'published');
    app()->instance(Media::class, new Media($manifest, 'https://media.example.com'));
    config(['hosting.providers.cloudflare.api_token' => 'cf-token', 'hosting.providers.cloudflare.account_id' => 'acct', 'services.marketing_media.bucket' => 'media-test']);
    Http::fake(['api.cloudflare.com/*' => Http::response(['success' => true])]);
    File::ensureDirectoryExists($rendered);
    File::put("{$rendered}/test-recipe-xyz.mp4", 'video');
    File::put("{$rendered}/test-recipe-xyz.jpg", 'poster');
    File::put("{$rendered}/test-recipe-xyz-card.jpg", 'card');

    try {
        $this->artisan('videos:publish', ['names' => ['test-recipe-xyz']])->assertSuccessful();

        $hash = substr(hash('sha256', 'video'), 0, 10);
        expect(json_decode(File::get($manifest), true)['test-recipe-xyz'])->toBe([
            'video' => "recipes/test-recipe-xyz-{$hash}.mp4",
            'poster' => 'recipes/test-recipe-xyz-'.substr(hash('sha256', 'poster'), 0, 10).'.jpg',
            'card' => 'recipes/test-recipe-xyz-card-'.substr(hash('sha256', 'card'), 0, 10).'.jpg',
        ]);
        Http::assertSent(fn ($request) => $request->method() === 'PUT'
            && $request->url() === "https://api.cloudflare.com/client/v4/accounts/acct/r2/buckets/media-test/objects/recipes/test-recipe-xyz-{$hash}.mp4"
            && $request->hasHeader('Authorization', 'Bearer cf-token')
            && $request->hasHeader('Content-Type', 'video/mp4')
            && $request->body() === 'video');
    } finally {
        File::delete([$manifest, "{$rendered}/test-recipe-xyz.mp4", "{$rendered}/test-recipe-xyz.jpg", "{$rendered}/test-recipe-xyz-card.jpg"]);
    }
})->group('VIDEO-001');

test('videos:music makes a video\'s track from its styles and lyrics, asking again while ElevenLabs is busy', function () {
    Sleep::fake();
    config(['services.elevenlabs.api_key' => 'el-key']);
    $path = resource_path('videos/music/run-it-on-your-computer.mp3');
    $original = File::get($path);
    Http::fakeSequence('api.elevenlabs.io/*')
        ->push(['detail' => ['code' => 'system_busy']], 429)
        ->push('the-track', 200, ['Content-Type' => 'audio/mpeg']);

    try {
        $this->artisan('videos:music', ['names' => ['run-it-on-your-computer']])->assertSuccessful();

        expect(File::get($path))->toBe('the-track');
        Http::assertSentCount(2);
        Http::assertSent(fn ($request) => $request->hasHeader('xi-api-key', 'el-key')
            && $request['model_id'] === 'music_v1'
            && $request['composition_plan']['sections'][1]['lines'][0] === 'OneDrop on the desktop, right on my machine,'
            && array_sum(array_column($request['composition_plan']['sections'], 'duration_ms')) === 39000);
    } finally {
        File::put($path, $original);
    }
})->group('VIDEO-001');

test('videos:music needs an ElevenLabs key and a track for the video', function () {
    config(['services.elevenlabs.api_key' => null]);
    $this->artisan('videos:music')->assertFailed();

    config(['services.elevenlabs.api_key' => 'el-key']);
    Http::fake();
    $this->artisan('videos:music', ['names' => ['no-such-video']])->assertFailed();
    Http::assertNothingSent();
})->group('VIDEO-001');

test('every recipe\'s video has its own track', function () {
    $tracks = json_decode(File::get(resource_path('videos/music/tracks.json')), true);

    foreach (app(Recipes::class)->all() as $recipe) {
        expect($tracks)->toHaveKey($recipe->slug)
            ->and(resource_path("videos/music/{$recipe->slug}.mp3"))->toBeFile();
    }
})->group('VIDEO-001');

test('every track opens and ends on the same sung One Drop', function () {
    $tracks = json_decode(File::get(resource_path('videos/music/tracks.json')), true);

    foreach ($tracks as $track) {
        $intro = $track['sections'][0];
        $tag = end($track['sections']);

        expect($intro['name'])->toBe('Intro')
            ->and($intro['lines'])->toBe(['One Drop!'])
            ->and($intro['styles'])->toContain('female singer');
        expect($tag['name'])->toBe('Tag')
            ->and($tag['lines'])->toBe(['One Drop, One Drop,', 'ooh, One Drop.'])
            ->and($tag['styles'])->toContain('female singer')
            ->and($tag['ms'])->toBeGreaterThanOrEqual(7000);
    }
})->group('VIDEO-001');

test('recipes have unique slugs and at least one step each', function () {
    $recipes = collect(app(Recipes::class)->all());

    expect($recipes->map->slug->unique())->toHaveCount($recipes->count())
        ->and($recipes->every(fn (Recipe $recipe) => count($recipe->steps) > 0 && count($recipe->needs) > 0))->toBeTrue();
})->group('RECIPE-001');

test('the sixth recipe shares a project from your computer through Tailscale, with no hosting', function () {
    $this->get(route('recipes.show', 'share-it-from-your-computer'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('recipes/show')
            ->where('recipe.title', 'Share it from your computer, no hosting needed')
            ->has('recipe.steps', 4)
            ->where('recipe.steps.2.title', 'Approve it in Tailscale, once')
            ->where('recipe.needs.1', 'A Tailscale account; the free plan is enough'));
})->group('RECIPE-007');

test('the seventh recipe tours the tools every app already has', function () {
    $this->get(route('recipes.show', 'everything-your-app-needs'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('recipes/show')
            ->where('recipe.title', 'Everything your app needs, already built in')
            ->has('recipe.steps', 5)
            ->where('recipe.steps.1.title', 'Give it your own domain')
            ->where('recipe.steps.4.title', 'Turn features on, and keep your files'));
})->group('RECIPE-008');

test('the phone recipe builds and publishes an app from a phone, for beginners', function () {
    $this->get(route('recipes.show', 'build-it-from-your-phone'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('recipes/show')
            ->where('recipe.title', 'Build it from your phone')
            ->where('recipe.level', 'Beginner')
            ->has('recipe.steps', 4)
            ->where('recipe.steps.2.title', 'Watch it, then try it'));
})->group('RECIPE-009');

test('the worktrees recipe gives every coding agent\'s worktree its own address, for developers', function () {
    $this->get(route('recipes.show', 'a-live-address-for-every-worktree'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('recipes/show')
            ->where('recipe.title', 'A live address for every worktree')
            ->where('recipe.level', 'Intermediate')
            ->has('recipe.steps', 4)
            ->where('recipe.steps.1.title', 'Link the repository'));
})->group('RECIPE-010');

test('the first recipe runs every worktree on your computer at its own URL, with no account', function () {
    $this->get(route('recipes.show', 'every-worktree-running'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('recipes/show')
            ->where('recipe.title', 'Every worktree, running at its own URL')
            ->where('recipe.level', 'Beginner')
            ->has('recipe.steps', 6)
            ->where('recipe.steps.0.code', 'brew install onedrop-io/tap/onedrop')
            ->where('recipe.steps.1.code', 'onedrop agents')
            ->where('recipe.steps.2.title', 'Run it in your main checkout')
            ->where('recipe.steps.2.code', fn (string $code) => str_starts_with($code, 'onedrop up'))
            ->where('recipe.steps.4.code', 'onedrop exec -- npm test')
            ->where('recipe.steps.5.code', fn (string $code) => str_contains($code, 'onedrop link'))
            ->where('recipe.guide', 'https://docs.onedrop.io/guides/local-worktrees'));
})->group('RECIPE-011');

test('a recipe that needs an account has no guide, so its page sends people to sign up', function () {
    $this->get(route('recipes.show', 'first-app-with-your-ai'))
        ->assertInertia(fn (Assert $page) => $page->where('recipe.guide', null));
})->group('RECIPE-001');
