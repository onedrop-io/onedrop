//! Local addresses for projects kept on this computer only (WT-007): `http://<slug>-<task>.<project>.localhost:<port>`
//! served by this computer on 127.0.0.1, passing HTTP and WebSockets to the task's container's proxy, so nothing of
//! the app goes through OneDrop. A sleeping task is woken (through the server, which tells this computer's runner)
//! behind a "Starting…" page that reloads itself; the wake also tells the server someone's using it (SBX-007).

use crate::api::Api;
use crate::docker;
use std::collections::HashMap;
use std::sync::{Arc, Mutex};
use std::time::{Duration, Instant};
use tokio::io::{AsyncReadExt, AsyncWriteExt};
use tokio::net::{TcpListener, TcpStream};

/// A task seen awake this recently is passed through without asking again.
const AWAKE_FOR: Duration = Duration::from_secs(20);

/// A request's head may be at most this big.
const MAX_HEAD: usize = 64 * 1024;

/// The local address for a task.
pub fn address(slug: &str, task_id: u64, project_slug: &str, port: u16) -> String {
    format!(
        "http://{}-{task_id}.{}.localhost:{port}",
        slugify(slug, 30),
        slugify(project_slug, 40)
    )
}

/// Lowercase letters, digits and dashes, at most `max` long, never empty.
pub fn slugify(text: &str, max: usize) -> String {
    let mut slug = String::new();

    for c in text.chars() {
        if c.is_ascii_alphanumeric() {
            slug.push(c.to_ascii_lowercase());
        } else if !slug.ends_with('-') && !slug.is_empty() {
            slug.push('-');
        }
    }

    let slug: String = slug.trim_matches('-').chars().take(max).collect();
    let slug = slug.trim_end_matches('-').to_string();

    if slug.is_empty() {
        "app".into()
    } else {
        slug
    }
}

