//! Transfers that stay on this computer (WT-006, WT-007; docs/plans/worktrees.md, "Transfers that stay on the
//! computer"): task copies, Docker images and snapshots moving between this computer's sandboxes, or kept here for a
//! project that never leaves it, go through the runner instead of OneDrop's snapshot disk. The server opens a
//! transfer over the relay (`/rpc/transfers/*`, `App\Sandbox\ComputerTransfers`) and hands the sandboxes' `fork` and
//! `snapshot` tools its addresses: one upload (`PUT`, once) and one download (`GET`, any number of times) per part, on
//! an HTTP server the runner keeps for its containers (`host.docker.internal`). Each address carries a random token.
//!
//! Parts live in the settings folder (`transfers/<id>/`), written as they stream in, so kept ones survive restarts;
//! a transfer that isn't kept is deleted an hour after it opened.

use rand::RngCore;
use serde::{Deserialize, Serialize};
use std::collections::HashMap;
use std::path::{Path, PathBuf};
use std::sync::{Arc, Mutex, OnceLock};
use std::time::{Duration, SystemTime, UNIX_EPOCH};
use tokio::fs::File;
use tokio::io::{
    AsyncBufRead, AsyncBufReadExt, AsyncReadExt, AsyncWrite, AsyncWriteExt, BufReader,
};
use tokio::net::{TcpListener, TcpStream};

/// A transfer that isn't kept is deleted this long after it opened.
pub const UNKEPT_FOR: Duration = Duration::from_secs(3600);

/// The most parts a transfer may have.
pub const MAX_PARTS: usize = 10_000;

/// How containers reach this computer.
pub const CONTAINER_HOST: &str = "host.docker.internal";

const MAX_HEAD: usize = 16 * 1024;

/// What's kept about a transfer, beside its parts.
#[derive(Debug, Clone, Serialize, Deserialize, PartialEq)]
struct Meta {
    id: String,
    parts: usize,
    keep: bool,
    /// Seconds since the epoch.
    created_at: u64,
    put_token: String,
    get_token: String,
}

/// A transfer's addresses, one per part, in order.
#[derive(Debug, Clone, Serialize, PartialEq)]
pub struct Urls {
    pub put: Vec<String>,
    pub get: Vec<String>,
}

/// A transfer as `GET /rpc/transfers` lists it.
#[derive(Debug, Clone, Serialize, PartialEq)]
pub struct Listed {
    pub id: String,
    pub bytes: u64,
    pub keep: bool,
    pub created_at: u64,
}

/// Why a transfer call failed: an HTTP status and a message.
#[derive(Debug, Clone, PartialEq)]
pub struct Refused(pub u16, pub String);

fn refused(status: u16, message: impl Into<String>) -> Refused {
    Refused(status, message.into())
}

/// The runner's transfers: their folder, and the HTTP server its containers reach them on.
pub struct Transfers {
    dir: PathBuf,
    /// The host name in addresses (`host.docker.internal`; tests use 127.0.0.1).
    host: String,
    /// Where the server listens (127.0.0.1, or Docker's bridge on Linux).
    bind: Mutex<Option<String>>,
    port: tokio::sync::Mutex<Option<u16>>,
    metas: Mutex<HashMap<String, Meta>>,
    /// Parts being uploaded: `<id>/<part>`.
    receiving: Mutex<std::collections::HashSet<String>>,
}

/// The runner's transfers, in the settings folder.
pub fn store() -> Arc<Transfers> {
    static STORE: OnceLock<Arc<Transfers>> = OnceLock::new();

    STORE
        .get_or_init(|| {
            Transfers::new(
                crate::settings::dir().join("transfers"),
                CONTAINER_HOST,
                None,
            )
        })
        .clone()
}

