//! `onedrop agents` (WT-008): tell the developer's coding agents about OneDrop, once per computer and never in a
//! repository. Claude Code gets OneDrop's plugin (its session-start hook, the skill and `onedrop mcp`), written from
//! this binary into the settings folder as a local plugin marketplace; Codex and Cursor get `onedrop mcp` in their own
//! settings and the same skill. A newer `onedrop` brings the plugin up to date (the daemon checks on start).

use crate::VERSION;
use onedrop_core::settings;
use serde_json::{json, Value};
use std::path::{Path, PathBuf};
use std::process::Command;

/// The plugin, as in desktop/claude-plugin.
const PLUGIN_FILES: &[(&str, &[u8])] = &[
    (
        ".claude-plugin/marketplace.json",
        include_bytes!("../../claude-plugin/.claude-plugin/marketplace.json"),
    ),
    (
        ".claude-plugin/plugin.json",
        include_bytes!("../../claude-plugin/.claude-plugin/plugin.json"),
    ),
    (
        ".claude-plugin/icon.png",
        include_bytes!("../../claude-plugin/.claude-plugin/icon.png"),
    ),
    (
        "hooks/hooks.json",
        include_bytes!("../../claude-plugin/hooks/hooks.json"),
    ),
    (".mcp.json", include_bytes!("../../claude-plugin/.mcp.json")),
    (
        "skills/onedrop/SKILL.md",
        include_bytes!("../../claude-plugin/skills/onedrop/SKILL.md"),
    ),
];

/// The skill, for agents other than Claude Code.
const SKILL: &str = include_str!("../../claude-plugin/skills/onedrop/SKILL.md");

fn plugin_dir() -> PathBuf {
    settings::dir().join("claude-plugin")
}

fn record_path() -> PathBuf {
    settings::dir().join("agents.json")
}

/// Whether `onedrop agents` ran on this computer.
pub fn installed() -> bool {
    record_path().exists()
}

/// The version the agents were set up with, if they were.
fn installed_version() -> Option<String> {
    let record: Value = serde_json::from_slice(&std::fs::read(record_path()).ok()?).ok()?;

    record.get("version")?.as_str().map(str::to_owned)
}

/// Write the plugin into `dir`, with this binary's version in its manifests.
pub fn write_plugin(dir: &Path) -> Result<(), String> {
    for (path, contents) in PLUGIN_FILES {
        let target = dir.join(path);
        std::fs::create_dir_all(target.parent().expect("a folder"))
            .map_err(|error| error.to_string())?;

        let contents = if path.ends_with(".json") && path.starts_with(".claude-plugin/") {
            versioned(contents)?
        } else {
            contents.to_vec()
        };

        std::fs::write(&target, contents)
            .map_err(|error| format!("{}: {error}", target.display()))?;
    }

    Ok(())
}

/// A manifest with `version` (and the marketplace's `metadata.version`) set to this binary's.
fn versioned(contents: &[u8]) -> Result<Vec<u8>, String> {
    let mut manifest: Value =
        serde_json::from_slice(contents).map_err(|error| error.to_string())?;

    if manifest.get("version").is_some() {
        manifest["version"] = json!(VERSION);
    }

    if let Some(metadata) = manifest.get_mut("metadata").and_then(Value::as_object_mut) {
        metadata.insert("version".into(), json!(VERSION));
    }

    if let Some(plugins) = manifest.get_mut("plugins").and_then(Value::as_array_mut) {
        for plugin in plugins {
            if let Some(plugin) = plugin.as_object_mut() {
                plugin.insert("version".into(), json!(VERSION));
            }
        }
    }

    serde_json::to_vec_pretty(&manifest).map_err(|error| error.to_string())
}

fn found(program: &str) -> bool {
    Command::new(program)
        .arg("--version")
        .output()
        .is_ok_and(|output| output.status.success())
}

fn run(program: &str, args: &[&str]) -> Result<(), String> {
    let output = Command::new(program)
        .args(args)
        .output()
        .map_err(|error| format!("{program}: {error}"))?;

    if output.status.success() {
        Ok(())
    } else {
        Err(format!(
            "`{program} {}` failed: {}",
            args.join(" "),
            String::from_utf8_lossy(&output.stderr).trim()
        ))
    }
}

/// Claude Code: the plugin through a marketplace in the settings folder.
fn claude(update: bool) -> Result<(), String> {
    let dir = plugin_dir();
    write_plugin(&dir)?;
    let dir = dir.to_string_lossy().into_owned();

    if update {
        run("claude", &["plugin", "marketplace", "update", "onedrop"])?;
        run("claude", &["plugin", "update", "onedrop@onedrop"])
    } else {
        // Added before: refresh it instead.
        if run("claude", &["plugin", "marketplace", "add", &dir]).is_err() {
            run("claude", &["plugin", "marketplace", "update", "onedrop"])?;
        }

        run("claude", &["plugin", "install", "onedrop@onedrop"])
    }
}

/// Codex: the MCP server in its settings, and the skill in its skills folder.
fn codex() -> Result<(), String> {
    let _ = run("codex", &["mcp", "remove", "onedrop"]);
    run("codex", &["mcp", "add", "onedrop", "--", "onedrop", "mcp"])?;
    write_skill(
        &dirs::home_dir()
            .unwrap_or_default()
            .join(".codex/skills/onedrop"),
    )
}

fn write_skill(dir: &Path) -> Result<(), String> {
    std::fs::create_dir_all(dir).map_err(|error| error.to_string())?;
    std::fs::write(dir.join("SKILL.md"), SKILL).map_err(|error| error.to_string())
}

