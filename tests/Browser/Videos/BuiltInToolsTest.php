<?php

use App\Jobs\CheckProjectDomain;
use App\Models\AgentConnection;
use App\Models\User;
use App\Sandbox\Agents\AgentRunner;
use App\Sandbox\Agents\FakeAgentRunner;
use App\Sandbox\DomainDns;
use App\Sandbox\ExecResult;
use App\Sandbox\Providers\FakeSandboxProvider;
use App\Sandbox\Publishing\FakePublisher;
use App\Sandbox\Publishing\Publisher;
use App\Sandbox\SandboxMonitoring;
use App\Sandbox\SandboxProvider;
use App\Sandbox\WorkspaceAuth;
use App\Sandbox\WorkspaceDatabase;
use App\Sandbox\WorkspaceFlags;
use App\Sandbox\WorkspaceStorage;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\Scenarios\PlantShop;
use Illuminate\Support\Facades\Queue;
use Tests\Browser\Videos\Film;

/*
 * The seventh recipe's video (RECIPE-008, VIDEO-001): the tools every app gets, one after another, on one shop.
 *
 * Storyboard. One idea: what a real app needs around it is already there, nothing more to sign up for.
 *   1. "Your own domain, with HTTPS"            Tools → Domains: plantshop.example.com, Primary, Active.
 *   2. "See who's visiting"                     Monitoring: a day of visits and how the app is holding up.
 *   3. "Your data, like a spreadsheet"          Database: the shop's orders.
 *   4. "Your customers' accounts"               Users & Auth: who signed up and when they last signed in.
 *   5. "Turn a feature on, live"                Feature Flags: the plant quiz switched on.
 *   6. "Photos and files, in one place"         App Storage: the plant photos.
 *
 * The shop is the `tools` scenario's (FIXTURE-001), published at its own domain. What's inside its sandbox (the
 * database and its customers, the visit logs, the flags and the photos) comes from one fake sandbox that runs the
 * real tools (docker/sandbox/db.php, auth.php, storage.php) against a local workspace, as each tool's own tests do.
 * `composer videos:record` runs this; `composer videos:render everything-your-app-needs` makes the video.
 */

/**
 * The shop's workspace: its customers (signing in with a password or Google) and its plants and orders, in SQLite.
 */
function plantShopWorkspace(): string
{
    $workspace = withAccountControls(withUsersHelper(authWorkspace(root: databaseWorkspace())));
    $pdo = new PDO('sqlite:'.$workspace.'/database/database.sqlite');
    $pdo->exec('DROP VIEW user_names');
    $pdo->exec('DROP TABLE notes');
    $pdo->exec('DELETE FROM users');
    $customer = $pdo->prepare('INSERT INTO users (name, email, role, created_at, last_login_at) VALUES (?, ?, ?, ?, ?)');

    foreach ([
        ['Maya Patel', 'maya@plantshop.example.com', 'admin', 40, 0],
        ['Leo Martins', 'leo.martins@example.com', 'member', 21, 1],
        ['Grace Kim', 'grace.kim@example.com', 'member', 14, 0],
        ['Omar Haddad', 'omar@example.com', 'member', 9, 3],
        ['Sofia Rossi', 'sofia.rossi@example.com', 'member', 6, 2],
        ['Noah Becker', 'noah.becker@example.com', 'member', 2, 0],
        ['Ava Nguyen', 'ava.nguyen@example.com', 'member', 1, 0],
    ] as [$name, $email, $role, $joined, $lastSignIn]) {
        $customer->execute([$name, $email, $role, now()->subDays($joined)->setTime(10, 15)->toDateTimeString(), now()->subDays($lastSignIn)->setTime(8, 30)->toDateTimeString()]);
    }

    $pdo->exec('CREATE TABLE plants (id INTEGER PRIMARY KEY, name TEXT NOT NULL, light TEXT, price REAL, in_stock INTEGER)');
    $pdo->exec("INSERT INTO plants (name, light, price, in_stock) VALUES ('Monstera deliciosa', 'Bright, indirect', 38, 12), ('Fiddle-leaf fig', 'Bright, indirect', 54, 4), ('Snake plant', 'Low to bright', 24, 31), ('Golden pothos', 'Low to medium', 18, 26), ('Calathea orbifolia', 'Medium, indirect', 32, 7)");
    $pdo->exec('CREATE TABLE orders (id INTEGER PRIMARY KEY, customer TEXT NOT NULL, plant TEXT NOT NULL, total REAL, status TEXT, placed_at TEXT)');
    $order = $pdo->prepare('INSERT INTO orders (customer, plant, total, status, placed_at) VALUES (?, ?, ?, ?, ?)');

    foreach ([
        ['Ava Nguyen', 'Monstera deliciosa', 38, 'Paid', 0],
        ['Noah Becker', 'Snake plant', 24, 'Paid', 0],
        ['Grace Kim', 'Calathea orbifolia', 32, 'Shipped', 1],
        ['Leo Martins', 'Fiddle-leaf fig', 54, 'Shipped', 1],
        ['Sofia Rossi', 'Golden pothos', 36, 'Delivered', 2],
        ['Omar Haddad', 'Monstera deliciosa', 76, 'Delivered', 3],
        ['Grace Kim', 'Snake plant', 24, 'Delivered', 5],
        ['Maya Patel', 'Golden pothos', 18, 'Delivered', 6],
    ] as $index => [$name, $plant, $total, $status, $daysAgo]) {
        $order->execute([$name, $plant, $total, $status, now()->subDays($daysAgo)->setTime(16 - $index, 5 * $index)->toDateTimeString()]);
    }

    return $workspace;
}

