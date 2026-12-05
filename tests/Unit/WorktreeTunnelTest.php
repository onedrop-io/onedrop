<?php

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

uses(TestCase::class);

/** A port nothing listens on right now. */
function worktreeFreePort(): int
{
    $server = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr(strrchr(stream_socket_get_name($server, false), ':'), 1);
    fclose($server);

    return $port;
}

/** A ticket signed as the app signs them (DesktopTunnel::sign). */
function worktreeTicket(string $key, array $payload): string
{
    $body = rtrim(strtr(base64_encode(json_encode($payload)), '+/', '-_'), '=');

    return $body.'.'.rtrim(strtr(base64_encode(hash_hmac('sha256', $body, $key, true)), '+/', '-_'), '=');
}

/**
 * Run a scenario in Node against the tunnel, playing the developer's computer, and return what it reports with
 * done(). `args`, `url`, open(ticket), next(ws), nextJson(ws), drain(ws) (everything until it closes), sha256() and
 * sendBatch() are in scope.
 */
function worktreeScenario(string $url, array $args, string $script): array
{
    $prelude = <<<'JS'
        import { createHash } from 'node:crypto';

        const args = JSON.parse(process.env.ARGS);
        const url = process.env.TUNNEL_URL;
        const done = (result) => { console.log(JSON.stringify(result)); process.exit(0); };
        setTimeout(() => { console.error('timed out'); process.exit(1); }, 20000);
        const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));
        const sha256 = (data) => createHash('sha256').update(data).digest('hex');

        function open(ticket) {
            return new Promise((resolve) => {
                const ws = new WebSocket(`${url}?ticket=${ticket}`);
                ws.binaryType = 'arraybuffer';
                ws.queue = [];
                ws.waiters = [];
                ws.onmessage = (event) => {
                    const data = typeof event.data === 'string' ? event.data : Buffer.from(event.data);
                    const waiter = ws.waiters.shift();
                    waiter ? waiter(data) : ws.queue.push(data);
                };
                ws.closed = new Promise((closed) => {
                    ws.onclose = (event) => {
                        closed({ code: event.code, reason: event.reason });
                        for (const waiter of ws.waiters.splice(0)) waiter(null);
                        resolve(null);
                    };
                    ws.onerror = () => { if (ws.readyState !== WebSocket.OPEN) { closed({ code: 1006, reason: '' }); resolve(null); } };
                });
                ws.onopen = () => resolve(ws);
            });
        }

        function next(ws) {
            if (ws.queue.length) return Promise.resolve(ws.queue.shift());
            if (ws.readyState === WebSocket.CLOSED) return Promise.resolve(null);
            return new Promise((resolve) => ws.waiters.push(resolve));
        }

        async function nextJson(ws) {
            return JSON.parse(await next(ws));
        }

        /** Every message until the connection closes: stdout and stderr joined, the JSON ones in order. */
        async function drain(ws) {
            const out = { stdout: '', stderr: '', messages: [] };

            while (true) {
                const message = await next(ws);

                if (message === null) break;

                if (typeof message === 'string') {
                    out.messages.push(JSON.parse(message));
                } else if (message[0] === 1) {
                    out.stdout += message.subarray(1).toString();
                } else if (message[0] === 2) {
                    out.stderr += message.subarray(1).toString();
                }
            }

            out.closed = await ws.closed;

            return out;
        }

        /**
         * Send a batch: files are { path, content (string), mode? } or { path, link }; their contents go in frames of
         * `chunk` bytes. `hash` overrides a file's hash.
         */
        function sendBatch(ws, { id = 'b1', deletes = [], renames = [], files = [], chunk = 7 }) {
            const entries = files.map((file) => file.link !== undefined
                ? { path: file.path, size: 0, mode: 0o777, hash: file.hash ?? sha256(file.link), link: file.link }
                : { path: file.path, size: Buffer.byteLength(file.content), mode: file.mode ?? 0o644, hash: file.hash ?? sha256(file.content) });
            ws.send(JSON.stringify({ type: 'batch', id, deletes, renames, files: entries }));
            const bytes = Buffer.concat(files.filter((file) => file.link === undefined).map((file) => Buffer.from(file.content)));

            for (let offset = 0; offset < bytes.length; offset += chunk) {
                ws.send(bytes.subarray(offset, offset + chunk));
            }
        }

        JS;

    $result = Process::env([
        'ARGS' => json_encode($args),
        'TUNNEL_URL' => $url,
    ])->timeout(30)->run(['node', '--input-type=module', '-e', $prelude."\n".$script]);

    expect($result->successful())->toBeTrue($result->errorOutput().$result->output());

    return json_decode($result->output(), true);
}

