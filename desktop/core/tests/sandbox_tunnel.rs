//! The engine against the sandbox's real tunnel (docker/sandbox/tunnel.mjs with sync.mjs and exec.mjs): a worktree's
//! files reach the copy's app folder, renames and deletions follow, and commands run there. Skipped without Node.

use base64::engine::general_purpose::URL_SAFE_NO_PAD;
use base64::Engine;
use onedrop_core::api::{Api, Target};
use onedrop_core::session::Session;
use onedrop_core::{engine, exec, git, sync, tunnel};
use sha2::{Digest, Sha256};
use std::path::Path;
use std::process::Command;
use std::sync::{Arc, Mutex};
use std::time::Duration;
use tokio::io::{AsyncReadExt, AsyncWriteExt};

fn hmac(key: &[u8], message: &[u8]) -> Vec<u8> {
    let mut block = [0u8; 64];
    block[..key.len()].copy_from_slice(key);
    let inner: Vec<u8> = block.iter().map(|byte| byte ^ 0x36).collect();
    let outer: Vec<u8> = block.iter().map(|byte| byte ^ 0x5c).collect();
    let inner_hash = Sha256::new()
        .chain_update(&inner)
        .chain_update(message)
        .finalize();

    Sha256::new()
        .chain_update(&outer)
        .chain_update(inner_hash)
        .finalize()
        .to_vec()
}

