//! `onedrop`: OneDrop on your computer (WT-001..010). Link a git repository, and every worktree of it gets its own
//! running copy of the app on OneDrop (or in this computer's Docker), at its own address, with its files kept there
//! as they change. See docs/plans/worktrees.md.

mod agents;
mod commands;
mod daemon;
mod local;
mod prompt;
mod ui;

use clap::builder::styling::{AnsiColor, Effects, Styles};
use clap::{Args, Parser, Subcommand};
use std::process::ExitCode;

/// The release's version (set by the release build), else the crate's.
pub const VERSION: &str = match option_env!("ONEDROP_VERSION") {
    Some(version) => version,
    None => env!("CARGO_PKG_VERSION"),
};

/// `--help`'s colors, matching the rest of the command (clap leaves them out off a terminal and with `NO_COLOR`).
const STYLES: Styles = Styles::styled()
    .header(AnsiColor::Blue.on_default().effects(Effects::BOLD))
    .usage(AnsiColor::Blue.on_default().effects(Effects::BOLD))
    .literal(AnsiColor::Cyan.on_default().effects(Effects::BOLD))
    .placeholder(AnsiColor::Cyan.on_default())
    .valid(AnsiColor::Green.on_default())
    .invalid(AnsiColor::Yellow.on_default().effects(Effects::BOLD))
    .error(AnsiColor::Red.on_default().effects(Effects::BOLD));

#[derive(Parser)]
#[command(
    name = "onedrop",
    styles = STYLES,
    version = VERSION,
    about = "A running copy of your app for every git worktree, on OneDrop.",
    long_about = "Link a git repository with `onedrop link`, and every worktree of it gets its own task on OneDrop: \
                  a copy of the whole app (its services and a copy of its data) at its own address, kept in step with \
                  the worktree's files as you and your agents change them."
)]
struct Cli {
    #[command(subcommand)]
    command: Command,
}

#[derive(Subcommand)]
enum Command {
    /// Sign in to OneDrop (shared with the desktop app).
    Login {
        /// Sign in with a code in any browser, for a computer without one (a remote dev box).
        #[arg(long)]
        device: bool,
        /// Another OneDrop install than onedrop.io.
        #[arg(long, value_name = "URL")]
        server: Option<String>,
    },
    /// Sign out on this computer (the desktop app too).
    Logout,
    /// Link this repository to a OneDrop project, so its worktrees get their own copies.
    Link(LinkArgs),
    /// Stop syncing this repository's worktrees.
    Unlink {
        /// Also remove this computer's worktree tasks from the project.
        #[arg(long)]
        delete_tasks: bool,
    },
    /// Every worktree of this repository: its address, whether its copy is awake, and its sync state.
    Status {
        #[arg(long)]
        json: bool,
    },
    /// This worktree's address.
    Url,
    /// Open this worktree's address in the browser.
    Open,
    /// Run a command in this worktree's copy of the app.
    Exec {
        /// The command and its arguments.
        #[arg(trailing_var_arg = true, allow_hyphen_values = true, required = true)]
        command: Vec<String>,
    },
    /// A shell in this worktree's copy of the app.
    Shell,
    /// The app's output and recorded errors in this worktree's copy.
    Logs {
        /// Keep following.
        #[arg(short, long)]
        follow: bool,
        /// How many lines.
        #[arg(short = 'n', long, default_value_t = 200)]
        lines: u64,
    },
    /// What a coding agent should know about this worktree (for its session-start hook). Prints nothing outside a
    /// linked repository.
    Context,
    /// An MCP server for coding agents, over stdio.
    Mcp,
    /// Tell your coding agents (Claude Code, Codex, Cursor) about OneDrop.
    Agents,
    /// Keep linked repositories' worktrees in sync, and run this computer's projects, in the background.
    Daemon(DaemonArgs),
    /// A full-stack address for every worktree, run in this computer's Docker, without OneDrop.
    #[command(subcommand)]
    Local(LocalCommand),
}

#[derive(Subcommand)]
enum LocalCommand {
    /// Start this worktree's stack (a copy of the main checkout's, for a new worktree) and print its address.
    Up,
    /// Remove this worktree's stack and its Docker data (the worktree's files stay).
    Down {
        /// Also for the main checkout, whose data new worktrees copy.
        #[arg(long)]
        yes: bool,
    },
    /// Stop this worktree's stack, keeping its data (its address starts it again).
    Stop,
    /// Every worktree's address and whether its stack runs.
    #[command(alias = "status")]
    Ls {
        #[arg(long)]
        json: bool,
    },
    /// This worktree's address.
    Url,
    /// Open this worktree's address in the browser.
    Open,
    /// Run a command in this worktree's stack.
    Exec {
        /// The command and its arguments.
        #[arg(trailing_var_arg = true, allow_hyphen_values = true, required = true)]
        command: Vec<String>,
    },
    /// A shell in this worktree's stack.
    Shell,
    /// The app's output in this worktree's stack.
    Logs {
        /// Keep following.
        #[arg(short, long)]
        follow: bool,
        /// How many lines.
        #[arg(short = 'n', long, default_value_t = 200)]
        lines: u64,
    },
    /// Serve the addresses here, in the foreground (`up` starts this in the background when nothing does).
    Serve,
}

