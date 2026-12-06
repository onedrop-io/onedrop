//! The addresses (LOCAL-002, LOCAL-004): `http://<worktree>.<repository>.localhost:<port>` on 127.0.0.1, passing HTTP
//! and WebSockets to the worktree's stack. A visit makes the stack when there's none (a worktree's copied from the
//! main checkout's), starts or unfreezes one that's asleep, and keeps it awake; meanwhile the page says what's
//! happening and reloads itself. A stack sleeps as OneDrop's sandboxes do (LOCAL-005, SBX-007): frozen
//! `AWAKE_SECONDS` after it was last used (a request through its address, a change to a file git tracks in its
//! worktree) or held (`exec`, `shell`), unfrozen at once by the next use. One process serves them (whoever holds `stacks.lock`): `onedrop serve`, or
//! `onedrop daemon`.

use crate::stacks::{self, Missing, Registry, Stack};
use crate::watch::Watch;
use crate::{config, docker, idle};
use std::collections::HashMap;
use std::fs::{File, OpenOptions};
use std::path::PathBuf;
use std::sync::{Arc, Mutex};
use std::time::{Duration, Instant};
use tokio::io::{AsyncReadExt, AsyncWriteExt};
use tokio::net::{TcpListener, TcpStream};

/// A request's head may be at most this big.
const MAX_HEAD: usize = 64 * 1024;

/// A stack seen running this recently is passed through without asking Docker again.
const SEEN_FOR: Duration = Duration::from_secs(10);

/// How often Docker's list of stacks is read: to bring the sleep clock in line with it, renew held stacks and find
/// worktrees to watch. Shorter than `AWAKE_SECONDS`, so a hold keeps its stack awake.
const SWEEP_EVERY: Duration = Duration::from_secs(10);

/// A stack whose worktree has been gone this long is removed (a `git worktree move` gets the time to finish).
const GONE_FOR: Duration = Duration::from_secs(10 * 60);

/// Held by the process serving the addresses.
pub struct ServeLock {
    _file: File,
}

/// Take the serving lock if nobody holds it.
pub fn try_lock() -> Option<ServeLock> {
    let dir = config::dir();
    std::fs::create_dir_all(&dir).ok()?;
    let file = OpenOptions::new()
        .create(true)
        .truncate(false)
        .write(true)
        .open(dir.join("stacks.lock"))
        .ok()?;

    file.try_lock().ok()?;

    Some(ServeLock { _file: file })
}

/// Whether some process serves the addresses now.
pub fn serving() -> bool {
    let path = config::dir().join("stacks.lock");
    let Ok(file) = OpenOptions::new().write(true).open(path) else {
        return false;
    };

    if file.try_lock().is_ok() {
        let _ = file.unlock();
        false
    } else {
        true
    }
}

/// Serve the addresses until stopped, once this process holds the serving lock (waiting for it otherwise).
/// `sleep` also runs the clock that freezes and stops unused stacks (the daemon runs its own).
pub async fn serve(sleep: bool) -> Result<(), String> {
    let lock = loop {
        if let Some(lock) = try_lock() {
            break lock;
        }

        tokio::time::sleep(Duration::from_secs(5)).await;
    };

    if sleep {
        tokio::spawn(idle::run());
    }

    let port = Registry::load().port;
    let proxy = Proxy::new();
    tokio::spawn(proxy.clone().sweep());
    tokio::spawn(proxy.clone().edits());
    let result = proxy.listen(port).await;
    drop(lock);

    result
}

#[derive(Default)]
pub struct Proxy {
    /// Container → when it was last seen running.
    seen: Mutex<HashMap<String, Instant>>,
    /// Stacks being made or woken now: container → the step it's on.
    steps: Mutex<HashMap<String, String>>,
    /// Stacks that couldn't be made: container → why, and when (tried again a minute later).
    failed: Mutex<HashMap<String, (String, Instant)>>,
    /// Running and frozen stacks' worktrees, whose edits count as use.
    watch: Arc<Watch>,
}