impl Transfers {
    /// Transfers in `dir`, addressed at `host`, served on `bind` (or the default for this platform).
    pub fn new(dir: PathBuf, host: &str, bind: Option<String>) -> Arc<Self> {
        let transfers = Arc::new(Self {
            dir,
            host: host.into(),
            bind: Mutex::new(bind),
            port: tokio::sync::Mutex::new(None),
            metas: Mutex::new(HashMap::new()),
            receiving: Mutex::new(Default::default()),
        });
        transfers.load();

        transfers
    }

    /// Read what's on disk: kept transfers, and unkept ones not yet an hour old.
    fn load(&self) {
        let Ok(entries) = std::fs::read_dir(&self.dir) else {
            return;
        };
        let mut metas = self.metas.lock().unwrap();

        for entry in entries.flatten() {
            let meta = std::fs::read(entry.path().join("meta.json"))
                .ok()
                .and_then(|bytes| serde_json::from_slice::<Meta>(&bytes).ok());

            match meta {
                Some(meta) if meta.id == entry.file_name().to_string_lossy() => {
                    // Half-received parts from before a restart: their upload is gone.
                    if let Ok(files) = std::fs::read_dir(entry.path()) {
                        for file in files.flatten() {
                            if file.file_name().to_string_lossy().ends_with(".partial") {
                                let _ = std::fs::remove_file(file.path());
                            }
                        }
                    }
                    metas.insert(meta.id.clone(), meta);
                }
                _ => {
                    let _ = std::fs::remove_dir_all(entry.path());
                }
            }
        }

        drop(metas);
        self.sweep();
    }

    /// Delete transfers that aren't kept once they're an hour old.
    pub fn sweep(&self) {
        let now = now();
        let old: Vec<String> = self
            .metas
            .lock()
            .unwrap()
            .values()
            .filter(|meta| {
                !meta.keep && now.saturating_sub(meta.created_at) >= UNKEPT_FOR.as_secs()
            })
            .map(|meta| meta.id.clone())
            .collect();

        for id in old {
            let _ = self.close(&id);
        }
    }

    /// Open a transfer of `parts` parts. Nothing is allocated until a part arrives.
    pub async fn open(
        self: &Arc<Self>,
        parts: usize,
        keep: bool,
    ) -> Result<(String, Urls), Refused> {
        if parts == 0 || parts > MAX_PARTS {
            return Err(refused(
                422,
                format!("A transfer has 1 to {MAX_PARTS} parts."),
            ));
        }

        let meta = Meta {
            id: format!("t{}-{}", now(), random_hex(8)),
            parts,
            keep,
            created_at: now(),
            put_token: random_hex(24),
            get_token: random_hex(24),
        };
        let folder = self.dir.join(&meta.id);
        std::fs::create_dir_all(&folder).map_err(|error| refused(507, error.to_string()))?;
        let json = serde_json::to_vec_pretty(&meta).expect("JSON");
        std::fs::write(folder.join("meta.json"), json)
            .map_err(|error| refused(507, error.to_string()))?;
        self.metas
            .lock()
            .unwrap()
            .insert(meta.id.clone(), meta.clone());

        let urls = self.urls(&meta.id).await?;

        Ok((meta.id, urls))
    }

    /// A transfer's addresses, on the server as it runs now (its port may have changed since it opened).
    pub async fn urls(self: &Arc<Self>, id: &str) -> Result<Urls, Refused> {
        let meta = self.meta(id)?;
        let port = self.serve().await?;
        let address = |part: usize, token: &str| {
            format!(
                "http://{}:{port}/transfers/{}/{part}?token={token}",
                self.host, meta.id
            )
        };

        Ok(Urls {
            put: (0..meta.parts)
                .map(|part| address(part, &meta.put_token))
                .collect(),
            get: (0..meta.parts)
                .map(|part| address(part, &meta.get_token))
                .collect(),
        })
    }

    /// The parts that arrived, by index.
    pub fn received(&self, id: &str) -> Result<Vec<usize>, Refused> {
        let meta = self.meta(id)?;

        Ok((0..meta.parts)
            .filter(|part| self.part_path(id, *part).is_file())
            .collect())
    }

