//! The worktree engine (WT-002..004): for each repository linked on this computer, every worktree gets a task on
//! the server, and its files go to that task's copy as they change. One-way, worktree to copy, only what git would
//! see. Changes wait while a copy sleeps; the server asks for them (`/rpc/worktrees/flush` over the relay) when it
//! wakes, and `onedrop exec` sends them first. Run by the desktop app or `onedrop daemon`, one per computer
//! (`runner`).

use crate::api::{Api, ApiError, SyncReport, Target, WorktreeBody, WorktreeTask};
use crate::git::{self, Worktree};
use crate::settings::{self, EngineState, Link, Links};
use crate::sync::{self, HashCache, Manifest};
use crate::tunnel;
use notify::{RecursiveMode, Watcher};
use std::collections::{BTreeMap, HashMap};
use std::path::{Path, PathBuf};
use std::sync::{Arc, Mutex, OnceLock};
use std::time::{Duration, SystemTime, UNIX_EPOCH};
use tokio::sync::{Notify, Semaphore};

/// A worktree missing this long has its task removed (WT-002): a rename or a moment without the folder keeps it.
pub const REMOVAL_GRACE: Duration = Duration::from_secs(600);

/// Changes are gathered this long before they're sent.
const DEBOUNCE: Duration = Duration::from_millis(300);

/// Worktrees are listed again at least this often, in case a watch missed something.
const RESCAN_EVERY: Duration = Duration::from_secs(60);

/// How many worktrees list and hash their files at once. A repository with dozens of worktrees would otherwise read
/// them all together when the engine starts, flooding the disk and the blocking threads.
const SCANS_AT_ONCE: usize = 2;

static SCANS: Semaphore = Semaphore::const_new(SCANS_AT_ONCE);

/// Run blocking work (git, reading and hashing files, walking folders) on tokio's blocking threads, never on the
/// runtime's workers: the daemon serves local stacks' addresses on the same runtime, and they must keep answering
/// whatever the sync is doing.
async fn off_runtime<T: Send + 'static>(
    work: impl FnOnce() -> T + Send + 'static,
) -> Result<T, String> {
    tokio::task::spawn_blocking(work)
        .await
        .map_err(|error| error.to_string())
}

/// The files git would see in a worktree and their manifest, read off the runtime, a few worktrees at a time.
async fn scan(root: PathBuf, cache: &mut HashCache) -> Result<(Vec<String>, Manifest), String> {
    let _turn = SCANS.acquire().await.map_err(|error| error.to_string())?;
    let mut taken = std::mem::take(cache);
    let (taken, result) = off_runtime(move || {
        let result = git::file_set(&root).map(|paths| {
            let local = taken.scan(&root, &paths);
            (paths, local)
        });

        (taken, result)
    })
    .await?;
    *cache = taken;

    result
}

/// What a worktree's sync is doing, as `onedrop status` and the server show it.
#[derive(Debug, Clone, PartialEq, Eq)]
pub enum SyncState {
    Synced,
    Sending(usize),
    Waiting,
    Offline,
    Failed(String),
}

impl SyncState {
    pub fn name(&self) -> &'static str {
        match self {
            SyncState::Synced => "synced",
            SyncState::Sending(_) => "sending",
            SyncState::Waiting => "waiting",
            SyncState::Offline => "offline",
            SyncState::Failed(_) => "failed",
        }
    }
}

/// One worktree's sync: its folder, its task (or Main, for the main checkout), and the open connection to its copy
/// (with what the copy holds).
pub struct WorktreeSync {
    pub target: Target,
    pub project_id: u64,
    pub root: Mutex<PathBuf>,
    pending: Notify,
    dirty: Mutex<bool>,
    state: Mutex<Option<SyncState>>,
    round: tokio::sync::Mutex<Round>,
}

#[derive(Default)]
struct Round {
    cache: HashCache,
    connection: Option<(sync::Client, Manifest)>,
    /// The first sync's deletions were made.
    cleared: bool,
}