impl Proxy {
    pub fn new() -> Arc<Self> {
        Arc::new(Self::default())
    }

    pub async fn listen(self: Arc<Self>, port: u16) -> Result<(), String> {
        let listener = TcpListener::bind(("127.0.0.1", port))
            .await
            .map_err(|error| format!("Couldn't serve local addresses on port {port}: {error}"))?;

        loop {
            let Ok((stream, _)) = listener.accept().await else {
                continue;
            };
            let proxy = self.clone();

            tokio::spawn(async move {
                let _ = proxy.connection(stream, port).await;
            });
        }
    }

    async fn connection(self: Arc<Self>, mut client: TcpStream, port: u16) -> Result<(), String> {
        let head = read_head(&mut client).await?;
        let text = String::from_utf8_lossy(&head).into_owned();
        let host = host_header(&text).unwrap_or_default().to_string();
        let registry = Registry::load();

        let stack = match tokio::task::spawn_blocking({
            let registry = registry.clone();
            move || stacks::for_host(&registry, &host)
        })
        .await
        .map_err(|error| error.to_string())?
        {
            Ok(stack) => stack,
            Err(missing) => {
                let (title, message) = missing_page(&missing, &registry, port);
                return respond(&mut client, 404, &title, &message).await;
            }
        };

        let container = stack.container.clone();
        let asleep = used(&container);

        let recently = self
            .seen
            .lock()
            .unwrap()
            .get(&container)
            .is_some_and(|at| at.elapsed() < SEEN_FOR);

        if asleep || !recently {
            if let Some(page) = self.clone().check(&stack, &registry).await {
                return respond(&mut client, page.0, &page.1, &page.2).await;
            }
        }

        let Ok(app) = stacks::app_port(&container).await else {
            self.seen.lock().unwrap().remove(&container);
            return respond(&mut client, 503, "Starting…", &starting(&stack, None)).await;
        };

        // Every later request on this connection is use too; a WebSocket's traffic isn't (a dev server's hot reload
        // pings all day from a tab nobody looks at).
        let websocket = text.to_ascii_lowercase().contains("upgrade: websocket");
        let counted = container.clone();
        let on_request = move || {
            if !websocket && used(&counted) {
                tokio::spawn(unfreeze(counted.clone()));
            }
        };

        match pass(&mut client, &head, app, &on_request).await {
            Passed::Done => Ok(()),
            // Nothing answered: the app isn't listening yet.
            Passed::NoAnswer => {
                respond(&mut client, 503, "Starting…", &starting(&stack, None)).await
            }
        }
    }

    /// Whether the stack runs; if not, a page to show while it's made or woken in the background.
    async fn check(
        self: Arc<Self>,
        stack: &Stack,
        registry: &Registry,
    ) -> Option<(u16, String, String)> {
        let container = stack.container.clone();

        if let Some(step) = self.steps.lock().unwrap().get(&container) {
            return Some((503, "Starting…".into(), starting(stack, Some(step))));
        }

        if let Some((error, at)) = self.failed.lock().unwrap().get(&container) {
            if at.elapsed() < Duration::from_secs(60) {
                return Some((
                    500,
                    "Couldn't start".into(),
                    format!(
                        "{} couldn't start: {}. It's tried again a minute after it failed; `onedrop up` in the worktree says more.",
                        escape(&stack.worktree),
                        escape(error)
                    ),
                ));
            }
        }

        if let Ok(Some(state)) = stacks::state(&container).await {
            // Frozen: unfrozen in a moment, so the request goes straight through.
            let running =
                state == "running" || (state == "paused" && docker::wake(&container).await.is_ok());

            if running {
                self.seen.lock().unwrap().insert(container, Instant::now());
                return None;
            }
        }

        // Make or wake it in the background; the page reloads until it answers.
        self.steps
            .lock()
            .unwrap()
            .insert(container.clone(), "Waking it".into());
        let page = starting(stack, Some("Waking it"));
        let proxy = self.clone();
        let stack = stack.clone();
        let registry = registry.clone();

        tokio::spawn(async move {
            let steps = proxy.clone();
            let name = stack.container.clone();
            let step = move |step: &str| {
                steps
                    .steps
                    .lock()
                    .unwrap()
                    .insert(name.clone(), step.to_string());
            };
            let result = stacks::up(&stack, &registry, &step).await;
            proxy.steps.lock().unwrap().remove(&stack.container);

            match result {
                Ok(_) => {
                    proxy.failed.lock().unwrap().remove(&stack.container);
                }
                Err(error) => {
                    proxy
                        .failed
                        .lock()
                        .unwrap()
                        .insert(stack.container.clone(), (error, Instant::now()));
                }
            }
        });

        Some((503, "Starting…".into(), page))
    }