beforeEach(function () {
    $this->root = sys_get_temp_dir().'/onedrop-worktree-'.bin2hex(random_bytes(4));
    $this->home = "{$this->root}/home";
    $this->appDir = "{$this->root}/app";
    File::ensureDirectoryExists("{$this->home}/.onedrop");
    File::ensureDirectoryExists($this->appDir);
    $this->key = 'tunnel-key-'.bin2hex(random_bytes(8));
    File::put("{$this->home}/.onedrop/tunnel-key", $this->key);
    $this->port = worktreeFreePort();
    $this->url = "ws://127.0.0.1:{$this->port}/__onedrop/tunnel";

    $this->tunnel = Process::env([
        'HOME' => $this->home,
        'ONEDROP_APP_DIR' => $this->appDir,
        'TUNNEL_PORT' => $this->port,
        'TUNNEL_PROXY_PORT' => worktreeFreePort(),
    ])->start(['node', base_path('docker/sandbox/tunnel.mjs')]);

    for ($i = 0; $i < 100 && @file_get_contents("http://127.0.0.1:{$this->port}/health") === false; $i++) {
        usleep(50_000);
    }

    $this->ticket = fn (string $purpose) => worktreeTicket($this->key, ['p' => $purpose, 'exp' => time() + 60, 'u' => 1]);
});

afterEach(function () {
    $this->tunnel->stop(1);
    File::deleteDirectory($this->root);
});

test('a batch writes files, folders, modes and symlinks, and the manifest then lists what sync put there', function () {
    File::put("{$this->appDir}/.env", 'APP_KEY=the-copys-own');

    $result = worktreeScenario($this->url, ['ticket' => ($this->ticket)('sync')], <<<'JS'
        const ws = await open(args.ticket);
        ws.send(JSON.stringify({ type: 'manifest' }));
        const before = await nextJson(ws);

        sendBatch(ws, { files: [
            { path: 'README.md', content: 'Hello' },
            { path: 'src/deep/app.js', content: 'console.log("hi");\n'.repeat(50) },
            { path: 'bin/run', content: '#!/bin/sh\necho run\n', mode: 0o755 },
            { path: 'empty.txt', content: '' },
            { path: 'docs/link.md', link: '../README.md' },
        ] });
        const applied = await nextJson(ws);

        ws.send(JSON.stringify({ type: 'manifest' }));
        const after = await nextJson(ws);

        done({ before, applied, after, readmeHash: sha256('Hello'), linkHash: sha256('../README.md') });
        JS);

    expect($result['before'])->toBe(['type' => 'manifest', 'files' => []])
        ->and($result['applied'])->toBe(['type' => 'applied', 'id' => 'b1', 'files' => 5])
        ->and(File::get("{$this->appDir}/README.md"))->toBe('Hello')
        ->and(File::get("{$this->appDir}/src/deep/app.js"))->toBe(str_repeat("console.log(\"hi\");\n", 50))
        ->and(fileperms("{$this->appDir}/bin/run") & 0777)->toBe(0755)
        ->and(File::get("{$this->appDir}/empty.txt"))->toBe('')
        ->and(readlink("{$this->appDir}/docs/link.md"))->toBe('../README.md')
        ->and(File::get("{$this->appDir}/.env"))->toBe('APP_KEY=the-copys-own')
        ->and(array_keys($result['after']['files']))->toEqualCanonicalizing(['README.md', 'src/deep/app.js', 'bin/run', 'empty.txt', 'docs/link.md'])
        ->and($result['after']['files']['README.md'])->toMatchArray(['size' => 5, 'hash' => $result['readmeHash'], 'mode' => 0644])
        ->and($result['after']['files']['docs/link.md'])->toMatchArray(['link' => '../README.md', 'hash' => $result['linkHash']])
        ->and(File::exists("{$this->home}/.onedrop/sync.json"))->toBeTrue()
        ->and(collect(File::allFiles($this->appDir, true))->filter(fn ($file) => str_contains($file->getFilename(), '.onedrop-sync-')))->toBeEmpty();
})->group('WT-003');

