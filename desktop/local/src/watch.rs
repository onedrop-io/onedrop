//! Changes to a worktree's files count as using its stack (LOCAL-005): someone (or an agent) editing it wants its app
//! awake to reload, as a person's use keeps one of OneDrop's sandboxes awake (SBX-007). Only files git doesn't ignore
//! count, so the app writing its own logs, caches, build output or database files never keeps itself awake; nor does
//! anything under `.git`.
//!
//! macOS and Windows watch a worktree recursively (FSEvents, ReadDirectoryChangesW: one watch however big it is).
//! Linux's inotify needs a watch per folder, and a recursive one walks `node_modules`, so there only the folders that
//! hold files git tracks are watched, listed again every minute.

use notify::{RecommendedWatcher, RecursiveMode, Watcher};
use std::collections::{BTreeSet, HashMap};
use std::io::Write;
use std::path::{Component, Path, PathBuf};
use std::process::{Command, Stdio};
use std::sync::{Arc, Mutex};
#[cfg(target_os = "linux")]
use std::time::{Duration, Instant};

/// How often Linux lists a worktree's tracked folders again.
#[cfg(target_os = "linux")]
const FOLDERS_EVERY: Duration = Duration::from_secs(60);

struct Watched {
    path: PathBuf,
    _watcher: RecommendedWatcher,
    #[cfg(target_os = "linux")]
    listed: Instant,
}

/// Container → the worktree and the paths in it (relative) that changed since `changes()` last asked.
type Changed = Arc<Mutex<HashMap<String, (PathBuf, BTreeSet<PathBuf>)>>>;

#[derive(Default)]
pub struct Watch {
    watched: Mutex<HashMap<String, Watched>>,
    changed: Changed,
}

impl Watch {
    pub fn new() -> Arc<Self> {
        Arc::new(Self::default())
    }

    /// Watch these stacks' worktrees, (container, folder), and no others.
    pub fn sync(&self, stacks: &[(String, PathBuf)]) {
        let mut watched = self.watched.lock().unwrap();
        watched.retain(|container, entry| {
            stacks
                .iter()
                .any(|(other, path)| other == container && *path == entry.path)
        });

        for (container, path) in stacks {
            if !path.is_dir() {
                watched.remove(container);
                continue;
            }

            #[cfg(target_os = "linux")]
            if watched
                .get(container)
                .is_some_and(|entry| entry.listed.elapsed() >= FOLDERS_EVERY)
            {
                watched.remove(container);
            }

            if watched.contains_key(container) {
                continue;
            }

            if let Some(entry) = watch(container, path, self.changed.clone()) {
                watched.insert(container.clone(), entry);
            }
        }
    }

    /// The stacks whose worktree had a file git doesn't ignore change since the last call.
    pub async fn changes(&self) -> Vec<String> {
        let changed = std::mem::take(&mut *self.changed.lock().unwrap());

        tokio::task::spawn_blocking(move || {
            changed
                .into_iter()
                .filter(|(_, (worktree, paths))| any_not_ignored(worktree, paths))
                .map(|(container, _)| container)
                .collect()
        })
        .await
        .unwrap_or_default()
    }
}

fn watch(container: &str, path: &Path, changed: Changed) -> Option<Watched> {
    let root = path.to_path_buf();
    // FSEvents reports real paths (/private/var/… for /var/…).
    let real = std::fs::canonicalize(path).unwrap_or_else(|_| root.clone());
    let name = container.to_string();
    let handler = move |event: notify::Result<notify::Event>| {
        let Ok(event) = event else {
            return;
        };

        if event.kind.is_access() || event.kind.is_other() {
            return;
        }

        let paths: Vec<PathBuf> = event
            .paths
            .iter()
            .filter_map(|path| relative(path, &real, &root))
            .collect();

        if !paths.is_empty() {
            changed
                .lock()
                .unwrap()
                .entry(name.clone())
                .or_insert_with(|| (root.clone(), BTreeSet::new()))
                .1
                .extend(paths);
        }
    };

    let mut watcher = notify::recommended_watcher(handler).ok()?;

    #[cfg(target_os = "linux")]
    {
        for folder in tracked_folders(path) {
            let _ = watcher.watch(&path.join(folder), RecursiveMode::NonRecursive);
        }
    }

    #[cfg(not(target_os = "linux"))]
    watcher.watch(path, RecursiveMode::Recursive).ok()?;

    Some(Watched {
        path: path.to_path_buf(),
        _watcher: watcher,
        #[cfg(target_os = "linux")]
        listed: Instant::now(),
    })
}

/// A changed path relative to its worktree, unless it's the worktree itself or under `.git`.
fn relative(path: &Path, real: &Path, root: &Path) -> Option<PathBuf> {
    let relative = path
        .strip_prefix(real)
        .or_else(|_| path.strip_prefix(root))
        .ok()?;
    let first = relative.components().next()?;

    if matches!(first, Component::Normal(name) if name == ".git") {
        return None;
    }

    Some(relative.to_path_buf())
}