/// Remove files in the copy with `rm` over `exec`, a few hundred at a time.
async fn remove_in_copy(
    api: &Api,
    device: Option<u64>,
    target: Target,
    paths: &[String],
) -> Result<(), String> {
    for chunk in paths.chunks(300) {
        let tunnel = api.tunnel(target, "exec").await.map_err(offline)?;
        let Some(ticket) = tunnel.ticket().filter(|_| tunnel.awake) else {
            return Ok(());
        };
        let socket = tunnel::connect(&tunnel::url_for(&ticket, device).await?).await?;
        let mut argv = vec!["rm".to_string(), "-f".into(), "--".into()];
        argv.extend(chunk.iter().cloned());

        crate::exec::capture(
            socket,
            &crate::exec::Command::new(argv),
            Duration::from_secs(60),
        )
        .await?;
    }

    Ok(())
}

impl WorktreeSync {
    pub fn new(target: Target, project_id: u64, root: PathBuf) -> Arc<Self> {
        Arc::new(Self {
            target,
            project_id,
            root: Mutex::new(root),
            pending: Notify::new(),
            dirty: Mutex::new(true),
            state: Mutex::new(None),
            round: tokio::sync::Mutex::new(Round::default()),
        })
    }

    /// Files changed: send them soon.
    pub fn touch(&self) {
        *self.dirty.lock().unwrap() = true;
        self.pending.notify_one();
    }

    pub fn is_dirty(&self) -> bool {
        *self.dirty.lock().unwrap()
    }

    pub fn state(&self) -> Option<SyncState> {
        self.state.lock().unwrap().clone()
    }

    /// Report a state to the server when it changed (or with changed paths). Returns whether the server started the
    /// app again.
    async fn report(
        &self,
        api: &Api,
        state: SyncState,
        changed: Vec<String>,
        files: Option<u64>,
    ) -> bool {
        let same = self.state.lock().unwrap().as_ref() == Some(&state);
        *self.state.lock().unwrap() = Some(state.clone());

        if same && changed.is_empty() {
            return false;
        }

        let report = SyncReport {
            state: state.name().into(),
            files: files.or(match state {
                SyncState::Sending(count) => Some(count as u64),
                _ => None,
            }),
            error: match &state {
                SyncState::Failed(error) => Some(error.clone()),
                _ => None,
            },
            changed: changed.into_iter().take(1000).collect(),
        };

        api.report_sync(self.target, &report).await.unwrap_or(false)
    }

    /// Send what's changed. Asleep (and not `force`d by a wake), changes wait. Returns how many files were sent, or
    /// `None` when the copy is asleep.
    pub async fn send(&self, api: &Api, device: Option<u64>) -> Result<Option<usize>, String> {
        let mut round = self.round.lock().await;
        *self.dirty.lock().unwrap() = false;

        let result = self.send_locked(api, device, &mut round).await;

        match &result {
            Ok(Some(_)) => {}
            Ok(None) => {
                *self.dirty.lock().unwrap() = true;
                self.report(api, SyncState::Waiting, vec![], None).await;
            }
            Err(error) => {
                *self.dirty.lock().unwrap() = true;
                round.connection = None;
                let state = if error.starts_with("offline:") {
                    SyncState::Offline
                } else {
                    SyncState::Failed(error.clone())
                };
                *self.state.lock().unwrap() = Some(state.clone());

                if !matches!(state, SyncState::Offline) {
                    self.report(api, state, vec![], None).await;
                }
            }
        }

        result.map_err(|error| error.trim_start_matches("offline:").to_string())
    }

