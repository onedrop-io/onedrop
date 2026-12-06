//! The `onedrop` commands (WT-001, WT-005, WT-007, WT-008).

use crate::ui::{self, Spinner};
use crate::{agents, daemon, prompt};
use onedrop_core::api::{Api, Target, WorktreeTask};
use onedrop_core::engine::{self, Here};
use onedrop_core::exec::{self, Control};
use onedrop_core::linking::{self, Request};
use onedrop_core::mcp::{self, ToolResult, Tools};
use onedrop_core::settings::{Link, Links, Local, RunsOn};
use onedrop_core::{local, runner, session, sign_in, tunnel};
use serde_json::json;
use std::io::IsTerminal;
use std::path::PathBuf;
use std::time::Duration;

/// The hosted install.
pub const DEFAULT_SERVER: &str = "https://onedrop.io";

/// The signed-in server.
pub fn api() -> Result<Api, String> {
    let session =
        session::load().ok_or("You're not signed in on this computer. Run `onedrop login`.")?;

    Ok(Api::new(&session))
}

/// Whether the current folder is in a repository linked to OneDrop. The commands act on OneDrop's copies there, and on
/// this computer's Docker (`local`) everywhere else.
pub fn linked() -> bool {
    cwd().is_ok_and(|dir| engine::here(&dir).is_ok())
}

/// `up`, `down` and `stop` in a linked repository.
pub const RUNS_ON_ONEDROP: &str = "This repository is linked to OneDrop, which starts, sleeps and removes its \
    worktrees' copies itself: `onedrop url` gives this worktree's address. (`onedrop unlink` runs it in this \
    computer's Docker instead.)";

fn cwd() -> Result<PathBuf, String> {
    std::env::current_dir().map_err(|error| error.to_string())
}

pub async fn login(device: bool, server: Option<String>) -> Result<(), String> {
    let server = sign_in::normalize_server(server.as_deref().unwrap_or(DEFAULT_SERVER))?;

    let token = if device {
        let code = sign_in::device_code(&server).await?;
        eprintln!("{}\n", ui::brand());
        ui::note(format!(
            "Open {} in any browser and enter this code:",
            ui::link(&code.verification_uri)
        ));
        eprintln!("\n    {}\n", ui::bold(ui::blue(&code.user_code)));

        let waiting = Spinner::start("Waiting for you to allow this computer…");
        let token = sign_in::device_token(&server, &code).await;
        waiting.clear();

        token?
    } else {
        eprintln!("{}\n", ui::brand());
        let spinner: std::sync::Arc<std::sync::Mutex<Option<Spinner>>> = Default::default();
        let started = spinner.clone();
        let grant = sign_in::browser(&server, move |page| {
            ui::note(format!(
                "Opening your browser to sign in. If it doesn't open, go to {}",
                ui::link(page)
            ));
            let _ = open_in_browser(page);
            if let Ok(mut slot) = started.lock() {
                *slot = Some(Spinner::start("Waiting for you to click Allow…"));
            }

            Ok(())
        })
        .await;

        if let Some(waiting) = spinner.lock().ok().and_then(|mut slot| slot.take()) {
            waiting.clear();
        }

        sign_in::exchange(&server, &grant?).await?
    };

    session::save(&session::Session {
        server: server.clone(),
        token,
    })?;

    let name = match api()?.me().await {
        Ok(me) => format!(" as {}", ui::bold(me.user.name)),
        Err(_) => String::new(),
    };
    ui::ok(format!("Signed in to {}{name}.", ui::link(&server)));
    ui::note("Run `onedrop link` in a repository to give its worktrees their own copies.");

    Ok(())
}

pub fn logout() -> Result<(), String> {
    session::clear()?;
    ui::ok("Signed out on this computer.");

    Ok(())
}

pub struct LinkOptions {
    pub main: bool,
    pub here: bool,
    pub cloud: bool,
    pub local_only: bool,
    pub org: Option<String>,
    pub name: Option<String>,
}

