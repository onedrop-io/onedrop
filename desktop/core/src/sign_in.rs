//! Signing in through the browser (DESK-001), as RFC 8252 describes for native apps: the app listens on a
//! loopback port, opens the server's approval page in the user's browser, and waits for the browser to come
//! back with a one-time code. PKCE means only this app, holding the verifier, can trade the code for a token.

use base64::engine::general_purpose::URL_SAFE_NO_PAD;
use base64::Engine;
use rand::distributions::Alphanumeric;
use rand::Rng;
use serde::{Deserialize, Serialize};
use sha2::{Digest, Sha256};
use std::io::{BufRead, BufReader, Write};
use std::net::{TcpListener, TcpStream};
use std::sync::atomic::{AtomicU64, Ordering};
use std::time::{Duration, Instant};
use url::Url;

/// How long the browser has to come back before the sign-in gives up.
const TIMEOUT: Duration = Duration::from_secs(600);

/// Bumped by every sign-in, so starting again (or cancelling) ends the one still waiting.
static ATTEMPT: AtomicU64 = AtomicU64::new(0);

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct Grant {
    pub code: String,
    pub code_verifier: String,
    pub redirect_uri: String,
}

fn random(length: usize) -> String {
    rand::thread_rng()
        .sample_iter(&Alphanumeric)
        .take(length)
        .map(char::from)
        .collect()
}

/// What this computer is called, e.g. "Jeff's MacBook Pro": the server names the app's token after it.
pub fn device_name() -> String {
    let name = whoami::devicename();

    if name.trim().is_empty() {
        "OneDrop desktop app".into()
    } else {
        name
    }
}

/// Open the server's sign-in page (with `open`, the browser) and wait for its one-time code.
pub async fn browser(
    server: &str,
    open: impl FnOnce(&str) -> Result<(), String>,
) -> Result<Grant, String> {
    let attempt = ATTEMPT.fetch_add(1, Ordering::SeqCst) + 1;
    let listener = TcpListener::bind("127.0.0.1:0").map_err(|error| error.to_string())?;
    let port = listener
        .local_addr()
        .map_err(|error| error.to_string())?
        .port();
    let redirect_uri = format!("http://127.0.0.1:{port}/callback");
    let verifier = random(64);
    let challenge = URL_SAFE_NO_PAD.encode(Sha256::digest(verifier.as_bytes()));
    let state = random(32);

    let mut page = Url::parse(server)
        .and_then(|base| base.join("/desktop/authorize"))
        .map_err(|_| "That isn't a web address.".to_string())?;
    page.query_pairs_mut()
        .append_pair("redirect_uri", &redirect_uri)
        .append_pair("state", &state)
        .append_pair("code_challenge", &challenge)
        .append_pair("code_challenge_method", "S256")
        .append_pair("device", &device_name());

    open(page.as_str())?;

    let code =
        tokio::task::spawn_blocking(move || wait_for_code(listener, &ATTEMPT, attempt, &state))
            .await
            .map_err(|error| error.to_string())??;

    Ok(Grant {
        code,
        code_verifier: verifier,
        redirect_uri,
    })
}

/// Stop waiting for the browser.
pub fn cancel() {
    ATTEMPT.fetch_add(1, Ordering::SeqCst);
}

/// `localhost:8000` → `http://localhost:8000`; `onedrop.example.com/x` → `https://onedrop.example.com` (as the app's
/// sign-in page does).
pub fn normalize_server(input: &str) -> Result<String, String> {
    let trimmed = input.trim();
    let local = ["localhost", "127.0.0.1", "[::1]"].iter().any(|host| {
        trimmed
            .strip_prefix(host)
            .is_some_and(|rest| rest.is_empty() || rest.starts_with(':') || rest.starts_with('/'))
    });
    let lower = trimmed.to_ascii_lowercase();
    let full = if lower.starts_with("http://") || lower.starts_with("https://") {
        trimmed.to_string()
    } else {
        format!("{}://{trimmed}", if local { "http" } else { "https" })
    };

    Url::parse(&full)
        .map(|url| url.origin().ascii_serialization())
        .map_err(|_| format!("{input:?} isn't a web address."))
}

/// Trade the browser's one-time code for an API token (DESK-001).
pub async fn exchange(server: &str, grant: &Grant) -> Result<String, String> {
    crate::api::use_tls();

    let response = reqwest::Client::new()
        .post(format!("{server}/api/v1/desktop/token"))
        .header("Accept", "application/json")
        .json(grant)
        .send()
        .await
        .map_err(|error| format!("Couldn't reach {server}: {error}"))?;
    let status = response.status();
    let body: serde_json::Value = response.json().await.unwrap_or_default();

    match body.get("token").and_then(|token| token.as_str()) {
        Some(token) if status.is_success() => Ok(token.to_string()),
        _ => Err(body
            .get("message")
            .and_then(|message| message.as_str())
            .map(str::to_owned)
            .unwrap_or_else(|| format!("Signing in failed ({status})."))),
    }
}

