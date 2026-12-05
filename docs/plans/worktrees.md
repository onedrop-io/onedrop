# Plan: A running copy of the app for every local worktree (WT-001..010)

Status: specified 2026-12-04, not started. Spec: `SPEC.md` WT-001..010. Decisions: `REQ.md`, "Worktrees from your computer".

Developers run their own agents (Claude Code, Codex, Cursor…) in git worktrees on their computer. OneDrop turns
each worktree into a task with its own copy of the whole stack and its data, an address that sleeps and wakes, a
Shell and the Tools panels, in OneDrop's cloud or in the computer's own Docker, optionally with nothing passing
through OneDrop. The worktree is the source of truth; files flow one way, from the worktree to its task.

```
worktree on disk ──(onedrop engine: watch git + files)──▶ task copy (cloud sandbox, or this computer's Docker)
        ▲                                                         │
  developer's agent  ◀── hook + skill + `onedrop mcp` ──  address, Shell, Tools, logs, exec
```

The test case is `~/www/pixwel/platform2` (see `docker-compose-projects.md`): Compose with Mongo, Elasticsearch,
Redis, ElasticMQ, GraphQL and nine workers, which OneDrop already runs and copies per task.

## What already exists and gets reused

- Task copies with Main's stack and data, for any stack (TASK-003, `app/Sandbox/TaskCopies.php`, `docker/sandbox/fork`).
- Starting a task from a branch with no agent, reinstalling dependencies whose lockfile changed (TASK-005, TASK-006).
- Deciding whether a change needs more than the running app picking it up (TASK-003's rule in `TaskCopies`).
- Sleep and wake, "Starting…" at the gateway (SBX-007, `Gateway`, the Cloudflare Worker).
- Running sandboxes in the computer's Docker (DESK-010): `desktop/src-tauri/src/docker.rs`, `relay.rs`, `idle.rs`,
  the `DeviceRelay` Durable Object.
- Sign-in with PKCE and a keychain token (`sign_in.rs`, `api.rs`), the tunnel into a sandbox (`tunnel.rs`,
  `docker/sandbox/tunnel.mjs`, `DesktopTunnel`), the SSH proxy (`ssh_proxy.rs`).
- Pull request preview links (GIT-027), preview error log (`.onedrop/errors.log`, ERR).

## The pieces

### 1. Shared Rust crate and the `onedrop` command (WT-001, WT-005, WT-006)

- Make `desktop/` a Cargo workspace: `desktop/core` (library), `desktop/cli` (the `onedrop` binary),
  `desktop/src-tauri` (the app, depending on `core`).
- Move into `core`: sign-in and token storage, the API client, the tunnel client, the SSH proxy, and the
  computer's sandbox runner (`docker.rs`, `relay.rs`, `idle.rs`), so the command runs the computer's projects
  without the app.
- One runner per computer: a lock file in the user's OneDrop folder; the desktop app takes over (asks the
  command's background service to hand off) when it opens.
- Commands: `login [--device] [--server]`, `logout`, `link [--main] [--here|--cloud] [--local-only]`, `unlink`,
  `status`, `url`, `open`, `exec -- …`, `shell`, `logs`, `context` (the hook's text), `mcp` (stdio MCP server),
  `agents` (set up agents), `daemon` (the engine; installed as a launchd agent, systemd user unit, or Windows
  scheduled task by `link`).
- Settings on the computer (linked folders, their projects): `~/.config/onedrop/` (platform equivalent), never
  the repository.
- Device sign-in for headless machines: a new `device code` grant beside the PKCE one (server side, below).
- Distribution: Homebrew tap and an install script on the site; the desktop app's "Install the onedrop command"
  links its bundled binary onto the PATH. Built by the desktop release workflow (`desktop.yml`) for the same targets.

### 2. The sync engine (WT-002, WT-003, WT-004)

In `core`, run by `onedrop daemon` or the desktop app.

- **Worktrees:** watch each linked repository's `.git/worktrees/` (and `git worktree list --porcelain` on start).
  A worktree's identity is its admin folder name in `.git/worktrees/<id>` plus the repository's link: stable across
  branch switches and `git worktree move`. New → register with the server; gone 10 minutes → remove.
- **Files:** watch the worktree (`notify` crate); the set to send is `git ls-files -co --exclude-standard`,
  refreshed on `.gitignore` or index changes. Changes are debounced (~200 ms) and batched.
- **Protocol:** on connect, ask the copy for its manifest (path → size, mtime, hash) of files sync sent before;
  send a batch (a tar stream of changed files with modes and symlinks, plus a list of deletions and renames).
  The receiver applies each file atomically (write to a temp file, rename) and records what it holds.
- **Receiver in the sandbox:** `docker/sandbox/sync.mjs`, a tool file (copied by the Dockerfile into
  `/opt/onedrop`, picked up by `SandboxTools`, no new image), reached over the existing tunnel (DESK-007) on a
  `sync` channel. It keeps its manifest outside the app's folder (`~/.onedrop/sync.json`) and only deletes files
  in it, so files the copy made itself are never touched.
- **Asleep:** while the task's copy sleeps (or doesn't exist yet), the engine just records pending paths.
  When the copy wakes, the server tells the engine (below); the engine sends everything pending and reports
  done; the gateway holds the first request behind "Starting…" until then, or 15 seconds, whichever comes first.
  `onedrop exec` sends pending changes and waits before running.
- **Restart:** after a batch, the server-side rule from TASK-003 (lockfiles, migrations, Docker/Compose files,
  toolchain versions, `.onedrop/`) decides; when it matches, the task restarts its app (`.onedrop/dev`), removing
  a dependency folder whose lockfile changed (TASK-005's code). No agent.
- **On this computer:** the same protocol, sent straight to the local container (through the runner, not the
  network or the tunnel).

### 3. Server (Laravel)

- **Schema:** on `tasks`: `worktree_key` (unique per project: computer token id + git worktree id),
  `worktree_path` (shown), `worktree_branch`, `sync_state`, `synced_at`, `sync_error`. A task with a
  `worktree_key` follows a worktree. On `projects`: `local_only` (WT-007) and the link's main-checkout flag.
- **API** (`routes/api.php`, Sanctum, the computer's token, `RequireTwoFactor`):
    - `GET projects/lookup?remote=` and `POST projects` from a link (reusing PRJ-009's import, or a project from
      uploaded files when there's no remote).
    - `POST/PATCH/DELETE projects/{project}/worktrees` (register, rename on branch switch, remove).
    - `POST tasks/{task}/sync` (state reports), `POST tasks/{task}/exec`, `GET tasks/{task}/logs`.
    - `POST device/code`, `POST device/token` (device sign-in).
- **Copy on first use:** a worktree's task is made without a copy; the gateway's wake path and `exec` make it
  (TASK-003's job), as a sleeping sandbox is woken today. The copy starts from Main with the branch when it's on
  the remote (TASK-005), else Main's files, then the engine's first full sync.
- **Telling the engine a copy woke:** the computer's control connection. Hosted installs: the `DeviceRelay`
  Durable Object the desktop app already holds open, which the command's daemon opens too. Self-hosted installs
  (Caddy, no Worker): Reverb, which the app already configures for broadcasting, on a private channel per computer.
- **Limits and billing:** worktree tasks go through the existing task-copy limit and sandbox-time accounting; a
  waiting worktree is a task with no copy and a "waiting for a free copy" state, served in order.
- **Read-only from OneDrop (WT-009):** the chat composer, the Files editor, Apply/Update from Main and agent runs
  are refused for a task with a `worktree_key`, in the controllers and the policy, with the page saying why.
- **Local only (WT-007):** the project's `local_only` turns off share links, PR preview links, publishing,
  Hosting, agent runs, backups and snapshots to OneDrop, and the gateway routes for its sandboxes; the web pages
  show why. The desktop app's frames for such a project point at the engine's local proxy.

### 4. Local addresses (WT-007)

- The engine serves `http://<task>.<project>.localhost:<port>` on 127.0.0.1 (one port, chosen once, kept in
  settings), proxying HTTP and WebSockets to the task's container on this computer, and the Shell and desktop
  frames for the desktop app.
- A request to a sleeping task wakes it through the runner and holds the request behind a local "Starting…"
  page; the engine reports the visit to the server (task id and time only) so SBX-007's rules keep working.

### 5. Agents (WT-008)

- Claude Code plugin (in a OneDrop plugin marketplace): a `SessionStart` hook running `onedrop context`, the
  `onedrop` skill, and the `onedrop mcp` server.
- `onedrop agents`: installs the plugin for Claude Code; adds `onedrop mcp` to Codex's and Cursor's MCP settings
  and the skill to their skill folders; prints how for anything else. Per user, never the repository.
- `onedrop context` prints nothing outside a linked worktree; inside one, the address, that the stack runs there,
  and `onedrop exec`.
- MCP tools: `url`, `status`, `exec`, `logs` (app output and `.onedrop/errors.log`), `share_link` (not for
  local-only projects).
- The skill lives with the others in `.ai/skills` (named for the product, not `phishy-`: it's shipped to users).

### 6. Web app and desktop app (WT-009, WT-010)

- Board and sidebar: a worktree task shows the computer and folder it follows and its sync state; its page shows
  the offline notice (WT-003) and the read-only notice (WT-009).
- Desktop app: runs the engine; "Link a folder"; menu bar list of worktrees with address, copy and sync state;
  "Install the onedrop command".

## Tests

- Pest feature tests per spec ID (`->group('WT-00N')`): lookup/link, worktree register/rename/remove (10-minute
  grace), copy made on first use and limit waiting, sync state reports, restart rule, read-only refusals,
  local-only switches off each listed route, device sign-in.
- `FakeSandboxProvider` answers the sync receiver's and restart commands; a fake engine in tests posts what the
  real one would.
- Rust tests in `core`: the git file set, the manifest diff, batching, rename detection, held changes while asleep,
  the worktree identity across branch switch and move.
- `docker/sandbox/sync.mjs`: node tests for atomic apply, deleting only its own files, symlinks and modes.
- Real-Docker integration test (`RUN_DOCKER_TESTS=1`): link a repo with two worktrees, edit, see it in the copy.
- Browser test only for the critical flow it touches: opening a sleeping worktree task's address wakes it with the
  latest edit. Scenario: `worktrees` (a linked project with three worktree tasks in different states) for the board,
  the task page and the docs pictures.
- Manual checklist in `docs/testing/` (WT-001..010): install, link platform2, ten worktrees from Claude Code,
  sleep/wake with pending edits, offline computer, this-computer and local-only modes, the plugin in a session.

## Docs

- Public guide: "Your worktrees, live" (`guides/`): link a repo, worktrees become tasks, the agent setup, this
  computer and local-only. A recipe video later (VIDEO-001).
- Self-hosting tab: the Reverb channel for engines on self-hosted installs.

## Open questions

- Large repositories: the first full sync of a big worktree (platform2's tracked files) should go as one tar
  stream; check its time over a slow uplink, and whether starting the copy from the remote branch (TASK-005) and
  sending only the difference covers most cases.
- A worktree with commits that aren't on the remote: the copy starts from Main's files and gets the worktree's
  whole file set; fine for correctness, slower on first open.
- Windows file watching and paths (`\`, case-insensitive names) in the file set and the protocol.
- How much of the Tools panels reads through the server today (database, files), for WT-007's "only in the desktop
  app, locally" path.

## Contract between the pieces

The server, the sandbox receiver and the engine are built against this; change it here first.

### API (`/api/v1`, Sanctum, the computer's token, `RequireTwoFactor`; JSON)

The computer is the token: `device_id` below is always the caller's token id, never sent.

- `GET me` → `{user: {id, name, email}, computer: {id, name}, organizations: [{id, name, slug}]}`.
- `GET projects/lookup?remote=<url>` → `{projects: [Project]}`: the user's projects (any organization) whose remote
  is the same repository (normalised: `git@github.com:a/b.git` = `https://github.com/a/b`).
- `POST projects/link` `{organization_id, name, remote: string|null, runs_on: "cloud"|"computer", local_only: bool,
main_checkout: bool}` → `Project` (201). A remote makes the project as PRJ-009 does; no remote makes an empty
  project whose Main is the main checkout (`main_checkout` forced true). `local_only` needs `runs_on: computer`.
- `PATCH projects/{project}/link` `{runs_on?, local_only?, main_checkout?}` → `Project`. `runs_on` moves the
  project (DESK-010) to this computer or the cloud.
- `DELETE projects/{project}/link?delete_tasks=0|1` → 204. Removes this computer's worktree tasks when asked.
- `GET projects/{project}/worktrees` → `{worktrees: [Worktree]}` (this computer's).
- `PUT projects/{project}/worktrees/{key}` `{path, branch: string|null, head: string|null, pushed: bool}` →
  `Worktree` (201 new, 200 updated). `key`: opaque, chosen by the engine, `[A-Za-z0-9._-]{1,120}`, unique per
  project and computer. A new key makes a task (no copy); a changed branch renames it.
- `DELETE projects/{project}/worktrees/{key}` → 204. The engine waits out the 10-minute grace before calling it.
- `GET tasks/{task}` → `Worktree`.
- `POST tasks/{task}/wake` → `Worktree`: makes the copy when there's none, wakes it, and holds the request up to
  50 s until it's running; still not running → 202 with the same body (call again).
- `POST tasks/{task}/tunnel` `{purpose: "sync"|"exec"}` → `{awake: bool, url: string|null, ticket: string|null,
device: {id, container}|null}`. Never wakes: asleep → `{awake: false, …nulls}`. `exec` needs `update` on the
  project; `sync` too.
- `POST tasks/{task}/sync` `{state: "synced"|"sending"|"waiting"|"offline"|"failed", files?: int, error?: string,
changed?: [path]}` → `{restart: bool}`. With `changed`, the TASK-003 rule decides whether the app is started
  again (it then is, by the server, `restart: true`).
- `POST device/code` (no auth) `{name}` → `{device_code, user_code, verification_uri, interval, expires_in}`;
  `POST device/token` (no auth) `{device_code}` → `{token}` once approved, else 428 `{error: "authorization_pending"}`
  / 410 expired. The page at `verification_uri` (`/device`) asks for the user code and names the computer.

`Project`: `{id, name, organization: {id, name, slug}, remote, runs_on: "cloud"|"computer", computer: {id, name}|null,
local_only, main_checkout, url}`.

`Worktree`: `{id (task id), key, title, branch, path, url (null when local_only), state: "no_copy"|"waiting"|
"starting"|"asleep"|"awake"|"failed", error, sync: {state, synced_at, error}, runs_on, device: {id, container}|null}`.
`waiting` = over the task-copy limit.

### Addresses

- A worktree task's address: `https://wt-<task id>-<slug>.<gateway domain>` (slug from the branch, ≤ 30 chars), stable
  for the task's life whichever copy serves it. The gateway checks it before published-app hosts. Signed-in people
  who can view the project get in, as for a preview. No copy → the copy is made and the page says "Starting…" and
  reloads; a copy that just woke shows "Starting…" until its sync reports `synced` (or 15 s).
- Local only: `http://<slug>-<task id>.<project slug>.localhost:<port>`, served by the engine on 127.0.0.1 (port
  kept in the computer's OneDrop settings, 7300 by default); the gateway refuses every address of a local-only project.

### Relay (server → computer, hosted installs)

- `POST /rpc/worktrees/flush` `{task_id}` over the computer's relay WebSocket: the engine sends what's pending for
  that task's worktree and answers `{ok: true, files: n}` (or `{ok: false, error}`). The server calls it (queued job,
  15 s timeout) when a worktree task's copy wakes or is made, then the job records `synced`.
- Installs without a relay: the engine asks for a `sync` ticket whenever files change and sends when the copy is
  awake; `onedrop exec` and `onedrop open` send first. A copy woken by someone else meanwhile shows what was last sent.

### Tunnel channels (`docker/sandbox/tunnel.mjs`, ticket payload `{p: "sync"|"exec", exp, u}`)

Same WebSocket as today (`/__onedrop/tunnel?ticket=…`); text frames are JSON, binary frames raw bytes.

**sync** (one per worktree while it sends). Paths are relative to the app's folder, `/`-separated, never absolute,
never `..`, never under `.git/`; the receiver refuses anything else.

- → `{"type": "manifest"}` ← `{"type": "manifest", "files": {"<path>": {"size", "mtime", "hash", "mode", "link"?}}}`:
  only files sync put there (its record, `~/.onedrop/sync.json`). `hash` is sha256 hex of the content (of the target
  for a symlink); `mode` the permission bits; `link` a symlink's target.
- → `{"type": "batch", "id", "deletes": [path], "renames": [[from, to]], "files": [{"path", "size", "mode", "hash",
"link"?}]}`, then binary frames holding the files' contents back to back in that order (symlinks: none). Each file
  is written to a temporary file and renamed into place; deletes only remove files in the record. ←
  `{"type": "applied", "id", "files": n}` or `{"type": "error", "id", "message"}`.
- ← `{"type": "error", "message"}` then close on anything malformed.

**exec**

- → `{"type": "exec", "argv": [..], "cwd": "<relative>"?, "env": {}?, "tty": bool, "cols"?, "rows"?}`; runs as the
  sandbox user in the app's folder with the app's environment.
- Output: binary frames `[1 = stdout | 2 = stderr][bytes]`; input: binary frames `[0][bytes]`;
  → `{"type": "stdin_eof"}`, `{"type": "resize", "cols", "rows"}`, `{"type": "signal", "name"}`;
  ← `{"type": "exit", "code"}` then close.
- `onedrop shell` is `exec` of the login shell with `tty: true`; `onedrop logs` is `exec` of the logs helper.

### Commands, MCP and settings (the engine)

- `onedrop login [--device] [--server URL] | logout | link [--main] [--here|--cloud] [--local-only] [--org SLUG] |
unlink [--delete-tasks] | status [--json] | url | open | exec [--] CMD… | shell | logs [-f] | context | mcp |
agents | daemon [--install|--uninstall]`.
- Settings: the platform config folder (`~/.config/onedrop`, `~/Library/Application Support/onedrop`,
  `%APPDATA%\onedrop`): `links.json` (repository common dir → project id, server), `local.json` (local proxy port).
  Token: the keychain entry the desktop app already uses (one sign-in per computer).
- MCP tools (`onedrop mcp`, stdio): `onedrop_url`, `onedrop_status`, `onedrop_exec {command, timeout_seconds?}`,
  `onedrop_logs {lines?}`, `onedrop_share_link` — all for the worktree of the server's working directory.

### Transfers that stay on the computer (WT-006, WT-007)

Task copies (`fork send` / `fork get`) and snapshots move through signed links on OneDrop's snapshot disk (R2).
Between two sandboxes on the same computer, and for every snapshot of a local-only project, they go through the
computer instead, with the same `fork`/`snapshot` scripts, which only see URLs:

- Relay RPC `POST /rpc/transfers/open` `{parts: n, keep: bool}` → `{id, put: [url], get: [url]}`: URLs on the
  computer's runner (an HTTP server the runner listens on, reachable from its containers at `host.docker.internal`,
  each URL carrying a random token), accepting one `PUT` per part and any number of `GET`s.
- `POST /rpc/transfers/close` `{id}` → `{ok}`: deletes the parts. `keep: true` (snapshots of local-only projects)
  keeps them in the runner's data folder until closed; `keep: false` transfers are deleted after an hour regardless.
- `GET /rpc/transfers` → `{transfers: [{id, bytes, keep, created_at}]}` (for pruning and the "This computer" panel).
- The server picks this transport (`ProjectSnapshots::transport`, `TaskCopies`) whenever both ends are device
  sandboxes on the same computer, and always for a local-only project; a local-only project never uses the disk.
