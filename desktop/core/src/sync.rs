//! Sending a worktree's files to its task's copy (WT-003), over the tunnel's `sync` channel
//! (docs/plans/worktrees.md, "Tunnel channels"): ask the copy what sync put there before (its manifest), compare with
//! the worktree, and send what differs in batches: deletions, renames, then files' contents back to back.

use crate::tunnel::Socket;
use futures_util::{SinkExt, StreamExt};
use serde::{Deserialize, Serialize};
use serde_json::{json, Value};
use sha2::{Digest, Sha256};
use std::collections::{BTreeMap, HashMap};
use std::path::Path;
use std::time::{Duration, UNIX_EPOCH};
use tokio_tungstenite::tungstenite::Message;

/// A batch holds about this much file content.
pub const BATCH_BYTES: u64 = 8 * 1024 * 1024;

/// …and at most this many files.
pub const BATCH_FILES: usize = 500;

/// File contents go in binary frames of at most this.
pub const FRAME_BYTES: usize = 1024 * 1024;

/// How long the copy may take to answer one message.
const ANSWER_TIMEOUT: Duration = Duration::from_secs(120);

/// A file as the manifest describes it.
#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct FileInfo {
    pub size: u64,
    #[serde(default)]
    pub mtime: u64,
    pub hash: String,
    pub mode: u32,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub link: Option<String>,
}

pub type Manifest = BTreeMap<String, FileInfo>;

/// What to send to make the copy match the worktree.
#[derive(Debug, Clone, Default, PartialEq)]
pub struct Plan {
    pub uploads: Vec<String>,
    pub deletes: Vec<String>,
    pub renames: Vec<(String, String)>,
}

impl Plan {
    pub fn is_empty(&self) -> bool {
        self.uploads.is_empty() && self.deletes.is_empty() && self.renames.is_empty()
    }

    /// Every path it changes, for the server's "does the app need starting again" rule (TASK-003, WT-004).
    pub fn changed(&self) -> Vec<String> {
        let mut paths: Vec<String> = self.uploads.clone();
        paths.extend(self.deletes.iter().cloned());

        for (from, to) in &self.renames {
            paths.push(from.clone());
            paths.push(to.clone());
        }

        paths.sort();
        paths.dedup();

        paths
    }

    /// How many files it touches.
    pub fn count(&self) -> usize {
        self.uploads.len() + self.deletes.len() + self.renames.len()
    }
}

/// Compare the worktree with the copy's manifest. A file deleted at one path and added with the same content at
/// another is a rename, so moving a folder doesn't send it all again.
pub fn diff(local: &Manifest, remote: &Manifest) -> Plan {
    let mut uploads: Vec<String> = local
        .iter()
        .filter(|(path, info)| remote.get(*path).is_none_or(|theirs| !same(info, theirs)))
        .map(|(path, _)| path.clone())
        .collect();
    let mut deletes: Vec<String> = remote
        .keys()
        .filter(|path| !local.contains_key(*path))
        .cloned()
        .collect();
    let mut renames = vec![];

    // Deleted files by content, for matching new ones.
    let mut deleted_by_hash: HashMap<&str, Vec<String>> = HashMap::new();
    for path in &deletes {
        let info = &remote[path];

        if info.link.is_none() {
            deleted_by_hash
                .entry(info.hash.as_str())
                .or_default()
                .push(path.clone());
        }
    }

    uploads.retain(|path| {
        let info = &local[path];

        if info.link.is_some() || remote.contains_key(path) {
            return true;
        }

        match deleted_by_hash
            .get_mut(info.hash.as_str())
            .and_then(Vec::pop)
        {
            Some(from) if remote[&from].mode == info.mode => {
                renames.push((from, path.clone()));

                false
            }
            Some(from) => {
                deleted_by_hash
                    .entry(info.hash.as_str())
                    .or_default()
                    .push(from);

                true
            }
            None => true,
        }
    });

    let renamed_from: Vec<&String> = renames.iter().map(|(from, _)| from).collect();
    deletes.retain(|path| !renamed_from.contains(&path));

    Plan {
        uploads,
        deletes,
        renames,
    }
}

fn same(a: &FileInfo, b: &FileInfo) -> bool {
    a.hash == b.hash && a.mode == b.mode && a.link == b.link
}

/// One batch: deletions and renames (first batch only) and up to BATCH_BYTES / BATCH_FILES of files.
#[derive(Debug, Clone, PartialEq)]
pub struct Batch {
    pub deletes: Vec<String>,
    pub renames: Vec<(String, String)>,
    pub files: Vec<String>,
}