pub async fn link(options: LinkOptions) -> Result<(), String> {
    let api = api()?;
    let request = Request {
        dir: cwd()?,
        organization: options.org,
        runs_on: if options.here || options.local_only {
            Some(RunsOn::Computer)
        } else if options.cloud {
            Some(RunsOn::Cloud)
        } else {
            None
        },
        local_only: options.local_only,
        main_checkout: options.main,
        name: options.name,
    };
    eprintln!("{}\n", ui::brand());
    let link = linking::link(&api, &request, &prompt::Terminal).await?;

    let place = match (link.runs_on, link.local_only) {
        (_, true) => "on this computer only",
        (RunsOn::Computer, false) => "on this computer",
        (RunsOn::Cloud, false) => "in OneDrop's cloud",
    };
    ui::ok(format!(
        "Linked {} to {} {}",
        ui::dim(link.root.display()),
        ui::bold(&link.project_name),
        ui::dim(format!("({place})"))
    ));
    ui::note("Each of its worktrees gets its own copy of the app.");

    // Something has to keep the worktrees in sync: the desktop app, or the daemon.
    match runner::holder() {
        Some((who, _)) if who == "app" => {
            ui::note("The OneDrop app keeps them in sync while it's open.")
        }
        Some(_) => ui::note("`onedrop daemon` keeps them in sync."),
        None => {
            if prompt::confirm(
                "Keep worktrees in sync in the background (starts when you log in)?",
                true,
            ) {
                daemon::install()?;
            } else {
                ui::warn("Run `onedrop daemon` (or open the OneDrop app) to sync them.");
            }
        }
    }

    if prompt::interactive() && !agents::installed() {
        if prompt::confirm(
            "Tell your coding agents (Claude Code, Codex, Cursor) about OneDrop?",
            true,
        ) {
            agents::install(false)?;
        }
    } else if !agents::installed() {
        ui::note("Run `onedrop agents` to tell your coding agents about OneDrop.");
    }

    Ok(())
}

pub async fn unlink(delete_tasks: bool) -> Result<(), String> {
    let link = linking::unlink(&api()?, &cwd()?, delete_tasks).await?;
    ui::ok(format!(
        "{} is no longer linked{}.",
        link.root.display(),
        if delete_tasks {
            ", and its worktrees' tasks were removed"
        } else {
            ""
        }
    ));

    Ok(())
}

/// The worktree the command runs in, its link, and what it syncs to: its task, or Main for a main checkout that Main
/// follows.
pub struct Current {
    pub api: Api,
    pub here: Here,
    pub target: Target,
    /// None for Main.
    pub task: Option<WorktreeTask>,
}

impl Current {
    pub fn link(&self) -> &Link {
        &self.here.link
    }

    /// Its address: OneDrop's, or the local one for a project kept on this computer (WT-007). Main's when the server
    /// gave it.
    pub fn address(&self) -> Option<String> {
        match &self.task {
            Some(task) => address(self.link(), task),
            None => self.link().main_url.clone(),
        }
    }

    /// Its address, or why there's none.
    pub fn address_or_why(&self) -> Result<String, String> {
        self.address().ok_or_else(|| match (&self.task, &self.link().project_url) {
            (None, Some(page)) => format!("Main has no address outside OneDrop. Its preview is on the project's page: {page}"),
            (None, None) => "Main has no address outside OneDrop: open the project there.".into(),
            _ => "This task has no address.".into(),
        })
    }

    /// OneDrop's address (not the local one), for sharing.
    pub fn shared_address(&self) -> Option<String> {
        match &self.task {
            Some(task) => task.url.clone(),
            None => self.link().main_url.clone(),
        }
    }
}

/// A task's address.
pub fn address(link: &Link, task: &WorktreeTask) -> Option<String> {
    if link.local_only {
        return Some(local::address(
            task.branch.as_deref().unwrap_or(&task.title),
            task.id,
            &link.project_slug,
            Local::load().port,
        ));
    }

    task.url.clone()
}

