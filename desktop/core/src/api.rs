//! The server's desktop API (DESK-007..011), called with the keychain session's token. The token never goes in a
//! log or an error message.

use crate::session::Session;
use serde::de::DeserializeOwned;
use serde::{Deserialize, Serialize};
use serde_json::{json, Value};
use std::fmt;
use std::sync::Once;
use std::time::Duration;

/// rustls needs a crypto provider for the whole process; the updater installs the same one if it gets there first.
pub fn use_tls() {
    static ONCE: Once = Once::new();

    ONCE.call_once(|| {
        if rustls::crypto::CryptoProvider::get_default().is_none() {
            let _ = rustls::crypto::ring::default_provider().install_default();
        }
    });
}

/// What went wrong with a call: the server's status (none when it couldn't be reached) and something to show.
#[derive(Debug, Clone)]
pub struct ApiError {
    pub status: Option<u16>,
    pub message: String,
}

impl fmt::Display for ApiError {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.write_str(&self.message)
    }
}

impl From<ApiError> for String {
    fn from(error: ApiError) -> Self {
        error.message
    }
}

/// What a tunnel ticket is for.
#[derive(Debug, Clone, Copy, PartialEq)]
pub enum Purpose {
    Forward(u16),
    Ssh,
    Network,
}

impl Purpose {
    /// The body of the ticket request.
    pub fn body(self) -> Value {
        match self {
            Purpose::Forward(port) => json!({ "purpose": "forward", "port": port }),
            Purpose::Ssh => json!({ "purpose": "ssh" }),
            Purpose::Network => json!({ "purpose": "network" }),
        }
    }
}

/// A host on the user's network a project may reach through this computer (DESK-009).
#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct Host {
    pub host: String,
    pub port: u16,
}

/// The computer a project runs on, when it runs on one (DESK-010).
#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct TicketDevice {
    pub id: u64,
    pub container: String,
}

/// A ticket for the sandbox's tunnel. `url` is null for a project on a computer: only that computer connects, to
/// the container's own port.
#[derive(Debug, Clone, Deserialize)]
pub struct Ticket {
    pub url: Option<String>,
    pub ticket: String,
    #[serde(default)]
    pub hosts: Vec<Host>,
    pub device: Option<TicketDevice>,
}

/// This computer's link to the device relay (DESK-010). `url` is absent when the install has no relay.
#[derive(Debug, Clone, Deserialize)]
pub struct DeviceLink {
    pub id: Option<u64>,
    pub name: Option<String>,
    pub url: Option<String>,
    pub image: Option<String>,
}

/// A project the menu bar lists (DESK-011).
#[derive(Debug, Clone, PartialEq, Deserialize)]
pub struct ActiveProject {
    pub id: u64,
    pub name: String,
    pub url: String,
    #[serde(default)]
    pub working: bool,
    pub waiting_for: Option<String>,
}

#[derive(Deserialize)]
struct Activity {
    projects: Vec<ActiveProject>,
}

/// The device id in a Sanctum token (`<token id>|<secret>`), for when the server doesn't say.
pub fn token_id(token: &str) -> Option<u64> {
    token.split_once('|')?.0.parse().ok()
}

/// The server's message in an error answer, else a plain one for its status.
fn error_message(status: u16, body: &str) -> String {
    let message = serde_json::from_str::<Value>(body)
        .ok()
        .and_then(|value| value.get("message")?.as_str().map(str::to_owned))
        .filter(|message| !message.is_empty());

    message.unwrap_or_else(|| match status {
        401 => "The app's sign-in stopped working. Sign in again.".into(),
        403 => "You can't do that in this project.".into(),
        404 => "Not found.".into(),
        _ => format!("The server answered {status}."),
    })
}

/// The signed-in server, as the API sees it.
#[derive(Clone)]
pub struct Api {
    pub server: String,
    token: String,
    client: reqwest::Client,
}

impl Api {
    pub fn new(session: &Session) -> Self {
        use_tls();

        let client = reqwest::Client::builder()
            .user_agent(concat!("OneDrop/", env!("CARGO_PKG_VERSION")))
            .timeout(Duration::from_secs(30))
            .connect_timeout(Duration::from_secs(10))
            .build()
            .expect("an HTTP client");

        Self {
            server: session.server.trim_end_matches('/').to_string(),
            token: session.token.clone(),
            client,
        }
    }

    /// Whether this is the same sign-in.
    pub fn is(&self, session: &Session) -> bool {
        self.server == session.server.trim_end_matches('/') && self.token == session.token
    }