/**
 * A day of visits to the shop, busier in the afternoon, and an hour of the app's CPU and memory, as its logs have them.
 *
 * @return array{access: list<string>, metrics: list<string>}
 */
function plantShopLogs(): array
{
    $now = time();
    $access = [];

    for ($i = 0; $i < 1240; $i++) {
        $ago = (int) (86_400 * ($i / 1240) ** 1.3);
        $access[] = json_encode([
            't' => ($now - $ago) * 1000,
            's' => [200, 200, 200, 200, 200, 200, 304, 200, 404, 200, 200, 200][$i % 12],
            'd' => [40, 65, 80, 110, 140, 90, 220, 60][$i % 8],
            'ip' => '10.0.'.($i % 7).'.'.($i % 53),
            'pub' => true,
        ]);
    }

    $metrics = [];

    for ($i = 0; $i < 60; $i++) {
        $metrics[] = json_encode(['t' => ($now - $i * 60) * 1000, 'cpu' => 0.08 + (($i * 7) % 11) / 100, 'mem' => (410 + ($i * 13) % 40) * 1_048_576, 'memMax' => 2048 * 1_048_576]);
    }

    return ['access' => $access, 'metrics' => $metrics];
}

beforeEach(function () {
    config(['sandbox.task_copies' => false, 'sandbox.gateway_domain' => 'onedrop.example.com', 'services.github_app' => []]);
    app()->instance(AgentRunner::class, new FakeAgentRunner);
    app()->instance(Publisher::class, new FakePublisher);
    Queue::fake([CheckProjectDomain::class]);
    $dns = Mockery::mock(DomainDns::class);
    $dns->shouldReceive('addresses')->andReturn([]);
    app()->instance(DomainDns::class, $dns);

    // One sandbox for every tool: the real database, auth and storage tools on a local workspace, the logs and flags.
    $this->workspace = plantShopWorkspace();
    $this->photos = storageRoot();

    foreach ([
        'products/monstera-deliciosa.jpg' => 412_000,
        'products/fiddle-leaf-fig.jpg' => 386_000,
        'products/snake-plant.jpg' => 298_000,
        'products/golden-pothos.jpg' => 254_000,
        'products/calathea-orbifolia.webp' => 188_000,
        'care-guides/watering-schedule.pdf' => 96_000,
        'banners/spring-sale.png' => 734_000,
    ] as $path => $size) {
        @mkdir(dirname($this->photos.'/plant-photos/'.$path), recursive: true);
        file_put_contents($this->photos.'/plant-photos/'.$path, str_repeat('x', $size));
    }

    $this->flags = [
        ['key' => 'new-checkout', 'description' => 'The single-page checkout with Apple Pay', 'enabled' => true],
        ['key' => 'plant-quiz', 'description' => 'The "Which plant suits my home?" quiz on the home page', 'enabled' => false],
        ['key' => 'gift-cards', 'description' => 'Gift cards at checkout and on the account page', 'enabled' => false],
        ['key' => 'care-reminders', 'description' => 'Watering reminder emails for plants customers bought', 'enabled' => true],
    ];
    $logs = plantShopLogs();

    $provider = new FakeSandboxProvider;
    $provider->execUsing = function (array $command, array $env) use ($logs) {
        $line = implode(' ', $command);

        return match (true) {
            $command === ['php', WorkspaceDatabase::SCRIPT] => new ExecResult(0, runDatabaseScript($this->workspace, $env['APP_DB_REQUEST'])),
            $command === ['php', WorkspaceAuth::SCRIPT] => new ExecResult(0, runAuthScript($this->workspace, $env['APP_AUTH_REQUEST'])),
            $command === ['php', WorkspaceStorage::SCRIPT] => new ExecResult(0, runStorageScript($this->photos, $env['APP_STORAGE_REQUEST'])),
            str_contains($line, SandboxMonitoring::METRICS_LOG) => new ExecResult(0, implode("\n", $logs['metrics'])),
            str_contains($line, SandboxMonitoring::ACCESS_LOG) => new ExecResult(0, implode("\n", $logs['access'])),
            str_contains($line, 'cat '.WorkspaceFlags::FILE) => new ExecResult(0, json_encode(['version' => 1, 'flags' => $this->flags])),
            ($command[0] ?? null) === 'php' && ($command[1] ?? null) === '-r' && in_array(WorkspaceFlags::FILE, $command, true) => (function () use ($command) {
                [$key, $enabled] = array_slice($command, -2);
                $this->flags = array_map(fn ($flag) => $flag['key'] === $key ? [...$flag, 'enabled' => $enabled === '1'] : $flag, $this->flags);

                return new ExecResult(0, '');
            })(),
            default => new ExecResult(0, ''),
        };
    };
    app()->instance(SandboxProvider::class, $provider);

    $this->seed(DatabaseSeeder::class);
    $this->dev = User::where('email', 'dev@example.com')->sole();
    AgentConnection::factory()->for($this->dev)->create();
    $this->actingAs($this->dev);
});

