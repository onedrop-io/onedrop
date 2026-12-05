//! How `onedrop` looks in a terminal (WT-001): color, symbols, spinners, menus and links. Only on a terminal, and
//! never with `NO_COLOR`: piped into a file, a script or an agent, every line is plain text (`CLICOLOR_FORCE` forces
//! color). What agents read (`onedrop context`, `onedrop mcp`, `--json`) never goes through here.

use crossterm::cursor;
use crossterm::event::{self, Event, KeyCode, KeyEventKind, KeyModifiers};
use crossterm::style::{Color, Stylize};
use crossterm::terminal::{self, ClearType};
use crossterm::{execute, queue};
use std::fmt::Display;
use std::io::{IsTerminal, Write};
use std::sync::atomic::{AtomicBool, Ordering};
use std::sync::{Arc, Mutex};
use std::thread::JoinHandle;
use std::time::Duration;

/// Whether a stream gets color.
fn colors(is_terminal: bool) -> bool {
    if std::env::var_os("NO_COLOR").is_some_and(|value| !value.is_empty()) {
        return false;
    }

    if std::env::var_os("CLICOLOR_FORCE").is_some_and(|value| value != "0") {
        return true;
    }

    is_terminal && std::env::var("TERM").map_or(true, |term| term != "dumb")
}

/// Set while printing output to stdout (`onedrop status`), so styling follows stdout instead of stderr.
static TO_STDOUT: AtomicBool = AtomicBool::new(false);

/// Whether what's being printed gets color: messages on stderr, or output on stdout inside `output()`.
pub fn color() -> bool {
    if TO_STDOUT.load(Ordering::Relaxed) {
        return color_out();
    }

    colors(std::io::stderr().is_terminal())
}

/// Print output to stdout, styled for stdout (plain when piped).
pub fn output(print: impl FnOnce()) {
    TO_STDOUT.store(true, Ordering::Relaxed);
    print();
    TO_STDOUT.store(false, Ordering::Relaxed);
}

/// Whether output (stdout) gets color.
pub fn color_out() -> bool {
    colors(std::io::stdout().is_terminal())
}

/// OneDrop's blue, in 24-bit color where the terminal has it.
fn accent() -> Color {
    let truecolor = std::env::var("COLORTERM")
        .is_ok_and(|value| value.contains("truecolor") || value.contains("24bit"));

    if truecolor {
        Color::Rgb {
            r: 59,
            g: 139,
            b: 255,
        }
    } else {
        Color::AnsiValue(33)
    }
}

fn paint(text: impl Display, on: bool, style: impl Fn(String) -> String) -> String {
    let text = text.to_string();

    if on {
        style(text)
    } else {
        text
    }
}

pub fn bold(text: impl Display) -> String {
    paint(text, color(), |text| text.bold().to_string())
}

pub fn dim(text: impl Display) -> String {
    paint(text, color(), |text| text.dim().to_string())
}

pub fn green(text: impl Display) -> String {
    paint(text, color(), |text| text.green().to_string())
}

pub fn yellow(text: impl Display) -> String {
    paint(text, color(), |text| text.yellow().to_string())
}

pub fn red(text: impl Display) -> String {
    paint(text, color(), |text| text.red().to_string())
}

pub fn blue(text: impl Display) -> String {
    paint(text, color(), |text| text.with(accent()).to_string())
}

/// An address someone may click: underlined, and a terminal hyperlink (OSC 8) where color is on.
fn hyperlink(url: &str, on: bool) -> String {
    if on {
        format!(
            "\x1b]8;;{url}\x1b\\{}\x1b]8;;\x1b\\",
            url.with(accent()).underlined()
        )
    } else {
        url.to_string()
    }
}

/// A link in a message (stderr).
pub fn link(url: &str) -> String {
    hyperlink(url, color())
}

/// A link printed as output (stdout), plain when piped so `$(onedrop url)` stays an address.
pub fn link_out(url: &str) -> String {
    hyperlink(url, color_out())
}

/// The mark in front of what the command says about itself.
pub fn brand() -> String {
    paint("◆ onedrop", color(), |text| {
        text.with(accent()).bold().to_string()
    })
}

