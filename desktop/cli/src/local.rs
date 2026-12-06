//! The commands in a repository that isn't linked to OneDrop (LOCAL-001..007): a full-stack address for every git
//! worktree, run in this computer's Docker, with no OneDrop account. Nothing here signs in or talks to a server. See
//! docs/plans/local-stacks.md.

use crate::{agents, prompt, ui};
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
        "Docker isn't installed on this computer: `onedrop` runs each worktree in it (or link the repository to OneDrop with `onedrop link`).".into()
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
        .arg("serve")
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

/// What to ask any coding agent for when the stack can't start the app by itself (OneDrop's skill knows the rest).
pub const DEV_SCRIPT_PROMPT: &str = "onedrop can't tell how to start this repository's app by itself. Write \
    .onedrop/dev so it can: an executable script that installs the app's dependencies, runs its migrations and starts it \
    in the foreground on $PORT, the same way every time. Docker runs inside, for its Compose services. Check it with \
    `onedrop up` and the address it prints.";

/// The app's output in a stack (what `.onedrop/dev` prints).
pub const SERVER_LOG: &str = "/tmp/onedrop-server.log";

/// `onedrop up`: this worktree's stack, made (a copy of the main checkout's for a worktree) or woken.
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

    ui::ok(format!(
        "{} is at {}",
        ui::bold(&stack.worktree),
        ui::link(&stack.address(registry.port))
    ));

    // How the stack started the app: the usual way for its kind, `.onedrop/dev`, or why it couldn't (LOCAL-008).
    match stacks::start_plan(&stack).await {
        Some(Ok(how)) => ui::note(format!("Started with {how}.")),
        Some(Err(why)) => {
            ui::warn(format!(
                "onedrop can't tell how to start this app: {why}. Its address shows a placeholder until \
                 `.onedrop/dev` says how. Ask your coding agent:"
            ));
            println!("\n  {DEV_SCRIPT_PROMPT}\n");
        }
        None if !has_dev_script(&stack.path) => {
            ui::warn(
                "This repository has no `.onedrop/dev`, the script that starts the app, so its address shows a \
                 placeholder until it does. Ask your coding agent:",
            );
            println!("\n  {DEV_SCRIPT_PROMPT}\n");
        }
        None => {}
    }

    // The agents learn how to work here (and to write `.onedrop/dev`) from OneDrop's skill and hook.
    if prompt::interactive() && !agents::installed() {
        if prompt::confirm(
            "Tell your coding agents (Claude Code, Codex, Cursor) how to use this?",
            true,
        ) {
            agents::install(false)?;
        }
    } else if !agents::installed() {
        ui::note("Run `onedrop agents` to tell your coding agents how to use this.");
    }

    Ok(())
}

/// `onedrop down`: remove this worktree's stack and its Docker data (the files stay).
pub async fn down(yes: bool) -> Result<(), String> {
    docker_present()?;
    let (_, stack) = current()?;

    if stack.main && !yes {
        return Err(
            "This is the main checkout: its Docker data (databases) is the one new worktrees copy. Run \
             `onedrop down --yes` to remove it anyway."
                .into(),
        );
    }

    stacks::remove(&stack.container).await?;
    onedrop_local::idle::forget(&stack.container);
    ui::ok(format!(
        "Removed {}'s stack. `onedrop up` makes a new one.",
        ui::bold(&stack.worktree)
    ));

    Ok(())
}

/// `onedrop stop`: stop this worktree's stack, keeping its data; a visit starts it again.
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

/// Every registered repository's worktrees, their addresses and stacks, with stacks whose worktree is gone.
async fn rows(registry: &Registry) -> Vec<Row> {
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

    rows
}

