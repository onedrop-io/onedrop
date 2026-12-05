//! `onedrop daemon` (WT-002, WT-003, WT-006): in the background, keep linked repositories' worktrees in sync and
//! run this computer's projects (the relay), whenever the desktop app isn't doing it. Installed to start at log-in
//! with launchd (macOS), a systemd user unit (Linux) or a scheduled task (Windows). It also serves `onedrop local`'s
//! addresses (LOCAL-004), signed in or not.

use crate::agents;
use onedrop_core::engine::Engine;
use onedrop_core::local::LocalProxy;
use onedrop_core::relay::Relay;
use onedrop_core::{idle, runner, session, settings};
use std::path::PathBuf;
use std::process::Command;
use std::time::Duration;

const LABEL: &str = "io.onedrop.daemon";

/// Run until stopped: hold the computer while the desktop app isn't open, let go when it asks.
pub async fn run() -> Result<(), String> {
    agents::update_if_outdated();
    tokio::spawn(idle::run());
    // `onedrop local`'s addresses (LOCAL-004), signed in or not, once a repository uses them.
    tokio::spawn(async {
        while onedrop_local::stacks::Registry::load()
            .repositories
            .is_empty()
        {
            tokio::time::sleep(Duration::from_secs(30)).await;
        }

        if let Err(error) = onedrop_local::proxy::serve(false).await {
            eprintln!("onedrop: {error}");
        }
    });

    loop {
        let Some(session) = session::load() else {
            // Not signed in: wait for a sign-in (here or in the app).
            tokio::time::sleep(Duration::from_secs(30)).await;
            continue;
        };

        if runner::handoff_requested() {
            tokio::time::sleep(Duration::from_secs(2)).await;
            continue;
        }

        let Some(lock) = runner::try_lock("daemon") else {
            // The desktop app runs them.
            tokio::time::sleep(Duration::from_secs(10)).await;
            continue;
        };

        let api = onedrop_core::api::Api::new(&session);
        let link = api.device().await.ok();
        let device = link
            .as_ref()
            .and_then(|link| link.id)
            .or_else(|| api.token_id());

        let relay = Relay::new(|| {});
        relay.start(api.clone(), device, link);
        let engine = tokio::spawn(Engine::new(api.clone(), device, || {}).run());
        let proxy = LocalProxy::new(api.clone());
        let local = tokio::spawn(async move {
            if let Err(error) = proxy.serve(settings::Local::load().port).await {
                eprintln!("onedrop: {error}");
            }
        });

        eprintln!(
            "onedrop: syncing worktrees and running this computer's projects for {}",
            api.server
        );

        // Until the app asks, or the sign-in changes.
        loop {
            tokio::time::sleep(Duration::from_secs(2)).await;

            let signed_in_same = session::load().is_some_and(|now| api.is(&now));

            if runner::handoff_requested() || !signed_in_same {
                break;
            }
        }

        engine.abort();
        local.abort();
        relay.stop();
        drop(lock);
        eprintln!("onedrop: handed over");
    }
}

fn executable() -> Result<PathBuf, String> {
    std::env::current_exe().map_err(|error| error.to_string())
}

/// The launchd agent's property list.
pub fn launchd_plist(exe: &str, log: &str) -> String {
    format!(
        r#"<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0">
<dict>
    <key>Label</key>
    <string>{LABEL}</string>
    <key>ProgramArguments</key>
    <array>
        <string>{exe}</string>
        <string>daemon</string>
    </array>
    <key>RunAtLoad</key>
    <true/>
    <key>KeepAlive</key>
    <true/>
    <key>ProcessType</key>
    <string>Background</string>
    <key>StandardOutPath</key>
    <string>{log}</string>
    <key>StandardErrorPath</key>
    <string>{log}</string>
</dict>
</plist>
"#,
        exe = escape_xml(exe),
        log = escape_xml(log)
    )
}

fn escape_xml(text: &str) -> String {
    text.replace('&', "&amp;")
        .replace('<', "&lt;")
        .replace('>', "&gt;")
}

/// The systemd user unit.
pub fn systemd_unit(exe: &str) -> String {
    format!(
        "[Unit]\nDescription=OneDrop: worktrees in sync, and this computer's projects\nAfter=network-online.target\n\n[Service]\nExecStart=\"{exe}\" daemon\nRestart=on-failure\nRestartSec=5\n\n[Install]\nWantedBy=default.target\n"
    )
}