/// Split a plan into batches.
pub fn batches(plan: &Plan, local: &Manifest) -> Vec<Batch> {
    let mut batches = vec![];
    let mut current = Batch {
        deletes: plan.deletes.clone(),
        renames: plan.renames.clone(),
        files: vec![],
    };
    let mut bytes = 0u64;

    for path in &plan.uploads {
        let size = local.get(path).map_or(0, |info| info.size);

        if !current.files.is_empty()
            && (bytes + size > BATCH_BYTES || current.files.len() >= BATCH_FILES)
        {
            batches.push(std::mem::replace(
                &mut current,
                Batch {
                    deletes: vec![],
                    renames: vec![],
                    files: vec![],
                },
            ));
            bytes = 0;
        }

        current.files.push(path.clone());
        bytes += size;
    }

    if !current.files.is_empty() || !current.deletes.is_empty() || !current.renames.is_empty() {
        batches.push(current);
    }

    batches
}

/// Hashes of files already read, by path, size and modification time, so a worktree isn't read again in full on
/// every change.
#[derive(Debug, Default)]
pub struct HashCache {
    entries: HashMap<String, (u64, u64, String)>,
}

impl HashCache {
    /// The worktree's manifest for the given paths (git's file set). Files that vanished meanwhile are left out.
    pub fn scan(&mut self, root: &Path, paths: &[String]) -> Manifest {
        let mut manifest = Manifest::new();

        for path in paths {
            if let Some(info) = self.info(root, path) {
                manifest.insert(path.clone(), info);
            }
        }

        self.entries.retain(|path, _| manifest.contains_key(path));

        manifest
    }

    fn info(&mut self, root: &Path, path: &str) -> Option<FileInfo> {
        let full = root.join(path);
        let meta = std::fs::symlink_metadata(&full).ok()?;
        let mtime = meta
            .modified()
            .ok()
            .and_then(|time| time.duration_since(UNIX_EPOCH).ok())
            .map_or(0, |time| time.as_millis() as u64);

        if meta.file_type().is_symlink() {
            let target = std::fs::read_link(&full)
                .ok()?
                .to_string_lossy()
                .replace('\\', "/");

            return Some(FileInfo {
                size: 0,
                mtime,
                hash: hex(&Sha256::digest(target.as_bytes())),
                mode: 0o777,
                link: Some(target),
            });
        }

        if !meta.is_file() {
            return None;
        }

        let size = meta.len();
        let hash = match self.entries.get(path) {
            Some((cached_size, cached_mtime, hash))
                if *cached_size == size && *cached_mtime == mtime =>
            {
                hash.clone()
            }
            _ => {
                let hash = hash_file(&full).ok()?;
                self.entries
                    .insert(path.to_string(), (size, mtime, hash.clone()));

                hash
            }
        };

        Some(FileInfo {
            size,
            mtime,
            hash,
            mode: mode(&meta),
            link: None,
        })
    }
}

#[cfg(unix)]
fn mode(meta: &std::fs::Metadata) -> u32 {
    use std::os::unix::fs::PermissionsExt;

    meta.permissions().mode() & 0o777
}

#[cfg(not(unix))]
fn mode(_meta: &std::fs::Metadata) -> u32 {
    0o644
}

fn hash_file(path: &Path) -> std::io::Result<String> {
    use std::io::Read;

    let mut file = std::fs::File::open(path)?;
    let mut hasher = Sha256::new();
    let mut buffer = vec![0u8; 64 * 1024];

    loop {
        let read = file.read(&mut buffer)?;

        if read == 0 {
            break;
        }

        hasher.update(&buffer[..read]);
    }

    Ok(hex(&hasher.finalize()))
}

fn hex(bytes: &[u8]) -> String {
    bytes.iter().map(|byte| format!("{byte:02x}")).collect()
}

/// The `batch` message for a batch.
pub fn batch_message(id: &str, batch: &Batch, local: &Manifest) -> Value {
    let files: Vec<Value> = batch
        .files
        .iter()
        .filter_map(|path| {
            let info = local.get(path)?;
            let mut file =
                json!({ "path": path, "size": info.size, "mode": info.mode, "hash": info.hash });

            if let Some(link) = &info.link {
                file["link"] = json!(link);
            }

            Some(file)
        })
        .collect();

    json!({
        "type": "batch",
        "id": id,
        "deletes": batch.deletes,
        "renames": batch.renames,
        "files": files,
    })
}

/// A sync connection to a copy.
pub struct Client {
    socket: Socket,
    next_id: u64,
}

impl Client {
    pub fn new(socket: Socket) -> Self {
        Self { socket, next_id: 0 }
    }

