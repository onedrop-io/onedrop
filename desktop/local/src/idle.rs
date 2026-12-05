//! Sandboxes on this computer sleep when nobody uses them (DESK-010, SBX-007), as hosted ones do. The server says how
//! long each stays awake on every wake (its deadline, in seconds from now, so the two clocks needn't agree); once that
//! passes the app freezes it (`docker pause`, memory kept) and, `stop_after` seconds later, stops it (memory freed).
//! The server decides; the app only keeps the time, since a hosted server (Laravel Cloud) can't run a sweep every
//! few seconds. A container the server never gave a deadline (an older server, or one made before this app started)
//! is left alone until it does.

use crate::docker;
use std::collections::HashMap;
use std::sync::{Mutex, OnceLock};
use std::time::{Duration, Instant};

/// How often deadlines are checked.
const TICK: Duration = Duration::from_secs(15);

#[derive(Debug, Clone, PartialEq)]
struct Deadline {
    /// Awake until then.
    until: Instant,
    /// Stopped this long after it's frozen; zero never stops it.
    stop_after: Duration,
    /// When it was frozen, by the server's say or its deadline passing.
    frozen_at: Option<Instant>,
    stopped: bool,
    /// Commands running in it now: it isn't frozen under them.
    running: u32,
}

fn deadlines() -> &'static Mutex<HashMap<String, Deadline>> {
    static DEADLINES: OnceLock<Mutex<HashMap<String, Deadline>>> = OnceLock::new();

    DEADLINES.get_or_init(Default::default)
}

/// Whether the container's time awake is up, or unknown (so the server may have called it asleep): a wake then
/// says it woke, and the workspace reconnects its Shells and reloads a preview on the "asleep" notice.
pub fn due(id: &str) -> bool {
    due_at(&deadlines().lock().unwrap(), id, Instant::now())
}

fn due_at(map: &HashMap<String, Deadline>, id: &str, now: Instant) -> bool {
    map.get(id)
        .is_none_or(|deadline| deadline.frozen_at.is_some() || deadline.until <= now)
}

/// The server keeps it awake `seconds` more (a wake). Set before it's woken, so a tick between the two can't freeze it.
pub fn awake(id: &str, seconds: u64, stop_after: u64) {
    let mut map = deadlines().lock().unwrap();
    let running = map.get(id).map_or(0, |deadline| deadline.running);

    map.insert(
        id.to_string(),
        Deadline {
            until: Instant::now() + Duration::from_secs(seconds),
            stop_after: Duration::from_secs(stop_after),
            frozen_at: None,
            stopped: false,
            running,
        },
    );
}

/// The server put it to sleep now (it was frozen).
pub fn asleep(id: &str, stop_after: u64) {
    let mut map = deadlines().lock().unwrap();
    let now = Instant::now();
    let running = map.get(id).map_or(0, |deadline| deadline.running);

    map.insert(
        id.to_string(),
        Deadline {
            until: now,
            stop_after: Duration::from_secs(stop_after),
            frozen_at: Some(now),
            stopped: false,
            running,
        },
    );
}

/// What Docker says the container is doing, as listed at `at`, for a clock that didn't start or stop it itself (LOCAL-005):
/// one running that this clock thinks asleep or never saw (woken by a command, `docker start`, or running before this
/// process) gets `seconds` awake; one paused that it never saw, or whose time is up, is asleep from now, so it's stopped
/// `stop_after` later; a stopped one is forgotten. A listing older than this clock's own freeze changes nothing.
pub fn observed(id: &str, state: &str, at: Instant, seconds: u64, stop_after: u64) {
    let deadline = deadlines().lock().unwrap().get(id).cloned();

    match state {
        "running" => {
            let asleep = deadline
                .as_ref()
                .is_none_or(|deadline| deadline.frozen_at.is_some_and(|frozen| frozen < at));

            if asleep {
                awake(id, seconds, stop_after);
            }
        }
        "paused" => {
            let unseen = deadline
                .as_ref()
                .is_none_or(|deadline| deadline.frozen_at.is_none() && deadline.until <= at);

            if unseen {
                asleep(id, stop_after);
            }
        }
        _ => forget(id),
    }
}

/// The container is gone.
pub fn forget(id: &str) {
    deadlines().lock().unwrap().remove(id);
}

/// A command runs in the container until this is dropped; it isn't frozen meanwhile. One that had to wake it from
/// sleep leaves it to be frozen again on the next tick, as it was.
pub struct Running(String);

pub fn running(id: &str) -> Running {
    if let Some(deadline) = deadlines().lock().unwrap().get_mut(id) {
        deadline.running += 1;
    }

    Running(id.to_string())
}

impl Drop for Running {
    fn drop(&mut self) {
        if let Some(deadline) = deadlines().lock().unwrap().get_mut(&self.0) {
            deadline.running = deadline.running.saturating_sub(1);
            // Woken for the command (exec wakes a frozen container): frozen again by the next tick.
            if deadline.frozen_at.is_some() {
                deadline.frozen_at = None;
                deadline.stopped = false;
            }
        }
    }
}

#[derive(Debug, PartialEq)]
enum Step {
    Freeze(String),
    Stop(String),
}