    /// Every `SWEEP_EVERY`: the sleep clock is brought in line with what Docker says (a stack started by `up`, woken
    /// by a command or running before this process gets its time awake), held stacks are kept awake, running and
    /// frozen stacks' worktrees are watched, and stacks whose worktree has been gone for `GONE_FOR` are removed.
    async fn sweep(self: Arc<Self>) {
        let mut gone: HashMap<String, Instant> = HashMap::new();

        loop {
            let at = Instant::now();

            if let Ok(listed) = stacks::listed().await {
                for stack in &listed {
                    idle::observed(
                        &stack.container,
                        &stack.state,
                        at,
                        stacks::AWAKE_SECONDS,
                        stacks::STOP_AFTER_SECONDS,
                    );

                    if stack.state == "running" && stacks::held(&stack.container) {
                        used(&stack.container);
                    }
                }

                // Off the runtime's workers: Linux lists each worktree's folders with git to watch them.
                let watch = self.watch.clone();
                let stacks = watched(&listed);
                let _ = tokio::task::spawn_blocking(move || watch.sync(&stacks)).await;

                for path in gone_worktrees(&listed) {
                    let since = *gone.entry(path.0.clone()).or_insert_with(Instant::now);

                    if since.elapsed() >= GONE_FOR && stacks::remove(&path.0).await.is_ok() {
                        idle::forget(&path.0);
                        gone.remove(&path.0);
                    }
                }

                gone.retain(|container, _| {
                    listed
                        .iter()
                        .any(|stack| &stack.container == container && !stack.path.exists())
                });
            }

            tokio::time::sleep(SWEEP_EVERY).await;
        }
    }

    /// Edits in watched worktrees: each counts as using its stack, and unfreezes a frozen one (a stopped one waits
    /// for a visit).
    async fn edits(self: Arc<Self>) {
        loop {
            tokio::time::sleep(Duration::from_secs(1)).await;

            for container in self.watch.changes().await {
                if used(&container) {
                    unfreeze(container).await;
                }
            }
        }
    }
}

/// A use of the stack: awake `AWAKE_SECONDS` more. Whether it was asleep (or its time was up), so the caller wakes it.
fn used(container: &str) -> bool {
    let asleep = idle::due(container);
    idle::awake(container, stacks::AWAKE_SECONDS, stacks::STOP_AFTER_SECONDS);

    asleep
}

/// Unfreeze a frozen stack; a stopped one stays stopped.
async fn unfreeze(container: String) {
    if let Ok(Some(state)) = stacks::state(&container).await {
        if state == "paused" {
            let _ = docker::wake(&container).await;
        }
    }
}

/// The worktrees to watch: running and frozen stacks', (container, folder).
fn watched(listed: &[stacks::Listed]) -> Vec<(String, PathBuf)> {
    listed
        .iter()
        .filter(|stack| matches!(stack.state.as_str(), "running" | "paused"))
        .filter(|stack| !stack.path.as_os_str().is_empty())
        .map(|stack| (stack.container.clone(), stack.path.clone()))
        .collect()
}

/// Stacks whose worktree folder is gone: (container, folder).
fn gone_worktrees(listed: &[stacks::Listed]) -> Vec<(String, PathBuf)> {
    listed
        .iter()
        .filter(|stack| !stack.path.as_os_str().is_empty() && !stack.path.exists())
        .map(|stack| (stack.container.clone(), stack.path.clone()))
        .collect()
}

