---
name: onedrop
description: Working in a git worktree that OneDrop runs: the app's whole stack (database, queues, services) runs in the worktree's own copy on OneDrop, at its own address, not on this computer. Use when checking a change in the running app, running tests, migrations or the app's scripts, reading the app's logs or errors, when a page says "Starting…", or when asked to set a project up to run on OneDrop.
---

# Working in a OneDrop worktree

This repository is linked to OneDrop. Every git worktree of it has its own task on OneDrop: a copy of the whole app (its services, dependencies and a copy of the data) with its own address. Your edits reach that copy by themselves within a second or two; nothing needs pushing, committing or restarting for them.

Ask `onedrop url` (or the `onedrop_url` tool) for this worktree's address, and `onedrop status` for the state of every worktree.

## Check your work at the worktree's address

- Open the worktree's address to check a change, never a server you start here. The stack isn't installed on this computer, and doesn't need to be.
- Don't install or start the app's services locally (databases, Redis, Elasticsearch, queues, `docker compose up`, `npm run dev`, `php artisan serve`). They already run in the copy, with its data.
- A copy that nobody used for a while sleeps. Opening its address wakes it: the page says **Starting…** and reloads by itself in a few seconds. The first visit to a new worktree makes its copy, which takes longer. Wait; don't treat it as an error.

## Run commands in the copy

Run anything that needs the app's stack with `onedrop exec` (or the `onedrop_exec` tool), from anywhere in the worktree:

```bash
onedrop exec -- php artisan test --filter=ShareReport
onedrop exec -- npm test -- src/report.test.ts
onedrop exec -- php artisan migrate
onedrop exec -- bundle exec rails db:migrate
```

- It sends any changes not yet sent, wakes the copy if it sleeps, and runs the command in the app's folder there with the app's environment. Its output and exit code are the command's.
- Run only the tests for what you changed, as you would locally.
- Commands that only read or change files (git, grep, formatting, linters with no services) run here, as usual.
- Make new files here, not in the copy: generators run through `onedrop exec` (`make:migration`, `rails g`) write into the copy, and the copy's files never come back. Write the file in the worktree yourself, or run the generator and copy its output back by hand.
- `onedrop shell` opens an interactive shell in the copy for a person; agents use `onedrop exec`.

## After changing dependencies or migrations

When you change a lockfile, migrations, Docker or Compose files, the toolchain's version or `.onedrop/`, the copy starts the app again by itself once the change arrives: it installs dependencies and runs migrations. Check `onedrop status` until the worktree says it's running again before opening the address or running tests.

## When something fails

- `onedrop logs` (or `onedrop_logs`) shows the app's output and the errors its pages recorded (server errors, errors in the browser, the app not answering). Read it before guessing.
- `onedrop status` says why a copy couldn't be made, started again or synced.
- A worktree that says **waiting** is over the project's limit of copies; it gets one when another worktree's copy is removed.
- A command that says the folder isn't in a linked repository: the user runs `onedrop link` in the repository first.

## Git stays here

Commit, push and open pull requests from the worktree, as usual. OneDrop follows the worktree; a pull request from its branch gets its own preview link.

## Setting a project up to run (when asked)

A project that runs only on the user's computer (local only) is set up without OneDrop's AI. When the user asks you to set it up, write `.onedrop/dev` in the repository: an executable script that installs dependencies, runs migrations and starts the app in the foreground on the port in `$PORT`, the same way every time it runs. Start from what the repository already has (a Compose file, a devcontainer, a `Procfile`, its README). Then check it with `onedrop exec -- .onedrop/dev` and the worktree's address.

## Sharing

`onedrop_share_link` makes a link to this worktree's app that anyone can open, where the project allows it (not for a project kept on this computer only). Only make one when the user asks.