test('everything your app needs', function () {
    $film = new Film('everything-your-app-needs', 'Everything your app needs', 'already built in');
    $film->audience = 'no code needed';

    $project = (new PlantShop)->load($this->dev);

    $page = visit(orgPath());
    $page->script("localStorage.setItem('onedrop.desktop-app-offer-dismissed', '1'); localStorage.setItem('onedrop.files-open', 'false'); localStorage.setItem('onedrop.chat-width', '360');");
    $page = $page->resize(1440, 810)->navigate("/projects/{$project->id}?tab=tools&tool=domains")
        ->assertVisible('@domains-panel')
        ->assertSeeIn('@domain-status-plantshop-example-com', 'Active')
        ->wait(1);

    $film->scene('Your own domain, with HTTPS', 'Domain')->shot($page, 3600);

    $film->scene('See who\'s visiting', 'Visits')
        ->click($page, '@tool-monitoring', 1200, fn ($page) => $page->click('@tool-monitoring')->assertVisible('@chart-requests')->assertSeeIn('@monitoring-stats', 'Unique visitors'))
        ->shot($page, 3000);

    $film->scene('Your data, like a spreadsheet', 'Data')
        ->click($page, '@tool-database', 1100, fn ($page) => $page->click('@tool-database')->assertSeeIn('@db-row-count', '8 rows')->assertSeeIn('@db-cell-0-plant', 'Monstera'))
        ->shot($page, 3400);

    $film->scene('Your customers\' accounts', 'Users')
        ->click($page, '@tool-auth', 1100, fn ($page) => $page->click('@tool-auth')->assertSeeIn('@auth-users-count', '7 users')->assertSeeIn('@auth-users', 'Ava Nguyen'))
        ->shot($page, 3200);

    $film->scene('Turn a feature on, live', 'Flags')
        ->click($page, '@tool-flags', 1100, fn ($page) => $page->click('@tool-flags')->assertAttribute('@flag-switch-plant-quiz', 'aria-checked', 'false'))
        ->click($page, '@flag-switch-plant-quiz', 1000, fn ($page) => $page->click('@flag-switch-plant-quiz')->assertAttribute('@flag-switch-plant-quiz', 'aria-checked', 'true'))
        ->shot($page, 2600);
    expect(collect($this->flags)->firstWhere('key', 'plant-quiz')['enabled'])->toBeTrue();

    $film->scene('Photos and files, in one place', 'Files')
        ->click($page, '@tool-storage', 1100, fn ($page) => $page->click('@tool-storage')->assertSeeIn('@storage-bucket-menu', 'plant-photos'))
        ->click($page, '[data-test="storage-folder-products"] td:nth-child(2) button', 1000, fn ($page) => $page->click('[data-test="storage-folder-products"] td:nth-child(2) button')->assertSeeIn('@storage-list', 'monstera-deliciosa.jpg'))
        ->shot($page, 3600);

    $film->save();
})->group('VIDEO-001', 'RECIPE-008');