    async fn send_locked(
        &self,
        api: &Api,
        device: Option<u64>,
        round: &mut Round,
    ) -> Result<Option<usize>, String> {
        let root = self.root.lock().unwrap().clone();
        let (paths, local) = scan(root.clone(), &mut round.cache).await?;

        // Try the open connection first; one that broke is opened again once.
        for attempt in 0..2 {
            if round.connection.is_none() {
                let tunnel = api.tunnel(self.target, "sync").await.map_err(offline)?;
                let Some(ticket) = tunnel.ticket().filter(|_| tunnel.awake) else {
                    return Ok(None);
                };
                let url = tunnel::url_for(&ticket, device).await?;
                let mut client = sync::Client::new(tunnel::connect(&url).await?);
                let manifest = client.manifest().await?;

                // A first sync: files the copy started with that the worktree deleted aren't sync's to remove.
                if manifest.is_empty() && !round.cleared {
                    round.cleared = true;
                    let worktree_root = root.clone();
                    let files = paths.clone();
                    let deleted = off_runtime(move || {
                        let root = worktree_root;
                        let branch = git::worktrees(&git::common_dir(&root)?)
                            .ok()
                            .and_then(|list| {
                                list.into_iter()
                                    .find(|w| settings::same_path(&w.path, &root))
                            })
                            .and_then(|worktree| worktree.branch);

                        Ok::<_, String>(git::deleted_since_base(&root, branch.as_deref(), &files))
                    })
                    .await??;

                    if !deleted.is_empty() {
                        remove_in_copy(api, device, self.target, &deleted).await?;
                    }
                }

                round.connection = Some((client, manifest));
            }

            let (client, remote) = round.connection.as_mut().expect("a connection");
            let plan = sync::diff(&local, remote);

            if plan.is_empty() {
                if self.state() != Some(SyncState::Synced) {
                    self.report(api, SyncState::Synced, vec![], Some(0)).await;
                }

                return Ok(Some(0));
            }

            if plan.count() > 50 {
                self.report(api, SyncState::Sending(plan.count()), vec![], None)
                    .await;
            }

            match send_plan(client, &root, &plan, &local).await {
                Ok(()) => {
                    apply(remote, &plan, &local);
                    let count = plan.count();
                    self.report(api, SyncState::Synced, plan.changed(), Some(count as u64))
                        .await;

                    return Ok(Some(count));
                }
                Err(error) if attempt == 0 => {
                    let _ = error;
                    round.connection = None;
                }
                Err(error) => return Err(error),
            }
        }

        unreachable!("the loop returns")
    }

    /// Wait for changes and send them, for as long as the engine runs.
    async fn run(self: Arc<Self>, api: Api, device: Option<u64>) {
        loop {
            if !self.is_dirty() {
                self.pending.notified().await;
            }

            tokio::time::sleep(DEBOUNCE).await;

            if self.send(&api, device).await.is_err() {
                // Offline or failed: try again in a while (or on the next change).
                tokio::select! {
                    _ = tokio::time::sleep(Duration::from_secs(30)) => {}
                    _ = self.pending.notified() => {}
                }
            } else if self.is_dirty() && self.state() == Some(SyncState::Waiting) {
                // Asleep: wait for the next change, or the server's flush when it wakes (a task's copy or Main).
                self.pending.notified().await;
            }
        }
    }
}

fn offline(error: ApiError) -> String {
    if error.status.is_none() {
        format!("offline:{}", error.message)
    } else {
        error.message
    }
}

async fn send_plan(
    client: &mut sync::Client,
    root: &Path,
    plan: &sync::Plan,
    local: &Manifest,
) -> Result<(), String> {
    for batch in sync::batches(plan, local) {
        client.send_batch(root, &batch, local).await?;
    }

    Ok(())
}

/// The copy's manifest after a plan was applied.
pub fn apply(remote: &mut Manifest, plan: &sync::Plan, local: &Manifest) {
    for path in &plan.deletes {
        remote.remove(path);
    }

    for (from, to) in &plan.renames {
        if let Some(info) = remote.remove(from) {
            remote.insert(to.clone(), info);
        }
    }

    for path in &plan.uploads {
        if let Some(info) = local.get(path) {
            remote.insert(path.clone(), info.clone());
        }
    }
}

/// The engine running in this process, for the relay's flush call.
fn running() -> &'static Mutex<Option<Arc<Engine>>> {
    static RUNNING: OnceLock<Mutex<Option<Arc<Engine>>>> = OnceLock::new();

    RUNNING.get_or_init(Default::default)
}

/// Whether this process syncs worktrees right now (the relay's flush calls need it).
pub fn is_running() -> bool {
    running().lock().unwrap().is_some()
}

/// Send what a task's worktree (or Main's main checkout) has waiting, now (its copy woke). Returns how many files
/// went.
pub async fn flush(target: Target) -> Result<usize, String> {
    let engine = running()
        .lock()
        .unwrap()
        .clone()
        .ok_or("This computer isn't syncing worktrees right now.")?;
    let worktree = engine
        .worktree(target)
        .ok_or("This computer doesn't have that worktree.")?;

    worktree.touch();
    let sent = worktree.send(&engine.api, engine.device).await?;

    sent.ok_or_else(|| "The copy is asleep.".to_string())
}