test('deletes and renames only touch files sync put there, and empty folders go with them', function () {
    File::ensureDirectoryExists("{$this->appDir}/vendor/pkg");
    File::put("{$this->appDir}/vendor/pkg/lib.php", '<?php // installed in the copy');

    $result = worktreeScenario($this->url, ['ticket' => ($this->ticket)('sync')], <<<'JS'
        const ws = await open(args.ticket);
        sendBatch(ws, { id: 'one', files: [
            { path: 'old/name.txt', content: 'moving' },
            { path: 'gone/away.txt', content: 'bye' },
        ] });
        await nextJson(ws);

        sendBatch(ws, { id: 'two', deletes: ['gone/away.txt', 'vendor/pkg/lib.php'], renames: [['old/name.txt', 'new/name.txt']] });
        const applied = await nextJson(ws);

        ws.send(JSON.stringify({ type: 'manifest' }));
        const manifest = await nextJson(ws);

        done({ applied, files: Object.keys(manifest.files) });
        JS);

    expect($result['applied'])->toBe(['type' => 'applied', 'id' => 'two', 'files' => 0])
        ->and($result['files'])->toBe(['new/name.txt'])
        ->and(File::get("{$this->appDir}/new/name.txt"))->toBe('moving')
        ->and(File::exists("{$this->appDir}/old"))->toBeFalse()
        ->and(File::exists("{$this->appDir}/gone"))->toBeFalse()
        ->and(File::get("{$this->appDir}/vendor/pkg/lib.php"))->toBe('<?php // installed in the copy');
})->group('WT-003');

test('a file changed in the copy shows its new hash in the manifest, so the worktree\'s version is sent again', function () {
    $result = worktreeScenario($this->url, ['ticket' => ($this->ticket)('sync'), 'file' => "{$this->appDir}/index.php"], <<<'JS'
        const { writeFileSync } = await import('node:fs');
        const ws = await open(args.ticket);
        sendBatch(ws, { files: [{ path: 'index.php', content: 'worktree' }] });
        await nextJson(ws);

        await sleep(20);
        writeFileSync(args.file, 'changed in the Shell');
        ws.send(JSON.stringify({ type: 'manifest' }));
        const changed = (await nextJson(ws)).files['index.php'].hash;

        sendBatch(ws, { id: 'again', files: [{ path: 'index.php', content: 'worktree' }] });
        await nextJson(ws);

        done({ changed, expected: sha256('changed in the Shell') });
        JS);

    expect($result['changed'])->toBe($result['expected'])
        ->and(File::get("{$this->appDir}/index.php"))->toBe('worktree');
})->group('WT-003');