fn ticket(purpose: &str) -> String {
    let expires = std::time::SystemTime::now()
        .duration_since(std::time::UNIX_EPOCH)
        .unwrap()
        .as_secs()
        + 60;
    let body = URL_SAFE_NO_PAD.encode(format!(r#"{{"p":"{purpose}","exp":{expires},"u":1}}"#));

    format!(
        "{body}.{}",
        URL_SAFE_NO_PAD.encode(hmac(b"test-key", body.as_bytes()))
    )
}

fn free_port() -> u16 {
    std::net::TcpListener::bind("127.0.0.1:0")
        .unwrap()
        .local_addr()
        .unwrap()
        .port()
}

fn git_in(dir: &Path, args: &[&str]) {
    let output = Command::new("git")
        .arg("-C")
        .arg(dir)
        .args(args)
        .env("GIT_AUTHOR_NAME", "T")
        .env("GIT_AUTHOR_EMAIL", "t@example.com")
        .env("GIT_COMMITTER_NAME", "T")
        .env("GIT_COMMITTER_EMAIL", "t@example.com")
        .output()
        .unwrap();
    assert!(
        output.status.success(),
        "{}",
        String::from_utf8_lossy(&output.stderr)
    );
}

async fn round(port: u16, root: &Path, cache: &mut sync::HashCache) -> usize {
    let socket = tunnel::connect(&tunnel::local_url(port, &ticket("sync")))
        .await
        .expect("the sync channel opens");
    let mut client = sync::Client::new(socket);
    let remote = client.manifest().await.unwrap();
    let local = cache.scan(root, &git::file_set(root).unwrap());
    let plan = sync::diff(&local, &remote);

    for batch in sync::batches(&plan, &local) {
        client.send_batch(root, &batch, &local).await.unwrap();
    }

    let after = client.manifest().await.unwrap();
    assert!(
        sync::diff(&local, &after).is_empty(),
        "the copy matches the worktree"
    );
    client.close().await;

    plan.count()
}

#[tokio::test]
async fn a_worktree_syncs_to_the_copy_and_commands_run_there() {
    if Command::new("node").arg("--version").output().is_err() {
        return;
    }

    let home = tempfile::tempdir().unwrap();
    let app = tempfile::tempdir().unwrap();
    let work = tempfile::tempdir().unwrap();
    std::fs::create_dir_all(home.path().join(".onedrop")).unwrap();
    std::fs::write(home.path().join(".onedrop/tunnel-key"), "test-key").unwrap();

    // The worktree: tracked, new and ignored files.
    let root = work.path();
    git_in(root, &["init", "-q", "-b", "main"]);
    std::fs::write(root.join(".gitignore"), ".env\n").unwrap();
    std::fs::write(root.join("README.md"), "hello\n").unwrap();
    std::fs::create_dir_all(root.join("src/old")).unwrap();
    std::fs::write(root.join("src/old/a.txt"), "moved later\n").unwrap();
    std::fs::write(root.join("big.bin"), vec![7u8; 3 * 1024 * 1024 + 11]).unwrap();
    std::fs::write(root.join(".env"), "SECRET=1\n").unwrap();
    git_in(root, &["add", "."]);
    git_in(root, &["commit", "-q", "-m", "first"]);
    std::fs::write(root.join("new.txt"), "untracked\n").unwrap();
    // A file the copy made itself (its own .env): sync never touches it.
    std::fs::write(app.path().join(".env"), "COPY=1\n").unwrap();

    let (port, proxy_port) = (free_port(), free_port());
    let script = Path::new(env!("CARGO_MANIFEST_DIR")).join("../../docker/sandbox/tunnel.mjs");
    let mut node = tokio::process::Command::new("node")
        .arg(script)
        .env("HOME", home.path())
        .env("ONEDROP_APP_DIR", app.path())
        .env("TUNNEL_PORT", port.to_string())
        .env("TUNNEL_PROXY_PORT", proxy_port.to_string())
        .kill_on_drop(true)
        .spawn()
        .unwrap();

    for _ in 0..100 {
        if tokio::net::TcpStream::connect(("127.0.0.1", port))
            .await
            .is_ok()
        {
            break;
        }
        tokio::time::sleep(Duration::from_millis(50)).await;
    }

    let mut cache = sync::HashCache::default();
    assert_eq!(round(port, root, &mut cache).await, 5);
    assert_eq!(
        std::fs::read_to_string(app.path().join("README.md")).unwrap(),
        "hello\n"
    );
    assert_eq!(
        std::fs::read(app.path().join("big.bin")).unwrap().len(),
        3 * 1024 * 1024 + 11
    );
    assert_eq!(
        std::fs::read_to_string(app.path().join(".env")).unwrap(),
        "COPY=1\n"
    );

    // Nothing changed: nothing to send.
    assert_eq!(round(port, root, &mut cache).await, 0);

    // A move, a deletion and an edit.
    std::fs::create_dir_all(root.join("src/new")).unwrap();
    std::fs::rename(root.join("src/old/a.txt"), root.join("src/new/a.txt")).unwrap();
    std::fs::remove_file(root.join("new.txt")).unwrap();
    std::fs::write(root.join("README.md"), "changed\n").unwrap();
    assert_eq!(round(port, root, &mut cache).await, 3);
    assert!(!app.path().join("src/old/a.txt").exists());
    assert_eq!(
        std::fs::read_to_string(app.path().join("src/new/a.txt")).unwrap(),
        "moved later\n"
    );
    assert!(!app.path().join("new.txt").exists());
    assert_eq!(
        std::fs::read_to_string(app.path().join("README.md")).unwrap(),
        "changed\n"
    );
    assert!(app.path().join(".env").exists());

    // A command in the copy's app folder.
    let socket = tunnel::connect(&tunnel::local_url(port, &ticket("exec")))
        .await
        .unwrap();
    let output = exec::capture(
        socket,
        &exec::Command::new(["cat", "README.md"]),
        Duration::from_secs(20),
    )
    .await
    .unwrap();
    assert_eq!(output.code, 0, "stderr: {}", output.stderr);
    assert_eq!(output.stdout, "changed\n");

    let socket = tunnel::connect(&tunnel::local_url(port, &ticket("exec")))
        .await
        .unwrap();
    let failed = exec::capture(
        socket,
        &exec::Command::new(["bash", "-c", "echo oops >&2; exit 4"]),
        Duration::from_secs(20),
    )
    .await
    .unwrap();
    assert_eq!(failed.code, 4);
    assert_eq!(failed.stderr, "oops\n");

    node.kill().await.ok();
}

/// Start the sandbox's tunnel on a free port, serving `app` as the copy's app folder.
async fn start_tunnel(home: &Path, app: &Path) -> (u16, tokio::process::Child) {
    std::fs::create_dir_all(home.join(".onedrop")).unwrap();
    std::fs::write(home.join(".onedrop/tunnel-key"), "test-key").unwrap();
    let (port, proxy_port) = (free_port(), free_port());
    let script = Path::new(env!("CARGO_MANIFEST_DIR")).join("../../docker/sandbox/tunnel.mjs");
    let node = tokio::process::Command::new("node")
        .arg(script)
        .env("HOME", home)
        .env("ONEDROP_APP_DIR", app)
        .env("TUNNEL_PORT", port.to_string())
        .env("TUNNEL_PROXY_PORT", proxy_port.to_string())
        .kill_on_drop(true)
        .spawn()
        .unwrap();

    for _ in 0..100 {
        if tokio::net::TcpStream::connect(("127.0.0.1", port))
            .await
            .is_ok()
        {
            break;
        }
        tokio::time::sleep(Duration::from_millis(50)).await;
    }

    (port, node)
}

/// A stand-in for the server's API: answers every tunnel request with `tunnel` and every report with no restart,
/// keeping "METHOD path body" for each request.
async fn stand_in_server(tunnel: serde_json::Value) -> (String, Arc<Mutex<Vec<String>>>) {
    let listener = tokio::net::TcpListener::bind("127.0.0.1:0").await.unwrap();
    let address = format!("http://{}", listener.local_addr().unwrap());
    let requests = Arc::new(Mutex::new(vec![]));
    let seen = requests.clone();

    tokio::spawn(async move {
        loop {
            let (mut stream, _) = listener.accept().await.unwrap();
            let seen = seen.clone();
            let tunnel = tunnel.clone();

            tokio::spawn(async move {
                let mut data = vec![];
                let mut buffer = [0u8; 8192];

                let (head, body) = loop {
                    let read = stream.read(&mut buffer).await.unwrap();
                    data.extend_from_slice(&buffer[..read]);
                    let Some(end) = data.windows(4).position(|w| w == b"\r\n\r\n") else {
                        continue;
                    };
                    let head = String::from_utf8_lossy(&data[..end]).into_owned();
                    let length: usize = head
                        .lines()
                        .find_map(|line| {
                            let (name, value) = line.split_once(':')?;
                            name.eq_ignore_ascii_case("content-length")
                                .then(|| value.trim().parse().ok())?
                        })
                        .unwrap_or(0);

                    if data.len() >= end + 4 + length {
                        break (
                            head,
                            String::from_utf8_lossy(&data[end + 4..end + 4 + length]).into_owned(),
                        );
                    }
                };
                let request_line = head.lines().next().unwrap_or_default();
                let mut parts = request_line.split(' ');
                let (method, path) = (
                    parts.next().unwrap_or_default(),
                    parts.next().unwrap_or_default(),
                );
                seen.lock().unwrap().push(format!("{method} {path} {body}"));

                let answer = if path.ends_with("/tunnel") {
                    tunnel.to_string()
                } else if path.ends_with("/main/wake") {
                    serde_json::json!({
                        "id": 3, "name": "App", "organization": { "id": 1, "name": "Acme", "slug": "acme" },
                        "remote": null, "runs_on": "cloud", "computer": null, "local_only": false,
                        "main_checkout": true, "url": "https://onedrop.test/projects/3",
                        "main_url": "https://main-3.onedrop.test",
                    })
                    .to_string()
                } else {
                    r#"{"restart":false}"#.to_string()
                };
                let response = format!(
                    "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: {}\r\nConnection: close\r\n\r\n{answer}",
                    answer.len()
                );
                let _ = stream.write_all(response.as_bytes()).await;
            });
        }
    });

    (address, requests)
}

fn repository_with(files: &[(&str, &str)]) -> tempfile::TempDir {
    let work = tempfile::tempdir().unwrap();
    git_in(work.path(), &["init", "-q", "-b", "main"]);

    for (path, contents) in files {
        std::fs::write(work.path().join(path), contents).unwrap();
    }

    git_in(work.path(), &["add", "."]);
    git_in(work.path(), &["commit", "-q", "-m", "first"]);

    work
}

#[tokio::test]
async fn the_main_checkout_syncs_to_main_through_the_projects_main_endpoints() {
    if Command::new("node").arg("--version").output().is_err() {
        return;
    }

    let home = tempfile::tempdir().unwrap();
    let app = tempfile::tempdir().unwrap();
    let work = repository_with(&[("README.md", "main checkout\n")]);
    let (port, mut node) = start_tunnel(home.path(), app.path()).await;

    let (server, requests) = stand_in_server(serde_json::json!({
        "awake": true,
        "url": tunnel::local_url(port, &ticket("sync")),
        "ticket": "t",
        "device": null,
    }))
    .await;
    let api = Api::new(&Session {
        server,
        token: "5|secret".into(),
    });

    let sent = engine::send_once(&api, Some(5), Target::Main(3), 3, work.path())
        .await
        .unwrap();

    assert_eq!(sent, Some(1));
    assert_eq!(
        std::fs::read_to_string(app.path().join("README.md")).unwrap(),
        "main checkout\n"
    );

    let requests = requests.lock().unwrap().clone();
    assert!(
        requests
            .iter()
            .any(|r| r.starts_with("POST /api/v1/projects/3/main/tunnel")
                && r.contains(r#""purpose":"sync""#)),
        "{requests:?}"
    );
    assert!(
        requests
            .iter()
            .any(|r| r.starts_with("POST /api/v1/projects/3/main/sync")
                && r.contains(r#""state":"synced""#)),
        "{requests:?}"
    );
    assert!(
        !requests.iter().any(|r| r.contains("/tasks/")),
        "Main never uses a task's endpoints: {requests:?}"
    );

    node.kill().await.ok();
}

#[tokio::test]
async fn changes_to_a_sleeping_main_wait_and_say_so() {
    let work = repository_with(&[("README.md", "hello\n")]);
    let (server, requests) = stand_in_server(
        serde_json::json!({ "awake": false, "url": null, "ticket": null, "device": null }),
    )
    .await;
    let api = Api::new(&Session {
        server,
        token: "5|secret".into(),
    });

    let sent = engine::send_once(&api, Some(5), Target::Main(3), 3, work.path())
        .await
        .unwrap();

    assert_eq!(sent, None, "nothing goes to a sleeping Main");
    let requests = requests.lock().unwrap().clone();
    assert!(requests
        .iter()
        .any(|r| r.starts_with("POST /api/v1/projects/3/main/sync")
            && r.contains(r#""state":"waiting""#)));
}

#[tokio::test]
async fn waking_main_gives_its_address() {
    let (server, requests) = stand_in_server(serde_json::json!({})).await;
    let api = Api::new(&Session {
        server,
        token: "5|secret".into(),
    });

    let (running, project) = api.wake_main(3).await.unwrap();

    assert!(running);
    assert_eq!(
        project.main_url.as_deref(),
        Some("https://main-3.onedrop.test")
    );
    assert!(requests.lock().unwrap()[0].starts_with("POST /api/v1/projects/3/main/wake"));
}