    /// Delete a transfer and its parts. One that isn't there is already closed.
    pub fn close(&self, id: &str) -> Result<(), Refused> {
        check_id(id)?;
        self.metas.lock().unwrap().remove(id);
        let folder = self.dir.join(id);

        if folder.exists() {
            std::fs::remove_dir_all(&folder).map_err(|error| refused(500, error.to_string()))?;
        }

        Ok(())
    }

    /// Every transfer, with the bytes its parts take.
    pub fn list(&self) -> Vec<Listed> {
        let mut list: Vec<Listed> = self
            .metas
            .lock()
            .unwrap()
            .values()
            .map(|meta| Listed {
                id: meta.id.clone(),
                bytes: folder_bytes(&self.dir.join(&meta.id)),
                keep: meta.keep,
                created_at: meta.created_at,
            })
            .collect();
        list.sort_by(|a, b| a.created_at.cmp(&b.created_at).then(a.id.cmp(&b.id)));

        list
    }

    fn meta(&self, id: &str) -> Result<Meta, Refused> {
        check_id(id)?;
        self.metas
            .lock()
            .unwrap()
            .get(id)
            .cloned()
            .ok_or_else(|| refused(404, "No such transfer."))
    }

    fn part_path(&self, id: &str, part: usize) -> PathBuf {
        self.dir.join(id).join(format!("{part}"))
    }

    /// Start the HTTP server if it isn't running; returns its port.
    pub async fn serve(self: &Arc<Self>) -> Result<u16, Refused> {
        let mut port = self.port.lock().await;

        if let Some(port) = *port {
            return Ok(port);
        }

        let configured = self.bind.lock().unwrap().clone();
        let bind = match configured {
            Some(bind) => bind,
            None => default_bind().await,
        };
        let listener = TcpListener::bind((bind.as_str(), 0))
            .await
            .map_err(|error| {
                refused(503, format!("Couldn't serve transfers on {bind}: {error}"))
            })?;
        let bound = listener
            .local_addr()
            .map_err(|error| refused(503, error.to_string()))?
            .port();
        *port = Some(bound);

        let transfers = self.clone();
        tokio::spawn(async move {
            loop {
                let Ok((stream, _)) = listener.accept().await else {
                    continue;
                };
                let transfers = transfers.clone();

                tokio::spawn(async move {
                    let _ = transfers.connection(stream).await;
                });
            }
        });

        // Unkept transfers go after an hour, whoever's using them.
        let transfers = Arc::downgrade(self);
        tokio::spawn(async move {
            loop {
                tokio::time::sleep(Duration::from_secs(300)).await;
                let Some(transfers) = transfers.upgrade() else {
                    break;
                };
                transfers.sweep();
            }
        });

        Ok(bound)
    }

