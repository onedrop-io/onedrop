//! The server this computer is signed in to and its API token, kept in the system's keychain
//! (Keychain on macOS, Credential Manager on Windows, Secret Service on Linux), never on disk.

use keyring::Entry;
use serde::{Deserialize, Serialize};

const SERVICE: &str = "io.onedrop.desktop";
const ACCOUNT: &str = "session";

#[derive(Clone, Serialize, Deserialize)]
pub struct Session {
    /// The OneDrop install's address, e.g. `https://onedrop.example.com`.
    pub server: String,
    /// The API token the server gave the app when the user signed in (DESK-001).
    pub token: String,
}

fn entry() -> Result<Entry, String> {
    Entry::new(SERVICE, ACCOUNT).map_err(|error| error.to_string())
}

/// The saved session, or none when the app isn't signed in (or the keychain can't be read).
pub fn load() -> Option<Session> {
    let secret = entry().ok()?.get_password().ok()?;

    serde_json::from_str(&secret).ok()
}

/// Keep a sign-in. The desktop app and the `onedrop` command share it: one sign-in per computer (WT-001).
pub fn save(session: &Session) -> Result<(), String> {
    let secret = serde_json::to_string(session).map_err(|error| error.to_string())?;

    entry()?
        .set_password(&secret)
        .map_err(|error| error.to_string())
}

/// Forget the sign-in.
pub fn clear() -> Result<(), String> {
    match entry()?.delete_credential() {
        Ok(()) | Err(keyring::Error::NoEntry) => Ok(()),
        Err(error) => Err(error.to_string()),
    }
}