/// Find the worktree of the current folder and its task (telling the server about it if the engine hasn't yet).
pub async fn current() -> Result<Current, String> {
    let here = engine::here(&cwd()?)?;
    let api = api()?;

    if !onedrop_core::ssh_proxy::same_server(&here.link.server, &api.server) {
        return Err(format!(
            "This repository is linked on {}, but this computer is signed in to {}.",
            here.link.server, api.server
        ));
    }

    if here.worktree.is_main() {
        if !here.link.main_checkout {
            return Err("This is the repository's main checkout, which isn't a task. Run this in one of its worktrees (`git worktree add`), or have the project's Main follow it with `onedrop link --main`.".into());
        }

        let target = Target::Main(here.link.project_id);

        return Ok(Current {
            api,
            here,
            target,
            task: None,
        });
    }

    let key = here.worktree.key();
    let tasks = api
        .worktrees(here.link.project_id)
        .await
        .map_err(String::from)?;
    let task = match tasks.into_iter().find(|task| task.key == key) {
        Some(task) => task,
        None => api
            .put_worktree(here.link.project_id, &key, &engine::body(&here.worktree))
            .await
            .map_err(String::from)?,
    };

    Ok(Current {
        api,
        here,
        target: Target::Task(task.id),
        task: Some(task),
    })
}

/// A wake that stays at 202 this many times (the server waits ~50 s each) has failed: Main says no more than that.
const MAIN_WAKES: usize = 6;

/// Wake Main (making it if it has none), saying so while it starts. Returns its address and keeps it in the link.
async fn ready_main(current: &Current, project: u64) -> Result<Option<String>, String> {
    let mut starting: Option<Spinner> = None;

    for _ in 0..MAIN_WAKES {
        let (running, found) = current.api.wake_main(project).await.map_err(String::from)?;
        remember_main_url(current.link(), found.main_url.clone());

        if running {
            if let Some(spinner) = starting {
                spinner.done("Main is awake.");
            }

            return Ok(found.main_url);
        }

        starting.get_or_insert_with(|| Spinner::start("Starting Main…"));
    }

    drop(starting);

    Err(match &current.link().project_url {
        Some(page) => format!("Main didn't start. See the project for why: {page}"),
        None => "Main didn't start. See the project on OneDrop for why.".into(),
    })
}

/// Keep Main's address in the link, for `onedrop url` and the agents' context.
fn remember_main_url(link: &Link, main_url: Option<String>) {
    if main_url.is_none() || link.main_url == main_url {
        return;
    }

    let mut links = Links::load();

    if let Some(mut saved) = links.find(&link.repo).cloned() {
        saved.main_url = main_url;
        links.put(saved);
        let _ = links.save();
    }
}

/// Wake the task's copy, or Main (making it if it has none), saying so while it starts.
async fn ready(current: &Current) -> Result<(), String> {
    let task_id = match current.target {
        Target::Task(task) => task,
        Target::Main(project) => return ready_main(current, project).await.map(|_| ()),
    };
    let mut starting: Option<Spinner> = None;

    loop {
        let (running, task) = current.api.wake(task_id).await.map_err(String::from)?;

        if running {
            if let Some(spinner) = starting {
                spinner.done("This worktree's copy is awake.");
            }

            return Ok(());
        }

        if task.state == "failed" {
            return Err(task
                .error
                .unwrap_or_else(|| "The task's copy couldn't be made.".into()));
        }

        if task.state == "waiting" {
            return Err("The project already runs as many task copies as it may. This worktree gets one when one frees up.".into());
        }

        starting.get_or_insert_with(|| Spinner::start("Starting this worktree's copy…"));
    }
}

/// A tunnel connection to the copy, for `exec`. Sends unsent changes first.
async fn exec_socket(current: &Current) -> Result<tunnel::Socket, String> {
    ready(current).await?;

    let device = current.api.token_id();
    let root = current.here.worktree.path.clone();
    let _ = engine::send_once(
        &current.api,
        device,
        current.target,
        current.link().project_id,
        &root,
    )
    .await?;

    let tunnel = current
        .api
        .tunnel(current.target, "exec")
        .await
        .map_err(String::from)?;
    let ticket = tunnel
        .ticket()
        .filter(|_| tunnel.awake)
        .ok_or("The copy went to sleep. Try again.")?;

    tunnel::connect(&tunnel::url_for(&ticket, device).await?).await
}