fn starting(stack: &Stack, step: Option<&str>) -> String {
    let what = match step {
        Some(step) => format!("{}…", escape(step)),
        None => "Its app is starting.".into(),
    };

    format!(
        "{} of {}. {what} This page reloads by itself; <code>onedrop logs</code> in the worktree shows the app's output.",
        escape(&stack.worktree),
        escape(&stack.repository)
    )
}

fn missing_page(missing: &Missing, registry: &Registry, port: u16) -> (String, String) {
    let known = registry
        .repositories
        .iter()
        .map(|repository| {
            let url = stacks::address("main", &repository.slug, port);
            format!("<a href=\"{url}\">{}</a>", escape(&repository.slug))
        })
        .collect::<Vec<_>>()
        .join(", ");
    let known = if known.is_empty() {
        "No repositories are set up yet: run <code>onedrop up</code> in one.".to_string()
    } else {
        format!("Repositories: {known}.")
    };

    match missing {
        Missing::NotLocal => ("Not a local address".into(), known),
        Missing::Repository(name) => (
            "No such repository".into(),
            format!("No repository here is called {}. {known}", escape(name)),
        ),
        Missing::Worktree(repository, worktree) => (
            "No such worktree".into(),
            format!(
                "{} has no worktree called {}. <code>onedrop status</code> lists them.",
                escape(repository),
                escape(worktree)
            ),
        ),
    }
}

enum Passed {
    Done,
    NoAnswer,
}

/// Pass the request to the app and the connection on both ways, unless nothing answers it (Docker accepts on the
/// published port even when nothing listens inside, then closes).
/// `on_request` hears each later chunk the browser sends (more requests on a kept-alive connection).
async fn pass(
    client: &mut TcpStream,
    head: &[u8],
    port: u16,
    on_request: &(dyn Fn() + Send + Sync),
) -> Passed {
    let Ok(mut upstream) = TcpStream::connect(("127.0.0.1", port)).await else {
        return Passed::NoAnswer;
    };

    if upstream.write_all(head).await.is_err() {
        return Passed::NoAnswer;
    }

    let mut first = [0u8; 16 * 1024];
    let read = {
        let (mut from_app, mut to_app) = upstream.split();
        let (mut from_browser, _) = client.split();

        tokio::select! {
            read = from_app.read(&mut first) => read,
            // A request whose body is still coming: pass it on while waiting for the answer.
            copied = copy_until_answer(&mut from_browser, &mut to_app) => copied,
        }
    };

    match read {
        Ok(0) | Err(_) => Passed::NoAnswer,
        Ok(read) => {
            if client.write_all(&first[..read]).await.is_ok() {
                let (mut from_browser, mut to_browser) = client.split();
                let (mut from_app, mut to_app) = upstream.split();
                let _ = tokio::join!(
                    copy(&mut from_browser, &mut to_app, on_request),
                    copy(&mut from_app, &mut to_browser, &|| {}),
                );
            }

            Passed::Done
        }
    }
}

/// Copy one way until the reader's done, then end the writer's side; `on_data` hears each chunk.
async fn copy(
    from: &mut (impl tokio::io::AsyncRead + Unpin),
    to: &mut (impl tokio::io::AsyncWrite + Unpin),
    on_data: &(dyn Fn() + Send + Sync),
) -> std::io::Result<()> {
    let mut buffer = [0u8; 16 * 1024];

    loop {
        let read = from.read(&mut buffer).await?;

        if read == 0 {
            return to.shutdown().await;
        }

        on_data();
        to.write_all(&buffer[..read]).await?;
    }
}

/// Copy the client's request body up until the app starts answering (the caller's `read` wins the race), then read
/// the answer's first bytes.
async fn copy_until_answer(
    client: &mut (impl tokio::io::AsyncRead + Unpin),
    upstream: &mut (impl tokio::io::AsyncWrite + Unpin),
) -> std::io::Result<usize> {
    let mut buffer = [0u8; 16 * 1024];

    loop {
        let read = client.read(&mut buffer).await?;

        if read == 0 {
            // The client is done sending: wait for the answer.
            std::future::pending::<()>().await;
        }

        upstream.write_all(&buffer[..read]).await?;
    }
}

