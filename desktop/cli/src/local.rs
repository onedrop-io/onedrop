//! `onedrop local` (LOCAL-001..006): a full-stack address for every git worktree, run in this computer's Docker,
//! with no OneDrop account. Separate from the rest of `onedrop` (linking, the daemon's sync): nothing here signs in or
//! talks to a server. See docs/plans/local-stacks.md.

use crate::ui;
use onedrop_local::stacks::{self, Registry, Stack};
use onedrop_local::{docker, proxy};
use serde::Serialize;
use std::path::{Path, PathBuf};
use std::process::{Command, Stdio};
use std::time::Duration;

fn here() -> Result<PathBuf, String> {
    std::env::current_dir().map_err(|error| error.to_string())
}

fn docker_present() -> Result<(), String> {
    docker::find().map(|_| ()).ok_or_else(|| {
        "Docker isn't installed on this computer: `onedrop local` runs each worktree in it.".into()
    })
}

/// The worktree here, its repository registered (so every worktree of it has an address from now on).
fn register_here() -> Result<(Registry, Stack), String> {
    let dir = here()?;
    let main = stacks::main_checkout(&dir)?;
    let mut registry = Registry::load();
    let before = registry.repositories.len();
    registry.register(&main);

    if registry.repositories.len() != before {
        registry.save()?;
    }

    let stack = stacks::current(&registry, &dir)?;

    Ok((registry, stack))
}

fn current() -> Result<(Registry, Stack), String> {
    let registry = Registry::load();
    let stack = stacks::current(&registry, &here()?)?;

    Ok((registry, stack))
}

/// Start the address server in the background unless one runs (here or in `onedrop daemon`).
fn ensure_serving() -> Result<(), String> {
    if proxy::serving() {
        return Ok(());
    }

    let exe = std::env::current_exe().map_err(|error| error.to_string())?;
    let dir = onedrop_local::config::dir();
    std::fs::create_dir_all(&dir).map_err(|error| error.to_string())?;
    let log = std::fs::OpenOptions::new()
        .create(true)
        .append(true)
        .open(dir.join("local.log"))
        .map_err(|error| error.to_string())?;
    let mut command = Command::new(exe);
    command
        // Not this folder: a worktree that may be removed while the server runs.
        .current_dir(dirs::home_dir().unwrap_or_else(|| dir.clone()))
        .args(["local", "serve"])
        .stdin(Stdio::null())
        .stdout(log.try_clone().map_err(|error| error.to_string())?)
        .stderr(log);

    // Its own session, so it outlives this terminal.
    #[cfg(unix)]
    {
        use std::os::unix::process::CommandExt;
        command.process_group(0);
    }
    #[cfg(windows)]
    {
        use std::os::windows::process::CommandExt;
        const DETACHED_PROCESS: u32 = 0x0000_0008;
        const CREATE_NO_WINDOW: u32 = 0x0800_0000;
        command.creation_flags(DETACHED_PROCESS | CREATE_NO_WINDOW);
    }

    command
        .spawn()
        .map_err(|error| format!("Couldn't start the address server: {error}"))?;

    // Until it holds the lock (or a moment's passed).
    for _ in 0..20 {
        if proxy::serving() {
            break;
        }
        std::thread::sleep(Duration::from_millis(100));
    }

    Ok(())
}

/// Whether the worktree has the script its stack runs.
fn has_dev_script(path: &Path) -> bool {
    path.join(".onedrop/dev").is_file()
}

/// `onedrop local up`: this worktree's stack, made (a copy of the main checkout's for a worktree) or woken.
pub async fn up() -> Result<(), String> {
    docker_present()?;
    let (registry, stack) = register_here()?;
    let spinner = ui::Spinner::start(format!("Starting {}…", stack.worktree));
    let step = |text: &str| spinner.set(format!("{text}…"));
    let result = stacks::up(&stack, &registry, &step).await;
    spinner.clear();
    let warnings = result?;
    ensure_serving()?;

    for warning in warnings {
        ui::warn(format!("Not copied: {warning}"));
    }

    if !has_dev_script(&stack.path) {
        ui::warn(
            "This worktree has no `.onedrop/dev`, the script that starts the app: its address shows a placeholder \
             until there is one.",
        );
    }

    ui::ok(format!(
        "{} is at {}",
        ui::bold(&stack.worktree),
        ui::link(&stack.address(registry.port))
    ));

    Ok(())
}

/// `onedrop local down`: remove this worktree's stack and its Docker data (the files stay).
pub async fn down(yes: bool) -> Result<(), String> {
    docker_present()?;
    let (_, stack) = current()?;

    if stack.main && !yes {
        return Err(
            "This is the main checkout: its Docker data (databases) is the one new worktrees copy. Run \
             `onedrop local down --yes` to remove it anyway."
                .into(),
        );
    }

    stacks::remove(&stack.container).await?;
    onedrop_local::idle::forget(&stack.container);
    ui::ok(format!(
        "Removed {}'s stack. `onedrop local up` makes a new one.",
        ui::bold(&stack.worktree)
    ));

    Ok(())
}

/// `onedrop local stop`: stop this worktree's stack, keeping its data; a visit starts it again.
pub async fn stop() -> Result<(), String> {
    docker_present()?;
    let (_, stack) = current()?;

    if stacks::state(&stack.container).await?.is_none() {
        return Err(format!("{} has no stack yet.", stack.worktree));
    }

    docker::stop(&stack.container).await?;
    ui::ok(format!("Stopped {}.", ui::bold(&stack.worktree)));

    Ok(())
}