pub async fn status(as_json: bool) -> Result<(), String> {
    let api = api()?;
    let links: Vec<Link> = match onedrop_core::git::common_dir(&cwd()?) {
        Ok(common) => Links::load().find(&common).cloned().into_iter().collect(),
        Err(_) => Links::load().links,
    };

    if links.is_empty() {
        return Err("No repository is linked on this computer. Run `onedrop link` in one.".into());
    }

    let holder = runner::holder();
    let syncing = match &holder {
        Some((who, pid)) if who == "app" => format!("The OneDrop app (pid {pid}) keeps worktrees in sync."),
        Some((_, pid)) => format!("`onedrop daemon` (pid {pid}) keeps worktrees in sync."),
        None => "Nothing keeps worktrees in sync right now: run `onedrop daemon` or open the OneDrop app.".into(),
    };
    let mut all = vec![];

    for link in &links {
        let tasks = api.worktrees(link.project_id).await.map_err(String::from)?;

        if as_json {
            let tasks: Vec<_> = tasks
                .iter()
                .map(|task| {
                    let mut value = serde_json::to_value(task).unwrap_or_default();
                    value["address"] = json!(address(link, task));
                    value
                })
                .collect();
            all.push(json!({ "project": { "id": link.project_id, "name": link.project_name }, "root": link.root, "worktrees": tasks }));
            continue;
        }

        ui::output(|| status_table(link, &tasks));
    }

    if as_json {
        println!("{}", json!({ "syncing": syncing, "repositories": all }));
    } else {
        ui::output(|| match holder {
            Some(_) => println!("{} {}", ui::green("✓"), ui::rich(&syncing)),
            None => println!("{} {}", ui::yellow("!"), ui::rich(&syncing)),
        });
    }

    Ok(())
}

/// One repository's worktrees, a line each: a dot for how its copy is doing, its name, that and its sync, and its
/// address under it.
fn status_table(link: &Link, tasks: &[WorktreeTask]) {
    println!(
        "{} {}  {}",
        ui::brand(),
        ui::bold(&link.project_name),
        ui::dim(format!("{} · {}", link.organization, link.root.display()))
    );
    println!();

    if tasks.is_empty() {
        println!(
            "  {}",
            ui::rich("No worktrees yet. Make one with `git worktree add`.")
        );
        println!();
        return;
    }

    let width = tasks
        .iter()
        .map(|task| task.title.chars().count())
        .max()
        .unwrap_or(0)
        .clamp(12, 32);

    for task in tasks {
        let (state, state_text) = match task.state.as_str() {
            "no_copy" => ("asleep", ui::dim("no copy yet · made when opened")),
            "waiting" => ("waiting", ui::yellow("waiting for a free copy")),
            "starting" => ("starting", ui::yellow("starting")),
            "awake" => ("awake", ui::green("awake")),
            "asleep" => ("asleep", ui::dim("asleep")),
            "failed" => (
                "failed",
                ui::red(format!(
                    "failed{}",
                    task.error
                        .as_deref()
                        .map(|error| format!(": {error}"))
                        .unwrap_or_default()
                )),
            ),
            other => ("asleep", ui::dim(other)),
        };
        let sync = match task.sync.state.as_deref() {
            Some("synced") => ui::green("✓ synced"),
            Some("sending") => ui::blue("↑ sending"),
            Some("waiting") => ui::dim("… changes wait while it sleeps"),
            Some("offline") => ui::red("computer offline"),
            Some("failed") => ui::red(format!(
                "sync failed: {}",
                task.sync.error.clone().unwrap_or_default()
            )),
            _ => ui::dim("not synced yet"),
        };

        println!(
            "  {} {}  {}",
            ui::dot(state),
            ui::bold(ui::pad(&task.title, width)),
            state_text,
        );
        println!("    {}  {sync}", " ".repeat(width));
        if let Some(address) = address(link, task) {
            println!("    {}  {}", " ".repeat(width), ui::link_out(&address));
        }
    }

    println!();
}

