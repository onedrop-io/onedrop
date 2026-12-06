//! A full-stack address for every git worktree on this computer (LOCAL-001..007): what `onedrop` runs in a repository not linked to OneDrop. Each worktree runs
//! in its own sandbox container (the OneDrop sandbox image, with Docker inside for the app's own Compose stack), at
//! `http://<worktree>.<repository>.localhost:<port>`, started by a visit and asleep when nobody uses it. A new one
//! starts as a copy of the main checkout's: its ignored files (dependencies, settings, data) cloned in, and its Docker
//! data copied, while the main checkout's stack is frozen. Nothing here talks to OneDrop.
//!
//! Its Docker, git, sleep and runner modules are also what OneDrop's desktop app and `onedrop` command use to run
//! sandboxes on this computer (`onedrop-core` re-exports them).

pub mod backoff;
pub mod config;
pub mod copy;
pub mod docker;
pub mod git;
pub mod idle;
pub mod proxy;
pub mod runner;
pub mod stacks;
pub mod watch;

/// Run a future to completion on a runtime of its own (for commands that aren't already async).
pub fn block_on<F: std::future::Future>(future: F) -> F::Output {
    tokio::runtime::Builder::new_multi_thread()
        .enable_all()
        .build()
        .expect("a Tokio runtime")
        .block_on(future)
}
