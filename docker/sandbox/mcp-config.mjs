// The project owner's MCP servers (AGT-021), as each agent takes them for one run. The platform sends them in
// APP_MCP as JSON: [{ name, url }], each url being OneDrop's proxy for that server. The proxy adds the server's
// sign-in or key, so the only secret here is the run's own events token (APP_EVENTS_TOKEN), which stops working
// when the run ends. Nothing is written to the home folder: the user's own servers there are left as they are.

const NAME = /^[a-z0-9][a-z0-9-]{0,63}$/;

// The servers from APP_MCP; anything malformed is left out rather than stopping the run.
export function mcpServers(json, current = (url) => url) {
    let servers;

    try {
        servers = JSON.parse(json || '[]');
    } catch {
        return [];
    }

    if (!Array.isArray(servers)) {
        return [];
    }

    return servers
        .filter(
            (server) =>
                server &&
                typeof server.name === 'string' &&
                NAME.test(server.name) &&
                typeof server.url === 'string' &&
                /^https?:\/\//.test(server.url),
        )
        .map((server) => ({ name: server.name, url: current(server.url) }));
}

// Claude Code's `--mcp-config` file, with the token written in (the file is the run's own, readable only by us).
export function claudeMcpConfig(servers, token) {
    return {
        mcpServers: Object.fromEntries(
            servers.map(({ name, url }) => [
                name,
                {
                    type: 'http',
                    url,
                    headers: { Authorization: `Bearer ${token}` },
                },
            ]),
        ),
    };
}

// Codex's `-c` overrides: one inline table per server, reading the token from the environment.
export function codexMcpArgs(servers, tokenVariable = 'APP_EVENTS_TOKEN') {
    return servers.flatMap(({ name, url }) => [
        '-c',
        `mcp_servers.${name}={ url = ${JSON.stringify(url)}, bearer_token_env_var = ${JSON.stringify(tokenVariable)} }`,
    ]);
}

// OpenCode's `mcp` config, reading the token from the environment; its own OAuth is off, since the proxy signs in.
export function opencodeMcp(servers, tokenVariable = 'APP_EVENTS_TOKEN') {
    return Object.fromEntries(
        servers.map(({ name, url }) => [
            name,
            {
                type: 'remote',
                url,
                enabled: true,
                oauth: false,
                headers: { Authorization: `Bearer {env:${tokenVariable}}` },
            },
        ]),
    );
}
