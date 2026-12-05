//! One runner per computer (WT-006): the computer's sandboxes (the relay) and the worktree engine run in the desktop
//! app or in `onedrop daemon`, never both. Whoever holds `runner.lock` in the settings folder runs them. The desktop
//! app takes over: it leaves a `handoff` file, the daemon lets go within seconds, and takes over again once the app
//! quits (it keeps trying for the lock).

use crate::config;
use std::fs::{File, OpenOptions};
use std::io::Write;
use std::path::PathBuf;
use std::time::Duration;

/// Holding this runs the computer's sandboxes and worktrees; dropping it lets go.
#[derive(Debug)]
pub struct RunnerLock {
    _file: File,
}

fn lock_path() -> PathBuf {
    config::dir().join("runner.lock")
}

/// The desktop app asks the daemon to let go.
pub fn handoff_path() -> PathBuf {
    config::dir().join("handoff")
}

/// Take the lock if nobody holds it. `who` ("app" or "daemon") and the process id go in the file, for `status`.
pub fn try_lock(who: &str) -> Option<RunnerLock> {
    let path = lock_path();
    let _ = std::fs::create_dir_all(path.parent()?);
    let mut file = OpenOptions::new()
        .create(true)
        .truncate(false)
        .read(true)
        .write(true)
        .open(&path)
        .ok()?;

    file.try_lock().ok()?;
    let _ = file.set_len(0);
    let _ = write!(file, "{who} {}", std::process::id());

    Some(RunnerLock { _file: file })
}

/// Who runs the computer's sandboxes now: ("app" | "daemon", process id), or none.
pub fn holder() -> Option<(String, u32)> {
    let path = lock_path();
    let file = OpenOptions::new().read(true).write(true).open(&path).ok()?;

    // Free: nobody runs them (the file is from before).
    if file.try_lock().is_ok() {
        let _ = file.unlock();

        return None;
    }

    let text = std::fs::read_to_string(&path).ok()?;
    let (who, pid) = text.trim().split_once(' ')?;

    Some((who.to_string(), pid.parse().ok()?))
}

/// The desktop app: take the lock, asking a running daemon to let go and waiting up to `wait` for it.
pub async fn take_over(wait: Duration) -> Option<RunnerLock> {
    if let Some(lock) = try_lock("app") {
        return Some(lock);
    }

    let _ = std::fs::write(handoff_path(), std::process::id().to_string());
    let deadline = tokio::time::Instant::now() + wait;

    while tokio::time::Instant::now() < deadline {
        tokio::time::sleep(Duration::from_millis(250)).await;

        if let Some(lock) = try_lock("app") {
            let _ = std::fs::remove_file(handoff_path());

            return Some(lock);
        }
    }

    let _ = std::fs::remove_file(handoff_path());

    None
}

/// The daemon: whether the app asked it to let go.
pub fn handoff_requested() -> bool {
    handoff_path().exists()
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn only_one_runner_holds_the_computer() {
        crate::config::tests::with_config(|_| {
            assert!(holder().is_none());

            let lock = try_lock("daemon").expect("free");
            assert!(try_lock("app").is_none());
            assert_eq!(holder().unwrap().0, "daemon");

            drop(lock);
            assert!(let_go());
            assert!(try_lock("app").is_some());
        });
    }

    /// Whether the lock is free within a second. A child process other tests start (git) shares the lock file's
    /// open description between its fork and exec, so the lock can outlive `drop` for a moment.
    fn let_go() -> bool {
        (0..100).any(|_| {
            let free = holder().is_none();
            if !free {
                std::thread::sleep(Duration::from_millis(10));
            }
            free
        })
    }

    #[tokio::test]
    #[allow(clippy::await_holding_lock)]
    async fn the_app_takes_over_when_the_daemon_lets_go() {
        let _guard = crate::config::tests::CONFIG_LOCK
            .lock()
            .unwrap_or_else(|p| p.into_inner());
        let folder = tempfile::tempdir().unwrap();
        std::env::set_var("ONEDROP_CONFIG_DIR", folder.path());

        let daemon = try_lock("daemon").unwrap();
        let releasing = tokio::spawn(async move {
            while !handoff_requested() {
                tokio::time::sleep(Duration::from_millis(50)).await;
            }
            drop(daemon);
        });

        let lock = take_over(Duration::from_secs(5)).await;
        releasing.await.unwrap();

        assert!(lock.is_some());
        assert!(!handoff_requested());
        assert_eq!(holder().unwrap().0, "app");
        std::env::remove_var("ONEDROP_CONFIG_DIR");
    }
}