fn run_quietly(program: &str, args: &[&str]) -> Result<(), String> {
    let output = Command::new(program)
        .args(args)
        .output()
        .map_err(|error| format!("{program}: {error}"))?;

    if output.status.success() {
        Ok(())
    } else {
        Err(String::from_utf8_lossy(&output.stderr).trim().to_string())
    }
}

/// Start the daemon at log-in, and now.
pub fn install() -> Result<(), String> {
    let exe = executable()?;
    let exe = exe.to_string_lossy();

    if cfg!(target_os = "macos") {
        let home = dirs::home_dir().ok_or("No home folder.")?;
        let agents = home.join("Library/LaunchAgents");
        let plist = agents.join(format!("{LABEL}.plist"));
        let log = settings::dir().join("daemon.log");
        std::fs::create_dir_all(&agents).map_err(|error| error.to_string())?;
        std::fs::create_dir_all(settings::dir()).map_err(|error| error.to_string())?;
        std::fs::write(&plist, launchd_plist(&exe, &log.to_string_lossy()))
            .map_err(|error| error.to_string())?;

        let domain = format!("gui/{}", uid());
        let _ = run_quietly("launchctl", &["bootout", &domain, &plist.to_string_lossy()]);
        run_quietly(
            "launchctl",
            &["bootstrap", &domain, &plist.to_string_lossy()],
        )?;
    } else if cfg!(windows) {
        let task = format!("\"{exe}\" daemon");
        run_quietly(
            "schtasks",
            &[
                "/Create", "/F", "/SC", "ONLOGON", "/TN", "OneDrop", "/TR", &task,
            ],
        )?;
        run_quietly("schtasks", &["/Run", "/TN", "OneDrop"])?;
    } else {
        let units = dirs::config_dir()
            .ok_or("No config folder.")?
            .join("systemd/user");
        std::fs::create_dir_all(&units).map_err(|error| error.to_string())?;
        std::fs::write(units.join("onedrop.service"), systemd_unit(&exe))
            .map_err(|error| error.to_string())?;
        run_quietly("systemctl", &["--user", "daemon-reload"])?;
        run_quietly(
            "systemctl",
            &["--user", "enable", "--now", "onedrop.service"],
        )?;
    }

    crate::ui::ok("`onedrop daemon` now runs in the background and starts when you log in.");

    Ok(())
}

/// Stop starting it at log-in, and stop it.
pub fn uninstall() -> Result<(), String> {
    if cfg!(target_os = "macos") {
        let plist = dirs::home_dir()
            .ok_or("No home folder.")?
            .join(format!("Library/LaunchAgents/{LABEL}.plist"));
        let _ = run_quietly(
            "launchctl",
            &[
                "bootout",
                &format!("gui/{}", uid()),
                &plist.to_string_lossy(),
            ],
        );
        let _ = std::fs::remove_file(plist);
    } else if cfg!(windows) {
        let _ = run_quietly("schtasks", &["/End", "/TN", "OneDrop"]);
        let _ = run_quietly("schtasks", &["/Delete", "/F", "/TN", "OneDrop"]);
    } else {
        let _ = run_quietly(
            "systemctl",
            &["--user", "disable", "--now", "onedrop.service"],
        );
        if let Some(config) = dirs::config_dir() {
            let _ = std::fs::remove_file(config.join("systemd/user/onedrop.service"));
        }
    }

    crate::ui::ok("`onedrop daemon` no longer runs in the background.");

    Ok(())
}

fn uid() -> String {
    Command::new("id")
        .arg("-u")
        .output()
        .ok()
        .map(|output| String::from_utf8_lossy(&output.stdout).trim().to_string())
        .unwrap_or_else(|| "501".into())
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn service_files_run_the_daemon() {
        let plist = launchd_plist("/opt/homebrew/bin/onedrop", "/Users/a & b/daemon.log");
        assert!(plist.contains(
            "<string>/opt/homebrew/bin/onedrop</string>\n        <string>daemon</string>"
        ));
        assert!(plist.contains("/Users/a &amp; b/daemon.log"));
        assert!(plist.contains("<key>KeepAlive</key>"));

        let unit = systemd_unit("/home/a/.local/bin/onedrop");
        assert!(unit.contains("ExecStart=\"/home/a/.local/bin/onedrop\" daemon"));
        assert!(unit.contains("WantedBy=default.target"));
    }
}
