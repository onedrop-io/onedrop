//! The sign-in's Tauri commands. The sign-in itself (the keychain entry) is shared with the `onedrop` command
//! (`onedrop_core::session`, WT-001): signing in or out in either does both.

pub use onedrop_core::session::{load, Session};

#[tauri::command]
pub fn session_load() -> Option<Session> {
    load()
}

#[tauri::command]
pub fn session_save(session: Session) -> Result<(), String> {
    onedrop_core::session::save(&session)
}

/// Signing out also stops what ran with the session: forwards, the network, the device link (DESK-007..011).
#[tauri::command]
pub fn session_clear(app: tauri::AppHandle) -> Result<(), String> {
    crate::desktop::stop(&app);

    onedrop_core::session::clear()
}
