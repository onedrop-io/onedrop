//! What the engine asks git (WT-002, WT-003): a repository's worktrees with their stable ids, and the files git
//! would see in one (tracked, plus new files that aren't ignored).

use std::collections::HashMap;
use std::path::{Path, PathBuf};
use std::process::Command;

/// A worktree of a repository.
#[derive(Debug, Clone, PartialEq, Eq)]
pub struct Worktree {
    /// Its folder.
    pub path: PathBuf,
    /// git's own id for it: the folder name under `.git/worktrees/`, which a branch switch or `git worktree move`
    /// keeps. `None` for the main checkout.
    pub id: Option<String>,
    /// The checked-out branch, without `refs/heads/`; `None` when detached.
    pub branch: Option<String>,
    /// The checked-out commit.
    pub head: Option<String>,
}

impl Worktree {
    pub fn is_main(&self) -> bool {
        self.id.is_none()
    }

    /// The key the server knows it by (WT-002): unique in the repository, `[A-Za-z0-9._-]{1,120}`.
    pub fn key(&self) -> String {
        match &self.id {
            None => "main".into(),
            Some(id) => key_for(id),
        }
    }

    /// Its task's name: its branch, or its folder when detached.
    pub fn title(&self) -> String {
        self.branch.clone().unwrap_or_else(|| {
            self.path
                .file_name()
                .map(|name| name.to_string_lossy().into_owned())
                .unwrap_or_else(|| "worktree".into())
        })
    }
}

/// A key from git's worktree id: other characters become `-`, and long ones are cut (keeping them unique with a
/// short hash of the whole id).
pub fn key_for(id: &str) -> String {
    let clean: String = id
        .chars()
        .map(|c| {
            if c.is_ascii_alphanumeric() || matches!(c, '.' | '_' | '-') {
                c
            } else {
                '-'
            }
        })
        .collect();
    let clean = if clean.is_empty() || clean == "main" {
        format!("wt-{clean}")
    } else {
        clean
    };

    if clean.len() <= 120 && clean == id {
        return clean;
    }

    use sha2::{Digest, Sha256};
    let hash = Sha256::digest(id.as_bytes());
    let suffix: String = hash
        .iter()
        .take(4)
        .map(|byte| format!("{byte:02x}"))
        .collect();
    let cut: String = clean.chars().take(100).collect();

    format!("{cut}-{suffix}")
}

fn git(dir: &Path) -> Command {
    let mut command = Command::new("git");
    command.arg("-C").arg(dir);
    // Never ask for credentials or open an editor.
    command.env("GIT_TERMINAL_PROMPT", "0");

    command
}

fn output(mut command: Command) -> Result<String, String> {
    let output = command
        .output()
        .map_err(|error| format!("Couldn't run git: {error}"))?;

    if !output.status.success() {
        return Err(String::from_utf8_lossy(&output.stderr).trim().to_string());
    }

    Ok(String::from_utf8_lossy(&output.stdout).into_owned())
}

/// The repository's common git folder for any folder inside one of its worktrees.
pub fn common_dir(dir: &Path) -> Result<PathBuf, String> {
    let mut command = git(dir);
    command.args(["rev-parse", "--path-format=absolute", "--git-common-dir"]);

    output(command)
        .map(|out| PathBuf::from(out.trim()))
        .map_err(|_| format!("{} isn't in a git repository.", dir.display()))
}

/// The top folder of the worktree a folder is in.
pub fn toplevel(dir: &Path) -> Result<PathBuf, String> {
    let mut command = git(dir);
    command.args(["rev-parse", "--show-toplevel"]);

    output(command)
        .map(|out| PathBuf::from(out.trim()))
        .map_err(|_| format!("{} isn't in a git repository.", dir.display()))
}

/// The repository's remote (`origin`, else the first one), if it has one.
pub fn remote(dir: &Path) -> Option<String> {
    let mut list = git(dir);
    list.arg("remote");
    let remotes = output(list).ok()?;
    let name = remotes
        .lines()
        .find(|name| *name == "origin")
        .or_else(|| remotes.lines().next())?
        .to_string();

    let mut url = git(dir);
    url.args(["remote", "get-url", &name]);

    output(url)
        .ok()
        .map(|url| url.trim().to_string())
        .filter(|url| !url.is_empty())
}

