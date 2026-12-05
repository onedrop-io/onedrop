//! Worktrees in the desktop app (WT-006, WT-010): while it's open the app runs this computer's sandboxes (the relay)
//! and the worktree engine, taking over from `onedrop daemon`; lists the linked repositories' worktrees in the menu
//! bar; links a folder; and installs the `onedrop` command.

use crate::{desktop, relay, tray};
use onedrop_core::api::{Api, DeviceLink, Named, Project};
use onedrop_core::engine::{Engine, SyncState};
use onedrop_core::linking::{self, Chooser, Request};
use onedrop_core::local::LocalProxy;
use onedrop_core::runner::{self, RunnerLock};
use onedrop_core::settings::{self, RunsOn};
use serde::Serialize;
use std::path::PathBuf;
use std::sync::{Arc, Mutex};
use std::time::Duration;
use tauri::async_runtime::JoinHandle;
use tauri::{AppHandle, Manager};
use tauri_plugin_dialog::{DialogExt, MessageDialogButtons, MessageDialogKind};

#[derive(Default)]
pub struct Worktrees {
    engine: Mutex<Option<Arc<Engine>>>,
    tasks: Mutex<Vec<JoinHandle<()>>>,
    lock: Mutex<Option<RunnerLock>>,
}

/// A worktree's line in the menu bar.
#[derive(Debug, Clone, Serialize)]
pub struct Line {
    pub task_id: u64,
    pub folder: String,
    pub state: String,
}

/// Take over the computer from `onedrop daemon` and run its sandboxes and worktrees (signing in).
pub fn start(app: &AppHandle, api: &Api, link: Option<DeviceLink>) {
    stop(app);

    let handle = app.clone();
    let api = api.clone();
    let device = desktop::device_id(app);

    let starting = tauri::async_runtime::spawn(async move {
        let Some(lock) = runner::take_over(Duration::from_secs(10)).await else {
            eprintln!("[onedrop] another runner keeps this computer's sandboxes; the app leaves them to it");
            return;
        };

        let state = handle.state::<Worktrees>();
        *state.lock.lock().unwrap() = Some(lock);

        relay::start(&handle, api.clone(), device, link);

        let changed = handle.clone();
        let engine = Engine::new(api.clone(), device, move || tray::refresh(&changed));
        *state.engine.lock().unwrap() = Some(engine.clone());

        let running = tauri::async_runtime::spawn(engine.run());
        let local = tauri::async_runtime::spawn(async move {
            if let Err(error) = LocalProxy::new(api)
                .serve(settings::Local::load().port)
                .await
            {
                eprintln!("[onedrop] {error}");
            }
        });

        state.tasks.lock().unwrap().extend([running, local]);
    });

    app.state::<Worktrees>()
        .tasks
        .lock()
        .unwrap()
        .push(starting);
}

/// Stop them, letting `onedrop daemon` take over (signing out, quitting).
pub fn stop(app: &AppHandle) {
    let state = app.state::<Worktrees>();

    for task in state.tasks.lock().unwrap().drain(..) {
        task.abort();
    }

    *state.engine.lock().unwrap() = None;
    relay::stop(app);
    *state.lock.lock().unwrap() = None;
}

/// The worktrees being synced, with their state.
pub fn lines(app: &AppHandle) -> Vec<Line> {
    let Some(engine) = app.state::<Worktrees>().engine.lock().unwrap().clone() else {
        return vec![];
    };

    engine
        .worktrees()
        .into_iter()
        // Worktrees' tasks; a main checkout synced to Main is the project itself, shown with the projects.
        .filter_map(|(target, folder, state)| {
            Some(Line {
                task_id: target.task_id()?,
                folder: folder
                    .file_name()
                    .map(|name| name.to_string_lossy().into_owned())
                    .unwrap_or_default(),
                state: describe(state.as_ref()),
            })
        })
        .collect()
}

/// A sync state in words.
pub fn describe(state: Option<&SyncState>) -> String {
    match state {
        None => "Starting".into(),
        Some(SyncState::Synced) => "Synced".into(),
        Some(SyncState::Sending(count)) => format!("Sending {count} files"),
        Some(SyncState::Waiting) => "Changes wait while it sleeps".into(),
        Some(SyncState::Offline) => "Offline".into(),
        Some(SyncState::Failed(error)) => format!("Failed: {error}"),
    }
}

#[tauri::command]
pub fn worktrees_list(app: AppHandle) -> Vec<Line> {
    lines(&app)
}

/// The app picks for itself what `onedrop link` would ask: the first of the repository's projects, the first
/// organization, and the cloud.
struct Defaults;

impl Chooser for Defaults {
    fn project(&self, _found: &[Project]) -> Option<usize> {
        Some(0)
    }

    fn organization(&self, _organizations: &[Named]) -> usize {
        0
    }

