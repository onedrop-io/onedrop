<?php

use App\Models\AgentConnection;
use App\Models\User;
use App\Sandbox\Agents\AgentRunner;
use App\Sandbox\Agents\FakeAgentRunner;
use App\Sandbox\ExecResult;
use App\Sandbox\Providers\FakeSandboxProvider;
use App\Sandbox\SandboxProvider;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\Scenarios\PlantShop;

/*
 * The docs' screenshots of the Tools panel's pages and the Services tab (FIXTURE-002), on the Plant Shop scenario
 * (FIXTURE-001). What's inside the sandbox (the app's users, .env, flags, buckets, ports and containers) comes from
 * fakes, as each feature's own browser test fakes it.
 */

beforeEach(function () {
    config(['sandbox.task_copies' => false]);
    app()->instance(SandboxProvider::class, new FakeSandboxProvider);
    app()->instance(AgentRunner::class, new FakeAgentRunner);

    $this->seed(DatabaseSeeder::class);
    $this->dev = User::where('email', 'dev@example.com')->sole();
    AgentConnection::factory()->for($this->dev)->create();
    $this->actingAs($this->dev);

    $this->project = (new PlantShop)->load($this->dev);
});

/**
 * The page with the files panel hidden, so the tool has the room it'd have on a wider screen.
 */
function projectToolsWithoutFiles(mixed $page): mixed
{
    $page->assertVisible('@toggle-files')
        ->script("document.querySelector('[data-test=toggle-files][aria-label=\"Hide files\"]')?.click()");

    return $page->assertPresent('[data-test=toggle-files][aria-label="Show files"]');
}

test('users & auth lists the shop\'s customers', function () {
    $workspace = withAccountControls(withUsersHelper(authWorkspace(root: databaseWorkspace())));
    $pdo = new PDO('sqlite:'.$workspace.'/database/database.sqlite');
    $pdo->exec('DELETE FROM users');
    $insert = $pdo->prepare('INSERT INTO users (name, email, role, created_at, last_login_at, disabled_at, password_change_required) VALUES (?, ?, ?, ?, ?, ?, ?)');

    foreach ([
        ['Maya Patel', 'maya@plantshop.example', 'admin', 40, 0, null, 0],
        ['Leo Martins', 'leo.martins@example.com', 'member', 21, 1, null, 0],
        ['Grace Kim', 'grace.kim@example.com', 'member', 14, 2, null, 0],
        ['Omar Haddad', 'omar@example.com', 'member', 9, 5, null, 1],
        ['Sofia Rossi', 'sofia.rossi@example.com', 'member', 6, 3, now()->subDay()->toDateTimeString(), 0],
        ['Noah Becker', 'noah.becker@example.com', 'member', 2, null, null, 0],
    ] as [$name, $email, $role, $joined, $lastSignIn, $disabled, $mustChange]) {
        $insert->execute([$name, $email, $role, now()->subDays($joined)->setTime(10, 15)->toDateTimeString(), $lastSignIn === null ? null : now()->subDays($lastSignIn)->setTime(8, 30)->toDateTimeString(), $disabled, $mustChange]);
    }

    app()->instance(SandboxProvider::class, fakeDatabaseSandbox($workspace));

    visitForDocs("/projects/{$this->project->id}", 'users-and-auth', fn ($page) => projectToolsWithoutFiles($page)
        ->click('@toggle-chat')
        ->click('@tab-tools')
        ->click('@tool-auth')
        ->assertSeeIn('@auth-users-count', '6 users')
        ->assertSeeIn('@auth-users', 'maya@plantshop.example')
        ->assertSeeIn('@auth-users', 'Noah Becker')
        ->assertVisible('@auth-user-disabled')
        ->assertVisible('@auth-user-must-change')
        ->assertNoJavaScriptErrors());
})->group('FIXTURE-001', 'FIXTURE-002', 'APPAUTH-001');