/// Whether the branch is on the remote (`origin/<branch>`), as last fetched.
pub fn pushed(dir: &Path, branch: &str) -> bool {
    let mut command = git(dir);
    command.args([
        "rev-parse",
        "--verify",
        "--quiet",
        &format!("refs/remotes/origin/{branch}"),
    ]);

    output(command).is_ok()
}

/// Every worktree of the repository whose common git folder this is.
pub fn worktrees(common: &Path) -> Result<Vec<Worktree>, String> {
    let mut command = Command::new("git");
    command
        // Never the process's own folder, which may be a worktree removed since (a long-running server's).
        .current_dir(common)
        .arg("--git-dir")
        .arg(common)
        .args(["worktree", "list", "--porcelain"])
        .env("GIT_TERMINAL_PROMPT", "0");

    let listed = parse_worktree_list(&output(command)?);
    let ids = admin_ids(common);

    Ok(listed
        .into_iter()
        .enumerate()
        .map(|(index, mut worktree)| {
            // The first is always the main checkout.
            worktree.id = if index == 0 {
                None
            } else {
                ids.iter()
                    .find(|(path, _)| crate::config::same_path(path, &worktree.path))
                    .map(|(_, id)| id.clone())
                    .or_else(|| {
                        worktree
                            .path
                            .file_name()
                            .map(|name| name.to_string_lossy().into_owned())
                    })
            };

            worktree
        })
        .collect())
}

/// `git worktree list --porcelain`, without ids (bare and prunable entries left out).
pub fn parse_worktree_list(porcelain: &str) -> Vec<Worktree> {
    let mut worktrees = vec![];

    for block in porcelain.split("\n\n") {
        let mut path = None;
        let mut branch = None;
        let mut head = None;
        let mut skip = false;

        for line in block.lines() {
            if let Some(value) = line.strip_prefix("worktree ") {
                path = Some(PathBuf::from(value));
            } else if let Some(value) = line.strip_prefix("HEAD ") {
                head = Some(value.to_string());
            } else if let Some(value) = line.strip_prefix("branch ") {
                branch = Some(
                    value
                        .strip_prefix("refs/heads/")
                        .unwrap_or(value)
                        .to_string(),
                );
            } else if line == "bare" || line.starts_with("prunable") {
                skip = true;
            }
        }

        if let (Some(path), false) = (path, skip) {
            worktrees.push(Worktree {
                path,
                id: Some(String::new()),
                branch,
                head,
            });
        }
    }

    worktrees
}

/// `.git/worktrees/<id>/gitdir` holds `<worktree>/.git`: each worktree's folder → its id.
fn admin_ids(common: &Path) -> HashMap<PathBuf, String> {
    let mut ids = HashMap::new();
    let Ok(entries) = std::fs::read_dir(common.join("worktrees")) else {
        return ids;
    };

    for entry in entries.flatten() {
        let Ok(gitdir) = std::fs::read_to_string(entry.path().join("gitdir")) else {
            continue;
        };
        let gitdir = PathBuf::from(gitdir.trim());

        if let Some(folder) = gitdir.parent() {
            ids.insert(
                folder.to_path_buf(),
                entry.file_name().to_string_lossy().into_owned(),
            );
        }
    }

    ids
}

/// The files git would see in a worktree (WT-003): tracked files that exist, and new files that aren't ignored.
/// Relative, `/`-separated, sorted. Submodules and folders are left out.
pub fn file_set(worktree: &Path) -> Result<Vec<String>, String> {
    let mut command = git(worktree);
    command.args([
        "ls-files",
        "-co",
        "--exclude-standard",
        "-z",
        "--deduplicate",
    ]);

    let listed = output(command)?;
    let mut files: Vec<String> = listed
        .split('\0')
        .filter(|path| !path.is_empty() && is_safe_path(path))
        .filter(|path| {
            std::fs::symlink_metadata(worktree.join(path))
                .map(|meta| meta.is_file() || meta.file_type().is_symlink())
                .unwrap_or(false)
        })
        .map(str::to_owned)
        .collect();

    files.sort();
    files.dedup();

    Ok(files)
}