fn escape(text: &str) -> String {
    text.replace('&', "&amp;")
        .replace('<', "&lt;")
        .replace('>', "&gt;")
        .replace('"', "&quot;")
}

/// The Host header in a request's head.
pub fn host_header(head: &str) -> Option<&str> {
    head.lines().skip(1).find_map(|line| {
        let (name, value) = line.split_once(':')?;

        name.trim()
            .eq_ignore_ascii_case("host")
            .then(|| value.trim())
    })
}

async fn read_head(stream: &mut TcpStream) -> Result<Vec<u8>, String> {
    let mut head = Vec::with_capacity(2048);
    let mut buffer = [0u8; 4096];

    loop {
        let read = tokio::time::timeout(Duration::from_secs(30), stream.read(&mut buffer))
            .await
            .map_err(|_| "timed out".to_string())?
            .map_err(|error| error.to_string())?;

        if read == 0 {
            return Err("closed".into());
        }

        head.extend_from_slice(&buffer[..read]);

        if head.windows(4).any(|window| window == b"\r\n\r\n") {
            return Ok(head);
        }

        if head.len() > MAX_HEAD {
            return Err("too big".into());
        }
    }
}

/// A page of our own; a 503 reloads itself every two seconds.
pub fn page(status: u16, title: &str, message: &str) -> String {
    let refresh = if status == 503 {
        "<meta http-equiv=refresh content=2>"
    } else {
        ""
    };
    let body = format!(
        "<!doctype html><meta charset=utf-8>{refresh}<title>{title}</title><style>:root{{color-scheme:light dark}}body{{margin:0;min-height:100vh;display:grid;place-items:center;font-family:ui-sans-serif,system-ui,sans-serif}}main{{text-align:center;max-width:36rem;padding:1rem}}h1{{font-size:1.1rem;margin:0 0 .5rem}}p{{margin:0;opacity:.7;font-size:.9rem;line-height:1.5}}</style><main><h1>{title}</h1><p>{message}</p></main>"
    );
    let reason = match status {
        503 => "Service Unavailable",
        500 => "Internal Server Error",
        _ => "Not Found",
    };

    format!(
        "HTTP/1.1 {status} {reason}\r\nContent-Type: text/html; charset=utf-8\r\nContent-Length: {}\r\nCache-Control: no-store\r\nRetry-After: 2\r\nConnection: close\r\n\r\n{body}",
        body.len()
    )
}

