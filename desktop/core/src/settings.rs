//! The computer's own OneDrop settings (WT-001): which repositories are linked to which projects, the local address
//! port (WT-007), and what the engine remembers between runs. Kept in the platform's config folder
//! (`~/Library/Application Support/onedrop`, `~/.config/onedrop`, `%APPDATA%\onedrop`), never in a repository.

use serde::de::DeserializeOwned;
use serde::{Deserialize, Serialize};
use std::collections::BTreeMap;
use std::path::{Path, PathBuf};

/// The local addresses' port unless the computer chose another (WT-007).
pub const DEFAULT_LOCAL_PORT: u16 = 7300;

/// The settings folder. `ONEDROP_CONFIG_DIR` overrides it (tests, and people who keep settings elsewhere).
pub fn dir() -> PathBuf {
    if let Some(dir) = std::env::var_os("ONEDROP_CONFIG_DIR").filter(|dir| !dir.is_empty()) {
        return PathBuf::from(dir);
    }

    dirs::config_dir()
        .unwrap_or_else(|| dirs::home_dir().unwrap_or_default().join(".config"))
        .join("onedrop")
}

/// Where a project runs (WT-006).
#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize, Deserialize, Default)]
#[serde(rename_all = "lowercase")]
pub enum RunsOn {
    #[default]
    Cloud,
    Computer,
}

impl RunsOn {
    pub fn as_str(self) -> &'static str {
        match self {
            RunsOn::Cloud => "cloud",
            RunsOn::Computer => "computer",
        }
    }
}

/// A repository linked to a project (`onedrop link`).
#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct Link {
    /// The repository's common git folder (`git rev-parse --git-common-dir`), the same from every worktree.
    pub repo: PathBuf,
    /// The main checkout's folder.
    pub root: PathBuf,
    /// The install it's linked on.
    pub server: String,
    pub project_id: u64,
    pub project_name: String,
    /// For local addresses: `<slug>-<task>.<project slug>.localhost`.
    #[serde(default)]
    pub project_slug: String,
    #[serde(default)]
    pub organization: String,
    #[serde(default)]
    pub runs_on: RunsOn,
    #[serde(default)]
    pub local_only: bool,
    /// The main checkout is synced to Main (`--main`).
    #[serde(default)]
    pub main_checkout: bool,
    /// The project's page.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub project_url: Option<String>,
    /// Main's address (`onedrop url` in the main checkout), when the server gave it.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub main_url: Option<String>,
}

#[derive(Debug, Clone, Default, PartialEq, Serialize, Deserialize)]
pub struct Links {
    #[serde(default)]
    pub links: Vec<Link>,
}

impl Links {
    pub fn load() -> Self {
        read(&dir().join("links.json")).unwrap_or_default()
    }

    pub fn save(&self) -> Result<(), String> {
        write(&dir().join("links.json"), self)
    }

    /// The link for a repository's common git folder.
    pub fn find(&self, repo: &Path) -> Option<&Link> {
        self.links.iter().find(|link| same_path(&link.repo, repo))
    }

    /// Add or replace the repository's link.
    pub fn put(&mut self, link: Link) {
        self.links
            .retain(|existing| !same_path(&existing.repo, &link.repo));
        self.links.push(link);
    }

    /// Remove the repository's link; returns it.
    pub fn remove(&mut self, repo: &Path) -> Option<Link> {
        let index = self
            .links
            .iter()
            .position(|link| same_path(&link.repo, repo))?;

        Some(self.links.remove(index))
    }
}

/// The local addresses' settings (WT-007).
#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct Local {
    #[serde(default = "default_port")]
    pub port: u16,
}

fn default_port() -> u16 {
    DEFAULT_LOCAL_PORT
}

impl Default for Local {
    fn default() -> Self {
        Self {
            port: DEFAULT_LOCAL_PORT,
        }
    }
}

impl Local {
    pub fn load() -> Self {
        read(&dir().join("local.json")).unwrap_or_default()
    }

    pub fn save(&self) -> Result<(), String> {
        write(&dir().join("local.json"), self)
    }
}

/// What the engine remembers between runs: when each worktree was last seen missing (the 10-minute grace, WT-002).
#[derive(Debug, Clone, Default, PartialEq, Serialize, Deserialize)]
pub struct EngineState {
    /// `<project id>/<key>` → seconds since the epoch when it went missing.
    #[serde(default)]
    pub missing_since: BTreeMap<String, u64>,
}