/// Files the copy started with that the worktree no longer has (WT-003): sync only removes files it put there, so on
/// a worktree's first sync these go by hand. The copy starts from the branch on the remote when it's there, else from
/// the remote's default branch; files still in the folder (now ignored, say) are kept.
pub fn deleted_since_base(worktree: &Path, branch: Option<&str>, files: &[String]) -> Vec<String> {
    let base = branch
        .filter(|branch| pushed(worktree, branch))
        .map(|branch| format!("refs/remotes/origin/{branch}"))
        .or_else(|| {
            let mut head = git(worktree);
            head.args(["symbolic-ref", "--quiet", "refs/remotes/origin/HEAD"]);
            output(head).ok().map(|out| out.trim().to_string())
        });
    let Some(base) = base else {
        return vec![];
    };

    let mut tree = git(worktree);
    tree.args(["ls-tree", "-r", "--name-only", "-z", &base]);
    let Ok(listed) = output(tree) else {
        return vec![];
    };
    let present: std::collections::HashSet<&str> = files.iter().map(String::as_str).collect();

    listed
        .split('\0')
        .filter(|path| !path.is_empty() && is_safe_path(path) && !present.contains(path))
        .filter(|path| std::fs::symlink_metadata(worktree.join(path)).is_err())
        .map(str::to_owned)
        .collect()
}

/// A path the receiver accepts: relative, no `..`, nothing in `.git/` (the contract's rule, checked on both ends).
pub fn is_safe_path(path: &str) -> bool {
    !path.is_empty()
        && !path.starts_with('/')
        && !path.contains('\\')
        && !path.contains('\0')
        && path
            .split('/')
            .all(|part| !part.is_empty() && part != ".." && part != ".")
        && path != ".git"
        && !path.starts_with(".git/")
}

/// Git repositories for tests, here and in crates that use this one (with the `test-support` feature).
#[cfg(any(test, feature = "test-support"))]
pub mod testing {
    use std::path::Path;
    use std::process::Command;

    pub fn run(dir: &Path, args: &[&str]) {
        let status = Command::new("git")
            .arg("-C")
            .arg(dir)
            .args(args)
            .env("GIT_AUTHOR_NAME", "Test")
            .env("GIT_AUTHOR_EMAIL", "test@example.com")
            .env("GIT_COMMITTER_NAME", "Test")
            .env("GIT_COMMITTER_EMAIL", "test@example.com")
            .output()
            .unwrap();
        assert!(
            status.status.success(),
            "git {args:?}: {}",
            String::from_utf8_lossy(&status.stderr)
        );
    }

    /// A repository with one commit, in a temporary folder.
    pub fn repository() -> tempfile::TempDir {
        let folder = tempfile::tempdir().unwrap();
        let root = folder.path().join("app");
        std::fs::create_dir(&root).unwrap();
        run(&root, &["init", "-q", "-b", "main"]);
        std::fs::write(root.join("README.md"), "hello\n").unwrap();
        std::fs::write(root.join(".gitignore"), ".env\nnode_modules/\n").unwrap();
        run(&root, &["add", "."]);
        run(&root, &["commit", "-q", "-m", "first"]);

        folder
    }
}

#[cfg(test)]
pub(crate) mod tests {
    use super::testing::{repository, run};
    use super::*;

