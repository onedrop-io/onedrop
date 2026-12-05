<?php

use Illuminate\Support\Facades\Process;
use Tests\TestCase;

uses(TestCase::class);

/**
 * The links shell-keys.js finds on the given screen rows (1-based), run by Node against a stand-in for ttyd's xterm.
 *
 * @param  list<string|array{text: string, wrapped: bool}>  $rows
 * @param  list<int>  $ask
 * @return array{links: array<int, list<array{text: string, from: list<int>, to: list<int>}>>, first: bool}
 */
function shellLinks(int $cols, array $rows, array $ask): array
{
    $script = base_path('docker/sandbox/shell-keys.js');
    $program = <<<'JS'
        const fs = require('fs');
        const vm = require('vm');
        const { cols, rows, ask, script } = JSON.parse(fs.readFileSync(0, 'utf8'));
        const lines = rows.map((row) => typeof row === 'string' ? { text: row, wrapped: false } : row);
        const ttydLinks = { provideLinks: (y, callback) => callback(undefined) };
        const term = {
            cols,
            options: {},
            buffer: { active: { getLine: (y) => lines[y] && {
                isWrapped: lines[y].wrapped,
                getCell: (x) => ({ getWidth: () => 1, getChars: () => (lines[y].text[x] ?? '').trim() }),
            } } },
            _core: { _linkProviderService: { linkProviders: [ttydLinks] } },
            registerLinkProvider(provider) { this._core._linkProviderService.linkProviders.push(provider); },
        };
        globalThis.window = { term, addEventListener() {}, parent: { postMessage() {} } };
        globalThis.document = { createElement: () => ({}), head: { append() {} }, documentElement: { classList: { toggle() {} } }, body: { style: {} } };
        vm.runInThisContext(fs.readFileSync(script, 'utf8'));
        setTimeout(() => {
            const providers = term._core._linkProviderService.linkProviders;
            const links = {};
            for (const row of ask) {
                providers[0].provideLinks(row, (found) => {
                    links[row] = (found ?? []).map((link) => ({
                        text: link.text,
                        from: [link.range.start.x, link.range.start.y],
                        to: [link.range.end.x, link.range.end.y],
                    }));
                });
            }
            console.log(JSON.stringify({ links, first: providers[0] !== ttydLinks && providers.length === 2 }));
            process.exit(0);
        }, 300);
        JS;

    $result = Process::input(json_encode(compact('cols', 'rows', 'ask', 'script')))->run(['node', '-e', $program]);

    expect($result->successful())->toBeTrue($result->errorOutput());

    return json_decode($result->output(), true);
}

test("the Shell links a sign-in URL that tmux drew across several rows as one link, ahead of ttyd's own", function () {
    $address = 'https://claude.ai/oauth/authorize?code=true&client_id=9d1c250a&scope=user%3Ainference&state=abc123';

    $result = shellLinks(40, [
        'Browser didn\'t open? Use the url below',
        substr($address, 0, 40),
        substr($address, 40, 40),
        substr($address, 80),
        '',
        'Paste code here if prompted >',
    ], [2, 3, 4, 6]);

    $link = ['text' => $address, 'from' => [1, 2], 'to' => [strlen($address) - 80, 4]];

    expect($result['first'])->toBeTrue()
        ->and($result['links'][2])->toBe([$link])
        ->and($result['links'][3])->toBe([$link])
        ->and($result['links'][4])->toBe([$link])
        ->and($result['links'][6])->toBe([]);
})->group('TAB-001');

test('the Shell joins rows indented like the first, and rows xterm itself wrapped', function () {
    $result = shellLinks(20, [
        '  https://example.co',
        '  m/a/very/long/pa',
        '  th',
        'https://example.com/',
        ['text' => 'next', 'wrapped' => true],
    ], [3, 5]);

    expect($result['links'][3][0]['text'])->toBe('https://example.com/a/very/long/path')
        ->and($result['links'][3][0]['from'])->toBe([3, 1])
        ->and($result['links'][5][0]['text'])->toBe('https://example.com/next');
})->group('TAB-001');

test("the Shell doesn't join a URL that ends before the right edge to the next row", function () {
    $result = shellLinks(40, [
        'see https://example.com/docs',
        'for more',
    ], [1, 2]);

    expect($result['links'][1])->toBe([['text' => 'https://example.com/docs', 'from' => [5, 1], 'to' => [28, 1]]])
        ->and($result['links'][2])->toBe([]);
})->group('TAB-001');