    async fn connection(self: Arc<Self>, stream: TcpStream) -> Result<(), String> {
        let mut stream = BufReader::new(stream);
        let head = read_head(&mut stream).await?;
        let mut lines = head.split("\r\n");
        let mut request = lines.next().unwrap_or_default().split(' ');
        let (method, target) = (
            request.next().unwrap_or_default().to_string(),
            request.next().unwrap_or_default().to_string(),
        );
        let headers: Vec<(String, String)> = lines
            .filter_map(|line| {
                let (name, value) = line.split_once(':')?;
                Some((name.trim().to_ascii_lowercase(), value.trim().to_string()))
            })
            .collect();
        let header = |name: &str| {
            headers
                .iter()
                .find(|(key, _)| key == name)
                .map(|(_, value)| value.as_str())
        };

        let Some((id, part, token)) = parse_target(&target) else {
            return respond(stream.get_mut(), 404, "Not found.").await;
        };
        let Ok(meta) = self.meta(&id) else {
            return respond(stream.get_mut(), 404, "No such transfer.").await;
        };

        if part >= meta.parts {
            return respond(stream.get_mut(), 404, "No such part.").await;
        }

        match method.as_str() {
            "PUT" if same(&token, &meta.put_token) => {
                if header("expect").is_some_and(|value| value.eq_ignore_ascii_case("100-continue"))
                {
                    stream
                        .get_mut()
                        .write_all(b"HTTP/1.1 100 Continue\r\n\r\n")
                        .await
                        .map_err(|error| error.to_string())?;
                }

                let length = header("content-length").and_then(|value| value.parse::<u64>().ok());
                let chunked = header("transfer-encoding")
                    .is_some_and(|value| value.to_ascii_lowercase().contains("chunked"));

                match self.receive(&id, part, &mut stream, length, chunked).await {
                    Ok(()) => respond(stream.get_mut(), 201, "Received.").await,
                    Err(Refused(status, message)) => {
                        respond(stream.get_mut(), status, &message).await
                    }
                }
            }
            "GET" | "HEAD" if same(&token, &meta.get_token) => {
                let path = self.part_path(&id, part);
                let Ok(mut file) = File::open(&path).await else {
                    return respond(stream.get_mut(), 404, "That part hasn't arrived.").await;
                };
                let size = file
                    .metadata()
                    .await
                    .map_err(|error| error.to_string())?
                    .len();
                let out = stream.get_mut();
                out.write_all(
                    format!(
                        "HTTP/1.1 200 OK\r\nContent-Type: application/octet-stream\r\nContent-Length: {size}\r\nConnection: close\r\n\r\n"
                    )
                    .as_bytes(),
                )
                .await
                .map_err(|error| error.to_string())?;

                if method == "GET" {
                    tokio::io::copy(&mut file, out)
                        .await
                        .map_err(|error| error.to_string())?;
                }

                out.shutdown().await.map_err(|error| error.to_string())
            }
            "PUT" | "GET" | "HEAD" => {
                respond(stream.get_mut(), 403, "That address doesn't allow this.").await
            }
            _ => respond(stream.get_mut(), 405, "Use PUT or GET.").await,
        }
    }

    /// Stream a part to disk: once only, written aside and moved into place when it's whole.
    async fn receive<R: AsyncBufRead + Unpin>(
        &self,
        id: &str,
        part: usize,
        body: &mut R,
        length: Option<u64>,
        chunked: bool,
    ) -> Result<(), Refused> {
        let key = format!("{id}/{part}");
        let path = self.part_path(id, part);

        if path.exists() || !self.receiving.lock().unwrap().insert(key.clone()) {
            return Err(refused(409, "That part was already sent."));
        }

        let partial = path.with_extension("partial");
        let result = async {
            let mut file = File::create(&partial)
                .await
                .map_err(|error| refused(507, error.to_string()))?;

            let written = if chunked {
                copy_chunked(body, &mut file).await
            } else if let Some(length) = length {
                let copied = tokio::io::copy(&mut body.take(length), &mut file).await;
                match copied {
                    Ok(copied) if copied == length => Ok(()),
                    Ok(_) => Err("The upload ended early.".to_string()),
                    Err(error) => Err(error.to_string()),
                }
            } else {
                // No length: the body is everything until the connection's write side closes.
                tokio::io::copy(body, &mut file)
                    .await
                    .map(|_| ())
                    .map_err(|error| error.to_string())
            };

            written.map_err(|message| refused(400, message))?;
            file.flush()
                .await
                .map_err(|error| refused(507, error.to_string()))?;
            file.sync_all()
                .await
                .map_err(|error| refused(507, error.to_string()))?;
            drop(file);

            // Closed meanwhile: nothing to keep.
            if !self.metas.lock().unwrap().contains_key(id) {
                return Err(refused(404, "The transfer was closed."));
            }

            tokio::fs::rename(&partial, &path)
                .await
                .map_err(|error| refused(507, error.to_string()))
        }
        .await;

        if result.is_err() {
            let _ = tokio::fs::remove_file(&partial).await;
        }

        self.receiving.lock().unwrap().remove(&key);

        result
    }
}