/// A device code for signing in on a computer without a browser (WT-001): the user enters `user_code` at
/// `verification_uri` in any browser.
#[derive(Debug, Clone, serde::Deserialize)]
pub struct DeviceCode {
    pub device_code: String,
    pub user_code: String,
    pub verification_uri: String,
    #[serde(default = "default_interval")]
    pub interval: u64,
    #[serde(default = "default_expiry")]
    pub expires_in: u64,
}

fn default_interval() -> u64 {
    5
}

fn default_expiry() -> u64 {
    600
}

/// Ask the server for a device code.
pub async fn device_code(server: &str) -> Result<DeviceCode, String> {
    crate::api::use_tls();

    let response = reqwest::Client::new()
        .post(format!("{server}/api/v1/device/code"))
        .header("Accept", "application/json")
        .json(&serde_json::json!({ "name": device_name() }))
        .send()
        .await
        .map_err(|error| format!("Couldn't reach {server}: {error}"))?;
    let status = response.status();
    let text = response.text().await.unwrap_or_default();

    if !status.is_success() {
        return Err(format!(
            "The server answered {status}. It may not offer signing in with a code."
        ));
    }

    serde_json::from_str(&text).map_err(|_| "The server's answer wasn't understood.".to_string())
}

/// Wait for the user to approve the device code, then return the token.
pub async fn device_token(server: &str, code: &DeviceCode) -> Result<String, String> {
    crate::api::use_tls();

    let client = reqwest::Client::new();
    let deadline = std::time::Instant::now() + Duration::from_secs(code.expires_in);
    let mut interval = Duration::from_secs(code.interval.max(1));

    loop {
        if std::time::Instant::now() > deadline {
            return Err("The code expired. Run `onedrop login --device` again.".into());
        }

        tokio::time::sleep(interval).await;

        let response = client
            .post(format!("{server}/api/v1/device/token"))
            .header("Accept", "application/json")
            .json(&serde_json::json!({ "device_code": code.device_code }))
            .send()
            .await;
        let Ok(response) = response else {
            continue;
        };
        let status = response.status().as_u16();
        let body: serde_json::Value = response.json().await.unwrap_or_default();

        match status {
            200..=299 => {
                return body
                    .get("token")
                    .and_then(|token| token.as_str())
                    .map(str::to_owned)
                    .ok_or_else(|| "The server's answer wasn't understood.".into())
            }
            428 => {
                if body.get("error").and_then(|e| e.as_str()) == Some("slow_down") {
                    interval += Duration::from_secs(5);
                }
            }
            410 => return Err("The code expired. Run `onedrop login --device` again.".into()),
            403 => return Err("Signing in was refused in the browser.".into()),
            _ => {
                return Err(body
                    .get("message")
                    .and_then(|message| message.as_str())
                    .map(str::to_owned)
                    .unwrap_or_else(|| format!("The server answered {status}.")))
            }
        }
    }
}

/// Wait for the browser's callback until it comes, `attempts` moves past `attempt` (cancelled), or TIMEOUT.
fn wait_for_code(
    listener: TcpListener,
    attempts: &AtomicU64,
    attempt: u64,
    state: &str,
) -> Result<String, String> {
    listener
        .set_nonblocking(true)
        .map_err(|error| error.to_string())?;
    let deadline = Instant::now() + TIMEOUT;

    loop {
        if attempts.load(Ordering::SeqCst) != attempt {
            return Err("cancelled".into());
        }

        if Instant::now() > deadline {
            return Err("The browser didn't finish signing in. Try again.".into());
        }

        match listener.accept() {
            Ok((stream, _)) => {
                if let Some(result) = answer(stream, state) {
                    return result;
                }
            }
            Err(error) if error.kind() == std::io::ErrorKind::WouldBlock => {
                std::thread::sleep(Duration::from_millis(100));
            }
            Err(error) => return Err(error.to_string()),
        }
    }
}

