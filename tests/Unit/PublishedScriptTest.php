<?php

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function () {
    $this->workspace = sys_get_temp_dir().'/onedrop-published-ws-'.bin2hex(random_bytes(4));
    $this->dir = sys_get_temp_dir().'/onedrop-published-'.bin2hex(random_bytes(4));
    File::ensureDirectoryExists("{$this->workspace}/.onedrop");

    $this->published = fn (string $command, array $env = []) => Process::env([
        'ONEDROP_WORKSPACE' => $this->workspace,
        'ONEDROP_PUBLISHED_DIR' => $this->dir,
        'ONEDROP_PUBLISHED_LOG' => "{$this->dir}.log",
        'ONEDROP_TOOLS' => base_path('docker/sandbox'),
        'ONEDROP_PUBLISHED_SECONDS' => '20',
        ...$env,
    ])->timeout(60)->run(['bash', base_path('docker/sandbox/published'), $command]);

    $this->write = function (string $path, string $content, bool $executable = false) {
        File::ensureDirectoryExists(dirname("{$this->workspace}/{$path}"));
        File::put("{$this->workspace}/{$path}", $content);

        if ($executable) {
            chmod("{$this->workspace}/{$path}", 0755);
        }
    };

    $this->kind = fn () => json_decode(trim(($this->published)('kind')->output()), true);
    $this->state = fn () => json_decode((string) @file_get_contents("{$this->dir}/state.json"), true);
});

afterEach(function () {
    ($this->published)('stop');
    File::deleteDirectory($this->workspace);
    File::deleteDirectory($this->dir);
    @unlink("{$this->dir}.log");
});

test('it tells how each kind of app is published', function (array $files, string $kind) {
    foreach ($files as $path => $content) {
        ($this->write)($path, $content, str_starts_with($path, '.onedrop/'));
    }

    expect(($this->kind)()['kind'])->toBe($kind);
})->with([
    'a Vite front end' => [[
        'package.json' => '{"scripts":{"dev":"vite","build":"vite build"},"devDependencies":{"vite":"^8"}}',
        'index.html' => '<div id="app"></div>',
    ], 'static'],
    'a front end its host.json describes' => [[
        '.onedrop/host.json' => '{"static":"out"}',
        'package.json' => '{"scripts":{"dev":"next dev"},"dependencies":{"next":"15"}}',
    ], 'static'],
    'an app with a production start' => [[
        'package.json' => '{"scripts":{"dev":"next dev","start":"next start"},"dependencies":{"next":"15"}}',
        '.onedrop/start' => "#!/usr/bin/env bash\nexec npm start\n",
    ], 'server'],
    'a Docker Compose stack' => [[
        'docker-compose.yml' => "services:\n  web:\n    image: nginx\n",
        '.onedrop/dev' => "#!/usr/bin/env bash\nexec /opt/onedrop/compose up --preview 80\n",
    ], 'compose'],
    'a plain HTML site' => [['index.html' => '<h1>Hello</h1>'], 'files'],
])->group('PUB-005');

test('an app with a server and no production start is not served, and says why', function () {
    ($this->write)('package.json', '{"scripts":{"dev":"next dev"},"dependencies":{"next":"15"}}');
    ($this->write)('.onedrop/dev', "#!/usr/bin/env bash\nexec npm run dev\n", true);

    expect(($this->kind)())->toMatchArray(['kind' => 'none'])
        ->and(($this->kind)()['why'])->toContain('no .onedrop/start');

    ($this->published)('serve');

    expect(($this->state)())->toMatchArray(['kind' => 'none', 'ready' => false]);
})->group('PUB-005');

test('a front end is served from a copy of its production build, kept while the next one is built', function () {
    ($this->write)('.onedrop/host.json', '{"static":"dist"}');
    ($this->write)('.onedrop/build', "#!/usr/bin/env bash\nmkdir -p dist && echo \"built \$(cat version)\" > dist/index.html\n", true);
    ($this->write)('version', 'one');

    $result = ($this->published)('serve');

    expect($result->successful())->toBeTrue($result->errorOutput())
        ->and(($this->state)())->toMatchArray(['kind' => 'static', 'ready' => true, 'site' => "{$this->dir}/site"])
        ->and(File::get("{$this->dir}/site/index.html"))->toBe("built one\n");

    // A failed build keeps the last one up.
    ($this->write)('.onedrop/build', "#!/usr/bin/env bash\nexit 1\n", true);
    ($this->published)('serve');

    expect(($this->state)())->toMatchArray(['kind' => 'static', 'ready' => true, 'why' => 'its build failed'])
        ->and(File::get("{$this->dir}/site/index.html"))->toBe("built one\n");
})->group('PUB-005');

test('after a turn it builds again only when it is served and the project changed', function () {
    ($this->write)('.onedrop/host.json', '{"static":"dist"}');
    ($this->write)('.onedrop/build', "#!/usr/bin/env bash\nmkdir -p dist && cp version dist/index.html\n", true);
    ($this->write)('version', 'one');
    Process::path($this->workspace)->run('git init -q && git add -A && git -c user.email=a@b -c user.name=a commit -qm one');

    // Nobody visited it since the sandbox started: nothing to build.
    ($this->published)('refresh');
    expect(File::exists("{$this->dir}/state.json"))->toBeFalse();

    ($this->published)('serve');
    File::put("{$this->dir}/site/marker", 'kept');
    ($this->published)('refresh');

    expect(File::exists("{$this->dir}/site/marker"))->toBeTrue();

    ($this->write)('version', 'two');
    ($this->published)('refresh');

    expect(File::get("{$this->dir}/site/index.html"))->toBe('two')
        ->and(File::exists("{$this->dir}/site/marker"))->toBeFalse();
})->group('PUB-005');

test('an app with a server runs its production start on a port of its own, without the owner\'s AI keys', function () {
    ($this->write)('.onedrop/start', <<<'BASH'
        #!/usr/bin/env bash
        env > published-env.txt
        exec php -S "127.0.0.1:$PORT"
        BASH, true);

    $result = ($this->published)('serve', ['OPENROUTER_API_KEY' => 'sk-or-v1-owner', 'ANTHROPIC_API_KEY' => 'sk-ant-owner']);
    $state = ($this->state)();

    expect($result->successful())->toBeTrue($result->errorOutput())
        ->and($state)->toMatchArray(['kind' => 'server', 'ready' => true])
        ->and($state['port'])->toBeInt()->not->toBe(8000)
        ->and(@fsockopen('127.0.0.1', $state['port']))->not->toBeFalse();

    $env = File::get("{$this->workspace}/published-env.txt");

    expect($env)->toContain("PORT={$state['port']}")
        ->toContain('ONEDROP_PUBLISHED=1')
        ->not->toContain('sk-or-v1-owner')
        ->not->toContain('sk-ant-owner');

    ($this->published)('stop');

    expect(@fsockopen('127.0.0.1', $state['port']))->toBeFalse()
        ->and(File::exists("{$this->dir}/state.json"))->toBeFalse();
})->group('PUB-005', 'SBX-019');
