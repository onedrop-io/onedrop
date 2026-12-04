<?php

use Illuminate\Support\Facades\Process;
use Tests\TestCase;

uses(TestCase::class);

/**
 * Run mcp-config.mjs in Node: `$code` is the body of a function of `m` (the module) and `input`, whose return value
 * comes back decoded.
 */
function mcpConfig(string $code, mixed $input = null): mixed
{
    $module = base_path('docker/sandbox/mcp-config.mjs');
    $result = Process::input(json_encode($input))->run([
        'node', '--input-type=module', '-e',
        "import * as m from '{$module}';"
        ."let raw = ''; process.stdin.on('data', (chunk) => raw += chunk);"
        ."process.stdin.on('end', () => { const input = JSON.parse(raw); const run = (m, input) => { {$code} }; console.log(JSON.stringify(run(m, input) ?? null)); });",
    ]);

    expect($result->successful())->toBeTrue($result->errorOutput());

    return json_decode($result->output(), true);
}

$servers = [['name' => 'sentry', 'url' => 'https://app.test/sandbox-mcp/1/2']];

test('the platform\'s servers are read, with malformed ones left out and the callback address applied', function () {
    $servers = mcpConfig('return m.mcpServers(input, (url) => url.replace("https://app.test", "https://tunnel.test"));', json_encode([
        ['name' => 'sentry', 'url' => 'https://app.test/sandbox-mcp/1/2'],
        ['name' => 'Bad Name', 'url' => 'https://app.test/x'],
        ['name' => 'no-url'],
        ['name' => 'file', 'url' => 'file:///etc/passwd'],
    ]));

    expect($servers)->toBe([['name' => 'sentry', 'url' => 'https://tunnel.test/sandbox-mcp/1/2']])
        ->and(mcpConfig('return m.mcpServers(input);', 'not json'))->toBe([])
        ->and(mcpConfig('return m.mcpServers(input);', ''))->toBe([]);
})->group('AGT-021');

test('Claude Code gets an --mcp-config with the run\'s token', function () use ($servers) {
    expect(mcpConfig('return m.claudeMcpConfig(input, "run-token");', $servers))->toBe([
        'mcpServers' => ['sentry' => [
            'type' => 'http',
            'url' => 'https://app.test/sandbox-mcp/1/2',
            'headers' => ['Authorization' => 'Bearer run-token'],
        ]],
    ]);
})->group('AGT-021');

test('Codex gets -c overrides that read the token from the environment', function () use ($servers) {
    expect(mcpConfig('return m.codexMcpArgs(input);', $servers))->toBe([
        '-c', 'mcp_servers.sentry={ url = "https://app.test/sandbox-mcp/1/2", bearer_token_env_var = "APP_EVENTS_TOKEN" }',
    ]);
})->group('AGT-021');

test('OpenCode gets remote servers with its own OAuth off and the token from the environment', function () use ($servers) {
    expect(mcpConfig('return m.opencodeMcp(input);', $servers))->toBe([
        'sentry' => [
            'type' => 'remote',
            'url' => 'https://app.test/sandbox-mcp/1/2',
            'enabled' => true,
            'oauth' => false,
            'headers' => ['Authorization' => 'Bearer {env:APP_EVENTS_TOKEN}'],
        ],
    ]);
})->group('AGT-021');