/// Cursor: `onedrop mcp` merged into ~/.cursor/mcp.json, keeping its other servers.
pub fn cursor(home: &Path) -> Result<(), String> {
    let folder = home.join(".cursor");
    let file = folder.join("mcp.json");
    let mut config: Value = std::fs::read(&file)
        .ok()
        .and_then(|bytes| serde_json::from_slice(&bytes).ok())
        .unwrap_or_else(|| json!({}));

    if !config.is_object() {
        return Err(format!(
            "{} isn't a JSON object; leaving it alone.",
            file.display()
        ));
    }

    if !config.get("mcpServers").is_some_and(Value::is_object) {
        config["mcpServers"] = json!({});
    }

    config["mcpServers"]["onedrop"] = json!({ "command": "onedrop", "args": ["mcp"] });

    std::fs::create_dir_all(&folder).map_err(|error| error.to_string())?;
    std::fs::write(&file, serde_json::to_vec_pretty(&config).expect("JSON"))
        .map_err(|error| error.to_string())?;
    write_skill(&folder.join("skills/onedrop"))
}

/// Set up every agent found. `loud`: say what happened to each, including ones not found.
pub fn install(loud: bool) -> Result<(), String> {
    let home = dirs::home_dir().unwrap_or_default();
    let mut done = vec![];
    let mut failed = vec![];

    if found("claude") {
        match claude(false) {
            Ok(()) => done.push("Claude Code (OneDrop's plugin)"),
            Err(error) => failed.push(format!("Claude Code: {error}")),
        }
    } else if loud {
        crate::ui::note("Claude Code isn't installed; skipped.");
    }

    if found("codex") {
        match codex() {
            Ok(()) => done.push("Codex (onedrop mcp and the skill)"),
            Err(error) => failed.push(format!("Codex: {error}")),
        }
    } else if loud {
        crate::ui::note("Codex isn't installed; skipped.");
    }

    if home.join(".cursor").is_dir() {
        match cursor(&home) {
            Ok(()) => done.push("Cursor (onedrop mcp and the skill)"),
            Err(error) => failed.push(format!("Cursor: {error}")),
        }
    } else if loud {
        crate::ui::note("Cursor isn't installed; skipped.");
    }

    let _ = std::fs::create_dir_all(settings::dir());
    let _ = std::fs::write(record_path(), json!({ "version": VERSION }).to_string());

    for agent in &done {
        crate::ui::ok(format!("Set up {agent}."));
    }

    for failure in &failed {
        crate::ui::error(failure);
    }

    if done.is_empty() && failed.is_empty() {
        crate::ui::warn("No agents found. For others, add `onedrop mcp` as an MCP server (stdio).");
    }

    if failed.is_empty() {
        Ok(())
    } else {
        Err("Some agents couldn't be set up.".into())
    }
}

/// After an upgrade: bring Claude Code's plugin up to date (only when agents were set up with an older version).
pub fn update_if_outdated() {
    match installed_version() {
        Some(version) if version != VERSION => {
            if found("claude") && plugin_dir().exists() {
                let _ = claude(true);
            }

            let _ = std::fs::write(record_path(), json!({ "version": VERSION }).to_string());
        }
        _ => {}
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn the_plugin_is_written_with_this_version() {
        let folder = tempfile::tempdir().unwrap();
        write_plugin(folder.path()).unwrap();

        let plugin: Value = serde_json::from_slice(
            &std::fs::read(folder.path().join(".claude-plugin/plugin.json")).unwrap(),
        )
        .unwrap();
        let marketplace: Value = serde_json::from_slice(
            &std::fs::read(folder.path().join(".claude-plugin/marketplace.json")).unwrap(),
        )
        .unwrap();

        assert_eq!(plugin["version"], VERSION);
        assert_eq!(plugin["name"], "onedrop");
        assert_eq!(marketplace["name"], "onedrop");
        assert_eq!(marketplace["plugins"][0]["version"], VERSION);
        assert!(folder.path().join("skills/onedrop/SKILL.md").exists());
        assert!(folder.path().join("hooks/hooks.json").exists());
    }

    #[test]
    fn cursor_keeps_its_other_servers() {
        let home = tempfile::tempdir().unwrap();
        std::fs::create_dir_all(home.path().join(".cursor")).unwrap();
        std::fs::write(
            home.path().join(".cursor/mcp.json"),
            r#"{"mcpServers":{"sentry":{"url":"https://mcp.sentry.dev/mcp"}},"other":1}"#,
        )
        .unwrap();

        cursor(home.path()).unwrap();
        cursor(home.path()).unwrap();

        let config: Value =
            serde_json::from_slice(&std::fs::read(home.path().join(".cursor/mcp.json")).unwrap())
                .unwrap();
        assert_eq!(
            config["mcpServers"]["sentry"]["url"],
            "https://mcp.sentry.dev/mcp"
        );
        assert_eq!(
            config["mcpServers"]["onedrop"],
            json!({ "command": "onedrop", "args": ["mcp"] })
        );
        assert_eq!(config["other"], 1);
        assert!(home.path().join(".cursor/skills/onedrop/SKILL.md").exists());
    }

    #[test]
    fn a_broken_cursor_config_is_left_alone() {
        let home = tempfile::tempdir().unwrap();
        std::fs::create_dir_all(home.path().join(".cursor")).unwrap();
        std::fs::write(home.path().join(".cursor/mcp.json"), "[1]").unwrap();

        assert!(cursor(home.path()).is_err());
        assert_eq!(
            std::fs::read_to_string(home.path().join(".cursor/mcp.json")).unwrap(),
            "[1]"
        );
    }
}
