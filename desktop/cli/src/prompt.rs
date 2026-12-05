//! Asking in the terminal, with a default when there's no terminal to ask in (an agent, a script).

use crate::ui;
use onedrop_core::api::{Named, Project};
use onedrop_core::linking::Chooser;
use onedrop_core::settings::RunsOn;
use std::io::{BufRead, IsTerminal, Write};

/// Whether someone can answer.
pub fn interactive() -> bool {
    std::io::stdin().is_terminal() && std::io::stderr().is_terminal()
}

fn ask(question: &str) -> Option<String> {
    if !interactive() {
        return None;
    }

    eprint!("{question} ");
    let _ = std::io::stderr().flush();
    let mut answer = String::new();
    std::io::stdin().lock().read_line(&mut answer).ok()?;

    Some(answer.trim().to_string())
}

/// Yes or no, `default` when there's nobody to ask or no answer.
pub fn confirm(question: &str, default: bool) -> bool {
    match ask(&ui::confirm_prompt(question, default))
        .as_deref()
        .map(str::to_ascii_lowercase)
    {
        Some(answer) if answer.starts_with('y') => true,
        Some(answer) if answer.starts_with('n') => false,
        _ => default,
    }
}

/// Pick one of `options` with the arrow keys, or by number where the terminal can't; `default` when there's nobody
/// to ask.
pub fn choose(question: &str, options: &[String], default: usize) -> usize {
    if !interactive() || options.len() < 2 {
        return default;
    }

    if let Some(chosen) = ui::select(question, options, default) {
        return chosen;
    }

    eprintln!("{}", ui::ask_prompt(question));
    for (index, option) in options.iter().enumerate() {
        eprintln!("  {} {option}", ui::dim(format!("{}.", index + 1)));
    }

    loop {
        match ask(&ui::dim(format!(
            "Choose 1-{} [{}]:",
            options.len(),
            default + 1
        ))) {
            Some(answer) if answer.is_empty() => return default,
            Some(answer) => match answer.parse::<usize>() {
                Ok(number) if (1..=options.len()).contains(&number) => return number - 1,
                _ => ui::warn("That isn't one of the numbers."),
            },
            None => return default,
        }
    }
}

/// `onedrop link`'s questions.
pub struct Terminal;

impl Chooser for Terminal {
    fn project(&self, found: &[Project]) -> Option<usize> {
        let mut options: Vec<String> = found
            .iter()
            .map(|project| format!("{} ({})", project.name, project.organization.name))
            .collect();
        options.push("A new project".into());

        let chosen = choose("This repository is already a OneDrop project:", &options, 0);

        (chosen < found.len()).then_some(chosen)
    }

    fn organization(&self, organizations: &[Named]) -> usize {
        let options: Vec<String> = organizations
            .iter()
            .map(|organization| organization.name.clone())
            .collect();

        choose(
            "Which organization should the new project be in?",
            &options,
            0,
        )
    }

    fn runs_on(&self) -> RunsOn {
        let options = vec![
            "OneDrop's cloud (nothing runs on this computer)".to_string(),
            "This computer, in its Docker".to_string(),
        ];

        match choose("Where should it run?", &options, 0) {
            1 => RunsOn::Computer,
            _ => RunsOn::Cloud,
        }
    }
}
