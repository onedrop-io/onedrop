//! Signing in through the browser (DESK-001): the Tauri commands over `onedrop_core::sign_in`, which the `onedrop`
//! command uses too.

pub use onedrop_core::sign_in::{device_name, Grant};
use tauri::AppHandle;
use tauri_plugin_opener::OpenerExt;

/// Open the server's sign-in page in the browser and wait for its one-time code.
#[tauri::command]
pub async fn sign_in(app: AppHandle, server: String) -> Result<Grant, String> {
    onedrop_core::sign_in::browser(&server, |page| {
        app.opener()
            .open_url(page, None::<&str>)
            .map_err(|error| error.to_string())
    })
    .await
}

/// Stop waiting for the browser.
#[tauri::command]
pub fn cancel_sign_in() {
    onedrop_core::sign_in::cancel();
}
