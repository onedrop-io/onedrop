# `onedrop local`: a full-stack address for every worktree, on this computer

LOCAL-001..006. Decisions in REQ.md, "Local stacks".

## The idea

OneDrop gives each git worktree a running copy of the app (WT-001..011), on OneDrop's cloud or this computer's
Docker, through an account, a project and a server. `onedrop local` is the minimal form of the same thing: one URL per
worktree, each a full stack with a copy of the main checkout's data, asleep when nobody uses it, run entirely on this
computer with no account and nothing sent anywhere.

```
onedrop local up      # in any worktree: its stack, and its address
→ http://fix-shares.platform.localhost:7400
```

## The rule

**OneDrop's own `onedrop` command and desktop app keep working exactly as before.** `onedrop local` lives beside them:
its own subcommands, its own containers (`onedrop-local-…`), registry (`stacks.json`), lock (`stacks.lock`) and port
(7400). The relay never reaches a local stack, and OneDrop's lists never show one.

## Pieces

`desktop/local` (crate `onedrop-local`) holds everything that runs sandboxes on this computer without OneDrop's API:

| Module              | What it does                                                                              | Used by                             |
| ------------------- | ----------------------------------------------------------------------------------------- | ----------------------------------- |
| `docker`            | the `docker` CLI: finding it, creating, waking, freezing, stopping, exec, ports           | OneDrop (relay) and `onedrop local` |
| `idle`              | the clock that freezes then stops unused containers                                       | both                                |
| `git`               | a repository's worktrees with git's stable ids                                            | both                                |
| `runner`            | one runner of OneDrop's projects per computer (`runner.lock`)                             | OneDrop                             |
| `backoff`, `config` | retry timing; the OneDrop folder (`ONEDROP_CONFIG_DIR`)                                   | both                                |
| `stacks`            | registry, names, addresses, making a stack (a copy of the main checkout's for a worktree) | `onedrop local`                     |
| `copy`              | cloning the main checkout's ignored files into a new worktree                             | `onedrop local`                     |
| `proxy`             | the address server: Host → stack, starting pages, wake on visit, sleep sweep              | `onedrop local`, `onedrop daemon`   |
| `watch`             | edits to a worktree's tracked files, which count as using its stack                       | `onedrop local`                     |

`desktop/core` re-exports `docker`, `git`, `idle`, `runner` and `backoff` under their old paths, so OneDrop's code
didn't change. `desktop/cli/src/local.rs` has the commands.

## A stack

- One container per worktree, from OneDrop's sandbox image (`stacks.json`'s `image` overrides it), named
  `onedrop-local-<repository>-<worktree>`, labelled `onedrop.local=1` plus its repository, worktree and folder.
- The worktree at `/workspace`; for a linked worktree, the repository's git folder at its own path too, so the
  worktree's `.git` file resolves. `safe.directory=*` so git works whatever the files' owner.
- Docker inside (sysbox when the computer has it, else privileged) on a named volume `<container>-docker`, which is
  what a new worktree copies.
- `start.sh` runs `/workspace/.onedrop/dev` on `$PORT` (8000). Addresses go through the sandbox's proxy
  (`host-proxy.mjs`, `PROXY_PORT` 8081, published on a free 127.0.0.1 port), so `.onedrop/routes.json` works. Each
  container has its own network, so each copy's Compose services keep their usual ports.
- `up` (and a waking visit) restarts the app if the placeholder runs while `.onedrop/dev` exists (`START_APP`).
- Only the folder's files reach it: no OneDrop settings, no computer credentials (AWS, GitHub, registries).

## A new worktree's stack

With the stack's making lock held (`stacks/<container>.lock`, so `up` and a visit never make it twice), two passes
that know nothing about the app:

1. While the main checkout's stack still runs, at once: clone every ignored file into the worktree
   (`git ls-files --others --ignored --directory`, skipping `.git`, files already there and other worktrees inside the
   repository; `clonefile()` per entry on macOS, `cp -a --reflink=auto` elsewhere), and, unless the Docker data can be
   snapshotted, copy its volume with a helper container (`cp -a --reflink=auto`, as root).
2. Freeze the main checkout's stack, if it runs.
3. At once: clone again what changed since step 1 began (change time, `copy::catch_up`), clone new ignored paths,
   remove gone ones; and snapshot the Docker data (btrfs subvolume) or catch it up (`rsync -a --delete`).
4. Unfreeze the main checkout's stack, then create the worktree's.

### Docker data snapshots

Where Docker's disk is btrfs (OrbStack; Linux on btrfs), a stack's `-docker` volume is a btrfs subvolume, made so
before its container first starts (`create`), or converted once when a main checkout's stack made before starts from
stopped (`convert`). A worktree's is then a snapshot of the main checkout's (`snapshot`): no data copied. The calls
(`stacks::BTRFS`) run in a privileged helper with Docker's volumes folder at `/vols`, using the sandbox image's Python
ioctls. Anything else (ext4, Windows, a failed call) copies.

### Docker inside, ready first

`start.sh` waits for Docker inside to answer before starting `.onedrop/dev` (`onedrop-docker-ready`). On an image
without that, `onedrop local` waits after a container starts and restarts the app (`START_APP`).

The main checkout's stack is made fresh. A worktree whose repository's main checkout never ran still gets the files.

## Addresses

`http://<worktree>.<repository>.localhost:<port>`; `http://<repository>.localhost:<port>` is the main checkout. The
proxy finds the stack from the Host header (registry → git worktrees → label), then:

- no container: make it in the background, show "Starting…" with the step, reload every 2 s;
- asleep or stopped: wake it, same page;
- running: pass the request on; if the app closes without answering (Docker's published port with nothing listening),
  show "Starting…" instead.

A stack sleeps by OneDrop's rule (SBX-007): frozen 30 s after its last use or hold, stopped 10 minutes after freezing.
Use is every request through its address (later ones on a kept-alive connection too; not WebSocket traffic) and any
change to a file git doesn't ignore in its worktree (`watch`: FSEvents/ReadDirectoryChangesW recursively, inotify on
the folders git tracks files in; an edit unfreezes a frozen stack). Holds are `exec`/`shell`, a shared lock on
`stacks/<container>.hold`. A visit to a frozen stack unfreezes it and passes straight through. A sweep every 10 s reads
Docker's list and brings the clock in line (`idle::observed`: a stack woken by `up`, a command or `docker` sleeps
again), renews held stacks, updates the watched worktrees and removes stacks whose worktree has been gone 10 minutes.

Whoever holds `stacks.lock` serves: `onedrop local serve` (foreground; `up` and `open` start it detached, logging to
`local.log`), or `onedrop daemon` once `stacks.json` lists a repository.

## Commands

`up`, `down [--yes]`, `stop`, `ls|status [--json]`, `url`, `open`, `exec -- …`, `shell`, `logs [-f] [-n N]`, `serve`.

## Tests

- `cargo test -p onedrop-local`: names, registry, addresses, `docker run` arguments, the ignored-file copy against a
  real git repository, the proxy's pass-through and starting pages, the locks.
- `RUN_DOCKER_TESTS=1 cargo test -p onedrop-local --test docker`: real Docker and the sandbox image: a visit makes the
  main checkout's stack, a worktree's visit copies its files and Docker data, git works inside, a frozen stack wakes.
- Manual: `docs/testing/local.mdx`.

## Later

- The desktop app shows local stacks and their addresses (it already runs the same crates).
- Optional OneDrop integration: send a local stack's worktree to OneDrop when the laptop runs out of room.