/// Decode a chunked body into `out`.
async fn copy_chunked<R, W>(body: &mut R, out: &mut W) -> Result<(), String>
where
    R: AsyncBufRead + Unpin,
    W: AsyncWrite + Unpin,
{
    loop {
        let mut line = String::new();
        if body
            .read_line(&mut line)
            .await
            .map_err(|error| error.to_string())?
            == 0
        {
            return Err("The upload ended early.".into());
        }
        let size_text = line.trim().split(';').next().unwrap_or_default();
        let size = u64::from_str_radix(size_text, 16)
            .map_err(|_| "A chunk's size isn't valid.".to_string())?;

        if size == 0 {
            // Trailers, up to an empty line.
            loop {
                let mut trailer = String::new();
                let read = body
                    .read_line(&mut trailer)
                    .await
                    .map_err(|error| error.to_string())?;
                if read == 0 || trailer.trim().is_empty() {
                    return Ok(());
                }
            }
        }

        let copied = tokio::io::copy(&mut (&mut *body).take(size), out)
            .await
            .map_err(|error| error.to_string())?;
        if copied != size {
            return Err("The upload ended early.".into());
        }

        let mut end = [0u8; 2];
        body.read_exact(&mut end)
            .await
            .map_err(|error| error.to_string())?;
    }
}

async fn read_head<R: AsyncBufRead + Unpin>(stream: &mut R) -> Result<String, String> {
    let mut head = String::new();

    loop {
        let mut line = String::new();
        let read = tokio::time::timeout(Duration::from_secs(30), stream.read_line(&mut line))
            .await
            .map_err(|_| "timed out".to_string())?
            .map_err(|error| error.to_string())?;

        if read == 0 {
            return Err("closed".into());
        }

        if line == "\r\n" || line == "\n" {
            return Ok(head.trim_end().to_string());
        }

        head.push_str(line.trim_end_matches(['\r', '\n']));
        head.push_str("\r\n");

        if head.len() > MAX_HEAD {
            return Err("too big".into());
        }
    }
}

async fn respond<W: AsyncWrite + Unpin>(
    stream: &mut W,
    status: u16,
    message: &str,
) -> Result<(), String> {
    let reason = match status {
        201 => "Created",
        400 => "Bad Request",
        403 => "Forbidden",
        404 => "Not Found",
        405 => "Method Not Allowed",
        409 => "Conflict",
        507 => "Insufficient Storage",
        _ => "Error",
    };
    let body = format!("{message}\n");
    let response = format!(
        "HTTP/1.1 {status} {reason}\r\nContent-Type: text/plain; charset=utf-8\r\nContent-Length: {}\r\nConnection: close\r\n\r\n{body}",
        body.len()
    );

    stream
        .write_all(response.as_bytes())
        .await
        .map_err(|error| error.to_string())?;
    stream.shutdown().await.map_err(|error| error.to_string())
}

/// `/transfers/<id>/<part>?token=<token>`.
fn parse_target(target: &str) -> Option<(String, usize, String)> {
    let (path, query) = target.split_once('?')?;
    let rest = path.strip_prefix("/transfers/")?;
    let (id, part) = rest.split_once('/')?;
    check_id(id).ok()?;
    let part = part.parse().ok()?;
    let token = query
        .split('&')
        .find_map(|pair| pair.strip_prefix("token="))?
        .to_string();

    Some((id.to_string(), part, token))
}

/// A transfer id: what the server accepts (`[A-Za-z0-9._-]{1,120}`), and never `.` or `..`.
fn check_id(id: &str) -> Result<(), Refused> {
    let valid = (1..=120).contains(&id.len())
        && id
            .chars()
            .all(|c| c.is_ascii_alphanumeric() || matches!(c, '.' | '_' | '-'))
        && id != "."
        && id != "..";

    if valid {
        Ok(())
    } else {
        Err(refused(422, "That isn't a transfer id."))
    }
}