/// Answer one request to the loopback address. None for requests that aren't the sign-in's callback
/// (a favicon, say), so the app keeps waiting.
fn answer(mut stream: TcpStream, state: &str) -> Option<Result<String, String>> {
    stream.set_nonblocking(false).ok()?;
    stream.set_read_timeout(Some(Duration::from_secs(5))).ok()?;

    let mut request_line = String::new();
    BufReader::new(&stream).read_line(&mut request_line).ok()?;

    let target = request_line.split_whitespace().nth(1)?;
    let url = Url::parse(&format!("http://127.0.0.1{target}")).ok()?;

    if url.path() != "/callback" {
        let _ = stream
            .write_all(b"HTTP/1.1 404 Not Found\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");

        return None;
    }

    let query = |name: &str| {
        url.query_pairs()
            .find(|(key, _)| key == name)
            .map(|(_, value)| value.into_owned())
    };

    let result = if query("state").as_deref() != Some(state) {
        Err("The sign-in didn't match this app. Try again.".to_string())
    } else if let Some(code) = query("code") {
        Ok(code)
    } else {
        Err("cancelled".to_string())
    };

    let (title, message) = match &result {
        Ok(_) => (
            "You're signed in",
            "Go back to the OneDrop app. You can close this tab.",
        ),
        Err(error) if error == "cancelled" => ("Sign-in cancelled", "You can close this tab."),
        Err(_) => (
            "Sign-in didn't work",
            "Go back to the OneDrop app and try again.",
        ),
    };
    let body = format!(
        "<!doctype html><meta charset=utf-8><title>{title}</title><style>:root{{color-scheme:light dark}}body{{margin:0;min-height:100vh;display:grid;place-items:center;font-family:ui-sans-serif,system-ui,sans-serif}}main{{text-align:center}}h1{{font-size:1.1rem;margin:0 0 .5rem}}p{{margin:0;opacity:.7;font-size:.9rem}}</style><main><h1>{title}</h1><p>{message}</p></main>"
    );
    let _ = write!(
        stream,
        "HTTP/1.1 200 OK\r\nContent-Type: text/html; charset=utf-8\r\nContent-Length: {}\r\nCache-Control: no-store\r\nConnection: close\r\n\r\n{body}",
        body.len()
    );

    Some(result)
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn servers_are_normalised_like_the_apps_sign_in_page() {
        assert_eq!(
            normalize_server("localhost:8000").unwrap(),
            "http://localhost:8000"
        );
        assert_eq!(
            normalize_server("onedrop.example.com/x").unwrap(),
            "https://onedrop.example.com"
        );
        assert_eq!(
            normalize_server(" https://onedrop.io/ ").unwrap(),
            "https://onedrop.io"
        );
    }
    use std::io::Read;

    /// Start waiting on a fresh loopback port; returns the port and the wait's outcome.
    fn waiting(
        attempts: &'static AtomicU64,
        state: &'static str,
    ) -> (u16, std::thread::JoinHandle<Result<String, String>>) {
        let listener = TcpListener::bind("127.0.0.1:0").unwrap();
        let port = listener.local_addr().unwrap().port();
        let attempt = attempts.load(Ordering::SeqCst);

        (
            port,
            std::thread::spawn(move || wait_for_code(listener, attempts, attempt, state)),
        )
    }

    /// What the browser sees for a request to the loopback address.
    fn visit(port: u16, path: &str) -> String {
        let mut stream = TcpStream::connect(("127.0.0.1", port)).unwrap();
        write!(stream, "GET {path} HTTP/1.1\r\nHost: 127.0.0.1\r\n\r\n").unwrap();
        let mut response = String::new();
        stream.read_to_string(&mut response).unwrap();

        response
    }

    #[test]
    fn the_callback_hands_over_the_code() {
        static ATTEMPTS: AtomicU64 = AtomicU64::new(0);
        let (port, wait) = waiting(&ATTEMPTS, "s1");

        assert!(visit(port, "/favicon.ico").starts_with("HTTP/1.1 404"));
        let page = visit(port, "/callback?code=abc&state=s1");

        assert!(page.contains("You're signed in"));
        assert_eq!(wait.join().unwrap(), Ok("abc".to_string()));
    }

    #[test]
    fn a_callback_for_another_sign_in_is_refused() {
        static ATTEMPTS: AtomicU64 = AtomicU64::new(0);
        let (port, wait) = waiting(&ATTEMPTS, "s1");

        assert!(visit(port, "/callback?code=abc&state=other").contains("didn't work"));
        assert!(wait.join().unwrap().is_err());
    }

    #[test]
    fn cancelling_in_the_browser_ends_the_wait() {
        static ATTEMPTS: AtomicU64 = AtomicU64::new(0);
        let (port, wait) = waiting(&ATTEMPTS, "s1");

        assert!(visit(port, "/callback?error=access_denied&state=s1").contains("Sign-in cancelled"));
        assert_eq!(wait.join().unwrap(), Err("cancelled".to_string()));
    }

    #[test]
    fn cancelling_in_the_app_ends_the_wait() {
        static ATTEMPTS: AtomicU64 = AtomicU64::new(0);
        let (_port, wait) = waiting(&ATTEMPTS, "s1");

        ATTEMPTS.fetch_add(1, Ordering::SeqCst);

        assert_eq!(wait.join().unwrap(), Err("cancelled".to_string()));
    }
}