/// The task a Host header names: `<slug>-<task>.<project>.localhost[:port]`.
pub fn task_from_host(host: &str) -> Option<u64> {
    let host = host.split(':').next()?.to_ascii_lowercase();
    let rest = host.strip_suffix(".localhost")?;
    let mut labels = rest.split('.');
    let first = labels.next()?;
    let _project = labels.next()?;

    if labels.next().is_some() {
        return None;
    }

    first.rsplit_once('-')?.1.parse().ok()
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

#[derive(Clone)]
struct Seen {
    at: Instant,
    container: String,
}

/// The local address server.
pub struct LocalProxy {
    api: Api,
    seen: Mutex<HashMap<u64, Seen>>,
    waking: Mutex<HashMap<u64, Instant>>,
}

impl LocalProxy {
    pub fn new(api: Api) -> Arc<Self> {
        Arc::new(Self {
            api,
            seen: Default::default(),
            waking: Default::default(),
        })
    }

    /// Serve on 127.0.0.1:`port` until dropped.
    pub async fn serve(self: Arc<Self>, port: u16) -> Result<(), String> {
        let listener = TcpListener::bind(("127.0.0.1", port))
            .await
            .map_err(|error| format!("Couldn't serve local addresses on port {port}: {error}"))?;

        loop {
            let Ok((stream, _)) = listener.accept().await else {
                continue;
            };
            let proxy = self.clone();

            tokio::spawn(async move {
                let _ = proxy.connection(stream).await;
            });
        }
    }

    async fn connection(&self, mut client: TcpStream) -> Result<(), String> {
        let head = read_head(&mut client).await?;
        let text = String::from_utf8_lossy(&head).into_owned();
        let Some(task) = host_header(&text).and_then(task_from_host) else {
            return respond(
                &mut client,
                404,
                "Not a OneDrop address",
                "This isn't a OneDrop task's local address.",
            )
            .await;
        };

        let seen = self.seen.lock().unwrap().get(&task).cloned();
        let container = match seen {
            Some(seen) if seen.at.elapsed() < AWAKE_FOR => Some(seen.container),
            _ => self.check(task).await,
        };

        let Some(container) = container else {
            return respond(
                &mut client,
                503,
                "Starting…",
                "This task's copy of the app is starting. This page reloads by itself.",
            )
            .await;
        };

        docker::check_project_name(&container)?;
        let port = docker::proxy_port(&container).await?;
        let mut upstream = TcpStream::connect(("127.0.0.1", port))
            .await
            .map_err(|error| error.to_string())?;
        upstream
            .write_all(&head)
            .await
            .map_err(|error| error.to_string())?;

        let _ = tokio::io::copy_bidirectional(&mut client, &mut upstream).await;

        Ok(())
    }

    /// Whether the task is awake (its container then), waking it in the background when it isn't.
    async fn check(&self, task: u64) -> Option<String> {
        if let Ok(found) = self.api.task(task).await {
            if found.state == "awake" {
                if let Some(device) = found.device {
                    self.seen.lock().unwrap().insert(
                        task,
                        Seen {
                            at: Instant::now(),
                            container: device.container.clone(),
                        },
                    );
                    // Someone's using it.
                    let api = self.api.clone();
                    tokio::spawn(async move {
                        let _ = api.wake(task).await;
                    });

                    return Some(device.container);
                }
            }
        }

        let recently = self
            .waking
            .lock()
            .unwrap()
            .get(&task)
            .is_some_and(|at| at.elapsed() < Duration::from_secs(50));

        if !recently {
            self.waking.lock().unwrap().insert(task, Instant::now());
            let api = self.api.clone();
            tokio::spawn(async move {
                let _ = api.wake(task).await;
            });
        }

        None
    }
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

async fn respond(
    stream: &mut TcpStream,
    status: u16,
    title: &str,
    message: &str,
) -> Result<(), String> {
    let refresh = if status == 503 {
        "<meta http-equiv=refresh content=2>"
    } else {
        ""
    };
    let body = format!(
        "<!doctype html><meta charset=utf-8>{refresh}<title>{title}</title><style>:root{{color-scheme:light dark}}body{{margin:0;min-height:100vh;display:grid;place-items:center;font-family:ui-sans-serif,system-ui,sans-serif}}main{{text-align:center}}h1{{font-size:1.1rem;margin:0 0 .5rem}}p{{margin:0;opacity:.7;font-size:.9rem}}</style><main><h1>{title}</h1><p>{message}</p></main>"
    );
    let reason = if status == 503 {
        "Service Unavailable"
    } else {
        "Not Found"
    };
    let response = format!(
        "HTTP/1.1 {status} {reason}\r\nContent-Type: text/html; charset=utf-8\r\nContent-Length: {}\r\nCache-Control: no-store\r\nRetry-After: 2\r\nConnection: close\r\n\r\n{body}",
        body.len()
    );

    stream
        .write_all(response.as_bytes())
        .await
        .map_err(|error| error.to_string())
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn local_addresses_name_the_task_and_project() {
        assert_eq!(
            address("Fix shares!", 12, "Platform 2", 7300),
            "http://fix-shares-12.platform-2.localhost:7300"
        );
        assert_eq!(
            task_from_host("fix-shares-12.platform-2.localhost:7300"),
            Some(12)
        );
        assert_eq!(task_from_host("FIX-12.APP.LOCALHOST"), Some(12));
        assert_eq!(task_from_host("fix-12.app.evil.com"), None);
        assert_eq!(task_from_host("fix-12.localhost"), None);
        assert_eq!(task_from_host("a.b.fix-12.app.localhost"), None);
        assert_eq!(slugify("---", 10), "app");
    }

    #[test]
    fn the_host_header_is_found() {
        let head = "GET / HTTP/1.1\r\nUser-Agent: x\r\nhost: a-1.p.localhost:7300\r\n\r\n";

        assert_eq!(host_header(head), Some("a-1.p.localhost:7300"));
    }
}
