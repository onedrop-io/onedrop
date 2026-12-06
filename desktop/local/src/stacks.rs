//! Local stacks (LOCAL-001..005): every worktree of a registered repository gets a sandbox container of
//! its own, running the app's whole stack (`.onedrop/dev`, with Docker inside for its Compose services), its folder
//! mounted at `/workspace`, at `http://<worktree>.<repository>.localhost:<port>`. Each container has its own network,
//! so every copy's services keep their usual ports. Nothing here talks to OneDrop.

use crate::{config, copy, docker, git};
use serde::{Deserialize, Serialize};
use std::collections::BTreeMap;
use std::fs::{File, OpenOptions};
use std::path::{Path, PathBuf};
use std::time::Duration;

/// Every stack's label, so they can be found (and told apart from OneDrop's own sandboxes).
pub const LABEL: &str = "onedrop.local";
const REPOSITORY_LABEL: &str = "onedrop.local.repository";
const WORKTREE_LABEL: &str = "onedrop.local.worktree";
const PATH_LABEL: &str = "onedrop.local.path";

/// The port the addresses are served on, unless set: not OneDrop's own (WT-007's 7300), so both can run.
pub const DEFAULT_PORT: u16 = 7400;

/// The port the app listens on inside its container (`$PORT`).
pub const APP_PORT: u16 = 8000;

/// The sandbox's own proxy in front of the app (`host-proxy.mjs`), which addresses go through, as OneDrop's
/// previews do: it sends `.onedrop/routes.json`'s path prefixes (`/api` → 8080) to the app's other servers, and shows
/// its own starting page while the app isn't listening.
pub const PROXY_PORT: u16 = 8081;

/// A stack is awake this long after it was last used (a request to its address, a change to a file git tracks in its
/// worktree) or held (`exec`, `shell`), then frozen (memory kept, unfrozen in a moment): OneDrop's own rule (SBX-007,
/// `Sandbox::USE_SECONDS`), since waking costs nothing noticeable (LOCAL-005)…
pub const AWAKE_SECONDS: u64 = 30;
/// …and stopped (memory freed, files and data kept) this long after that, since a frozen stack still holds its memory.
pub const STOP_AFTER_SECONDS: u64 = 10 * 60;

/// `stacks.json` in the OneDrop folder: the repositories whose worktrees get addresses, and the settings.
#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct Registry {
    #[serde(default = "default_port")]
    pub port: u16,
    /// The sandbox image, when not OneDrop's.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub image: Option<String>,
    #[serde(default)]
    pub repositories: Vec<Repository>,
}

fn default_port() -> u16 {
    DEFAULT_PORT
}

impl Default for Registry {
    fn default() -> Self {
        Self {
            port: DEFAULT_PORT,
            image: None,
            repositories: vec![],
        }
    }
}

/// A registered repository.
#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct Repository {
    /// Its name in addresses: `<worktree>.<slug>.localhost`.
    pub slug: String,
    /// Its main checkout.
    pub path: PathBuf,
}

impl Registry {
    fn file() -> PathBuf {
        config::dir().join("stacks.json")
    }

    pub fn load() -> Self {
        std::fs::read(Self::file())
            .ok()
            .and_then(|bytes| serde_json::from_slice(&bytes).ok())
            .unwrap_or_default()
    }

    pub fn save(&self) -> Result<(), String> {
        let file = Self::file();
        std::fs::create_dir_all(config::dir()).map_err(|error| error.to_string())?;
        let json = serde_json::to_vec_pretty(self).map_err(|error| error.to_string())?;
        let temporary = file.with_extension("json.tmp");
        std::fs::write(&temporary, json).map_err(|error| error.to_string())?;
        std::fs::rename(&temporary, &file).map_err(|error| error.to_string())
    }

    pub fn image(&self) -> String {
        self.image
            .clone()
            .unwrap_or_else(|| docker::DEFAULT_IMAGE.to_string())
    }

    /// The repository with this main checkout, added (named after its folder, made unique) when it isn't yet.
    pub fn register(&mut self, main: &Path) -> Repository {
        if let Some(found) = self
            .repositories
            .iter()
            .find(|repository| config::same_path(&repository.path, main))
        {
            return found.clone();
        }

        let base = label(
            &main
                .file_name()
                .map(|name| name.to_string_lossy().into_owned())
                .unwrap_or_default(),
            40,
        );
        let mut slug = base.clone();
        let mut n = 2;

        while self.repositories.iter().any(|other| other.slug == slug) {
            slug = format!("{base}-{n}");
            n += 1;
        }

        let repository = Repository {
            slug,
            path: main.to_path_buf(),
        };
        self.repositories.push(repository.clone());

        repository
    }

    pub fn find(&self, slug: &str) -> Option<&Repository> {
        self.repositories
            .iter()
            .find(|repository| repository.slug == slug)
    }

    /// The registered repository a folder is in (any of its worktrees).
    pub fn containing(&self, dir: &Path) -> Option<&Repository> {
        let main = main_checkout(dir).ok()?;

        self.repositories
            .iter()
            .find(|repository| config::same_path(&repository.path, &main))
    }
}