#[derive(Serialize)]
struct Row {
    repository: String,
    worktree: String,
    branch: Option<String>,
    path: PathBuf,
    address: String,
    /// running, asleep, stopped, none (no stack yet) or gone (its worktree was removed).
    state: String,
    container: String,
}

fn state_word(docker_state: Option<&str>) -> &'static str {
    match docker_state {
        Some("running") => "running",
        Some("paused") => "asleep",
        Some(_) => "stopped",
        None => "none",
    }
}

/// `onedrop local ls`: every registered repository's worktrees, their addresses and stacks.
pub async fn ls(json: bool) -> Result<(), String> {
    let registry = Registry::load();
    let listed = if docker::find().is_some() {
        stacks::listed().await.unwrap_or_default()
    } else {
        vec![]
    };
    let mut rows = vec![];

    for repository in &registry.repositories {
        let Ok(all) = stacks::stacks(repository) else {
            continue;
        };

        for stack in all {
            let found = listed.iter().find(|row| row.container == stack.container);
            rows.push(Row {
                address: stack.address(registry.port),
                state: state_word(found.map(|row| row.state.as_str())).into(),
                repository: stack.repository,
                worktree: stack.worktree,
                branch: stack.branch,
                path: stack.path,
                container: stack.container,
            });
        }
    }

    for row in &listed {
        if !rows.iter().any(|known| known.container == row.container) {
            rows.push(Row {
                repository: row.repository.clone(),
                worktree: row.worktree.clone(),
                branch: None,
                path: row.path.clone(),
                address: stacks::address(&row.worktree, &row.repository, registry.port),
                state: "gone".into(),
                container: row.container.clone(),
            });
        }
    }

    if json {
        println!(
            "{}",
            serde_json::to_string_pretty(&rows).map_err(|error| error.to_string())?
        );

        return Ok(());
    }

    if rows.is_empty() {
        ui::note("No repositories yet: run `onedrop local up` in one.");

        return Ok(());
    }

    let mut repository = String::new();

    for row in &rows {
        if row.repository != repository {
            repository = row.repository.clone();
            println!("{}", ui::bold(&repository));
        }

        let dot = match row.state.as_str() {
            "running" => ui::dot("awake"),
            "gone" => ui::dot("failed"),
            _ => ui::dot("asleep"),
        };
        println!(
            "  {dot} {} {} {}",
            ui::pad(&row.worktree, 24),
            ui::pad(&row.state, 8),
            ui::link_out(&row.address)
        );
    }

    if !proxy::serving() {
        ui::warn("The addresses aren't being served: `onedrop local up` or `onedrop local serve` starts it.");
    }

    Ok(())
}

/// `onedrop local url`.
pub fn url() -> Result<(), String> {
    let (registry, stack) = register_here()?;
    println!("{}", stack.address(registry.port));

    Ok(())
}

/// `onedrop local open`: its address in the browser, serving it if nothing does (a visit starts the stack).
pub fn open() -> Result<(), String> {
    docker_present()?;
    let (registry, stack) = register_here()?;
    ensure_serving()?;

    crate::commands::open_in_browser(&stack.address(registry.port))
}

/// The stack's container, running.
async fn running(stack: &Stack) -> Result<String, String> {
    docker_present()?;

    if stacks::state(&stack.container).await?.is_none() {
        return Err(format!(
            "{} has no stack yet: `onedrop local up` makes it.",
            stack.worktree
        ));
    }

    docker::wake(&stack.container).await?;

    Ok(stack.container.clone())
}

fn docker_exec(container: &str, tty: bool, command: &[String]) -> Result<i32, String> {
    let docker = docker::find().ok_or("Docker isn't installed on this computer.")?;
    let mut args = vec!["exec".to_string(), "--workdir".into(), "/workspace".into()];

    if tty {
        args.push("-it".into());
    } else if !std::io::IsTerminal::is_terminal(&std::io::stdin()) {
        args.push("-i".into());
    }

    args.push(container.into());
    args.extend(command.iter().cloned());

    let status = Command::new(docker)
        .args(args)
        .status()
        .map_err(|error| error.to_string())?;

    Ok(status.code().unwrap_or(1))
}

/// `onedrop local exec`: a command in this worktree's stack, in /workspace.
pub async fn exec(command: Vec<String>) -> Result<i32, String> {
    let (_, stack) = current()?;
    let container = running(&stack).await?;
    let _held = stacks::hold(&container);

    docker_exec(&container, false, &command)
}

/// `onedrop local shell`.
pub async fn shell() -> Result<i32, String> {
    let (_, stack) = current()?;
    let container = running(&stack).await?;
    let _held = stacks::hold(&container);
    let tty = std::io::IsTerminal::is_terminal(&std::io::stdin());

    docker_exec(&container, tty, &["bash".into(), "-l".into()])
}

/// `onedrop local logs`: the app's output (what `.onedrop/dev` prints).
pub async fn logs(follow: bool, lines: u64) -> Result<i32, String> {
    let (_, stack) = current()?;
    let container = running(&stack).await?;
    let mut command = vec!["tail".to_string(), "-n".into(), lines.to_string()];

    if follow {
        command.push("-F".into());
    }

    command.push("/tmp/onedrop-server.log".into());

    docker_exec(&container, false, &command)
}

/// `onedrop local serve`: serve the addresses here until stopped (`up` starts one in the background).
pub async fn serve() -> Result<(), String> {
    docker_present()?;

    if proxy::serving() {
        ui::note("Another process serves the addresses (`onedrop daemon` or `onedrop local serve`); waiting for it to stop.");
    }

    let port = Registry::load().port;
    ui::note(format!(
        "Serving local addresses on http://*.localhost:{port}"
    ));

    proxy::serve(true).await
}