    /// The next JSON message, skipping pings.
    async fn receive(&mut self) -> Result<Value, String> {
        loop {
            let message = tokio::time::timeout(ANSWER_TIMEOUT, self.socket.next())
                .await
                .map_err(|_| "The copy stopped answering.".to_string())?;

            match message {
                Some(Ok(Message::Text(text))) => {
                    let value: Value = serde_json::from_str(&text)
                        .map_err(|_| "The copy's answer wasn't understood.".to_string())?;

                    return Ok(value);
                }
                Some(Ok(Message::Close(frame))) => {
                    return Err(frame
                        .map(|frame| frame.reason.to_string())
                        .filter(|reason| !reason.is_empty())
                        .unwrap_or_else(|| "The copy closed the connection.".into()))
                }
                Some(Ok(_)) => continue,
                Some(Err(error)) => return Err(error.to_string()),
                None => return Err("The copy closed the connection.".into()),
            }
        }
    }

    async fn send(&mut self, value: Value) -> Result<(), String> {
        self.socket
            .send(Message::Text(value.to_string().into()))
            .await
            .map_err(|error| error.to_string())
    }

    /// What sync put in the copy before.
    pub async fn manifest(&mut self) -> Result<Manifest, String> {
        self.send(json!({ "type": "manifest" })).await?;
        let answer = self.receive().await?;

        match answer.get("type").and_then(Value::as_str) {
            Some("manifest") => {
                serde_json::from_value(answer.get("files").cloned().unwrap_or(json!({})))
                    .map_err(|_| "The copy's manifest wasn't understood.".to_string())
            }
            _ => Err(error_of(&answer)),
        }
    }

    /// Send one batch from the worktree at `root`; returns how many files the copy applied.
    pub async fn send_batch(
        &mut self,
        root: &Path,
        batch: &Batch,
        local: &Manifest,
    ) -> Result<u64, String> {
        self.next_id += 1;
        let id = self.next_id.to_string();
        self.send(batch_message(&id, batch, local)).await?;

        let mut buffer: Vec<u8> = Vec::with_capacity(FRAME_BYTES);

        for path in &batch.files {
            let Some(info) = local.get(path) else {
                continue;
            };

            if info.link.is_some() || info.size == 0 {
                continue;
            }

            // Off the runtime's workers (tokio reads on its blocking threads).
            let contents = tokio::fs::read(root.join(path))
                .await
                .map_err(|error| format!("{path}: {error}"))?;

            // A file that changed since it was scanned: send what the manifest said it would be, cut or padded,
            // and the next round sends it again.
            let mut contents = contents;
            contents.resize(info.size as usize, 0);

            for piece in contents.chunks(FRAME_BYTES) {
                buffer.extend_from_slice(piece);

                if buffer.len() >= FRAME_BYTES {
                    self.socket
                        .send(Message::Binary(std::mem::take(&mut buffer).into()))
                        .await
                        .map_err(|error| error.to_string())?;
                }
            }
        }

        if !buffer.is_empty() {
            self.socket
                .send(Message::Binary(buffer.into()))
                .await
                .map_err(|error| error.to_string())?;
        }

        let answer = self.receive().await?;

        match answer.get("type").and_then(Value::as_str) {
            Some("applied") if answer.get("id").and_then(Value::as_str) == Some(id.as_str()) => {
                Ok(answer.get("files").and_then(Value::as_u64).unwrap_or(0))
            }
            _ => Err(error_of(&answer)),
        }
    }

    pub async fn close(mut self) {
        let _ = self.socket.close(None).await;
    }
}

fn error_of(answer: &Value) -> String {
    answer
        .get("message")
        .and_then(Value::as_str)
        .map(str::to_owned)
        .unwrap_or_else(|| "The copy refused the files.".into())
}

#[cfg(test)]
mod tests {
    use super::*;

    fn file(hash: &str, size: u64) -> FileInfo {
        FileInfo {
            size,
            mtime: 0,
            hash: hash.into(),
            mode: 0o644,
            link: None,
        }
    }

    fn manifest(files: &[(&str, FileInfo)]) -> Manifest {
        files
            .iter()
            .map(|(path, info)| (path.to_string(), info.clone()))
            .collect()
    }

    #[test]
    fn only_what_differs_is_sent_and_what_sync_put_there_is_removed() {
        let local = manifest(&[
            ("a", file("1", 1)),
            ("b", file("2", 1)),
            ("c", file("3", 1)),
        ]);
        let remote = manifest(&[
            ("a", file("1", 1)),
            ("b", file("old", 1)),
            ("gone", file("9", 1)),
        ]);

        let plan = diff(&local, &remote);

        assert_eq!(plan.uploads, vec!["b", "c"]);
        assert_eq!(plan.deletes, vec!["gone"]);
        assert!(plan.renames.is_empty());
        assert_eq!(plan.changed(), vec!["b", "c", "gone"]);
    }