    fn runs_on(&self) -> RunsOn {
        RunsOn::Cloud
    }
}

/// Link a folder (WT-010): choose it, link its repository, and say what happened.
#[tauri::command]
pub async fn worktrees_link_folder(app: AppHandle) -> Result<Option<String>, String> {
    let (picked, chosen) = tokio::sync::oneshot::channel();
    app.dialog()
        .file()
        .set_title("Link a repository to OneDrop")
        .pick_folder(move |folder| {
            let _ = picked.send(folder);
        });

    let Some(folder) = chosen.await.ok().flatten() else {
        return Ok(None);
    };
    let folder: PathBuf = folder.into_path().map_err(|error| error.to_string())?;

    let api = desktop::api(&app)?;
    let link = linking::link(
        &api,
        &Request {
            dir: folder,
            ..Default::default()
        },
        &Defaults,
    )
    .await?;

    if let Some(engine) = app.state::<Worktrees>().engine.lock().unwrap().clone() {
        engine.rescan();
    }

    Ok(Some(format!(
        "{} is linked to {}. Each of its worktrees gets its own copy.",
        link.root.display(),
        link.project_name
    )))
}

/// Where the `onedrop` command goes: /usr/local/bin when it can be written, else ~/.local/bin.
fn install_dir() -> PathBuf {
    let system = PathBuf::from("/usr/local/bin");
    let writable = std::fs::metadata(&system)
        .map(|meta| !meta.permissions().readonly())
        .unwrap_or(false)
        && tempfile_in(&system);

    if cfg!(unix) && writable {
        system
    } else {
        dirs::home_dir().unwrap_or_default().join(".local/bin")
    }
}

fn tempfile_in(dir: &std::path::Path) -> bool {
    let probe = dir.join(format!(".onedrop-probe-{}", std::process::id()));
    let ok = std::fs::write(&probe, b"").is_ok();
    let _ = std::fs::remove_file(&probe);

    ok
}

/// The `onedrop` binary bundled with the app, next to its own executable. It's bundled as `onedrop-cli`: Tauri copies
/// a sidecar into `target/<profile>/` under its own name, where `onedrop` would overwrite the command's own build.
fn bundled_cli() -> Option<PathBuf> {
    let exe = std::env::current_exe().ok()?;
    let dir = exe.parent()?;
    let name = if cfg!(windows) {
        "onedrop-cli.exe"
    } else {
        "onedrop-cli"
    };

    [dir.join(name), dir.join("../Resources").join(name)]
        .into_iter()
        .find(|path| path.exists())
}

/// "Install the onedrop command" (WT-010): link the bundled binary onto the PATH, after asking.
#[tauri::command]
pub async fn cli_install(app: AppHandle) -> Result<String, String> {
    let source =
        bundled_cli().ok_or("This build of the app doesn't include the onedrop command.")?;
    let dir = install_dir();
    let target = dir.join(if cfg!(windows) {
        "onedrop.exe"
    } else {
        "onedrop"
    });

    let (answer, answered) = tokio::sync::oneshot::channel();
    app.dialog()
        .message(format!(
            "This puts the onedrop command in {}, so your terminal and your agents can use it.",
            dir.display()
        ))
        .title("Install the onedrop command?")
        .kind(MessageDialogKind::Info)
        .buttons(MessageDialogButtons::OkCancelCustom(
            "Install".into(),
            "Cancel".into(),
        ))
        .show(move |agreed| {
            let _ = answer.send(agreed);
        });

    if !answered.await.unwrap_or(false) {
        return Err("cancelled".into());
    }

    std::fs::create_dir_all(&dir).map_err(|error| format!("{}: {error}", dir.display()))?;
    let _ = std::fs::remove_file(&target);

    #[cfg(unix)]
    std::os::unix::fs::symlink(&source, &target)
        .map_err(|error| format!("{}: {error}", target.display()))?;
    #[cfg(not(unix))]
    std::fs::copy(&source, &target)
        .map(|_| ())
        .map_err(|error| format!("{}: {error}", target.display()))?;

    let on_path = std::env::var_os("PATH")
        .map(|path| std::env::split_paths(&path).any(|entry| entry == dir))
        .unwrap_or(false);

    Ok(if on_path {
        "Installed. Run `onedrop link` in a repository to start.".to_string()
    } else {
        format!(
            "Installed in {}. Add it to your PATH, then run `onedrop link` in a repository.",
            dir.display()
        )
    })
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn sync_states_read_plainly() {
        assert_eq!(describe(Some(&SyncState::Sending(12))), "Sending 12 files");
        assert_eq!(
            describe(Some(&SyncState::Waiting)),
            "Changes wait while it sleeps"
        );
        assert_eq!(describe(None), "Starting");
    }
}