test('secrets lists the shop\'s keys with their values hidden', function () {
    $workspace = databaseWorkspace();
    file_put_contents($workspace.'/.env', implode("\n", [
        'APP_NAME="Plant Shop"',
        'APP_URL=https://plant-shop.tail4c2e.ts.net',
        'DB_CONNECTION=sqlite',
        'STRIPE_KEY=pk_test_51PlantShopPublishable',
        'STRIPE_SECRET_KEY=sk_test_51PlantShopSecret',
        'STRIPE_WEBHOOK_SECRET=whsec_plantshop',
        'RESEND_API_KEY=re_plantshop_123',
        'GOOGLE_CLIENT_ID=plantshop.apps.googleusercontent.com',
        'GOOGLE_CLIENT_SECRET=GOCSPX-plantshop',
    ])."\n");
    app()->instance(SandboxProvider::class, fakeDatabaseSandbox($workspace));

    visitForDocs("/projects/{$this->project->id}", 'secrets', fn ($page) => projectToolsWithoutFiles($page)
        ->click('@toggle-chat')
        ->click('@tab-tools')
        ->click('@tool-secrets')
        ->assertSeeIn('@secrets-list', 'STRIPE_SECRET_KEY')
        ->assertSeeIn('@secrets-list', 'RESEND_API_KEY')
        ->assertSeeIn('@secrets-list', 'GOOGLE_CLIENT_SECRET')
        ->assertDontSee('sk_test_51PlantShopSecret')
        ->assertNoJavaScriptErrors());
})->group('FIXTURE-001', 'FIXTURE-002', 'SECRET-001');

test('feature flags shows the shop\'s flags, some on and some off', function () {
    $flags = [
        ['key' => 'new-checkout', 'description' => 'The single-page checkout with Apple Pay', 'enabled' => true],
        ['key' => 'plant-quiz', 'description' => 'The "Which plant suits my home?" quiz on the home page', 'enabled' => false],
        ['key' => 'gift-cards', 'description' => 'Gift cards at checkout and on the account page', 'enabled' => false],
        ['key' => 'care-reminders', 'description' => 'Watering reminder emails for plants customers bought', 'enabled' => true],
    ];
    $provider = new FakeSandboxProvider;
    $provider->execUsing = fn (array $command) => new ExecResult(0, str_contains($command[2] ?? '', '.onedrop/flags.json') ? json_encode(['version' => 1, 'flags' => $flags]) : '');
    app()->instance(SandboxProvider::class, $provider);

    visitForDocs("/projects/{$this->project->id}", 'feature-flags', fn ($page) => projectToolsWithoutFiles($page)
        ->click('@tab-tools')
        ->click('@tool-flags')
        ->assertSeeIn('@flag-new-checkout', 'On')
        ->assertSeeIn('@flag-plant-quiz', 'Off')
        ->assertSeeIn('@flag-care-reminders', 'Watering reminder emails')
        ->assertNoJavaScriptErrors());
})->group('FIXTURE-001', 'FIXTURE-002', 'FLAG-001');

test('app storage shows a bucket of plant photos', function () {
    $root = storageRoot();

    foreach ([
        'products/monstera-deliciosa.jpg' => 412_000,
        'products/fiddle-leaf-fig.jpg' => 386_000,
        'products/snake-plant.jpg' => 298_000,
        'products/pothos-golden.jpg' => 254_000,
        'products/calathea-orbifolia.webp' => 188_000,
        'care-guides/watering-schedule.pdf' => 96_000,
        'banners/spring-sale.png' => 734_000,
        'avatars/maya.jpg' => 42_000,
    ] as $path => $size) {
        @mkdir(dirname($root.'/plant-photos/'.$path), recursive: true);
        file_put_contents($root.'/plant-photos/'.$path, str_repeat('x', $size));
    }

    app()->instance(SandboxProvider::class, fakeStorageSandbox($root));

    visitForDocs("/projects/{$this->project->id}?tool=storage", 'app-storage', fn ($page) => projectToolsWithoutFiles($page)
        ->assertSeeIn('@storage-bucket-menu', 'plant-photos')
        ->click('[data-test="storage-folder-products"] td:nth-child(2) button')
        ->assertSeeIn('@storage-breadcrumbs', 'products')
        ->assertSeeIn('@storage-list', 'monstera-deliciosa.jpg')
        ->assertSeeIn('@storage-list', 'calathea-orbifolia.webp')
        ->hover('@storage-breadcrumbs')
        ->assertNoJavaScriptErrors());
})->group('FIXTURE-001', 'FIXTURE-002', 'STORE-001');