/// What's due now: freezing the ones whose time is up, stopping the ones frozen for `stop_after`.
fn steps(map: &HashMap<String, Deadline>, now: Instant) -> Vec<Step> {
    let mut steps: Vec<Step> = map
        .iter()
        .filter(|(_, deadline)| deadline.running == 0)
        .filter_map(|(id, deadline)| match deadline.frozen_at {
            None if deadline.until <= now => Some(Step::Freeze(id.clone())),
            Some(frozen)
                if !deadline.stopped
                    && !deadline.stop_after.is_zero()
                    && frozen + deadline.stop_after <= now =>
            {
                Some(Step::Stop(id.clone()))
            }
            _ => None,
        })
        .collect();
    steps.sort_by(|a, b| format!("{a:?}").cmp(&format!("{b:?}")));

    steps
}

/// Freeze and stop what's due.
async fn tick() {
    let now = Instant::now();
    let due = steps(&deadlines().lock().unwrap(), now);

    for step in due {
        match step {
            Step::Freeze(id) => {
                if let Err(error) = docker::suspend(&id).await {
                    if error.contains("No such container") {
                        forget(&id);
                    }
                    continue;
                }

                let renewed = {
                    let mut map = deadlines().lock().unwrap();
                    match map.get_mut(&id) {
                        // Woken while it froze (a wake came in): wake it again.
                        Some(deadline)
                            if deadline.until > Instant::now() || deadline.running > 0 =>
                        {
                            true
                        }
                        Some(deadline) => {
                            deadline.frozen_at = Some(now);
                            false
                        }
                        None => false,
                    }
                };

                if renewed {
                    let _ = docker::wake(&id).await;
                }
            }
            Step::Stop(id) => {
                if docker::stop(&id).await.is_err() {
                    continue;
                }

                let woken = {
                    let mut map = deadlines().lock().unwrap();
                    match map.get_mut(&id) {
                        // A wake since starts it again; only a still-frozen one is marked.
                        Some(deadline) if deadline.frozen_at.is_some() => {
                            deadline.stopped = true;
                            false
                        }
                        Some(_) => true,
                        None => false,
                    }
                };

                if woken {
                    let _ = docker::wake(&id).await;
                }
            }
        }
    }
}

/// Check deadlines for as long as this computer runs its sandboxes (spawn it on the runtime).
pub async fn run() {
    let mut interval = tokio::time::interval(TICK);

    loop {
        interval.tick().await;
        tick().await;
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn deadline(until: Instant, frozen_at: Option<Instant>, stop_after: u64) -> Deadline {
        Deadline {
            until,
            stop_after: Duration::from_secs(stop_after),
            frozen_at,
            stopped: false,
            running: 0,
        }
    }

    #[test]
    fn freezes_once_the_time_is_up_and_stops_after_stop_after() {
        let now = Instant::now();
        let mut map = HashMap::new();
        map.insert(
            "onedrop-project-1-a".to_string(),
            deadline(now + Duration::from_secs(30), None, 300),
        );
        map.insert(
            "onedrop-project-2-b".to_string(),
            deadline(now - Duration::from_secs(1), None, 300),
        );
        map.insert(
            "onedrop-project-3-c".to_string(),
            deadline(now, Some(now - Duration::from_secs(301)), 300),
        );
        map.insert(
            "onedrop-project-4-d".to_string(),
            deadline(now, Some(now - Duration::from_secs(301)), 0),
        );

        assert_eq!(
            steps(&map, now),
            vec![
                Step::Freeze("onedrop-project-2-b".into()),
                Step::Stop("onedrop-project-3-c".into())
            ]
        );
    }

    #[test]
    fn never_freezes_one_running_a_command() {
        let now = Instant::now();
        let mut map = HashMap::new();
        let mut busy = deadline(now - Duration::from_secs(1), None, 300);
        busy.running = 1;
        map.insert("onedrop-project-1-a".to_string(), busy);

        assert!(steps(&map, now).is_empty());
    }

    #[test]
    fn what_docker_says_brings_the_clock_in_line() {
        let id = "onedrop-local-idle-test-main";
        let before = Instant::now();

        // Running unseen (woken by `up` or a command): awake for its time.
        observed(id, "running", before, 30, 600);
        assert!(!due(id));

        // Frozen by the clock after the listing was taken: the stale listing changes nothing.
        asleep(id, 600);
        observed(id, "running", before, 30, 600);
        assert!(due(id));

        // Running after the clock froze it (unfrozen elsewhere): awake again.
        observed(id, "running", Instant::now(), 30, 600);
        assert!(!due(id));

        // Paused while its time isn't up (a copy freezes the main checkout's): left to the clock.
        observed(id, "paused", Instant::now(), 30, 600);
        assert!(!due(id));

        // Stopped: forgotten.
        observed(id, "exited", Instant::now(), 30, 600);
        assert!(!deadlines().lock().unwrap().contains_key(id));

        // Paused and never seen: asleep, so it's stopped later.
        observed(id, "paused", Instant::now(), 30, 600);
        assert!(deadlines().lock().unwrap()[id].frozen_at.is_some());
        forget(id);
    }

    #[test]
    fn a_wake_says_it_woke_when_the_time_was_up_or_unknown() {
        let now = Instant::now();
        let mut map = HashMap::new();
        map.insert(
            "onedrop-project-1-a".to_string(),
            deadline(now + Duration::from_secs(30), None, 300),
        );
        map.insert(
            "onedrop-project-2-b".to_string(),
            deadline(now - Duration::from_secs(1), None, 300),
        );

        assert!(!due_at(&map, "onedrop-project-1-a", now));
        assert!(due_at(&map, "onedrop-project-2-b", now));
        assert!(due_at(&map, "onedrop-project-3-c", now));
    }
}