/// The worktree's folders that hold files git tracks (its root included), relative.
#[cfg(target_os = "linux")]
fn tracked_folders(worktree: &Path) -> BTreeSet<PathBuf> {
    let mut folders = BTreeSet::from([PathBuf::new()]);
    let Ok(output) = Command::new("git")
        .args(["ls-files", "-z"])
        .current_dir(worktree)
        .output()
    else {
        return folders;
    };

    for file in output.stdout.split(|byte| *byte == 0) {
        let mut folder = Path::new(&*String::from_utf8_lossy(file)).to_path_buf();

        while folder.pop() && !folder.as_os_str().is_empty() {
            if !folders.insert(folder.clone()) {
                break;
            }
        }
    }

    folders
}

/// Whether any of the paths (relative to the worktree) isn't one git ignores. Tracked files count even when a pattern
/// matches them. When git can't say, they count.
pub fn any_not_ignored(worktree: &Path, paths: &BTreeSet<PathBuf>) -> bool {
    if paths.is_empty() {
        return false;
    }

    let Ok(mut child) = Command::new("git")
        .args(["check-ignore", "--stdin", "-z"])
        .current_dir(worktree)
        .stdin(Stdio::piped())
        .stdout(Stdio::piped())
        .stderr(Stdio::null())
        .spawn()
    else {
        return true;
    };

    let mut input = Vec::new();
    for path in paths {
        input.extend_from_slice(path.to_string_lossy().as_bytes());
        input.push(0);
    }

    if let Some(mut stdin) = child.stdin.take() {
        let _ = stdin.write_all(&input);
    }

    let Ok(output) = child.wait_with_output() else {
        return true;
    };

    // 0: some are ignored (listed); 1: none are; anything else: git couldn't say.
    match output.status.code() {
        Some(0) => {
            let ignored: BTreeSet<&[u8]> = output
                .stdout
                .split(|byte| *byte == 0)
                .filter(|path| !path.is_empty())
                .collect();

            ignored.len() < paths.len()
        }
        _ => true,
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::git::testing::{repository, run};
    use std::time::Duration;

    #[test]
    fn only_files_git_does_not_ignore_count() {
        let folder = repository();
        let main = folder.path().join("app");
        std::fs::write(main.join(".gitignore"), "node_modules/\n*.log\n").unwrap();
        std::fs::write(main.join("kept.log"), "tracked though ignored\n").unwrap();
        run(&main, &["add", "-f", ".gitignore", "kept.log"]);
        run(&main, &["commit", "-q", "-m", "ignore"]);

        let set = |paths: &[&str]| paths.iter().map(PathBuf::from).collect::<BTreeSet<_>>();

        assert!(!any_not_ignored(
            &main,
            &set(&["node_modules/x/index.js", "debug.log"])
        ));
        assert!(any_not_ignored(
            &main,
            &set(&["node_modules/x/index.js", "src/app.js"])
        ));
        assert!(any_not_ignored(&main, &set(&["kept.log"])));
        assert!(!any_not_ignored(&main, &BTreeSet::new()));
    }

    #[test]
    fn git_s_own_folder_and_the_root_never_count() {
        let root = Path::new("/code/zap");

        assert_eq!(
            relative(Path::new("/code/zap/src/a.rs"), root, root),
            Some(PathBuf::from("src/a.rs"))
        );
        assert_eq!(
            relative(Path::new("/code/zap/.git/index"), root, root),
            None
        );
        assert_eq!(relative(Path::new("/code/zap"), root, root), None);
        assert_eq!(relative(Path::new("/elsewhere/a.rs"), root, root), None);
    }

    #[tokio::test]
    async fn editing_a_tracked_file_is_a_change_and_an_ignored_one_is_not() {
        let folder = repository();
        let main = folder.path().join("app");
        std::fs::write(main.join(".gitignore"), "cache/\n").unwrap();
        std::fs::create_dir_all(main.join("cache")).unwrap();
        run(&main, &["add", ".gitignore"]);
        run(&main, &["commit", "-q", "-m", "ignore"]);

        let watch = Watch::new();
        watch.sync(&[("onedrop-local-app-main".into(), main.clone())]);
        // Watchers start a moment after they're made (FSEvents).
        tokio::time::sleep(Duration::from_millis(500)).await;
        let _ = watch.changes().await;

        std::fs::write(main.join("cache/data"), "x").unwrap();
        tokio::time::sleep(Duration::from_millis(1500)).await;
        assert!(watch.changes().await.is_empty());

        std::fs::write(main.join(".gitignore"), "cache/\n# edited\n").unwrap();
        let mut seen = vec![];
        for _ in 0..30 {
            tokio::time::sleep(Duration::from_millis(100)).await;
            seen = watch.changes().await;
            if !seen.is_empty() {
                break;
            }
        }
        assert_eq!(seen, vec!["onedrop-local-app-main".to_string()]);
    }
}