pub async fn url() -> Result<(), String> {
    let current = current().await?;
    let address = match (current.address(), current.target) {
        (Some(address), _) => address,
        // Main's address isn't known here yet: waking it says it.
        (None, Target::Main(project)) => match ready_main(&current, project).await? {
            Some(address) => address,
            None => current.address_or_why()?,
        },
        (None, _) => current.address_or_why()?,
    };
    println!("{}", ui::link_out(&address));

    Ok(())
}

pub async fn open() -> Result<(), String> {
    let current = current().await?;
    let address = match (current.address(), current.target) {
        (Some(address), _) => address,
        (None, Target::Main(project)) => match ready_main(&current, project).await? {
            Some(address) => address,
            // Kept on this computer: its project's page shows its preview.
            None => current
                .link()
                .project_url
                .clone()
                .ok_or_else(|| current.address_or_why().unwrap_err())?,
        },
        (None, _) => current.address_or_why()?,
    };

    // Changes go first when the copy is awake; a sleeping one gets them when it wakes.
    let _ = engine::send_once(
        &current.api,
        current.api.token_id(),
        current.target,
        current.link().project_id,
        &current.here.worktree.path,
    )
    .await;

    open_in_browser(&address)
}

pub async fn exec(command: Vec<String>) -> Result<i32, String> {
    let current = current().await?;
    let socket = exec_socket(&current).await?;
    let stdin = (!std::io::stdin().is_terminal()).then(tokio::io::stdin);

    exec::run(
        socket,
        &exec::Command::new(command),
        stdin,
        tokio::io::stdout(),
        tokio::io::stderr(),
        None,
    )
    .await
}

pub async fn logs(follow: bool, lines: u64) -> Result<i32, String> {
    let current = current().await?;
    let socket = exec_socket(&current).await?;
    let mut argv = vec![exec::LOGS.to_string(), "-n".into(), lines.to_string()];

    if follow {
        argv.push("-f".into());
    }

    exec::run(
        socket,
        &exec::Command::new(argv),
        None::<tokio::io::Stdin>,
        tokio::io::stdout(),
        tokio::io::stderr(),
        None,
    )
    .await
}

/// A shell with a terminal: raw mode here, the window's size there, kept as it changes.
pub async fn shell() -> Result<i32, String> {
    let current = current().await?;
    let socket = exec_socket(&current).await?;
    let interactive = std::io::stdin().is_terminal() && std::io::stdout().is_terminal();
    let size = crossterm::terminal::size().unwrap_or((80, 24));
    let mut command = exec::Command::new(["bash", "-l"]);
    command.tty = Some(size);

    let (control, controls) = tokio::sync::mpsc::unbounded_channel();

    if interactive {
        crossterm::terminal::enable_raw_mode().map_err(|error| error.to_string())?;

        // Follow the window's size.
        tokio::spawn(async move {
            let mut last = size;

            loop {
                tokio::time::sleep(Duration::from_millis(500)).await;
                let now = crossterm::terminal::size().unwrap_or(last);

                if now != last {
                    last = now;
                    if control.send(Control::Resize(now.0, now.1)).is_err() {
                        break;
                    }
                }
            }
        });
    }

    let result = exec::run(
        socket,
        &command,
        Some(tokio::io::stdin()),
        tokio::io::stdout(),
        tokio::io::stderr(),
        Some(controls),
    )
    .await;

    if interactive {
        let _ = crossterm::terminal::disable_raw_mode();
    }

    result
}