test('developer tools shows the shop\'s addresses and ports', function () {
    $provider = new FakeSandboxProvider;
    $provider->execUsing = fn (array $command) => new ExecResult(0, match (true) {
        str_contains($command[2] ?? '', '/proc/net/tcp') => json_encode([
            ['address' => '0.0.0.0', 'port' => 8000, 'pid' => 40, 'process' => 'php'],
            ['address' => '0.0.0.0', 'port' => 8081, 'pid' => 12, 'process' => 'node'],
            ['address' => '0.0.0.0', 'port' => 7681, 'pid' => 21, 'process' => 'ttyd'],
            ['address' => '0.0.0.0', 'port' => 2222, 'pid' => 9, 'process' => 'sshd'],
            ['address' => '127.0.0.1', 'port' => 5173, 'pid' => 41, 'process' => 'node'],
        ]),
        default => '',
    });
    app()->instance(SandboxProvider::class, $provider);

    visitForDocs("/projects/{$this->project->id}", 'developer-networking', function ($page) {
        $page = projectToolsWithoutFiles($page)
            ->click('@tab-tools')
            ->click('@tool-developer')
            ->click('@developer-networking')
            ->assertSeeIn('@developer-published-url', 'https://plant-shop.tail4c2e.ts.net')
            ->assertCount('@developer-qr', 1)
            ->assertSeeIn('@developer-ports', '0.0.0.0:8000')
            ->assertSeeIn('@developer-ports', 'Your app')
            ->assertSeeIn('@developer-ports', 'Inside the sandbox only');

        // The whole ports table in view, below the published address and its QR code.
        $page->script("document.querySelector('[data-test=developer-ports]').scrollIntoView({ block: 'end' })");

        return $page->assertNoJavaScriptErrors();
    });
})->group('FIXTURE-001', 'FIXTURE-002', 'DEVTOOLS-001');

test('the services tab shows the shop\'s compose stack and the app\'s logs', function () {
    $container = fn (string $service, string $image, string $status, string $ports = '') => [
        'Names' => "workspace-{$service}-1",
        'Image' => $image,
        'State' => 'running',
        'Status' => $status,
        'Ports' => $ports,
        'Labels' => "com.docker.compose.project=workspace,com.docker.compose.service={$service}",
    ];

    $provider = new FakeSandboxProvider;
    $provider->execUsing = fn (array $command) => match (true) {
        $command[0] === 'php' && str_contains($command[2] ?? '', 'onedrop-server.pid') => new ExecResult(0, json_encode([
            'dev' => 'exec /opt/onedrop/compose up --preview 8080',
            'running' => true,
            'docker' => true,
            'containers' => [
                $container('app', 'plant-shop-app:latest', 'Up 18 minutes', '0.0.0.0:8080->80/tcp'),
                $container('postgres', 'postgres:17', 'Up 18 minutes (healthy)', '5432/tcp'),
                $container('redis', 'redis:7-alpine', 'Up 18 minutes', '6379/tcp'),
                $container('queue', 'plant-shop-app:latest', 'Up 18 minutes'),
            ],
        ])),
        $command[0] === 'php' && str_contains($command[2] ?? '', '/proc/net/tcp') => new ExecResult(0, json_encode([
            ['address' => '0.0.0.0', 'port' => 8080, 'pid' => null, 'process' => null],
            ['address' => '0.0.0.0', 'port' => 7681, 'pid' => 21, 'process' => 'ttyd'],
        ])),
        $command[0] === 'bash' && in_array('logs', $command, true) => new ExecResult(0, implode("\n", [
            '2026-12-03T09:41:02.118Z INFO  Server running on http://0.0.0.0:80',
            '2026-12-03T09:41:07.502Z INFO  GET /plants 200 41ms',
            '2026-12-03T09:41:09.877Z INFO  GET /plants/monstera-deliciosa 200 23ms',
            '2026-12-03T09:41:15.230Z INFO  POST /cart 302 18ms',
            '2026-12-03T09:41:16.004Z INFO  GET /checkout 200 36ms',
            '2026-12-03T09:41:21.661Z INFO  POST /stripe/webhook 200 12ms',
            '2026-12-03T09:41:21.690Z INFO  Order #1042 paid: 2 items, $64.00',
        ])."\n"),
        default => new ExecResult(0, ''),
    };
    app()->instance(SandboxProvider::class, $provider);
    $this->project->sandbox->update(['shell_url' => null]);

    visitForDocs("/projects/{$this->project->id}", 'services-compose', fn ($page) => projectToolsWithoutFiles($page)
        ->click('@add-tab')
        ->click('@add-tab-services')
        ->assertSeeIn('@services-preview', 'exec /opt/onedrop/compose up --preview 8080')
        ->assertSeeIn('@service-app', '8080→80')
        ->assertSeeIn('@service-postgres', 'Up 18 minutes (healthy)')
        ->click('@service-app')
        ->assertSeeIn('@service-log', 'Order #1042 paid')
        ->assertNoJavaScriptErrors());
})->group('FIXTURE-001', 'FIXTURE-002', 'SVC-001');
