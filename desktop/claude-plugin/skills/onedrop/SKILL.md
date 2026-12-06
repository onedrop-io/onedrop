---
name: onedrop
description: Working in a git repository that `onedrop` runs: every worktree has its own running copy of the app's whole stack (database, queues, services, a copy of the data) at its own address, in this computer's Docker or on OneDrop. Use when checking a change in the running app, running tests, migrations or the app's scripts, reading the app's logs or errors, when a page says "Starting…" or shows a placeholder, or when asked to set a project up to run with onedrop (most start by themselves; `.onedrop/dev` when they don't).
---

# Working with onedrop

Every git worktree of this repository has its own copy of the whole app (its services, dependencies and a copy of the data) at its own address. The copy runs in one of two places, and the commands are the same in both:

- **This computer's Docker**, for a repository that isn't linked to OneDrop (it started with `onedrop up`). The copy uses the worktree's own files, so your edits are in it at once. Addresses look like `http://<worktree>.<repository>.localhost:7400` and only open on this computer.
- **OneDrop**, for a repository linked with `onedrop link`. Your edits reach the copy by themselves within a second or two; nothing needs pushing, committing or restarting.

`onedrop url` (or the `onedrop_url` tool) gives this worktree's address, and `onedrop status` every worktree's.

## Check your work at the worktree's address

- Open the worktree's address to check a change, never a server you start yourself. Don't install or start the app's services on this computer (databases, Redis, queues, `docker compose up`, `npm run dev`, `php artisan serve`): the copy runs them, with its data.
- A copy nobody used for a while sleeps. Opening its address (or `onedrop exec`) wakes it, sometimes behind a **Starting…** page that reloads by itself. The first visit to a new worktree makes its copy from the main checkout's, which takes longer. Wait; don't treat it as an error.

## Run commands in the copy

Run anything that needs the app's stack with `onedrop exec` (or the `onedrop_exec` tool), from anywhere in the worktree:

```bash
onedrop exec -- php artisan test --filter=ShareReport
onedrop exec -- npm test -- src/report.test.ts
onedrop exec -- bundle exec rails db:migrate
```

- It runs the command in the app's folder in the copy, waking it if it sleeps. Its output and exit code are the command's.
- Run only the tests for what you changed, as you would anyway.
- Commands that only read or change files (git, grep, formatting, linters with no services) run here, as usual.
- On OneDrop, make new files here, not in the copy: a generator run through `onedrop exec` writes into the copy, and the copy's files never come back. (In this computer's Docker the copy uses the worktree's files, so they do.)
- `onedrop shell` is an interactive shell in the copy, for a person; agents use `onedrop exec`.

## After changing dependencies or migrations

On OneDrop, a changed lockfile, migration, Docker or Compose file, toolchain version or `.onedrop/` starts the app again by itself: check `onedrop status` until the worktree says it's running before opening the address. In this computer's Docker, run the install or migration yourself with `onedrop exec`.

## When something fails

- `onedrop logs` (or `onedrop_logs`) shows the app's output (and, on OneDrop, the errors its pages recorded). Read it before guessing.
- `onedrop status` says why a copy couldn't be made or started.
- On OneDrop, a worktree that says **waiting** is over the project's limit of copies; it gets one when another worktree's copy is removed. A command that says the folder isn't in a linked repository means the user runs `onedrop link` there first.

## Setting a project up: `.onedrop/dev`

Most apps need nothing: a copy with no `.onedrop/dev` starts the app the usual way for its kind, when there's exactly one. The list is short on purpose; anything else is yours to set up:

- **Docker Compose with the app in it** (a service built from, or mounting, the repository): `docker compose up`, showing the app's web port.
- **Node** (`package.json`'s `dev`, else `start`) and **Deno** (`deno.json`'s `dev` task).
- **Laravel** (`artisan`), **Symfony** and other PHP (`public/index.php`): Composer's packages, Laravel's `.env`, key, migrations, assets and queue.
- **Django** (`manage.py`), **FastAPI**, **Starlette**, **Flask**: packages (uv, Poetry, `requirements.txt`) in a virtualenv outside the folder.
- **Rails** (`bin/rails`, with `db:prepare` and `Procfile.dev`'s watchers), **Rack** (`config.ru`), **Jekyll**.
- **Go** (one main package) and **Rust** (one binary), restarted on every change; **Phoenix**; **Spring Boot** (with `mvnw`/`gradlew`); **.NET** (one project); **Hugo**; a static `index.html`.
- Before any of these, the repository's own Compose services (databases, Redis), when its Compose file doesn't run the app.

Languages the copy lacks (Ruby, Rust, Java, Elixir, .NET) install on first use at the version the repository pins. The app's output (`onedrop logs`) starts with the line saying which way it chose, and `onedrop up` prints it.

That's a guess from the repository's files, so when you set a project up or the app misbehaves, check it rather than trusting it:

1. Open the address and use the app the way a person would: pages load, sign-in works, there's data to see, background jobs run. `onedrop logs` shows what started and any errors.
2. If it works, you're done: don't write `.onedrop/dev` for an app that starts on its own.
3. Write `.onedrop/dev` when something has to happen that the repository's files don't say: the app could start more than one way (the address says why), it needs seed data, a second server or worker, a build first, environment variables or a step from the README. Start from what onedrop ran (`onedrop exec -- cat /tmp/onedrop-app-start.sh`) and add what's missing, or read what the repository has (Compose file, devcontainer, `Procfile`, `package.json` scripts, README) for a kind onedrop doesn't know.
4. `.onedrop/dev` is executable (`chmod +x`): it installs dependencies, runs migrations and starts the app in the foreground on `$PORT`, listening on `0.0.0.0`, the same way every time it runs (so it must cope with being run again). Docker runs inside the copy, so it can `docker compose up -d` the app's services (databases, Redis) before starting the app.
5. Run `onedrop up` and check the app again at the address, then commit the script so every worktree, teammate and OneDrop's cloud runs it. It always wins over the guess.

A sketch for a Node app with a Postgres service in Compose that needs its data seeded:

```bash
#!/usr/bin/env bash
set -euo pipefail
docker compose up -d db
npm ci
npm run migrate
npm run seed
exec npm run dev -- --host 0.0.0.0 --port "$PORT"
```

## Git stays here

Commit, push and open pull requests from the worktree, as usual. On OneDrop, a pull request from its branch gets its own preview link.

## Sharing

On OneDrop, `onedrop_share_link` makes a link to this worktree's app that anyone in the project can open (not for a project kept on this computer only). Only make one when the user asks. Addresses in this computer's Docker only open here; to share them the user links the repository to OneDrop (`onedrop link`), which is their call.