/// What a coding agent's session should know (the hook, WT-008, LOCAL-007). Never fails and prints nothing outside a
/// linked repository or one that has run `onedrop up`, so the hook can always run it.
pub async fn context() {
    let Ok(dir) = cwd() else {
        return;
    };
    let Ok(here) = engine::here(&dir) else {
        if let Some(text) = crate::local::context(&dir) {
            println!("{text}");
        }
        return;
    };

    if here.worktree.is_main() && here.link.main_checkout {
        let address = here.link.main_url.as_deref().map_or_else(
            || "see the project on OneDrop for its address".to_string(),
            |address| format!("its address is {address}"),
        );
        println!(
            "This is the main checkout of a repository linked to OneDrop (project \"{}\"), and the project's Main follows it: your edits here reach Main's running copy of the app by themselves ({address}). The app's whole stack runs there, not on this computer: don't start or install it here. Run commands in Main with `onedrop exec -- <command>` and read its logs with `onedrop logs` (they wake Main when it sleeps). Each git worktree of this repository gets its own copy too (`git worktree add`). The onedrop skill has more.",
            here.link.project_name
        );
        return;
    }

    if here.worktree.is_main() {
        println!(
            "This repository is linked to OneDrop (project \"{}\"). Each git worktree of it gets its own running copy of the app on OneDrop, at its own address; this is the main checkout, which isn't one. Work in a worktree to get one (`git worktree add`), then use `onedrop url` and `onedrop exec` there.",
            here.link.project_name
        );
        return;
    }

    let address = match tokio::time::timeout(Duration::from_secs(5), current()).await {
        Ok(Ok(current)) => current.address(),
        _ => None,
    };
    let address = address.map_or_else(
        || "run `onedrop url` for its address".to_string(),
        |address| format!("its address is {address}"),
    );
    let place = if here.link.local_only {
        "in this computer's Docker (kept on this computer only)"
    } else if here.link.runs_on == RunsOn::Computer {
        "in this computer's Docker"
    } else {
        "on OneDrop"
    };

    println!(
        "This worktree runs {place} as its own copy of the app (project \"{}\"): {address}. The app's whole stack (database, queues, services, its data) runs there, not on this computer: don't start or install it here. Your edits reach the copy by themselves within a second or two. Check changes at the address (the first visit may say \"Starting…\" while it wakes; wait). Run tests, migrations and the app's scripts with `onedrop exec -- <command>`, read its logs with `onedrop logs`, and see every worktree with `onedrop status`. The onedrop skill has more.",
        here.link.project_name
    );
}

/// The MCP server's tools: the same as the commands, for the worktree of the server's folder.
struct McpTools;

impl Tools for McpTools {
    fn url(&self) -> ToolResult {
        Box::pin(async {
            if !linked() {
                return crate::local::address_here();
            }

            let current = current().await?;

            current.address_or_why()
        })
    }

    fn status(&self) -> ToolResult {
        Box::pin(async {
            if !linked() {
                return crate::local::status_text().await;
            }

            let current = current().await?;
            let tasks = current
                .api
                .worktrees(current.link().project_id)
                .await
                .map_err(String::from)?;
            let lines: Vec<String> = tasks
                .iter()
                .map(|task| {
                    format!(
                        "{}{}: {} (sync: {}) {}",
                        task.title,
                        if current.target == Target::Task(task.id) {
                            " (this worktree)"
                        } else {
                            ""
                        },
                        task.state,
                        task.sync.state.clone().unwrap_or_else(|| "not yet".into()),
                        address(current.link(), task).unwrap_or_default()
                    )
                })
                .collect();

            Ok(lines.join("\n"))
        })
    }

    fn exec(&self, command: String, timeout_seconds: u64) -> ToolResult {
        Box::pin(async move {
            if !linked() {
                return crate::local::capture(&["bash", "-c", command.as_str()], timeout_seconds)
                    .await
                    .map(|output| described(output.code, &output.stdout, &output.stderr));
            }

            let current = current().await?;
            let socket = exec_socket(&current).await?;
            let output = exec::capture(
                socket,
                &exec::Command::new(["bash", "-c", command.as_str()]),
                Duration::from_secs(timeout_seconds),
            )
            .await?;

            Ok(described(output.code, &output.stdout, &output.stderr))
        })
    }