/// `onedrop status` (and `ls`) outside a linked repository.
pub async fn ls(json: bool) -> Result<(), String> {
    let registry = Registry::load();
    let rows = rows(&registry).await;

    if json {
        println!(
            "{}",
            serde_json::to_string_pretty(&rows).map_err(|error| error.to_string())?
        );

        return Ok(());
    }

    if rows.is_empty() {
        ui::note("No repositories yet: run `onedrop up` in one.");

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
        ui::warn("The addresses aren't being served: `onedrop up` starts it.");
    }

    Ok(())
}

/// `onedrop url`.
pub fn url() -> Result<(), String> {
    let (registry, stack) = register_here()?;
    println!("{}", stack.address(registry.port));

    Ok(())
}

/// `onedrop open`: its address in the browser, serving it if nothing does (a visit starts the stack).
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
            "{} has no stack yet: `onedrop up` makes it.",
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

/// `onedrop exec`: a command in this worktree's stack, in /workspace. Typed in a terminal, it gets one, so test
/// runners and the like print what they print for a person (colours, progress); run by an agent or a script, its
/// output stays plain.
pub async fn exec(command: Vec<String>) -> Result<i32, String> {
    let (_, stack) = current()?;
    let container = running(&stack).await?;
    let _held = stacks::hold(&container);
    let tty = std::io::IsTerminal::is_terminal(&std::io::stdin())
        && std::io::IsTerminal::is_terminal(&std::io::stdout());

    docker_exec(&container, tty, &command)
}

/// `onedrop shell`.
pub async fn shell() -> Result<i32, String> {
    let (_, stack) = current()?;
    let container = running(&stack).await?;
    let _held = stacks::hold(&container);
    let tty = std::io::IsTerminal::is_terminal(&std::io::stdin());

    docker_exec(&container, tty, &["bash".into(), "-l".into()])
}

/// `onedrop logs`: the app's output (what `.onedrop/dev` prints).
pub async fn logs(follow: bool, lines: u64) -> Result<i32, String> {
    let (_, stack) = current()?;
    let container = running(&stack).await?;
    let mut command = vec!["tail".to_string(), "-n".into(), lines.to_string()];

    if follow {
        command.push("-F".into());
    }

    command.push(SERVER_LOG.into());

    docker_exec(&container, false, &command)
}

/// `onedrop serve` (hidden): serve the addresses here until stopped (`up` starts one in the background).
pub async fn serve() -> Result<(), String> {
    docker_present()?;

    if proxy::serving() {
        ui::note("Another process serves the addresses (`onedrop daemon` or another `onedrop serve`); waiting for it to stop.");
    }

    let port = Registry::load().port;
    ui::note(format!(
        "Serving local addresses on http://*.localhost:{port}"
    ));

    proxy::serve(true).await
}

/// What a coding agent's session should know in a repository that has run `onedrop up` (LOCAL-007); `None` in any
/// other, so the hook stays quiet there.
pub fn context(dir: &Path) -> Option<String> {
    let registry = Registry::load();
    let stack = stacks::current(&registry, dir).ok()?;
    let address = stack.address(registry.port);

    let started = if has_dev_script(&stack.path) {
        "started by `.onedrop/dev`".to_string()
    } else {
        // Asking the stack would wake it at every session's start, so the note says what it does (LOCAL-008).
        "started the usual way for its kind of app (Node, Rails, Laravel, Django, Go, Rust, Phoenix, Spring, .NET, \
         Docker Compose and others), a guess from its files: when setting the project up, check the app works at the \
         address, and write `.onedrop/dev` (an executable script that starts it on $PORT; the onedrop skill shows \
         how) when it can't tell how to start it or something has to happen that the repository doesn't say"
            .to_string()
    };

    Some(format!(
        "This worktree runs in this computer's Docker as its own copy of the whole app (database, queues, services and \
         their data), {started}: {address}. Don't start or install the app's \
         stack here yourself; the copy has it, and it uses this worktree's files as you change them. Check changes at \
         the address (a sleeping copy wakes on the first visit). Run tests, migrations and the app's scripts with \
         `onedrop exec -- <command>`, read its output with `onedrop logs`, and see every worktree with `onedrop \
         status`. The onedrop skill has more."
    ))
}