/// Compare tokens in constant time.
fn same(given: &str, expected: &str) -> bool {
    given.len() == expected.len()
        && given
            .bytes()
            .zip(expected.bytes())
            .fold(0u8, |difference, (a, b)| difference | (a ^ b))
            == 0
}

fn random_hex(bytes: usize) -> String {
    let mut buffer = vec![0u8; bytes];
    rand::thread_rng().fill_bytes(&mut buffer);

    buffer.iter().map(|byte| format!("{byte:02x}")).collect()
}

fn folder_bytes(folder: &Path) -> u64 {
    std::fs::read_dir(folder)
        .map(|entries| {
            entries
                .flatten()
                .filter(|entry| entry.file_name() != "meta.json")
                .filter_map(|entry| entry.metadata().ok())
                .map(|metadata| metadata.len())
                .sum()
        })
        .unwrap_or(0)
}

fn now() -> u64 {
    SystemTime::now()
        .duration_since(UNIX_EPOCH)
        .map_or(0, |time| time.as_secs())
}

/// Where containers can reach the server: this computer's loopback, which Docker Desktop passes
/// `host.docker.internal` to; on Linux, Docker's bridge (`host-gateway`), so it isn't open to the network.
async fn default_bind() -> String {
    if !cfg!(target_os = "linux") {
        return "127.0.0.1".into();
    }

    let output = tokio::process::Command::new("docker")
        .args([
            "network",
            "inspect",
            "bridge",
            "--format",
            "{{range .IPAM.Config}}{{.Gateway}} {{end}}",
        ])
        .output()
        .await;

    output
        .ok()
        .filter(|output| output.status.success())
        .and_then(|output| {
            String::from_utf8_lossy(&output.stdout)
                .split_whitespace()
                .find(|address| address.parse::<std::net::Ipv4Addr>().is_ok())
                .map(str::to_string)
        })
        .unwrap_or_else(|| "172.17.0.1".into())
}

#[cfg(test)]
mod tests {
    use super::*;
    use tokio::io::AsyncRead;

    async fn read_all<R: AsyncRead + Unpin>(mut reader: R) -> Vec<u8> {
        let mut bytes = vec![];
        reader.read_to_end(&mut bytes).await.unwrap();
        bytes
    }

    fn store_in(dir: &Path) -> Arc<Transfers> {
        Transfers::new(dir.to_path_buf(), "127.0.0.1", Some("127.0.0.1".into()))
    }

    /// Send a raw HTTP request; returns the status and body.
    async fn http(url: &str, method: &str, headers: &str, body: &[u8]) -> (u16, Vec<u8>) {
        let url = url::Url::parse(url).unwrap();
        let mut stream = TcpStream::connect(("127.0.0.1", url.port().unwrap()))
            .await
            .unwrap();
        let target = format!("{}?{}", url.path(), url.query().unwrap_or_default());
        stream
            .write_all(format!("{method} {target} HTTP/1.1\r\nHost: x\r\n{headers}\r\n").as_bytes())
            .await
            .unwrap();
        stream.write_all(body).await.unwrap();
        stream.shutdown().await.unwrap();
        let response = read_all(stream).await;
        let text = String::from_utf8_lossy(&response).into_owned();
        let status = text.split(' ').nth(1).unwrap().parse().unwrap();
        let start = response.windows(4).position(|w| w == b"\r\n\r\n").unwrap() + 4;

        (status, response[start..].to_vec())
    }