async fn respond(
    stream: &mut TcpStream,
    status: u16,
    title: &str,
    message: &str,
) -> Result<(), String> {
    stream
        .write_all(page(status, title, message).as_bytes())
        .await
        .map_err(|error| error.to_string())
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn the_host_header_is_found() {
        let head = "GET / HTTP/1.1\r\nUser-Agent: x\r\nhost: fix.zap.localhost:7400\r\n\r\n";

        assert_eq!(host_header(head), Some("fix.zap.localhost:7400"));
    }

    #[test]
    fn pages_reload_only_while_starting() {
        let starting = page(503, "Starting…", "x");
        assert!(starting.starts_with("HTTP/1.1 503 Service Unavailable\r\n"));
        assert!(starting.contains("http-equiv=refresh"));

        let missing = page(404, "No such worktree", "x");
        assert!(missing.starts_with("HTTP/1.1 404 Not Found\r\n"));
        assert!(!missing.contains("http-equiv=refresh"));
    }

    #[test]
    fn missing_addresses_say_what_there_is() {
        let mut registry = Registry::default();
        registry.register(std::path::Path::new("/code/zap"));

        let (title, message) = missing_page(&Missing::Repository("nope".into()), &registry, 7400);
        assert_eq!(title, "No such repository");
        assert!(message.contains("http://main.zap.localhost:7400"));

        let (_, message) = missing_page(
            &Missing::Worktree("zap".into(), "<b>".into()),
            &registry,
            7400,
        );
        assert!(message.contains("&lt;b&gt;"));
    }

    #[test]
    fn the_serving_lock_is_held_by_one_process() {
        config::tests::with_config(|_| {
            assert!(!serving());
            let lock = try_lock().expect("free");
            assert!(try_lock().is_none());
            assert!(serving());
            drop(lock);
        });
    }

    #[tokio::test]
    async fn requests_pass_to_the_app_and_silence_is_starting() {
        // An app that answers.
        let app = TcpListener::bind("127.0.0.1:0").await.unwrap();
        let port = app.local_addr().unwrap().port();
        tokio::spawn(async move {
            let (mut stream, _) = app.accept().await.unwrap();
            let mut buffer = [0u8; 1024];
            let _ = stream.read(&mut buffer).await;
            let _ = stream
                .write_all(b"HTTP/1.1 200 OK\r\nContent-Length: 2\r\nConnection: close\r\n\r\nhi")
                .await;
        });

        let (answer, passed) = through(port).await;
        assert!(matches!(passed, Passed::Done));
        assert!(answer.ends_with("hi"));

        // One that closes without a word (Docker's port with nothing behind it).
        let silent = TcpListener::bind("127.0.0.1:0").await.unwrap();
        let port = silent.local_addr().unwrap().port();
        tokio::spawn(async move {
            let (stream, _) = silent.accept().await.unwrap();
            drop(stream);
        });

        let (_, passed) = through(port).await;
        assert!(matches!(passed, Passed::NoAnswer));
    }

    #[tokio::test]
    async fn later_requests_on_a_kept_alive_connection_are_heard() {
        // An app that answers every request on the connection.
        let app = TcpListener::bind("127.0.0.1:0").await.unwrap();
        let port = app.local_addr().unwrap().port();
        tokio::spawn(async move {
            let (mut stream, _) = app.accept().await.unwrap();
            let mut buffer = [0u8; 1024];
            while let Ok(read) = stream.read(&mut buffer).await {
                if read == 0 {
                    break;
                }
                let _ = stream
                    .write_all(b"HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nhi")
                    .await;
            }
        });

        let front = TcpListener::bind("127.0.0.1:0").await.unwrap();
        let address = front.local_addr().unwrap();
        let browser = tokio::spawn(async move {
            let mut stream = TcpStream::connect(address).await.unwrap();
            let mut buffer = [0u8; 1024];
            let _ = stream.read(&mut buffer).await;
            stream
                .write_all(b"GET /again HTTP/1.1\r\nHost: x\r\n\r\n")
                .await
                .unwrap();
            let _ = stream.read(&mut buffer).await;
        });
        let (mut client, _) = front.accept().await.unwrap();
        let heard = std::sync::atomic::AtomicUsize::new(0);
        let on_request = || {
            heard.fetch_add(1, std::sync::atomic::Ordering::SeqCst);
        };

        let passed = pass(
            &mut client,
            b"GET / HTTP/1.1\r\nHost: x\r\n\r\n",
            port,
            &on_request,
        );
        let _ = tokio::time::timeout(Duration::from_secs(5), async {
            tokio::join!(passed, browser)
        })
        .await;

        assert_eq!(heard.load(std::sync::atomic::Ordering::SeqCst), 1);
    }

    /// A request through `pass` to the app on `port`: what the browser got, and how it went.
    async fn through(port: u16) -> (String, Passed) {
        let front = TcpListener::bind("127.0.0.1:0").await.unwrap();
        let address = front.local_addr().unwrap();
        let browser = tokio::spawn(async move {
            let mut stream = TcpStream::connect(address).await.unwrap();
            let mut answer = String::new();
            let _ = stream.read_to_string(&mut answer).await;
            answer
        });
        let (mut client, _) = front.accept().await.unwrap();
        let passed = pass(
            &mut client,
            b"GET / HTTP/1.1\r\nHost: x\r\n\r\n",
            port,
            &|| {},
        )
        .await;
        drop(client);

        (browser.await.unwrap(), passed)
    }
}
