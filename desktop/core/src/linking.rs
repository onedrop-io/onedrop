//! Linking a repository to a project (WT-001), for `onedrop link` and the desktop app's "Link a folder": the
//! organization's project with the same remote, or a new one; where it runs; and the computer's own record of the
//! link (never the repository).

use crate::api::{Api, LinkBody, Named, Project};
use crate::git;
use crate::local::slugify;
use crate::settings::{Link, Links, RunsOn};
use serde_json::json;
use std::path::{Path, PathBuf};

/// What `onedrop link` was asked for.
#[derive(Debug, Clone, Default)]
pub struct Request {
    pub dir: PathBuf,
    /// An organization's slug.
    pub organization: Option<String>,
    pub runs_on: Option<RunsOn>,
    pub local_only: bool,
    pub main_checkout: bool,
    pub name: Option<String>,
}

/// The choices linking may need someone to make.
pub trait Chooser {
    /// Which of these projects (the repository's) to link to; `None` makes a new one.
    fn project(&self, found: &[Project]) -> Option<usize>;
    /// Which organization a new project goes in.
    fn organization(&self, organizations: &[Named]) -> usize;
    /// Where a new project runs.
    fn runs_on(&self) -> RunsOn;
}

/// The folder's repository: its common git folder, main checkout and remote.
pub fn repository(dir: &Path) -> Result<(PathBuf, PathBuf, Option<String>), String> {
    let common = git::common_dir(dir)?;
    let root = git::worktrees(&common)?
        .into_iter()
        .next()
        .map(|worktree| worktree.path)
        .ok_or("The repository has no worktrees.")?;
    let remote = git::remote(&root);

    Ok((common, root, remote))
}

/// Link the folder's repository; returns the link kept on this computer.
pub async fn link(
    api: &Api,
    request: &Request,
    chooser: &(dyn Chooser + Sync),
) -> Result<Link, String> {
    let (common, root, remote) = repository(&request.dir)?;
    let local_only = request.local_only;
    let runs_on = if local_only {
        Some(RunsOn::Computer)
    } else {
        request.runs_on
    };

    let mut found = match &remote {
        Some(remote) => api.lookup(remote).await.map_err(String::from)?,
        None => vec![],
    };

    if let Some(organization) = &request.organization {
        found.retain(|project| project.organization.slug.as_deref() == Some(organization.as_str()));
    }

    let chosen = if found.is_empty() {
        None
    } else {
        chooser.project(&found)
    };

    // Main follows this computer's main checkout only when asked here (or there's no remote): an existing project's
    // Main may follow another computer's.
    let follows_main = request.main_checkout || remote.is_none();

    let project = match chosen {
        Some(index) => {
            let project = found[index].clone();
            let mut changes = serde_json::Map::new();

            if let Some(runs_on) = runs_on {
                if project.runs_on.as_deref() != Some(runs_on.as_str()) {
                    changes.insert("runs_on".into(), json!(runs_on.as_str()));
                }
            }

            if local_only && !project.local_only {
                changes.insert("local_only".into(), json!(true));
            }

            // Always said, even when Main already follows a main checkout: the server makes it this computer's.
            if request.main_checkout {
                changes.insert("main_checkout".into(), json!(true));
            }

            if changes.is_empty() {
                project
            } else {
                api.relink(project.id, changes.into())
                    .await
                    .map_err(String::from)?
            }
        }
        None => {
            let me = api.me().await.map_err(String::from)?;
            let organization = match &request.organization {
                Some(slug) => me
                    .organizations
                    .iter()
                    .find(|organization| organization.slug.as_deref() == Some(slug.as_str()))
                    .cloned()
                    .ok_or_else(|| format!("You're not in an organization called {slug}."))?,
                None => match me.organizations.len() {
                    0 => return Err("You're not in any organization on this server.".into()),
                    1 => me.organizations[0].clone(),
                    _ => me.organizations[chooser.organization(&me.organizations)].clone(),
                },
            };
            let runs_on = runs_on.unwrap_or_else(|| chooser.runs_on());
            let name = request.name.clone().unwrap_or_else(|| {
                root.file_name()
                    .map(|name| name.to_string_lossy().into_owned())
                    .unwrap_or_else(|| "app".into())
            });

            api.link(&LinkBody {
                organization_id: organization.id,
                name,
                remote: remote.clone(),
                runs_on: runs_on.as_str().into(),
                local_only,
                // A repository without a remote: Main is its main checkout.
                main_checkout: request.main_checkout || remote.is_none(),
            })
            .await
            .map_err(String::from)?
        }
    };

    let link = Link {
        repo: common.clone(),
        root,
        server: api.server.clone(),
        project_id: project.id,
        project_slug: slugify(&project.name, 40),
        project_name: project.name.clone(),
        organization: project.organization.slug.clone().unwrap_or_default(),
        runs_on: match project.runs_on.as_deref() {
            Some("computer") => RunsOn::Computer,
            _ => RunsOn::Cloud,
        },
        local_only: project.local_only,
        main_checkout: project.main_checkout && follows_main,
        project_url: project.url.clone(),
        main_url: project.main_url.clone(),
    };

    let mut links = Links::load();
    links.put(link.clone());
    links.save()?;

    Ok(link)
}

/// Unlink the folder's repository: stop syncing it, and remove its worktrees' tasks when asked.
pub async fn unlink(api: &Api, dir: &Path, delete_tasks: bool) -> Result<Link, String> {
    let common = git::common_dir(dir)?;
    let mut links = Links::load();
    let link = links
        .remove(&common)
        .ok_or("This repository isn't linked to OneDrop.")?;

    api.unlink(link.project_id, delete_tasks)
        .await
        .map_err(String::from)?;
    links.save()?;

    Ok(link)
}
