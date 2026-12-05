//! This computer's OneDrop folder, shared by `onedrop local` and OneDrop's own settings: the platform's config
//! folder (`~/Library/Application Support/onedrop`, `~/.config/onedrop`, `%APPDATA%\onedrop`), or
//! `ONEDROP_CONFIG_DIR`. Never in a repository.

use std::path::{Path, PathBuf};

/// The folder.
pub fn dir() -> PathBuf {
    if let Some(dir) = std::env::var_os("ONEDROP_CONFIG_DIR").filter(|dir| !dir.is_empty()) {
        return PathBuf::from(dir);
    }

    dirs::config_dir()
        .unwrap_or_else(|| dirs::home_dir().unwrap_or_default().join(".config"))
        .join("onedrop")
}

/// Whether two paths are the same folder (through symlinks, e.g. macOS's /tmp and /private/tmp).
pub fn same_path(a: &Path, b: &Path) -> bool {
    let canonical =
        |path: &Path| std::fs::canonicalize(path).unwrap_or_else(|_| path.to_path_buf());

    a == b || canonical(a) == canonical(b)
}

#[cfg(test)]
pub(crate) mod tests {
    use std::path::Path;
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
}