    #[tokio::test]
    async fn parts_go_up_once_and_come_down_any_number_of_times() {
        let dir = tempfile::tempdir().unwrap();
        let transfers = store_in(dir.path());
        let (id, urls) = transfers.open(3, false).await.unwrap();

        assert!(check_id(&id).is_ok());
        assert_eq!((urls.put.len(), urls.get.len()), (3, 3));
        assert!(urls.put[0].contains("/transfers/"));
        assert_ne!(
            urls.put[0], urls.get[0],
            "uploads and downloads have their own tokens"
        );
        assert!(transfers.received(&id).unwrap().is_empty());
        // Nothing is allocated until a part arrives.
        assert_eq!(transfers.list()[0].bytes, 0);

        // A part with a length.
        let (status, _) = http(&urls.put[0], "PUT", "Content-Length: 5\r\n", b"hello").await;
        assert_eq!(status, 201);
        // A part with no headers at all: the body is everything until the upload closes.
        let big = vec![9u8; 300_000];
        assert_eq!(http(&urls.put[2], "PUT", "", &big).await.0, 201);
        // Chunked, as `curl -T -` sends.
        let chunked = b"3\r\nabc\r\n2;x=y\r\nde\r\n0\r\n\r\n";
        let (status, _) = http(
            &urls.put[1],
            "PUT",
            "Transfer-Encoding: chunked\r\n",
            chunked,
        )
        .await;
        assert_eq!(status, 201);

        // Once only.
        assert_eq!(
            http(&urls.put[0], "PUT", "Content-Length: 1\r\n", b"x")
                .await
                .0,
            409
        );

        assert_eq!(
            http(&urls.get[0], "GET", "", b"").await,
            (200, b"hello".to_vec())
        );
        assert_eq!(
            http(&urls.get[0], "GET", "", b"").await,
            (200, b"hello".to_vec())
        );
        assert_eq!(
            http(&urls.get[1], "GET", "", b"").await,
            (200, b"abcde".to_vec())
        );
        assert_eq!(http(&urls.get[2], "GET", "", b"").await.1.len(), 300_000);
        assert_eq!(transfers.received(&id).unwrap(), vec![0, 1, 2]);
        assert_eq!(transfers.list()[0].bytes, 5 + 5 + 300_000);

        // A download address can't upload, nor an upload address download; a wrong token gets nothing.
        assert_eq!(
            http(&urls.get[0], "PUT", "Content-Length: 1\r\n", b"x")
                .await
                .0,
            403
        );
        assert_eq!(http(&urls.put[0], "GET", "", b"").await.0, 403);
        let forged = urls.get[0].rsplit_once('=').unwrap().0.to_string() + "=nope";
        assert_eq!(http(&forged, "GET", "", b"").await.0, 403);

        transfers.close(&id).unwrap();
        assert_eq!(http(&urls.get[0], "GET", "", b"").await.0, 404);
        assert!(!dir.path().join(&id).exists());
        assert_eq!(transfers.received(&id).unwrap_err().0, 404);
    }

    #[tokio::test]
    async fn a_part_not_received_is_not_found_and_a_short_upload_is_not_kept() {
        let dir = tempfile::tempdir().unwrap();
        let transfers = store_in(dir.path());
        let (id, urls) = transfers.open(2, false).await.unwrap();

        assert_eq!(http(&urls.get[1], "GET", "", b"").await.0, 404);
        // Says 10 bytes, sends 3, and hangs up.
        assert_eq!(
            http(&urls.put[1], "PUT", "Content-Length: 10\r\n", b"abc")
                .await
                .0,
            400
        );
        assert!(transfers.received(&id).unwrap().is_empty());
        // It can be sent again.
        assert_eq!(
            http(&urls.put[1], "PUT", "Content-Length: 2\r\n", b"ok")
                .await
                .0,
            201
        );
        // Past the last part.
        let beyond = urls.get[1].replace(&format!("{id}/1"), &format!("{id}/2"));
        assert_eq!(http(&beyond, "GET", "", b"").await.0, 404);
    }

