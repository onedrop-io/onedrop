//! A new worktree's ignored files, cloned from the main checkout (LOCAL-003): what git leaves out (dependencies,
//! `.env`, build output, a database the app keeps in its folder) is what a fresh checkout lacks to run. Cloned, not
//! copied, where the disk can (APFS's clonefile, a reflink on Btrfs or XFS), so even `node_modules` takes seconds and
//! no extra space until it changes. Other worktrees kept inside the repository (`.worktrees/…`) are never copied.

use std::path::{Path, PathBuf};
use std::process::Command;
use std::time::SystemTime;

/// The ignored paths in `from`, relative to it, as few as possible (whole folders where git lists one), leaving out
/// `.git` and every folder in `skip` (other worktrees), going into a folder only when one of them is inside it.
pub fn ignored(from: &Path, skip: &[PathBuf]) -> Result<Vec<PathBuf>, String> {
    let output = Command::new("git")
        .arg("-C")
        .arg(from)
        .args([
            "ls-files",
            "--others",
            "--ignored",
            "--exclude-standard",
            "--directory",
            "-z",
        ])
        .env("GIT_TERMINAL_PROMPT", "0")
        .output()
        .map_err(|error| format!("Couldn't run git: {error}"))?;

    if !output.status.success() {
        return Err(String::from_utf8_lossy(&output.stderr).trim().to_string());
    }

    let listed: Vec<PathBuf> = String::from_utf8_lossy(&output.stdout)
        .split('\0')
        .filter(|entry| !entry.is_empty())
        .map(|entry| PathBuf::from(entry.trim_end_matches('/')))
        .collect();

    let skip: Vec<PathBuf> = skip.iter().map(|path| canonical(path)).collect();
    let root = canonical(from);
    let mut paths = vec![];

    for entry in listed {
        keep(&root, &entry, &skip, &mut paths);
    }

    paths.sort();

    Ok(paths)
}

fn canonical(path: &Path) -> PathBuf {
    std::fs::canonicalize(path).unwrap_or_else(|_| path.to_path_buf())
}

fn keep(root: &Path, entry: &Path, skip: &[PathBuf], paths: &mut Vec<PathBuf>) {
    if entry.components().any(|part| part.as_os_str() == ".git") {
        return;
    }

    let full = root.join(entry);

    if skip.iter().any(|other| full.starts_with(other)) {
        return;
    }

    // A folder holding another worktree: its other contents, one by one.
    if skip.iter().any(|other| other.starts_with(&full)) {
        let Ok(children) = std::fs::read_dir(&full) else {
            return;
        };

        for child in children.flatten() {
            keep(root, &entry.join(child.file_name()), skip, paths);
        }

        return;
    }

    paths.push(entry.to_path_buf());
}

/// What a pass cloned, and what it couldn't (with why: files only the app's containers may read, on Linux).
#[derive(Debug, Default)]
pub struct Copied {
    pub cloned: Vec<PathBuf>,
    pub failed: Vec<String>,
}

/// Clone each path from `from` into `to`, leaving any already there alone (the worktree's own).
pub fn clone_into(from: &Path, to: &Path, paths: &[PathBuf]) -> Copied {
    let mut copied = Copied::default();

    for path in paths {
        let source = from.join(path);
        let target = to.join(path);

        if target.symlink_metadata().is_ok() || source.symlink_metadata().is_err() {
            continue;
        }

        if let Some(parent) = target.parent() {
            let _ = std::fs::create_dir_all(parent);
        }

        match clone(&source, &target) {
            Ok(()) => copied.cloned.push(path.clone()),
            Err(error) => copied.failed.push(format!("{}: {error}", path.display())),
        }
    }

    copied
}

/// The second pass, with the source frozen: whatever the first pass cloned that has changed since `since` is cloned
/// again (a database written meanwhile, a build in progress), new ignored paths are cloned, and ones gone from the
/// source go. What nothing touched (usually its dependencies) stays as the first pass left it. It knows nothing of the
/// app: any file or folder changed, by its change time (which, unlike the modified time, tools can't set back).
pub fn catch_up(
    from: &Path,
    to: &Path,
    cloned: &[PathBuf],
    listed: &[PathBuf],
    since: SystemTime,
) -> Copied {
    let mut again = vec![];
    let mut copied = Copied::default();

    for path in listed {
        if cloned.contains(path) {
            if changed_since(&from.join(path), since) {
                remove(&to.join(path));
                again.push(path.clone());
            } else {
                copied.cloned.push(path.clone());
            }
        } else {
            again.push(path.clone());
        }
    }

    for path in cloned {
        if !listed.contains(path) && from.join(path).symlink_metadata().is_err() {
            remove(&to.join(path));
        }
    }

    let fresh = clone_into(from, to, &again);
    copied.cloned.extend(fresh.cloned);
    copied.failed.extend(fresh.failed);

    copied
}

