//! Running projects on this computer (DESK-010) in the app: the Tauri commands over `onedrop_core::relay`, which
//! `onedrop daemon` runs too when the app isn't open (WT-006).

use crate::desktop::changed;
use onedrop_core::docker::DockerStatus;
pub use onedrop_core::relay::{DeviceStatus, Relay};
use std::sync::Arc;
use tauri::{AppHandle, Manager};

/// The app's relay, managed as Tauri state.
pub struct AppRelay(pub Arc<Relay>);

impl AppRelay {
    pub fn new(app: &AppHandle) -> Self {
        let handle = app.clone();

        Self(Relay::new(move || changed(&handle)))
    }
}

fn relay(app: &AppHandle) -> Arc<Relay> {
    app.state::<AppRelay>().0.clone()
}

/// Start the device link (signing in).
pub fn start(
    app: &AppHandle,
    api: onedrop_core::api::Api,
    device: Option<u64>,
    link: Option<onedrop_core::api::DeviceLink>,
) {
    relay(app).start(api, device, link);
}

/// Stop the device link (signing out).
pub fn stop(app: &AppHandle) {
    relay(app).stop();
}

#[tauri::command]
pub fn devices_status(app: AppHandle) -> DeviceStatus {
    relay(&app).status()
}

#[tauri::command]
pub async fn docker_status(app: AppHandle) -> DockerStatus {
    relay(&app).docker_status().await
}

/// Download the sandbox image (one download at a time; a second caller waits for the first).
#[tauri::command]
pub async fn docker_prepare(app: AppHandle) -> Result<DockerStatus, String> {
    relay(&app).docker_prepare().await
}