/// This worktree's address, for an agent's tool.
pub fn address_here() -> Result<String, String> {
    let (registry, stack) = register_here()?;
    ensure_serving()?;

    Ok(stack.address(registry.port))
}

/// Every worktree's address and state, for an agent's tool.
pub async fn status_text() -> Result<String, String> {
    let registry = Registry::load();
    let top = git_top().ok();
    let lines: Vec<String> = rows(&registry)
        .await
        .iter()
        .map(|row| {
            let here = top
                .as_deref()
                .is_some_and(|top| onedrop_local::config::same_path(&row.path, top));
            format!(
                "{}/{}{}: {} {}",
                row.repository,
                row.worktree,
                if here { " (this worktree)" } else { "" },
                row.state,
                row.address
            )
        })
        .collect();

    if lines.is_empty() {
        return Ok("No repositories yet: `onedrop up` in one starts its first copy.".into());
    }

    Ok(lines.join("\n"))
}

fn git_top() -> Result<PathBuf, String> {
    onedrop_local::git::toplevel(&here()?)
}

/// A command's result in a stack.
pub struct Captured {
    pub code: i32,
    pub stdout: String,
    pub stderr: String,
}

/// Run a command in this worktree's stack and capture its output (an agent's tool), held awake while it runs.
pub async fn capture(command: &[&str], timeout_seconds: u64) -> Result<Captured, String> {
    let (_, stack) = current()?;
    let container = running(&stack).await?;
    let _held = stacks::hold(&container);
    let docker = docker::find().ok_or("Docker isn't installed on this computer.")?;
    let mut child = tokio::process::Command::new(docker);
    child
        .args(["exec", "--workdir", "/workspace", &container])
        .args(command)
        .stdin(Stdio::null())
        .kill_on_drop(true);

    let output = tokio::time::timeout(Duration::from_secs(timeout_seconds), child.output())
        .await
        .map_err(|_| format!("It didn't finish within {timeout_seconds} seconds."))?
        .map_err(|error| error.to_string())?;

    Ok(Captured {
        code: output.status.code().unwrap_or(1),
        stdout: String::from_utf8_lossy(&output.stdout).into_owned(),
        stderr: String::from_utf8_lossy(&output.stderr).into_owned(),
    })
}

#[cfg(test)]
mod tests {
    use super::*;
    use onedrop_local::git::testing::{repository, run};

    #[test]
    fn an_agent_hears_about_a_repository_only_once_it_has_run_up_and_how_its_app_starts() {
        let config = tempfile::tempdir().unwrap();
        std::env::set_var("ONEDROP_CONFIG_DIR", config.path());
        let folder = repository();
        let main = folder.path().join("shop");
        std::fs::rename(folder.path().join("app"), &main).unwrap();

        // Any other repository: the hook stays quiet.
        assert_eq!(context(&main), None);

        let mut registry = Registry::load();
        registry.register(&main);
        registry.save().unwrap();

        let text = context(&main).unwrap();
        assert!(text.contains("http://main.shop.localhost:"), "{text}");
        assert!(
            text.contains("started the usual way for its kind"),
            "{text}"
        );
        assert!(
            text.contains("check the app works at the address, and write `.onedrop/dev`"),
            "{text}"
        );

        std::fs::create_dir(main.join(".onedrop")).unwrap();
        std::fs::write(main.join(".onedrop/dev"), "#!/bin/sh\n").unwrap();
        run(&main, &["add", "."]);
        let text = context(&main).unwrap();
        assert!(text.contains("started by `.onedrop/dev`"), "{text}");
        assert!(text.contains("onedrop exec -- <command>"), "{text}");

        std::env::remove_var("ONEDROP_CONFIG_DIR");
    }
}