/// A message with its `commands` highlighted (in backticks, as messages from `onedrop_core` write them).
pub fn rich(message: impl Display) -> String {
    let message = message.to_string();

    if !color() {
        return message;
    }

    message
        .split('`')
        .enumerate()
        .map(|(index, part)| {
            if index % 2 == 1 {
                part.with(accent()).bold().to_string()
            } else {
                part.to_string()
            }
        })
        .collect()
}

/// Something that worked.
pub fn ok(message: impl Display) {
    eprintln!("{} {}", green("✓"), rich(message));
}

/// Something to know.
pub fn note(message: impl Display) {
    eprintln!("{} {}", dim("›"), rich(message));
}

/// Something that needs doing.
pub fn warn(message: impl Display) {
    eprintln!("{} {}", yellow("!"), rich(message));
}

/// Why the command failed.
pub fn error(message: impl Display) {
    if color() {
        eprintln!("{} {}", "✗".red().bold(), rich(message));
    } else {
        eprintln!("onedrop: {message}");
    }
}

/// Text padded to `width` visible characters, then styled (padding after styling would count the escape codes).
pub fn pad(text: &str, width: usize) -> String {
    let count = text.chars().count();

    if count >= width {
        let cut: String = text.chars().take(width.saturating_sub(1)).collect();
        format!("{cut}…")
    } else {
        format!("{text}{}", " ".repeat(width - count))
    }
}

/// How a task's copy is doing: its dot's color.
pub fn dot(state: &str) -> String {
    let dot = "●";

    match state {
        "awake" => green(dot),
        "starting" | "sending" | "waiting" => yellow(dot),
        "failed" | "offline" => red(dot),
        _ => dim(dot),
    }
}

/// A spinner on stderr while something takes a while, or the message once without a terminal.
pub struct Spinner {
    running: Arc<AtomicBool>,
    message: Arc<Mutex<String>>,
    thread: Option<JoinHandle<()>>,
}

const FRAMES: [&str; 10] = ["⠋", "⠙", "⠹", "⠸", "⠼", "⠴", "⠦", "⠧", "⠇", "⠏"];

impl Spinner {
    pub fn start(message: impl Into<String>) -> Self {
        let message = Arc::new(Mutex::new(message.into()));
        let running = Arc::new(AtomicBool::new(true));

        if !color() {
            eprintln!("{}", message.lock().map(|m| m.clone()).unwrap_or_default());

            return Spinner {
                running,
                message,
                thread: None,
            };
        }

        let thread = {
            let running = running.clone();
            let message = message.clone();

            std::thread::spawn(move || {
                let mut err = std::io::stderr();
                let _ = execute!(err, cursor::Hide);

                for frame in FRAMES.iter().cycle() {
                    if !running.load(Ordering::Relaxed) {
                        break;
                    }

                    let text = message.lock().map(|m| m.clone()).unwrap_or_default();
                    let _ = write!(err, "\r{} {text}", frame.with(accent()));
                    let _ = queue!(err, terminal::Clear(ClearType::UntilNewLine));
                    let _ = err.flush();
                    std::thread::sleep(Duration::from_millis(80));
                }

                let _ = write!(err, "\r");
                let _ = execute!(err, terminal::Clear(ClearType::CurrentLine), cursor::Show);
            })
        };

        Spinner {
            running,
            message,
            thread: Some(thread),
        }
    }

    /// Say what it's doing now (printed on its own line without a terminal).
    pub fn set(&self, text: impl Into<String>) {
        let text = text.into();

        if self.thread.is_none() {
            eprintln!("{text}");
        }

        if let Ok(mut message) = self.message.lock() {
            *message = text;
        }
    }

    fn stop(&mut self) {
        self.running.store(false, Ordering::Relaxed);

        if let Some(thread) = self.thread.take() {
            let _ = thread.join();
        }
    }

    /// Stop, saying it worked.
    pub fn done(mut self, message: impl Display) {
        self.stop();
        ok(message);
    }

    /// Stop without a word (what follows says it).
    pub fn clear(mut self) {
        self.stop();
    }
}