/// Send a worktree's changes to its task (or the main checkout's to Main) once, outside the engine (`onedrop exec`
/// and `onedrop open` do, WT-005).
pub async fn send_once(
    api: &Api,
    device: Option<u64>,
    target: Target,
    project_id: u64,
    root: &Path,
) -> Result<Option<usize>, String> {
    WorktreeSync::new(target, project_id, root.to_path_buf())
        .send(api, device)
        .await
}

/// The engine: the signed-in server's linked repositories on this computer and their worktrees.
pub struct Engine {
    pub api: Api,
    pub device: Option<u64>,
    worktrees: Mutex<HashMap<Target, Arc<WorktreeSync>>>,
    /// `<project>/<key>` → task id, for spotting worktrees that went.
    known: Mutex<BTreeMap<String, u64>>,
    watchers: Mutex<HashMap<PathBuf, notify::RecommendedWatcher>>,
    rescan: Notify,
    changed: Box<dyn Fn() + Send + Sync>,
}

impl Engine {
    /// An engine for the signed-in server; `changed` is called when what the menu bar shows may have changed.
    pub fn new(
        api: Api,
        device: Option<u64>,
        changed: impl Fn() + Send + Sync + 'static,
    ) -> Arc<Self> {
        Arc::new(Self {
            api,
            device,
            worktrees: Default::default(),
            known: Default::default(),
            watchers: Default::default(),
            rescan: Notify::new(),
            changed: Box::new(changed),
        })
    }

    pub fn worktree(&self, target: Target) -> Option<Arc<WorktreeSync>> {
        self.worktrees.lock().unwrap().get(&target).cloned()
    }

    /// The worktrees being synced (main checkouts included): target → (folder, state).
    pub fn worktrees(&self) -> Vec<(Target, PathBuf, Option<SyncState>)> {
        let mut list: Vec<_> = self
            .worktrees
            .lock()
            .unwrap()
            .values()
            .map(|worktree| {
                (
                    worktree.target,
                    worktree.root.lock().unwrap().clone(),
                    worktree.state(),
                )
            })
            .collect();
        list.sort_by_key(|(id, _, _)| *id);

        list
    }

    /// List the linked repositories' worktrees again soon (a link changed).
    pub fn rescan(&self) {
        self.rescan.notify_one();
    }

    /// Run until the future is dropped: watch the settings and every linked repository, keep each worktree's task,
    /// and sync. Registers itself for the relay's flush calls.
    pub async fn run(self: Arc<Self>) {
        *running().lock().unwrap() = Some(self.clone());
        let _unregister = Unregister(self.clone());

        // The settings folder: a new link is picked up at once.
        let settings_dir = settings::dir();
        let _ = std::fs::create_dir_all(&settings_dir);
        self.watch(&settings_dir, RecursiveMode::NonRecursive, None);

        loop {
            if let Err(error) = self.reconcile().await {
                eprintln!("[onedrop] worktrees: {error}");
            }

            (self.changed)();

            tokio::select! {
                _ = self.rescan.notified() => tokio::time::sleep(DEBOUNCE).await,
                _ = tokio::time::sleep(RESCAN_EVERY) => {}
            }
        }
    }