    #[tokio::test]
    async fn kept_transfers_survive_a_restart_with_new_addresses_and_unkept_ones_go_after_an_hour()
    {
        let dir = tempfile::tempdir().unwrap();
        let transfers = store_in(dir.path());
        let (kept, urls) = transfers.open(1, true).await.unwrap();
        let (unkept, _) = transfers.open(1, false).await.unwrap();
        assert_eq!(
            http(&urls.put[0], "PUT", "Content-Length: 4\r\n", b"layr")
                .await
                .0,
            201
        );

        // An unkept one opened over an hour ago.
        let meta_path = dir.path().join(&unkept).join("meta.json");
        let mut meta: Meta = serde_json::from_slice(&std::fs::read(&meta_path).unwrap()).unwrap();
        meta.created_at -= UNKEPT_FOR.as_secs() + 1;
        std::fs::write(&meta_path, serde_json::to_vec(&meta).unwrap()).unwrap();

        // The runner restarts.
        let restarted = store_in(dir.path());
        let listed = restarted.list();
        assert_eq!(listed.len(), 1);
        assert_eq!(
            (listed[0].id.as_str(), listed[0].keep, listed[0].bytes),
            (kept.as_str(), true, 4)
        );
        assert!(!dir.path().join(&unkept).exists());

        let fresh = restarted.urls(&kept).await.unwrap();
        assert_ne!(fresh.get[0], urls.get[0], "a new server, a new port");
        assert_eq!(
            http(&fresh.get[0], "GET", "", b"").await,
            (200, b"layr".to_vec())
        );
        assert_eq!(restarted.received(&kept).unwrap(), vec![0]);
    }

    /// As the sandboxes' `fork` and `snapshot` tools send and fetch parts: curl, which asks to continue first for
    /// bigger uploads and streams from stdin in chunks.
    #[tokio::test]
    async fn curl_uploads_and_downloads_parts() {
        if std::process::Command::new("curl")
            .arg("--version")
            .output()
            .is_err()
        {
            return;
        }

        let dir = tempfile::tempdir().unwrap();
        let transfers = store_in(dir.path());
        let (_, urls) = transfers.open(2, false).await.unwrap();
        let file = dir.path().join("upload.bin");
        let contents: Vec<u8> = (0..3_000_000u32).map(|n| (n % 251) as u8).collect();
        std::fs::write(&file, &contents).unwrap();

        let curl = |args: Vec<String>| async move {
            tokio::process::Command::new("curl")
                .args(["-fsS", "--max-time", "30"])
                .args(args)
                .output()
                .await
                .unwrap()
        };

        let sent = curl(vec![
            "-T".into(),
            file.to_string_lossy().into(),
            urls.put[0].clone(),
        ])
        .await;
        assert!(
            sent.status.success(),
            "{}",
            String::from_utf8_lossy(&sent.stderr)
        );

        let piped = tokio::process::Command::new("sh")
            .arg("-c")
            .arg(format!(
                "printf streamed | curl -fsS -T - '{}'",
                urls.put[1]
            ))
            .output()
            .await
            .unwrap();
        assert!(
            piped.status.success(),
            "{}",
            String::from_utf8_lossy(&piped.stderr)
        );

        assert_eq!(curl(vec![urls.get[0].clone()]).await.stdout, contents);
        assert_eq!(curl(vec![urls.get[1].clone()]).await.stdout, b"streamed");
    }

    #[tokio::test]
    async fn transfers_are_checked_on_the_way_in() {
        let dir = tempfile::tempdir().unwrap();
        let transfers = store_in(dir.path());

        assert_eq!(transfers.open(0, false).await.unwrap_err().0, 422);
        assert_eq!(
            transfers.open(MAX_PARTS + 1, false).await.unwrap_err().0,
            422
        );
        assert_eq!(transfers.received("../etc").unwrap_err().0, 422);
        assert_eq!(transfers.close("..").unwrap_err().0, 422);
        assert!(transfers.close("never-opened").is_ok());
        assert_eq!(
            parse_target("/transfers/a/0?token=t"),
            Some(("a".into(), 0, "t".into()))
        );
        assert_eq!(parse_target("/transfers/../0?token=t"), None);
        assert!(same("abc", "abc") && !same("abc", "abd") && !same("ab", "abc"));
    }
}