    /// The device id the token carries.
    pub fn token_id(&self) -> Option<u64> {
        token_id(&self.token)
    }

    async fn call<T: DeserializeOwned>(
        &self,
        method: reqwest::Method,
        path: &str,
        body: Option<Value>,
    ) -> Result<(u16, Option<T>, String), ApiError> {
        let mut request = self
            .client
            .request(method, format!("{}{path}", self.server))
            .bearer_auth(&self.token)
            .header("Accept", "application/json");

        if let Some(body) = body {
            request = request.json(&body);
        }

        let response = request.send().await.map_err(|error| ApiError {
            status: None,
            message: format!("Couldn't reach {}: {}", self.server, plain(&error)),
        })?;
        let status = response.status().as_u16();
        let text = response.text().await.unwrap_or_default();

        Ok((status, serde_json::from_str(&text).ok(), text))
    }

    /// POST (or GET) and read a JSON answer, turning error statuses into errors.
    async fn json<T: DeserializeOwned>(
        &self,
        method: reqwest::Method,
        path: &str,
        body: Option<Value>,
    ) -> Result<T, ApiError> {
        let (status, value, text) = self.call::<T>(method, path, body).await?;

        if !(200..300).contains(&status) {
            return Err(ApiError {
                status: Some(status),
                message: error_message(status, &text),
            });
        }

        value.ok_or_else(|| ApiError {
            status: Some(status),
            message: "The server's answer wasn't understood. It may be older than the app.".into(),
        })
    }

    /// A ticket for the project's tunnel.
    pub async fn ticket(&self, project: u64, purpose: Purpose) -> Result<Ticket, ApiError> {
        self.json(
            reqwest::Method::POST,
            &format!("/api/v1/desktop/projects/{project}/tunnel"),
            Some(purpose.body()),
        )
        .await
    }

    /// The relay link for this computer. A 404 still says who the computer is, with no `url`.
    pub async fn device(&self) -> Result<DeviceLink, ApiError> {
        let (status, value, text) = self
            .call::<DeviceLink>(
                reqwest::Method::POST,
                "/api/v1/desktop/device",
                Some(json!({})),
            )
            .await?;

        match (status, value) {
            (200..=299, Some(link)) => Ok(link),
            (404, Some(link)) => Ok(DeviceLink { url: None, ..link }),
            (404, None) => Ok(DeviceLink {
                id: None,
                name: None,
                url: None,
                image: None,
            }),
            _ => Err(ApiError {
                status: Some(status),
                message: error_message(status, &text),
            }),
        }
    }

    /// The projects working or waiting for the user.
    pub async fn activity(&self) -> Result<Vec<ActiveProject>, ApiError> {
        let activity: Activity = self
            .json(reqwest::Method::GET, "/api/v1/desktop/activity", None)
            .await?;

        Ok(activity.projects)
    }

    /// Add this computer's SSH key to the user's keys (DESK-008).
    pub async fn add_ssh_key(&self, public_key: &str) -> Result<(), ApiError> {
        self.json::<Value>(
            reqwest::Method::POST,
            "/api/v1/desktop/ssh-key",
            Some(json!({ "public_key": public_key })),
        )
        .await
        .map(|_| ())
    }
}

/// The server's worktree API (WT-001..009; docs/plans/worktrees.md, "API").
impl Api {
    /// Who's signed in, this computer, and the organizations they're in.
    pub async fn me(&self) -> Result<Me, ApiError> {
        self.json(reqwest::Method::GET, "/api/v1/me", None).await
    }

    /// The user's projects whose remote is this repository.
    pub async fn lookup(&self, remote: &str) -> Result<Vec<Project>, ApiError> {
        let mut url = url::Url::parse("http://x/api/v1/projects/lookup").expect("a URL");
        url.query_pairs_mut().append_pair("remote", remote);
        let path = format!("{}?{}", url.path(), url.query().unwrap_or_default());
        let found: Projects = self.json(reqwest::Method::GET, &path, None).await?;

        Ok(found.projects)
    }

    /// Link a repository: an existing project for its remote, or a new one.
    pub async fn link(&self, body: &LinkBody) -> Result<Project, ApiError> {
        self.json(
            reqwest::Method::POST,
            "/api/v1/projects/link",
            Some(serde_json::to_value(body).expect("JSON")),
        )
        .await
    }