    /// Watch a folder; events in it ask for a rescan, or touch a worktree.
    fn watch(
        self: &Arc<Self>,
        path: &Path,
        mode: RecursiveMode,
        worktree: Option<Arc<WorktreeSync>>,
    ) {
        if self.watchers.lock().unwrap().contains_key(path) {
            return;
        }

        let engine = Arc::downgrade(self);
        let watched = path.to_path_buf();
        let handler = move |event: notify::Result<notify::Event>| {
            let Ok(event) = event else {
                return;
            };

            match &worktree {
                Some(worktree) => {
                    // Anything outside .git is a file the worktree may send; a change in .git/index (a checkout,
                    // `git add`) can change what git sees too.
                    let relevant = event.paths.iter().any(|path| {
                        let relative = path.strip_prefix(&watched).unwrap_or(path);
                        let mut parts = relative.components();

                        match parts
                            .next()
                            .map(|part| part.as_os_str().to_string_lossy().into_owned())
                        {
                            Some(first) if first == ".git" => relative
                                .file_name()
                                .is_some_and(|name| name == "index" || name == "HEAD"),
                            _ => true,
                        }
                    });

                    if relevant {
                        worktree.touch();
                    }
                }
                None => {
                    if let Some(engine) = engine.upgrade() {
                        engine.rescan();
                    }
                }
            }
        };

        match notify::recommended_watcher(handler) {
            Ok(mut watcher) => {
                if watcher.watch(path, mode).is_ok() {
                    self.watchers
                        .lock()
                        .unwrap()
                        .insert(path.to_path_buf(), watcher);
                }
            }
            Err(error) => eprintln!("[onedrop] can't watch {}: {error}", path.display()),
        }
    }

    /// `watch`, off the runtime: a recursive watch walks the folder on Linux (inotify needs one per folder).
    async fn watch_off_runtime(
        self: &Arc<Self>,
        path: PathBuf,
        mode: RecursiveMode,
        worktree: Option<Arc<WorktreeSync>>,
    ) {
        let engine = self.clone();
        let _ = off_runtime(move || engine.watch(&path, mode, worktree)).await;
    }

    fn unwatch(&self, path: &Path) {
        self.watchers.lock().unwrap().remove(path);
    }

    /// Bring the server's tasks and the syncs in line with the linked repositories' worktrees.
    async fn reconcile(self: &Arc<Self>) -> Result<(), String> {
        let links: Vec<Link> = Links::load()
            .links
            .into_iter()
            .filter(|link| crate::ssh_proxy::same_server(&link.server, &self.api.server))
            .collect();
        let mut state = EngineState::load();
        let mut seen: Vec<Target> = vec![];
        let now = now_seconds();

        for link in &links {
            // Watch the repository's git folder (and its worktrees' folders) for worktrees coming and going.
            self.watch_off_runtime(link.repo.clone(), RecursiveMode::NonRecursive, None)
                .await;
            let worktrees_dir = link.repo.join("worktrees");
            if worktrees_dir.is_dir() {
                self.watch_off_runtime(worktrees_dir, RecursiveMode::Recursive, None)
                    .await;
            }

            let repo = link.repo.clone();
            let Ok(Ok(listed)) = off_runtime(move || git::worktrees(&repo)).await else {
                continue;
            };
            let present: Vec<&Worktree> = listed
                .iter()
                .filter(|worktree| !worktree.is_main())
                .collect();

            // The main checkout goes to Main when the project follows it (`--main`, or a repository without a remote).
            if link.main_checkout {
                if let Some(main) = listed.iter().find(|worktree| worktree.is_main()) {
                    let target = Target::Main(link.project_id);
                    seen.push(target);
                    self.start(target, link, main).await;
                }
            }

            // The server's tasks for this computer, to notice the ones whose worktree went.
            let tasks = self
                .api
                .worktrees(link.project_id)
                .await
                .map_err(|error| error.message)?;

            for worktree in &present {
                let key = worktree.key();
                state
                    .missing_since
                    .remove(&format!("{}/{key}", link.project_id));

                let existing = tasks.iter().find(|task| task.key == key);
                let task = match existing {
                    Some(task) if unchanged(task, worktree) => task.clone(),
                    _ => match self
                        .api
                        .put_worktree(link.project_id, &key, &body_off_runtime(worktree).await?)
                        .await
                    {
                        Ok(task) => task,
                        Err(error) => {
                            eprintln!("[onedrop] {}: {}", worktree.path.display(), error.message);
                            continue;
                        }
                    },
                };

                seen.push(Target::Task(task.id));
                self.known
                    .lock()
                    .unwrap()
                    .insert(format!("{}/{key}", link.project_id), task.id);
                self.start(Target::Task(task.id), link, worktree).await;
            }

            // Tasks whose worktree isn't here: removed once missing for the grace.
            for task in &tasks {
                if present.iter().any(|worktree| worktree.key() == task.key) {
                    continue;
                }

                let id = format!("{}/{}", link.project_id, task.key);
                let since = *state.missing_since.entry(id.clone()).or_insert(now);

                if now.saturating_sub(since) >= REMOVAL_GRACE.as_secs()
                    && self
                        .api
                        .delete_worktree(link.project_id, &task.key)
                        .await
                        .is_ok()
                {
                    state.missing_since.remove(&id);
                }
            }
        }

        // Syncs for worktrees (or links) that went.
        let gone: Vec<Arc<WorktreeSync>> = self
            .worktrees
            .lock()
            .unwrap()
            .values()
            .filter(|worktree| !seen.contains(&worktree.target))
            .cloned()
            .collect();

        for worktree in gone {
            let root = worktree.root.lock().unwrap().clone();
            self.unwatch(&root);
            self.worktrees.lock().unwrap().remove(&worktree.target);
        }

        // Grace entries for links that went.
        state.missing_since.retain(|id, _| {
            links
                .iter()
                .any(|link| id.starts_with(&format!("{}/", link.project_id)))
        });
        let _ = state.save();

        Ok(())
    }