#[derive(Args)]
struct LinkArgs {
    /// Sync the main checkout to the project's Main (a repository without a remote always does).
    #[arg(long)]
    main: bool,
    /// Run the project on this computer, in its Docker.
    #[arg(long, conflicts_with = "cloud")]
    here: bool,
    /// Run the project in OneDrop's cloud.
    #[arg(long)]
    cloud: bool,
    /// Keep the project on this computer only: nothing of the app passes through OneDrop.
    #[arg(long, conflicts_with = "cloud")]
    local_only: bool,
    /// The organization (its slug) a new project goes in.
    #[arg(long, value_name = "SLUG")]
    org: Option<String>,
    /// A new project's name (the folder's, otherwise).
    #[arg(long)]
    name: Option<String>,
}

#[derive(Args)]
struct DaemonArgs {
    /// Start it when you log in (launchd, systemd or a scheduled task).
    #[arg(long, conflicts_with = "uninstall")]
    install: bool,
    /// Stop starting it when you log in.
    #[arg(long)]
    uninstall: bool,
}

fn main() -> ExitCode {
    let cli = Cli::parse();

    let result = match cli.command {
        Command::Login { device, server } => {
            onedrop_core::block_on(commands::login(device, server))
        }
        Command::Logout => commands::logout(),
        Command::Link(args) => onedrop_core::block_on(commands::link(commands::LinkOptions {
            main: args.main,
            here: args.here,
            cloud: args.cloud,
            local_only: args.local_only,
            org: args.org,
            name: args.name,
        })),
        Command::Unlink { delete_tasks } => onedrop_core::block_on(commands::unlink(delete_tasks)),
        Command::Status { json } => onedrop_core::block_on(commands::status(json)),
        Command::Url => onedrop_core::block_on(commands::url()),
        Command::Open => onedrop_core::block_on(commands::open()),
        Command::Exec { command } => return exit(onedrop_core::block_on(commands::exec(command))),
        Command::Shell => return exit(onedrop_core::block_on(commands::shell())),
        Command::Logs { follow, lines } => {
            return exit(onedrop_core::block_on(commands::logs(follow, lines)))
        }
        Command::Context => {
            onedrop_core::block_on(commands::context());
            Ok(())
        }
        Command::Mcp => onedrop_core::block_on(commands::mcp()),
        Command::Agents => agents::install(true),
        Command::Local(command) => return local_command(command),
        Command::Daemon(args) => {
            if args.install {
                daemon::install()
            } else if args.uninstall {
                daemon::uninstall()
            } else {
                onedrop_core::block_on(daemon::run())
            }
        }
    };

    match result {
        Ok(()) => ExitCode::SUCCESS,
        Err(error) => {
            ui::error(error);
            ExitCode::FAILURE
        }
    }
}

fn local_command(command: LocalCommand) -> ExitCode {
    let result = match command {
        LocalCommand::Up => onedrop_core::block_on(local::up()),
        LocalCommand::Down { yes } => onedrop_core::block_on(local::down(yes)),
        LocalCommand::Stop => onedrop_core::block_on(local::stop()),
        LocalCommand::Ls { json } => onedrop_core::block_on(local::ls(json)),
        LocalCommand::Url => local::url(),
        LocalCommand::Open => local::open(),
        LocalCommand::Exec { command } => {
            return exit(onedrop_core::block_on(local::exec(command)))
        }
        LocalCommand::Shell => return exit(onedrop_core::block_on(local::shell())),
        LocalCommand::Logs { follow, lines } => {
            return exit(onedrop_core::block_on(local::logs(follow, lines)))
        }
        LocalCommand::Serve => onedrop_core::block_on(local::serve()),
    };

    exit(result.map(|()| 0))
}

/// A command's exit code as the process's.
fn exit(result: Result<i32, String>) -> ExitCode {
    match result {
        Ok(code) => ExitCode::from(code.clamp(0, 255) as u8),
        Err(error) => {
            ui::error(error);
            ExitCode::FAILURE
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use clap::CommandFactory;

    #[test]
    fn the_commands_parse() {
        Cli::command().debug_assert();

        let cli = Cli::try_parse_from([
            "onedrop",
            "exec",
            "--",
            "php",
            "artisan",
            "test",
            "--filter=x",
        ])
        .unwrap();
        let Command::Exec { command } = cli.command else {
            panic!("exec")
        };
        assert_eq!(command, vec!["php", "artisan", "test", "--filter=x"]);

        let cli = Cli::try_parse_from(["onedrop", "exec", "npm", "test", "-w"]).unwrap();
        let Command::Exec { command } = cli.command else {
            panic!("exec")
        };
        assert_eq!(command, vec!["npm", "test", "-w"]);

        assert!(Cli::try_parse_from(["onedrop", "link", "--cloud", "--local-only"]).is_err());
        assert!(Cli::try_parse_from([
            "onedrop",
            "link",
            "--here",
            "--local-only",
            "--org",
            "acme"
        ])
        .is_ok());
        assert!(Cli::try_parse_from(["onedrop", "daemon", "--install", "--uninstall"]).is_err());

        let cli = Cli::try_parse_from(["onedrop", "local", "exec", "npm", "test", "-w"]).unwrap();
        let Command::Local(LocalCommand::Exec { command }) = cli.command else {
            panic!("local exec")
        };
        assert_eq!(command, vec!["npm", "test", "-w"]);
        assert!(matches!(
            Cli::try_parse_from(["onedrop", "local", "status", "--json"])
                .unwrap()
                .command,
            Command::Local(LocalCommand::Ls { json: true })
        ));
        assert!(Cli::try_parse_from(["onedrop", "local", "down", "--yes"]).is_ok());
    }
}