    /// Change where a linked project runs, or whether it's this computer's only.
    pub async fn relink(&self, project: u64, body: Value) -> Result<Project, ApiError> {
        self.json(
            reqwest::Method::PATCH,
            &format!("/api/v1/projects/{project}/link"),
            Some(body),
        )
        .await
    }

    /// Unlink, removing this computer's worktree tasks when asked.
    pub async fn unlink(&self, project: u64, delete_tasks: bool) -> Result<(), ApiError> {
        self.no_content(
            reqwest::Method::DELETE,
            &format!(
                "/api/v1/projects/{project}/link?delete_tasks={}",
                u8::from(delete_tasks)
            ),
        )
        .await
    }

    /// This computer's worktree tasks of a project.
    pub async fn worktrees(&self, project: u64) -> Result<Vec<WorktreeTask>, ApiError> {
        let list: WorktreeList = self
            .json(
                reqwest::Method::GET,
                &format!("/api/v1/projects/{project}/worktrees"),
                None,
            )
            .await?;

        Ok(list.worktrees)
    }

    /// Tell the server about a worktree: a new key makes its task, a new branch renames it.
    pub async fn put_worktree(
        &self,
        project: u64,
        key: &str,
        body: &WorktreeBody,
    ) -> Result<WorktreeTask, ApiError> {
        self.json(
            reqwest::Method::PUT,
            &format!("/api/v1/projects/{project}/worktrees/{key}"),
            Some(serde_json::to_value(body).expect("JSON")),
        )
        .await
    }

    /// A worktree that's gone (after the grace): its task goes.
    pub async fn delete_worktree(&self, project: u64, key: &str) -> Result<(), ApiError> {
        self.no_content(
            reqwest::Method::DELETE,
            &format!("/api/v1/projects/{project}/worktrees/{key}"),
        )
        .await
    }

    /// A worktree task.
    pub async fn task(&self, task: u64) -> Result<WorktreeTask, ApiError> {
        self.json(reqwest::Method::GET, &format!("/api/v1/tasks/{task}"), None)
            .await
    }

    /// Make the task's copy if it has none and wake it. `Ok((true, _))` once it's running; `(false, _)` when the
    /// server stopped waiting (202): call again.
    pub async fn wake(&self, task: u64) -> Result<(bool, WorktreeTask), ApiError> {
        let (status, value, text) = self
            .call_with_timeout::<WorktreeTask>(
                reqwest::Method::POST,
                &format!("/api/v1/tasks/{task}/wake"),
                Some(json!({})),
                Duration::from_secs(70),
            )
            .await?;

        match (status, value) {
            (200..=201, Some(task)) => Ok((true, task)),
            (202, Some(task)) => Ok((false, task)),
            _ => Err(ApiError {
                status: Some(status),
                message: error_message(status, &text),
            }),
        }
    }

    /// Make Main if it has none and wake it (a project whose Main follows this computer's main checkout).
    /// `Ok((true, project))` once it's running; `(false, _)` when the server stopped waiting (202): call again.
    pub async fn wake_main(&self, project: u64) -> Result<(bool, Project), ApiError> {
        let (status, value, text) = self
            .call_with_timeout::<Project>(
                reqwest::Method::POST,
                &format!("/api/v1/projects/{project}/main/wake"),
                Some(json!({})),
                Duration::from_secs(70),
            )
            .await?;

        match (status, value) {
            (200..=201, Some(project)) => Ok((true, project)),
            (202, Some(project)) => Ok((false, project)),
            _ => Err(ApiError {
                status: Some(status),
                message: error_message(status, &text),
            }),
        }
    }

    /// A ticket for the task's copy's tunnel (`sync` or `exec`). Never wakes it: asleep, `awake` is false.
    pub async fn task_tunnel(&self, task: u64, purpose: &str) -> Result<TaskTunnel, ApiError> {
        self.tunnel(Target::Task(task), purpose).await
    }

    /// A ticket for a task's copy's tunnel, or Main's (a project whose Main follows this computer's main checkout).
    /// Never wakes it: asleep, `awake` is false.
    pub async fn tunnel(&self, target: Target, purpose: &str) -> Result<TaskTunnel, ApiError> {
        self.json(
            reqwest::Method::POST,
            &format!("{}/tunnel", target.path()),
            Some(json!({ "purpose": purpose })),
        )
        .await
    }