    #[test]
    fn a_moved_file_is_a_rename() {
        let local = manifest(&[("src/new/name.rs", file("h", 10)), ("other", file("x", 1))]);
        let remote = manifest(&[("src/old/name.rs", file("h", 10)), ("other", file("x", 1))]);

        let plan = diff(&local, &remote);

        assert_eq!(
            plan.renames,
            vec![("src/old/name.rs".to_string(), "src/new/name.rs".to_string())]
        );
        assert!(plan.uploads.is_empty());
        assert!(plan.deletes.is_empty());
    }

    #[test]
    fn a_mode_change_is_sent() {
        let mut executable = file("h", 1);
        executable.mode = 0o755;

        let plan = diff(
            &manifest(&[("run", executable)]),
            &manifest(&[("run", file("h", 1))]),
        );

        assert_eq!(plan.uploads, vec!["run"]);
    }

    #[test]
    fn nothing_to_do_when_they_match() {
        let both = manifest(&[("a", file("1", 1))]);

        assert!(diff(&both, &both).is_empty());
    }

    #[test]
    fn batches_split_by_size_and_count_and_deletions_go_first() {
        let mut files = vec![];
        for index in 0..(BATCH_FILES + 3) {
            files.push((format!("f{index:04}"), file(&index.to_string(), 1)));
        }
        files.push(("big1".into(), file("b1", BATCH_BYTES)));
        files.push(("big2".into(), file("b2", BATCH_BYTES)));
        let local: Manifest = files.into_iter().collect();
        let plan = Plan {
            uploads: local.keys().cloned().collect(),
            deletes: vec!["old".into()],
            renames: vec![("x".into(), "y".into())],
        };

        let batches = batches(&plan, &local);

        assert_eq!(batches[0].deletes, vec!["old"]);
        assert_eq!(batches[0].renames.len(), 1);
        assert!(batches
            .iter()
            .skip(1)
            .all(|batch| batch.deletes.is_empty() && batch.renames.is_empty()));
        assert!(batches.iter().all(|batch| batch.files.len() <= BATCH_FILES));
        let total: usize = batches.iter().map(|batch| batch.files.len()).sum();
        assert_eq!(total, BATCH_FILES + 5);
        // Each big file has a batch of its own.
        assert!(batches
            .iter()
            .any(|batch| batch.files == vec!["big1".to_string()]));
    }

    #[test]
    fn deletions_alone_make_one_batch() {
        let plan = Plan {
            uploads: vec![],
            deletes: vec!["a".into()],
            renames: vec![],
        };

        assert_eq!(batches(&plan, &Manifest::new()).len(), 1);
        assert!(batches(&Plan::default(), &Manifest::new()).is_empty());
    }

    #[test]
    fn scanning_hashes_files_and_reuses_hashes() {
        let folder = tempfile::tempdir().unwrap();
        std::fs::write(folder.path().join("a.txt"), "hello").unwrap();
        #[cfg(unix)]
        std::os::unix::fs::symlink("a.txt", folder.path().join("link")).unwrap();

        let mut cache = HashCache::default();
        let paths: Vec<String> = vec!["a.txt".into(), "link".into(), "missing".into()];
        let scanned = cache.scan(folder.path(), &paths);

        assert_eq!(
            scanned["a.txt"].hash,
            "2cf24dba5fb0a30e26e83b2ac5b9e29e1b161e5c1fa7425e73043362938b9824"
        );
        assert_eq!(scanned["a.txt"].size, 5);
        assert!(!scanned.contains_key("missing"));
        #[cfg(unix)]
        assert_eq!(scanned["link"].link.as_deref(), Some("a.txt"));

        assert_eq!(cache.scan(folder.path(), &paths), scanned);
    }

    #[test]
    fn batch_messages_follow_the_contract() {
        let mut link = file("l", 0);
        link.link = Some("target".into());
        let local = manifest(&[("a", file("1", 3)), ("l", link)]);
        let batch = Batch {
            deletes: vec!["d".into()],
            renames: vec![("x".into(), "y".into())],
            files: vec!["a".into(), "l".into()],
        };

        let message = batch_message("7", &batch, &local);

        assert_eq!(message["type"], "batch");
        assert_eq!(message["id"], "7");
        assert_eq!(message["renames"], json!([["x", "y"]]));
        assert_eq!(
            message["files"][0],
            json!({ "path": "a", "size": 3, "mode": 420, "hash": "1" })
        );
        assert_eq!(message["files"][1]["link"], "target");
    }
}