/// Whether anything at or under `path` changed at or after `since`, stopping at the first that did.
pub fn changed_since(path: &Path, since: SystemTime) -> bool {
    let mut pending = vec![path.to_path_buf()];

    while let Some(next) = pending.pop() {
        let Ok(meta) = next.symlink_metadata() else {
            // Gone meanwhile: changed.
            return true;
        };

        if changed(&meta) >= since {
            return true;
        }

        if meta.is_dir() {
            if let Ok(children) = std::fs::read_dir(&next) {
                pending.extend(children.flatten().map(|child| child.path()));
            }
        }
    }

    false
}

/// When a file's inode last changed (its contents, its name, its mode), which `touch -d` and archives can't set back.
fn changed(meta: &std::fs::Metadata) -> SystemTime {
    #[cfg(unix)]
    {
        use std::os::unix::fs::MetadataExt;
        let at =
            std::time::Duration::new(meta.ctime().max(0) as u64, meta.ctime_nsec().max(0) as u32);

        SystemTime::UNIX_EPOCH + at
    }
    #[cfg(not(unix))]
    {
        meta.modified().unwrap_or(SystemTime::now())
    }
}

fn remove(path: &Path) {
    let _ = std::fs::remove_dir_all(path).or_else(|_| std::fs::remove_file(path));
}

/// One `clonefile()` on macOS (APFS clones a whole folder tree in one call, so `node_modules` takes milliseconds);
/// else `cp`, cloning file by file where the disk can, a plain copy where it can't (and on Windows, which has no `cp`).
fn clone(source: &Path, target: &Path) -> Result<(), String> {
    if cfg!(windows) {
        return copy_tree(source, target).map_err(|error| error.to_string());
    }

    #[cfg(target_os = "macos")]
    if clone_tree(source, target).is_ok() {
        return Ok(());
    }

    let attempts: &[&[&str]] = if cfg!(target_os = "macos") {
        &[&["-cpR"], &["-pR"]]
    } else {
        &[&["-a", "--reflink=auto"]]
    };
    let mut last = String::new();

    for flags in attempts {
        let output = Command::new("cp")
            .args(*flags)
            .arg(source)
            .arg(target)
            .output()
            .map_err(|error| error.to_string())?;

        if output.status.success() {
            return Ok(());
        }

        last = String::from_utf8_lossy(&output.stderr).trim().to_string();
        // Start the plain copy afresh.
        let _ = std::fs::remove_dir_all(target).or_else(|_| std::fs::remove_file(target));
    }

    Err(last)
}

/// APFS's `clonefile(2)`: the file or whole folder tree, sharing the disk's blocks until either changes. Fails on
/// other disks (or across volumes), leaving nothing behind.
#[cfg(target_os = "macos")]
fn clone_tree(source: &Path, target: &Path) -> std::io::Result<()> {
    use std::ffi::CString;
    use std::os::raw::{c_char, c_int};
    use std::os::unix::ffi::OsStrExt;

    extern "C" {
        fn clonefile(src: *const c_char, dst: *const c_char, flags: u32) -> c_int;
    }

    /// Clone symlinks themselves, not what they point to.
    const CLONE_NOFOLLOW: u32 = 1;

    let source = CString::new(source.as_os_str().as_bytes())?;
    let target = CString::new(target.as_os_str().as_bytes())?;

    // SAFETY: both are valid NUL-terminated paths for the length of the call.
    if unsafe { clonefile(source.as_ptr(), target.as_ptr(), CLONE_NOFOLLOW) } == 0 {
        Ok(())
    } else {
        Err(std::io::Error::last_os_error())
    }
}