    /// Report a worktree's sync state; with `changed`, the server may start the app again (WT-004).
    pub async fn report_sync(&self, target: Target, report: &SyncReport) -> Result<bool, ApiError> {
        let answer: Value = self
            .json(
                reqwest::Method::POST,
                &format!("{}/sync", target.path()),
                Some(serde_json::to_value(report).expect("JSON")),
            )
            .await?;

        Ok(answer
            .get("restart")
            .and_then(Value::as_bool)
            .unwrap_or(false))
    }

    async fn no_content(&self, method: reqwest::Method, path: &str) -> Result<(), ApiError> {
        let (status, _, text) = self.call::<Value>(method, path, None).await?;

        if (200..300).contains(&status) {
            Ok(())
        } else {
            Err(ApiError {
                status: Some(status),
                message: error_message(status, &text),
            })
        }
    }

    async fn call_with_timeout<T: DeserializeOwned>(
        &self,
        method: reqwest::Method,
        path: &str,
        body: Option<Value>,
        timeout: Duration,
    ) -> Result<(u16, Option<T>, String), ApiError> {
        let mut request = self
            .client
            .request(method, format!("{}{path}", self.server))
            .bearer_auth(&self.token)
            .header("Accept", "application/json")
            .timeout(timeout);

        if let Some(body) = body {
            request = request.json(&body);
        }

        let response = request.send().await.map_err(|error| ApiError {
            status: None,
            message: format!("Couldn't reach {}: {}", self.server, plain(&error)),
        })?;
        let status = response.status().as_u16();
        let text = response.text().await.unwrap_or_default();

        Ok((status, serde_json::from_str(&text).ok(), text))
    }
}

#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct Named {
    pub id: u64,
    pub name: String,
    #[serde(default)]
    pub slug: Option<String>,
}

#[derive(Debug, Clone, Deserialize)]
pub struct MeUser {
    pub id: u64,
    pub name: String,
    #[serde(default)]
    pub email: Option<String>,
}

#[derive(Debug, Clone, Deserialize)]
pub struct Me {
    pub user: MeUser,
    pub computer: Named,
    #[serde(default)]
    pub organizations: Vec<Named>,
}

/// What a sync sends to: a worktree's task's copy, or a project's Main (its main checkout, `onedrop link --main`).
#[derive(Debug, Clone, Copy, PartialEq, Eq, Hash, PartialOrd, Ord)]
pub enum Target {
    Task(u64),
    /// The project's id.
    Main(u64),
}

impl Target {
    /// Its API path, under which `/tunnel` and `/sync` are.
    pub fn path(self) -> String {
        match self {
            Target::Task(task) => format!("/api/v1/tasks/{task}"),
            Target::Main(project) => format!("/api/v1/projects/{project}/main"),
        }
    }

    pub fn task_id(self) -> Option<u64> {
        match self {
            Target::Task(task) => Some(task),
            Target::Main(_) => None,
        }
    }
}

/// A linked project as the API describes it.
#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct Project {
    pub id: u64,
    pub name: String,
    pub organization: Named,
    #[serde(default)]
    pub remote: Option<String>,
    #[serde(default)]
    pub runs_on: Option<String>,
    #[serde(default)]
    pub computer: Option<Named>,
    #[serde(default)]
    pub local_only: bool,
    #[serde(default)]
    pub main_checkout: bool,
    /// The project's page.
    #[serde(default)]
    pub url: Option<String>,
    /// Main's address (its preview), or none while it has no sandbox or it's kept on its computer.
    #[serde(default)]
    pub main_url: Option<String>,
}

#[derive(Deserialize)]
struct Projects {
    projects: Vec<Project>,
}

#[derive(Debug, Clone, Serialize)]
pub struct LinkBody {
    pub organization_id: u64,
    pub name: String,
    pub remote: Option<String>,
    pub runs_on: String,
    pub local_only: bool,
    pub main_checkout: bool,
}

#[derive(Debug, Clone, Serialize, PartialEq)]
pub struct WorktreeBody {
    pub path: String,
    pub branch: Option<String>,
    pub head: Option<String>,
    pub pushed: bool,
}

#[derive(Debug, Clone, Default, PartialEq, Serialize, Deserialize)]
pub struct SyncInfo {
    #[serde(default)]
    pub state: Option<String>,
    #[serde(default)]
    pub synced_at: Option<String>,
    #[serde(default)]
    pub error: Option<String>,
}

/// A worktree's task.
#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct WorktreeTask {
    pub id: u64,
    pub key: String,
    pub title: String,
    #[serde(default)]
    pub branch: Option<String>,
    #[serde(default)]
    pub path: Option<String>,
    #[serde(default)]
    pub url: Option<String>,
    pub state: String,
    #[serde(default)]
    pub error: Option<String>,
    #[serde(default)]
    pub sync: SyncInfo,
    #[serde(default)]
    pub runs_on: Option<String>,
    #[serde(default)]
    pub device: Option<TicketDevice>,
}