/// Lowercase letters, digits and dashes, at most `max` long, never empty: a hostname's label.
pub fn label(text: &str, max: usize) -> String {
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

/// The main checkout of the repository a folder is in.
pub fn main_checkout(dir: &Path) -> Result<PathBuf, String> {
    let common = git::common_dir(dir)?;
    let worktrees = git::worktrees(&common)?;

    worktrees
        .into_iter()
        .find(|worktree| worktree.is_main())
        .map(|worktree| worktree.path)
        .ok_or_else(|| format!("{} has no main checkout.", dir.display()))
}

/// A worktree's stack: where it lives and what it's called.
#[derive(Debug, Clone, PartialEq, Serialize)]
pub struct Stack {
    pub repository: String,
    /// The worktree's label in its address ("main" for the main checkout).
    pub worktree: String,
    pub path: PathBuf,
    pub main: bool,
    pub branch: Option<String>,
    /// Its container (and, with `-docker`, its Docker data's volume).
    pub container: String,
}

impl Stack {
    pub fn new(repository: &Repository, worktree: &git::Worktree) -> Self {
        let label = worktree_label(worktree);

        Self {
            repository: repository.slug.clone(),
            container: container_name(&repository.slug, &label),
            worktree: label,
            path: worktree.path.clone(),
            main: worktree.is_main(),
            branch: worktree.branch.clone(),
        }
    }

    pub fn volume(&self) -> String {
        format!("{}-docker", self.container)
    }

    pub fn address(&self, port: u16) -> String {
        address(&self.worktree, &self.repository, port)
    }
}

/// The worktree's label in its address: "main", else its key (git's own id for it, which a branch switch keeps).
pub fn worktree_label(worktree: &git::Worktree) -> String {
    if worktree.is_main() {
        "main".into()
    } else {
        label(&worktree.key(), 50)
    }
}

pub fn container_name(repository: &str, worktree: &str) -> String {
    let name = format!("{}{repository}-{worktree}", docker::LOCAL_PREFIX);

    name.chars().take(120).collect()
}

/// A stack's address.
pub fn address(worktree: &str, repository: &str, port: u16) -> String {
    format!("http://{worktree}.{repository}.localhost:{port}")
}

/// What a Host header names: (repository, worktree), the main checkout for `<repository>.localhost`.
pub fn from_host(host: &str) -> Option<(String, String)> {
    let host = host.split(':').next()?.to_ascii_lowercase();
    let rest = host.strip_suffix(".localhost")?;
    let labels: Vec<&str> = rest.split('.').collect();

    match labels.as_slice() {
        [repository] => Some((repository.to_string(), "main".into())),
        [worktree, repository] => Some((repository.to_string(), worktree.to_string())),
        _ => None,
    }
}

/// Every worktree of a registered repository, with its stack.
pub fn stacks(repository: &Repository) -> Result<Vec<Stack>, String> {
    let common = git::common_dir(&repository.path)?;

    Ok(git::worktrees(&common)?
        .iter()
        .map(|worktree| Stack::new(repository, worktree))
        .collect())
}

/// The stack of the worktree a folder is in.
pub fn current(registry: &Registry, dir: &Path) -> Result<Stack, String> {
    let repository = registry.containing(dir).ok_or_else(|| {
        "This repository isn't set up for local addresses yet: run `onedrop up`.".to_string()
    })?;
    let top = git::toplevel(dir)?;

    stacks(repository)?
        .into_iter()
        .find(|stack| config::same_path(&stack.path, &top))
        .ok_or_else(|| format!("{} isn't one of the repository's worktrees.", top.display()))
}

/// The stack a Host header names, if its repository is registered and the worktree exists.
pub fn for_host(registry: &Registry, host: &str) -> Result<Stack, Missing> {
    let (repository, worktree) = from_host(host).ok_or(Missing::NotLocal)?;
    let found = registry
        .find(&repository)
        .ok_or_else(|| Missing::Repository(repository.clone()))?;

    stacks(found)
        .map_err(|_| Missing::Repository(repository.clone()))?
        .into_iter()
        .find(|stack| stack.worktree == worktree)
        .ok_or(Missing::Worktree(repository, worktree))
}

/// Why an address names no stack.
#[derive(Debug, PartialEq)]
pub enum Missing {
    NotLocal,
    Repository(String),
    Worktree(String, String),
}

/// A stack container's state, as Docker says it ("running", "paused", "exited", "created"…), or none.
pub async fn state(container: &str) -> Result<Option<String>, String> {
    docker::check_name(container)?;
    let output = docker::quick(&["inspect", "--format", "{{.State.Status}}", container]).await?;

    if output.ok() {
        Ok(Some(output.stdout.trim().to_string()))
    } else if output.stderr.to_ascii_lowercase().contains("no such") {
        Ok(None)
    } else {
        Err(output.error())
    }
}

/// A stack container Docker knows, from `docker ps`.
#[derive(Debug, Clone, PartialEq, Serialize)]
pub struct Listed {
    pub container: String,
    pub state: String,
    pub repository: String,
    pub worktree: String,
    pub path: PathBuf,
}

/// Every stack container on this computer.
pub async fn listed() -> Result<Vec<Listed>, String> {
    let format = format!(
        "{{{{.Names}}}}\t{{{{.State}}}}\t{{{{.Label \"{REPOSITORY_LABEL}\"}}}}\t{{{{.Label \"{WORKTREE_LABEL}\"}}}}\t{{{{.Label \"{PATH_LABEL}\"}}}}"
    );
    let output = docker::quick(&[
        "ps",
        "--all",
        "--filter",
        &format!("label={LABEL}=1"),
        "--format",
        &format,
    ])
    .await?;

    if !output.ok() {
        return Err(output.error());
    }

    Ok(parse_listed(&output.stdout))
}

pub fn parse_listed(stdout: &str) -> Vec<Listed> {
    stdout
        .lines()
        .filter_map(|line| {
            let parts: Vec<&str> = line.split('\t').collect();
            let [container, state, repository, worktree, path] = parts.as_slice() else {
                return None;
            };
            docker::check_name(container).ok()?;
            container.strip_prefix(docker::LOCAL_PREFIX)?;

            Some(Listed {
                container: container.to_string(),
                state: state.to_string(),
                repository: repository.to_string(),
                worktree: worktree.to_string(),
                path: PathBuf::from(path),
            })
        })
        .collect()
}

/// One stack is made at a time (by `onedrop up` or a visit, in any process): this held means it's ours.
pub struct Making {
    _file: File,
}

/// Wait for the stack's making lock.
pub async fn making(stack: &Stack) -> Result<Making, String> {
    let dir = config::dir().join("stacks");
    std::fs::create_dir_all(&dir).map_err(|error| error.to_string())?;
    let file = OpenOptions::new()
        .create(true)
        .truncate(false)
        .write(true)
        .open(dir.join(format!("{}.lock", stack.container)))
        .map_err(|error| error.to_string())?;

    loop {
        if file.try_lock().is_ok() {
            return Ok(Making { _file: file });
        }

        tokio::time::sleep(Duration::from_millis(250)).await;
    }
}

/// Keeps a stack awake while it's held, from any process (`onedrop exec` and `shell`): a shared lock on
/// `stacks/<container>.hold`, let go when dropped or when the process ends.
pub struct Hold {
    _file: File,
}

fn hold_file(container: &str) -> Option<File> {
    let dir = config::dir().join("stacks");
    std::fs::create_dir_all(&dir).ok()?;

    OpenOptions::new()
        .create(true)
        .truncate(false)
        .write(true)
        .open(dir.join(format!("{container}.hold")))
        .ok()
}

/// Hold the stack awake until the result is dropped.
pub fn hold(container: &str) -> Option<Hold> {
    let file = hold_file(container)?;
    file.lock_shared().ok()?;

    Some(Hold { _file: file })
}

/// Whether some process holds the stack awake now.
pub fn held(container: &str) -> bool {
    let Some(file) = hold_file(container) else {
        return false;
    };

    if file.try_lock().is_ok() {
        let _ = file.unlock();
        false
    } else {
        true
    }
}

/// Make sure the stack's container exists and runs: made (copied from the main checkout's for a worktree) when
/// there's none, started or unfrozen when there is. `step` hears what it's doing.
pub async fn up(
    stack: &Stack,
    registry: &Registry,
    step: &(dyn Fn(&str) + Send + Sync),
) -> Result<Vec<String>, String> {
    let _making = making(stack).await?;
    let mut warnings = vec![];

    // Whether its processes start now (a new or stopped container), not carry on (an unfrozen one).
    let fresh = match state(&stack.container).await? {
        Some(before) => {
            let fresh = matches!(before.as_str(), "exited" | "created");

            // Stopped, a main checkout's plain Docker data is made a subvolume once, so worktrees snapshot it.
            if fresh
                && stack.main
                && volume_kind(&stack.volume(), &registry.image()).await == VolumeKind::Btrfs
            {
                step("Preparing its Docker data for instant copies (once)");
                btrfs(&registry.image(), "convert", &[&stack.volume()]).await?;
            }

            docker::wake(&stack.container).await?;
            fresh
        }
        None => {
            if !stack.main {
                warnings = copy_from_main(stack, registry, step).await?;
            }

            step("Starting its container");
            if !has_volume(stack).await {
                let _ = prepare_volume(&stack.volume(), &registry.image()).await;
            }
            create(stack, registry).await?;
            true
        }
    };

    if fresh {
        step("Starting Docker inside it");
    }

    start_app(&stack.container, fresh).await?;

    Ok(warnings)
}

/// Run as root in a stack: when the app's server is the image's placeholder page but the app can start now (`.onedrop/dev`
/// is there, or the image can start it the usual way for its kind, LOCAL-008), restart it so the app starts. `start.sh`
/// only decides when its server exits, so a script that appeared (or was being written) just after the container
/// started would leave the placeholder up for good.
///
/// The shared cache volume's folder is the sandbox user's (an image from before it made the folder leaves a new
/// volume root's). With `fresh` (its processes just started) and an image whose `start.sh` doesn't yet wait for Docker inside before
/// starting the app (no `onedrop-docker-ready`), it waits for Docker here and starts the app again: started first, a
/// script that asks Docker whether it has its images is told no and rebuilds them, which took minutes.
pub const START_APP: &str = r#"chown sandbox:sandbox /home/sandbox/.cache/onedrop 2>/dev/null
for i in $(seq 1 40); do [ -s /tmp/onedrop-server.pid ] && break; sleep 0.25; done
pid=$(cat /tmp/onedrop-server.pid 2>/dev/null) || exit 0
if grep -qa placeholder "/proc/$pid/cmdline" 2>/dev/null && { [ -x /workspace/.onedrop/dev ] \
    || { [ -f /opt/onedrop/app-start.mjs ] && node /opt/onedrop/app-start.mjs plan >/dev/null 2>&1; }; }; then
    /opt/onedrop/restart >/dev/null
elif [ "$1" = fresh ] && [ -x /workspace/.onedrop/dev ] && [ -x /opt/onedrop/dockerd ] \
    && ! grep -q onedrop-docker-ready /opt/onedrop/start.sh; then
    for i in $(seq 1 120); do docker info >/dev/null 2>&1 && break; sleep 0.5; done
    /opt/onedrop/restart >/dev/null
fi
true"#;

/// How the stack starts its app (LOCAL-008): `Some(Ok(how))`, `Some(Err(why not))`, or `None` when its image can't say
/// (one from before `app-start.mjs`, which only runs `.onedrop/dev`).
pub async fn start_plan(stack: &Stack) -> Option<Result<String, String>> {
    let output = docker::exec(
        &stack.container,
        &[
            "node".into(),
            "/opt/onedrop/app-start.mjs".into(),
            "plan".into(),
        ],
        &BTreeMap::new(),
        false,
        None,
        Duration::from_secs(30),
    )
    .await
    .ok()?;
    let said = output.stdout.trim().to_string();

    match output.code {
        0 => Some(Ok(said)),
        3 | 4 => Some(Err(said)),
        _ => None,
    }
}

/// The app's own server, not the placeholder, whenever the worktree has `.onedrop/dev` or an app the image can start.
async fn start_app(container: &str, fresh: bool) -> Result<(), String> {
    let fresh = if fresh { "fresh" } else { "" };
    let output = docker::exec(
        container,
        &[
            "sh".into(),
            "-c".into(),
            START_APP.into(),
            "start-app".into(),
            fresh.into(),
        ],
        &BTreeMap::new(),
        false,
        Some("root"),
        Duration::from_secs(30),
    )
    .await?;

    if output.ok() {
        Ok(())
    } else {
        Err(output.error())
    }
}

/// A new worktree's ignored files and Docker data, from the main checkout's, with the main checkout's stack frozen
/// meanwhile so its databases are copied as they were at one moment.
async fn copy_from_main(
    stack: &Stack,
    registry: &Registry,
    step: &(dyn Fn(&str) + Send + Sync),
) -> Result<Vec<String>, String> {
    let repository = registry
        .find(&stack.repository)
        .ok_or("The repository isn't registered.")?
        .clone();
    let all = stacks(&repository)?;
    let main = all
        .iter()
        .find(|other| other.main)
        .ok_or("The repository has no main checkout.")?
        .clone();
    let others: Vec<PathBuf> = all
        .iter()
        .filter(|other| !other.main)
        .map(|other| other.path.clone())
        .collect();

    let main_state = state(&main.container).await?;
    let frozen = main_state.as_deref() == Some("running");
    let volume = main_state.is_some() && volume_exists(&main.volume()).await?;
    let image = registry.image();
    // Docker's disk can snapshot the main checkout's Docker data in no time (btrfs, its volume a subvolume).
    let snapshot = volume && volume_kind(&main.volume(), &image).await == VolumeKind::Subvolume;

    let list = || {
        let (from, others) = (main.path.clone(), others.clone());
        tokio::task::spawn_blocking(move || copy::ignored(&from, &others))
    };
    // A little before the first pass starts, so nothing it could miss is older.
    let since = std::time::SystemTime::now() - Duration::from_secs(2);
    let paths = list().await.map_err(|error| error.to_string())??;

    // While it still runs, at once (one on this disk, one on Docker's): every ignored file, and (without a snapshot)
    // the bulk of its Docker data. What changes meanwhile is copied again while it's frozen.
    step("Copying the main checkout's ignored files and Docker data");
    let first = {
        let (from, to) = (main.path.clone(), stack.path.clone());
        tokio::task::spawn_blocking(move || copy::clone_into(&from, &to, &paths))
    };
    let bulk = async {
        if volume && !snapshot {
            let _ = copy_volume(&main.volume(), &stack.volume(), &image, Pass::Bulk).await;
        }
    };
    let (first, ()) = tokio::join!(first, bulk);
    let first = first.map_err(|error| error.to_string())?;

    if frozen {
        step("Freezing the main checkout's stack");
        docker::suspend(&main.container).await?;
    }

    let result = async {
        step("Catching up what changed meanwhile");
        let listed = list().await.map_err(|error| error.to_string())??;
        let second = {
            let (from, to, cloned) = (main.path.clone(), stack.path.clone(), first.cloned.clone());
            tokio::task::spawn_blocking(move || copy::catch_up(&from, &to, &cloned, &listed, since))
        };
        let docker = async {
            if !volume {
                Ok(())
            } else if snapshot {
                snapshot_volume(&main.volume(), &stack.volume(), &image).await
            } else {
                copy_volume(&main.volume(), &stack.volume(), &image, Pass::CatchUp).await
            }
        };
        let (second, docker) = tokio::join!(second, docker);
        let second = second.map_err(|error| error.to_string())?;
        docker?;

        let mut warnings = first.failed;
        warnings.extend(second.failed);

        Ok::<_, String>(warnings)
    }
    .await;

    if frozen {
        let _ = docker::wake(&main.container).await;
    }

    result
}

async fn volume_exists(volume: &str) -> Result<bool, String> {
    Ok(docker::quick(&["volume", "inspect", volume]).await?.ok())
}

/// What Docker's disk can do with a stack's Docker data.
#[derive(Debug, Clone, Copy, PartialEq)]
pub enum VolumeKind {
    /// A btrfs subvolume: snapshotted in no time, however big.
    Subvolume,
    /// A plain folder on btrfs: a subvolume once it's made into one (`convert`).
    Btrfs,
    /// Any other disk (Docker Desktop's ext4, Windows): copied.
    Copy,
}

/// The btrfs calls, run as root in a helper container with Docker's volumes folder at /vols (the sandbox image's
/// Python, so nothing is installed): `check`, `create` (an empty volume's folder into a subvolume), `snapshot` and
/// `convert` (a stopped stack's plain folder into a subvolume with the same files).
pub const BTRFS: &str = r#"import ctypes, fcntl, os, struct, subprocess, sys
MAGIC = 0x9123683E
CREATE, SNAPSHOT = 0x5000940E, 0x50009401  # BTRFS_IOC_SUBVOL_CREATE, BTRFS_IOC_SNAP_CREATE

def fstype(path):
    buf = ctypes.create_string_buffer(512)
    if ctypes.CDLL(None, use_errno=True).statfs(path.encode(), buf) != 0:
        return 0
    return struct.unpack_from("q", buf.raw)[0] & 0xFFFFFFFF

def call(request, path, fd=0):
    parent, name = os.path.split(path.rstrip("/"))
    folder = os.open(parent, os.O_RDONLY)
    try:
        # Mutable: Python only passes up to 1 KB of a read-only argument, and this one is 4 KB.
        fcntl.ioctl(folder, request, bytearray(struct.pack("q4088s", fd, name.encode())))
    finally:
        os.close(folder)

def create(path):
    st = os.stat(path)
    os.rmdir(path)
    try:
        call(CREATE, path)
    except OSError:
        os.mkdir(path)  # Never leave a volume without its folder.
        raise
    finally:
        os.chown(path, st.st_uid, st.st_gid)
        os.chmod(path, st.st_mode & 0o7777)

op, *paths = sys.argv[1:]
if op == "check":
    path = paths[0]
    print("copy" if fstype(path) != MAGIC else "subvolume" if os.stat(path).st_ino == 256 else "btrfs")
elif op == "create":
    create(paths[0])
elif op == "snapshot":
    source, target = paths
    os.rmdir(target)
    fd = os.open(source, os.O_RDONLY)
    try:
        call(SNAPSHOT, target, fd)
    except OSError:
        os.mkdir(target)
        raise
elif op == "convert":
    path = paths[0]
    new, old = path + ".subvolume", path + ".plain"
    subprocess.run(["rm", "-rf", new, old], check=True)
    os.mkdir(new)
    create(new)
    subprocess.run(["cp", "-a", "--reflink=auto", path + "/.", new + "/"], check=True)
    os.rename(path, old)
    os.rename(new, path)
    subprocess.run(["rm", "-rf", old], check=True)
"#;

/// Where Docker keeps its volumes, on its own machine (the VM's path on a Mac or Windows).
async fn volumes_folder() -> Option<String> {
    let output = docker::quick(&["info", "--format", "{{.DockerRootDir}}"])
        .await
        .ok()?;
    let root = output.stdout.trim();

    (output.ok() && !root.is_empty()).then(|| format!("{root}/volumes"))
}

/// The helper container's arguments for a btrfs call on volumes (by name).
pub fn btrfs_args(folder: &str, image: &str, op: &str, volumes: &[&str]) -> Vec<String> {
    let mut args = docker::strings(&[
        "run",
        "--rm",
        "--privileged",
        "--user",
        "root",
        "--entrypoint",
        "python3",
        "--mount",
        &mount(&[("type", "bind"), ("source", folder), ("target", "/vols")]),
        "--label",
        &format!("{LABEL}.copy=1"),
        image,
        "-c",
        BTRFS,
        op,
    ]);
    args.extend(volumes.iter().map(|volume| format!("/vols/{volume}/_data")));

    args
}

async fn btrfs(image: &str, op: &str, volumes: &[&str]) -> Result<String, String> {
    let folder = volumes_folder()
        .await
        .ok_or("Docker didn't say where its volumes are.")?;
    let args = btrfs_args(&folder, image, op, volumes);
    let output = docker::run(&args, &BTreeMap::new(), Duration::from_secs(3600)).await?;

    if output.ok() {
        Ok(output.stdout.trim().to_string())
    } else {
        Err(output.error())
    }
}

/// What Docker's disk can do with this volume (copied, when it can't tell).
pub async fn volume_kind(volume: &str, image: &str) -> VolumeKind {
    match btrfs(image, "check", &[volume]).await.as_deref() {
        Ok("subvolume") => VolumeKind::Subvolume,
        Ok("btrfs") => VolumeKind::Btrfs,
        _ => VolumeKind::Copy,
    }
}

/// A new stack's Docker data volume, made a subvolume where Docker's disk is btrfs (so worktrees snapshot it).
async fn prepare_volume(volume: &str, image: &str) -> Result<(), String> {
    if volume_exists(volume).await? {
        return Ok(());
    }

    let output =
        docker::quick(&["volume", "create", "--label", &format!("{LABEL}=1"), volume]).await?;

    if !output.ok() {
        return Err(output.error());
    }

    if volume_kind(volume, image).await == VolumeKind::Btrfs {
        // A plain folder still works, only copied instead of snapshotted.
        let _ = btrfs(image, "create", &[volume]).await;
    }

    Ok(())
}

/// Whether the stack's Docker data volume is there already (a worktree's, snapshotted or copied from the main checkout's).
async fn has_volume(stack: &Stack) -> bool {
    volume_exists(&stack.volume()).await.unwrap_or(false)
}

/// The main checkout's Docker data into the new worktree's, as a snapshot.
async fn snapshot_volume(from: &str, to: &str, image: &str) -> Result<(), String> {
    // An empty plain folder, which the snapshot takes the place of.
    let output = docker::quick(&["volume", "create", "--label", &format!("{LABEL}=1"), to]).await?;

    if !output.ok() {
        return Err(output.error());
    }

    btrfs(image, "snapshot", &[from, to]).await.map(|_| ())
}

/// The two passes of copying a Docker volume.
#[derive(Clone, Copy, PartialEq, Debug)]
pub enum Pass {
    /// Everything, as root keeping owners and extended attributes (overlay's), reflinked where Docker's disk can.
    Bulk,
    /// Only what changed since (by size and time), and what's gone removed: seconds, while the source is frozen.
    CatchUp,
}

/// The helper container's arguments for a pass of copying volume `from` into `to`.
pub fn copy_volume_args(from: &str, to: &str, image: &str, pass: Pass) -> Vec<String> {
    let (program, args): (&str, &[&str]) = match pass {
        Pass::Bulk => ("cp", &["-a", "--reflink=auto", "/from/.", "/to/"]),
        Pass::CatchUp => ("rsync", &["-a", "--delete", "/from/", "/to/"]),
    };
    let mut command = docker::strings(&[
        "run",
        "--rm",
        "--user",
        "root",
        "--entrypoint",
        program,
        "--mount",
        &format!("type=volume,source={from},target=/from,readonly"),
        "--mount",
        &format!("type=volume,source={to},target=/to"),
        "--label",
        &format!("{LABEL}.copy=1"),
        image,
    ]);
    command.extend(docker::strings(args));

    command
}

async fn copy_volume(from: &str, to: &str, image: &str, pass: Pass) -> Result<(), String> {
    let args = copy_volume_args(from, to, image, pass);
    let output = docker::run(&args, &BTreeMap::new(), Duration::from_secs(3600)).await?;

    // rsync's 24: files that vanished while it looked, which a frozen stack's are not.
    if output.ok() || (pass == Pass::CatchUp && output.code == 24) {
        Ok(())
    } else {
        Err(output.error())
    }
}

/// A `--mount` value with each field quoted when it needs to be (paths with commas or quotes).
fn mount(fields: &[(&str, &str)]) -> String {
    fields
        .iter()
        .map(|(key, value)| {
            let field = if value.is_empty() {
                key.to_string()
            } else {
                format!("{key}={value}")
            };

            if field.contains([',', '"']) {
                format!("\"{}\"", field.replace('"', "\"\""))
            } else {
                field
            }
        })
        .collect::<Vec<_>>()
        .join(",")
}

/// The volume every stack shares at `CACHE_MOUNT`: tools and languages' packages, never an app's own data.
pub const CACHE_VOLUME: &str = "onedrop-local-cache";
pub const CACHE_MOUNT: &str = "/home/sandbox/.cache/onedrop";

/// `docker run`'s arguments for a stack: the worktree at /workspace (and the repository's git folder at its own
/// path, so git works in a worktree), Docker inside on a volume of its own, the app's port published on 127.0.0.1.
pub fn run_args(
    stack: &Stack,
    common: &Path,
    image: &str,
    inside: docker::DockerInside,
) -> Vec<String> {
    let path = stack.path.to_string_lossy();
    let common = common.to_string_lossy();
    let mut args = docker::strings(&["run", "--detach", "--name", &stack.container, "--init"]);

    for (key, value) in [
        (LABEL, "1"),
        (REPOSITORY_LABEL, stack.repository.as_str()),
        (WORKTREE_LABEL, stack.worktree.as_str()),
        (PATH_LABEL, &path),
    ] {
        args.extend(["--label".to_string(), format!("{key}={value}")]);
    }

    match inside {
        docker::DockerInside::Sysbox => args.extend(docker::strings(&["--runtime", "sysbox-runc"])),
        docker::DockerInside::Privileged => args.push("--privileged".into()),
    }

    args.extend([
        "--mount".to_string(),
        mount(&[
            ("type", "volume"),
            ("source", &stack.volume()),
            ("target", docker::DOCKER_MOUNT),
        ]),
        "--mount".to_string(),
        mount(&[
            ("type", "bind"),
            ("source", &path),
            ("target", "/workspace"),
        ]),
        // Every stack shares the tools that install on first use and languages' packages (Ruby, Rust, Go, Java…), so
        // a new worktree doesn't download them again (LOCAL-008).
        "--mount".to_string(),
        mount(&[
            ("type", "volume"),
            ("source", CACHE_VOLUME),
            ("target", CACHE_MOUNT),
        ]),
    ]);

    if !stack.main {
        args.extend([
            "--mount".to_string(),
            mount(&[("type", "bind"), ("source", &common), ("target", &common)]),
        ]);
    }

    args.extend(docker::strings(&[
        "--publish",
        &format!("127.0.0.1::{APP_PORT}"),
        "--publish",
        &format!("127.0.0.1::{PROXY_PORT}"),
        "--env",
        &format!("PROXY_PORT={PROXY_PORT}"),
        "--add-host",
        "host.docker.internal:host-gateway",
        "--env",
        &format!("PORT={APP_PORT}"),
        "--env",
        "ONEDROP_DOCKER=1",
        "--env",
        "ONEDROP_LOCAL=1",
        // The folder's owner here may not be the container's user.
        "--env",
        "GIT_CONFIG_COUNT=1",
        "--env",
        "GIT_CONFIG_KEY_0=safe.directory",
        "--env",
        "GIT_CONFIG_VALUE_0=*",
        image,
    ]));

    args
}

async fn create(stack: &Stack, registry: &Registry) -> Result<(), String> {
    let common = git::common_dir(&stack.path)?;
    let inside = docker::docker_inside().await;
    let args = run_args(stack, &common, &registry.image(), inside);
    // Downloading the image on first use can take a while.
    let output = docker::run(&args, &BTreeMap::new(), Duration::from_secs(1800)).await?;

    if output.ok() {
        Ok(())
    } else {
        Err(output.error())
    }
}

/// Remove a stack: its container and its Docker data. The worktree's files stay.
pub async fn remove(container: &str) -> Result<(), String> {
    docker::destroy(container).await?;
    let volume = format!("{container}-docker");
    // A big app's Docker data (gigabytes, hundreds of thousands of files) takes a while to delete.
    let output = docker::run(
        &docker::strings(&["volume", "rm", "--force", &volume]),
        &BTreeMap::new(),
        Duration::from_secs(600),
    )
    .await?;

    if output.ok() {
        Ok(())
    } else {
        Err(output.error())
    }
}

/// Where a stack's app is reached on this computer: its proxy, or (a stack made before the proxy was published) the
/// app itself.
pub async fn app_port(container: &str) -> Result<u16, String> {
    match docker::published_port(container, PROXY_PORT).await {
        Ok(port) => Ok(port),
        Err(_) => docker::published_port(container, APP_PORT).await,
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::git::testing::{repository, run};

    #[test]
    fn addresses_name_the_worktree_and_repository() {
        assert_eq!(
            address("fix-shares", "zap", 7400),
            "http://fix-shares.zap.localhost:7400"
        );
        assert_eq!(
            from_host("fix-shares.zap.localhost:7400"),
            Some(("zap".into(), "fix-shares".into()))
        );
        assert_eq!(
            from_host("ZAP.localhost"),
            Some(("zap".into(), "main".into()))
        );
        assert_eq!(from_host("a.b.zap.localhost"), None);
        assert_eq!(from_host("fix.zap.example.com"), None);
        assert_eq!(label("Fix shares!", 30), "fix-shares");
        assert_eq!(label("___", 30), "app");
        assert_eq!(container_name("zap", "main"), "onedrop-local-zap-main");
        assert!(docker::check_name(&container_name("zap", "main")).is_ok());
    }

    #[test]
    fn repositories_get_unique_names() {
        let mut registry = Registry::default();
        let a = registry.register(Path::new("/code/App"));
        let b = registry.register(Path::new("/other/app"));
        let again = registry.register(Path::new("/code/App"));

        assert_eq!(a.slug, "app");
        assert_eq!(b.slug, "app-2");
        assert_eq!(again, a);
        assert_eq!(registry.repositories.len(), 2);
    }

    #[test]
    fn the_registry_is_kept_in_the_onedrop_folder() {
        config::tests::with_config(|dir| {
            assert_eq!(Registry::load(), Registry::default());

            let mut registry = Registry::default();
            registry.register(Path::new("/code/app"));
            registry.save().unwrap();

            assert!(dir.join("stacks.json").exists());
            assert_eq!(Registry::load(), registry);
        });
    }

    #[test]
    fn every_worktree_has_a_stack_found_by_its_address() {
        let folder = repository();
        let main = folder.path().join("app");
        let fix = folder.path().join("fix");
        run(
            &main,
            &["worktree", "add", "-q", fix.to_str().unwrap(), "-b", "fix"],
        );

        let mut registry = Registry::default();
        let repository = registry.register(&main_checkout(&fix).unwrap());
        let all = stacks(&repository).unwrap();

        assert_eq!(all.len(), 2);
        assert_eq!(all[0].worktree, "main");
        assert!(all[0].main);
        assert_eq!(all[1].worktree, "fix");
        assert_eq!(all[1].container, "onedrop-local-app-fix");
        assert_eq!(all[1].volume(), "onedrop-local-app-fix-docker");

        assert_eq!(current(&registry, &fix.join(".")).unwrap().worktree, "fix");
        assert_eq!(
            for_host(&registry, "app.localhost:7400").unwrap().path,
            all[0].path
        );
        assert_eq!(
            for_host(&registry, "fix.app.localhost").unwrap().worktree,
            "fix"
        );
        assert_eq!(
            for_host(&registry, "nope.app.localhost"),
            Err(Missing::Worktree("app".into(), "nope".into()))
        );
        assert_eq!(
            for_host(&registry, "x.other.localhost"),
            Err(Missing::Repository("other".into()))
        );
    }

    #[test]
    fn a_stack_runs_its_worktree_with_docker_inside() {
        let stack = Stack {
            repository: "zap".into(),
            worktree: "fix".into(),
            path: PathBuf::from("/code/zap,wt/fix"),
            main: false,
            branch: Some("fix".into()),
            container: "onedrop-local-zap-fix".into(),
        };
        let args = run_args(
            &stack,
            Path::new("/code/zap/.git"),
            "img",
            docker::DockerInside::Privileged,
        )
        .join(" ");

        assert!(args.starts_with("run --detach --name onedrop-local-zap-fix --init"));
        assert!(args.contains("--label onedrop.local=1"));
        assert!(args.contains("--label onedrop.local.path=/code/zap,wt/fix"));
        assert!(args.contains("--privileged"));
        assert!(args.contains(
            "--mount type=volume,source=onedrop-local-zap-fix-docker,target=/var/lib/docker"
        ));
        assert!(args.contains("--mount type=bind,\"source=/code/zap,wt/fix\",target=/workspace"));
        assert!(args.contains("--mount type=bind,source=/code/zap/.git,target=/code/zap/.git"));
        assert!(args.contains(
            "--mount type=volume,source=onedrop-local-cache,target=/home/sandbox/.cache/onedrop"
        ));
        assert!(args.contains("--publish 127.0.0.1::8000"));
        assert!(args.contains("--publish 127.0.0.1::8081 --env PROXY_PORT=8081"));
        assert!(args.ends_with(" img"));
        assert!(!args.contains("onedrop.device"));
    }

    #[test]
    fn btrfs_calls_run_in_a_helper_with_dockers_volumes() {
        let args = btrfs_args(
            "/var/lib/docker/volumes",
            "img",
            "snapshot",
            &["a-docker", "b-docker"],
        );
        let joined = args.join(" ");

        assert!(joined.contains("--privileged --user root --entrypoint python3"));
        assert!(joined.contains("--mount type=bind,source=/var/lib/docker/volumes,target=/vols"));
        assert_eq!(
            &args[args.len() - 3..],
            ["snapshot", "/vols/a-docker/_data", "/vols/b-docker/_data"]
        );
    }

    #[test]
    fn docker_data_is_copied_then_caught_up() {
        let bulk = copy_volume_args("a-docker", "b-docker", "img", Pass::Bulk).join(" ");
        assert!(bulk
            .contains("--entrypoint cp --mount type=volume,source=a-docker,target=/from,readonly"));
        assert!(bulk.ends_with("img -a --reflink=auto /from/. /to/"));

        let catch_up = copy_volume_args("a-docker", "b-docker", "img", Pass::CatchUp).join(" ");
        assert!(catch_up.contains("--entrypoint rsync"));
        assert!(catch_up.ends_with("img -a --delete /from/ /to/"));
    }

    #[test]
    fn docker_ps_lists_only_stacks() {
        let listed = parse_listed(
            "onedrop-local-zap-main\trunning\tzap\tmain\t/code/zap\nonedrop-project-1-a\trunning\t\t\t\nbad\n",
        );

        assert_eq!(listed.len(), 1);
        assert_eq!(listed[0].worktree, "main");
        assert_eq!(listed[0].path, PathBuf::from("/code/zap"));
    }

    #[test]
    fn a_hold_is_seen_from_anywhere_until_it_is_let_go() {
        crate::config::tests::with_config(|_| {
            let container = "onedrop-local-zap-fix";
            assert!(!held(container));

            let first = hold(container).unwrap();
            let second = hold(container).unwrap();
            assert!(held(container));

            drop(first);
            assert!(held(container));
            drop(second);
            assert!(!held(container));
        });
    }
}