/// A plain recursive copy, symlinks left out.
fn copy_tree(source: &Path, target: &Path) -> std::io::Result<()> {
    let kind = source.symlink_metadata()?.file_type();

    if kind.is_dir() {
        std::fs::create_dir_all(target)?;

        for child in std::fs::read_dir(source)? {
            let child = child?;
            copy_tree(&child.path(), &target.join(child.file_name()))?;
        }
    } else if kind.is_file() {
        std::fs::copy(source, target)?;
    }

    Ok(())
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::git::testing::{repository, run};

    #[test]
    fn ignored_files_are_cloned_without_other_worktrees() {
        let folder = repository();
        let main = folder.path().join("app");
        std::fs::write(
            main.join(".gitignore"),
            ".env\nnode_modules/\n.worktrees/\n",
        )
        .unwrap();
        std::fs::write(main.join(".env"), "SECRET=1").unwrap();
        std::fs::create_dir_all(main.join("node_modules/x")).unwrap();
        std::fs::write(main.join("node_modules/x/index.js"), "x").unwrap();
        std::fs::create_dir_all(main.join(".worktrees/notes")).unwrap();
        std::fs::write(main.join(".worktrees/notes/todo"), "").unwrap();
        run(
            &main,
            &["worktree", "add", "-q", ".worktrees/fix", "-b", "fix"],
        );
        let fix = main.join(".worktrees/fix");

        let paths = ignored(&main, std::slice::from_ref(&fix)).unwrap();
        assert_eq!(
            paths,
            vec![
                PathBuf::from(".env"),
                PathBuf::from(".worktrees/notes"),
                PathBuf::from("node_modules"),
            ]
        );

        std::fs::write(fix.join(".env"), "MINE=1").unwrap();
        let copied = clone_into(&main, &fix, &paths);

        assert!(copied.failed.is_empty(), "{:?}", copied.failed);
        assert_eq!(
            copied.cloned.len(),
            2,
            "the worktree's own .env is left alone"
        );
        assert_eq!(std::fs::read_to_string(fix.join(".env")).unwrap(), "MINE=1");
        assert_eq!(
            std::fs::read_to_string(fix.join("node_modules/x/index.js")).unwrap(),
            "x"
        );
        assert!(!fix.join(".worktrees/fix").exists());
    }

    #[test]
    fn the_second_pass_clones_again_only_what_changed() {
        let folder = tempfile::tempdir().unwrap();
        let (from, to) = (folder.path().join("from"), folder.path().join("to"));
        for dir in ["deps/a", "data"] {
            std::fs::create_dir_all(from.join(dir)).unwrap();
        }
        std::fs::write(from.join("deps/a/index.js"), "x").unwrap();
        std::fs::write(from.join("data/db"), "v1").unwrap();
        std::fs::write(from.join("old.log"), "x").unwrap();
        std::fs::create_dir_all(&to).unwrap();
        let paths: Vec<PathBuf> = ["data", "deps", "old.log"].map(PathBuf::from).to_vec();

        let first = clone_into(&from, &to, &paths);
        assert_eq!(first.cloned.len(), 3);
        // Something in the first copy that the second must keep, since nothing changed it.
        std::fs::write(to.join("deps/a/marker"), "kept").unwrap();

        std::thread::sleep(std::time::Duration::from_millis(20));
        let since = SystemTime::now();
        std::thread::sleep(std::time::Duration::from_millis(20));
        // While the first pass ran: the database wrote, a log went, a cache appeared.
        std::fs::write(from.join("data/db"), "v2").unwrap();
        std::fs::remove_file(from.join("old.log")).unwrap();
        std::fs::write(from.join("cache"), "c").unwrap();
        let listed: Vec<PathBuf> = ["cache", "data", "deps"].map(PathBuf::from).to_vec();

        let second = catch_up(&from, &to, &first.cloned, &listed, since);

        assert!(second.failed.is_empty(), "{:?}", second.failed);
        assert_eq!(std::fs::read_to_string(to.join("data/db")).unwrap(), "v2");
        assert_eq!(
            std::fs::read_to_string(to.join("deps/a/marker")).unwrap(),
            "kept"
        );
        assert_eq!(std::fs::read_to_string(to.join("cache")).unwrap(), "c");
        assert!(!to.join("old.log").exists());
        assert!(!changed_since(&from.join("deps"), since));
        assert!(changed_since(&from.join("data"), since));
    }

    #[test]
    fn the_plain_copy_copies_folders() {
        let folder = tempfile::tempdir().unwrap();
        let from = folder.path().join("from");
        std::fs::create_dir_all(from.join("a/b")).unwrap();
        std::fs::write(from.join("a/b/c.txt"), "c").unwrap();

        copy_tree(&from, &folder.path().join("to")).unwrap();

        assert_eq!(
            std::fs::read_to_string(folder.path().join("to/a/b/c.txt")).unwrap(),
            "c"
        );
    }
}