impl Drop for Spinner {
    fn drop(&mut self) {
        self.stop();
    }
}

/// A question's line.
fn question_line(question: &str) -> String {
    format!("{} {}", blue("?"), bold(question))
}

/// Puts the terminal back however the menu ends.
struct RawMode;

impl Drop for RawMode {
    fn drop(&mut self) {
        let _ = terminal::disable_raw_mode();
        let _ = execute!(std::io::stderr(), cursor::Show);
    }
}

/// Pick one of `options` with the arrow keys (or j/k, or its number) and Enter. Ctrl-C or Esc leaves the command.
/// None when the terminal can't do it, so the caller asks by number instead.
pub fn select(question: &str, options: &[String], default: usize) -> Option<usize> {
    if !color() || terminal::enable_raw_mode().is_err() {
        return None;
    }

    let raw = RawMode;
    let mut err = std::io::stderr();
    let mut current = default.min(options.len().saturating_sub(1));
    let _ = execute!(err, cursor::Hide);
    let _ = write!(
        err,
        "{} {}\r\n",
        question_line(question),
        dim("(↑↓ to move, enter to choose)")
    );

    let draw = |err: &mut std::io::Stderr, current: usize| {
        for (index, option) in options.iter().enumerate() {
            let _ = queue!(err, terminal::Clear(ClearType::CurrentLine));
            let line = if index == current {
                format!(
                    "  {} {}",
                    "❯".with(accent()).bold(),
                    option.as_str().with(accent()).bold()
                )
            } else {
                format!("    {}", option.as_str().dim())
            };
            let _ = write!(err, "{line}\r\n");
        }
        let _ = err.flush();
    };

    draw(&mut err, current);

    let chosen = loop {
        let Ok(Event::Key(key)) = event::read() else {
            continue;
        };

        if key.kind != KeyEventKind::Press {
            continue;
        }

        match key.code {
            KeyCode::Up | KeyCode::Char('k') => {
                current = (current + options.len() - 1) % options.len();
            }
            KeyCode::Down | KeyCode::Char('j') | KeyCode::Tab => {
                current = (current + 1) % options.len();
            }
            KeyCode::Enter => break Some(current),
            KeyCode::Char(digit @ '1'..='9') => {
                let index = digit as usize - '1' as usize;

                if index < options.len() {
                    current = index;
                    break Some(current);
                }
            }
            KeyCode::Esc => break None,
            KeyCode::Char('c') if key.modifiers.contains(KeyModifiers::CONTROL) => break None,
            _ => {}
        }

        let _ = queue!(err, cursor::MoveUp(options.len() as u16));
        draw(&mut err, current);
    };

    // Fold the menu into one line with the answer.
    let _ = queue!(
        err,
        cursor::MoveUp(options.len() as u16 + 1),
        terminal::Clear(ClearType::FromCursorDown)
    );
    drop(raw);

    match chosen {
        Some(index) => {
            eprintln!(
                "{} {} {}",
                question_line(question),
                dim("›"),
                options[index].as_str().with(accent())
            );
            Some(index)
        }
        None => {
            eprintln!("{} {}", question_line(question), red("cancelled"));
            std::process::exit(130);
        }
    }
}

/// A yes-or-no question's prompt.
pub fn confirm_prompt(question: &str, default: bool) -> String {
    let hint = if default { "(Y/n)" } else { "(y/N)" };

    format!("{} {}", question_line(question), dim(hint))
}

/// A question's prompt, for answers typed in.
pub fn ask_prompt(question: &str) -> String {
    question_line(question)
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn pads_by_visible_characters_and_cuts_long_text() {
        assert_eq!(pad("ab", 4), "ab  ");
        assert_eq!(pad("fix-shares-report", 8), "fix-sha…");
        assert_eq!(pad("é", 2), "é ");
    }

    #[test]
    fn a_link_is_plain_without_color() {
        assert_eq!(hyperlink("https://x.test", false), "https://x.test");
        assert!(hyperlink("https://x.test", true).starts_with("\x1b]8;;https://x.test\x1b\\"));
    }
}