    /// Start (or keep) a worktree's sync.
    async fn start(self: &Arc<Self>, target: Target, link: &Link, worktree: &Worktree) {
        let existing = self.worktree(target);

        if let Some(existing) = existing {
            let moved = {
                let mut root = existing.root.lock().unwrap();

                // Moved (`git worktree move`): watch the new folder.
                (!settings::same_path(&root, &worktree.path))
                    .then(|| std::mem::replace(&mut *root, worktree.path.clone()))
            };

            if let Some(old) = moved {
                self.unwatch(&old);
                self.watch_off_runtime(
                    worktree.path.clone(),
                    RecursiveMode::Recursive,
                    Some(existing.clone()),
                )
                .await;
                existing.touch();
            }

            return;
        }

        let sync = WorktreeSync::new(target, link.project_id, worktree.path.clone());
        self.worktrees.lock().unwrap().insert(target, sync.clone());
        self.watch_off_runtime(
            worktree.path.clone(),
            RecursiveMode::Recursive,
            Some(sync.clone()),
        )
        .await;
        tokio::spawn(sync.run(self.api.clone(), self.device));
    }
}

struct Unregister(Arc<Engine>);

impl Drop for Unregister {
    fn drop(&mut self) {
        let mut running = running().lock().unwrap();

        if running
            .as_ref()
            .is_some_and(|engine| Arc::ptr_eq(engine, &self.0))
        {
            *running = None;
        }
    }
}

/// What the server is told about a worktree.
pub fn body(worktree: &Worktree) -> WorktreeBody {
    WorktreeBody {
        path: worktree.path.to_string_lossy().into_owned(),
        branch: worktree.branch.clone(),
        head: worktree.head.clone(),
        pushed: worktree
            .branch
            .as_deref()
            .is_some_and(|branch| git::pushed(&worktree.path, branch)),
    }
}

/// `body`, off the runtime (it asks git whether the branch was pushed).
async fn body_off_runtime(worktree: &Worktree) -> Result<WorktreeBody, String> {
    let worktree = worktree.clone();

    off_runtime(move || body(&worktree)).await
}

/// The server's task already says what the worktree is (no need to tell it again).
fn unchanged(task: &WorktreeTask, worktree: &Worktree) -> bool {
    task.branch == worktree.branch
        && task
            .path
            .as_deref()
            .is_some_and(|path| settings::same_path(Path::new(path), &worktree.path))
}

fn now_seconds() -> u64 {
    SystemTime::now()
        .duration_since(UNIX_EPOCH)
        .map_or(0, |time| time.as_secs())
}

/// The linked repository and worktree a folder is in, with the task its worktree has (WT-005).
#[derive(Debug)]
pub struct Here {
    pub link: Link,
    pub worktree: Worktree,
}