    #[test]
    fn the_file_set_is_what_git_would_see() {
        let folder = repository();
        let root = folder.path().join("app");
        std::fs::write(root.join(".env"), "SECRET=1").unwrap();
        std::fs::create_dir_all(root.join("node_modules/x")).unwrap();
        std::fs::write(root.join("node_modules/x/index.js"), "").unwrap();
        std::fs::create_dir_all(root.join("src")).unwrap();
        std::fs::write(root.join("src/new.rs"), "fn main() {}").unwrap();

        assert_eq!(
            file_set(&root).unwrap(),
            vec![".gitignore", "README.md", "src/new.rs"]
        );

        // A tracked file deleted from the folder isn't in it.
        std::fs::remove_file(root.join("README.md")).unwrap();
        assert_eq!(file_set(&root).unwrap(), vec![".gitignore", "src/new.rs"]);
    }

    #[test]
    fn worktrees_are_listed_even_from_a_removed_folder() {
        let folder = repository();
        let root = folder.path().join("app");
        let common = common_dir(&root).unwrap();
        // A long-running server started in a worktree that's since been removed.
        let gone = tempfile::tempdir().unwrap();
        let before = std::env::current_dir().unwrap();
        std::env::set_current_dir(gone.path()).unwrap();
        drop(gone);

        let listed = worktrees(&common);
        std::env::set_current_dir(before).unwrap();

        assert_eq!(listed.unwrap().len(), 1);
    }

    #[test]
    fn a_worktree_keeps_its_id_across_branch_switches_and_moves() {
        let folder = repository();
        let root = folder.path().join("app");
        let first = folder.path().join("fix-shares");
        run(
            &root,
            &[
                "worktree",
                "add",
                "-q",
                "-b",
                "fix-shares",
                first.to_str().unwrap(),
            ],
        );

        let common = common_dir(&first).unwrap();
        assert!(same(&common, &root.join(".git")));

        let listed = worktrees(&common).unwrap();
        assert_eq!(listed.len(), 2);
        assert!(listed[0].is_main());
        assert_eq!(listed[0].branch.as_deref(), Some("main"));
        assert_eq!(listed[1].id.as_deref(), Some("fix-shares"));
        assert_eq!(listed[1].key(), "fix-shares");
        assert_eq!(listed[1].title(), "fix-shares");

        run(&first, &["switch", "-q", "-c", "other-branch"]);
        let switched = worktrees(&common).unwrap();
        assert_eq!(switched[1].key(), "fix-shares");
        assert_eq!(switched[1].branch.as_deref(), Some("other-branch"));

        let moved = folder.path().join("elsewhere");
        run(
            &root,
            &[
                "worktree",
                "move",
                first.to_str().unwrap(),
                moved.to_str().unwrap(),
            ],
        );
        let after = worktrees(&common).unwrap();
        assert_eq!(after[1].key(), "fix-shares");
        assert!(same(&after[1].path, &moved));
    }

    fn same(a: &Path, b: &Path) -> bool {
        crate::config::same_path(a, b)
    }

    #[test]
    fn porcelain_lists_parse() {
        let listed = parse_worktree_list(
            "worktree /code/app\nHEAD abc\nbranch refs/heads/main\n\nworktree /code/wt\nHEAD def\ndetached\n\nworktree /code/gone\nHEAD 123\nprunable gitdir file points to non-existent location\n",
        );

        assert_eq!(listed.len(), 2);
        assert_eq!(listed[1].branch, None);
        assert_eq!(listed[1].head.as_deref(), Some("def"));
    }

    #[test]
    fn keys_are_safe_and_unique() {
        assert_eq!(key_for("fix-shares"), "fix-shares");
        assert!(key_for("main").starts_with("wt-main-"));
        assert!(key_for("fix shares").starts_with("fix-shares-"));
        assert_ne!(key_for("a b"), key_for("a-b"));
        assert!(key_for(&"x".repeat(300)).len() <= 120);
    }

    #[test]
    fn unsafe_paths_are_refused() {
        assert!(is_safe_path("src/main.rs"));
        assert!(is_safe_path(".github/workflows/ci.yml"));
        assert!(!is_safe_path("../etc/passwd"));
        assert!(!is_safe_path("/etc/passwd"));
        assert!(!is_safe_path(".git/config"));
        assert!(!is_safe_path("a//b"));
        assert!(!is_safe_path("a/./b"));
    }
}