test('sync refuses paths outside the app, under .git or through a symlink out, and writes nothing', function (string $path) {
    $outside = "{$this->root}/outside";
    File::ensureDirectoryExists($outside);
    symlink($outside, "{$this->appDir}/escape");

    $result = worktreeScenario($this->url, ['ticket' => ($this->ticket)('sync'), 'path' => $path], <<<'JS'
        const ws = await open(args.ticket);
        sendBatch(ws, { files: [{ path: args.path, content: 'evil' }] });

        done({ error: await nextJson(ws), closed: await ws.closed });
        JS);

    expect($result['error']['type'])->toBe('error')
        ->and($result['error']['id'])->toBe('b1')
        ->and($result['closed']['code'])->toBe(1008)
        ->and(File::allFiles($outside))->toBeEmpty()
        ->and(File::exists("{$this->root}/evil"))->toBeFalse()
        ->and(File::exists("{$this->appDir}/.git"))->toBeFalse();
})->with([
    'parent folder' => '../evil',
    'absolute' => '/tmp/evil',
    'dot part' => 'a/./b',
    'git' => '.git/config',
    'through a symlink' => 'escape/evil',
    'deeper through a symlink' => 'escape/new/evil',
])->group('WT-003');

test('a file whose bytes don\'t match its hash is never put in place', function () {
    File::put("{$this->appDir}/config.js", 'original');

    $result = worktreeScenario($this->url, ['ticket' => ($this->ticket)('sync')], <<<'JS'
        const ws = await open(args.ticket);
        sendBatch(ws, { files: [{ path: 'config.js', content: 'tampered', hash: sha256('something else') }] });

        done({ error: await nextJson(ws) });
        JS);

    expect($result['error']['message'])->toContain("doesn't match its hash")
        ->and(File::get("{$this->appDir}/config.js"))->toBe('original')
        ->and(collect(File::allFiles($this->appDir, true))->map->getFilename()->all())->toBe(['config.js']);
})->group('WT-003');

test('a rename of a file sync never sent is refused', function () {
    File::put("{$this->appDir}/composer.json", '{}');

    $result = worktreeScenario($this->url, ['ticket' => ($this->ticket)('sync')], <<<'JS'
        const ws = await open(args.ticket);
        sendBatch(ws, { renames: [['composer.json', 'moved.json']] });

        done({ error: await nextJson(ws) });
        JS);

    expect($result['error']['message'])->toContain("wasn't sent by sync")
        ->and(File::exists("{$this->appDir}/composer.json"))->toBeTrue();
})->group('WT-003');

test('exec runs a command in the app\'s folder with its environment, and sends its output and exit code', function () {
    File::put("{$this->home}/.onedrop-env", "ONEDROP_PLATFORM_SETTING=from-the-platform\n");
    File::ensureDirectoryExists("{$this->appDir}/sub");

    $result = worktreeScenario($this->url, ['ticket' => ($this->ticket)('exec')], <<<'JS'
        const ws = await open(args.ticket);
        ws.send(JSON.stringify({
            type: 'exec',
            argv: ['bash', '-c', 'echo "out $PWD $ONEDROP_PLATFORM_SETTING $MINE"; echo err >&2; exit 3'],
            cwd: 'sub',
            env: { MINE: 'from the message' },
        }));

        done(await drain(ws));
        JS);

    expect($result['stdout'])->toBe('out '.realpath("{$this->appDir}/sub")." from-the-platform from the message\n")
        ->and($result['stderr'])->toBe("err\n")
        ->and($result['messages'])->toBe([['type' => 'exit', 'code' => 3]])
        ->and($result['closed']['code'])->toBe(1000);
})->group('WT-005');

test('exec passes input through until it ends', function () {
    $result = worktreeScenario($this->url, ['ticket' => ($this->ticket)('exec')], <<<'JS'
        const ws = await open(args.ticket);
        ws.send(JSON.stringify({ type: 'exec', argv: ['tr', 'a-z', 'A-Z'] }));
        ws.send(Buffer.concat([Buffer.from([0]), Buffer.from('shout\n')]));
        ws.send(JSON.stringify({ type: 'stdin_eof' }));

        done(await drain(ws));
        JS);

    expect($result['stdout'])->toBe("SHOUT\n")
        ->and($result['messages'])->toBe([['type' => 'exit', 'code' => 0]]);
})->group('WT-005');