    fn logs(&self, lines: u64) -> ToolResult {
        Box::pin(async move {
            if !linked() {
                let lines = lines.to_string();
                return crate::local::capture(
                    &["tail", "-n", &lines, crate::local::SERVER_LOG],
                    60,
                )
                .await
                .map(|output| format!("{}{}", output.stdout, output.stderr));
            }

            let current = current().await?;
            let socket = exec_socket(&current).await?;
            let output = exec::capture(
                socket,
                &exec::Command::new([exec::LOGS.to_string(), "-n".into(), lines.to_string()]),
                Duration::from_secs(60),
            )
            .await?;

            Ok(format!("{}{}", output.stdout, output.stderr))
        })
    }

    fn share_link(&self) -> ToolResult {
        Box::pin(async {
            if !linked() {
                return Err("This repository runs in this computer's Docker, so its addresses only open here. \
                    Linking it to OneDrop (`onedrop link`) gives every worktree an address anyone in the project can \
                    open; that's the user's call."
                    .into());
            }

            let current = current().await?;

            if current.link().local_only {
                return Err(
                    "This project is kept on this computer only: it has no address outside it."
                        .into(),
                );
            }

            current
                .shared_address()
                .map(|url| {
                    format!("{url}\nPeople in the project can open it once signed in to OneDrop.")
                })
                .ok_or_else(|| "This task has no address.".to_string())
        })
    }
}

/// A command's result for an agent, the ends of long output kept.
fn described(code: i32, stdout: &str, stderr: &str) -> String {
    format!(
        "exit code {code}\n--- stdout ---\n{}\n--- stderr ---\n{}",
        tail(stdout, 40_000),
        tail(stderr, 20_000)
    )
}

/// The end of long output.
fn tail(text: &str, max: usize) -> &str {
    if text.len() <= max {
        return text;
    }

    let mut start = text.len() - max;
    while !text.is_char_boundary(start) {
        start += 1;
    }

    &text[start..]
}

pub async fn mcp() -> Result<(), String> {
    let input = tokio::io::BufReader::new(tokio::io::stdin());

    mcp::serve(&McpTools, input, tokio::io::stdout())
        .await
        .map_err(|error| error.to_string())
}

/// Open an address with the system's browser.
pub fn open_in_browser(address: &str) -> Result<(), String> {
    let mut command = if cfg!(target_os = "macos") {
        let mut command = std::process::Command::new("open");
        command.arg(address);
        command
    } else if cfg!(windows) {
        let mut command = std::process::Command::new("cmd");
        command.args(["/C", "start", "", address]);
        command
    } else {
        let mut command = std::process::Command::new("xdg-open");
        command.arg(address);
        command
    };

    command
        .stdout(std::process::Stdio::null())
        .stderr(std::process::Stdio::null())
        .spawn()
        .map(|_| ())
        .map_err(|error| format!("Couldn't open a browser ({error}). The address is {address}"))
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn long_output_keeps_its_end() {
        assert_eq!(tail("abcdef", 3), "def");
        assert_eq!(tail("ab", 3), "ab");
        assert_eq!(tail("ééé", 3), "é");
    }

    #[test]
    fn local_only_tasks_have_local_addresses() {
        let task: WorktreeTask = serde_json::from_value(json!({
            "id": 12, "key": "fix", "title": "Fix shares", "branch": "fix-shares", "url": null,
            "state": "awake", "sync": {}
        }))
        .unwrap();
        let mut link = Link {
            repo: "/r/.git".into(),
            root: "/r".into(),
            server: DEFAULT_SERVER.into(),
            project_id: 1,
            project_name: "Platform".into(),
            project_slug: "platform".into(),
            organization: "acme".into(),
            runs_on: RunsOn::Computer,
            local_only: true,
            main_checkout: false,
            project_url: None,
            main_url: None,
        };

        let local = address(&link, &task).unwrap();
        assert!(local.starts_with("http://fix-shares-12.platform.localhost:"));

        link.local_only = false;
        assert_eq!(address(&link, &task), None);
    }
}
