//! What the OneDrop desktop app and the `onedrop` command share (DESK-001..012, WT-001..010): the sign-in, the
//! server's API, tunnels into sandboxes, running sandboxes in this computer's Docker, and the engine that gives every
//! worktree of a linked repository its own task and keeps its files there.

pub mod api;
// This computer's Docker, git, sleep and the one runner per computer, shared with `onedrop local` (LOCAL-001).
pub use onedrop_local::{backoff, docker, git, idle, runner};
pub mod engine;
pub mod exec;
pub mod linking;
pub mod local;
pub mod mcp;
pub mod relay;
pub mod session;
pub mod settings;
pub mod sign_in;
pub mod ssh_proxy;
pub mod sync;
pub mod transfers;
pub mod tunnel;

/// Run a future to completion on a runtime of its own (for commands that aren't already async).
pub fn block_on<F: std::future::Future>(future: F) -> F::Output {
    tokio::runtime::Builder::new_multi_thread()
        .enable_all()
        .build()
        .expect("a Tokio runtime")
        .block_on(future)
}