test('a signal stops the command, and its exit code says which', function () {
    $result = worktreeScenario($this->url, ['ticket' => ($this->ticket)('exec')], <<<'JS'
        const ws = await open(args.ticket);
        ws.send(JSON.stringify({ type: 'exec', argv: ['sleep', '30'] }));
        await sleep(300);
        ws.send(JSON.stringify({ type: 'signal', name: 'SIGTERM' }));

        done(await drain(ws));
        JS);

    expect($result['messages'])->toBe([['type' => 'exit', 'code' => 143]]);
})->group('WT-005');

test('with tty the command runs on a terminal of the size asked for, which can be resized', function () {
    $result = worktreeScenario($this->url, ['ticket' => ($this->ticket)('exec')], <<<'JS'
        const ws = await open(args.ticket);
        ws.send(JSON.stringify({
            type: 'exec',
            argv: ['bash', '-c', 'test -t 0 && echo "tty $(stty size)"; read line; echo "size $(stty size)"'],
            tty: true,
            cols: 100,
            rows: 30,
        }));
        await sleep(500);
        ws.send(JSON.stringify({ type: 'resize', cols: 120, rows: 40 }));
        await sleep(200);
        ws.send(Buffer.concat([Buffer.from([0]), Buffer.from('go\r')]));

        done(await drain(ws));
        JS);

    expect($result['stdout'])->toContain('tty 30 100')
        ->and($result['stdout'])->toContain('size 40 120')
        ->and($result['messages'])->toBe([['type' => 'exit', 'code' => 0]]);
})->group('WT-005');

test('exec refuses a folder outside the app and a bad first message', function (array $message) {
    $result = worktreeScenario($this->url, ['ticket' => ($this->ticket)('exec'), 'message' => $message], <<<'JS'
        const ws = await open(args.ticket);
        ws.send(JSON.stringify(args.message));

        done(await drain(ws));
        JS);

    expect($result['messages'][0]['type'])->toBe('error')
        ->and($result['closed']['code'])->toBe(1008)
        ->and($result['stdout'])->toBe('');
})->with([
    'parent folder' => [['type' => 'exec', 'argv' => ['pwd'], 'cwd' => '../']],
    'absolute folder' => [['type' => 'exec', 'argv' => ['pwd'], 'cwd' => '/etc']],
    'no command' => [['type' => 'exec', 'argv' => []]],
    'not exec' => [['type' => 'manifest']],
])->group('WT-005');

test('sync and exec tickets need a valid signature', function () {
    $result = worktreeScenario($this->url, ['ticket' => worktreeTicket('wrong-key', ['p' => 'exec', 'exp' => time() + 60, 'u' => 1])], <<<'JS'
        done({ opened: (await open(args.ticket)) !== null });
        JS);

    expect($result['opened'])->toBeFalse();
})->group('WT-005');

test('app-logs shows the end of the app\'s output and of its recorded errors, or says there are none', function () {
    File::put("{$this->root}/server.log", implode("\n", range(1, 10))."\n");
    $env = ['ONEDROP_SERVER_LOG' => "{$this->root}/server.log", 'ONEDROP_APP_DIR' => $this->appDir];

    $none = Process::env($env)->run([base_path('docker/sandbox/app-logs'), '-n', '3']);
    File::ensureDirectoryExists("{$this->appDir}/.onedrop");
    File::put("{$this->appDir}/.onedrop/errors.log", '{"t":1,"k":"server","status":500}'."\n");
    $some = Process::env($env)->run([base_path('docker/sandbox/app-logs'), '-n', '3']);

    expect($none->successful())->toBeTrue()
        ->and($none->output())->toContain("8\n9\n10\n")
        ->and($none->output())->not->toContain("7\n")
        ->and($none->output())->toContain('(none)')
        ->and($some->output())->toContain('"status":500')
        ->and(Process::run([base_path('docker/sandbox/app-logs'), '--bogus'])->exitCode())->toBe(2);
})->group('WT-005');