#[derive(Deserialize)]
struct WorktreeList {
    worktrees: Vec<WorktreeTask>,
}

/// A task's tunnel ticket. Asleep: `awake` false and no ticket.
#[derive(Debug, Clone, Deserialize)]
pub struct TaskTunnel {
    pub awake: bool,
    #[serde(default)]
    pub url: Option<String>,
    #[serde(default)]
    pub ticket: Option<String>,
    #[serde(default)]
    pub device: Option<TicketDevice>,
}

impl TaskTunnel {
    /// As a tunnel ticket, when awake.
    pub fn ticket(&self) -> Option<Ticket> {
        Some(Ticket {
            url: self.url.clone(),
            ticket: self.ticket.clone()?,
            hosts: vec![],
            device: self.device.clone(),
        })
    }
}

#[derive(Debug, Clone, Default, Serialize, PartialEq)]
pub struct SyncReport {
    pub state: String,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub files: Option<u64>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub error: Option<String>,
    #[serde(skip_serializing_if = "Vec::is_empty")]
    pub changed: Vec<String>,
}

/// A request error without its URL's query (nothing secret is in it, but it keeps messages short).
fn plain(error: &reqwest::Error) -> String {
    let error = error.to_string();

    error.split(" for url").next().unwrap_or(&error).to_string()
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn ticket_bodies_say_what_they_are_for() {
        assert_eq!(
            Purpose::Forward(5432).body(),
            json!({ "purpose": "forward", "port": 5432 })
        );
        assert_eq!(Purpose::Ssh.body(), json!({ "purpose": "ssh" }));
        assert_eq!(Purpose::Network.body(), json!({ "purpose": "network" }));
    }

    #[test]
    fn main_uses_the_projects_main_endpoints() {
        assert_eq!(Target::Task(12).path(), "/api/v1/tasks/12");
        assert_eq!(Target::Main(3).path(), "/api/v1/projects/3/main");
        assert_eq!(Target::Main(3).task_id(), None);
    }

    #[test]
    fn the_device_id_is_the_tokens_id() {
        assert_eq!(token_id("4|onedrop_abc"), Some(4));
        assert_eq!(token_id("onedrop_abc"), None);
    }

    #[test]
    fn errors_use_the_servers_message() {
        assert_eq!(
            error_message(
                409,
                r#"{"message":"This project runs on another computer."}"#
            ),
            "This project runs on another computer."
        );
        assert_eq!(error_message(500, "<html>"), "The server answered 500.");
    }

    #[test]
    fn worktree_tasks_parse_as_the_contract_says() {
        let task: WorktreeTask = serde_json::from_str(
            r#"{"id":12,"key":"fix-shares","title":"fix-shares","branch":"fix-shares","path":"/code/wt","url":"https://wt-12-fix-shares.onedrop.app","state":"asleep","error":null,"sync":{"state":"synced","synced_at":"2026-12-04T10:00:00Z","error":null},"runs_on":"cloud","device":null}"#,
        )
        .unwrap();
        let tunnel: TaskTunnel =
            serde_json::from_str(r#"{"awake":false,"url":null,"ticket":null,"device":null}"#)
                .unwrap();

        assert_eq!(task.sync.state.as_deref(), Some("synced"));
        assert!(tunnel.ticket().is_none());
        assert_eq!(
            serde_json::to_value(SyncReport {
                state: "waiting".into(),
                ..Default::default()
            })
            .unwrap(),
            json!({ "state": "waiting" })
        );
    }

    #[test]
    fn tickets_parse_with_or_without_a_device() {
        let hosted: Ticket = serde_json::from_str(
            r#"{"url":"wss://p.example/__onedrop/tunnel?ticket=t","ticket":"t","hosts":[{"host":"db.internal","port":5432}],"device":null}"#,
        )
        .unwrap();
        let local: Ticket = serde_json::from_str(
            r#"{"url":null,"ticket":"t","device":{"id":4,"container":"onedrop-project-9-ab"}}"#,
        )
        .unwrap();

        assert_eq!(hosted.hosts[0].port, 5432);
        assert_eq!(local.device.unwrap().container, "onedrop-project-9-ab");
        assert!(local.hosts.is_empty());
    }
}