impl EngineState {
    pub fn load() -> Self {
        read(&dir().join("engine.json")).unwrap_or_default()
    }

    pub fn save(&self) -> Result<(), String> {
        write(&dir().join("engine.json"), self)
    }
}

/// Two paths name the same folder (resolving links, so `/tmp` and `/private/tmp` agree on macOS).
pub fn same_path(a: &Path, b: &Path) -> bool {
    let canonical =
        |path: &Path| std::fs::canonicalize(path).unwrap_or_else(|_| path.to_path_buf());

    a == b || canonical(a) == canonical(b)
}

fn read<T: DeserializeOwned>(path: &Path) -> Option<T> {
    serde_json::from_slice(&std::fs::read(path).ok()?).ok()
}

/// Write JSON atomically (a temporary file renamed into place), so a reader never sees half a file.
fn write<T: Serialize>(path: &Path, value: &T) -> Result<(), String> {
    let parent = path.parent().ok_or("No settings folder.")?;
    std::fs::create_dir_all(parent).map_err(|error| format!("{}: {error}", parent.display()))?;

    let json = serde_json::to_vec_pretty(value).map_err(|error| error.to_string())?;
    let temporary = path.with_extension(format!("json.{}", std::process::id()));
    std::fs::write(&temporary, json)
        .map_err(|error| format!("{}: {error}", temporary.display()))?;
    std::fs::rename(&temporary, path).map_err(|error| format!("{}: {error}", path.display()))
}

#[cfg(test)]
pub(crate) mod tests {
    use super::*;
    use std::sync::Mutex;

    /// Tests that change `ONEDROP_CONFIG_DIR` take turns.
    pub static CONFIG_LOCK: Mutex<()> = Mutex::new(());

    pub fn with_config<T>(run: impl FnOnce(&Path) -> T) -> T {
        let _guard = CONFIG_LOCK
            .lock()
            .unwrap_or_else(|poisoned| poisoned.into_inner());
        let folder = tempfile::tempdir().unwrap();
        std::env::set_var("ONEDROP_CONFIG_DIR", folder.path());
        let result = run(folder.path());
        std::env::remove_var("ONEDROP_CONFIG_DIR");

        result
    }

    fn link(repo: &str, project: u64) -> Link {
        Link {
            repo: repo.into(),
            root: "/code/app".into(),
            server: "https://onedrop.io".into(),
            project_id: project,
            project_name: "App".into(),
            project_slug: "app".into(),
            organization: "acme".into(),
            runs_on: RunsOn::Cloud,
            local_only: false,
            main_checkout: false,
            project_url: None,
            main_url: None,
        }
    }

    #[test]
    fn links_are_kept_in_the_settings_folder_and_replaced_per_repository() {
        with_config(|folder| {
            let mut links = Links::load();
            assert!(links.links.is_empty());

            links.put(link("/code/app/.git", 1));
            links.put(link("/code/app/.git", 2));
            links.put(link("/code/other/.git", 3));
            links.save().unwrap();

            assert!(folder.join("links.json").exists());
            let loaded = Links::load();
            assert_eq!(loaded.links.len(), 2);
            assert_eq!(
                loaded.find(Path::new("/code/app/.git")).unwrap().project_id,
                2
            );

            let mut loaded = loaded;
            assert_eq!(
                loaded
                    .remove(Path::new("/code/other/.git"))
                    .unwrap()
                    .project_id,
                3
            );
            assert!(loaded.find(Path::new("/code/other/.git")).is_none());
        });
    }

    #[test]
    fn the_local_port_defaults_and_older_files_still_read() {
        with_config(|folder| {
            assert_eq!(Local::load().port, DEFAULT_LOCAL_PORT);

            std::fs::write(folder.join("local.json"), "{}").unwrap();
            assert_eq!(Local::load().port, DEFAULT_LOCAL_PORT);

            Local { port: 7400 }.save().unwrap();
            assert_eq!(Local::load().port, 7400);

            std::fs::write(
                folder.join("links.json"),
                r#"{"links":[{"repo":"/r/.git","root":"/r","server":"s","project_id":4,"project_name":"P"}]}"#,
            )
            .unwrap();
            let links = Links::load();
            assert_eq!(links.links[0].runs_on, RunsOn::Cloud);
            assert!(!links.links[0].local_only);
        });
    }
}