/// Find the link and worktree for a folder.
pub fn here(dir: &Path) -> Result<Here, String> {
    let common = git::common_dir(dir)?;
    let top = git::toplevel(dir)?;
    let link = Links::load()
        .find(&common)
        .cloned()
        .ok_or("This repository isn't linked to OneDrop. Run `onedrop link` in it first.")?;
    let worktree = git::worktrees(&common)?
        .into_iter()
        .find(|worktree| settings::same_path(&worktree.path, &top))
        .ok_or("This folder isn't one of the repository's worktrees.")?;

    Ok(Here { link, worktree })
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::sync::FileInfo;

    fn info(hash: &str) -> FileInfo {
        FileInfo {
            size: 1,
            mtime: 0,
            hash: hash.into(),
            mode: 0o644,
            link: None,
        }
    }

    #[test]
    fn after_a_plan_the_copy_holds_the_worktree() {
        let local: Manifest = [
            ("a".to_string(), info("1")),
            ("moved".to_string(), info("2")),
        ]
        .into();
        let mut remote: Manifest = [
            ("a".to_string(), info("0")),
            ("old".to_string(), info("2")),
            ("gone".to_string(), info("3")),
        ]
        .into();
        let plan = sync::diff(&local, &remote);

        apply(&mut remote, &plan, &local);

        assert_eq!(remote, local);
        assert!(sync::diff(&local, &remote).is_empty());
    }

    #[test]
    fn changes_wait_while_a_copy_sleeps() {
        let worktree = WorktreeSync::new(Target::Task(1), 2, PathBuf::from("/nowhere"));
        *worktree.dirty.lock().unwrap() = false;

        worktree.touch();
        worktree.touch();

        assert!(worktree.is_dirty());
    }

    /// LOCAL-004: the daemon serves local stacks' addresses on the runtime the sync runs on, so reading and hashing a
    /// big worktree must never hold up the runtime's other tasks.
    #[test]
    fn scanning_a_big_worktree_leaves_the_runtime_free() {
        let folder = git::testing::repository();
        let root = folder.path().join("app");
        let contents = vec![7u8; 256 * 1024];
        for index in 0..160 {
            std::fs::write(root.join(format!("file{index}.bin")), &contents).unwrap();
        }

        // One worker thread, as a busy runtime has none to spare.
        let runtime = tokio::runtime::Builder::new_current_thread()
            .enable_all()
            .build()
            .unwrap();

        let (longest_gap, scanned, took) = runtime.block_on(async move {
            let started = std::time::Instant::now();
            let scanning = tokio::spawn(async move {
                let mut cache = HashCache::default();
                scan(root, &mut cache).await.unwrap()
            });
            let mut longest_gap = Duration::ZERO;
            let mut last = std::time::Instant::now();

            while !scanning.is_finished() {
                tokio::time::sleep(Duration::from_millis(5)).await;
                longest_gap = longest_gap.max(last.elapsed());
                last = std::time::Instant::now();
            }

            (longest_gap, scanning.await.unwrap(), started.elapsed())
        });

        assert_eq!(scanned.1.len(), 162);
        assert!(
            longest_gap < Duration::from_millis(150),
            "another task waited {longest_gap:?} while the scan took {took:?}"
        );
    }

    #[test]
    fn here_finds_the_linked_worktree_a_folder_is_in() {
        crate::settings::tests::with_config(|_| {
            let folder = git::testing::repository();
            let root = folder.path().join("app");
            let worktree_dir = folder.path().join("feature");
            git::testing::run(
                &root,
                &[
                    "worktree",
                    "add",
                    "-q",
                    "-b",
                    "feature",
                    worktree_dir.to_str().unwrap(),
                ],
            );
            std::fs::create_dir_all(worktree_dir.join("src")).unwrap();

            assert!(here(&worktree_dir).unwrap_err().contains("isn't linked"));

            let mut links = Links::default();
            links.put(Link {
                repo: git::common_dir(&root).unwrap(),
                root: root.clone(),
                server: "https://onedrop.io".into(),
                project_id: 7,
                project_name: "App".into(),
                project_slug: "app".into(),
                organization: "acme".into(),
                runs_on: Default::default(),
                local_only: false,
                main_checkout: false,
                project_url: None,
                main_url: None,
            });
            links.save().unwrap();

            let found = here(&worktree_dir.join("src")).unwrap();
            assert_eq!(found.link.project_id, 7);
            assert_eq!(found.worktree.key(), "feature");
            assert_eq!(found.worktree.branch.as_deref(), Some("feature"));
            assert!(!body(&found.worktree).pushed);
        });
    }
}
