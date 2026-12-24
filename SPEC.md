# SPEC

What users should be able to do. Each entry has an ID; tests reference it with `->group('ID')`. See `AGENTS.md` for format.

## AUTH-001: Log in as the dev user

- User should be able to log in locally with `dev@example.com` / `password` after `php artisan migrate:fresh --seed`.
- The dev user should be a site admin.
- Dev seed data should not be created outside local/testing.

## AUTH-002: Accounts (starter kit)

- User should be able to register, log in, and log out.
- User should be able to reset a forgotten password.
- User should be able to verify their email address.
- User should be able to update their name, email, and password, and delete their account.
- Deleting an account deletes every one of its projects the same way deleting a project does: apps go offline, and chats, attachments, and sandboxes are removed.
- User should be able to set up two-factor authentication and passkeys.

## AUTH-003: Log in with Google, Apple, Microsoft, GitHub, GitLab, or single sign-on (OIDC)

- User should see a "Continue with …" button on the log-in and sign-up pages for each provider the server has credentials for, and none when no provider is set up.
- User should be able to sign up with a provider when registration is open; the account has no password and uses the provider's name and email.
- User's email should count as verified only when the provider says it is (Google, Apple, GitHub, GitLab, OIDC `email_verified`); Microsoft emails always need verifying.
- User should see "Continue with Apple" once the server has a Services ID, team ID, key ID and Sign in with Apple private key (`APPLE_*`); its client secret is signed from the key on each sign-in.
- User signing up with Apple should get the name Apple shares on their first sign-in, and can sign up with a Hide My Email relay address.
- User coming back from Apple (which posts its answer from its own site) should keep their session, so sign-in and connecting Apple from settings both work.
- User should be able to log in again with a provider they've used before.
- User should see their provider profile picture as their avatar after signing in or connecting a provider; it stays in sync with that provider and isn't replaced by providers connected later.
- User who already has an account should be linked automatically when the provider's verified email matches it; if the email isn't verified, they should see an error telling them to log in and connect the provider from settings.
- User with two-factor authentication on should still be asked for a code after signing in with a provider.
- User signing up with a provider from an invite link should accept that invite.
- User should see an error when the provider sign-in is cancelled or fails.
- Provider callback URLs should use the site's real `https://` address behind a trusted proxy (a local proxy, or Laravel Cloud's load balancer).
- User should be able to connect and disconnect providers on the security settings page, but not disconnect their last way to log in.
- User should be able to connect the same provider account (e.g. one GitHub account) to several of their logins, such as one per organization with a different email; each login keeps its own connection, so GitHub packages work for every one of them (GIT-016).
- User signing in with a provider account connected to more than one login should choose which login to continue as (name, email and organizations shown); with only one, they go straight in. The choice is only offered for that sign-in and expires with it.
- User should see "Continue with GitHub" when only the GitHub App (`GITHUB_APP_CLIENT_ID`/`SECRET`) is set up; `GITHUB_CLIENT_ID`/`SECRET` override it with a separate OAuth app.
- User without a password should be able to open security settings without confirming a password, set a password, and delete their account without one.

## GRP-001: Create and browse groups

- User should be able to create a group with a name and optional description.
- User should become the owner of a group they create.
- User should see only the groups they belong to in the organization; its admins see every group in it.
- User should not be able to view a group they don't belong to.

## GRP-002: Manage group members

- Group owner should be able to add someone in the organization by email as a member or owner.
- Group owner should see an error when the email doesn't match anyone in the organization or the user is already a member.
- Group owner should be able to change a member's role and remove members.
- Member should be able to leave a group.
- A group should always keep at least one owner.
- Members who aren't owners should not be able to add, remove, or change roles.

## GRP-003: Edit and delete groups

- Group owner should be able to rename a group and change its description.
- Group owner should be able to delete a group.
- Members who aren't owners should not be able to edit or delete it.
- Organization admins should be able to manage any group in their organization.

## USR-001: Manage users (admin)

- Admin should be able to see a list of all users with their group counts.
- Admin should be able to grant or revoke admin access for other users.
- Admin should not be able to change their own admin access.
- Non-admins should not be able to see the users list.

## USR-002: See everything about a user (admin)

- Admin should be able to click a user in Settings → Users and see everything the install knows about them: account (joined, last sign-in and how, who invited them, email verified, password, two-factor, passkeys), organizations and roles, groups and roles, projects (with organization, agent, sandbox status, messages, tasks, git remote and published address), AI connections, sign-in providers, GitHub, invites they sent, agent skills, SSH keys and recent signed-in browsers.
- Admin should see a project's sandbox, publish and git sync errors on the user's page.
- Admin should see the user's AI usage: all-time cost, tokens and runs, and the past 30 days as a daily cost chart by agent, broken down by model and by project.
- Each sign-in should record when it happened and how (password, passkey, or the sign-in provider); a remember-me cookie picking a session back up doesn't count.
- Admin should be able to sign the user out everywhere (every session ends and remember-me stops working) and reset their two-factor sign-in, each after confirming; neither works on themselves.
- Admin should be able to open a listed project only when they could open it anyway.
- Admin should never see the user's secrets (password, AI keys, tokens).
- Non-admins should not be able to see a user's details or use these actions.

## USR-003: Impersonate a user (admin)

- Admin should be able to sign in as another user from their page in Settings → Users, after confirming, to see the app as they do.
- Admin should not be able to impersonate themselves or another admin.
- While impersonating, admin should see a banner on every page saying who they're signed in as, with a Stop impersonating button that signs them back in as themselves.
- While impersonating, admin should not be able to change the user's profile, password, two-factor, passkeys or sign-in providers, or delete their account.
- Impersonating should not count as the user's sign-in.
- Every impersonation should be recorded (admin, IP address, when it started and ended) and listed on the user's page; signing out while impersonating ends it.
- Non-admins should not be able to impersonate anyone.

## USR-004: See who's using the app (admin)

- Admin should see, for each user in Settings → Users, when they were last active ("Active now", "3 h ago", "5 days ago", then the date), with the exact time on hover, and "Never" for someone with no recorded activity.
- Admin should see the users list ordered by most recently active first, then never-active users by name.
- Admin should see when the user was last active on their user page.
- Opening a page or doing something in the app (sending a message, saving a file, using a project) should count as activity; background refreshes (polling, live reloads, prefetching, JSON reads) should not, so a tab left open doesn't look like someone working.
- Activity should be recorded at most every 5 minutes per user.
- An admin impersonating the user should not count as the user's activity.

## ORG-001: Organizations

- Every project, group, invite and skill should belong to one organization.
- User should only see and open things in organizations they belong to; anything in another organization should be a 404, even a group or invite opened under the address of another organization they're in.
- A self-hosted install should have one organization that everything already there moves into, and look the same as before (no switcher).
- User's profile, sign-in methods, SSH keys and AI connections should stay theirs in every organization they belong to.

## ORG-002: Switch organizations

- An organization's own pages (new project, groups, invites) should have addresses under `/o/<slug>/`; a project's pages keep `/projects/<id>` and are in the project's organization. Two tabs can be in two organizations.
- The sidebar should list the projects of the organization the page is in; new projects and search should stay in it.
- Opening an organization's page or a project should make it the user's current organization; signing in (and `/dashboard`) should take them there.
- User should see the app's logo and name at the top of the sidebar, and the organization they're in under their own name at the bottom.
- User should find an Organization submenu in the account menu (their name at the bottom of the sidebar), showing the organization's name and logo. Without a logo it shows its initial on the hosted install, and the install's own logo (or the OneDrop mark) on a self-hosted one.
- User should be able to switch to another of their organizations from that submenu, and land on that organization's new-project page; it should also open the organization's settings.

## ORG-003: Create an organization

- On the hosted install, someone signing up without an invite should get a new organization they own, named after them ("Ada's organization"); someone signing up through an invite should join the inviter's organization instead.
- On the hosted install, user should be able to create another organization from the account menu's Organization submenu, with a name; they become its owner and land on its new-project page.
- While AI credits are on (CREDIT-001), user who already owns an organization should be told they can own only one for now, and no organization should be created. A platform admin should be able to create more.
- On a self-hosted install, new sign-ups should join the one organization, and creating more should not be offered.

## ORG-004: Manage an organization's members

- User should see their organization's members (name, email, role, when they joined) in Settings → Organization → Members.
- Organization owners and admins should be able to change a member's role between member and admin; only owners should be able to make someone an owner, or change or remove an owner.
- An organization should always keep at least one owner.
- On the hosted install, organization owners and admins should be able to remove a member, and a member should be able to leave. Leaving or being removed should take them out of the organization's groups and away from its projects at once; their projects should stay in the organization.
- On a self-hosted install, nobody should be able to leave or be removed from its one organization (an admin deletes the account instead).
- Members who aren't owners or admins should see the list but not change it.
- Invites should be for an organization: accepting one should join it (signing up first if needed).

## ORG-005: Organization settings

- Organization owners and admins should be able to change its name and its address (`/o/<slug>`: lowercase letters, numbers and dashes, not taken by another organization), and land on the new address.
- Organization owners and admins should be able to see its AI usage at `/o/<slug>/usage` from the account menu: the Usage page for every project in the organization, with a breakdown by person too.
- Organization owners and admins should be able to give it a logo (PNG, JPEG, WebP or SVG, up to 1 MB) in Settings → Organization → General, shown in the account menu's Organization submenu, and remove it to go back to its initial. Only its members can load it.
- Groups should belong to an organization, and only its members can be added to them.
- Organization owners and admins should be able to manage every group and project in their organization.
- The Settings window should have an Organization section with a page each for General (name, address, logo, computers, task copies), Members (with email domains), Groups, Invite people, Secrets and Hosting accounts. Members should only see Members, Groups and Invite people; opening General sends them to Members.

## ORG-006: Platform admin

- Platform admins should keep the install-wide settings: sandbox providers, server, monitoring and backups.
- On the hosted install, platform admins should see every organization in Settings → Admin → Organizations: its name, address, owners, member and project counts, and when it was made, newest first, searchable by name or address. They shouldn't be able to open its projects from there.
- Being a platform admin should not give access to an organization's projects, groups or members on the hosted install; on a self-hosted install platform admins run its one organization. (Built.)

## ORG-007: "Everyone" means the organization

- Sharing a skill should share it with everyone in the organization, not the server.
- Sign in with OneDrop set to everyone should let in members of the project's organization only, and its group picker and `groups` claim should only list that organization's groups.
- Previews and shells should only open for the project's people, and a privately published app only for members of the project's organization.

## ORG-008: Join by email domain

- On the hosted install, organization owners and admins should be able to add email domains (`acme.com`) in Settings → Organization → Members, see the TXT record to add at the domain's DNS host, check it, and remove a domain.
- A domain should only count once its TXT record is found; until then it shows as waiting, with the record to add.
- A domain another organization has already verified should be refused, and only one organization can verify it.
- Someone signing up on the hosted install without an invite, whose verified email is at an organization's verified domain (exact match, not subdomains), should join that organization as a member instead of getting their own.
- Someone who isn't verified yet shouldn't get an organization until they verify their email.
- Someone already signed up, whose verified email is at an organization's verified domain, should see "Join <organization>" in the account menu's Organization submenu and join it as a member with one click; nobody else can join that way.
- Members who aren't owners or admins shouldn't see the domains, and a self-hosted install shouldn't offer them (everyone is in its one organization already).

## AI-001: Set up AI after sign-up

- After signing up, user should be asked to connect an AI before they can start building.
- User should first see a small set of AI icons (Claude, Codex, OpenRouter, Gemini, Ollama) to pick from, each with a few words on how it connects, and only then the setup for the one they picked.
- User should be able to go back and pick a different AI.
- User should be able to connect Claude with their Claude subscription (AI-005), with a small link to use an Anthropic API key instead.
- User should be able to connect Codex by signing in with ChatGPT (AI-003) or with an OpenAI API key.
- User should be able to connect OpenRouter by signing in to OpenRouter, with a small link to paste an API key instead.
- User should see an error when a key is rejected by the provider.
- User should be taken straight to the new-project prompt after connecting their first AI during onboarding.
- User should be able to continue to the app once at least one AI is connected.
- On an install with AI credits (CREDIT-001), user should still be asked once after signing up, told they can build on their own plan with no markup or start on free AI credits, and be able to click "I don't have one, start with free AI credits" to go on without connecting one.

## AI-002: Manage AI connections

- User should be able to see their connected AIs in settings, showing only the last few characters of each key.
- User should be able to replace a connection's key, choose the default AI, and disconnect an AI.
- Keys should be stored encrypted and never sent back to the browser.

## AI-003: Sign in with ChatGPT

- User should be able to connect Codex by signing in with their ChatGPT account (Plus/Pro), with a small link to paste an OpenAI API key instead.
- User should see a one-time code and a link to OpenAI's sign-in page, and be connected automatically once they approve it.
- User should be able to copy the code with one click.
- User should see an error when sign-in is denied, expires, or OpenAI can't be reached.
- User should be taken straight to the new-project prompt after signing in during onboarding.
- The agent should run on the user's ChatGPT subscription; the platform keeps the refresh token and refreshes it, and only a short-lived access token enters the sandbox.
- User should be told to sign in again when their ChatGPT sign-in can no longer be refreshed.
- User should only be offered the models their ChatGPT plan includes with Codex (as ChatGPT lists them for their account, or the models OpenAI includes with Codex when it can't be asked), and projects should start on one of those.

## AI-005: Use a Claude subscription through Claude Code's own sign-in

- User should be able to choose "Use my Claude subscription" on the Claude card (the first option; pasting a key is the small link); OneDrop never asks for, receives or stores their Claude login or token (Anthropic requires sign-in to go through its own flow).
- User should be able to sign in from the chat: "Sign in to Claude" above the chat box opens a small panel there, which starts Claude Code's own `claude auth login` in the sandbox, out of sight.
- User should be able to open Claude's sign-in page from that panel in a new tab, then paste the code Claude shows into the panel's one field; OneDrop types it into Claude Code's sign-in and keeps nothing.
- User should see an error in the panel when the code is wrong or the sign-in timed out, and be able to try again with a fresh sign-in page.
- User should be able to sign in in the Shell tab instead (a small link in the panel), e.g. when the sandbox's sign-in can't be started.
- User should be taken back to the Preview tab once a Shell sign-in succeeds (e.g. after pasting the code in the Shell and seeing "Login successful").
- User should see who they're signed in to Claude as above the chat box, once signed in.
- While signed out, the chat should check the sign-in again every few seconds only while the workspace is in use, and a check should never wake a sleeping sandbox or keep it awake (SBX-007): asleep, the check says it doesn't know, and checks stop once the workspace has been left until the user is back, when it checks at once.
- One sign-in should work in all of the user's projects and tasks, on any sandbox provider, through their home folder (DRIVE-005), unless they turned the home folder off for a project.
- User should be told to sign in to Claude, or sign in again, when a Claude Code run finds they aren't signed in or their sign-in expired.
- User should see "Sign in to Claude" above the chat box whenever a message is waiting for them to sign in, even if the sign-in can't be checked right now (e.g. the sandbox is paused, or several chats are checking at once).
- When Claude rejects the sign-in (e.g. a token revoked because the shared login was refreshed elsewhere), the message should run once more by itself; if it's rejected again, Claude Code should be signed out in that sandbox, so the chat box stops saying they're signed in and shows "Sign in to Claude" instead.
- Once the user signs in (e.g. in the Shell tab), the chat should carry on by itself: the message that failed because they weren't signed in runs again, unless they've sent another since. This should also happen when the chat was reloaded or reopened while they signed in. If picking it back up fails (e.g. the sandbox or server was busy), the chat should keep trying while the message waits.
- Pasting a Claude subscription token (`sk-ant-oat…`) should be refused with a pointer to "Use my Claude subscription"; tokens saved before this change are deleted.
- Disconnecting the Claude subscription should sign Claude Code out in all the user's sandboxes, sleeping ones woken for it, and delete the sign-in from their home folder.

## AI-004: Connect Gemini with a Google AI Studio key

- User should be able to connect Gemini by pasting a Gemini API key, with a link to create one in Google AI Studio.
- The key should be checked with Google before it's stored, and user should see an error when Google rejects it.
- User should be able to pick Google's Gemini models in the model picker, and the agent should run on their key.
- Signing in with a Gemini (Google AI Pro/Ultra) subscription isn't offered: Google forbids third-party apps from using it.

## AI-006: Connect Ollama: an Ollama Cloud key or your own server

- User should be able to connect Ollama by pasting an Ollama API key, with a link to create one on ollama.com.
- The key should be checked with Ollama Cloud before it's stored, and user should see an error when Ollama rejects it.
- User should be able to pick Ollama Cloud's open models (GLM, Kimi, DeepSeek, Qwen…) in the model picker, and the agent (OpenCode) should run on their key.
- User should be able to choose "Use my own Ollama server instead" and enter its URL, plus a key if it needs one (sent as a Bearer token).
- The server should be checked before it's stored: user should see an error when it can't be reached, needs a key, rejects the key, or doesn't answer like Ollama.
- User should see an error for a private, loopback or internal address (sandboxes can't reach it, and the platform won't call it); a local install allows them, and in Docker sandboxes `localhost` means the user's machine.
- User should be able to pick any model on their server in the model picker, shown at no cost, and see the server's host on the connection instead of a key's last characters.

## AI-007: Platform checks run on Nimble on your own Ollama server

- When the project owner has connected their own Ollama server (AI-006) and pulled Nimble on it (`ollama pull nimble`), the platform's decision checks (Jev's: turn outcome, requirements kept, preview errors, test triage, failure causes, message checks and Auto's size) should be asked of Nimble on that server instead of Jev on OpenRouter, even when the owner also has an OpenRouter key.
- The checks should go to the server's `/v1/systemone` with the server's key, under the name Nimble has there (e.g. `nimble:latest`), through the same private-address guard as the rest of AI-006.
- A server without Nimble should leave the checks on OpenRouter as before (the owner's key, else the platform's).
- When Nimble errors or times out, the check should fail the way a Jev failure does, without asking OpenRouter instead.
- The hosted install's abuse check (PUB-003) should keep using the platform's OpenRouter key.

## PRJ-001: Start a new project

- After logging in, user should see a "what are we working on today?" prompt with suggestions.
- User should see three ways to start as a row of choices under the greeting, each with a one-line explanation: "Something new" (describe it; picked to begin with), "From a template", and "Something that exists" (a free open-source app, or their own repository). Only the picked one's things show: the prompt for "Something new", the templates for "From a template", and the free apps (with the repository import above them in Advanced mode) for "Something that exists".
- When what the user types sounds like a template or free app that already exists (a word from its name, or two or more from its tags or description), user should see up to three of them under the prompt as "This might already exist", each marked Template or Free app. Picking one opens its details, with what they typed kept after its description; "No thanks" hides them until the prompt is cleared; sending starts from scratch as usual. Free apps that can't run here aren't offered.
- User should be able to describe an app and submit it to create a project.
- User should be taken to the project workspace after creating it.
- The project should be named from the description.

## PRJ-002: Project workspace

- User should see the chat on the left and the app preview on the right.
- User should be able to drag the divider between the chat and the workspace, the files panel's edge, and the left sidebar's edge to resize them (arrow keys work too; double-click resets). The widths are remembered in their browser.
- User should see the agent's replies appear while it works, without reloading.
- User should be able to send follow-up messages to the agent.
- User should see the live app in the preview once it has a preview URL, and a placeholder until then.
- User should see a bar between the tab bar and the preview, like a browser's toolbar: back, forward and reload on the left, then the address of the app's page the preview is on in a rounded address field (not on a phone), with copy, open-in-a-new-tab and open-in-a-new-window inside it, then size, inspect and annotate.
- User should see the page's path stand out in the address and its host dimmed, like a browser, until they click into it to type.
- User should see the preview's own address there (its `preview-<id>` host on a server), never the app's address the preview's link goes through.
- User should see a thin moving line under the bar while the preview's page loads, which goes away once it has loaded.
- User should be able to go back and forward through the pages they visited in the preview; each button is greyed out when there's nowhere to go.
- User should be able to type one of the app's paths (or its full address) in the address and press Enter to go there; Esc puts the address back. An address on another site is refused and stays to fix.
- User should be able to open the preview's page in a new window: a pop-up with no tabs or toolbars, as big as their screen.
- User should be able to copy the preview's address with the copy button that shows when they hover it (a check shows briefly after). Clicking or selecting the address itself shouldn't copy it.
- User should see their recent projects in the sidebar.
- On a phone, the sidebar should close as soon as the user picks a project (or any other page) in it, without waiting for the page to load.
- While another page loads (after a short moment), user should see an empty frame of it in place of the page they left: a project's name in the header and a spinner where its chat goes (or a spinner for any other page), with nothing in it that's drawn again once the page is there; after 8 seconds it should say it's still loading. The bar along the top should show progress in the theme's main colour.
- A project's page code should be fetched while the browser is idle, so opening a project only waits for its data.
- User should not be able to see or message another user's project (admins can see all).

## PRJ-003: Project menu in the sidebar

- User should be able to open a "⋮" menu on any project in the sidebar, and press the letter shown next to an action to run it while the menu is open.
- User should be able to pin and unpin a project (P); pinned projects are listed under "Pinned" above "Projects".
- User should see a project as unread (dot, bold name) when the agent has replied since they last opened it, and be able to mark it unread or read (U). Marking the open project unread takes them to the new-project page.
- User should be able to rename a project (R) in a dialog with the name focused; an empty name shows an error.
- User should be able to regenerate a project's title: the project's AI reads the chat and suggests a short title, in the background, with a spinner in the sidebar until it's ready. If the AI can't be asked (sandbox not running, no usable AI), the name stays as it was.
- User should be able to share a project: see and copy the published app's link, or be told to publish it first.
- User should be able to copy the project's link (C).
- User should be able to archive a project (A), which moves it to a collapsed "Archived" section, and unarchive it from there.
- User should be able to delete a project (D) after confirming (Enter confirms); this takes the app offline and removes its chat, attachments, and sandbox. Deleting the open project takes them to the new-project page. Any other tab still open on a deleted project moves to the new-project page too, never a "not found" page.
- Background work still queued for a deleted project (or its tasks and sandboxes) should be dropped quietly, not run or recorded as failed jobs.
- User should still land on the next page when its code can't be fetched (a new build was deployed, or the dev server restarted): the app loads that page in full instead of staying on the old one, so deleting the open project never leaves them on its "not found" address.
- A deleted project's sandbox is removed from the provider it was created on, even if the configured provider has changed since.
- Renaming, regenerating the title, pinning, marking, and archiving should not change a project's place in the sidebar's "Projects" list.
- Admins opening someone's project should not mark it read for its owner.
- User should not be able to change or delete someone else's project.

## PRJ-004: Start from a template

- User should see templates for common business apps (CRM, project tracker, content calendar, inventory, hiring, events, help desk, time off, expenses, product roadmap, bug tracker, goals and OKRs, customer feedback, team directory, employee onboarding, equipment checkout, shift schedule, client portal, grant tracker, volunteer scheduling, rental properties) under the new-project prompt, each with its own icon.
- Clicking a template (or one suggested for what they typed) should open its details, like a free app's: its icon, name, a "Template" label, what it is, its full description in a text box they can change ("What the AI will build", with what they typed after it when it was suggested), and what happens when they use it.
- "Use <name>" should start the project right away with the description as changed, showing "Starting…" and, if it can't, why; it's disabled while the description is empty. Cancel closes it without starting anything.
- A project started from a template should be named after the template.

## PRJ-012: Browse templates from other registries

- User should see every open-source app from the configured registries (Dokploy's to start) under the built-in templates as "Or install a free app", popular ones first, each on a card like Dokploy's with its logo, name, version (unless only "latest"), up to three lines of its description and up to three of its tags, two across on the new-project page and three on the wider home page, loaded after the page shows and not grouped or labelled by the registry it came from.
- User should see the popular free apps that have a picture in a coverflow above the list: one large in the middle with its logo, name and description over its picture (an app store screenshot if there is one, else its website's preview image), the next ones angled behind it. It moves on every few seconds, but not while hovered or focused, or when the system asks for reduced motion. Clicking a side app (or a dot below) brings it to the middle; clicking the middle one opens its details. It loads after the page shows, separately from the list; an app whose picture won't load is left out.
- User should be able to search the apps by name, description or tag (Enter opens the first match), and narrow them to a category (the most used tags).
- User should be able to press ⌘K (Ctrl K off a Mac) anywhere on the new-project page to jump to the free apps' search (picking "Something that exists" if it isn't already), scrolled into view with what they'd typed there selected; the search box shows the shortcut for their system (not on touch screens).
- Clicking a free app (in the list or suggested for what they typed) should open its details: logo, name, "Free and open source", its version (unless the registry says only "latest"), categories, full description, what happens when they use it, and links to its website, source code and documentation (https only). "Use <name>" starts the project from it right away (with what they typed after its description, if it was suggested), showing "Starting…" and, if it can't, why; the project is named after it.
- A registry template (a Docker Compose stack) should start the project with its `docker-compose.yml` and its registry settings in the workspace, and the agent should fill in its variables, set the stack up as the preview and get it running.
- User should see pictures of a free app at the top of its details, in a carousel they can step through (arrows, dots, or the arrow keys): first the preview image from the app's website (the one shown when its link is shared), then screenshots from the app stores that list it (Umbrel's and CasaOS's to start), each credited to where it came from. The pictures load when the details open; the carousel appears (fading in) only once one has loaded, and only steps through those that have, so an app with none never shows one. An admin should be able to turn off website previews or any app store in config.
- On a phone, user should see the free apps' cards fit the screen (long words wrap), and a free app's details fill the whole screen, with "Use" and "Cancel" kept at the bottom.
- User should see the free apps as unavailable (dimmed, and in their details with a disabled "Use" button), with the reason, when new projects' sandboxes can't run Docker (SBX-008); picking one anyway should be refused. An admin should see a link to Settings → Sandboxes there to turn Docker on; everyone else is told to ask an admin.
- A registry that can't be reached should leave the built-in templates working; if a template's files can't be fetched when the project starts, the chat should say why and the agent shouldn't start.
- An admin should be able to add another registry in the same format, or turn one off, in config.

## PRJ-005: Search projects from the sidebar

- User should see a raised "New project" row (pencil icon) at the top of the sidebar, in the theme's own colors like the search button beside it, filling it but for a small search button (magnifier, "Search projects") at its end; collapsed to icons, the search button sits under it.
- User should see only "New project" (with Search) above the project lists, with a little space before them; Apps and their own Computer, Drive and Shell are a quiet row of icons at the bottom of the sidebar, above their account, each named on hover (stacked when the sidebar is collapsed to icons).
- User should be able to click the search button to open a dialog, type part of a project's name, and see their matching projects (archived ones included), most recently updated first.
- User should be able to pick a result with the arrow keys and Enter, or click it, to open the project.
- User should only find their own projects.
- User should see icons beside the "Pinned", "Projects", and "Archived" headings.

## PRJ-006: See what each project is doing from the sidebar

- User should see a small colored tile with the project's initial beside each project in the sidebar; the same project always gets the same color.
- User should see a pulsing badge on a project's tile while its agent is working, a green badge when the app is published, and a red badge when its sandbox failed.
- User should see the agent's latest step in plain words under the project's name while it works (e.g. "Building the orders page", "Installing tools", "Testing the app", never a file path or a command), or "Working…" before its first step, updating without reloading. The same goes for tasks in the sidebar and on the board; the chat keeps the exact step.
- User should see "Sandbox failed" under the name when the project's sandbox failed.
- User should still see their pinned and recent projects as tiles when the sidebar is collapsed to icons, with the name on hover.

## NOTIF-001: Desktop notifications when a project is ready to review

- User should be able to turn on desktop notifications under Settings → Notifications; turning them on asks the browser for permission and then shows a "Notifications are on" notification, so they can see notifications get through.
- While the agent is working, user should see a prompt in the chat offering desktop notifications ("Turn on" / "Not now"), until they're turned on or the user picks "Not now" (remembered in their browser).
- User should get a desktop notification with the project's name when its agent finishes working, even while they're on another page or another tab; it says "Ready for your review".
- When the agent is waiting for the user (PRJ-011), the notification should say so instead: "Needs your answer", "Needs something from you", or "Got stuck and needs your help". The notification waits for that check (up to 20 seconds), then falls back to "Ready for your review".
- User should not be notified about the project they're looking at in a focused window.
- User should be able to click the notification to open the project.
- User should see why notifications can't be turned on when their browser doesn't support them or has blocked them for the app, and how to unblock them.
- User should be able to turn notifications off again; the choice is remembered in their browser.
- User should see the sidebar's unread dots update while any of their projects' agents are working, without reloading.

## PRJ-007: Project icons

- User should see their app's favicon on the project's tile in the sidebar (instead of its initial), with the status badge still on top.
- A new project should get its icon as soon as its first run starts, not when the run ends: the AI draws one from the user's description while the agent builds (or a cloned repository's own favicon is picked up).
- After each agent run, including one the user stops, the icon should follow the app: if the agent added or changed the favicon (for example after the user pasted an image and asked for it to be the favicon), the sidebar shows the new one.
- The favicon should be found wherever the app keeps it, including in apps started from a repository: the usual places first (`public/`, `app/`, `static/`, the root), then any `favicon.*`, `icon.svg`/`icon.png` or `apple-touch-icon*.png` elsewhere in the app (for example `src/favicon.ico` or `apps/web/public/favicon.svg`), outside dependency and build folders.
- When the app has no favicon of its own (none, an empty one, or the Laravel starter kit's logo), the project's AI should draw a simple icon for it, which is shown in the sidebar and installed in the app as `public/favicon.svg`.
- The app's logo should follow its icon: in a Laravel starter kit app, the logo on its sign-in and sign-up pages and in its header shows the app's icon instead of the Laravel logo (unless the agent has drawn its own logo there).
- Projects on a Claude subscription should get icons drawn (and names suggested) too, through Claude Code in the sandbox.
- Drawn icons should be cleaned of anything that could run code (scripts, event handlers, external links) before they're stored or installed.
- User should be able to see the app's icon under Tools → App Icon, upload a PNG, JPEG, WebP or SVG to replace it, or have the AI draw a new one; the new icon is installed in the app and shown in the sidebar.
- Projects whose AI can't be asked (sandbox not running, no usable AI) should keep the initial until an icon is added.
- User should only be able to see and change icons of projects they can see and change.

## PRJ-008: See which chats are done and waiting

- User should see a blue dot and a bold title on a task in the sidebar when its agent replied since they last opened that task; opening the task clears it.
- User should see the project's dot while its main chat or any of its open tasks has an unseen reply; opening the main chat doesn't clear a task's dot, or the other way round.
- User should see the same dots in an opened project's sidebar, on "Main" and on each task.
- A reply that arrives while the user is in another tab or app should stay unread, even on the chat that's open; coming back to that chat clears it.
- Marking a project read (U) clears its tasks' dots too.

## PRJ-009: Start a project from a repository

- User should see a repository field above the prompt when they pick "Something that exists" on the new-project page, with the free apps under it.
- User should be able to type `owner/name`, paste a GitHub link (a `/tree/<branch>` link imports that branch), or any HTTPS git URL, and send it to create a project from that repository.
- When they've connected GitHub (the GitHub App), user should see their repositories (across their installations, most recently pushed first, private ones marked, empty ones left out) suggested as they type, and be able to pick one.
- Without connecting anything, user should see public GitHub repositories suggested as they type (after their own, when connected): `owner` suggests that owner's most recently pushed repositories, then other repositories with it in their name; `owner/na` (or a GitHub link) suggests that owner's repositories whose name matches. Empty repositories are left out, and a failed or rate-limited search just suggests nothing.
- When the GitHub App is set up but they haven't connected it, user should see "Connect GitHub" to import private repositories. It signs them in through the app first (also when their installations are remembered but their sign-in has lapsed), so an organization a teammate already installed it on is picked up without the install page, and asks them to install it only when it's on none of their accounts; it comes back to the new-project page with the Repository field open.
- Once connected, user should see "Add it on GitHub" to install the app on another account or give it more repositories, when the one they want isn't suggested.
- The prompt should be optional with a repository; left blank, the agent is asked to get the imported app running in the preview.
- The project should be named after the repository, connected to it as its remote (through the GitHub App when the user can reach it that way, no token kept; otherwise without a token), and the repository's branch (its default one unless the link names another) should be brought into the sandbox before the agent starts, with every other branch and tag beside it (GIT-021).
- A repository that can't be reached (private without GitHub connected, or missing), has no commits, or isn't HTTPS should be refused with the reason, and no project made.
- If bringing it in fails after the project is made, user should see why in the chat, and the agent shouldn't start.

## PRJ-010: Sort the sidebar's projects

- User should be able to sort their pinned and recent projects by "Last updated" (the default), "Created", or "Manual" from a sort menu next to the "Projects" heading (or "Pinned" when there are no unpinned ones); hovering the sort button says the current sort ("Sort: Last updated").
- User should be able to drag a pinned or recent project up or down to reorder it; dropping it switches the sort to "Manual" and keeps the new order.
- User should see projects they haven't placed yet (new ones) at the top of a manual order.
- User should see the unpinned projects under "Projects" whatever the sort, never "Recent".
- The sort and the order should be remembered on their account, across devices.
- User should not be able to reorder someone else's projects.

## PRJ-011: See which chats are waiting for an answer

- After each agent turn, in the main chat and in tasks, the platform should ask Jev (TypeSafe's decision model on OpenRouter) how the turn ended: finished, asking the user a question, needing something from the user (a secret or key, a sign-in, a payment, a decision), or stuck (an error it couldn't fix, gave up).
- User should see why a chat is waiting under the project's name in the sidebar ("Needs your answer", "Needs something from you" or "Stuck", in amber), on each task in the sidebar, on "Main" in an opened project, and on the task's card on the board. A finished turn shows nothing new.
- The label should stay until the chat's next run starts, and not show while its agent is working.
- The check should use the project owner's OpenRouter connection when they have one, otherwise the platform's `OPENROUTER_API_KEY`. Without either, or when Jev can't be reached, isn't sure (below 50%) or doesn't answer, nothing changes: the turn shows as done, as before.
- A turn the user stopped, or that has no reply from the agent, shouldn't be labelled.

## PRJ-013: One builder for everyone

- User should get the same builder whoever they are: no "Simple" and "Advanced" modes, no "How do you like to build?" question, and no mode switch on the new-project page or in the account menu.
- User should be able to import their own repository from "Something that exists" on the new-project page.
- User should see the agent's steps in the chat as they are ("Editing resources/js/pages/orders/index.tsx"), each expanding to what it did (AGT-017); the sidebar and the board keep the plain words ("Building the orders page", PRJ-006).
- What user opens or hides (the chat, the files panel, tabs) should be remembered, so it's the same after a reload.

## SBX-001: A sandbox per project

- Each new project should get its own sandbox, started automatically.
- User should see the sandbox starting, then the live app in the preview once it's running.
- User should see an error in the preview if the sandbox fails to start, with Try again, which makes a new one.
- Sandboxes should run in local Docker in development and on a managed provider (Blaxel or Runtime Cloud) in production, chosen by config.
- The user's default AI credential should be injected into the sandbox as an environment variable, not stored in the image.
- User should see the app's styles and scripts in the preview and at its published address even when the app writes its own links as `localhost` (e.g. a Laravel app that doesn't trust proxies); the sandbox's proxy points those links, redirects included, at the address the visitor used.
- User should see an app in the preview even when it refuses to be shown in frames (e.g. Rails' or Django's `X-Frame-Options: SAMEORIGIN`, a CSP `frame-ancestors`); the sandbox's proxy drops those for the preview only, so the published address keeps the app's own protection.
- User should see an app in the preview even when its own code refuses to run in a frame (e.g. NocoDB's "Not allowed" page); the proxy rewrites those checks (`self !== top` and the like) in preview pages and scripts only, so the app runs as it does in its own tab.

## SBX-002: Sandboxes stay up to date

- When the sandbox's tools change (guides, scripts, the proxy) or its image is rebuilt, existing sandboxes should get the change without anyone running a command, and without anyone waiting for it.
- A sandbox should be updated once its project has gone unused for 10 minutes (no open workspace, no agent working, no visits to its preview or shell through the platform), never when the project is opened or while someone uses it. A sandbox nobody uses is never woken just to update it; it's updated after its next use.
- A sandbox updated while idle should go back to sleep afterwards unless someone's using it (memory kept, woken by the next visit; SBX-007).
- Changed tool files (everything the image puts in `/opt/onedrop` except `start.sh`, `dockerd` and `shell-keys.js`) should be copied into the running sandbox, only the ones that changed, and the processes that use them restarted; no new sandbox, and nothing else in it changes. This works on Docker and Runtime, and doesn't need the image to be rebuilt first. On Blaxel, whose sandbox API can't write there, a rebuilt image gives a new sandbox instead.
- Before the agent starts a run, and before a task's copy is made, changed tool files should be copied in first (a second or two), so the agent always has the current guides and tools. A run never waits for a new sandbox.
- A task's copy should get changed tool files the same way before its agent's runs, and Source Control and the Changes tab should copy in the current Git tool and try again when the sandbox's is too old for what they ask, instead of failing.
- A new sandbox should be made, keeping its files, only when the image's base changed (`Dockerfile`, `start.sh`, `dockerd`, `shell-keys.js`) and a newer image has been built, when the sandbox runs on another provider than the configured one (SBX-005), or on Blaxel when its image was rebuilt.
- A Dockerfile change that only adds, removes or comments on tool files (its `COPY … /opt/onedrop/` lines) shouldn't count as a base change: sandboxes keep getting changed tool files without waiting for a new image.
- Updating keeps the app's files, App Storage, the agent's history, and everything in the sandbox user's home folder (such as a database or tools the agent installed there); the app restarts, and a published project is published again.
- Updated sandboxes should get the image's current shell setup (banner, prompt, aliases, prompt theme) even though the home folder is kept; lines the user added to `~/.bashrc` below the loader line, and a `~/.config/starship.toml` the user made, stay.
- User should see "Updating sandbox…" in the preview only while a new sandbox is actually being made (never the browser's "unable to connect" page from the old sandbox's address, and never while an update only waits in the queue), then the app again.
- An update that fails or is cut off partway (a deploy, a queue timeout) should leave the project on its old sandbox with every file; the old sandbox is only removed once the new one has them all. A new sandbox is made the same way a provider move is (SBX-005): short queue jobs, the files carried by a fresh snapshot.
- Two updates of the same sandbox should never run at once.
- An admin should be able to update outdated sandboxes now with `php artisan sandbox:update` (all, or one project).
- A sandbox updated by `php artisan sandbox:update` should go back to sleep once it's done unless someone's using it (memory kept, woken by the next visit), so a batch of updates doesn't keep every new sandbox running at once.

## SBX-003: Sandboxes on Runtime Cloud

- With `SANDBOX_PROVIDER=runtime`, each project's sandbox should run on Runtime Cloud, from the sandbox image built there with `php artisan sandbox:build-image`.
- The sandbox's settings and the user's AI credential should reach it at start without appearing in any command line.
- User should see the preview and the Shell tab through private Runtime preview links, handed out only to people allowed to see the project; the links should be renewed before their tokens expire.
- An admin should be able to make Runtime previews public (`RUNTIME_PREVIEW_VISIBILITY=public`, paid sandboxes only), so they show inside the workspace: private Runtime previews can't be embedded in another site's page. Public links carry no token and are handed out only to people allowed to see the project.
- Pausing, resuming, updating (files kept) and deleting a sandbox should work as they do with Docker.
- A sandbox made from an older image should be reported as outdated, so SBX-002 updates it.
- Sandboxes should use the free trial unless `RUNTIME_FUNDING=paid` is set; Runtime errors should reach the user with Runtime's hint.
- A paused Runtime sandbox should wake on the next command even when Runtime briefly has no room for it (the trial's running limit, a full host): commands wait a few seconds and retry, then say to try again in a moment instead of failing outright.
- When a Runtime sandbox doesn't answer (stuck waking up, or Runtime unreachable), a workspace panel should say within about 15 seconds that it didn't answer in time and to try again (`SANDBOX_WEB_WAIT_SECONDS`), instead of failing with a gateway timeout.
- While an update copies a Runtime sandbox's files, the app's processes should be frozen (not the sandbox paused, which a copy would wake), so a database is copied in a consistent state; if the update fails or is cut off, they should carry on where they were.
- When the trial's limit on running sandboxes is reached, creating one should wait for a free slot (up to two minutes) instead of failing at once.
- Old versions of the sandbox image should be deleted from Runtime every hour and right before the image is built there (`php artisan sandbox:prune-images`, `--dry-run` to only list them), since Runtime charges for stored images and caps how many an account holds. Versions under the image's names from before the rename (`zap-sandbox`, `zap-probe`) should go too. The current version, any newer build, and every version a running, paused or persistent sandbox came from should be kept; a build should go ahead even if the old versions can't be deleted.

## SBX-004: Sandboxes on Blaxel

- With `SANDBOX_PROVIDER=blaxel`, each project's sandbox should run on Blaxel, from the sandbox image pushed there with `php artisan sandbox:build-image` (docker/sandbox plus Blaxel's sandbox API).
- The user's AI credential should reach the sandbox as a secret setting, never in a command line.
- User should see the preview and the Shell tab through private Blaxel preview links, handed out only to people allowed to see the project; the links should be renewed before their tokens expire.
- An agent run should keep its sandbox awake until it ends, even with nobody watching; idle sandboxes should go to standby by themselves (SBX-007).
- Updating (files kept) and deleting a sandbox should work as they do with Docker, and a sandbox made from an older image build should be reported as outdated.
- While an update copies a Blaxel sandbox's files, the app's processes should be frozen, so a database the agent set up is copied in a consistent state; if copying fails, or the update is cut off (e.g. by a deploy), they should carry on where they were.
- Blaxel's errors (such as account limits) should reach the user in Blaxel's words.

## SBX-005: Switch sandbox providers

- An admin should be able to move every project to another provider by turning providers on and off, or putting them in another order, in Settings → Sandboxes (ADMIN-002): no command to run. Each sandbox (projects, computers, and tasks' copies) whose provider is off, or isn't the first one that's on and set up, should start moving at once, in the queue.
- A move should keep the project's files (uncommitted changes too), dependencies, App Storage and the sandbox user's home folder (the agent's history, a database the agent set up), and the new sandbox should start the app; a published project is published again.
- A move should keep every file in the project's folder, including a database the app runs in its own container (a compose stack's Mongo or Postgres, whose files belong to the container's user), with the same owners, so the app comes back with its data.
- A move should be done in a series of short queue jobs, none longer than about a minute, so it works on Laravel Cloud's Flex queues (90 seconds a job); work that takes longer (packing and unpacking files) runs in the sandboxes in the background, and the sandbox calls the app when it's done; nothing checks back on it (a safety check after 15 and 30 minutes catches a call that never arrives). A move of a typical project should finish in about a minute.
- A provider that can't make sandboxes yet (its sandbox image isn't built there) shouldn't become the one new projects run on and projects move to: the admin should see why, and nothing should change.
- A move shouldn't start while the project's agent is working in a sandbox that answers; the turn ending starts it. A message sent while a sandbox moves should run once the move is over.
- A move that hasn't started yet should be called off if the toggles change back so the sandbox is where its project should run after all.
- Sandboxes on several providers should work side by side, each driven by the provider it was created on; provider-specific behavior (renewing private preview links, the SSH notice) should follow each sandbox's own provider.
- An admin should still be able to move every project now with `php artisan sandbox:update`, or one with `php artisan sandbox:update {project}`; it runs the same move and waits for it.
- A move should make exactly one new sandbox, and leave no other sandbox behind at the provider, even when `sandbox:update` and the queue advance it at the same time.

## SBX-013: Sandboxes survive a provider that stops answering

- When a sandbox's provider doesn't answer (down, or the sandbox stuck), turning that provider off should still move its projects: the new sandbox gets the project's latest snapshot (SBX-009), or, without one, its code backup (SBX-006).
- User should see in the workspace that the project was moved from an earlier snapshot, and from when, so they know changes made after it may be missing.
- A sandbox that didn't answer should never be deleted while it may hold newer files. The platform should check on it whenever an admin opens Settings → Sandboxes (at most every 10 minutes, for 7 days), not on a timer; when it answers again, its files should be saved as a "recovered" snapshot (only if they differ from what the project got), and then it should be deleted.
- An admin should see recovered files in Settings → Sandboxes and be able to restore them into the project with one click (after a warning that changes made since the move would be replaced).
- A move that fails should leave the project on its old sandbox with every file, and the new sandbox should be deleted; the admin should see why and be able to try again. A failed move should drop off the list once the sandbox moves again, or once its project no longer runs on the provider it was going to.

## SBX-016: A sandbox deleted outside the app is replaced

- When user opens a project whose Docker sandbox was deleted outside the app (for example by `docker system prune`, which removes every stopped container), the project should move to a new sandbox with its latest snapshot (SBX-009), or, without one, its code backup (SBX-006), instead of showing a broken workspace.
- User should see in the project's chat, as soon as the rebuild starts, that its sandbox was deleted outside onedrop and is being rebuilt; and once it's done, what it came back with (the snapshot and its time, or the code backup), and that anything changed after that is gone.
- A project with neither a snapshot nor a backup should show its sandbox as failed, saying it was deleted outside onedrop and couldn't be replaced.
- When user opens a pull request's task whose copy was deleted, its pull request's branch should be checked out again in a fresh sandbox, and the task's chat should say commits pushed to the pull request come back and unpushed changes are gone.
- Any other task's deleted copy (or one whose agent is working, or whose Push or Pull is running) should show as failed with Try again, and the task's chat should say why.

## SBX-014: Sandboxes on E2B

- An admin should be able to run sandboxes on E2B (e2b.dev) by setting its API key in Settings → Sandboxes (or `E2B_API_KEY`), as the provider for projects that run their own Docker Compose when Runtime Cloud can't: E2B's VMs run Docker inside with its fast storage driver, which Blaxel can't.
- Each project's sandbox should start from the `onedrop-sandbox` template: the published sandbox image (docker/sandbox) with start.sh running, which the app has E2B build: when E2B is set up, when its size changes, when `php artisan sandbox:build-image` (`SANDBOX_PROVIDER=e2b`) asks, and when the `sandbox image` workflow says a new sandbox image was published from main. The workflow proves it's this repository's with a GitHub OIDC token; nothing waits on a build, and nothing checks back on it.
- An admin should be able to set E2B sandboxes' vCPUs, memory and disk in Settings → Sandboxes (4 vCPUs, 8 GB and 20 GB by default); saving a new size starts a build, and Settings shows how it's doing (building, built, or why it failed, saving again tries again). Sandboxes move to the new size once their projects sit unused (SBX-002).
- Docker inside sandboxes should be on for E2B unless an admin turns it off; turning it on or off moves its sandboxes to new ones (SBX-002).
- The sandbox's settings and the user's AI credential should reach it at start without appearing in any command line.
- User should see the preview and the Shell tab (WebSockets included) through E2B links the app hands out only to people allowed to see the project. Behind the Cloudflare gateway they're private: a sandbox's ports answer only with its traffic token, which the gateway sends as E2B's header. Without it (a local install, or Caddy on a server) they're public, at the sandbox's long random address, since a browser can't send the header; a sandbox made the other way is moved to a new one (SBX-002).
- A sandbox should pause with its memory kept as soon as nothing keeps it awake (SBX-007), and wake by itself, in about a second, on the next visit or command. The app sets E2B's deadline to when that is whenever it changes (someone's use, a run or job starting or ending), shortening it too, and pauses it at once when nothing's left.
- A sandbox E2B paused while it wasn't answering, which it refuses to wake with its memory, should still wake on the next visit or command: rebooted from its disk, files kept, with its preview, Shell and SSH started again, instead of failing with E2B's error.
- Running a command in it or copying files in or out should never put its deadline off: work that needs it awake holds it (SBX-007), so an update, a move or a long upload is never paused halfway, and a read can't keep it up.
- A change the platform sends to every running sandbox (the organization's secrets, a person's GitHub connection, the project's remote, a dev tunnel's address) should never wake one that's asleep: it reaches that sandbox when it next wakes, or before its agent's next run. Signing in with GitHub shouldn't start any sandbox.
- A sandbox should never pause while its agent works, however long a step goes without output: the run holds it from before it starts until it ends, renewed every 15 minutes while it lasts.
- The workspace's own preview and Shell frames should never wake a paused sandbox by reconnecting (SBX-007): the gateway answers them itself while it's asleep, and the Cloudflare Worker reuses an answer only while the sandbox is sure to stay awake, so it never forwards one of their requests to a paused sandbox.
- Keeping a sandbox awake should cost at most one E2B call every 10 seconds while someone uses it, plus one when a run or job starts or ends; the app never polls E2B.
- Pausing, resuming, updating (files kept), snapshots, moves (SBX-005) and deleting a sandbox should work as they do on Runtime.
- A provider that can't run Docker (Blaxel) should tell the agent so, and the agent should tell the user to have an admin put a provider that can first, not to turn on a setting that isn't there.
- A project made while a new image builds should still get its sandbox, from the last finished build; it moves to the new one once unused (SBX-002). Only a template that has never finished a build stops sandboxes from starting.

## SBX-018: Keep a sandbox awake while watching it

- User should see a notice in the workspace when nobody has touched it for half a minute, saying its sandbox is going to sleep and that the preview and Shell stay as they are.
- User should be able to keep the sandbox awake from that notice, for someone watching it with no input (a game or a video in the preview, a long build in the Shell): for an hour, with the page open or not.
- User should see until when it's kept awake, and be able to let it sleep again at once.
- Keeping it awake should never last longer than an hour from when it was asked: asking again starts the hour over, and then the usual rule (SBX-007) applies again. Sleep can never be turned off for good.
- Anyone who can see the project should be able to keep its sandbox (or a task's own copy, shown in its workspace) awake.

## SBX-019: The app never gets the owner's AI keys

- The owner's AI connection (an Anthropic, OpenAI, OpenRouter, Gemini or Ollama key, or a custom server's) should only reach the agent, for each run: never the sandbox's own environment, so the app, its dev server and its dependencies can't read it.
- The app's start script, the published copy (PUB-005) and the Shell should start without those keys, even in a sandbox made before this. The Shell's agents sign in on their own (SBX-012), and `ask` keeps getting the project's AI from the platform.
- An organization secret of the same name (an app's own `OPENAI_API_KEY`, say) should still reach the app as before (SECRET-003).

## SBX-015: Cloud sandboxes report back to a local install

- Developer should be able to run projects on a cloud provider (E2B, Runtime, Blaxel) from a local install: `composer run dev` opens a public cloudflared tunnel (`php artisan sandbox:tunnel`) when `SANDBOX_CALLBACK_URL` is private and cloudflared is installed, and cloud sandboxes report agent events through it.
- User should see the agent's work stream into the chat on a cloud sandbox as it does on Docker, including after the tunnel restarts with a new address mid-turn.
- User should see a message saying why, instead of "Thinking…" forever, when a cloud sandbox has no address it can reach the app at.
- Through the tunnel, the app should answer only what sandboxes call (agent events, the file watcher, `ask`, Drive, "Sign in with OneDrop"), never the login or any page.
- Sandboxes on this machine (Docker, computers), and every sandbox when `SANDBOX_CALLBACK_URL` is public, should keep using `SANDBOX_CALLBACK_URL`.

## SBX-006: Checkpoints and code backups

- User's changes should be saved after every agent turn (finished or stopped), whichever agent ran it: always as a private checkpoint (SCM-002), and also committed to git in `/workspace` with the prompt as the commit message unless the project leaves its changes for the user to commit (SCM-003); a turn that changed nothing saves nothing.
- A project without a git repository should get one (branch `main`) on its first checkpoint; one that already has a repository keeps its branch and history.
- Checkpoints should never include `node_modules`, `vendor`, `.cache` or `.env` files (except `.env.example`), whatever the app's `.gitignore` says.
- A repository in the middle of a merge or rebase should be left alone.
- After each turn the platform should copy the project's whole git history, checkpoints included (a verified git bundle), to its backup disk (`SANDBOX_BACKUP_DISK`), outside any sandbox provider, and remember which commit and checkpoint it holds; a turn with nothing new copies nothing. Uncommitted edits are saved as a checkpoint first, so they're backed up too.
- A sandbox that gets a fresh workspace (recreated without its files, or its old sandbox is gone) should get the project's code back from the backup, with its branches and checkpoints, its uncommitted changes as uncommitted changes, and start the app.
- Deleting a project should delete its backup.

## SBX-007: Sandboxes sleep unless someone uses them or work holds them

- A sandbox should be awake only while one of these holds, and sleep (memory kept) as soon as none does: a person used it in the last half minute; an agent run is going in it; a platform job is working in it; someone asked to keep it awake (SBX-018). Nothing else should keep it awake.
- A person's use should be: input in its open workspace (clicks, typing, scrolling, mouse movement, coming back to the tab, in the page or reported from inside its preview or Shell), opening its page, or a visit through the gateway to its preview, its Shell or an app published from it through a domain, from anywhere but the workspace's own preview and Shell frames.
- The workspace's own preview and Shell frames should never count as use, nor wake a sleeping sandbox: their traffic (a dev server's reload socket reconnecting, an app polling) isn't a person. While it sleeps the gateway answers them that it's asleep, and they stay on the page as they were: the preview's page keeps its state (scroll, open dialogs, form input), and a Shell reconnects to the same session once the sandbox is woken.
- The page's own reloads (the sidebar's, polling while the agent works, a reload after a run ends, any load from a tab nobody's looking at) and a panel polling for news should never count as use.
- A visible workspace nobody touches for half a minute should stop keeping its sandbox awake, even with its window focused; a preview or Shell that merely has focus doesn't count. The sandbox sleeps half a minute after the last use, and using the page again wakes it, in about a second, without reloading its preview.
- Reading from a sleeping sandbox (a panel's request for data, a status check, a listing) should never wake it or put its sleep off: the panel says the sandbox is asleep and wakes as soon as the page is used. Doing something there (saving a file, a commit, running the tests) is someone using it, and wakes it.
- A platform job working in a sandbox (an update, a move, a snapshot and its upload, making a task's copy, a task's Git work, a pull, a deploy's packing, the checks and backup after a turn) should hold it awake from start to end, failure included, and let it sleep when it's done unless someone's using it. A job that never says it's done lets go after its cap (15 minutes, or as long as the job may run). A job queued as an agent run ends holds the sandbox from then, so it doesn't sleep and wake in between.
- A sleeping sandbox should wake, carrying on where it was, when its project is opened, when its workspace is used, when the gateway sends someone to it, and when an agent run or platform job starts in it.
- When user comes back to the workspace's tab and its sandbox had been asleep, the chat and sandbox status should catch up on anything missed, without the chat scrolling. A preview whose dev server reloaded it onto the gateway's "asleep" notice should reload by itself once the sandbox is awake; any other stays as it was.
- A sandbox that fell asleep while someone kept using its workspace (the computer slept) should be woken by the workspace's next ping, within about 10 seconds.
- Docker sandboxes should be frozen (no CPU, memory kept) within 15 seconds of having nothing to keep them awake, and stopped once asleep for a while (`SANDBOX_DOCKER_STOP_AFTER_MINUTES`, 5 by default; 0 never), freeing their memory; a stopped one starts again in a second or two, with its files. On Laravel Cloud, which has no Docker sandboxes, the check shouldn't be scheduled.
- E2B sandboxes should sleep at the deadline the app sets (SBX-014). Runtime and Blaxel sandboxes pause by themselves after about a minute with no requests; a Runtime sandbox nothing keeps awake any more (a run or a job ended with nobody using it) should be paused at once. A project moved to a person's own computer (DESK-010) sleeps the same way: the desktop app freezes it once nobody uses it and stops it a few minutes later.
- An app published from the sandbox over Tailscale should keep it awake while it's live, since its visitors never pass the gateway that would wake it; one published through a domain wakes it on each visit; a hosted app (HOST-001) runs without it.
- Task copies (TASK-003) should sleep and wake the same way.
- A sandbox whose container was removed outside the app should be replaced when its project is opened (SBX-016).
- A Docker sandbox stopped outside the app (Docker Desktop, a restart) should start again when its project is opened or its workspace is used, and its preview and shell links should keep working: each container keeps its host ports across restarts, and links are refreshed for containers made before that.
- A Docker sandbox whose host folders (its App Storage, or its user's Claude sign-in) were deleted while it ran should mend itself the next time it's woken (its project opened, its workspace used): the folders are made again and the sandbox restarts so it can write to them, and its preview reloads. Otherwise a Claude sign-in there says "Login successful" but doesn't stick.

## SBX-008: Run a project's own Docker Compose

- With Docker inside sandboxes turned on (Settings → Sandboxes → Docker), each sandbox should have its own Docker, so a project's own `docker-compose.yml` runs in it unmodified, and the agent and the Shell tab can use `docker` and `docker compose`.
- With Docker inside sandboxes turned on for Runtime Cloud (Settings → Sandboxes → Runtime Cloud), Runtime sandboxes should start their own Docker on their own disk, with no privileged mode or extra volume (Runtime sandboxes are VMs); Elasticsearch's `vm.max_map_count` should be raised where the sandbox allows it.
- Sandboxes should only get `--privileged` for this on a local install; a server needs a container runtime that makes Docker in a container safe (such as Sysbox), and a privileged setting there should fail with a message saying so.
- Each sandbox's Docker should keep its images, containers and volumes on its own volume, deleted with the sandbox.
- A sandbox's Docker should start again when the sandbox restarts, so an app that runs on it (e.g. its database) comes back.
- Turning Docker inside sandboxes on or off (on either provider), or switching between privileged and runtime on Docker, should update existing sandboxes (files kept), as other sandbox changes do. Runtime with no container runtime set should fail with a message saying what to set.
- `/opt/onedrop/compose init` should set a project up to start with its compose stack: it picks the compose files (the base file, its override, and an `arm64` overlay on arm64 machines), the web port the preview shows (or the one given), writes `.onedrop/dev`, and restarts the preview.
- User should see the chosen service in the preview; restarting the preview restarts the stack, recreating services whose config (compose files, `.env`) changed.
- The Files panel should still list the project's files when a service keeps data the sandbox user can't read (such as Mongo's data folder); those folders are skipped.
- `init` should say why a stack can't start (no compose file, a missing env file, a port the sandbox already uses).

## SBX-009: Project snapshots

- Each project's whole state should be kept outside every sandbox provider, on the snapshot disk (`SANDBOX_SNAPSHOT_DISK`, the backup disk by default): its workspace with uncommitted changes and git history, its installed dependencies (every `node_modules` and the top-level `vendor`), the sandbox user's home folder without caches (a database the agent set up, tools, the agent's history), and App Storage.
- A snapshot should be taken after every agent turn, once the project has gone unused for 10 minutes (so work done only in the Shell or the app is kept too), before an update or move gives the project a new sandbox, and daily for projects whose sandbox was used that day; a sandbox nobody used, or unused since its latest snapshot, isn't woken for one, and a suspended sandbox the daily snapshot does wake should be suspended again once it's taken.
- Taking and restoring a snapshot should run in the sandbox in the background, and the sandbox should call the app when it's done, so no queue job waits on it or checks back however large the project; a safety check after 15 and 30 minutes catches a call that never arrives.
- A layer that hasn't changed since the previous snapshot shouldn't be packed or stored again; dependencies are stored again only when a lockfile or the set of dependency folders changes.
- The app's processes should be frozen while the workspace, home folder and App Storage are packed, so a database is captured in a consistent state, and carry on where they were afterwards (also if packing is cut off).
- On an S3-compatible disk (Laravel Cloud, AWS, any bucket), sandboxes should upload and download their layers straight to and from it through signed links that last 30 minutes, never through the platform's servers, and never holding storage credentials; links never appear in a command line.
- On a local disk (a laptop or single server), Docker sandboxes should be snapshotted by the platform on the same machine, without HTTP. Remote sandboxes with a local disk take no snapshots, and their updates copy files through the platform as before.
- An update should restore the new sandbox from a fresh snapshot of the old one (the old one stopped once it's taken), keeping the agent's history; if the restore fails, the project stays on its old sandbox with every file.
- A project whose sandbox is gone should get its latest snapshot back with `php artisan sandbox:recreate {project} --keep-files`, not only its code.
- An admin should be able to list a project's snapshots and give it a new sandbox from any of them with `php artisan sandbox:restore {project} [snapshot]` (`--list` to list).
- The latest 10 snapshots of each project, and the newest of each of the last 7 days, should be kept; older ones, and stored layers no kept snapshot uses, deleted daily.
- Sandboxes made from older images should be snapshotted too: the snapshot tool only needs what every image has and is copied into them when missing (SBX-002).
- Deleting a project should delete its snapshots.
- A snapshot should leave out files and folders the sandbox user can't read (a container's own data folder in the project, such as a database's), instead of failing.
- A snapshot should hold its sandbox awake until it's uploaded (SBX-007), and a project that went unused should have its sandbox sleep again after its snapshot, even when the snapshot fails, not left awake.

## SBX-010: Serverless apps run in the sandbox

- User should be able to ask for an app built as serverless functions (Cloudflare Workers or Pages, AWS Lambda with SAM, Vercel, Netlify and others) and see it in the preview, served by the platform's local emulator from `.onedrop/dev`.
- The agent should never need the user's cloud account to run the app: no `wrangler login`, `vercel login` or AWS keys. A tool that can't run without one (`vercel dev` for a bare `api/` folder) should be explained, and only used if the user adds its token in Tools → Secrets.
- AWS services the functions use (DynamoDB, S3, SQS) should run as local stand-ins in the sandbox's Docker, reached through the AWS SDK's `AWS_ENDPOINT_URL_*` settings, with no code that only works locally.
- Lambda apps with SAM should say they need Docker inside sandboxes (SBX-008) when it's off.
- The agent shouldn't deploy to the user's cloud; Publish serves what the preview runs.

## SBX-011: Cloud and service CLIs in the shell

- User should be able to run the common cloud, hosting, database and infrastructure CLIs in the Shell tab and over SSH without installing them: `aws`, `sam`, `gcloud` (with `gsutil`, `bq`), `az`, `wrangler`, `vercel`, `netlify`, `fly`, `railway`, `render`, `doctl`, `cloud` (Laravel Cloud), `supabase`, `firebase`, `neonctl`, `turso`, `pscale`, `mongosh`, `gh`, `glab`, `stripe`, `terraform`, `tofu`, `pulumi`, `kubectl`, `helm`, `k9s`, `cloudflared`, `eas`, `rclone` (cloud storage), `bun`, `deno` and `go`. The agent can run them too.
- The first time one is run, it should install itself (a message says so), then run with the arguments given; after that it starts straight away. Two shells running it at once install it once.
- A failed install should say it failed and leave nothing half-installed, so the next run tries again.
- A copy the user or the app installed (e.g. the app's own `wrangler` in `node_modules`, or a tool in `~/.local/bin`) should win over the platform's.
- User should be able to see every one, its version and whether it's installed with `onedrop-tool list`, and install some ahead of time with `onedrop-tool install`.
- The image should also have `psql` and `pg_dump` (the newest major, so they work with any server version), `mysql`, `redis-cli`, `python3` (with `venv` and `pip`), `uv`/`uvx`, `pnpm` and `yarn` (through corepack), `yq`, `xh` and `shellcheck`.
- Every tool in the image and every first-use tool should be kept current: one pull request a week bumps their versions and the base images (by digest, so Debian security fixes come with them), with the agent CLIs in a pull request of their own. Each such pull request builds the image and installs and runs every tool on both architectures before it can merge.
- A newer version of a first-use tool should reach running sandboxes like any other tool file (SBX-002), without a new image, and install on its next use.

## SBX-012: Ask the project's AI and run coding agents in the shell

- User should be able to type `ask <question>` in the Shell tab or over SSH and get a short answer from the project's AI, streamed into the terminal, without setting anything up: the same AI and model the project's chat uses (their own connection, a Claude subscription through Claude Code's sign-in, a ChatGPT sign-in, or the organization's AI credits).
- What's piped in should go with the question (`cat error.log | ask why`, `git diff | ask write a commit message`); a pipe with no question asks what it shows.
- The AI should be able to read the project's files to answer, but not change files or run commands; it gives the commands instead.
- No AI credentials should be kept in the sandbox for `ask`: each question gets them from the platform through a signed address the sandbox got when it was created, so `ask` always uses the AI the project uses now and stops working when the sandbox is deleted.
- With no AI to ask (nothing connected, credits run out, a ChatGPT sign-in that can't be refreshed), `ask` should say why in one line. A sandbox from before `ask` should say it works once the sandbox is updated.
- The Shell should also have the common coding agents: Claude Code, Codex and OpenCode in the image; pi, fx (Vercel Labs) and the Gemini CLI installed on first use (SBX-011). They sign in with their own logins (`claude`, `codex login`, `fx login`, pi's `/login`, `gemini`). Keys connected in Settings → AI never reach the Shell (SBX-019).
- The Shell's welcome banner should mention `ask` and the agents.

## SVC-001: Services tab

- User should be able to open a Services tab from the workspace's "+" menu and see what's running in the project's sandbox, updated every few seconds while it's shown.
- User should see what the preview runs (the whole `.onedrop/dev` script with its comments and indentation, syntax-highlighted and scrollable when long, or the placeholder page), whether it's running, and be able to restart it.
- User should see every container the sandbox's own Docker runs (SBX-008), grouped by compose project, with each one's service, state (running, restarting with its exit code, stopped), how long, and its published ports.
- User should be able to read a container's recent logs by clicking its row (or its arrow, from the keyboard), and restart, stop or start it without the row opening.
- User should see logs in color: the colors a program prints itself (ANSI), otherwise timestamps, levels (errors in red, warnings in amber), keys, quoted strings, URLs and durations (amber from 100ms, red from 500ms), with dot leaders dimmed.
- User should be able to search a container's logs, seeing only the matching lines with each match marked and how many lines matched.
- User should be able to search like Papertrail: several words must all appear, `"a phrase"` matches exactly, `-word` excludes, `OR` gives alternatives, and parentheses group.
- User should be able to click a matching line to clear the search and see it highlighted among the lines around it.
- User should be able to turn on Live to load new log lines every few seconds, staying at the newest line unless they scroll up.
- User should be able to expand a container's logs into a large view with its latest 2,000 lines (instead of 200), keeping the search.
- Restarting a compose service should pick up changes to `.env` and the compose files (recreating it only when its config changed).
- A container the user stops should stay stopped until they start it or restart the preview.
- User should see the other ports open in the sandbox and what uses them (the host proxy, the Shell tab, SSH, the app).
- User should see why nothing is shown when the sandbox isn't running, and a note when the sandbox has no Docker.
- Only people who can change the project should be able to restart, stop or start things; anyone who can see it can see the tab.

## SVC-002: All logs in one view

- With more than one container, user should be able to open **All logs** in the Services tab and read every container's latest lines merged in time order (the latest 200, or 2,000 expanded), each labelled with its service in a color of its own.
- A container is labelled by its compose service, or by its name when it has no service or two compose projects share the service name.
- User should be able to search, tail Live, expand and see a match in context in All logs like in a single container's logs, and search by a service's name to keep its lines.
- One container's colors (ANSI) shouldn't spill onto another's lines.

## AGT-001: Real coding agent

- When user sends a message, OpenCode should run inside the project's sandbox using the user's default AI (Anthropic key, OpenAI key, or OpenRouter).
- User should see the agent thinking, then each step as it happens (reading, editing files, running commands) and its replies.
- The agent should remember the conversation across messages in the same project.
- A run whose end never arrives (its sandbox restarted or was lost mid-turn) should end by itself within about 15 minutes of the agent being gone, with "The agent stopped without finishing its turn" in the chat, so the chat doesn't stay working for good.
- Only one agent run should happen at a time per project; messages sent while it works are queued (see AGT-003).
- The agent should start on a message within seconds even while long background work (copying a task's app, checking out pull requests) is queued: agent turns run on their own workers.
- The preview should switch from the placeholder to the app's dev server once the agent sets one up, and restart when the agent asks.
- User should see a clear message if the agent fails or their AI can't be used.
- User should see a plain explanation with a link to add credits when their AI account's balance is too low.
- Agent events should only be accepted from the project's own sandbox (per-sandbox secret token).

## FILE-001: Browse project files

- User should see the project's files in a panel on the right of the workspace, as a folder tree.
- User should see a colored icon for each file and folder that shows its type (JavaScript, JSON, images, config, etc.).
- User should be able to open a file and read its contents in a tab next to the preview.
- User should see new files appear while the agent works, and be able to refresh the list.
- User should be able to hide and show the files panel; it starts open only on wide screens.
- On a phone, the files panel should cover the workspace when shown, close when a file is opened, and start closed whatever was chosen on a wider screen.
- User's choice to hide or show the files panel should be remembered in their browser across reloads.
- Large folders (node_modules, vendor, .git) should be listed but not expanded.
- Images (SVG too), video, audio and PDFs should show as they are, with video and audio playable and seekable; other binary and very large files should show a notice instead of garbled or partial content.
- Only the project's owner (or an admin) should be able to read its files, and only inside the project's workspace.

## FILE-002: Edit project files

- User should be able to edit an open file in an editor with syntax highlighting for its language.
- User should be able to save with a Save button or Cmd/Ctrl+S, which writes the file into the sandbox.
- User should see when a file has unsaved changes, and be asked before discarding them.
- Unsaved edits should not be overwritten when the agent changes the same file; saved files should pick up the agent's changes.
- Saving should keep the file's permissions (e.g. executable scripts stay executable).
- Only the project's owner (or an admin) should be able to save files, and only inside the project's workspace.

## FILE-003: Files panel menu

- User should be able to open a "⋮" menu in the files panel header.
- User should be able to create a new file (by name or path, e.g. `src/utils.ts`) and have it open in the editor.
- User should be able to create a new folder.
- User should see an error instead of overwriting when a file or folder with that name already exists.
- User should be able to upload a folder from their computer into the project, keeping its structure; `node_modules`, `.git`, `vendor` and `.cache` inside it are skipped.
- User should be able to download the project as a zip (without `node_modules`, `.git`, `vendor` and `.cache`).
- User should be able to hide and show hidden files (names starting with a dot); the choice is remembered in their browser.
- User should be able to close the files panel from the menu.
- Only the project's owner (or an admin) should be able to create, upload or download files, and only inside the project's workspace.

## FILE-004: Files panel follows changes from anywhere

- User should see files that are added, removed or renamed appear in the Files panel right away (within a second or so), whether the agent, the Shell or the running app made them.
- The sandbox should watch its files and tell the platform when files come or go; files inside `node_modules`, `.git`, `vendor` and `.cache`, SQLite journals and editor swap files shouldn't count, and neither should a file made and removed again straight away.
- The platform should push each change to the open Files panel (LIVE-001); the panel should only reload the tree after such a change, and only for the sandbox it's showing (Main's or the task's copy).
- Without a live connection, the Files panel should check for changes every few seconds instead, without calling into the sandbox, only while the panel is open and the page is visible.
- Sandboxes made before the watcher should keep reloading the tree as the agent works.
- Only the sandbox itself (through the signed address it was created with) should be able to report changes, and only for itself; only the project's owner (or an admin) should be able to check them.

## FILE-005: File and folder actions

- User should be able to open a "⋮" menu on any file or folder in the files tree, shown on hover, or by right-clicking it.
- User should be able to rename a file or folder, or move it into a folder by typing a path; an open file stays open under its new name.
- User should see an error instead of overwriting when the new name is taken, and a folder can't be moved inside itself.
- User should see a "Search files" box at the top of the files panel that filters the tree to file and folder names containing what they type, with their folders open; Escape clears it.
- User should be able to search inside one folder from its menu; the box shows that folder, and clearing it searches the whole project again.
- User should be able to add a file (opened in the editor) or a folder inside a folder, and to collapse all its child folders.
- User should be able to open a new Shell in a folder (a file's own folder, for files); the Shell only starts in folders inside the workspace.
- User should be able to copy a file's or folder's path, and a link to the project with a file open.
- User should be able to download one file as it is, or one folder as a zip named after it (without `node_modules`, `.git`, `vendor` and `.cache`).
- User should be able to delete a file, or a folder and everything in it, after confirming; an open file that's deleted closes.
- Only the project's owner (or an admin) should be able to rename, delete or download files, and only inside the project's workspace, never the workspace itself.

## FILE-006: Go to a file by name

- User should be able to press Cmd+P (Ctrl+P on Windows and Linux) anywhere in the workspace, including in the editor and in a Shell, or choose "Go to file…" from the files menu, to open a "Go to file" box with the cursor in it.
- User should be able to type letters of a file's name or path in order (e.g. `usctl` for `UserController.php`) and see matching files, best first: letters at word starts and in the file's own name rank highest, with the matched letters highlighted.
- User should see the files they opened most recently first before typing anything.
- User should be able to move through the results with the arrow keys and open one with Enter or a click; Escape closes the box.
- It should work with the files panel closed, list hidden files, and never list files inside `node_modules`, `vendor`, `.git` or `.cache`.
- User should see a message instead of results while the sandbox isn't running.

## FILE-008: Search inside files

- User should see a "Search in files" box below "Search files" in the files panel, and be able to press Cmd+Shift+F (Ctrl+Shift+F on Windows and Linux) anywhere in the workspace to open the panel with the cursor in it.
- User should see matching lines as they type, grouped by file with a count, each match highlighted and its line number shown; folding a file hides its lines.
- User should be able to turn on Match case, Match whole word and Use regular expression; an unfinished regular expression shows a message instead of results.
- User should be able to click a match to open the file with the match selected and scrolled into view.
- The search should include hidden files and skip `node_modules`, `vendor`, `.git`, `.cache`, files the project's `.gitignore` lists, binary files and files over 1 MB.
- The search should stop at 1,000 matches (or 10 seconds) and say the results were cut short; long lines are shown around the match.
- A folder chosen with "Search this folder" should limit this search too; Escape clears the box and shows the tree again.
- Only the project's owner (or an admin) should be able to search its files, and only inside the project's workspace.

## FILE-007: Restart after saving a startup file

- After saving a file the app only reads when it starts (a `.env` file, `.onedrop/dev`, or a Docker Compose file), user should be asked whether to restart the preview.
- User should be able to restart the preview from that prompt, or dismiss it with "Not now".
- User should see when the preview is restarting, or why it couldn't restart.
- Saving example env files (`.env.example`, `.env.sample`, …) or any other file should not ask.

## TAB-001: Workspace tabs

- User should see Shell, Services and Console tabs open next to Tools and Preview when opening a project, with Preview showing.
- User should be able to add tabs next to Preview from a "+" menu, and close them.
- User should be able to drag Console, Shell, Requirements, Tests and file tabs into a different order; Tools and Preview stay first.
- User should be able to open a Console tab showing the app's dev-server output as it happens.
- User should be able to clear the console view.
- User should be able to open a Shell tab with an interactive terminal in the project's workspace, and open more Shells next to it (Shell 2, Shell 3…), each its own session.
- A Shell tab should keep its session while the user switches tabs.
- User should be able to type in the Shell tab straight away: the terminal gets the cursor when the tab opens or is switched back to.
- User should see a OneDrop banner with the project's name and a few shell tips when a Shell tab (or SSH session) starts, once per terminal.
- A Shell should start (or, after a reload, reattach to its session) the first time its tab is on screen, so on a phone the banner fits the screen and isn't cut off at the top.
- User should have modern command-line tools in the Shell tab: `bat` (view files with highlighting), `rg` (search), `fd` (find files), `z` (jump to directories), `jq` (JSON), `btop` (processes), `lazygit` (git), `micro` (editor, also used for commit messages), `vim` and `ncdu` (what's using disk space).
- User should be able to click a link printed in a Shell, even one long enough to wrap onto several rows (e.g. Claude Code's sign-in URL): hovering any of its rows underlines the whole link, and clicking opens the whole address.
- User should see file listings (`ls`, `ll`, `la`, `tree`) with folders first, colours, a git column and relative times; `ls` with GNU-only flags (e.g. `-ltr`) should still work.
- User should see a clear notice when the console or shell isn't available (e.g. sandbox not running, or an older sandbox without a shell).

## TAB-002: Console colors and search

- User should see the Console's output in color, like the Services tab's logs (SVC-001): the colors the dev server prints itself, otherwise timestamps dimmed, levels (errors in red, warnings in amber), keys, quoted strings, URLs, and durations (amber from 100ms, red from 500ms), with dot leaders dimmed.
- User should see the colors tools print in a terminal (Vite, npm, Laravel's `artisan serve`, Docker Compose service names) even though the dev server's output goes to a file.
- User should not see stray escape codes, even when one arrives split across two reads.
- User should be able to search the Console with the same syntax as service logs (words, `"a phrase"`, `-exclude`, `OR`, parentheses), seeing only the matching lines with each match marked and how many lines matched.
- User should be able to click a matching line to clear the search and see it highlighted among the lines around it.
- New output should keep coming in while searching, and the Console should stay at the newest line unless the user scrolls up.

## LAYOUT-001: Hide the chat

- User should be able to hide the chat with a button at the left of the workspace's tab bar, so the workspace takes the whole width, and show it again with the same button.
- User's choice should be remembered in their browser across reloads and projects.
- A draft in the chat box should still be there when the chat is shown again.

## LAYOUT-002: Split the workspace into panes

- User should be able to split the workspace from a pane's split menu, side by side ("Split right") or one above the other ("Split down"), up to four panes; the new pane opens a new Shell.
- Each pane should have its own tabs, "+" menu and status; tabs added from a pane's "+" menu open in that pane, and anything else that opens a tab (a file, "Open shell here", the Tests of a requirement) opens it in the pane last used.
- User should be able to drag a tab onto another pane's tab bar to move it there; Tools and Preview move too but can't be closed and stay first in their pane.
- Moving a tab between panes should keep it as it was: a Shell keeps its session and the preview doesn't reload.
- User should be able to resize panes by dragging the line between them; double-clicking it makes them equal.
- User should be able to close a pane (when there's more than one); its tabs move into the pane next to it. A pane whose last tab is closed or moved away closes.
- "Open shell here" and "Sign in to Claude" should open a new Shell instead of restarting one that's open.

## LAYOUT-003: Put panes under the chat or the preview (planned)

- User should be able to drag a tab (e.g. a Shell) into a pane under the chat, or under the preview, and resize it.
- User's layout should be remembered for each project.

## LAYOUT-004: See the preview at phone and tablet sizes

- User should be able to choose Desktop, Tablet (768px) or Mobile (390px) from a size menu in the Preview's header.
- At Tablet or Mobile the app should show at that width, centered in the pane; Desktop fills the pane.
- Changing the size shouldn't reload the preview.
- User's choice should be remembered in their browser across reloads and projects.

## LAYOUT-005: Reloading keeps the workspace as it was

- User should see the same panes, tabs, pane sizes and showing tab after reloading a project's page, including Shells, the open file, the Tools section and the Tests tab's requirement.
- User's Shells should come back with the same session after a reload: what was on screen and anything still running in them are still there.
- User should be able to scroll back through a Shell's last 10,000 lines of output, also after a reload.
- User should see the preview on the page of the app it was on before the reload.
- User should find a half-typed chat message, the files panel's search and recently opened files (for "Go to file") still there after a reload, and the chat scrolled where it was.
- A new browser tab on the same project should start with the default layout and new Shells, not share the other tab's.
- A Shell tab that's closed should end its session.

## LAYOUT-006: Chat and workspace as tabs on small screens

- On a small tablet, user should see Chat and Workspace tabs at the top of a project instead of the chat above the workspace, each taking the whole screen; on a phone, Chat is in the tab bar along the bottom (LAYOUT-007).
- User should be able to switch between them without losing the chat's draft or reloading the preview.
- User should see that the agent is working on the Chat tab while the workspace is showing.
- Sending something to the chat from the workspace (a marked-up or inspected preview) should switch to the Chat tab.
- "Sign in to Claude" should keep the Chat tab, where its panel is; signing in in the Shell instead should switch to the Workspace tab, and a successful sign-in should switch back to the Chat tab.
- On a phone, the workspace's tab bar should leave out the preview's address, the preview size menu and the split menu, so its buttons fit on one line.

## LAYOUT-007: Tabs and header buttons on a phone

- On a phone, user should see one tab bar along the bottom of a project: Chat, Preview (Desktop on a computer), Tools, Shell and More, each one tap away.
- Shell should show the Shell last on screen, or open one when none is.
- More should open a sheet listing the open tabs not already in the bar (to switch to or close), then an "Add a tab" grid of the tabs that can be opened; it should show how many other tabs are open, and, while one of them is showing, that tab's name and icon instead.
- On a phone, a pane's own bar (the tab strip on wider screens) should show only when it has something to say: a sandbox state like "Starting sandbox…" or the open file's path.
- The preview's own toolbar should keep Back, Forward, Reload, Inspect and Annotate, with "Open in a new tab" and "Open in a new window" in a "⋯" menu at its end; the files panel should open from More; the Console's clear button should be in its search bar.
- On a phone, the header should show only the sidebar button, the project's name (on one line, cut short if it's long), one "⋯" menu and Publish with its label.
- On a phone, the button that opens the sidebar should be the usual menu icon (☰).
- The "⋯" menu should hold the git actions (Commit…, with how many files changed, Push, Undo last commit, Create PR) and Share; Share should open as a sheet from the bottom. A dot on "⋯" should show there are changes to commit.
- Panels opened from the header (Share, Publish) should fit the phone's screen.

## LAYOUT-008: Reach every tab when they don't fit

- When a pane's tabs don't fit its bar, user should be able to scroll them sideways by swiping, with a trackpad, or with a mouse wheel turned up and down.
- An edge the tabs go past should fade out, so it's clear there are more.
- User should be able to pick any of the pane's tabs from a menu (˅) at the end of its tabs, shown only while they don't fit.
- The showing tab should stay in view: when it's opened, picked from the menu, or the pane gets narrower.
- The tabs should get the room before the pane's status, and the bar's buttons ("+", split, the files toggle) should stay in place, whatever the width.
- On a phone, user should be able to swipe along the bottom tab bar to go to the next tab (left) or the previous one (right), in the bar's order: Chat, Preview, Tools, Shell, then the tabs behind More. A short swipe should count as a tap.

## TOUCH-001: Tablets and phones show what others show on hover

- On a screen that can't hover (a tablet or phone), user should always see the buttons other screens show only on hover: a file's actions in Source Control and the files panel, each list's stage and discard all, a commit's menu, a project's New task and menu in the sidebar, a task card's actions on the board, Run and Take over in Tests, Copy address on the preview, Pin on the Apps page, Copy in App Storage commands, the model picker's row action, and the screenshot arrows.
- The sidebar's button to show a project's tasks should show as a small badge on its icon there, so tapping the icon doesn't toggle the tasks unseen.
- Icon buttons should be at least 36px to tap on such a screen, and the dividers between panes and panels wider to grab.
- User should be able to move a tab to another pane from a pane's split menu ("Move this tab to pane 2"), without dragging.
- A tab that's opened or shown (from the header, Tools or "+") should scroll into view in its pane's tab bar when the tabs don't fit.
- With a mouse, they keep showing on hover, as before.

## PUB-001: Publish a project

- User should be able to publish a project from a Publish button in the workspace header.
- User should be able to choose who can open it: Private (the team: people on its tailnet, or signed in to OneDrop when published to the server's domain, see PUB-002) or Public (anyone on the internet with the URL).
- User should see the status (publishing, live, failed), who published it and when, and the URL with a copy button.
- The button should say Republish once published; republishing can change who can open it.
- User should be able to unpublish.
- Each project should get its own URL (https://<project>.<tailnet>.ts.net), even when the platform runs on a laptop.
- The preview and published URLs should work with any framework's dev server without per-app host/origin configuration (requests reach the app as localhost). Published URLs serve the app's production copy, not the dev server (PUB-005).
- Recreating a published project's sandbox should publish it again automatically.
- Without a Tailscale auth key, user should be able to approve the project in Tailscale through a sign-in link in the Publish panel; publishing continues once approved.
- Approval should only be needed once per project (republishing reuses it).
- User should see a clear explanation if publishing fails (e.g. key rejected, Funnel not allowed for the tailnet).
- If Funnel (public) or HTTPS certificates are off for the tailnet, user should see a link to turn them on in the Publish panel; publishing continues by itself once they're on.
- While publishing, the Publish button in the header should show a spinner and say Publishing…, so user can see it is still working with the panel closed.
- Publishing should never stay "Publishing…" forever: if it stops unexpectedly, user should see it failed and can try again.
- A hiccup while checking on publishing (a timed-out command, a busy database) should not fail it: it checks again, and only fails once it runs out of time.

## SHARE-001: Share a project to show it off

- User should be able to share a project from a Share button in the workspace header, which gives it a public page at `/s/<slug>` on OneDrop.
- Sharing should be off until the user turns it on; the slug includes a random part, so unshared projects can't be guessed.
- User should be able to choose what prompt the page shows (the project's first prompt by default) and edit it before and after sharing, so nothing private goes public.
- User should be able to choose which page of the app the screenshot shows (`/` by default).
- The share page should show the project's name, the owner's first name, the prompt, a screenshot of the app, how many prompts it took, and which agent built it. It should never show the rest of the chat, the code, or anything else.
- The share page should link to the running app only when the project is published as Public and live.
- OneDrop should take the screenshot in the project's sandbox and render a 1200×630 preview card from it (the prompt, the app, and the OneDrop mark), in the background.
- The screenshot and card should be kept on the app's default disk, so every OneDrop instance can serve them (e.g. object storage on Laravel Cloud).
- Pasting a share link into Slack, X, LinkedIn, iMessage, etc. should show that card, with the project's name and prompt as the title and description. Before the card is ready, the page should use OneDrop's own card.
- User should see the card, its status (rendering, ready, failed with a reason), the link with a copy button, quick links to post on X and LinkedIn, and how many views and remixes the page has had.
- User should be able to refresh the card (e.g. after the app changes); saving a new prompt or page refreshes it too.
- User should be able to stop sharing, which makes the page, its card and its screenshot 404 right away. Sharing again gives a new link.
- Deleting a project should delete its share page and images.
- Only the project's owner (or an admin) can share, change or stop sharing it.

## SHARE-002: Remix a shared project

- Anyone on a share page should be able to click "Remix this" to start their own project from the shared prompt.
- A visitor who isn't signed in should be taken to sign up (or log in), then land on the new-project page with the prompt filled in, after AI setup if they need it.
- A signed-in user should land on the new-project page with the prompt filled in and a note saying which project they're remixing, and can edit it before sending.
- Each remix should count toward the share page's remix total; views by the owner don't count as views.

## REM-001: Use the app builder remotely

- User should be able to use the app builder through a remote URL (e.g. a Tailscale Funnel to the machine running it), with every button and page working.
- Remotely, the preview should show the project's published URL when it has one, and otherwise explain that the preview only works on the machine running the app builder.
- Remotely, the Shell tab should explain that it only works on the machine running the app builder.

## TOOL-001: Tools tab

- User should see a Tools tab next to Preview; neither can be closed.
- User should see a menu of tool sections: Publishing, Domains, Monitoring, Database, Users & Auth, Growth, Demo, Feature Flags, Security, App Storage, App Icon, Secrets, Integrations, Git, Agent Skills.
- User should be able to switch between sections; each shows what it's for.
- The Publishing section should show the project's current publish status, who can open it, and its URL.
- Sections not built yet should say they're coming soon.
- On a phone (a narrow pane), user should see the menu full width with large rows; choosing a section shows it full width with a **Tools** back button to the menu.

## INV-001: Invite people

- User should be able to create an invite link from "Invite people" in the account menu or settings, optionally for a specific email address.
- User should be able to copy an invite link to the clipboard with one click.
- User should see their invites and whether each is waiting, accepted (and by whom), expired, or revoked.
- User should be able to revoke an invite that hasn't been used.
- Someone opening an invite link should land on sign-up, with the email filled in when the invite has one.
- Signing up through an invite should mark it accepted; signing up with the invited email should skip email verification.
- An invite link should work once and expire after 7 days; an expired, used, or revoked link should explain that clearly.
- Signing up through an invite should join the inviter's organization.
- Sign-up stays open to everyone; invites are a convenience.

## DEP-001: Run on a server

- An admin should be able to install the app builder on a fresh Ubuntu 24.04 server with one script, and redeploy new versions with one command.
- An admin should be able to provision that server on AWS with Pulumi.
- An admin should be able to make a user an admin from the command line (`php artisan onedrop:admin you@example.com`).
- An admin should be able to turn off email verification for sign-ups (for servers without outgoing email).
- Local dev installs (`APP_ENV=local`) should skip email verification for sign-ups unless `AUTH_VERIFY_EMAIL` says otherwise.
- Sandboxes on Linux should be able to reach the app to report agent events.

## GW-001: Previews and shells on a server

- On a server, user should see each project's preview and shell at their own HTTPS addresses (`preview-<id>.<domain>`, `shell-<id>.<domain>`).
- Only a logged-in user allowed to see the project should be able to open its preview or shell; everyone else is refused.
- The app's login cookie should never reach preview or shell addresses; each address gets its own cookie through a short-lived hand-off from the app, so sandboxed code can't read the user's login and a sandboxed app's cookies can't break the preview.
- User should see a "Reopen" link when a preview's access has expired.
- HTTPS certificates should only be issued for addresses of sandboxes that exist.

## GW-002: Previews and shells through Cloudflare

- On Laravel Cloud (no Caddy), user should see each project's preview and shell inside the workspace at `preview-<id>.<domain>` and `shell-<id>.<domain>`, served by a Cloudflare Worker in front of the sandbox's provider (Blaxel or Runtime).
- Previews should load with their styles and scripts in every browser, Safari included, and on every provider: the browser only ever deals with the gateway domain's addresses and cookies.
- On the hosted install, previews, shells and apps published to the domain should be served from onedrop.dev, not the app's onedrop.io, so sandboxed code is never on the app's site.
- User should see the preview and shell inside the workspace even though they're on another site than the app, in browsers that block third-party cookies.
- User should be able to sign in to their own app inside the preview (Clerk, Auth.js, a session cookie) and stay signed in, as in a tab of its own: the app's cookies, from its server and its scripts, should be kept in the workspace's cross-site frame.
- User should be able to sign in to their app inside the preview on every provider: its redirects and links to the preview address should be https, never http, which the workspace's https frame refuses (E2B doesn't tell the sandbox the visitor used https).
- User should stay signed in to their app in the preview however many other previews they have open, and a preview opened in a tab of its own should share the frame's sign-in, in browsers that allow third-party cookies.
- Visitor should be able to follow an old onedrop.io preview, shell or published-app link and land at the same name and page on onedrop.dev.
- Only a logged-in user allowed to see the project should get through, checked on every request (GW-001's hand-off and cookie); a copied link without that user's cookie should be refused.
- The provider's preview token should never reach the browser: the Worker adds it to each request it forwards.
- Only the Worker should be able to ask the app for a sandbox's address and token (a shared secret).
- Links in the app's pages that point at the provider's address should point at the preview address instead, and the Shell tab's live connection should work.
- Apps that check a WebSocket's origin (Phoenix LiveView, as in Plausible) should connect through the preview and published addresses, set up for `localhost` as they are on other providers.
- Visitor opening a preview, a pull request's preview or a published app while nothing in the sandbox answers yet (the app starting, or a sleeping sandbox waking) should see a page saying the app is starting that reloads itself until it's ready, never the provider's or Cloudflare's "Bad gateway".

## HOME-001: Marketing home page

- Visitor should see what OneDrop does in one sentence at the top of the home page, with a button to start building.
- Visitor should see the positioning up top: vibe-code apps for production, free to start with no AI account needed, with links to the desktop app and to self-hosting it free.
- Visitor should see a short animated demo of an app being described in chat, appearing in a live preview, and getting an instant Tailscale link with one click on Publish (shown still when reduced motion is on).
- Visitor should be able to pause and play the demo.
- Visitor should be able to click Watch the demo by the headline to play the product demo video in a dialog, with playback controls, and close it with the close button or Escape.
- Visitor should see a small prompt by the headline type a sentence and send it, then a single droplet fall from it and land and burst into code and app-part particles that fade away within a few seconds, leaving faint sparks drifting across the page.
- Visitor should see a full-size, swirling black hole boot up by the headline within about two seconds of the burst, and the hero's dot grid ripple with each impact. Nothing on the page gets pulled into the black hole.
- The black hole should be ray-traced (gravitational lensing, blackbody-colored accretion disk, Doppler beaming) with WebGL2, falling back to a simpler drawn black hole when WebGL2 isn't available.
- Visitor should be able to move the mouse to gently orbit the view around the black hole.
- Visitor should see a slowly turning spiral galaxy form around the black hole once it's full size: glowing cloud arms, stars of many colors and sizes, and a few stars with planets circling them, tilting with the black hole's view (only alongside the WebGL black hole).
- Visitor should be able to spot our solar system, labeled Sol, orbiting the galaxy along with its other stars: the Sun and all eight planets orbiting it (not to scale), with a blue-green Earth and rings around Jupiter, Saturn, Uranus, and Neptune, plus Voyager 1 and Voyager 2 spiraling out from Earth and heading off across the galaxy, each labeled.
- Visitor might spot two easter eggs among the stars: the Endurance from Interstellar spinning its ring as it orbits the black hole, and the Enterprise-D cruising the galaxy and now and then jumping to warp.
- Visitor should be able to hover over the Earth in Sol to zoom in on it for about fifteen seconds: a realistic, sunlit Earth (real day, night, and cloud maps) turning under clouds that drift faster than real ones, with city lights and lightning storms on its night side, a massive hurricane in the Atlantic (from a real satellite photo, slowly turning), and the northern lights over the pole. Circling it are the ISS, a 1980s Space Shuttle, Hubble, a few satellites, a Starlink train, Starman's Roadster, and a realistic Moon (NASA's maps, with its craters catching the light) with an astronaut and an American flag on it (each labeled, going dark in the Earth's shadow). They orbit every which way: some round the equator, some steeply inclined or over the poles, and some going the other way round. Then it shrinks back into its orbit and the galaxy returns.
- Visitor should be able to hover over the Moon while the Earth fills the view (its close-up or the Earth level) to fly in to it: the Moon stops in its orbit, slides to the middle and grows as everything else fades, then dives through to NASA's black-and-white TV footage of the Apollo 11 moonwalk (Neil Armstrong's first step, Buzz Aldrin climbing down, planting the flag), shown like a 1969 TV picture with a readout and a caption for each part, for about half a minute, before pulling back out to the Earth. The Earth's close-up waits for it to finish, and it plays again only after the pointer leaves the Moon and comes back.
- Visitor should see a SpaceX Starship launch from Florida soon after the Earth fills the view, once Florida has come round the Earth's sunlit edge: it lifts off on a big plume of fire over a billowing cloud of smoke, leaving a white trail as it climbs and pitches over, drops its Super Heavy booster (which flies back to the pad), then heads out to the Moon and settles into orbit round it, passing behind and in front of it (labeled).
- Visitor should be able to hover over Mars in Sol for a ride on the Curiosity rover, about eighteen seconds: Mars grows into a realistic globe and turns to bring Gale Crater round, then dives down to the surface, where they look out of Curiosity's mast camera as it drives across the crater floor toward Mount Sharp (rocks, sand ripples, a hazy butterscotch sky, and the rover's own shadow ahead of it, with the camera's readout and today's sol), before pulling back out to the globe and shrinking back into its orbit.
- Visitor should get whichever planet or probe is nearest the pointer when they pass close by each other.
- Visitor should see Pioneer 10 and Pioneer 11 leave Earth and head off across the galaxy alongside the Voyagers, each labeled.
- Visitor should be able to hover over a Voyager or a Pioneer to see NASA's 3D model of it turning in the sunlight, then fly in to its Golden Record (Voyager) or plaque (Pioneer) and tour the engraving up close, one part at a time with a caption for each, before it shrinks back into the galaxy.
- Visitor should be able to zoom between Earth, the Solar System, the Milky Way (the usual view), and Laniakea by pinching or scrolling over the galaxy (at either end, once settled, scrolling goes back to scrolling the page), or with the scale beside it, which shows the current level.
- Visitor should be able to hover over Earth or Mars in the Solar System view for its close-up, growing out of the planet there, with the Solar System behind it.
- Visitor should see the Solar System view in 3D with real maps of every planet (Earth lit like its close-up, Saturn with its rings), an asteroid belt, and a big Sun that boils, flickers, throws flare loops off its edge, and now and then puffs out a plume of solar wind that spreads and dissipates within a few seconds, while lighting the planets; zooming down to Earth flies in to it.
- Visitor should see a comet on a long, thin, tilted orbit through the Solar System view, going round the same way as the planets: it wakes up as it comes in from beyond Neptune, whips round the Sun just outside Mercury, and fades away again on its way back out (never seeming to go backwards as the view turns). It has a dark icy nucleus in a glowing coma, with a curving dust tail and a straight blue ion tail pointing away from the Sun, longer and brighter the closer it gets.
- Visitor who changes the zoom level (pinch, scroll, or the scale) while a close-up is playing should get the new level right away, not wait for the close-up to finish.
- Visitor should see Laniakea as the real positions of about 41,000 nearby galaxies from the 2MASS Redshift Survey, turning slowly, with the ones inside Laniakea glowing warm, streams flowing toward the Great Attractor, and labels (You are here, Virgo Cluster, Great Attractor, Hydra, Perseus–Pisces, Coma).
- Visitor should see it drift out to Laniakea on its own every minute and a half or so when left alone, and come back.
- Visitor should see the Earth, Mars, and Moon maps credited in the footer (Solar System Scope under CC BY 4.0, and NASA's Scientific Visualization Studio), and the hurricane photo credited to its NASA photographer, plus NASA for the Voyager and Pioneer models and the Golden Record photo, and Oona Räisänen for the plaque drawing, and the 2MASS Redshift Survey for Laniakea's galaxies.
- Visitor should see small stars twinkle over the headline.
- Visitor should see the amber cursor in the header logo pop into a small burst of particles when hovering over the logo (never on its own), then bounce back, once the hero's drop has landed.
- None of the drop, particle, black hole, or twinkle motion should play when reduced motion is on.
- Visitor should see the tools it works with: Claude, OpenAI, OpenRouter, OpenCode, Docker, Blaxel, Runtime, E2B, Daytona, Vercel, Tailscale, macOS and Linux laptops, and servers on AWS, Google Cloud, Hetzner, DigitalOcean, Vultr, or any Ubuntu machine.
- Visitor should see those tools in one quiet row of grey logos that light up when hovered, drifting slowly sideways and pausing while hovered or focused (still and wrapped when reduced motion is on).
- Visitor should be able to click any of those tools to go to its website.
- Visitor should see how it works in four steps and the main features in plain language.
- Visitor should see answers to common questions (coding knowledge, which AI, whether it's ready for production, where apps run, who can see them, cost).
- Visitor should be able to open a Product menu in the top bar (on hover or click) that lists each feature with a one-line summary, plus links to the demo, how it works, the tools it works with, and the self-hosting comparison; picking an item should close the menu and jump to that part of the page.
- Visitor should find a Docs link in the top bar and footer that opens the docs site (docs.onedrop.io).
- Visitor should see an Install section with the one-line install command, and be able to switch it between their laptop, a server (an automatic sslip.io address), and their own domain, with a button to copy it and a note on what each does.
- Visitor should see the three steps after installing (run the command, create the admin account, connect an AI), what it needs (macOS or Linux, Docker, 5 GB of disk, an AI plan or key), how to update, and links to the install guide and the source on GitHub.
- Visitor should see a section for the desktop app (DESK-004) before Install that sells what only it can do: reach their own network while building (DESK-009), the project's ports on their computer (DESK-007), opening a project in their editor (DESK-008), running projects on their own computer (DESK-010), and living in the menu bar (DESK-011), with a download button for their system (Mac, Windows or Linux), links to every download (Mac Apple Silicon and Intel, Windows, Linux AppImage and .deb), that it signs in with their OneDrop account or to a OneDrop their team runs (with a link to create an account when logged out), and a link to its guide; they should be able to jump there with "Download" in the top bar and the hero's "get the desktop app".
- Visitor should be able to jump to the Install section ("Self-host it in one command") from "Self-host" in the top bar, the hero's "self-host it free", and the comparison with hosted builders.
- Visitor should see a GitHub logo in the top bar and footer that opens the repository (github.com/onedrop-io/onedrop), on an install that exposes its source (HOME-007).
- Logged-out visitor should be able to go to sign up or log in; logged-in user should see a button to open their dashboard instead.

## HOME-005: Three ways to use OneDrop

- Visitor should see the three ways to use OneDrop side by side on the home page, right after the ways to start a project: in the browser (marked "Start here", with a button to build their first app, or to open their dashboard when logged in, and a link to pricing), on the desktop (a download for their system, and a link to the desktop app section for the other systems), and on their own servers (the install command with a copy button, and a link to the Install section for a server or their own domain).
- Visitor should see that starting in the browser is free and needs no AI account, in the hero, the "Start here" card, the four steps (the first is signing up free), the questions (including "Do I have to install anything?") and under the last button.
- Visitor should see the hosted install's hosting, their own cloud accounts and self-hosting as where apps run, in the comparison and the questions, not only their laptop or servers.
- Opening a self-hosted install's address should go to logging in, or to the dashboard when signed in; only the hosted install (`APP_MULTI_TENANT`) has the marketing home page.

## HOME-006: The home page's animation on its own page

- Visitor should be able to open `/universe` to watch the home page's animation on its own, filling the screen: the prompt typing and sending, the drop landing with its ripples and impact tracks, the particles, the black hole and galaxy with the cosmic zoom, its scale, every close-up and easter egg, and Droppy (HOME-001, HOME-003).
- Visitor should see the map and photo credits in the footer there, as on the home page, and a link back home.
- The page should be there on every install, self-hosted too, and should stay even when the home page changes or drops the animation; it can be changed, never deleted.

## HOME-003: Droppy, the easter-egg helper

- Visitor should see Droppy, a droplet with eyes that follow the pointer, pop up in the bottom-right corner about fifteen seconds after the galaxy appears, asking whether they'd like a hint for finding the home page's easter eggs.
- Visitor should be able to ask for a hint, and for another one, and get hints for eggs they haven't found yet (the Earth, the moonwalk, Mars, a Voyager, a Pioneer, the Solar System, the Starship launch, Laniakea, the cursor in the logo), plus the Endurance and the Enterprise, which play on their own.
- Visitor should be able to click Show me on a hint to be zoomed to the right level, or to see the planet or probe to hover over glow in the galaxy for a few seconds.
- Visitor should see Droppy cheer when they find an egg, with how many of them they've found, remembered in their browser across visits.
- Visitor should be able to close Droppy's bubble (Droppy stays in the corner; clicking it gives another hint), or choose Don't show Droppy again to send it away for good in that browser.
- Visitor shouldn't see Droppy with reduced motion on, on screens too small for the galaxy's zoom scale, or when the galaxy doesn't appear.

## BRAND-001: OneDrop name and links in the app

- User should see the OneDrop mark (a dark terminal tile holding an amber cursor) and the lowercase "onedrop" wordmark followed by the same amber cursor in the app's sidebar and header, not the starter kit's.
- User should see the wordmark's cursor blink while hovering over it (not with reduced motion on).
- Visitor should see the home page header's and footer's wordmark now and then backspace to its cursor and type "onedrop" out again, and do it on hover (in the header, once the popped cursor is back), without anything beside it moving (not with reduced motion on).
- User should see the same mark on the sign-in pages, as the browser tab's icon, on the home page's header and footer, on link previews, in the docs and as the desktop app's icon.
- User should see OneDrop in the browser tab title.
- User should find Repository and Documentation links (under Help in the account menu) that go to OneDrop's GitHub repository (github.com/onedrop-io/onedrop) and its docs site (docs.onedrop.io); Repository only on an install that exposes its source (HOME-007).

## SET-001: Account menu and settings modal

- User should be able to click their name at the bottom of the sidebar to open an account menu with Settings, Invite people, Theme, Help, and Log out.
- User should be able to switch between light, dark, and system theme from the Theme submenu, and see the current theme next to it, and open Color theme… (SET-002) from the same submenu, with the color theme showing now next to it.
- User should see the dark theme by default until they pick another.
- User should find Documentation and Repository links under Help.
- User should see settings open in a modal with a left-hand list of sections: Account (Profile, Security, AI, Appearance, Notifications), People (Groups, Invite people), and, for admins only, Admin (Users, General, Sandboxes, Monitoring, Server, Backups; see ADMIN-001 to ADMIN-005).
- User should be able to move between sections without the modal closing, and link straight to any section.
- User should be able to close the modal with the close button or Escape and land back on the page they opened it from (the dashboard if they arrived by a direct link, or if that page is gone or no longer theirs, like a project deleted since).
- Groups, Invite people, and Users should no longer be in the sidebar.

## SET-002: Color themes

- User should be able to pick a color theme in Settings → Appearance, from OneDrop's own (OneDrop Dark, OneDrop Light) and ports of popular editor themes: One Dark Pro, Dracula, GitHub Dark, Monokai, Nord, Tokyo Night, Catppuccin Mocha, Solarized Dark, Gruvbox Dark, Night Owl and Rosé Pine (dark), GitHub Light, One Light, Solarized Light, Catppuccin Latte and Rosé Pine Dawn (light).
- User should see each theme as a small preview drawn in its own colors (sidebar, button, code), grouped under Dark themes and Light themes, with the picked one checked.
- User should keep one theme for dark mode and one for light mode: picking a dark theme switches to dark mode (and a light one to light), and on System the app switches between the two with their computer.
- User should see the whole app in the theme straight away: pages, sidebar, menus and dialogs, code in chat and diffs (added, removed and changed lines, hunk headers and +/− counts in the theme's own greens, reds and blues), the file editor and SQL runner, logs and consoles, and the Shell's terminal.
- User should see the same theme after a reload or on their next visit in that browser, without a flash of another theme.
- OneDrop Dark should stay the default.

## HOME-007: Source and self-hosting shown only when the install exposes them

- `APP_EXPOSE_SOURCE` is off by default; turning it on shows that OneDrop's source is available.
- With it off, visitor shouldn't see a GitHub link to OneDrop's repository anywhere in the app: not the home page's top bar, footer or Install section, nor Help → Repository in the account menu or the app header.
- With it off, visitor shouldn't see self-hosting pitched on the home page: no "Self-host" in the top bar, no "self-host it free" in the hero, no third "On your own servers" way (just the browser and the desktop), no Install section, and no self-hosting in the comparison, the questions or the Product menu.
- With it off, visitor should see the Solo, Team and Business plans on the pricing page, without the Self-hosted plan, its comparison row, its question, or "Self-host with no limits".
- With it on, everything above shows as HOME-001, HOME-005, BRAND-001 and PRICE-001 describe.
- Desktop downloads still come from the repository's releases either way.
- With the docs' source hidden (the default), the public docs (introduction, pricing, guides, recipes) shouldn't mention self-hosting, the source, its license or the GitHub repository, nor link into the Self-hosting & development tab, which is hidden and private.
- Owner should be able to show or hide the source in the docs with one command, `composer docs:source on|off`, then commit: it shows or hides the Self-hosting & development tab, the GitHub link in the docs footer, and every passage that differs (each page keeps both wordings, the hidden one as an MDX comment). Run with no argument, it says which the docs show.
- Switching on then off should give back every page exactly, and a page whose markers are malformed should stop the switch and be reported.

## HOME-004: Start a project from the home page

- Visitor should see the new-project page's three ways to start on the home page, under the hero: "Start from scratch" with a prompt, "Or start from a template" with the built-in templates (picking one fills the prompt), and "Or install a free app" with the same coverflow, searchable list (⌘K / Ctrl K included) and details as the new-project page (PRJ-012). Only the first 12 apps show until they search, pick a category or click "Show all N apps".
- Logged-out visitor who sends a prompt, or clicks "Use" in a free app's details, should be asked to create an account (or log in, where sign-up is closed), then find it waiting on the new-project page: the prompt filled in, or the template's details open with the description they sent (PRJ-004), or the free app's details open.
- Logged-in user should go straight to their new-project page with it waiting.
- A free app's details on the home page should say that using it asks them to create a free account first, for a visitor who isn't signed in.
- While something they picked on the home page is waiting, the sign-up and log-in pages should show it beside the form: the free app's card (picture, logo, name, version, description) or the template or prompt they wrote, with the three steps ahead (create an account or log in, connect your AI, then we set it up). "Not now" should drop it and go back to the plain page.
- While it's waiting, the AI onboarding page should say what it's for ("Next: we set up Chatwoot for you").

## HOME-002: Link previews when sharing

- User should see a preview card (image, title, and description) when pasting a link to the app into Slack, Facebook, X, LinkedIn, or iMessage.
- The preview image should be 1200×630 and match the home page's look.
- The preview should carry the same positioning as the home page headline.

## RECIPE-001: Recipes page

- Visitor should be able to open Recipes from the marketing pages' top bar and footer (`/recipes`).
- Visitor should see each recipe as a card with its picture, its name, who it's for (Beginner and up), about how long it takes, and one sentence on what they'll end up with.
- Visitor should be able to open a recipe (`/recipes/<name>`) and see its video (with playback controls, its picture shown until it plays), a short description, what they need, and its steps, each with what they'll see.
- Visitor on a phone or tablet should see the recipe's video fill the screen when they play it (sideways where the browser allows), and keep playing in the page when they leave full screen.
- Logged-out visitor should be able to start the recipe from its page by signing up; logged-in user should go to their dashboard instead.
- Visitor should get a not-found page for a recipe that doesn't exist.
- A recipe's link preview (Slack, iMessage…) should show its picture, name and sentence.

## RECIPE-002: Recipe: your first app, on the AI you already pay for

- Visitor should see how someone who has never coded turns the Claude or ChatGPT plan they already pay for into a live app: connect the plan, describe the app in a sentence, watch it get built, and publish it to a link anyone can open, on any phone.
- Visitor should see it in a video of about a minute and a picture, both recorded from the real app (VIDEO-001).

## RECIPE-003: Recipe: make an open-source app yours, and host it where you like

- Visitor should see how someone starts from an open-source app on GitHub, has the AI change it in plain words, and hosts their copy where they choose: pick the repository on the new-project page (PRJ-009), say what to change, check it in the preview, and publish it to Hosting on Vercel or on Fly.io and Cloudflare (HOST-001, HOST-011).
- Visitor should be told to check that the app's licence allows changes.
- Visitor should see it in a video of about a minute and a picture, both recorded from the real app (VIDEO-001).

## RECIPE-004: Recipe: a live link for every task

- Visitor should see, in plain words, how every card on a project's board runs in its own copy of the app at its own address, side by side, which an AI on your laptop doesn't give you: put the work on the board (TASK-002), start each card, open each task's preview at its own address and send it to a teammate on the project (TASK-003), and apply the one you like to Main.
- Visitor should be told that a task made from a pull request also gets a preview link anyone can open (GIT-027).
- Visitor should see it in a video of under a minute and a picture, both recorded from the real app (VIDEO-001).

## RECIPE-005: Recipe: run it on your computer, with OneDrop Desktop

- Visitor should see, in plain words, how the desktop app moves a project into their own computer's Docker and what that gives them: open the project in the desktop app (DESK-001, DESK-002), click Run it on this computer in Tools → This computer (DESK-006, DESK-010), reach its database at localhost and open it in their editor (DESK-007, DESK-008), and reach their network directly (DESK-009), at no cost to run.
- Visitor should be told it works while the app is open, that the AI still uses their plan or AI credits, and that a project can reach their network from the cloud too.
- Visitor should see it in a video of under a minute and a picture, both recorded from the real app (VIDEO-001), with the app in a desktop window rather than a browser.

## RECIPE-006: Recipe: your apps, on your own accounts

- Visitor should see, in plain words, how a team connects its own hosting accounts once (HOST-003) and then publishes an app with several parts in one click: OneDrop puts each part with the provider that suits it (the app, its database, its reminders, its files), hooks them together (HOST-001, HOST-002), and shows what went where, each in the team's own account.
- Visitor should be told that connecting accounts takes an organization owner or admin, that anything not connected uses OneDrop's, and that keys never reach the app.
- Visitor should see it in a video of under a minute and a picture, both recorded from the real app (VIDEO-001), with a real deploy against faked providers.

## RECIPE-007: Recipe: share it from your computer, no hosting needed

## HOME-008: The `onedrop` command's page

- Visitor should be able to open `/cli` in a browser and see how to install the `onedrop` command and use it on their own computer, with no account: a one-line promise, the install command with a copy button (Homebrew, the shell script, or Windows), what it needs (Docker and a git repository), a large screenshot of a terminal running it, four numbered steps with their commands (install, `onedrop up`, `onedrop status`, `onedrop exec -- npm test`), RECIPE-011's video, how `onedrop login` and `onedrop link` put the worktrees on OneDrop's cloud, and a link to the full guide.
- Visitor should still see the page, without the video part, before RECIPE-011's video is published.
- Developer should still get the install script from `curl -fsSL https://onedrop.io/cli | sh` (and wget, or anything not asking for HTML); `/cli.ps1` is always the PowerShell script (WT-001).
- Both answers at `/cli` should say they vary by Accept, so no cache hands one to the other.
- Visitor should find the page as "CLI" in the marketing pages' header and footer, and from RECIPE-011's page.
- The page's link preview should show RECIPE-011's card, with its own title and description.

- Visitor should see, in plain words, how a project already running on their computer with the desktop app (DESK-010) is published through Tailscale (DESK-012): pick Private or Public, click Publish, approve it in Tailscale once, and share its ts.net address, with no hosting and nothing to pay.
- Visitor should be told it needs the desktop app, a Tailscale account (the free plan is enough), Funnel for links anyone can open, and the computer on and awake while people use it.
- Visitor should see it in a video of under a minute and a picture, both recorded from the real app (VIDEO-001), with the real publishing against a sandbox that answers as Tailscale would.

## RECIPE-008: Recipe: everything your app needs, already built in

- Visitor should see, in plain words, that every app already has what a real app needs around it, in the Tools tab: its own domain with HTTPS (DOM-001), visitor numbers (MON-001), its data like a spreadsheet (DB-001), its customers' accounts (APPAUTH-001), switches for features (FLAG-001) and a place for photos and files (STORE-001), with nothing more to sign up for.
- Visitor should see the command to type under a step that has one; a recipe that needs no account should send them to its full guide in the docs instead of to sign up, with OneDrop's cloud offered beside it (sign up, or their dashboard).
- Visitor should be told it needs an app in OneDrop, plus a domain and its DNS settings for the domain part.
- Visitor should see it in a video of under a minute and a picture, both recorded from the real app (VIDEO-001), each tool running for real against a sandbox the test fakes.

## RECIPE-009: Recipe: build it from your phone

- Visitor should see, in plain words, that an app can be described, built, tried and published from a phone, with nothing to install: the chat streams in the Chat tab, Preview in the bar along the bottom shows the app (LAYOUT-006, LAYOUT-007), and Publish puts it online (PUB-001).
- Visitor should be told it needs a phone with a web browser, a free OneDrop account, and a Claude or ChatGPT plan or OneDrop's AI credits.
- Visitor should see it in a video of under a minute and a picture, recorded from the real app at a phone's size (VIDEO-001), with taps instead of a cursor.

## RECIPE-010: Recipe: a live address for every worktree

- Visitor should see, in plain words, how a developer whose coding agents (Claude Code, Codex, Cursor) work in git worktrees gives each worktree its own running copy of the app at its own address, instead of running every stack on their laptop: install the `onedrop` command and sign in (WT-001), `onedrop link` the repository, see every worktree's address with `onedrop status` and open one (WT-002, WT-005), have their agent run its tests in its copy with `onedrop exec` (WT-005, WT-008), and find each worktree as a task on the project's board (WT-009).
- Visitor should be told it needs a git repository, a Mac, Linux or Windows computer (a remote dev box included), and a coding agent or plain `git worktree add`.
- Visitor should see it in a video of under a minute and a picture: the terminal scenes show what `onedrop` prints for the `worktrees` scenario's data, and the rest is recorded from the real app (VIDEO-001).

## RECIPE-011: Recipe: every worktree, running at its own URL

- Visitor should see, as their first look at OneDrop, how a developer whose coding agents (Claude Code, Codex, Cursor) each work in a git worktree runs every worktree's whole app on their own computer at its own URL with `onedrop up`, with no account: install the `onedrop` command, give their coding agents OneDrop's skill with `onedrop agents`, ask their agent to set the project up (it writes `.onedrop/dev`, runs `onedrop up` and checks the app; new worktrees' stacks are copies of the main checkout's, data included), see every worktree's URL with `onedrop status`, open a sleeping one to wake it, compare a fix with the main checkout, and have their agent run its tests with `onedrop exec` (LOCAL-001..006).
- Visitor should see, at the end, that the next step is OneDrop's cloud: `onedrop login` and `onedrop link` put the repository's worktrees on it, at addresses their team can open, with the same commands (WT-002); the page's buttons offer it beside the full guide.
- Visitor should be told it needs a git repository, Docker, and a Mac, Linux or Windows computer, and no account.
- Visitor should find it first on the Recipes page and on the home page.
- Visitor should see it in a video of under a minute recorded for real: the onedrop command on a real app with three agents' worktrees, its terminal showing what each command printed at its own pace (a shot played faster says so), the browser the real addresses, and a worktree waking up as a screen recording; only the closing `onedrop link` and `onedrop url`, which need OneDrop's cloud, show the command's own words (VIDEO-003).

## VIDEO-001: Marketing videos recorded from the real app

- Developer should be able to record a recipe's video with `composer videos:record`: browser tests (group `VIDEO-001`) walk through the app from the scenarios, saving each moment as a picture with where the pointer goes, and never run in a normal test run.
- Developer should be able to render the recordings with `composer videos:render [name]` into an MP4, a poster picture and a link-preview card under `storage/app/videos/rendered`, in the sandbox image (Remotion and Chromium are already there).
- Developer should be able to publish them with `composer videos:publish [name]`: each file is uploaded to the marketing bucket under a name made from its contents and listed in `resources/videos/published.json`, which is how the site finds them. Videos are never committed.
- The video should open on a title card and end on the OneDrop mark with where to start, show each scene in a browser window (or a phone, or a desktop app's window; OneDrop itself on a phone shows in a phone beside its caption, with taps instead of a cursor) with its caption, and glide a cursor to each click, zooming towards it, over upbeat music that fades in and out.
- Each recipe's video should have its own track, light rap about what the recipe does, timed to the video: a female voice singing "One Drop!" under the title card, verses under the scenes, and a short sung tag under the end card ("One Drop, One Drop, ooh, One Drop"), the same in every video.
- Developer should be able to make a video's track with `composer videos:music <name>` from its styles and lyrics in `resources/videos/music/tracks.json` (ElevenLabs Music, `ELEVENLABS_API_KEY`), and render it again.
- Each video should say on its title card and link-preview card who it's for, and its phone scene should show its own messages with the live address.
- Each video's poster should be designed for it: a headline that sells its idea and real pictures from its recording, with the middle left clear for the play button. Developer should be able to render only the posters and cards with `composer videos:render -- --posters [name]`.

## VIDEO-002: A recipe's video in another language

- Developer should be able to make a recipe's video in another language without recording it again: its words (title, captions, steps, messages, cards, the poster's headline and labels) and its own track in `resources/videos/translations/<name>.json`, then `composer videos:music <name>` and `composer videos:render <name>`.
- The video should keep the original's scenes and timing, with its title card, captions, steps, phone messages, end card, poster and link-preview card in that language, and verses rapped in it; "One Drop!" and the closing tag stay sung in English.
- Every recipe's video is also in French and Spanish, and RECIPE-004's in Chinese (`<name>-fr`, `-es`, `-zh`).
- User should be able to switch a recipe's video between its languages with flag buttons under it (🇬🇧 English, 🇫🇷 Français, 🇪🇸 Español, 🇨🇳 中文), shown only when it has more than one; switching plays the other one.
- User should be able to share a recipe in another language at its own address (`/recipes/a-live-link-for-every-task/fr`), which opens on that video, with that language's title and card as its link preview; `/en` goes to the recipe's own address, and a language it has no video in is not found.
- User should see a recipe's video in their browser's language when it has one, and in English otherwise; the page's text stays English.

## AGT-002: Choose the model and reasoning level

- User should be able to choose which model the agent uses for a project, from the providers they've connected.
- User should see each connected provider in a side rail, a search box, featured models first, and every other tool-capable model under "More models".
- User should be able to star models and find them under Favorites.
- User should see the models they chose most recently at the top of each provider's list, above the featured ones.
- User should be able to choose a reasoning level supported by the chosen model (e.g. Low, Medium, High, Extra high, Max), or leave it on the default.
- User should be able to choose Auto instead of a model in the project chat, so the model and reasoning level are picked for each message (AGT-011).
- User should be able to pick the model when starting a new project, and change it in the project's chat at any time; the next message uses the new choice. Each task has its own choice (TASK-007).
- User should see the agent, model, reasoning and Autofix controls fit a narrow chat: the model name shortens and labels drop to icons instead of running under the send button.
- The agent should use the key for the chosen model's provider, not just the default connection.
- The model list should come from the models.dev catalog (the one OpenCode uses), cached, and still work with the configured defaults if the catalog is unreachable.

## AGT-007: Choose the agent (OpenCode or Claude Code)

- User should be able to choose which agent works on a project, OpenCode or Claude Code, next to the model picker when starting a project and in the project's chat.
- User should only be offered Claude Code once they've connected Claude (an Anthropic API key or their Claude subscription), and only Claude models while it's chosen.
- User should be able to pick Claude Code right after connecting Claude in Settings → AI, without reloading the page.
- Visitor should see each step's command (the install, `onedrop agents`, what to ask their agent, `status`, `exec`, `link`), and the page's first button should open the full guide (`guides/local-worktrees`), saying no account is needed, rather than sending them to sign up; another installs the command (`/cli`, HOME-008).
- Visitor should see each step's command (the install, `onedrop agents`, what to ask their agent, `status`, `exec`, `link`), and the page's button should open the full guide (`guides/local-worktrees`), saying no account is needed, rather than sending them to sign up.
- User should be able to build on their Claude Pro/Max subscription with Claude Code (AI-005); OpenCode can't use a Claude subscription.
- New projects should start on the agent and model the user last chose (when starting a project or in a project's chat), while they can still run it.
- Until the user chooses one, new projects should start on their AI subscription: Claude Code for a Claude subscription, OpenCode with Codex for a ChatGPT sign-in (their default connection first if they have both).
- Without a subscription, new projects should start on OpenCode, or on Claude Code when Claude Code is the only agent the user's connections can run.
- Starting a project without touching the picker should not pin the default as the user's choice.
- User should see Claude Code's thinking, steps and replies in the chat the same way as OpenCode's, and be able to stop it and queue messages.
- Claude Code should remember the conversation across messages; switching agents starts a fresh conversation (the project's files are kept) and the chat says so.
- User should see a plain explanation when Claude rejects the key, they aren't signed in to Claude, or their plan's usage limit is used up.

## AGT-009: Codex agent

- User should be able to choose Codex (OpenAI's own agent) as the agent, next to OpenCode and Claude Code, once they've connected Codex (ChatGPT sign-in or OpenAI API key), and only OpenAI models while it's chosen.
- User should still be able to use their Codex connection through OpenCode, by picking OpenCode and an OpenAI model.

## VIDEO-003: A video recorded from a real terminal

- Developer should be able to record a video of the onedrop command for real with `node resources/videos/record/worktrees.mjs`: it makes a small real app with coding agents' worktrees, runs each command in a terminal while keeping what it printed and when, takes the browser's pictures and a screen recording from the real addresses, and removes its stacks when done.
- The video should play the terminal back as it was recorded (colours, spinners, its own pace), shortening long waits and saying when a shot plays faster, and hold each address it prints up large.
- Developer should be able to render and publish it like any other (`composer videos:render every-worktree-running`), and translate its words like a recipe's (VIDEO-002).

- Codex should run on the user's ChatGPT sign-in without the refresh token entering the sandbox (the platform refreshes it, AI-003), or on their OpenAI API key.
- User should see Codex's thinking, commands, file changes and replies in the chat the same way as the other agents', be able to stop it and queue messages, and attach images for it to look at.
- Codex should remember the conversation across messages, and start a fresh one when its session is gone (e.g. a new sandbox).
- User should see a plain explanation when OpenAI turns down the sign-in or key, the ChatGPT plan's usage limit is used up, or the model isn't included with ChatGPT.
- Codex runs should count towards Usage (USAGE-001), with costs estimated at OpenAI's API prices.

## AGT-010: Unrecognized agent errors get a second look

- When an agent run fails with an error none of the known error texts match, and the chat shows the generic message ("Something went wrong: …" or "The agent stopped unexpectedly. Error: …"), the platform should ask Jev which known cause it is: a rejected key or sign-in, no credits or usage left, rate limited or overloaded, a model that isn't available, a conversation too long for the model, or a network error.
- When Jev is at least 70% sure of one of those causes, user should see the generic message replaced a moment later by that cause's message, in the agent's own wording (e.g. "Claude is overloaded right now. Try again in a minute." for Claude Code, "OpenAI turned down your ChatGPT sign-in…" for Codex on a ChatGPT sign-in).
- Errors the known texts already match should keep their message, and Jev shouldn't be asked.
- When Jev isn't sure, picks "something else", can't be reached, or there's no OpenRouter key (the owner's or the platform's), user should keep seeing the generic message. A message that changed in the meantime is left alone.

## AGT-011: Auto model and reasoning

- User should be able to pick Auto at the top of a provider's models in the project chat's model picker; the picker then reads "Auto" and hides the reasoning level.
- With Auto, each message should run on a model and reasoning level of that provider picked for how big the request is (a typo or tiny tweak, a small change, a new feature, a big redesign or hard bug): fast and cheap for small requests, the strongest with high effort for big ones.
- User should see in the chat which model and reasoning Auto picked for each run (e.g. "Auto picked Claude Sonnet 5 with low reasoning, for a small change").
- A queued message should run on the model picked for it when it was sent.
- Without Jev (no OpenRouter key, a timeout or an error), or when the picked model isn't one the user's connection can run, Auto should use the provider's default model.
- User should be able to turn Auto off by picking a model.

## AGT-012: Corrections while the agent works are sent now

- When the agent is working and the user sends a message with Enter (not send now, not ⌥/Alt+Enter), the platform should ask Jev whether it corrects or changes the work in progress, or is a separate request.
- A correction (Jev at least 80% sure) should stop the current run and start the message right away, and the chat should say "Sent now: it changes what the agent is doing".
- A separate request should be queued as before.
- Without Jev (no key, a timeout or an error), the message should be queued as before.

## AGT-003: Stop, queue, and send now

- User should be able to stop the agent while it's working; the run ends in the sandbox and the chat says it was stopped.
- Output from a stopped run should never appear in the chat afterwards.
- User should be able to send messages while the agent works; they're queued, shown as queued, and run automatically one at a time when the current run finishes.
- User should be able to remove a queued message before it runs.
- User should be able to send a message immediately (⌘/Ctrl+Enter or the send-now button), which stops the current run and starts theirs; queued messages follow.
- User should be able to always queue a message with ⌥/Alt+Enter; Enter queues it unless it corrects the work in progress (AGT-012).
- Stopping should put any queued messages back into the message box instead of running them.

## AGT-004: Recall earlier prompts

- User should be able to press Up in an empty message box to bring back their last prompt, and keep pressing Up to go further back.
- User should be able to press Down to step forward again; going past the newest prompt clears the box.
- Up/Down should only recall prompts when the caret is on the first/last line, so moving around a multi-line message still works.
- Typing in the box should never be replaced by a recalled prompt.

## AGT-005: Formatted agent replies

- User should see the agent's replies formatted as markdown: headings, bold and italic text, lists, links, tables, inline code, and code blocks.
- Code blocks tagged with a language (e.g. ```php) should have syntax highlighting, in light and dark mode.
- User should see a ```mermaid block (a diagram of the database, a flow) drawn as a diagram, in light and dark mode.
- User should be able to click or tap a diagram to see it full screen, and close it again.
- User should be able to pinch or scroll to zoom a full-screen diagram, drag it around with one finger or the mouse once zoomed, and double-tap to zoom in or back out.
- Links in replies should open in a new tab, except links to a Tools section (AGT-022).
- HTML in a reply should be shown as text, never run or rendered.
- User's own messages should stay plain text, as typed.

## AGT-022: The agent links to the Tools it talks about

- User should get a link to the Database tool when they ask the agent about the app's database (its schema, tables or data), along with the answer.
- User should get a link to the matching Tools section when the agent answers about something a tool shows (secrets, users, storage, flags, publishing…).
- User should see the link as a small button with the section's icon, in the line of text.
- User should see that section open next to the chat when they click the link, without leaving the page.

## AGT-023: See when things happened in the chat

- User should see a divider with the day ("Today", "Yesterday", "Mon, Dec 1", with the year when it isn't this year) and the time where the chat starts and wherever the day changes, in their own time zone and their browser's language.
- User should see the time on a divider wherever 10 minutes or more passed between two messages.
- User should see the time they sent each message under it, on every screen, with the full date and time in its tooltip.
- User should see when the agent finished each turn and how long it worked under it ("3:44 PM · Worked for 4m 12s"), counted from when it took the message (a queued message counts from when the run before it ended), with the full date and time in its tooltip.
- Times should be written in the user's time zone, never the server's.

## AGT-006: Attach images and files to a message

- User should be able to attach files to a chat message by pasting, dragging them onto the message box, or picking them with the attach button, both in a project's chat and when starting a new project.
- User should see the attachments (image thumbnails, other files by name) before sending, and be able to remove any of them.
- User should be able to send attachments with or without text; up to 10 files, 10 MB each.
- User should see their attachments in the chat with their message, and open them; nobody who can't see the project can open them.
- The agent should see attached images along with the text, using a vision-capable model: the chosen model if it can read images, otherwise one from the same provider for that message (the chat says which). If none can, the agent works from the text and still has the files.
- The agent should get every attachment as a file in the sandbox, so when the user asks to use one in the app it copies it to the right place: the app's assets for fixed parts of the UI (logo, icons, backgrounds), or App Storage for content the app's users manage.
- Queued messages should keep their attachments when they run; stopping the agent drops attachments on queued messages and tells the user.

## AGT-013: Draw on the preview to show what to change

- User should be able to click Annotate in the Preview's header to freeze the preview as a picture of what it shows right now (the page as scrolled, with anything open or typed in it).
- User should be able to draw on that picture with a pen, boxes, arrows and text notes, in red, yellow or blue, and undo or clear marks. Text is the tool picked when it opens.
- User should be able to drag any mark (by its line, its text or its number) to move it, whatever tool is picked; undo puts it back, and clearing can be undone too.
- User should be able to cancel, or click "Add to chat" to put the marked-up picture in the chat box as an attachment, and nothing else; the chat opens if it was hidden, ready for them to say what to change.
- The agent should be told, with the message but not in the chat, which page the picture is of and, for each numbered mark, the element it points at, written like a CSS selector with its text (`1. Box (red) around button#save ("Save changes")`), so it can find it in the code. Removing the picture before sending drops that too.
- When the preview can't take its own picture (the page doesn't answer), the browser should ask to share the tab and use that instead; declining should leave the preview as it was and say it couldn't take a picture.

## AGT-014: Inspect and rearrange the live preview

- User should be able to click Inspect in the Preview's header to turn on inspecting the live app: hovering highlights the element under the pointer with its selector and, for React or Vue apps in development, its component.
- While inspecting, clicks and drags go to the inspector, not the app; Esc or clicking Inspect again stops it and puts the page back as it was.
- User should be able to click elements to pick them; each pick is numbered on the page and listed in a panel over the preview, where they can add a note, pick its parent instead, or remove it.
- User should be able to drag an element onto another: dropped near the start or end of it, it moves before or after it; dropped in its middle, the two swap. The page shows the result right away (only in their browser, the app isn't changed), and the move is numbered and listed like a pick.
- User should be able to click "Add to chat" to attach a picture of the page as it looks then, with the picks and moves outlined and numbered, and nothing else in the chat box.
- The agent should be told, with the message but not in the chat, the page, and for each number the element (selector, text, component and its source file when known), the user's note, and for a move where it went ("swap with", "move before", "move after"), so it can make the change in the code.

## AGT-015: The open file goes with the message

- User should see the file open in the editor as a chip above the chat box (its name, with the full path on hover), without adding it themselves.
- The agent should be told, with the message but not in the chat, which file the user has open (and that it has unsaved changes, when it does), so "this file" or "here" means that file.
- User should be able to remove the chip so the message goes without it; it stays removed for that file until they open another one.
- Opening another file should show that one instead; closing the file should remove the chip.

## AGT-016: The agent's own slash commands

- User should see a menu of the project agent's commands when they type "/" at the start of the chat box: its built-in ones (like `/compact`, `/context` and `/init` in Claude Code, `/init` and `/review` in OpenCode and Codex), its plugins' and the project's commands, and the skills turned on in the project, each with its description.
- User should be able to filter the menu by typing, move through it with Up and Down, pick with Enter, Tab or a click (which puts `/name ` in the box to add details), and close it with Escape.
- Sending `/name details` should run that command in the project's agent: Claude Code runs it as it is, OpenCode runs it as one of its commands, and Codex runs `/init` and `/review` as their usual prompts and a skill by its name.
- Commands that only show something (like Claude Code's `/context` or `/usage`) should show their output as the agent's reply.
- Commands the chat already has its own controls for (the model, effort, new chat, sign-in, settings) or that only work in the agent's terminal shouldn't be offered.
- The menu should list what the agent reported on its last run, and its usual built-in commands and the project's skills before the first one.

## AGT-017: Live replies and expandable steps

- User should see the agent's reply appear word by word as the model writes it, with every agent (Claude Code, OpenCode and Codex), formatted as markdown while it streams (half-written bold text, a link or a code block doesn't flash as raw markdown).
- User should see a step as soon as the agent starts it (e.g. "Running npm install" with a spinner), and see it marked failed when it fails.
- User should be able to expand a step to see what it did: the command and its output, a file edit or new file as a diff, a search and what it found, or a page the agent looked up.
- User should see "Thinking…" while the model thinks, with its newest lines under it as they're written, and be able to expand the saved step to read the thinking (Codex shows a summary of it).
- Secrets the sandbox holds (the organization's secrets, provider keys, tokens) should never appear in a step's output, the thinking or a reply; they show as `[hidden]`.
- Opening or reloading the chat while the agent writes should show the reply written so far, and continue it.
- Without live updates (an install without Reverb), the reply should still appear as it's written, about once a second.
- Steps from before this change, or from a sandbox not yet updated, should still show as plain lines.

## AGT-020: See the agent starting when it's slow to take the message

- When the agent hasn't taken the message after about 5 seconds (its server still starting, or fetching what it needs on a cold start), user should see a running "Starting OpenCode" step (or Claude Code, or Codex) instead of a bare "Thinking…".
- Once the agent has the message, the step should read "Started OpenCode", done, and the agent's own steps follow.
- A quick start should show no such step.
- A run that ends before the agent takes the message should not leave the step spinning.
- The agent should get the message within seconds of its server being ready, even when the server took a connection while it was still starting and never answered it.

## AGT-021: Give the agent your MCP servers

- User should be able to add an MCP server under Settings → MCP servers by its address (a remote server, over Streamable HTTP), or pick a popular one (Sentry, Linear, Notion, Stripe, Supabase) to fill in its name and address.
- When the server needs a sign-in (OAuth), adding it should open the service's own sign-in page and come back to Settings → MCP servers, showing the server as Connected. The sign-in returns to OneDrop's own address, never to `localhost`.
- When the server takes a key instead, user should be able to give headers (e.g. `Authorization: Bearer …`) when adding it. They are stored encrypted and never shown again.
- Every agent (Claude Code, Codex and OpenCode) should be able to use the tools of the user's connected servers in every project, task and computer the user owns in that organization, with nothing to set up in the sandbox.
- Sign-ins and keys should never reach a sandbox. The agent reaches each server through OneDrop, which adds them, renews an expiring sign-in, and only answers an agent that is running a turn in a sandbox of the server owner's projects.
- User should see each server as Connected, Needs sign-in (with Sign in again), Off, or its error, and be able to turn it off or on, sign in again, or remove it.
- A server whose sign-in can't be renewed should show Needs sign-in, and the agent should be told to have the user sign in again in Settings → MCP servers.
- User should see the agent's calls in the chat as "Using Sentry: search issues", named by the server's name in Settings, with every agent. The plain view (non-developers) shows "Using Sentry".
- Addresses on private or internal networks should be refused, the same as for a user's own AI server (AI-006).
- The page should say that servers which run as a command (stdio) are set up in the Shell (e.g. `claude mcp add -s user …`), which the home folder (DRIVE-005) carries everywhere.
- The page should say that anyone who can work in the user's projects (the organization's owners and admins) can use these servers through those projects' agent.
- User should be able to search the MCP Registry (the open, public list of MCP servers) from Settings → MCP servers by name or by what a server does, and pick a result to fill in its name, its address, and the headers it says it takes, each with the server's description of it.
- Search should only show servers that have an address (Streamable HTTP), at their newest version, never deprecated or deleted ones, and never ones whose address has parts to fill in.
- Each result should show its description and its website, and say it's listed in the MCP Registry but not checked by OneDrop.
- Search should keep working when the registry is down: OneDrop keeps its own copy, refreshed every 6 hours.

## AGT-019: See a step while the agent writes it

- User should see a step as soon as the model starts writing a tool call, with a spinner, not only once the call is written: writing a big file or a long command can take a minute, which used to show as a bare "Working…".
- User should see the step say what it can before its details are written ("Writing a file", "Editing files", "Writing a command"), then name the file or command as soon as the model has written it ("Creating README.md").
- The step being written and the step running should be one line: when the call runs and finishes, the same line shows its spinner, then its result.
- This should work with Claude Code and OpenCode. Codex doesn't say what it's writing, so its steps show when they start running.
- Secrets in a step being written should show as `[hidden]`, as in every step.

## AGT-008: Laravel by default

- When the user doesn't name a stack, the agent should build the app on Laravel's React starter kit (sign-in, SQLite database, queues, realtime with Reverb, file storage), so it can grow without a rewrite.
- Asking for React, TypeScript, Tailwind, a website or a landing page should still get the Laravel starter kit (it uses them).
- When the user asks for a different framework by name or says they want no server, or the project already has an app, the agent should use that instead.
- The Laravel app should run in the preview on its one port, with its queue worker and Reverb, and the preview should show changes when the agent finishes.

## LIVE-001: The workspace updates live

- User should see the chat, the agent's progress, the sandbox's status, publishing and sharing update as soon as they change, without the page polling every second.
- User should see changes made elsewhere (another tab, a teammate, a background job) while the agent is idle too.
- The platform should push a "project changed" signal over WebSockets (Laravel Reverb) on a private channel per project; the page then reloads only its live data. Many changes in one request should send one signal.
- Only people who can see the project should be able to listen on its channel.
- When the live connection isn't available (not configured, or dropped), the page should fall back to polling as before, and a broadcasting failure should never break the request or job that caused it.
- Reverb should run locally with `composer dev`, on servers (behind Caddy on the app's own address) and on Laravel Cloud (its WebSockets cluster).
- The sidebar should pick up a project's new title, drawn icon and finished agent from the live updates of the projects it's waiting on, polling only when they aren't available.

## LIVE-002: The preview updates while the agent works

- User should see the agent's changes in the preview as it makes them, not only when it finishes.
- Apps whose dev server has hot reload (Vite, Next.js…) should keep using it.
- Apps without it (the default Laravel stack builds assets with `vite build --watch`; plain PHP pages) should reload in the preview once a build under `public/build/` has been written or a PHP file changed (outside `vendor`, `storage`, `node_modules`, `.git`, `bootstrap/cache` and `.onedrop`), after writes have been quiet for a moment.
- A rebuild that writes the same files again (nothing in the app changed) should not reload the preview.
- The platform's own logs in `.onedrop` should never set off a rebuild, nor be committed to the project's git.
- Only preview pages should listen; published addresses should never reload by themselves.

## RT-001: Realtime in apps

- Visitors to an app should see live updates (WebSockets) in the preview and at its published address, whatever the framework.
- Servers that handle WebSockets on the app's own port should work with no setup.
- An app should be able to put a second local server (e.g. Laravel Reverb on 8080) behind the same address by mapping path prefixes to ports in `/workspace/.onedrop/routes.json`; HTTP requests and WebSockets under a prefix go to that port.
- Links in pages and API answers to a routed server's own localhost address (an API's file URLs at `http://127.0.0.1:8080/api/...`) should point at the preview or published address, so images and downloads load from the sandbox, not the visitor's computer.
- Routes should never reach the sandbox's own services (the proxy, the web terminal, SSH), so they stay behind the platform's sign-in.
- The sandbox's PHP should have the extensions Reverb and queue workers need (`pcntl`).

## MON-001: Monitoring

- User should see a Monitoring section under Tools with application and infrastructure panels.
- User should see requests over time, the number of unique visitors (IP addresses), HTTP status classes (2xx/3xx/4xx/5xx) over time, and a histogram of request durations.
- User should be able to choose the time range for each panel (past hour, day, or week).
- User should be able to show all traffic or only traffic from the published address.
- User should see CPU and memory use of the project's sandbox over time, as a share of its limits.
- Every chart should have hover details and an accessible table of its values.
- User should see a clear empty state when there's no data yet or the sandbox isn't running.
- Metrics should be collected inside the sandbox (no extra services) and survive sandbox recreation.

## DB-001: Database browser

- User should see a Database section under Tools that finds the app's databases on its own: SQLite files in the project, and in `.env` files a database URL under any name (`DATABASE_URL`, `SUPABASE_DB_URL`, …) or separate settings (Laravel's `DB_CONNECTION`, Node-style `DB_HOST`/`DB_USER`/`DB_NAME`, `PGHOST`, `POSTGRES_HOST`, `MYSQL_HOST`).
- User should also see the PostgreSQL and MySQL/MariaDB containers running in the sandbox's own Docker (e.g. Supabase's `db` service, or one built `FROM postgres`), signed in with the credentials in the container's environment or its Docker secrets, and `.env` hosts that name a compose service (`DB_HOST=db`) should reach that container on its own port or the one it publishes.
- User should be able to browse SQLite, PostgreSQL and MySQL/MariaDB databases, and switch between them when the app has more than one.
- User should see the database's tables and views, be able to search them, and open one to see its rows with column names and types, the primary key marked.
- User should be able to sort by a column, filter rows (equals, not equal, contains, greater/less than, is NULL, is not NULL), and page through them.
- User should be able to edit cells (including setting NULL), add rows and delete rows; changes stay pending until they save, and are saved together in one transaction or not at all.
- User should be able to discard pending changes, and be asked before leaving a table with unsaved changes.
- Views, and existing rows of tables without a primary key, should be read-only; binary and very long values should show a read-only preview.
- User should be able to run SQL in a SQL runner and see the rows it returns or how many rows it changed, with database errors shown as they come.
- The SQL runner should highlight SQL in the database's dialect and autocomplete keywords, table names and the column names of tables the statement uses while typing.
- Database passwords and connection details should stay inside the sandbox; the app builder only sees connection names.
- User should see a clear message when the sandbox isn't running, no database is found yet, or the database can't be reached.
- User should be able to drag the edge of the table list to make it wider or narrower (double-click puts it back), and the browser should remember the width.

## DB-002: MongoDB in the database browser

- User should see the app's MongoDB databases in Tools → Database: `mongodb://` and `mongodb+srv://` URLs in `.env` files under any name (`MONGODB_URI`, `MONGO_URL`, `DATABASE_URL`, …), and MongoDB containers in the sandbox's own Docker (the `mongo` image, or one built from it), signed in with the root user in the container's environment or its Docker secrets.
- A connection that names a database should list that database's collections; one that doesn't (a container) should list the collections of every database on the server except MongoDB's own (`admin`, `config`, `local`), as `database.collection`.
- User should be able to open a collection and see its documents as rows: `_id` first and marked as the key, then every top-level field the page's documents have, each with its type (`objectId`, `string`, `int`, `date`, `object`, `array`, …); nested objects and arrays show as JSON.
- User should be able to sort by a field, filter (equals, not equal, contains, greater/less than, is missing or null, exists and isn't null) and page through documents. An equals filter matches a value whether it's stored as text, a number, a boolean or an ObjectId.
- User should be able to edit fields, add documents and delete documents, pending until they save, as with tables. An edited field keeps its type (an ObjectId stays an ObjectId, a date a date, a number a number); objects and arrays are edited as JSON. A field the collection doesn't have yet takes the type of what's typed (a number, `true`/`false`, a JSON object or array, else text).
- User should be able to add a field to the grid that the shown documents don't have, and fill it in.
- A save should apply all changes or none on a replica set; on a standalone server, which has no transactions, it should apply them in order and say which change failed and that the ones before it were saved.
- User should be able to run mongosh-style commands in a query runner: `db.<collection>.find(…)` (with `.sort`, `.skip`, `.limit`, `.projection`), `findOne`, `aggregate`, `countDocuments`, `estimatedDocumentCount`, `distinct`, `insertOne`, `insertMany`, `updateOne`, `updateMany`, `replaceOne`, `deleteOne`, `deleteMany`, `db.getCollection('…')`, `db.runCommand({…})`, `show dbs` and `show collections`, with `use <database>` to pick the database.
- The query runner should accept mongosh's literals (unquoted keys, single quotes, `ObjectId(…)`, `ISODate(…)`, `new Date(…)`, `NumberLong(…)`, `NumberDecimal(…)`, `/regex/i`) and Extended JSON (`{"$oid": …}`), show returned documents as rows and writes as how many documents they changed, and highlight and autocomplete JavaScript, collection names after `db.` and the collection's methods and field names.
- On the hosted app's database, a command that may change it should be confirmed first, as with SQL.
- User should be told to rebuild the sandbox image when the sandbox doesn't have MongoDB support yet.

## DB-003: Ask AI to write a query

- User should be able to describe what they're looking for in plain words above the SQL or query runner ("users who signed up this week without a team") and have the project's AI write the query, in the database's own language (SQLite, PostgreSQL or MySQL SQL, or mongosh commands for MongoDB).
- The AI should get the database's tables (or collections) and their columns (or fields), and the query in the editor, so the user can refine it ("only the ones from Canada"); it never sees the database's rows.
- The written query should replace the editor's text, so the user can read and edit it; a query that only reads should run right away, and one that would change data should wait for the user to press Run (and on the hosted database, to confirm as usual).
- The AI should write a query that only reads unless the user asks for a change, and limit what a search returns.
- It should use the same AI as the project's chat (the user's own connection, a Claude subscription, or the organization's AI credits), and say why when there's none to ask or the sandbox isn't running.

## APPAUTH-001: Users & Auth for the app

- User should see a Users & Auth section under Tools that explains how to let people sign in to their app.
- User should be able to choose sign-in methods (email and password, Google, GitHub, Microsoft) and click "Set up with agent", which sends the agent a plain request in the chat (queued if it's working).
- The agent should build sign-in with the app's own stack, keep users in the app's own database, and follow a platform guide so the result works the same way in every project; it should describe the setup in `.onedrop/auth.json`.
- Once set up, user should see a Users tab listing the people who signed up (name, email, when they joined, when they last signed in), with search and paging, and a clear empty state.
- User should be able to edit a user's name and email, and delete a user (after confirming); changes go straight to the app's database, and a user who can't be deleted (other data depends on them) is explained.
- User should be able to add a user with a password and set a user's password; this goes through a small helper the agent adds to the app (`.onedrop/users`) so passwords are stored the way the app's sign-in expects. Without the helper, user should be offered to ask the agent to add it.
- User should be able to turn a user's account off (they can't sign in and are signed out) and back on, require a user to choose a new password next time they use the app, and sign a user out everywhere (also offered when setting their password). The app enforces these on every request; the panel sets `disabled_at` and `password_change_required` in the users table and asks the helper to end sessions.
- User should see which users are turned off or must choose a new password.
- For apps set up before an account control existed, choosing it should offer to ask the agent to add just what's missing.
- User should see each user's role and change it from the user's menu, choosing from the roles the app declares (admin and member by default).
- User should be able to sign in to the app as a user, in a new tab, to see what they see; the app shows who they're signed in as and a way to stop. This uses a one-time link from the app's helper, and only the project's owner can use it.
- User should be able to download the users (name, email, role, status, joined, last sign-in) as a CSV file.
- User should see join and last sign-in dates in their own time zone, whatever format the app's database uses.
- User should see a Configure tab with the sign-in methods, whether each is on, and an "Open sign-in page" link.
- For Google, GitHub and Microsoft, user should see the callback URLs to register with the provider (preview and published addresses) and be able to save the client ID and secret; they're written to the app's `.env` inside the sandbox (never stored by the app builder, never shown again), and the app restarts to use them.
- User should be able to turn methods on or off, which asks the agent to change the app.
- User should see a clear message when the sandbox isn't running or the app's users can't be read.

## GROW-001: Growth

- User should see a Growth section under Tools for reviewing how to grow their app and who visits it.
- User should be able to click "Run scan with agent" to have the agent check the app's SEO (titles, descriptions, headings, link previews, sitemap, robots.txt, image alt text, and so on), or "Scan and fix issues" to also fix what it finds; this sends the agent a plain request in the chat (queued if it's working).
- The agent should record the result in `.onedrop/seo.json`; user should see an SEO rating (0–100), when it was scanned, and each check with whether it passed, needs work, or failed.
- User should see visitors (unique IP addresses) with the change against the previous period, and how many of the app's users signed in during the period when the app has sign-in.
- User should see visitors over time, top pages, top referrers (other sites that sent visitors), top countries, top browsers and top devices.
- User should be able to choose the time range (past day, week, or 30 days) and show all traffic or only traffic from the published address.
- Countries come from the country header a CDN in front of the app adds (e.g. Cloudflare's); without one, user should see that there's no country data.
- Every chart should have hover details and an accessible table of its values; sections without data say so.
- Analytics should be collected inside the sandbox, by the same request log as Monitoring (no extra services).
- User should see a clear message when the sandbox isn't running.

## GROW-002: Custom analytics events

- User should see a Custom events section in Growth that explains how custom events show how people use their app, with a "Set up with agent" button.
- Clicking it sends the agent "Add custom analytics events to my project" in the chat (queued if it's working); the agent finds the app's key moments (signing up, creating things, finishing a flow) and records an event for each, following a platform guide so every app does it the same way.
- Events should never carry personal data: fixed event names and a few fixed-value properties, no emails, names, free-form text or IDs of people.
- The app should send events to its own address (`/__onedrop/event`); the sandbox's proxy records them to `.onedrop/events.log` and never passes them on to the app. Invalid or oversized events are dropped, and recording an event never breaks the app.
- The agent should describe each event in `.onedrop/analytics.json`.
- User should see each event with its description, how many times it happened, how many visitors triggered it, and the change against the previous period, for the chosen time range and traffic (all or published only); described events that haven't happened yet show zero.
- User should be able to pick an event to see it over time and its most common property values.
- Once set up, user should be able to describe more events to track and click "Add with agent".
- The agent uses the model chosen for the project (AGT-002); there is no separate plan to pick.

## GROW-003: Visitor locations on a map

- User should see where visitors are on a world map in Growth's Analytics: countries shaded by visitors (more is darker in light mode, brighter in dark mode), and a bubble per city sized by its visitors.
- User should be able to hover (or focus) a country or city to see its name, region and country, and visitors.
- User should see a legend (visitors per country, city bubbles) and be able to open a table of countries and a table of cities.
- User should see top cities (city, region, country) next to top countries.
- Locations come from OneDrop's Cloudflare gateway (Cloudflare's own lookup: country, region, city, coordinates) or a CDN's location headers (Cloudflare, CloudFront, Vercel) in front of the app; without them, user should see that there's no location data.
- Coordinates should be rounded to about 1 km before they're logged, and a browser should never be able to set its own location through the gateway.
- The map follows the time range and traffic filter (all or published only), and draws without any map service or tiles.

## SECRET-001: Secrets

- User should see a Secrets section under Tools listing the app's secrets (the variables in its `.env` file) by name, with values hidden.
- User should be able to filter secrets by name.
- User should be able to reveal a value, copy a name, and copy a value; values are only fetched from the sandbox when revealed or copied.
- User should be able to add a secret (name and value), change a secret's value, and delete a secret after confirming; the app restarts to use the change.
- User should be able to add several secrets at once: pasting `NAME=value` lines (like an `.env` file) into a name fills in a row per line, with quotes, `export`, comments and multi-line values handled; user can also add and remove rows by hand. They're saved together, with one restart.
- Names should be letters, digits and underscores, not starting with a digit, and not listed twice. A name that already exists should be marked as replacing its current value; the app builder only overwrites existing names the user saw marked that way.
- Values can be any text, including spaces, quotes and several lines, and should read back exactly as saved; other lines and comments in `.env` stay as they were.
- Secrets should stay in the app's `.env` inside the sandbox; the app builder never stores them.
- The agent should read secrets from the environment, never put their values in code or chat, and ask the user to add missing ones in Tools → Secrets.
- User should see a clear message when the sandbox isn't running or the secrets can't be read.

## SECRET-002: Pasted secrets go to Secrets, not the agent

- When a chat message (main chat or a task's) contains a credential (an API key, password, token, a database URL with a password), the platform should ask "This looks like a secret. Save it in Secrets instead?" before sending it to the agent.
- User should see a suggested name (from the kind of key, an assignment like `NAME=value`, or the words before it) and be able to change it; the name field is focused.
- User should be able to save it: the value goes into the app's `.env` through Secrets (SECRET-001), and the message is sent with "(saved as NAME in Secrets)" in its place.
- User should be able to paste the value themselves when the platform can't tell which part of the message is the secret, and see an error when it isn't in the message, the name is invalid or already exists, or the sandbox isn't running.
- User should be able to send it anyway, or cancel (the message stays in the box).
- The message keeps its attachments until it's sent, and Jev is asked once per message.
- Without Jev (no key, a timeout or an error), the message should be sent as typed. Messages the platform writes (e.g. Feature Flags' agent actions) are never held.

## SECRET-003: Organization secrets

- Organization owners and admins should be able to add secrets in Settings → Organization → Secrets: a name (letters, digits and underscores, not starting with a digit or `ONEDROP_`) and a value of any text, for all of the organization's projects (new ones too) or only selected ones. People's computers never get them.
- Organization owners and admins should see each secret's name, which projects it reaches and when it was last changed, but never its value again once saved; they should be able to change its value (left empty to keep it) and its projects, and delete it after confirming.
- Members shouldn't see or change the organization's secrets.
- Every sandbox of a project a secret reaches (task copies too) should have it as an environment variable in the Shell, the running app and the agent, within moments of a change for running sandboxes and on waking for sleeping ones; the app restarts when its secrets changed (not when only the owner's `GITHUB_TOKEN` was renewed, GIT-016). Shells already open keep the old values until a new one is opened.
- A setting the platform gives the sandbox should win over an organization secret of the same name everywhere. A name in the project's own `.env` (Tools → Secrets) shouldn't take the organization's value away from the app's start script, the Shell or the agent, so a start script can bootstrap with it (fetch the app's secrets, pull private images, download seed data); the project's value should win in the app once the start script loads `.env` before starting it, as the agent sets it up to.
- Organization secrets should never be written into the project's files, so they don't go into commits, hosted apps, snapshots or remixes.
- User should see the names of the organization's secrets that reach a project in Tools → Secrets, with ones its own secrets replace marked.
- The agent may use organization secrets for what the user asks (e.g. an AWS profile to read a bucket), never prints their values, and asks before creating, changing, deleting or deploying real cloud resources.

## FLAG-001: Feature flags

- User should see a Feature Flags section under Tools listing the app's flags, each with what it turns on, its key, and an on/off switch.
- User should be able to turn a flag on or off; the change is saved to `.onedrop/flags.json` in the sandbox straight away (no agent), and the preview and published app follow it without a restart.
- User should be able to describe a feature and click "Add with agent", which asks the agent in the chat (queued if it's working) to put that feature behind a new flag, following a platform guide so every app checks flags the same way.
- User should be able to click "Remove with agent" on a flag, which asks the agent to take the flag out and keep the feature as it is now (on or off).
- A flag the app checks but that isn't in `.onedrop/flags.json` should count as off.
- User should see a clear empty state when there are no flags yet, and a clear message when the sandbox isn't running or a flag no longer exists.

## GIT-001: Git history

- User should see the current branch and the project's commits, newest first, in the Source Control tab (SCM-001): each with its message, who made it (the agent's turns marked as the agent's, see SBX-006), how long ago, and its short id.
- User should see the last backup time, and that dependencies, caches and `.env` secrets are never committed.
- User should be able to click a commit to see more beside the list: its full message, author and email, exact date and time, full id (with a copy button), and the files it changed with lines added and removed (binary files marked).
- User should be able to search the whole history by message, author ("agent" finds the agent's turns) or commit id, and see older commits with "Show more", 50 at a time.
- User should be able to click a changed file to see its diff in that commit, added lines in green and removed in red; very large diffs are cut short and say so.
- A project with no repository yet should show an empty history until its first commit.
- Only the project's owner should be able to see or change its git; the section should say so when the sandbox isn't running.

## GIT-002: Commit, discard and branches

- User should see uncommitted changes (the agent's when it doesn't commit, and those made in the Shell or the Files panel), staged and unstaged, with their state: modified, added, deleted, renamed, new or conflicted (SCM-001).
- User should be able to commit as themselves from Source Control; dependencies and secrets stay out as with checkpoints. Committing with no changes should say why it can't.
- User should be able to discard the unstaged changes to one file, or all of them, after confirming; staged changes stay, new files are deleted, ignored files (`node_modules`, `.env`) are kept, and the files as they were are saved as a checkpoint first (SCM-002).
- User should be able to switch branches and create a new one from the current commit; invalid branch names are refused, and the app restarts on the new branch.
- Committing, discarding, switching and restoring should wait while the agent is working; staging and unstaging needn't.
- A repository in the middle of a merge or rebase should be pointed out; mid-merge, committing the staged, resolved files finishes the merge.

## GIT-003: Restore an earlier version

- User should be able to pick "Restore this version" on any earlier commit and confirm; every file goes back to how it was then, saved as a new commit, so nothing is lost and today's version can be restored the same way.
- Uncommitted changes should be kept in a checkpoint first ("Before restoring …", SCM-002) rather than committed, the app restarts, and the project is backed up.

## GIT-004: Push to and pull from a remote

- Pushing should only ever send the branch: the agent's checkpoints (SCM-002) never leave the platform.
- With no remote, user should be able to create a new private (or public) repository on GitHub with a token, which connects it and pushes to it, or connect an existing repository on GitHub, GitLab, Forgejo or any HTTPS git host with its URL, an access token and an optional username.
- Remote URLs should be HTTPS without credentials in them, on the public internet unless the admin allows private networks (`SANDBOX_GIT_ALLOW_PRIVATE_REMOTES`).
- The token should be stored encrypted, never shown again, never sent to the browser, and never put in the sandbox: pushes and pulls run on the platform, carrying commits in and out of the sandbox as git bundles.
- A GitHub App repository's pulls (and imports, PRJ-009) should be downloaded by the sandbox itself, in the background, with a token GitHub limits to reading that one repository for an hour, so a large repository (hundreds of MB of history) comes in without timing out, for up to 20 minutes. Pushes, and remotes connected with a token, stay on the platform.
- User should be able to push the current branch and pull its new commits from the remote, in the background; the section shows Pushing…/Pulling…, then how many commits there are to push or pull, or why it failed (the remote has newer commits, a rejected token, a missing repository or branch).
- Pulls should only fast-forward; when both sides have new commits, user should be told to ask the agent to merge them. Pulling waits while the agent is working.
- A pull that would overwrite uncommitted changes (or new files the remote also adds) should be refused, naming the files (up to three; beyond that the first two "and N more files").
- A failed push or pull's message should go once the user commits, discards, switches branch, restores or undoes in Source Control, so it never describes files as they no longer are.
- User should be able to disconnect the remote (the repository itself is untouched).

## GIT-005: Connect GitHub with the GitHub App

- When the admin has set up a GitHub App (`GITHUB_APP_*`), user should see "Connect to GitHub" in Source Control's Repository section, which opens a dialog instead of asking for a token.
- The first time, the dialog explains and sends the user to GitHub to sign in through the app. If the app is already on their account or an organization they're in (a teammate installed it), that's all; otherwise GitHub then asks them to install it and choose which repositories it can reach. GitHub sends them back to the project's Source Control tab with the dialog open again.
- If the user comes back without GitHub's redirect (the app isn't set up to send people back, or they used the back button), the dialog should reopen asking "Finished installing on GitHub?" with Continue, which confirms the sign-in with GitHub and picks the installation up. A GitHub App whose Callback URL is the login one (`/login/github/callback`) should still bring Source Control returns back to the Source Control tab.
- The platform should sign the user in through the app and keep their GitHub token encrypted (refreshing it when it expires), and remember only the installations GitHub says they can reach. When the token can't be refreshed, the dialog asks them to reconnect.
- Repositories should be listed and connected with the user's own token, so they only see and connect repositories both they and the app can reach; someone else's installation is refused.
- In the dialog, user should pick an owner (their account or an organization, with its avatar), then either:
    - **New repository:** a name suggested from the project, checked live for being free, and private or public. For an organization whose app can create repositories (Administration: write), "Create and push" creates it and pushes the current branch. For a personal account (GitHub Apps can't create those), "Create it on GitHub" opens GitHub's new-repository page filled in; when the user comes back, the new repository is found, selected and offered as "Connect and push" (with a link to give the app access to it first when the installation only reaches selected repositories).
    - **Existing repository:** search the owner's repositories, most recently updated first, marked private or public, pick a branch, and connect; a project with no commits brings the branch in (an import). The list refreshes when the user comes back from GitHub.
- The dialog should open on "New repository" for a project with commits and "Existing repository" for one without.
- Pushes and pulls for a GitHub-connected repository should use a short-lived installation token made on the platform when needed; no token is stored for the project, and none enters the sandbox. The connected remote shows as the GitHub repository with a link to it.
- Admins should see in Source Control what's wrong with the GitHub App setup (missing settings, missing Contents or Metadata permission, creating repositories unavailable without Administration permission, and installs on GitHub that never came back to OneDrop), with a link to the app's permission settings, and the Callback and Setup URL GitHub must use. Other users fall back to the token-based ways (GIT-004), which stay available as "Other git host".

## GIT-006: Commit and push from the header

- User should see a "Commit & push" button next to Share (just "Commit" with no remote), with the number of changed files, and a menu of Commit, Push, Undo last commit, Combine and Create PR.
- User should be able to click it to open Source Control (SCM-001) with the cursor in its message box; with nothing to commit but commits to push, it just pushes. A toast says Pushing…, then Pushed or why it failed.
- In Source Control, user should be able to commit and push in one go ("Commit & push"), and see the branch they're committing to ("On the default branch" on `main` or `master`).
- User should be able to leave the message blank and have the project's AI write one from what's being committed, or ask it for one into the message box first; when it can't, the message names the files ("Update app.tsx and 2 other files").
- User should be able to pick "Commit on new branch", name it, and commit there (the app restarts on it).
- Push should only be offered with a remote and commits it hasn't got; with no remote, the menu offers "Connect a repository…", which opens Source Control.
- Create PR should open a pull request for the current branch (GIT-007), and Combine should combine commits before pushing (GIT-008).
- Committing should wait while the agent is working or the sandbox isn't running.

## GIT-007: Open a pull request with a written title and description

- On a pushed branch of a GitHub repository, user should be able to pick "Create PR" to open a dialog with the base branch (`main` or `master` first, any other branch to choose) and a title and description the project's AI writes from the branch's commits and diff; both can be edited.
- When the AI can't write them, the title should be the only commit's message (or the branch name), and the description should list the commits.
- "Open on GitHub" should open GitHub's new pull request page for the branch against the base, with the title and description filled in.
- Create PR should say why it isn't available: on the base branch itself ("Commit on a new branch first"), before pushing, or without a GitHub repository.

## GIT-008: Combine commits before pushing

- When the branch has more than one commit that isn't pushed yet, user should be able to combine them into one ("Combine N commits") from the header's or Source Control's menu, with a message the project's AI writes from them (editable), or their messages listed when it can't.
- Only commits that haven't been pushed should be combined, so pushing never has to overwrite the remote; the files are unchanged and nothing is lost from the working tree.
- Combining should wait while the agent is working, and be refused with staged changes or while merging or rebasing; unstaged changes stay as they are.

## GIT-009: Stage hunks and lines, and discard a hunk

- In a file's diff in Source Control, user should be able to stage one hunk, or click single added or removed lines and stage just those; in its staged diff, unstage a hunk or lines the same way. What's left stays in the file, unstaged.
- If a file changed after its diff was shown, staging should be refused with "This file changed. Review it again." rather than staging something else.
- Only edited text files can be staged in parts; new, deleted, renamed and binary files go whole.
- User should be able to discard one hunk of an unstaged edit after confirming, putting just that part back as it's staged (or as it was in the last commit).

## GIT-010: Undo the last commit

- User should be able to pick "Undo last commit" from the header's or Source Control's menu, or "Undo this commit" on the newest commit in Source Control's history, and see its message first; its changes come back as uncommitted, and the files don't change.
- Only a commit that isn't pushed yet should be undoable, so pushing never has to overwrite the remote; the first commit and merges can't be undone, and if the newest commit changed since it was shown, the undo is refused.
- Undoing should wait while the agent is working or a push or pull is running.

## GIT-011: Ask the agent about a change

- In a diff of uncommitted changes, user should be able to pick "Ask" on a hunk to put it, with the file's name, into the chat box, ready to type a question and send; the cursor goes to the chat box.

## GIT-012: Readable diffs

- Diffs (uncommitted changes and commits' files) should show the old and new line numbers, color the code by its language, and highlight the words that changed within an edited line.
- User should be able to hide whitespace-only changes in a diff; lines that only changed in spacing then read as unchanged, and picking or discarding parts waits until they're shown again.

## GIT-013: See a GitHub repository's pull requests

- User should see a Pull requests section under Tools for a project connected to a GitHub repository (with the GitHub App or a token); without one, it says to connect a GitHub repository in Source Control.
- User should be able to open the same list as its own Pull Requests tab from the workspace's "+" menu, beside Source Control, so it can sit in its own pane next to the preview.
- User should see the open pull requests, newest activity first, and be able to switch to closed ones and search them by title, number, branch or author. Each shows its number, title, author, branch and base, draft, its checks (passing, failing or running), its review (approved, changes requested), how many comments, when it last changed, and whether it's checked out as a task.
- User should be able to click a pull request to open its page (the URL keeps it, e.g. `?tab=tools&tool=pulls&pr=12`, so a reload or a link opens it again, and switching to another tab, such as the Preview, and back shows the same pull request and tab), with its title, state (open, draft, merged, closed), author, branch into base, whether it can be merged, a link to it on GitHub, and four tabs:
    - **Conversation:** the review comments on its lines, as threads (GIT-031), then the description and the comments and reviews, oldest first, formatted.
    - **Commits:** each commit's message, author and when.
    - **Files changed:** each file with its state and lines added and removed, and its diff (as in GIT-012) when clicked; very large ones are cut short and say so.
    - **Checks:** each check and commit status on the newest commit, with its state, how long it took, and a link to its details; a failed check shows the end of its log when opened.
- The checks should refresh on their own while any is still running and the page is open.
- The pull requests are read on the platform with the project's GitHub App installation token or its stored token, never in the sandbox. GitHub's errors (no access, missing permission, rate limit) are shown plainly. Only people who can see the project should see its pull requests.
- Admins should be told in Source Control when the GitHub App lacks the Pull requests, Checks, Commit statuses or Actions read permissions these need.

## GIT-014: Check out a pull request as a task

- User should be able to click "Check out as task" on a pull request: it starts a task named after it ("#12 Fix login") with a copy of Main holding the pull request's branch at its newest commit in place of Main's code (Main's images, data and dependencies, not its uncommitted changes, as TASK-005 describes for a branch; a fresh sandbox when Main isn't running), and starts the app (`.onedrop/dev`), without starting the agent. The preview, files, shell and tools on the task's page then show the pull request's code.
- A pull request should only be checked out once; while its task is open, the button says "Open task" and goes to it.
- The task's page should show the pull request (number, branch into base, its checks, a link to its page in Tools and on GitHub) instead of Apply to Main and Update from Main, with:
    - **Push:** commit what's changed and push the task's branch to the pull request (never force-pushing); it says Pushing…, then how it went.
    - **Pull:** bring in commits pushed to the pull request since (merged, with conflicts and follow-up handed to the agent as with Update from Main, only when the merge needs it, TASK-003). For a GitHub App repository the copy fetches only the new commits itself, so a copy on a computer (DESK-010) can pull a large repository.
- A pull started in the background (new commits noticed by the webhook or a look at the open pull requests, GIT-026) whose merge needs the agent should run it at once only when someone has the task open; otherwise the task's chat says "Its setup runs when this task is next opened", and the agent's run waits in its queue until someone who can work in the project opens the task or sends it a message (which then goes after it). Only one waits at a time.
    - **Push after each turn** (on by default): the agent's work is pushed to the pull request when each of its turns ends.
- A pull request from a fork should check out and run, but can't be pushed to; the task says so.
- Messages to the task's agent should work on the pull request's branch; the agent doesn't push itself.
- User should be able to click "Changes" on the task's pull request bar to see everything the task changed against the pull request's base, unpushed work included (GIT-030), and click its number to see the pull request on GitHub's side, with its Files changed, in Tools beside the chat (`?tab=tools&tool=pulls&pr=12&pr_tab=files`).
- Deleting the task removes its copy; the pull request is untouched.

## GIT-015: Fix a pull request's failing checks

- On a pull request whose checks failed, user should be able to click "Fix failing checks": the failed checks' names and the end of their logs go to the pull request's task (checking it out first when it has none), asking its agent to find and fix the cause; the work is pushed when its turn ends (GIT-014).
- User should be able to turn on "Fix failing checks automatically" on a pull request's task: after each push the platform watches the checks, and when they fail it sends them to the task's agent the same way. After 3 tries in a row that don't make them pass it stops and says so in the task's chat; checks passing starts the count again.
- After each push the task's chat should say how the checks went ("Checks passed on abc1234", "2 checks failed on abc1234"), and the board and the task's page show the checks' state.
- The agent should be asked to fix the root cause and not skip, delete or loosen tests, or add sleeps or longer timeouts.

## GIT-016: Download private GitHub packages as yourself

- When GitHub sign-in is a GitHub OAuth app (`GITHUB_CLIENT_ID`), signing in or connecting GitHub should ask GitHub for `read:packages`, so the person's projects can download the private packages they can see on GitHub, like a codespace does.
- User should see in Settings → Security whether their GitHub connection can download packages, and be able to connect (or reconnect) GitHub to allow it.
- Every sandbox of a project (task copies too) should have its owner's GitHub token as `GITHUB_TOKEN` in the Shell, the running app and the agent, with Docker logged in to `ghcr.io` and npm to `npm.pkg.github.com` with it, so `docker pull ghcr.io/…`, `docker compose up` and `npm install` of a private `@scope` package work without a personal access token.
- The token should never be written into the project's files or the sandbox user's home, so it doesn't go into commits, hosted apps, snapshots or remixes.
- Connecting GitHub, gaining or losing package access, or disconnecting should update the owner's running sandboxes within moments; a sleeping one gets it when it wakes. Signing in again with the same access only brings a new token: it shouldn't run anything in any sandbox, and each gets the new token on its next use or agent run, without its app restarting. The token stops reaching a project once its owner leaves its organization.
- An organization secret or a project secret named `GITHUB_TOKEN` should win over the owner's token.
- User should see `GITHUB_TOKEN` in Tools → Secrets, marked as coming from the owner's GitHub.
- When a private GitHub package won't download and there's no `GITHUB_TOKEN`, the agent should tell the user to connect GitHub in Settings → Security (or, if the package needs someone else's access, add a token as an organization secret), not ask for a personal access token in the chat.

## GIT-021: The agent checks out branches and pull requests

- A project with a remote should have it as `origin` in the sandbox's repository, with every branch and tag of the remote brought in on import and on each pull, so the agent and the Shell see them with `git branch -a`.
- User should be able to ask the agent to check out, compare or look at a branch or a pull request by name or number; the agent does it with plain git (`git fetch`, `git switch`, `git fetch origin pull/<n>/head`) or `gh`, and asks before switching away from uncommitted changes.
- For a GitHub App repository, git and `gh` in the sandbox should fetch and read pull requests with a token the platform hands out when git asks: it can only read that one repository (and its pull requests, when the app may), lasts an hour, and is never written to the project's files. It's offered only to that repository on github.com.
- A remote connected with a token (GIT-004) should be `origin` too, but its token never enters the sandbox: a public repository fetches anonymously, and a private one is refused, and the agent asks the user to Pull from Source Control instead.
- Pushing should stay with the platform (GIT-004, GIT-014): the agent's token can't push, and the agent is told so.
- Connecting, changing or disconnecting the remote should update `origin` in the project's running sandboxes (task copies too) within moments; a sleeping one gets it when it wakes, and the agent's next run checks first. Disconnecting removes `origin` but keeps what was fetched.

## GIT-022: Pull requests page

- User should see "Pull requests" under Board in a project's "⋮" menu (shortcut G) and in an opened project's sidebar when the project is connected to a GitHub repository (GIT-013), and open a full page with the same list and pull request pages as Tools → Pull requests.
- The page's URL should keep the open pull request and its tab (`/projects/<id>/pull-requests?pr=12&pr_tab=files`), so a reload or a link opens it again.
- Checking a pull request out, opening its task or fixing its checks from the page should go to its task as from Tools (GIT-014, GIT-015).
- Without a GitHub repository the page should say to connect one in Source Control, with a link to it.

## GIT-023: Pull request tasks follow their pull request

- A pull request's task (GIT-014) should move to Done when its pull request is merged or closed on GitHub, with "#12 was merged on GitHub" (or "closed") in its chat. It's noticed when the Pull requests list is opened, and moments after the board or the task's page is.
- A pull request's card on the board should show its number beside its checks (GIT-015).
- It should only be moved once: a task the user moves back out of Done stays where they put it.

## GIT-024: Open a pull request from a task

- User should be able to click "Open pull request" on a task that has its own copy of the app (TASK-003), in a project connected to a GitHub repository: the task's work is committed and pushed to a new branch on GitHub (`onedrop/task-<id>-<title>`), with no force-push, and the project's AI writes a title and description from it (GIT-007).
- The bar should say Pushing… while it works, then offer "Create on GitHub", which opens GitHub's new pull request page from that branch into the repository's default branch, filled in with the title and description. Clicking "Open pull request" again pushes newer work to the same branch.
- Once the pull request exists on GitHub, the task should become its task (GIT-014) within a minute or two, or as soon as the Pull requests list or the task's page is opened: its bar shows the pull request with Push, Pull, its checks and "Push after each turn", and it moves to Review. Its chat says "Opened #12".
- A project without a GitHub repository, a task without its own copy, a task whose agent is working, and a pull request's own task should not offer it; GitHub's errors are shown on the bar.

## GIT-025: Switch branches from the header

- User should see the current branch in the project's header, next to Commit & push, once the project has its first commit.
- User should be able to click it to open a list of the project's branches with the cursor in a search box, then pick one to switch to it; the app restarts on it, and a toast says "On <branch>".
- The list should include the remote's branches that aren't in the project yet, under "On the remote"; picking one starts it from the remote's copy.
- User should be able to type to narrow the list, and press Enter to switch to the only match, or to create a branch with the typed name from the current commit ("Create branch “name”"). Names git wouldn't accept, or that are taken, aren't offered.
- Uncommitted changes should come along to the new branch; when the other branch changed the same files, switching should be refused with "Commit or discard them first", and nothing is lost.
- Switching should wait while the agent is working, a push or pull is running, or the sandbox isn't running; the button says why. Source Control's branch menu should work the same way (GIT-002).

## GIT-026: Preview pull requests

- A project connected to a GitHub repository should have a "Preview" choice on the Pull requests page and in Tools → Pull requests: "No pull requests" (for existing and new projects alike, until the user chooses otherwise), "New pull requests" or "Every pull request".
- With "Every pull request", each open pull request from the repository's own branches is checked out as a task (GIT-014) by itself, without anyone clicking, within moments of being opened or reopened; choosing it checks out the open pull requests at once.
- With "New pull requests", only pull requests opened after the user chose it are checked out by themselves; the ones already open are left alone (they can still be checked out by hand), and the page says so. Choosing it again doesn't move that moment.
- Pull requests from forks should never be checked out by themselves: their code would run beside the organization's secrets. They can still be checked out by hand.
- When a pull request gets new commits on GitHub, its task's copy should bring them in by itself (Pull, GIT-014), unless its agent is working or the task is pushing or pulling; it's caught up once that ends.
- OneDrop should hear about pull requests from the GitHub App's webhook (`pull_request` events, signed with `GITHUB_WEBHOOK_SECRET`; a webhook with a wrong or missing signature is refused). Anything a webhook missed should be caught up when the Pull requests list is opened and at least once an hour; repositories connected with a token, and installs without a webhook, are caught up every 5 minutes (hourly on Laravel Cloud).
- A pull request that can't get its own copy because the project runs as many as it may (TASK-003) should be skipped, and its page says why; it's checked out once a copy is free.
- When a pull request is merged or closed, its task moves to Done (GIT-023) and its copy is removed a day later, unless it's reopened by then.

## GIT-027: A preview link for each pull request

- Each pull request with a task should have its own address that stays the same while the pull request is open, even when its copy is made again: `https://pr-<number>-<project>-<project id>.<gateway domain>`.
- Anyone with the pull request's preview link (the address with its key, `/__onedrop/enter?key=…`) should be able to open the app, without signing in to OneDrop, for 12 hours per visit; without the key, or with an old one, the address says to open the link from the pull request again.
- The preview link should open only the app: never the workspace's files, desktop or other workspace pages, which stay on the project's own preview address for its people.
- User should see the preview link with a copy button on the pull request's task bar and its page in Tools, and be able to make a new link, which stops the old one working at once.
- The preview runs on the task's copy of Main's data, not production's; its page in OneDrop says so, and that anyone with the link can open it.
- A sleeping copy should wake when its link is opened (SBX-007).
- While its copy is being made, or its app isn't answering yet (GW-002), the address should say the preview is starting and reload itself until it's ready; when the copy couldn't be made, the pull request was merged or closed, or there's no preview, it should say so, never an error from the hosting in front of it.

## GIT-028: The preview on GitHub

- For each pull request with a preview, OneDrop should create a GitHub Deployment of its newest commit ("OneDrop preview #12"), so the pull request shows "View deployment" with the preview link: in progress while the copy is made or brings in commits, active once it's running, failed (with a link to the task) when it couldn't be made, and inactive once the pull request is merged or closed.
- OneDrop should keep one comment on the pull request up to date (edited, not posted again): the preview link, the commit it runs, its state, and that anyone with the link can open it and it runs on a copy of Main's data.
- These need the GitHub App's Deployments and Pull requests write permissions; admins should be told in Source Control when they're missing, and the pull request's task says when GitHub refused, while the preview itself still works.

## GIT-029: Pull request hand-offs run on AI credits when the task's own AI can't

- When OneDrop sends a pull request's task's agent work by itself (bringing in new commits, GIT-014, or fixing failing checks, GIT-015) and the task's own AI can't run it because the owner's Claude or ChatGPT sign-in has run out, the work should run on the organization's AI credits instead: OpenCode on the credits' default model (DeepSeek Flash).
- User should see in the task's chat why it moved to AI credits and which model ran it, and the run on the Usage page as paid by AI credits.
- The run on credits should be a conversation of its own: the task's own agent keeps its conversation, and the user's next message goes back to it.
- Messages the user sends never move to AI credits: they wait for the user to sign in again, as before (AI-005).
- Where AI credits are off or none are left, the work should wait for the sign-in, as before.

## GIT-030: See everything a task changed

- User should be able to click "Changes" on a task's bar (a task with its own copy, or a pull request's task) to open a Changes tab beside the chat (`?tab=changes`), also offered under "+" on a task's page.
- The tab should show everything the task's copy changed in one diff: its commits, staged and unstaged changes, and new files together (dependencies and secrets left out, as when committing), so it's what Apply to Main or Push would send.
- A pull request's task should be shown against where its branch parted from the pull request's base ("Against main"), as on GitHub, unpushed work included; when the copy doesn't have the base branch, since it was checked out. Other tasks should be shown against where they started (Main, a branch, or another task), and after Update from Main against Main as it was brought in, so Main's newer work isn't shown as the task's.
- User should see what it's against, how many files and commits, and the lines added and removed, then every file's diff open one after another (as in GIT-012), each under a header that stays in view with its state, path (click to open the file) and lines added and removed.
- User should be able to jump to a file from a list beside the diffs (a "Jump to file" menu in a narrow pane), fold or open any file, hide whitespace-only changes, refresh, and pick "Ask" on a hunk to put it in the chat box (GIT-011). The tab refreshes itself when the agent or the files change.
- Lockfiles and built files (`package-lock.json`, `*.min.js`, …), binary files, and very large diffs (over 3,000 changed lines, or once 20,000 lines are shown) should start folded; opening one loads its diff.

## GIT-031: Fix and resolve pull request review comments

- User should see on a pull request's page, in Conversation, its review comments (each thread on its lines with the code it's on, its comments, and whether it's resolved or outdated), the ones waiting on someone first; resolved ones are hidden behind "Show N resolved". A thread waits on someone while it's unresolved and its newest comment isn't OneDrop's own reply.
- User should see how many review comments are unresolved on each pull request in the list, and on a pull request's task's bar how many are waiting or how many of the agent's replies are waiting to be posted.
- User should be able to click "Address N comments" on a pull request (or tick some threads and address just those): the threads go to the pull request's task's agent (checking it out first when it has none), with each thread's file, line, code and comments, asking it to fix each one or decline it and say why, or ask the user when only they can decide. The work is pushed when its turn ends (GIT-014). Comments from anyone count when a person chooses them.
- After the turn, what the agent said about each thread should become a draft reply on the pull request's page: fixed, declined or needs you, which the user can edit, post or discard. Posting a fix replies on the thread with the commit it's in and resolves the thread; posting a declined one only replies. A question for the user also shows in the task's chat. The agent never posts or resolves on GitHub itself.
- User should be able to choose "Post the agent's replies without asking" on the Pull requests page: declined replies then post as soon as the turn ends, and fixes once the push that carries them names its commit. Questions are never posted. Off by default.
- User should be able to click "Apply suggestion" on a thread with a GitHub suggestion, on a pull request checked out as a task: the suggested lines replace the ones it was made on in the task's copy (where they moved to, if they moved and appear once), the change is pushed, and once pushed the thread gets "Applied in <commit>" and is resolved. When those lines changed since, it's refused and the user is told to ask the agent instead.
- User should be able to reply on a thread and resolve or unresolve it from its page; OneDrop's app posts the reply, signed with the user's name.
- User should be able to choose on the Pull requests page whose review comments are addressed by themselves: "Only when asked" (the default), "From bots" (Copilot and other review bots), or "From bots and people who can push". New pull request tasks take it as "Address review comments automatically" on their bar, which the user can turn on or off per task; turning it on hands over what's waiting now.
- With it on, when a review is submitted on GitHub the threads waiting on someone go to the task's agent by themselves, but only threads whose every comment is from someone the project trusts: anyone else's text could steer the agent beside the organization's secrets. A pull request without a task is checked out for it first (never one from a fork); if nothing it trusts is waiting, no task is made. A thread already handed over, or with a reply waiting for the user, isn't sent again until someone comments on it again.
- It should stop after 3 rounds in a row, saying so once in the task's chat; a review that leaves nothing waiting, turning it on again, or addressing comments by hand starts the count over.
- OneDrop should hear about reviews from the GitHub App's webhook (`pull_request_review` submitted); admins should be told in Source Control when the app isn't subscribed to that event. Replying and resolving need the Pull requests: Read and write permission, and GitHub's refusals are shown on the reply, which stays a draft.
- Only people who can change the project should address, reply, resolve, apply suggestions or post replies.

## GIT-032: Connect GitHub after sign-up

- After signing up (and connecting an AI, where that's asked), user should be asked "Do you use GitHub?" before the new-project page, when the install has a GitHub App.
- User should see in plain words what connecting it gives them (their repositories, private ones too; saving each project to a repository; reviewing changes as pull requests), and a note for anyone who doesn't know GitHub that they don't need it and can skip.
- User should be able to click "Connect GitHub" to sign in through the GitHub App (and install it when it's on none of their accounts, as on the new-project page, PRJ-009), then see one more step in the same style: "Start from one of your repositories?", listing the repositories they can start from (newest first, private ones marked, empty ones left out, a filter box when there are more than 6). Clicking one starts a project from it right away (PRJ-009, on their default AI); "Not now, I'll start something new" goes to the new-project page. With none to list, it links to GitHub to choose some.
- User should be able to click "Skip for now" and go straight to the new-project page; GitHub can still be connected later from the new-project page or a project's Source Control.
- User should be asked once: after connecting or skipping it never shows again. A cancelled or failed connection brings them back to the step with the reason, where they can try again or skip.
- User who signed in with GitHub should be told it takes one more click; one already connected to the GitHub App shouldn't see the step. "Connect GitHub" here always signs in through the app first, so it comes straight back even for someone connected, and asks them to install it only when it's on none of their accounts.
- What they picked on the home page (HOME-004) should still be waiting on the new-project page afterwards.
- People who signed up before the step existed shouldn't see it.
- Developer should be able to go through the steps after sign-up again locally without signing up: visiting `/onboarding/restart` (local only, 404 elsewhere) clears them for the signed-in account and opens the AI step, and every step then shows even with an AI or GitHub already connected (Connect GitHub signs in again and leads on to the repository step); `php artisan onboarding:reset {email} [--disconnect]` does the same for any account (never in production), `--disconnect` also removing its AI and GitHub connections so both steps show.

## SCM-001: Source Control tab

- User should be able to open a Source Control tab (from "+", the header's Commit button, or Tools → Source Control) that can fill the workspace or sit beside other tabs, like VS Code's; old `?tool=git` links open it.
- User should see, on the left: the branch (to switch or create one), Pull and Push with how many commits each way, refresh, a menu (stage all, unstage all, discard all, undo last commit, combine commits, create PR), a message box, a Commit button, and the lists: Merge changes (conflicted files), Staged changes and Changes, each file with its icon, name, folder, lines added and removed and state (each new file listed on its own, even in a new folder; only a new folder that's its own repository is one row, listing its files), then the Timeline (SCM-002), the History (GIT-001) and the Repository (remote, SCM-003's switch, backups).
- User should be able to stage, unstage or discard (after confirming) a file from its row, or all of them; what's staged stays staged until it's committed or unstaged. A row's buttons (and each list's, and each commit's menu) are always shown, never only on hover.
- User should be able to commit what's staged ("Commit (n)"), or every change when nothing is ("Commit all (n)"), with ⌘/Ctrl+Enter in the message box, or from the Commit menu: Commit & push, Commit on new branch.
- User should be able to click a file to see its diff on the right (its staged or unstaged part), stage, unstage or discard the whole file, stage parts of it (GIT-009), ask the agent about a hunk (GIT-011), open the file in the editor, and move between files with ↑/↓.
- User should see a commit's or a checkpoint's details on the right when one is clicked.
- On a narrow pane, user should see the lists and the diff one at a time, with a way back.
- The header's button and Source Control should stay in step: a commit, push or undo in one shows in the other.

## SCM-002: The agent's checkpoints (Timeline)

- Every agent turn should be saved as a private checkpoint, whether or not the agent commits: a commit on a hidden ref (`refs/onedrop/checkpoints`) that's on no branch, never pushed, and leaves what's staged untouched.
- Edits made outside the agent (Shell, Files panel) should be saved as their own checkpoint ("Changes outside the agent") before the next turn, before a backup and before a deploy, so a turn's checkpoint holds only what the agent did.
- User should see the checkpoints in Source Control's Timeline, newest first, each with what made it (an agent turn, outside edits, a restore or an applied task), when, and the files and lines it changed, 100 at a time.
- User should be able to click a checkpoint to see its files and diffs, and restore the files to just before it or to it, after confirming: nothing is committed, the difference shows as changes, what's staged stays staged, and the files as they were are saved as a checkpoint first, so a restore can be undone. The app restarts and the project is backed up.
- Checkpoints should be backed up with the project (SBX-006), so uncommitted work survives a lost sandbox.

## SCM-003: Choose whether the agent commits each turn

- User should be able to switch "Commit after each agent turn" in Source Control. On, the agent commits its changes to the branch after every turn; off, they stay uncommitted for the user to review, stage and commit.
- A new project should commit each turn; connecting or importing a repository should turn it off (the user's history is theirs to write), and the user can turn it back on. Projects already connected when this arrived are off.
- With it off, applying a task to Main (TASK-003) should land the task's work on Main as uncommitted changes, with conflicts left as conflict markers for Main's agent to resolve without committing, and Update from Main should carry Main's files without committing them.
- With it off, the Publish panel's changes since the last deploy (HOST-004) should count checkpoints instead of commits, and a deploy records a checkpoint of the files it shipped; auto-deploy (HOST-006) works the same.
- A task's own copy should always commit its turns, on its own branch.
- The agent should be told not to commit, stage or unstage anything itself unless the user asks.

## STORE-001: App Storage

- User should see an App Storage section under Tools for files the app keeps, like uploaded photos, videos and documents, organized in buckets.
- With no buckets yet, user should see what App Storage is for and a Create bucket button; the dialog suggests a name they can change.
- Bucket names should be 3–63 lowercase letters, digits and dashes, starting and ending with a letter or digit; creating one that already exists should say so.
- User should be able to switch buckets, create another bucket from the bucket menu, and delete a bucket (and everything in it) after typing its name to confirm.
- User should be able to browse a bucket by folder, seeing each object's name, size and when it changed, plus the folder's item count and the bucket's total objects and size.
- User should see an icon for each object's type (image, video, audio, PDF, document, spreadsheet, archive), colored like the Files panel's.
- User should be able to upload files and whole folders (with buttons or by dragging them in), create folders, search the whole bucket by name, and refresh.
- User should be able to preview images, download an object, copy its path, move it, and delete an object or folder after confirming.
- User should be able to select objects and folders with checkboxes (one, a range with Shift, or everything in the list) and then, for the whole selection: download it as one zip, move it to another folder in the bucket, copy the paths, or delete it after one confirmation.
- Moving should refuse (and move nothing) when something with the same name is already in the target folder, or when a folder would move into itself; the target folder is created if it doesn't exist.
- A zip download should be up to 25 MB of files in total.
- Uploads should be up to 10 MB per file and replace an object at the same path; downloads and previews up to 25 MB.
- User should see a Commands view with code for reading and writing the selected bucket from the app (Node.js and Laravel/PHP), and be able to ask the agent to set up uploads with that bucket (queued if it's working), following a platform guide.
- Objects should live on the sandbox's disk outside the app's code (`$APP_STORAGE_DIR`, `/data/storage/<bucket>`), so they're not in git, the Files panel or the project zip; the preview and the published app use the same files, and they're kept when the sandbox is recreated with its files.
- With Docker sandboxes (laptops and servers), each project's buckets should be kept in a folder on the host (`storage/app/sandboxes/project-<id>/storage`), mounted into the sandbox, so they survive the container being deleted; sandboxes made before this should move their buckets there when they update.
- Paths should never reach outside their bucket, and only images are shown inline; everything else downloads.
- Only the project's owner (or an admin) should be able to see or change its storage.
- App Storage should load while the agent is working, and refresh when a run starts or ends.
- User should see a clear message when the sandbox isn't running or storage can't be reached.

## DEVTOOLS-001: Developer tools

- User should see a Developer section under Tools that links to Networking, Resources, and SSH (Connect and Keys) pages, each with a back button.
- Networking: user should see the preview URL and the published URL (when live), each with a copy button and a QR code for opening it on a phone. A preview that only works on the machine running the app builder should say so and show no QR code.
- Networking: user should see the ports open inside the sandbox (address, process name, PID) and what each is used for (preview, published address, shell, SSH), and be able to refresh the list. The page should explain that the preview shows the app on `$PORT`.
- Resources: user should see the sandbox's CPU and memory limits, and current CPU use (split into user and system) and memory use (split into active and cache), updated every few seconds with a small trend line for each.
- Resources: user should see the app's storage: the whole workspace, its code, its dependencies (`node_modules`, `vendor`), App Storage files, and the sandbox disk's use and size.
- SSH Keys: user should be able to add SSH public keys (a name and the key) to their account, see each key's type, fingerprint and when it was added, and delete a key after confirming.
- SSH Keys: keys should be validated (OpenSSH public key format, supported types); adding a key already on the account should say so. Private keys should be refused with a clear message.
- SSH Connect: with at least one key, user should see an SSH config entry and command to copy, and buttons to open the project in VS Code or Cursor over SSH. Without a key, user should be pointed to the Keys page.
- A project's sandbox should accept SSH logins only with its owner's keys (no passwords); adding or deleting a key should apply to the owner's running sandboxes right away.
- SSH should only be offered where it can be reached: on a laptop, from the same machine. On a server, or from another machine, user should see why it isn't available. An older sandbox without SSH should say to recreate it.
- User should see a clear message when the sandbox isn't running or its details can't be read.

## PRICE-001: Pricing page

- Visitor should be able to open a Pricing page from the home page's top bar and footer.
- Visitor should see four plans: Self-hosted (free, source available, no limits; only on an install that exposes its source, HOME-007), Solo, Team, and Business, with Team highlighted.
- Visitor should see that every plan works with their own AI (a Claude or ChatGPT plan, or an API key) with no markup, and that paid plans include monthly AI credits for people who haven't connected their own.
- Visitor should be able to switch between monthly and yearly prices; yearly is the default and saves 20%.
- Visitor should see the pricing promises (no markup on your AI, hosting never uses credits, published apps never pause, flat prices instead of per seat), a comparison with hosted builders, and pricing questions.
- Logged-out visitor should be able to start signing up from a paid plan, and open the install guide from the Self-hosted plan; logged-in user should see a button to open their dashboard instead.

## APPAUTH-002: Sign in with OneDrop

- User should be able to turn on "OneDrop accounts" as a sign-in method for their app, so people sign in to the app with their OneDrop account.
- Turning it on should set up the app's keys automatically (no provider console) and ask the agent to add the button.
- User should be able to choose who can sign in this way: everyone in the project's organization, or only members of chosen groups in it.
- Someone signing in should use their OneDrop login (signing in to OneDrop first if needed) and land back in the app signed in, with their name and email.
- Someone not allowed in should see a clear explanation and not be signed in to the app.
- It should follow OAuth 2.0 (authorization code, optional PKCE) with a user-info endpoint, so any stack's auth library can use it; codes work once and expire quickly, and only the app's own callback addresses are accepted.
- Turning it off should stop new sign-ins through OneDrop right away.

## ERR-001: The agent sees the app's errors

- Errors should be recorded inside the sandbox in `/workspace/.onedrop/errors.log`, whatever the app's stack: server errors (5xx answers, with the page's text and the end of the dev server's log), errors in the preview's browser (uncaught exceptions, unhandled promise rejections, `console.error`, scripts or styles that fail to load), and the app not answering.
- A server error or the app not answering should also name the app's Docker Compose containers that keep restarting or stopped with an error (often its database), with the end of each one's log, and the agent should be told to fix those first.
- Browser errors should only be accepted from the preview, never from the published address.
- The agent should be told where the log is and to check it before it finishes and when the user says something is broken.
- User should see a bar over the preview when the page hits an error, with the error and a "Fix it" button that sends it to the agent (queued if the agent is busy), and be able to dismiss it.
- The messages sent for errors ("Fix it" and automatic) should read cleanly in the chat: the errors listed as plain lines, no markdown.
- After the agent finishes, the platform should load the app's home page and check for new errors from the preview; if there are any worth fixing, it should send them to the agent once, automatically. A run started by that automatic message shouldn't trigger another.
- When there's an OpenRouter key (the project owner's connection, else the platform's `OPENROUTER_API_KEY`), the platform should ask Jev which of the new errors are real problems in the app and send only those, leaving out noise (an error during a hot-reload rebuild or restart, a browser extension's, a missing favicon, a dev-only warning). If Jev judges them all noise, nothing should be sent. Without a key, or when Jev can't be reached or doesn't answer, every new error should be sent. The "Fix it" bar always sends the error the user clicked it for.
- User should be able to turn this automatic fixing on or off per project with an Autofix button in the chat's controls. It's on for new projects.
- Rebuilding a Laravel app's assets shouldn't break the preview while the build runs.

## TASK-001: Tasks that run in parallel

- User should be able to start a new task in a project; each task gets a fresh agent with its own chat, separate from the project's main chat.
- User should be able to message a task's agent while the main chat's agent, or other tasks' agents, are still working: they run at the same time in the project's sandbox, on the same files and preview.
- Messages sent to a task while its own agent is working should wait in that task's queue; stopping a task stops only that task's agent.
- User should see a project's open tasks under it in the sidebar, each showing when its agent is working, and a "+" to start a new task.
- User should be able to "Open" a project: the sidebar then shows just that project (Back, Main, Board, New task and its tasks by column) until they go back.
- With the sidebar collapsed to icons, user should be able to click a project's icon to open a menu beside it with Main, its tasks by column (each showing when its agent is working, waiting or has an unread reply) and New task, and pick one. A project without tasks opens its Main chat straight away. In an opened project, a Tasks icon opens the same menu of its tasks.
- User should be able to rename or delete a task; deleting a working task stops its agent first.

## TASK-002: Kanban board

- User should be able to see a project's tasks on a board with To do, In progress, Review and Done columns.
- User should be able to add a card to To do with a title (and optional notes) without starting an agent, then start it later; starting sends the card's title and notes to a fresh agent.
- A task should move to In progress when its agent starts, and to Review when the agent finishes a turn.
- User should be able to move a card to another column by dragging it or from its menu, and open a card to see its chat.

## TASK-003: Each task gets its own copy of the app

- A task's first message should make it its own copy of the app, by default a fresh clone of a branch when the project has a remote (TASK-005). A copy of Main's sandbox (or another task's) works whatever the app is built with: its files, dependencies and any databases kept in the sandbox, copied as they were at one instant so databases stay consistent, including databases run by the app's own Docker containers whose files belong to the container's user. Main keeps running while it's copied (its processes and containers pause for about a second). Copying needs no free room on Main's disk for a second copy of the app: it goes to storage compressed, a part at a time, so an app bigger than its disk's free space can still be copied. Docker images Main built itself come along too, so the copy's stack starts without building them again; images from a registry are downloaded there again.
- User should see the task's own preview, files, shell and tools on the task's page; changes there don't touch Main until they're applied.
- User should be warned in the task's chat when the app's settings point at a database or other data service outside the sandbox, which the copy still shares with Main. The app's own Compose services (`mongo`, `redis`, a name without a dot) run in the copy and aren't warned about, whatever the case of the setting's name.
- User should be able to apply a task's work to Main: it's merged with git, Main's agent is asked to do what the app needs (install dependencies, run migrations, restart) and to resolve any conflicts, the task moves to Done, and its copy is removed. A later message to the task makes a fresh copy from Main.
- User should be able to update a task from Main: Main's newer work is merged into the task's copy and the task's agent brings it up to date.
- After applying or updating, the agent should only be started when the merge needs it: conflicts, or changed dependencies, migrations, Docker/compose files, the dev script (`.onedrop/`), the toolchain's version or the build's config. A merge of plain code changes starts no agent: the running app picks the files up by itself. When git can't tell what changed, the agent runs. The agent checks the preview loads and runs only tests for what it changes, never whole test suites.
- User shouldn't be able to apply while the task's or Main's agent is working, or run more task copies at once than the project allows. There's no limit unless one is set: an admin can set one for every project in Settings → Sandboxes (it wins over `SANDBOX_MAX_TASK_COPIES`), and an organization's owners and admins can set one for its projects in its settings; the lower one applies. Leaving either empty clears it.
- User should see on the task's bar when its copy couldn't be made, and why (also in its chat, including when the job queue gave up on it), and be able to click Try again to make it again without running the agent. When a sandbox ran out of disk space, it says so in plain words and how to find what takes it, not the copying tool's error.
- Deleting a task, or its project, removes its copy.

## TASK-005: Start a task from a branch, Main or another task

- User should be able to pick where a new task's copy of the app starts, under "Start from" in the new task's chat: a branch of the project's remote, Main, or another task with a running copy.
- With a remote connected, a new task should start from the remote's default branch unless the user picks otherwise; without one, from Main. Board cards added without a message start the same way when they're started.
- A task started from a branch should be a copy of Main with that branch's latest code in place of Main's: Main's Docker images, data and ignored files (dependencies, settings) come along, its uncommitted changes and new files don't. A dependency folder (`node_modules`, `vendor`, `.venv`) whose lockfile differs from Main's is removed, so the app's start script (`.onedrop/dev`) installs it again. Without a running Main, it should be a fresh clone instead, and the app sets itself up. A GitHub App repository's copy fetches the branch itself; a token remote's is fetched on the platform.
- The task should work on the branch it picked, unless that's the repository's default branch (or `main`/`master`), or another open task already works on it: then it works on a new branch off it, `onedrop/task-<id>-<title>`. The picker marks a branch another open task works on and says the task will get its own branch; the task's chat says which branch it works on.
- A task started from Main or another task should copy that sandbox as TASK-003 describes, including its uncommitted changes and data.
- A task whose work was applied to Main makes its next copy from Main, which has the work.
- A branch gone from the remote, or a task to copy without a running copy, should fail the copy with the reason in the task's chat and bar.

## TASK-006: Check out a branch as a task, without a message

- User should be able to click "Check out <branch>" (or "Copy Main", "Copy <task>") under "Start from" in a new task's chat, without writing a message: the task opens, named after where it starts, in In progress, and its copy of the app is made; a branch's app sets itself up and starts (`.onedrop/dev`). No agent runs until the user sends a message.
- User should see the new task's own preview once its copy is made; until then the new task's workspace says the task gets its own copy, and never shows Main's app.
- Checking out should be refused, saying why, when the project already runs as many task copies as it may, or where tasks work in Main (no task copies).

## TASK-007: Each task has its own agent and model

- User should be able to choose a task's agent, model and reasoning level (or Auto) under its chat box; the choice applies to that task only, never to Main or the project's other tasks.
- A new task should start on the agent and model Main's chat uses, and the user should be able to change them under the new task's chat box before its first message or checkout.
- Changing Main's agent or model should leave existing tasks on theirs.
- Switching a task's agent should start a fresh conversation for that task only (its copy's files are kept), say so in the task's chat, and be refused while the task's agent is working.
- Choosing a model or agent on a task's page should keep the user on that task.
- Work sent to a task's agent without the user (new pull request commits, failing checks) should run on that task's agent and model.

## TASK-004: Switching tasks keeps the workspace view

- The page's URL should say what the workspace shows: its tab, the Tools section, and the open file (e.g. `?tab=tools&tool=database`), so a reload or a shared link opens the same view.
- User should be able to switch between Main and a project's tasks (from the sidebar or the board) and see the same tab and tool on each, e.g. the Database tool, on that chat's own copy of the app.
- On a task's page, everything in Source Control (staging, committing, discarding, undo, combining, checkpoints, diffs) should act on the task's copy, never Main's, and show the task's push or pull state. Push and Pull go through the task's pull request when it has one (GIT-014); otherwise Push sends the copy's committed work to its branch on the remote and Pull fast-forwards from it, like Main's. A copy still on the branch it started on (`task-<id>`) takes the readable name Open pull request uses (`onedrop/task-<id>-<title>`) on its first push; one the user switched to another branch keeps that name. A task should never push to the repository's default branch (or `main`/`master`), and Open pull request reuses the branch already pushed.

## INSTALL-001: One-line install on your own computer

- User should be able to install OneDrop with one command (`curl -fsSL https://onedrop.io/install | sh`) on macOS or Linux, with Docker as the only requirement.
- User should be able to fetch the script from the short URL, which redirects to `install.sh` on GitHub's `main`, or straight from GitHub (`https://raw.githubusercontent.com/onedrop-io/onedrop/main/install.sh`).
- User should be told how to get Docker when it's missing, and the installer should start Docker Desktop on macOS when it's installed but not running.
- User should get a `drop` command to start, stop, update, see logs of, open, and uninstall OneDrop. Running the installer again updates it and keeps all data.
- OneDrop should run as a single container (`ghcr.io/onedrop-io/onedrop`) with SQLite, keeping its data in the `drop-data` Docker volume; projects run in sibling sandbox containers (`ghcr.io/onedrop-io/onedrop-sandbox`) on the `drop` Docker network.
- User should land on the sign-up page when the install finishes; the first person to sign up on a new install becomes its admin.
- User should find the install command on the home page, at the top of the README, and in the docs (introduction and install pages).
- Both images should be built for amd64 and arm64 and published by GitHub Actions whenever `main` passes its tests.

## INSTALL-002: One-line install on a server

- User should be able to install OneDrop on a Linux server with the same command, served over HTTPS at a domain: `--domain onedrop.example.com`, or `--domain auto` for a free `<ip>.sslip.io` address that needs no DNS. Run over SSH, the installer should offer the sslip.io address itself.
- OneDrop should get its certificates on its own (Let's Encrypt), and serve each project's preview and shell at `preview-<id>.<domain>` / `shell-<id>.<domain>` only to signed-in people allowed to see that project, the same way as the server install (GW-001). Sandbox ports should never be reachable from outside.
- User should be told which ports to open (80 and 443) and that DNS for the domain and `*.<domain>` must point at the server.
- The first account on a server install should only be creatable through the one-time setup link the installer prints, so a stranger who finds the server first can't make themselves admin. After the first account exists, sign-up works as usual.
- Running the installer again keeps the domain; `--domain` changes it and `--local` goes back to localhost only.

## USAGE-001: AI usage

- The platform should record the tokens and estimated cost of every agent run, per model, from Claude Code's result, OpenCode's steps and Codex's turns, charged to the project's owner (whose AI connection ran it).
- User should be able to open Usage from their account menu and see, for the past 24 hours, 7, 30 or 90 days (30 by default): the total estimated cost, how many agent sessions it came from, and each agent's (OpenCode, Claude Code, Codex) share of cost and tokens.
- User should see a chart of cost (or tokens) over the period, one line per agent, and be able to switch the page between Cost and Tokens.
- User should see totals: processed tokens, cached input, uncached input, output, and the share of input served from the cache.
- User should see a breakdown by model, by project, or by day, with each row's cost, share and tokens.
- User should only see usage their own AI connections (or their organization's AI credits) paid for.
- The platform should record what paid for each run: AI credits, the user's Claude or ChatGPT plan, their API key, or their own Ollama server.
- User should see cost as money spent: runs on AI credits and API keys, at API prices. Runs on a Claude or ChatGPT plan should say "Included" (with what they'd have cost at API prices, in small type) and count nothing toward the total or the chart; runs on their own server should say "Free". Each model in the breakdown should say what paid for it.

## USAGE-002: Sandbox time

- The platform should estimate how long each sandbox ran, task copies included, from what it sees of it: a person's open workspace, visits through the gateway, the agent's events and network traffic. A stretch of use counts until the last activity plus the time its provider waits before pausing an idle sandbox (a minute on Docker and Runtime, `E2B_IDLE_SECONDS` on E2B, a few seconds on Blaxel).
- Sandboxes on a person's own computer (DESK-010) should not be counted.
- A person's computer (CMP-001) and Shell (DRIVE-006) should be counted like projects, shown as "Computer" and "Shell".
- Each stretch should be charged to the project's owner and organization, so a deleted project's or task's time still counts.
- User should see, on the Usage page, about how many hours their projects' sandboxes ran in the chosen period, labelled as an estimate, with each project's hours and share.
- Organization owners and admins should see the same for every project in the organization on its Usage page.

## PUB-002: Publish to the server's own domain

- On a server install (INSTALL-002), user should be able to choose where to publish in the Publish panel: Your domain or Tailscale. The domain is the default; on a laptop only Tailscale is offered.
- Published to the domain, the project should get https://<name>-<id>.<domain>, with its own certificate. A project whose name reads like a preview address (e.g. "Preview") gets an `app-` prefix so it never takes over a preview.
- Public should let anyone open it without signing in; Private should let anyone in the project's organization open it (not only the project's people, and without having set up an AI). Someone who isn't signed in should be sent to sign in and then back to the page they asked for.
- User should see where it's published and who can open it (in the Publish panel, Tools → Publishing, and Developer tools).

## TASK-008: A task's copy is a fork where the provider can

- Where Main's sandbox provider can copy a whole sandbox (E2B, local Docker), a task's copy of Main (or of another task) should be a fork of that sandbox instead of TASK-003's copy through storage: on E2B a running copy with its memory, the app's containers and databases still running, in under a minute however large the app; on Docker a copy of its files and its own Docker's data, taken while Main is frozen, that starts afresh.
- The fork should get its own settings (its addresses, Drive, preview and shell ports), and nothing that ran for Main should carry on in it: Main's agent runs, Drive sync, file watcher, desktop tunnel and Shell sessions stop, so nothing reaches Main's chat or files from the copy. Then the task's branch is checked out and the app restarts.
- A copy made on another provider than Main's, or on a computer (WT-006, WT-007), should be copied as TASK-003 describes.
- A fork the provider couldn't make should be copied the long way instead, without failing the task; anything that fails after the fork fails the copy as TASK-003 describes, and removes the fork.
- A task's copy on Docker should be updated and removed like any other: it counts as made from Main's image, and its own image goes with it.

- Moving a published project to the other target should take it down from the first. Unpublishing, or a failed publish, should stop it being served on the domain.
- With the Cloudflare preview gateway (GW-002, e.g. on Laravel Cloud), the Worker serves published apps the same way: public ones without a cookie (its answer shared for a minute), private ones by passing the sign-in redirect on. Names under the domain that only look like a published app still reach their own origin.

## PUB-003: Abuse check before going public (hosted install)

- On the hosted install (`APP_MULTI_TENANT=true`) with a platform OpenRouter key, OneDrop should ask Jev whether a project looks like abuse (phishing or impersonating a real brand or login page, a scam or malware, or something else clearly harmful) before it's published as Public, and after it's shared.
- Jev should see the project's name, its first and latest prompts, and the app's home page as a browser renders it: title, visible text, form fields and where its forms send. Each is cut short, and the check always uses the platform's key, never the owner's.
- User should see a public publish go live as normal when it looks fine; the check runs while the panel says Publishing….
- When it looks 80% likely or more to be abuse, user should see "Waiting for a review" in the Publish panel, with a plain explanation that a person will look at it and it goes live once approved; the app should not be served publicly meanwhile.
- A held project's share page (and its card, screenshot and Remix) should be a 404 until approved, and the Share panel should say it's waiting for a review.
- Publishing publicly again while held should stay held without asking Jev again.
- A project that's live as Public or shared should be checked again after the agent's next turns, at most once a day; one that's flagged then is taken offline for review the same way.
- If Jev fails or times out, or the page can't be read, the app should be published as normal (the page is just left out when it can't be read) and the error reported.
- Publishing privately, a self-hosted install, and an install without a platform key should never be checked.

## HOST-001: Deploy a project to hosting

- When an admin turned on Fly.io, Cloudflare or Vercel (ADMIN-007), or the project's organization connected its own account (HOST-003), user should be able to choose Hosting in the Publish panel, beside Your domain and Tailscale, and the project remembers it. Without either, Hosting isn't offered.
- Hosted apps should be public for now (anyone with the URL); publishing privately is for Your domain and Tailscale.
- Deploying should read the app's `.onedrop/host.json` in the sandbox, run its `.onedrop/build`, and pack it there. A front end (`"static"` in host.json) should be served from a Cloudflare Worker at a workers.dev address, with unknown paths getting its index.html. An app with a server should run on a Fly.io machine at https://<app>.fly.dev: the sandbox's own image plus the project's files, started with `.onedrop/start` (or `.onedrop/dev`) behind the sandbox's proxy, as in the preview.
- The sandbox should only get signed links to upload the release; provider keys never reach it. Releases wait on the snapshot disk when it's S3-compatible, otherwise in an R2 bucket made once in the Cloudflare account (with a key for that bucket only); with neither, the Publish panel says so.
- User should see what the deploy is doing in the Publish panel (reading the app, building, setting up services, building the image, starting the app) and its log, with the builder's log when the install can be reached.
- The Publish panel should stay short (status, where, who, what changed, the latest deploy, and a link to Manage hosting) and scroll when the window is too short; the rest of hosting (earlier deploys, updating automatically, machine size, what the app has, Move to Postgres, deleting its data) is in Tools → Publishing, with the latest deploy's log open.
- The deploy log should be colored like the Services logs (failures red, going live green), open scrolled to its newest lines, and its addresses should open in a new tab.
- A hosted app should keep running when its sandbox is suspended, stopped, updated or recreated; its sandbox can sleep meanwhile. When nobody visits it, its machine (and a Neon database) should sleep and cost almost nothing, and the next visit should wake it.
- Deploying again (Republish) should ship the sandbox's latest code only; the hosted app's data stays where it is, and its address stays the same.
- A Vite app with no `.onedrop/host.json` (a build script, an index.html, nothing that runs a server) should be deployed as a front end, built with its own build script, and the deploy log should say so.
- An app packed in a sandbox with another CPU (e.g. arm64 Docker on a Mac) should still run on Fly.io: its packages are installed again for the hosted machine from its lockfile.
- A deploy whose app never answers should put the last good version back and say it failed; a deploy that fails earlier leaves the running version alone.
- A deploy whose app keeps stopping as it starts should fail within about a minute, not after the full wait, with the app's last output in the deploy log.
- Unpublishing, or moving to another target, should stop the hosted app (its machine, or its site); its data is kept until the user deletes it (HOST-002).

## HOST-002: Databases and files for hosted apps

- On a deploy, OneDrop should make what the app is missing at the admin's (or the organization's) providers: a Neon Postgres for `"postgres"` in host.json, an Upstash Redis for `"redis"`, an R2 bucket with a key for that bucket only for `"s3"`, and a Fly volume when the app keeps data on disk (`.onedrop/data`, `database/database.sqlite`, the `"data"` paths, or App Storage).
- The hosted app should get each service's address under the names it reads in the sandbox (`DATABASE_URL`, plus `DB_CONNECTION`/`DB_URL` for Laravel; `REDIS_URL`; the `AWS_*` settings), and the volume's data in place at the same paths.
- On the first deploy that makes the volume or the Postgres, the sandbox's data should be copied into them once (its data paths and App Storage onto the volume, its local Postgres into Neon); later deploys never copy it again. Redis isn't copied.
- User should see what the project has at hosting providers in Tools → Publishing: each service, its provider, and whether it's in the organization's own account.
- Once the project isn't published to Hosting, user should be able to delete all of it (databases and files included) after confirming. Deleting the project deletes it too.
- Provider keys should never be put in a sandbox or a hosted app; only each service's own connection details (a bucket key that only works for its bucket) reach the hosted app.

## HOST-003: Use your own hosting accounts

- Organization owners and admins should be able to connect the organization's own account for each hosting provider (Fly.io, Cloudflare, Neon, Upstash, Vercel) in Settings → Organization → Hosting accounts, with its keys stored encrypted and never shown again (blank keeps the saved key).

## PUB-004: The agent points deploy questions at OneDrop's publishing

- User should get an answer built on what OneDrop offers this project when they ask the agent how to deploy, host, launch or share the app, give it a domain, or put it on a particular host: the Publish button's targets (Your domain, Hosting, Tailscale), Share, custom domains in Tools → Domains, Hosting's platforms (Fly.io & Cloudflare, Vercel) and the organization's own hosting accounts.
- The agent should only offer what this install and organization have: which targets are on offer and why one can't be used now, whether Hosting is set up, its platforms, and for each hosting provider whether it uses the organization's own account, OneDrop's, or none. It gets this each run, without any keys or account details.
- When Hosting isn't set up, the agent should say who can set it up (an admin in Admin → Hosting, or an organization owner or admin in Settings → Organization → Hosting accounts) and offer Your domain or Tailscale meanwhile.
- When the user asks for a host OneDrop doesn't deploy to (AWS, Heroku, a VPS…), the agent should say so and offer what covers the reason; only if they still want it, it prepares the app for their own pipeline.
- The agent should never deploy with a provider's CLI, sign in to one, or ask the user for a provider token to deploy.

- When the organization connected its own account for a provider, new things for its apps should be made there and billed to it by the provider; otherwise they use the install's account (ADMIN-007), if it's turned on. Things already made stay in the account they were made in.
- User should see for each provider whether it's connected, uses OneDrop's account, or isn't set up, and how many things of its apps are in its own account.
- User should see each provider's logo beside its name, here and in Admin → Hosting.
- Disconnecting an account should never delete anything in it, and isn't allowed while its apps still have something there (delete their hosted data first).

## PUB-005: Published apps run as they would in production, never on the dev server

- Visitors to a published app (on the domain or Tailscale, Public or Private) should get a production copy of it, never the project's dev server: a dev server (Vite's, say) can be made to run commands, and published apps are found by scanners within days.
- A front end (a plain Vite app, or `static` in `.onedrop/host.json`) should be served from its production build: `.onedrop/build`, or its `build` script, then the built folder's files, with unknown paths falling back to `index.html`.
- An app with a server should be started with `.onedrop/start` on a port of its own, beside the preview's dev server, against the same database and services. Its output goes to `/tmp/onedrop-published.log`.
- An app run with Docker Compose should be served as the preview runs it: its stack can't be started twice.
- A plain HTML site (an `index.html`, nothing to build or start) should be served from its files, never the ones whose names start with a dot (`.env`, `.git`).
- The preview should keep showing the dev server, with hot reload, as before.
- After each agent turn that changed the project, the published copy should be built or restarted again by itself, so it stays a few seconds behind the preview. The first visitor after the sandbox wakes sees "The app is starting" while it's built or started.
- An app with a server and no `.onedrop/start` should not be served: publishing asks the agent to write one (and `.onedrop/build` if it needs one), and the Publish panel says it's waiting for the agent to get the app ready to publish. Publishing carries on by itself once the start script is there. Visitors meanwhile see a page saying the app isn't ready to publish yet.
- A pull request's preview link and a worktree's address are previews, not published apps: they keep the dev server.

## HOST-004: See what the hosted app is missing

- After each agent turn, user should see whether the sandbox has changes the hosted app doesn't: a dot on the Publish button, and in the panel how many changes there are since the live deploy with their commit messages (the latest few).
- The Publish panel's button should say Update while there are changes, and updating should clear them once the new deploy is live.
- A project that isn't published to Hosting should show no changes.

## HOST-005: Roll back a hosted app

- User should see the recent deploys of a hosted app with a server in Tools → Publishing, the live one marked, and be able to put an earlier one back after confirming.
- Rolling back should start the app on that deploy's image without building again, keep the app's data as it is now, and show in the deploy log which deploy it put back.
- Only this project's own earlier live deploys of an app with a server on Fly.io, or any of its deploys on its current Vercel project, can be put back (a front end on Cloudflare has no images to go back to). On Vercel, putting one back makes that Vercel deployment live again.

## HOST-006: Update the hosted app automatically

- User should be able to turn on "Update automatically" for a hosted project in Tools → Publishing; it's off by default.
- With it on, about a minute after a turn ends the hosted app should update by itself when the agent finished (not waiting on the user, not working again, no newer message), the preview showed no new errors since the turn, no deploy is running, and the sandbox has changes the hosted app doesn't.
- Otherwise nothing should happen until the next turn.

## HOST-007: The hosted app's database

- On a project published to Hosting, user should be able to switch Tools → Database between the sandbox's database and the hosted app's live one ("Hosted (live)"), with a note that it's the visitors' real data.
- The hosted app's database should be browsed, edited and queried the same way, on its own machine (woken first if it's asleep, and whether or not the sandbox is running), as the app's own user so the files stay the app's, and with the database it was given (`DATABASE_URL`) listed first rather than the sandbox's local servers.
- Saving edits to the hosted database, or running SQL that may change it, should ask first.
- User should be able to download a consistent copy of a SQLite database, from the sandbox or the hosted app, as a file to open in other tools; the copy is offered through a short-lived link and deleted an hour later.
- No provider key reaches the browser, the sandbox or the database tool; a project not published to Hosting has no hosted database.

## HOST-008: Continuous SQLite backups

- A hosted app with SQLite databases in its data (found in its data paths when it's packed) should back them up continuously, about every second, to its own R2 bucket with a key for that bucket only, when the app's Cloudflare account is set up.
- On a new, empty volume, its databases should come back from their backups before anything else, and the sandbox's first-deploy copy should only fill in what's missing; the restored files stay the app's.
- User should see the backups in Tools → Publishing's list of what the app has, and they're deleted with the rest of its hosted data.
- Without a Cloudflare account the deploy should still go live, and its log should say the databases rely on the volume's daily snapshots.

## HOST-009: Move to Postgres

- User should see a hosted app's SQLite database in Tools → Publishing with Move to Postgres, while the app keeps its data in SQLite on a volume and has no Postgres yet.
- Moving should ask first, then ask the agent to switch the app over (portable SQL, a `.onedrop/migrate` that makes its tables, `"postgres"` in host.json, the sandbox staying on SQLite), and the panel should say a move is waiting for the next update.
- Until the app uses Postgres, deploys should carry on with SQLite and the move keeps waiting.
- The next deploy should make a Neon database and, on the hosted machine before the app starts, make the tables with `.onedrop/migrate` and copy every row of the hosted SQLite data into them in one transaction (values converted to each column's type, id sequences carrying on), once. The sandbox's own Postgres is never copied in a move, and the SQLite file stays on the volume.
- If the tables don't match the SQLite ones, or the copy fails, nothing should be copied, the deploy should fail with why, and the SQLite version should go back, without Postgres in its environment; the next update tries again.

## HOST-010: Machine size

- User should be able to choose a hosted app's machine size in Tools → Publishing: Small (1 shared CPU, the install's memory, 1 GB by default), Medium (2 shared CPUs, 2 GB), Large (2 dedicated CPUs, 4 GB) or Extra large (4 dedicated CPUs, 8 GB).
- Changing it on a hosted app with a server should ask first, then restart the live version on the new size within seconds, without building again; chosen before the app is hosted, the first deploy uses it.
- The panel should say that larger machines wake a little slower after sleeping.

## HOST-011: Host on Vercel

- When Vercel is set up (by an admin, or the organization's own account), user should be able to choose where to host in the Publish panel under Hosting: Fly.io & Cloudflare, or Vercel; the project remembers it. Without a choice it's Fly.io & Cloudflare when they're set up, and Vercel when the organization connected only its own Vercel account (or Vercel is all there is).
- On Vercel, a front end should be served from a Vercel project at its vercel.app address, public, with unknown paths getting its index.html.
- On Vercel, a Node app with a server on a framework Vercel builds (Next.js, Nuxt, SvelteKit, Astro, React Router, Remix, TanStack Start, Nitro, NestJS, Hono, Express, Fastify, Koa, H3, Elysia, or a plain `server.js`) should be built and run by Vercel from its source, with its Postgres, Redis and S3 on Neon, Upstash and R2 and their addresses as the project's production environment variables. The first deploy that makes its Postgres copies the sandbox's into it.
- An app that keeps data on disk (SQLite, data paths in host.json, App Storage), or isn't such a Node app, should go to Fly.io instead, with the reason in the deploy log; with no Fly.io either, the deploy fails and says why.
- User should see the deploy send only the files Vercel doesn't have yet, wait for Vercel's build, and on a failed build show the end of Vercel's build log, leaving the live version alone.
- Moving a hosted app between Vercel and Fly.io/Cloudflare should stop the old copy once the new one is live, keeping its data.
- Unpublishing should delete the app's Vercel project; its data stays. Machine size and the hosted database (HOST-007, HOST-010) are for apps on Fly.io only.
- Vercel's key should never reach the sandbox; Vercel doesn't need release storage, since OneDrop copies the packed app out of the sandbox itself.

## HOST-012: The app is checked before it's deployed

- Before anything is made or built for an app with a server on Fly.io, the deploy should start it in the sandbox the way it's hosted (`.onedrop/start`, or `.onedrop/dev`, with `ONEDROP_HOSTED=1` on a spare `$PORT`), wait up to two minutes for it to answer, and stop it again; the deploy log should say how long it took.
- An app that stops as it starts, or doesn't answer on `$PORT`, should fail the deploy at once, with why and its last output in the deploy log, nothing made at the providers, and the live version left alone.
- An app whose start runs a Docker Compose stack should not be checked (the log says so), since that would take over the preview's containers.
- When a released app never answers, the deploy log should show its last output, read from its machine.
- When a deploy to Hosting failed, user should be able to press Fix with agent in the Publish panel, which sends the agent the error and the end of the deploy log, asking it to fix it, check it with `hosting check`, and say when it's ready to publish again.
- The agent should be able to run the same check itself (`/opt/onedrop/hosting check`).

## DOM-001: Connect your own domain

- User should be able to add a domain they own (e.g. `example.com` or `app.example.com`) to a project in Tools → Domains, and remove it.
- User should see the DNS records to add for each domain, each with a button to copy it. Which records depends on where the project is published: on Your domain, a CNAME to the server's domain (an A/AAAA record for a root domain); on Laravel Cloud, a CNAME to the install's custom-domain target (CNAME flattening or ALIAS for a root domain); on Hosting with a server, a CNAME to the app's fly.dev address (A/AAAA for a root domain); on Vercel, the CNAME (or A record for a root domain) Vercel recommends; on Hosting as a front end on Cloudflare, none, since Cloudflare adds the record when the domain's DNS is in the same Cloudflare account.
- User should see each domain's status: Waiting for DNS (with what's wrong, e.g. which address it points at now), Active, or Not connected (the project isn't published somewhere that can use it, with why).
- OneDrop should check a waiting domain by itself (often for the first 10 minutes, then less often for two days), and the user should be able to check again now.
- Once the DNS is right, the domain should get its own HTTPS certificate automatically and serve the published app.
- A domain should only belong to one project on the install; adding one that's taken, the app builder's own domain, a name under the server's domain, or something that isn't a domain name should explain why.
- Tailscale can't use a custom domain: the panel should say to publish to Your domain or Hosting.

## DOM-002: A primary domain

- The first domain added should be the primary; the user should be able to make another one primary.
- Once the primary domain is active, it should be the project's URL everywhere OneDrop shows it (Publish menu, Tools → Publishing, share page, sign-in callbacks).
- Published to Your domain, the project's own address (`<name>-<id>.<domain>`) and the other domains should redirect to the primary, keeping the path. On Hosting every domain serves the app, and the fly.dev or workers.dev address keeps working.
- Removing the primary domain should make the next active one primary, or go back to the project's own address.

## DOM-003: Private apps on a custom domain

- A project published privately to Your domain should ask visitors to its custom domain to sign in to OneDrop, then bring them back to the page they asked for, the same as on its own address (PUB-002).
- Hosted apps stay public (HOST-001), on any domain.

## DOM-004: Domains follow the project

- Moving the project to another target should move its domains there (new DNS records shown, checked again); unpublishing should keep them for the next publish.
- Deleting a project should remove its domains from Fly.io and Cloudflare.

## ADMIN-001: Name and logo

- Admin should be able to change the app's name from Settings → General, and see it in the header, sign-in pages, browser tab title and emails. (The sidebar shows the organization's name, ORG-002.)
- Admin should be able to upload a logo (PNG, JPEG, WebP or SVG, up to 1 MB) that replaces the OneDrop mark in the header, sign-in pages and browser tab, and in the sidebar of a self-hosted install whose organization has no logo of its own, and remove it to go back to the OneDrop mark.
- Non-admins should not be able to see or change these settings.

## ADMIN-002: Sandbox providers

- Admin should see every sandbox provider (Docker, Blaxel, Runtime Cloud) in Settings → Sandboxes as a list, each with an on/off switch and how many sandboxes it holds, next to a details pane for the selected one.
- Admin should be able to put the providers in order by dragging them (or with the arrow keys on a provider's handle); new projects run on the first provider that is turned on and has the settings it needs, marked Active. Existing projects move to it right away, their files kept (SBX-005), and the toast says how many are moving.
- Admin should see the moves under way (project, from and to, what each is doing), ones that failed with why and a Try again button, and files recovered from a provider that had stopped answering, with a Restore button (SBX-013).
- Admin should be able to change a provider's settings in the details pane (image, CPU and memory, how long Docker sandboxes stay frozen before they're stopped, region, and its API key); keys are stored encrypted and never shown again, and leaving a key blank keeps the saved one.
- Admin should see what a turned-on provider still needs (an API key, and a workspace for Blaxel) before new projects can run on it.
- Admin should not be able to turn off the last provider that is on and set up.
- Settings saved here should win over the ones in `.env`, and running queue workers should pick them up without a restart by hand.

## ADMIN-003: Server monitoring

- Admin should see the server's CPU use, memory used of total, disk space used of total, block I/O read and written, and network traffic in and out, in Settings → Monitoring, each as a current value and a chart over the past hour, day or week.
- The server should record a sample every minute (kept for a week; not on Laravel Cloud, which has no server of ours to sample); charts should show I/O and network as rates, and totals since the server started.
- Admin should see Docker's disk usage (images, containers, volumes and build cache: size and reclaimable), loaded on its own so the rest of the page doesn't wait for it.
- Admin should see how many projects, users and sandboxes (running and by provider) the install has.
- Metrics the server can't report (e.g. CPU and memory on macOS, Docker when it isn't installed) should say so instead of showing zero.

## ADMIN-004: Server domain and HTTPS

- Admin should see the address the app is served at, and whether it has HTTPS, in Settings → Server.
- On a server install (`infra/server/bootstrap.sh`), admin should be able to change the domain, the email Let's Encrypt sends certificate notices to, and the certificate authority (Let's Encrypt, or OneDrop's own for a LAN without public DNS); the server applies it in the background and everyone logs in again at the new address.
- Admin should be told that DNS for the domain and `*.<domain>` must point at the server first, and see which change is pending until it's applied.
- On other installs (a laptop, the one-line container install, AWS), admin should see how that install sets its address instead of a form.

## ADMIN-005: Database backups

- Admin should be able to back up the app's database (SQLite or Postgres) on a schedule to this server's disk or to S3-compatible storage (bucket, region, endpoint, keys, and a folder prefix), from Settings → Backups.
- Admin should be able to turn scheduled backups on and off, set the schedule (a cron expression, daily at midnight by default) and how many backups to keep (older ones are deleted after each backup).
- Admin should be able to run a backup now, see the list of backups (newest first, with size and date), download one, and delete one.
- Admin should see when the last backup ran and whether it failed, with the error.
- Admin should be able to restore a backup after typing the file's name to confirm; the current database is backed up first, and a restore replaces all of the app's data.

## ADMIN-006: Review held apps (hosted install)

- Platform admins should see apps the abuse check held (PUB-003) under Settings → Admin → Reviews, on the hosted install: the project, its owner (linking to their user page) and organization, what triggered the check, how likely each kind of abuse looked, and what Jev saw (prompts, page title, text, fields, form targets).
- Admin should be able to approve a held app: a held publish goes live, the share page comes back, and the approval stands until the owner sends the agent another message.
- Admin should be able to take an app down after confirming: its public app goes offline (the Publish panel says it was taken down after a review) and its share page is deleted.
- User should not be able to publish a taken-down app publicly or share it again until an admin approves it; publishing privately still works.
- Admin should see the latest decisions (who approved or took down what, and when), and be able to approve a taken-down app from there.
- Non-admins should not be able to see the reviews or decide them.

## ADMIN-007: Hosting providers

- Admin should see Settings → Hosting listing each hosting provider (Fly.io, Cloudflare, Neon, Upstash, Vercel) with what it's used for (apps with a server and data volumes; front ends and S3 file storage; Postgres; Redis; front ends and Node apps), an on/off switch, and how many things are in its account, next to a details pane for the selected one. There's one provider per role, so no ordering.
- Admin should be able to change a provider's settings in the details pane (API keys, account or organization IDs, region; for Fly.io also the base image, memory and volume size); keys are stored encrypted and never shown again, and leaving a key blank keeps the saved one.
- Admin should see what a turned-on provider still needs before apps can be hosted on it.
- Settings saved here should win over the ones in `.env`, and running queue workers should pick them up without a restart.
- Non-admins should not be able to see or change these settings.

## ADMIN-008: Session recording (hosted install)

- The hosted install should record browser sessions with LogRocket when `LOGROCKET_APP_ID` is set and `APP_ENV` is `production`, and tie each recording to the signed-in user (id, name, email).
- Installs without `LOGROCKET_APP_ID` (every self-hosted install, and the published images), and local, testing and staging environments even with it set, should never load LogRocket or send it anything.
- Recordings should not contain what people type into fields, or the bodies of requests and responses, or auth headers.
- With `LOGROCKET_PROXY_URL` set, LogRocket's script and uploads should go through that address on our own domain (the `edge.onedrop.io` Worker), so ad blockers that block LogRocket's domains don't stop recordings.

## ADMIN-009: Error reporting (hosted install)

- The hosted install should report server errors and logs to Sentry when `SENTRY_LARAVEL_DSN` is set, and browser errors and page-load traces when `SENTRY_FRONTEND_DSN` is set.
- Installs without those DSNs (every self-hosted install, and the published images) should never send Sentry anything, and browsers should never download Sentry's library.
- Reports should carry the signed-in user's id only, never their name, email, cookies or request bodies.
- Production browser errors should show readable stack traces: the hosted build uploads its source maps to Sentry and doesn't publish them.

## ADMIN-010: Work carries on through a deploy

- User should never see work fail because the app was deployed or a queue worker restarted while it ran (a task's copy, importing a repository, a backup, updating a sandbox, opening a pull request…): it starts again by itself once a worker picks it up, and finishes.
- User should see nothing extra in the chat when work starts again: no second "Copying the app…" step, no second pull request or comment.
- Work that fails on an error still fails at once and says why, as before; it isn't tried again because of this.
- Work interrupted ten times in a row is given up on and says so.
- A sandbox's disk shouldn't fill up with what stopped or failed work left behind (a snapshot's packed files, a copy's parts): it's removed when the work fails, and anything left over from hours ago is removed before new work starts.

## SKILL-001: Agent Skills in Tools

- User should see an Agent Skills section under Tools listing the skills they can use in this project: their own, the ones others shared, and the project's own skills.
- User should be able to filter the list by All, Enabled (on in this project), Created by you, Shared with you, and Project skills, and switch between a grid and a list (remembered).
- User should be able to turn each of their own or shared skills on or off for this project; the agent uses the change on its next run, and the sandbox doesn't need to be running to switch.
- User should be able to open a skill to read its instructions and see its other files.
- User should be able to edit and delete their own skills (deleting asks first and turns it off everywhere); an admin can edit and delete anyone's.
- User should be able to share a skill with everyone in the organization, or stop sharing it (which turns it off in other people's projects). Others can turn a shared skill on in their projects but can't change it.
- Two skills with the same name can't both be on in one project; a project skill wins over one of the user's skills with the same name, and the list says so.
- User should see "No skills yet" when there are none, and a link to learn more about skills.

## SKILL-002: Add a skill

- User should be able to add a skill from the Add menu by writing one (name, description and instructions), importing one from a GitHub link (a skill folder, a SKILL.md, or a repository with one skill), or uploading a SKILL.md or a .zip of a skill folder. It's added to their skills and turned on in this project.
- User should be able to describe a skill and click "Create with agent", which asks the agent in the chat (queued if it's working) to write it as a project skill, following a platform guide.
- Names should be lowercase letters, digits and single hyphens, up to 64 characters, and not one the user already has; descriptions are required, up to 1024 characters. Imported and uploaded skills keep their files and SKILL.md as they are.
- Imports from GitHub use the user's GitHub sign-in when they have one, so private repositories work; a link to a folder with several skills should say to pick one.
- User should see a clear message when a link, file or skill isn't valid, or is too big (over 50 files or 1 MB).

## SKILL-003: Project skills

- User should see the skills in the project's repository (`.agents/skills`, `.claude/skills`, `.opencode/skills`) under Project skills, when the sandbox is running.
- User should be able to open a project skill to read it, and save a copy to their own skills (to share it or use it in other projects).

## SKILL-004: The agent uses the skills

- Before each run, the project's skills that are on should be put where the project's agent (OpenCode, Claude Code or Codex) looks for them, outside the project's files, so they never end up in its repository.
- Every agent should see every project skill, whichever of the three folders it's in.
- Skills the user turned off or deleted should be gone from the sandbox on the next run; skills the user put in the sandbox by hand stay.
- A problem putting skills in place should never stop the run.

## REQ-001: Requirements tab

- User should be able to open a Requirements tab from the "+" menu, next to Console and Shell.
- User should see there what they've asked the app to do, grouped by area, as "User should be able to…" items with IDs, plus the decisions made along the way with their date and reason.
- User should see the tab update after the agent works.
- User should see a short explanation when there are no requirements yet, and a notice when the sandbox isn't running.
- The agent keeps them in `.onedrop/REQ.md`, so an app's own `REQ.md` or `SPEC.md` is never overwritten.

## REQ-002: Turn requirements tracking on or off

- Requirements tracking should be off for every project, existing ones included, until the user turns it on.
- While it's on, the agent (OpenCode, Claude Code or Codex) should record each change the user asks for and each decision (including ones stated in passing), before finishing its turn, and check new requests against earlier decisions, starting with the turn that first builds the app, whatever its stack.
- User should be able to turn it on or off from the Requirements tab or Tools → Agent Skills; the agent follows it from its next run. Turning it off keeps the file, and also stops the agent writing tests for them (TEST-002).

## REQ-003: Confirm changes to earlier decisions

- While requirements tracking is on (REQ-002) and `.onedrop/REQ.md` has decisions, the platform should ask Jev, before a chat message is sent, which decision (if any) it would undo or change.
- When Jev is at least 80% sure one does, the run shouldn't start; user should see "This changes an earlier decision: <decision>. Go ahead?" above the chat box.
- User should be able to click Go ahead, which sends the message and tells the agent the change is intended, so it rewrites that decision with the new date and reason.
- User should be able to click Cancel, which leaves the message in the box to edit.
- Without decisions, with tracking off, or without Jev, the message should be sent as before.

## TEST-001: Tests tab

- User should be able to open a Tests tab from the "+" menu, listing the app's browser tests (Playwright, in `tests/e2e`) grouped by the requirement each checks, with its name, then the tests not linked to one.
- User should see each test's latest result (passed, failed, not run yet) and how long it took, and a count of passed, failed and not run.
- User should be able to run all the tests, one requirement's tests, or a single test; the tab shows they're running and updates when they finish. Only one run goes at a time.
- User should be able to pick a test to watch the video of its last run, read why it failed, and download its Playwright trace.
- User should see a short explanation when there are no tests yet, the reason when the tests can't be listed or started (e.g. a syntax error, or Playwright missing), and a notice when the sandbox isn't running.

## SKILL-005: Browse skills.sh

- User should be able to pick "Browse skills.sh" from the Add menu and search the public skills directory at skills.sh as they type (from two characters).
- User should see each result's name, the GitHub repository it comes from, and how many times it's been installed, most relevant first.
- User should be able to open a result to read its description and instructions and see its other files before adding it, with a link to its page on skills.sh.
- User should be able to add a result with one click. It's added to their skills and turned on in this project, like an imported skill, and remembers where it came from.
- Results the user already has (same name) should say so instead of offering Add.
- User should see a clear message when skills.sh can't be reached, a search finds nothing, or a skill isn't valid or is too big (over 50 files or 1 MB).

- Recordings stay in the sandbox and are never committed; only the latest run of each test is kept.

## TEST-002: The agent writes and runs tests for each requirement

- While requirements tracking is on (REQ-002), the agent should write a Playwright test for each "User should be able to…" a browser can check, titled with it and tagged with its requirement's ID (`@REQ-001`), and update or remove them when the requirement changes.
- The agent should run the tests of the requirements it touched before finishing its turn, fix what fails (never deleting or skipping a test to make it pass), and say in one line if one still fails.
- The agent should treat tests as part of every turn that changes what the app does, however small and on every stack (a plain Vite or static page too), including the turn that first builds the app, and add tests for any requirement that has none yet (e.g. ones written before tests existed).
- User should see in the Tests tab which requirements have no tests yet, and be able to click "Write them with agent" to ask the agent in the chat (queued if it's working) to write and run them.
- Every agent (OpenCode, Claude Code or Codex) and every stack should use the same setup: `@playwright/test` as a dev dependency, run by the platform's own config against the preview's dev server, one test at a time, with the sandbox's Chromium.

## TEST-003: Requirements show their tests

- User should see next to each requirement in the Requirements tab whether its tests pass, fail or haven't run.
- User should be able to click that to open the Tests tab on that requirement's tests.

## TEST-004: Watch and interact with tests in the test runner

- User should be able to click "Open test runner" in the Tests tab to open Playwright's UI mode in its own large window.
- User should be able to run all tests, a file or one test there and watch each step as it happens: the page at every action (before and after), the action list with timings, the test's source, console, network and errors.
- User should be able to inspect the page at any step, pick locators, and turn on watch mode so tests rerun when the agent (or anyone) changes them.
- Only people who can change the project should be able to open it; the runner should only open on the app's preview address with the token the app hands out, never on the published address.
- The runner should stop by itself after 30 minutes without use.
- User should see why the runner couldn't open (no tests, Playwright missing, it failed to start), and that it only opens on the machine running the app builder when the preview isn't reachable from theirs.

## TEST-005: Take over a test's page at a step

- User should see the steps of each test's last run (each action and check, with what it acted on) in the Tests tab.
- User should be able to click "Take over" on a step: the test runs up to and including that step, stops, and its page opens in a Browser tab, exactly as it was (form input, open dialogs, in-page state).
- User should be able to click, type, scroll, paste, and go back, forward or reload in the Browser tab, and open it in a bigger window.
- User should see the agent's changes arrive on that page through hot reload, keeping what's on it, while they chat about it; the agent should be told which test and step the page came from, and be able to look at it.
- User should see "Running the test up to that step…" while it gets there, and why when it can't (the test failed or ended first, or took too long).
- Closing the Browser tab should close the browser; it should also close itself after 30 minutes unwatched.
- Only people who can change the project should be able to take over a test; the page should only open on the app's preview address with the token the app hands out, never on the published address.

## TEST-006: Carry on with a taken-over test

- User should see in the Browser tab where the test is: paused after step N (and what's next), playing, finished, or which step failed and why.
- User should be able to click "Next step" to run the test's next step on the page as they left it, then pause again.
- User should be able to click "Play to the end" to run the rest of the test, a little slowed down so they can follow each step; the page stays open afterwards.
- A step that no longer matches the page (because the user changed it) should show as that step failing, with Playwright's reason, and the page should stay open.
- A test paused for longer than its usual timeout should still carry on when resumed.
- The agent should be able to carry on with the test too (`/opt/onedrop/browser resume step|end`) and see where it is.

## TEST-007: The platform checks the agent kept the requirements and tests

- After a main-chat turn, while requirements tracking is on (REQ-002), the platform should ask Jev (TypeSafe's decision model on OpenRouter) whether the turn changed what the app does, whether REQ.md records the request, and whether the agent wrote and ran tests for it.
- If the turn changed the app but REQ.md is missing or doesn't record it, tests weren't written or run, or a requirement has no tests, the platform should ask the agent once, in the chat, to catch up, naming the requirements without tests. A run started by that message shouldn't be checked again.
- The check should use the project owner's OpenRouter connection when they have one, otherwise the platform's `OPENROUTER_API_KEY`; with neither, there's no check.
- Nothing should be asked when Jev can't be reached or doesn't answer, or when the user has sent another message since.

## TEST-008: Why a test failed

- User should see, next to each failing test in the Tests tab (in the list and above its error), Jev's guess at why it failed: "Likely: the app broke", "Likely: the test is out of date" (the app changed on purpose and the test expects the old behavior) or "Likely: flaky or timing".
- The guess should come from the test's title, error, steps and source and the user's recent requests and the agent's recent actions, be worked out once per run of each test in the background (the tab never waits on it), and appear shortly after the run ends.
- User should see no guess when Jev isn't at least 50% sure, can't be reached or doesn't answer, or when there's no OpenRouter key (the owner's connection, else the platform's).

## DEMO-001: Demo storyboard in Tools

- User should see a Demo section in Tools, which makes a demo video of the app from its browser tests (TEST-002).
- User should be able to give the demo a title and a tagline, and pick its scenes: each scene is one of the app's tests with a caption, in the order the user chooses. User should be able to add, remove and reorder scenes and edit captions, then save.
- User should be able to click "Start from tests" to fill the scenes with each requirement's first passing test, captioned with the requirement ("Add a todo" for "User should be able to add a todo").
- User should be able to click "Write it with agent" to have the agent write the storyboard in the chat (queued if it's working).
- The storyboard is kept in `.onedrop/demo.json`, committed with the app; a scene names its test by file and title, so it survives the test moving within its file.
- User should see a short explanation when the app has no tests yet, and a notice when the sandbox isn't running.

## DEMO-002: Render the demo video

- User should be able to click Render: the platform saves the storyboard, then re-runs the scenes' tests in the sandbox in demo mode (each action slowed down so it can be followed, recorded sharp at 1920×1080) and turns the recording into a landscape MP4 with Remotion. No audio.
- The video should open on a title card (the app's icon, title and tagline), show each scene in a browser window with its caption and the page's address, a cursor that glides to each click with a ripple, and a zoom towards what's being clicked, and close on an end card with the title and, when it's published, the app's address.
- Long pauses in a scene (nothing moving on the page) should be shortened, and the video kept under 3 minutes.
- User should see the render's progress ("Recording the scenes…", then "Rendering 43%"), and why when it fails: a scene's test failed (which, and its error), a scene's test no longer exists, there are no scenes, or Playwright is missing. Only one render goes at a time.
- Rendering shouldn't change the Tests tab's results or recordings.
- User should be able to watch the latest demo in the panel and download it as an MP4. Only the latest is kept, in the sandbox, never committed.

## DEMO-003: The agent writes and renders the demo

- The agent should be able to write `.onedrop/demo.json` following /opt/onedrop/guides/demo.md: a short title and tagline, and the scenes that tell the app's story in order, using tests that pass, with captions in the user's words, not test titles.
- The agent should be able to render it with `/opt/onedrop/demo render` and see why it failed.

## TABLE-001: Spreadsheet-style tables in apps

- The agent should give an app's lists of records that people edit (deals, tasks, items, candidates…) the table kit: it runs `/opt/onedrop/kit tables`, which copies the kit into the app (code the app owns and can change) and sets it up, and follows /opt/onedrop/guides/tables.md to describe each table's fields.
- App user should see the records in a grid like a spreadsheet: a frozen first column, row numbers, column headers with each field's type icon, and a count of records.
- App user should be able to click a cell and type to edit it, double-click or press Enter to open its editor, and move with the arrow keys, Tab and Enter; Escape cancels an edit.
- App user should be able to select a range of cells by dragging or Shift-clicking, copy it (as text a spreadsheet takes), paste a block from Excel, Google Sheets or the same grid (adding rows when it runs past the end), clear it with Delete, and fill a value down by dragging the selection's handle or pressing ⌘D (Ctrl D).
- App user should be able to undo and redo their edits with ⌘Z and ⌘⇧Z (Ctrl Z and Ctrl Y).
- App user should be able to resize, reorder and hide columns, and choose the row height.
- App user should be able to add a record from the bottom of the grid, and select records to delete them.
- App user should see the grid stay fast with thousands of records.
- App user should see other people's changes appear without a reload.

## TABLE-002: Field types

- App user should see each field shown for its type: text, long text, number, currency, percent, checkbox, date (with or without time), single select and multiple select (colored pills), person (avatar and name), link to records in another table, attachments (thumbnails), rating (stars), URL, email and phone (clickable), formula, lookup, rollup, count, and created and last-modified time.
- App user should be able to edit each type with a fitting editor: a picker with search for selects, people and links; a date picker; stars; an upload for attachments; and typing a new option into a select adds it, when they may change fields.
- A value that doesn't fit its field (a word in a number field, an option that doesn't exist) should be refused with the reason, keeping the old value.

## TABLE-003: Add and change fields

- App user should be able to add a field from the "+" at the end of the header: name, type, its settings (options and colors, decimal places, currency symbol, date format, whether a link allows several records, rating maximum) and an optional description.
- App user should be able to rename, change the type of, duplicate and delete the fields they added; changing the type keeps what can be converted (text to numbers, values to select options…).
- Fields the app was built with should show they're part of the app: people can hide, sort, filter and group by them, but not rename, retype or delete them.
- Who may change fields should be up to the app (everyone signed in, unless the agent limits it, e.g. to admins).

## TABLE-004: Formulas

- App user should be able to add a formula field that works out a value from the record's other fields, e.g. `{Value} * {Probability}` or `IF({Due} < TODAY(), "Late", "On time")`.
- App user should get field names and functions suggested while typing a formula, see an error that says what's wrong before saving, and see a preview of its result on the first records.
- Formulas should support arithmetic, comparison and `&` for joining text, and Airtable's common functions: logic (IF, SWITCH, AND, OR, NOT, BLANK, ERROR), numbers (ROUND, ROUNDUP, ROUNDDOWN, CEILING, FLOOR, INT, ABS, MOD, POWER, SQRT, SUM, AVERAGE, MIN, MAX, VALUE), text (CONCATENATE, LEN, LOWER, UPPER, TRIM, LEFT, RIGHT, MID, FIND, SEARCH, SUBSTITUTE, REPT, ARRAYJOIN) and dates (TODAY, NOW, YEAR, MONTH, DAY, HOUR, MINUTE, WEEKDAY, DATEADD, DATETIME_DIFF, DATETIME_FORMAT, IS_BEFORE, IS_AFTER).
- A formula should keep working when a field it uses is renamed, and show `#ERROR` with the reason on hover when it can't be worked out for a record (e.g. dividing by zero).
- Formulas should be able to use other formulas, lookups and rollups, but not themselves (directly or through others).

## TABLE-005: Linked records, lookups and rollups

- App user should be able to link a record to records in another table, opening a linked record from its cell.
- App user should be able to add a lookup (a field of the linked records), a rollup (a sum, average, minimum, maximum, count, joined text or earliest or latest date over the linked records) or a count of linked records.
- App user should see a linked table show the records that link to each of its records, when the link's "Show in the other table" setting is on.

## TABLE-006: Views

- App user should be able to switch between saved views of the same table: grid, board (cards in columns by a single select or person, dragged between columns), calendar (by a date field, records dragged between days) and gallery (cards with a cover from an attachment field).
- App user should be able to filter (conditions fitting each type, all or any of them), sort by several fields, group by up to three fields (collapsible, with counts), hide and reorder fields, and search, and have that kept in the view for everyone using it.
- App user should be able to add, rename, duplicate and delete views, and keep personal views only they see.
- App user should be able to show a summary under each grid column (sum, average, minimum, maximum, filled, empty, unique, earliest or latest).
- The app should start with the views the agent set up for it.

## TABLE-007: Expand a record

- App user should be able to open any record in a panel showing all its fields to edit, with buttons to step to the previous and next record in the view.
- App user should be able to comment on a record and see its history: who changed which field, from what to what, and when.

## TABLE-008: Import and export

- App user should be able to import a CSV file into a table: match its columns to fields (or create new fields, or skip them) and add its rows.
- App user should be able to export the current view (its filter, sort and visible fields) as a CSV file.

## CREDIT-001: AI credits to start

- On an install with AI credits turned on, user should be able to build without connecting their own AI: the AI onboarding is asked once after signing up, they can choose to start on the credits there (AI-001), and the agent runs on "AI credits" (DeepSeek Flash through OpenRouter by default).
- User on AI credits should be able to pick any OpenRouter model in the model picker, DeepSeek Flash first; the run is paid from the credits at that model's price.
- Each organization should start with $5 of AI credits once, plus $1 every month that doesn't carry over; the monthly $1 is used first.
- Each run on credits should be charged to the project's organization at the provider's price, with no markup, from what OpenRouter says the organization's key spent.
- User should see what's left of the organization's AI credits beside the model picker under the chat box (on a project and on the new-project page) whenever the install offers them: dimmed while the project uses their own AI, and while it builds on credits, amber when it's low and red with when more arrives once it's used up; hovering it shows this month's part, the welcome part, when the next $1 arrives, and whether this project uses them.
- User should see how much is left next to "AI credits" in the model picker.
- User should see the organization's AI credits at the top of the Usage page (their own and the organization's): what's left in all, of this month's $1 and of the welcome $5, and when the next $1 arrives.
- User should not be able to spend more than the organization has left, even from the sandbox's shell: the organization's key is limited to its balance before every run.
- When the credits run out, the run should stop with a message saying when they refill and that connecting their own AI in Settings → AI keeps building going.
- User who connects their own AI should keep "AI credits" as one more choice in the model picker.

## TABLE-009: Form views

- App user should be able to add a form view to a table, and in it choose which fields the form asks for, in what order, which are required, with a help line for each, plus the form's title, description, button text and the message shown after sending.
- App user should be able to open the form on its own page and send it, adding a record to the table; required fields left empty, and values that don't fit their field, are shown next to the field and nothing is added.
- App user should be able to share a form publicly with a link (when they may manage views), so people without an account can send it, and turn the link off or get a new one.
- A public form should not offer person or link fields (they would show the app's people and records), should accept attachments, and should be limited to a few sends a minute from one visitor.
- Records sent through a form should show "created through the form <name>" in their history.

## TABLE-010: Timeline views

- App user should be able to add a timeline view that shows each record as a bar from a start date to an end date (or one day without an end date), against days, weeks, months or quarters.
- App user should be able to group the timeline's rows by a field, scroll through time, jump to today, and see today marked.
- App user should be able to drag a bar to move its dates, drag its ends to change the start or end, and click it to open the record.
- Records without a start date should be listed apart, and can be dragged onto the timeline to give them dates.

## DESK-001: Sign in to the desktop app

- User should be able to install the OneDrop desktop app on macOS, Windows or Linux and sign in to OneDrop's hosted server (onedrop.io) with one click, or change the server to any other OneDrop install by its address, with a shortcut for the one on their own computer (`http://localhost:8000`); the app should remember the server they last used.
- User should finish signing in in their browser, with whatever they normally sign in with there (password, two-factor, passkey, Google, single sign-on), and click "Allow" on a page that names their computer.
- User should be taken back to the app, signed in, and stay signed in until they sign out; the app should keep its sign-in in the system keychain.
- User should see a sign-in link that didn't come from the app (anything not going back to this computer, or without PKCE) refused, never redirected.
- User should be able to sign out with "Log out" in the app, and to see where the app is signed in and sign any of those out in Settings → Desktop app; a computer signed out there goes back to the app's sign-in.
- User should see why the app can't reach the server, and be able to try again or sign out.

## DESK-002: Everything the web app does, in the desktop app

- User should see the web app's own pages in the desktop app, from the same code: the sidebar, starting projects, the workspace with the chat and the agent, the preview, Tools (Publishing, Domains, Monitoring, Database, Users & Auth, Growth, Feature Flags, App Storage, App Icon, Secrets, Git, Agent Skills, Developer and the rest), the Shell, Files, tasks and the board, Settings and admin.
- The app should talk to the server over HTTP with its own token: the web's pages, their requests, images that need signing in (project icons, attachments) and live updates (LIVE-001) all go to the server the user signed in to.
- What the web keeps between requests (a toast after deleting a project, the draft handed back when the agent is stopped) and its UI cookies (the open project, the sidebar, appearance) should work in the app as in the browser.
- Previews on a server should open through the sandbox's own sign-in address, since the app has no session cookie for the app's address.
- User should be able to open the Shell, the preview or a computer's desktop however long after the page loaded, and reload them, without being told their access expired.
- User should see the preview stay put while the workspace reloads itself (the agent working, an error showing): a new sign-in address for the same page shouldn't reload it.

## DESK-003: The desktop app on the computer

- User should get downloads (a project's files, a database copy, a demo video) in their Downloads folder, shown in the file manager.
- User should see links to other sites (GitHub, a published app, Claude's sign-in in the Shell) open in their browser, and the server's own pages open in the app.
- User should get system notifications for "ready for review" (NOTIF-001).

## DESK-005: Offer the desktop app in the web app

- User who has made a project should see "Get the desktop app" in the sidebar, above their name, with a download for their system and a link to the other systems, until the desktop app is signed in anywhere with their account.
- User should not see it in the desktop app itself, in the collapsed sidebar, or before they've made a project.
- User should be able to close it, and not see it again in that browser.
- User whose desktop app isn't signed in anywhere should find a download for their system in Settings → Desktop app.

## DESK-006: This computer, in the desktop app

- User should find a "This computer" panel in Tools in the desktop app, for the project they're in, with its ports on this computer, opening it in an editor, reaching their network, and where it runs.
- User in a browser should see the same panel explain what it does in the desktop app, with a download for their system.
- User should see each part say whether it's working right now (connected, connecting, or why not) and fix it from there.

## DESK-007: The project's ports on this computer

- User should be able to forward one of the sandbox's ports to a port on their computer (`localhost`), from the "This computer" panel: the app itself (the preview), the app's database, or any port they type.
- User should see the panel suggest the app and the database the app uses (Postgres, MySQL or Redis, when the sandbox has one), and pick a free local port, the same number where it can.
- User should be able to copy the local address, and for a database a connection string for TablePlus, DBeaver or `psql`.
- User should keep their forwards on this computer: they come back when the app starts, and work whenever the app is open, even with its window closed.
- User should be able to stop a forward.
- Only people who can change the project should be able to forward its ports.

## DESK-008: Open the project in your editor

- Project owner should be able to open the project in VS Code or Cursor from the desktop app with one click, from the project's header and the "This computer" panel, wherever the sandbox runs (hosted or this computer), with no SSH setup of their own.
- The app should make its own SSH key, add it to the owner's keys (named after the computer), and keep an SSH config entry per project (`ssh onedrop-<project>`) in a file of its own that `~/.ssh/config` includes, after asking once.
- User should be able to use the same entry from a terminal, even with the app closed: the connection goes through the app's own sign-in.
- Editing in the editor should change the sandbox's files directly, like the agent's changes.
- Only the project's owner should be able to open it this way, as with SSH today.

## DESK-009: Reach your network while building

- Project editor should be able to list hosts on their network (a name or address and a port, like `db.internal:5432` or `intranet.example.com:443`) that the project may reach through their computer.
- While the desktop app is open on a computer that shares its network with the project (turned on per project, on that computer), the agent, the Shell and the preview should reach those hosts: each at a local address in the sandbox (`127.0.0.1:<port>`), and HTTP and HTTPS ones also through a proxy, under their own names.
- The computer should only connect to hosts on the list that its user agreed to there (the list when they turned sharing on, or saved it in the app), and only for projects it shares its network with; hosts someone adds later wait, and the panel says how many, until they turn sharing off and on again.
- The agent should know which hosts it can reach and how, and that they're there only while the app is open.
- User should see whether the network is reachable right now, and through which computer.
- User should be told that published apps on OneDrop's hosting can't reach their network, and that self-hosting or publishing to their tailnet can.
- A project that runs on the user's own computer (DESK-010) should reach their network directly, without a list.

## DESK-010: Run a project on this computer

- Project owner should be able to move a project to their computer's Docker from the "This computer" panel, and back to OneDrop's cloud, keeping its files, as when a sandbox is updated.
- User should see a project's tasks move with it: once Main has moved, each task's copy moves to the same place with its files, a few at a time, one that's asleep included; a copy that can't move stays where it was and keeps working.
- A project with its own Docker Compose should run on their computer as in the cloud: its sandbox gets Docker inside it, and one made by an older desktop app without it is replaced, files kept, once unused.
- The desktop app should check for Docker (Docker Desktop, OrbStack, Colima or Docker Engine), say how to get it when it's missing or not running, and download the sandbox image with progress before the first move.
- A project on their computer should work like any other: the agent, the preview (for teammates too, through OneDrop's address), the Shell, Files, Tools, publishing and tasks, while the app is open.
- User should be able to open the Shell and preview of a project on their computer from any browser, however long the workspace sat untouched: using the workspace wakes it, and its Shell and preview load again.
- User should see "Waiting for <computer>" on the project, in the preview and Shell, and in the panel while the app isn't open there, and the agent shouldn't start until it is.
- User should see the project's sandbox go to sleep when unused, like a hosted one, and wake when opened: the desktop app freezes its container (`docker pause`) once nobody uses it and stops it a few minutes later, freeing the computer's memory.
- A project on their computer should run in its own Docker container, which the app manages; removing the project or a task, or moving it back, should remove the container, and one whose removal happened while the app was closed is removed within the hour once it's open again.
- Only installs whose gateway runs on Cloudflare (the hosted install) should offer it; on a self-hosted install the panel says it isn't available.

## DESK-011: The desktop app in the menu bar

- User should see the app's icon in the menu bar (system tray on Windows and Linux) while it's running, with the projects working or waiting for them, a new project, opening the app, and quitting.
- User should keep the app running when they close its window, so forwards, the network and projects on this computer keep working; quitting from the icon stops them, after saying so.
- User should be able to start a new project from anywhere with a keyboard shortcut (⌘⌥O on Mac, Ctrl+Alt+O elsewhere), which opens the app on the new-project page with the prompt focused, and turn it off from the icon's menu.
- User should see the number of projects waiting for them on the app's Dock icon (Mac) or taskbar (Windows).
- User should be able to open `onedrop://` links (a project, the new-project page) in the app, and find "Open in the desktop app" in a project's menu in the browser once the app is signed in on any computer.

## DESK-012: Publish a project on your computer through Tailscale

- User should be able to publish a project that runs on their computer (DESK-010) through Tailscale from the Publish panel, on any install, onedrop.io included: Private for people on their tailnet (Tailscale Serve), Public for anyone with the URL (Tailscale Funnel), at the project's own `https://<project>.<tailnet>.ts.net` address. A project in the cloud on the hosted install still can't.
- User should approve the project in their own Tailscale account once, through the sign-in link in the Publish panel; the install's Tailscale auth key is never used for it, and approving isn't needed again, after a move or a republish included.
- User should see the same waits and errors as Tailscale publishing elsewhere: Approve in Tailscale, turn on HTTPS certificates or Funnel, and why it failed.
- The project should stay awake while it's published this way, and come back at the same address on its own after the computer or the desktop app restarts (within the hour, or as soon as the project is opened).
- Unpublishing should stop serving it and take it off the tailnet. Moving it back to the cloud should unpublish it, saying why, where the cloud can't publish through Tailscale.
- Tailscale should install itself in the sandbox the first time, with nothing for the user to install.

## DESK-004: The desktop app keeps itself up to date

- User should get new versions of the app without reinstalling: the app downloads one in the background and offers "Restart" when it's ready.
- User should only ever get versions OneDrop signed; the app should refuse any other.
- User should be told when the server they're signed in to is older than the app, with how to update it (`drop update`), since some pages may not work until it is.

## CMP-001: Your own computer

- User should see a Computer icon at the bottom of the sidebar, above their account (PRJ-005), and open their own computer at `/o/<slug>/computer`.
- User should get a computer the first time they open it: a Linux desktop in the page with a dock (Chromium, Files, Terminal), a wallpaper, Documents, Downloads and Drive on the desktop, and Chromium saving downloads to Downloads.
- User should be able to use the desktop with their mouse and keyboard, copy and paste between it and their own computer, and have it fill the space it's shown in (it resizes with the window).
- User should keep their computer between visits: files in its Home, Chromium's sign-ins, bookmarks and history, and what was open while it slept.
- User should see "Starting your computer…" while it's made or woken, and an error with "Try again" if it can't start.
- User should see their computer go to sleep when unused, like a project's sandbox, and wake when they open it again.
- Only the user should be able to open their computer, its Shell and its files; not other members, not organization admins.
- User should have one computer in each organization they belong to; leaving an organization, or deleting their account, should delete their computer there.
- User should be able to restart their computer's desktop (programs close, files stay) and to reset it (a new computer: Home and sign-ins gone, Drive kept) from its menu, after confirming the reset.
- User should be able to open the computer's Shell and Files tabs beside the desktop, as in a project.
- User should get the same shell in the desktop's Terminal as in the Shell tab: colored `ls`, the prompt, the shortcuts and the same home folder (`~`, DRIVE-005), so their CLI sign-ins and dotfiles work there too; the desktop's own programs keep their settings in the computer's Home (`/workspace`).
- User's computer should not show up as a project: not in the sidebar's projects, search, the desktop app's activity, or project counts; its AI usage shows on the Usage page as "Computer".

## CMP-002: Give the AI a task on your computer

- User should see a chat beside their desktop and be able to give the AI a task there ("find three flights to Lisbon under $400 and put them in a spreadsheet in my Drive").
- User should watch the AI work on the same desktop: it opens and uses Chromium, types, clicks and moves files, and reads the screen.
- User should be able to use the desktop while the AI works, and stop the AI from the chat as in a project.
- The AI should use the agent and model the user picks for the computer, with their own AI connection or the organization's AI credits, like a project.
- The AI should save what it makes in Drive or Home, as the user asks, and say where.
- The AI should ask the user to take over to sign in to a site (passwords, two-factor codes, captchas), not type secrets itself.
- User should be able to hide the chat to give the desktop the whole page.

## CMP-003: Turn computers on or off for an organization

- Organization owners and admins should be able to turn computers off for their organization in Settings → Organization → General (on by default).
- While they're off, nobody in the organization should see "Computer" in the sidebar or be able to open one, and running computers should be put to sleep; turning them back on should give everyone their computer as it was.
- On a self-hosted install, platform admins should be able to turn computers off for the whole install with `COMPUTERS_ENABLED=false`.

## DRIVE-001: Drive

- User should see a Drive icon at the bottom of the sidebar, beside Computer (PRJ-005), and open it at `/o/<slug>/drive`.
- User should see places on the left: My Drive (only theirs), the organization's shared drive (everyone in it), and a drive for each group they're in (its members); organization owners and admins should also see every group's drive.
- User should be able to browse folders, with a path they can click back through, and see each item's name, size, who changed it last and when.
- User should be able to upload files and whole folders (button or drag and drop), with progress, create folders, rename, move (drag onto a folder, or Move to…), download a file, download a folder as a zip, and delete.
- User should be able to open a file to see it: images, video, audio and PDFs show in the page (video and audio seek), Markdown shows rendered and CSV/TSV as a table (with the text a click away), text and code open in an editor they can save from, other files offer a download. A video or audio format the browser can't play should say so and offer the download.
- User should see a small preview of each image in the list.
- User should see how much the organization's Drive uses, and be stopped with a clear message when an upload would go over its limit (none on a self-hosted install unless `DRIVE_QUOTA_GB` is set).
- Changes made anywhere else (another person, their computer, a project's agent) should show up in Drive without reloading.

## DRIVE-002: Trash

- Deleted files and folders should go to Trash for 30 days, from any place: the Drive page, a computer, or a project.
- User should be able to see what's in each drive's Trash, who deleted it and when, and restore it (to where it was, beside a newer copy if the name was taken again) or delete it for good.
- Files should be deleted for good after 30 days in Trash, and no longer count towards the limit then.

## DRIVE-003: Drive in your computer

- User should find their drives in their computer's Drive folder (`~/Drive`): `My Drive`, the organization's (named after it), and `Groups/<group name>`.
- Files they or the AI add, change, rename, move or delete there should reach Drive within seconds, and changes made elsewhere should reach the computer within seconds while it's in use.
- When a file is changed in two places at once, both should be kept: the other copy as "<name> (conflict <date>)".

## DRIVE-004: Shared drives in projects

- A project's agent and Shell should find the organization's drive and those of the project owner's groups at `/drive` (`/drive/<organization name>`, `/drive/Groups/<group name>`), read and write. The owner's My Drive should not be there.
- Changes made there should reach Drive, and Drive's changes should reach the project's sandbox, as in a computer.
- A project's files (`/workspace`) should never include Drive, so it's never committed, backed up with the code, or published.

## DRIVE-005: Your home folder follows you

- User's home folder (`~` in a sandbox) should be kept once per organization and synced, both ways, into the sandbox of every project they own, every task's copy, their computer (CMP-001) and their Shell (DRIVE-006), on any sandbox provider, like Drive (DRIVE-004): within seconds while the sandbox is in use, and as soon as a sleeping one wakes.
- User should only have to sign in to Claude (AI-005) once: a sign-in in one project, task, their computer or their Shell works in all the others, along with Claude Code's settings, MCP servers, skills and commands, other agents' settings, and their own dotfiles.
- What's rebuilt or belongs to one sandbox should stay out of it: caches and package stores (`~/.cache`, `~/.npm`, `node_modules`…), Claude Code's per-project chat history (`~/.claude/projects`), `~/drive`, the platform's own files (`~/.onedrop`, `~/.ssh/authorized_keys`, the sandbox's SSH host key, Codex's ChatGPT sign-in, skills the project installs), browser profiles, and files over 100 MB. A file that becomes one of these (after an update) should stay in each sandbox as it is, not be deleted.
- When the same file changed in two sandboxes, the newest change should win, with no conflicted copies; a file's permissions (e.g. a private key's) should be kept.
- User should be able to choose, per project, what of their home folder it gets: all of it (the default), only some top-level items they pick, or none, under Tools → Setup → Home folder. Only the project's owner can change it. Turning it off, or leaving an item out, removes those files from the project's sandboxes.
- User should see a warning there naming anyone else who can open the project (the organization's owners and admins), because they could read what's in their home folder from its Shell or code.
- User should be able to see what's in their home folder, with sizes, in Settings → Home folder, and delete items from it (gone from every sandbox).
- User's computer and Shell should always get all of their home folder, with no choice or warning: only they can open them.
- Home counts toward the organization's Drive limit, and isn't shown in Drive or among a computer's drives (`~/Drive`, DRIVE-003).

## DRIVE-006: Your own Shell

- User should see a Shell icon at the bottom of the sidebar, beside Drive (PRJ-005), and open their own Shell at `/o/<slug>/shell`.
- User should get a Shell the first time they open it: a terminal filling the page, in a sandbox of its own, starting in their home folder (`~`).
- User's home folder (DRIVE-005) should be synced into it, both ways, so what they set up there (Claude Code's sign-in, `gh auth login`, cloud CLIs' credentials, MCP servers, dotfiles) works in every project, task copy and their computer, and what they set up there shows up in the Shell.
- User should be able to run anything there, as in a project's Shell: the agents (`claude`, `codex`, `opencode`), `ask`, the service CLIs that install on first use, and their Drive at `~/drive` (My Drive, the organization's and their groups').
- Only the user should be able to open their Shell, its terminal and its sandbox; not other members, not organization owners or admins.
- User should see "Starting your Shell…" while it's made, and an error with "Try again" if it can't start.
- User's Shell should sleep when unused, like a project's sandbox, and wake when they use the page again; the terminal should come back to the same session (what was running and its output) after a reload or a wake, as long as the sandbox kept running.
- User should be able to open Settings → Home folder from the Shell's menu, and to reset the Shell (a new sandbox; their home folder and Drive are kept) after confirming.
- User should have one Shell in each organization they belong to; leaving an organization, or deleting their account, should delete their Shell there.
- User's Shell should not show up as a project: not in the sidebar's projects, search, the Apps page, or project counts.
- User's Shell should count like a project for usage and cost: its sandbox time (USAGE-002) and any AI it uses on the platform show on the Usage page as "Shell", for them and for the organization's owners and admins.

## APPS-001: An Apps page for the organization's apps

- User should see an Apps icon at the bottom of the sidebar, first in the row above their account (PRJ-005), and open it at `/o/<slug>/apps`, without having set up an AI.
- User should see a tile for every app published in the organization that they can open: published to Your domain or Hosting (private or public), or publicly on Tailscale. A private app on Tailscale, an app waiting for a review, failed or unpublished, and a computer should not be listed.
- Each tile should show the app's icon (or its initial), name, owner, its groups, whether it's private (the organization) or public, and when it was published.
- Clicking a tile should open the app at its address (the primary custom domain when there is one) in a new tab.
- User who can open the project itself (its owner, the organization's owners and admins) should also find "Open project" on the tile.
- User should be able to search apps by name or owner.
- Apps should be listed featured first, then by name. With none, user should see an empty state that says how apps get there.
- Someone outside the organization should get a 404.

## APPS-002: Pin apps and filter by group

- User should be able to pin an app to "Your apps" at the top of the page, and unpin it. Pins are their own: nobody else sees them.
- An app's owner should be able to put it in groups they belong to, and organization owners and admins in any of the organization's groups.
- User should be able to filter the page by a group that has apps.
- Anyone in the organization should be able to load a listed app's icon.

## APPS-003: Choose what's listed

- A newly published app should be listed by itself.
- An app's owner and the organization's owners and admins should be able to hide it from Apps, from its tile or the Publish panel, and list it again. Hidden apps should only show to them, in a "Hidden" section.
- Organization owners and admins should be able to feature an app, so it's listed first for everyone, and unfeature it.
- Members who aren't its owner or an admin should not be able to hide, feature or group an app.

## FIXTURE-001: Named scenarios on the dev login

- Developer should be able to list the scenarios with `php artisan scenario:load --list`: each one's name, project and what it shows.
- Developer should be able to add one or more scenarios (or all of them) to the dev user with `php artisan scenario:load [names]`, in a database that already has data. Nothing is removed, and loading a scenario again changes nothing.
- `php artisan migrate:fresh --seed` should load every scenario locally. The testing seed should load none, so each test loads the ones it needs.
- Each scenario should build the same thing every time it's loaded: times relative to now, no random values.
- With a real sandbox provider, scenarios should leave the sandbox to the app (made when the project is opened); with the fake provider they should add a running one.
- `scenario:load` should refuse to run outside local and testing, and say so for a name it doesn't know.
- Scenarios: `chat` (the agent's first run), `tasks` (a full board), `usage` (a month of usage and sandbox time), `failed-sandbox` (a sandbox that didn't start), `tested` (requirements, tests and a demo), `tools` (a published app's Tools), `github` (a GitHub repository and the agent's changes), `skills` (your skills and shared ones), `bakery` (an app on its own domains, shared), `hosted` (an app on Hosting), `apps` (several published apps for the Apps page), `potluck` (the first recipe's app, published publicly), `cookbook` (the second recipe's app: imported from GitHub, changed, and hosted on Vercel), `shifts` (the third recipe's start: three cards to do on a board), `desks` (the fourth recipe's app, with Postgres, ready to move to your computer), `worktrees` (a repository linked from your computer, its three worktrees as tasks: synced, sending and offline).

## FIXTURE-002: Screenshots for the docs from the scenarios

- Browser tests should be able to visit a page "for the docs" (`visitForDocs`), asserting what it shows.
- With `DOCS_SCREENSHOTS=1` (`composer docs:screenshots`), each such page should be saved as a light and a dark picture in `docs/images/screenshots`, at 1440×900, without the desktop app's offer.
- A normal test run should write no pictures.
- The docs should show the light picture in light mode and the dark one in dark mode.
- Every docs page about a screen in the app should show a picture of it.

## WT-001: The `onedrop` command

- Developer should be able to install the `onedrop` command on macOS, Linux and Windows with one line (Homebrew, or an install script from OneDrop's site), or from the desktop app's "Install the onedrop command".
- Developer should be able to sign in with `onedrop login`, through the browser as the desktop app does (DESK-001), or with `onedrop login --device` (a code to enter in any browser) on a machine without one, such as a remote dev box. `--server` picks an install other than onedrop.io.
- The command and the desktop app on one computer should share one sign-in: signing in or out in either signs in or out of both, and the computer shows once in Settings → Desktop app.
- Developer should be able to link a git repository with `onedrop link` in it: it finds the organization's project with the same remote, or makes one (PRJ-009), asking which organization and whether it runs in OneDrop's cloud or on this computer (WT-006). A repository without a remote gets a project of its own, started from its files.
- Developer should be able to undo it with `onedrop unlink`, which stops syncing and asks whether to delete the worktrees' tasks.
- `onedrop link` should never write to the repository: which folders are linked is kept in the user's own OneDrop settings on the computer.

## WT-002: Every worktree gets its own task

- Each worktree of a linked repository should become a task of the project, named after its branch (or its folder when no branch is checked out), whoever or whatever made it: `git worktree add`, Claude Code, Codex, Cursor or any other tool. No hook or setting in the agent is needed.
- The task's URL should exist as soon as the worktree does, and its copy of the app (TASK-003: Main's stack, dependencies and data, with the worktree's files) should be made the first time the task is opened or used (`onedrop exec`, its Shell), showing "Starting…" meanwhile, so worktrees nobody looks at cost nothing.
- A worktree that switches branches should keep its task, renamed after the new branch; one moved with `git worktree move` should keep its task too.
- A worktree that's removed should have its task removed, once it has been gone for 10 minutes (so a folder renamed or briefly missing doesn't lose its copy).
- The repository's main checkout should not be a task: Main follows the remote's default branch as it does today, unless the developer links the main checkout to Main (`onedrop link --main`).
- When the project already runs as many task copies as it may (TASK-003), a worktree's task should wait, saying so in `onedrop status` and on its page, and get its copy as soon as one frees up. Worktree tasks count toward the limit and the organization's sandbox time like any task; tasks on the user's computer cost nothing to run.

## WT-003: A worktree's changes reach its task by themselves

- Saving a file in a worktree should change it in the task's copy within a second or two while the copy is awake, and the app there should reload as it does when the agent changes a file.
- Only the files git would see should be sent: tracked files and new files that aren't ignored. Ignored files (`.env`, `vendor`, `node_modules`, builds) never leave the computer; the copy keeps its own.
- Deleting or renaming a file should delete or rename it in the copy. Syncing should only ever remove files it put there, so files the copy made itself (its dependencies, its `.env`, `.onedrop/`) stay.
- The worktree should win: a file changed in the copy (from its Shell) is put back to the worktree's version the next time it's synced.
- Syncing should never wake a sleeping copy. Changes made while it sleeps should be sent when it wakes, before the first page it serves, so opening the URL always shows the worktree as it is now.
- When the computer is off or offline, the task's URL should still work, showing the files as last sent, and its page should say "<computer> is offline; showing changes up to <time>".
- Developer should see each worktree's sync state (synced, sending N files, waiting while asleep, offline, or why it failed) in `onedrop status`, the desktop app and the task's page.

## WT-004: A worktree's task sets itself up again when it needs to

- When a worktree changes the app's dependencies (a lockfile), its migrations, its Docker or Compose files, its toolchain version or its start script (`.onedrop/`), its task should start the app again (`.onedrop/dev`) once the change is synced: a dependency folder whose lockfile changed is installed again, as for a task started from a branch (TASK-005), and the app's migrations run. No agent runs.
- Plain code changes should only be picked up by the running app, with no restart.
- Developer should see the restart in `onedrop status` and the task's page, and its output with `onedrop logs`, including why it failed.

## WT-005: Work with a worktree's task from the terminal

- In a linked worktree, developer should be able to run `onedrop url` (its address), `onedrop open` (in the browser), `onedrop status` (every worktree of the repository with its address, whether it's awake, and its sync state), `onedrop exec -- <command>` (a command in the task's copy, in the app's folder, with its output and exit code, sending any unsent changes first and waking the copy), `onedrop shell` (the copy's Shell in the terminal) and `onedrop logs` (the app's output and the errors its preview recorded, ERR).
- These should work from any folder inside a worktree, and say clearly when the folder isn't in a linked repository.
- `onedrop exec` should only run as someone who can change the project.

## WT-006: Worktrees that run on this computer

- Developer should be able to run a linked project on their own computer instead of OneDrop's cloud, when linking or later from `onedrop link --here` / `--cloud`, the desktop app or the project's "This computer" panel (DESK-010): Main and every worktree's task run in the computer's Docker, sleep and wake as there, and keep their files when moved.
- On their computer, a worktree's changes should reach its task straight from the disk, never through OneDrop's servers, the same way (WT-003): the copy keeps its own dependencies, built for Linux, and its own data, and never writes into the worktree.
- Running projects on the computer should work from the `onedrop` command alone, without the desktop app, on macOS, Windows and Linux (a Linux server or remote dev box included). Only one of them runs the computer's projects at a time; the desktop app takes over when it's open.

## WT-007: Keep a project on this computer only

- Owner of a project on their computer (WT-006) should be able to keep it on that computer only (`onedrop link --local-only`, or a switch in the project's "This computer" panel): its app's code, files and data never pass through OneDrop's servers.
- Each worktree should then get a local address that works only on that computer (`http://<task>.<project>.localhost:<port>`), served by the computer itself, instead of a OneDrop one; opening it wakes the task as OneDrop's address does.
- Everything that would carry the app's code or data through OneDrop should be off for that project, with its page saying why: OneDrop's addresses and share links, pull request preview links, publishing and hosting, OneDrop's own agent and chat, checkpoints and backups to OneDrop, and its preview, Shell and Tools panels anywhere but the desktop app on that computer, which reaches them locally.
- OneDrop should still know the project's name, its tasks and branches, whether each is awake, and the computer they run on, to show them and to put them to sleep.
- Setting the project up to run should work without OneDrop's AI: from its own Docker Compose, devcontainer or `.onedrop/dev` when it has one, or by the developer's own agent following the OneDrop skill (WT-008).
- Turning it off should ask first, and say what will start passing through OneDrop.

## WT-008: The developer's own agent knows about its worktree's task

- `onedrop link` should offer to set up the developer's agents, once per computer, never in the repository: for Claude Code, OneDrop's plugin (installed from OneDrop's plugin marketplace); for Codex, Cursor and other agents, the `onedrop mcp` server in their own settings and the OneDrop skill where they read skills. `onedrop agents` should do it again, or for an agent installed later.
- A Claude Code session started in a linked worktree should be told, when it starts, the task's address, that the app's stack runs there and not on this computer, and to run its commands with `onedrop exec`. Outside a linked repository it should be told nothing.
- The OneDrop skill should teach the agent to check its change at the task's address rather than start the stack locally, run tests, migrations and the app's scripts with `onedrop exec`, wait while a task says "Starting…" or sets itself up again, read `onedrop logs` when a page fails, and (WT-007) set a project up to run with `.onedrop/dev` when asked.
- The `onedrop mcp` server should give any agent the same as the command: the address, the status, running a command, the logs and errors, and a share link where the project allows one.

## WT-009: Worktree tasks in OneDrop

- User should see a worktree's task on the project's board and in the sidebar like any task, marked with the computer and folder it follows, and its sync state.
- A worktree's task should have everything a task has to look at and use: its address with sleep and wake, a link per pull request (GIT-027) when its branch has one, the Shell, Files, the Tools panels and sharing, for everyone in the project.
- Its code should only change from the worktree: its chat, its Files editor, "Apply to Main" and "Update from Main" are off, saying "This task follows <folder> on <computer>. Change it there." Git (commits, pushes, pull requests) happens in the worktree.

## WT-010: Worktrees in the desktop app

- The desktop app should do what `onedrop` does in the background (sync, the computer's projects) whenever it's open, and offer to install the `onedrop` command.
- Developer should be able to link a repository from the desktop app by choosing its folder.
- The menu bar should list the linked repositories' worktrees with their addresses and sync state; clicking one opens it, and each can be copied.

## WT-011: A new worktree opens in seconds

- A project with worktrees should keep one spare copy of Main ready and asleep, so the next worktree opened for the first time takes that copy (woken, then given the worktree's files) instead of waiting minutes for a new one to be made. A project whose copies are forks (TASK-008) has no spare, since a fork takes seconds: a new worktree forks Main even when a spare is left from before, and that spare is removed.
- Taking the spare should start making the next one in the background.
- A spare should never show anywhere: not on the board, in the sidebar, in `onedrop status` or in the task copy limit's count.
- A spare should be made only while the project has worktrees, isn't kept on its computer only (WT-007), has a running Main, and runs fewer task copies than it may (TASK-003). Reaching the limit should remove the spare.
- Spares should only be made or replaced when someone uses the project's worktrees (one added, opened or removed), never on a schedule, so a project nobody uses costs no more than its sleeping spare. A spare is taken however old it is; one that couldn't be made is tried again on the next use a day or more later.
- While a worktree's copy is being made, its address should show which step it's on (copying Main's files, starting the copy, loading the app's services with how many of how many, starting the app, bringing in the worktree's changes; for a fork, copying Main as it runs, starting the app, bringing in the changes) and how long it has taken so far, instead of only "Starting…".
- Its address should keep saying "Starting…" until the copy is fully made, never showing the app half copied.

## LOCAL-001: Every worktree gets a full-stack address on this computer

- Developer should be able to run `onedrop up` in any git repository that isn't linked to OneDrop, on a computer with Docker, without a OneDrop account or sign-in, and get the worktree's address: `http://<worktree>.<repository>.localhost:7400` (`main` for the main checkout, which also answers at `http://<repository>.localhost:7400`).
- Each worktree should run in its own sandbox container (OneDrop's sandbox image) with its folder at `/workspace` and Docker inside, started on `$PORT` the usual way for its kind of app or by the repository's `.onedrop/dev` (LOCAL-008), so the app's whole stack (its Compose services, databases, workers) runs per worktree with its usual ports and no clashes between worktrees.
- Once a repository has run `onedrop up`, every worktree of it should have an address, including ones made later by any tool.
- A worktree whose app onedrop can't start by itself (LOCAL-008) should still get an address, showing a placeholder that says why, and `up` should say so and print what to ask a coding agent for. Once `.onedrop/dev` is there, `up` (or the next visit that wakes the stack) should start the app instead of the placeholder.
- Requests should go through the sandbox's own proxy, as OneDrop's previews do, so `.onedrop/routes.json`'s path prefixes (`/api` → another port) work.
- The stack should get only what's in the worktree's folder (its `.env` and other ignored files): no OneDrop settings or secrets, and none of this computer's cloud or registry credentials.
- Local stacks should never touch OneDrop's own sandboxes, and OneDrop should never reach a local stack: the server can't name one through the computer's relay.
- In a repository linked to OneDrop, the commands and the desktop app should work exactly as before.

## LOCAL-002: A visit starts a worktree's stack

- The app's start script should only run once Docker inside the stack answers, so a script that checks for its images finds the copied ones instead of rebuilding them.
- Opening a worktree's address should make its stack when it has none, or start or unfreeze it when it's asleep, showing a page that says which step it's on and reloads itself until the app answers.
- Requests and WebSockets should pass straight through to the app once it answers; an app that isn't listening yet should show the starting page, not an error.
- An address for a repository or worktree that doesn't exist should say so and list the repositories there are.
- A stack that couldn't be made should show why, and be tried again a minute later.

## LOCAL-003: A new worktree starts as a copy of the main checkout

- A worktree's first stack should start with the main checkout's ignored files (dependencies, `.env`, build output, data kept in the folder) cloned in, leaving files the worktree already has alone and never copying other worktrees kept inside the repository.
- It should also get a copy of the main checkout's Docker data (its Compose services' images, containers and volumes), so the app starts with the main checkout's data.
- The main checkout's stack should be frozen only for the part of the copy that can change while it runs (its data and the catch-up of its Docker data, seconds), so its databases are copied as they were at one moment; its dependencies and the bulk of its Docker data should be copied while it runs.
- Files should be cloned where the disk can (APFS, Btrfs, XFS), so a copy takes seconds and no extra space until it changes.
- The copy should work the same for any app, whatever its language or layout: what changed while the first pass ran is copied again while the main checkout's stack is frozen, decided by the files themselves, never by folder names.
- Where Docker's disk can snapshot (btrfs: OrbStack, Linux on btrfs), the Docker data should be snapshotted, however big, instead of copied; elsewhere it's copied.
- Files that couldn't be copied should be listed by `up`; the rest should be copied.

## LOCAL-004: Addresses served in the background

- `onedrop up` and `onedrop open` should start the address server in the background when nothing serves the addresses yet.
- `onedrop daemon` should serve the addresses too, signed in or not, once a repository uses them, so they work after a restart.
- Only one process on the computer should serve them at a time; the hidden `onedrop serve` should serve them in the foreground, waiting while another does.
- The port should be 7400 unless set in `stacks.json`, apart from OneDrop's own local addresses (WT-007), so both work at once.

## LOCAL-005: Stacks sleep when unused, and go with their worktree

- A stack should be frozen (memory kept) 30 seconds after it was last used, as OneDrop's sandboxes are, and stopped (memory freed, data kept) 10 minutes after that; a visit should wake it either way, a frozen one at once with no starting page.
- Every request through its address should count as use, including later requests on a kept-alive connection; a WebSocket left open should not.
- A change to a file git doesn't ignore in its worktree should count as use, and unfreeze a frozen stack; files git ignores (logs, caches, database files) and `.git` should not.
- A stack started by `up`, `exec`, or `docker` outside a visit should sleep the same way.
- A command running in a stack (`exec`, `shell`) should keep it awake meanwhile.
- A stack whose worktree has been gone for 10 minutes should be removed with its Docker data.

## LOCAL-006: The same commands for this computer and OneDrop

- Developer should use the same commands whether a repository runs here or on OneDrop: in a repository that isn't linked, `status`, `url`, `open`, `exec`, `shell` and `logs` should act on this computer's stacks; in a linked one, on OneDrop's copies, as before.
- Developer should be able to list every worktree's address and whether its stack runs with `onedrop status` (`ls` also works; `--json` for scripts).
- Developer should be able to print or open the worktree's address (`url`, `open`), run a command in its stack in `/workspace` (`exec`, with a terminal when typed in one, so test runners print what they print for a person), open a shell there (`shell`) and read the app's output (`logs`, `-f` to follow).
- Developer should be able to stop a stack keeping its data (`stop`) or remove it and its Docker data (`down`); removing the main checkout's stack, whose data new worktrees copy, should need `--yes`.
- In a linked repository, `up`, `stop` and `down` should say that OneDrop starts and stops its copies, and how to get the address.
- 1.0.71's `onedrop local <command>` should keep working, always on this computer, without being listed in `--help`.

## LOCAL-007: Coding agents know how to use a local stack

- The first `onedrop up` in a terminal should offer to tell the coding agents on the computer (Claude Code, Codex, Cursor) how to work with it, with no account (`onedrop agents` does it any time).
- An agent's session in a repository that has run `onedrop up` should hear the worktree's address and to use `onedrop exec` and `onedrop logs`; it should hear that the copy starts the app by itself the usual way for its kind, as a guess to check at the address, and to write `.onedrop/dev` when onedrop can't tell how or something has to happen that the repository doesn't say (`onedrop context`). Elsewhere it should hear nothing.
- The agent's tools (`onedrop_url`, `onedrop_status`, `onedrop_exec`, `onedrop_logs`) should answer from the local stack in a repository that isn't linked, and `onedrop_share_link` should say that sharing needs the repository linked.
- OneDrop's skill should cover both places, say which apps start without `.onedrop/dev`, have the agent check a guessed start by using the app, and write `.onedrop/dev` (from what onedrop ran, or from what the repository has) only for what the repository's files don't say: seed data, a worker, a build first, a step from the README.

## LOCAL-008: Most apps start without `.onedrop/dev`

- Developer should get a running app at the address without writing anything when the repository's app starts one clear way; `.onedrop/dev` is only for an app that starts several possible ways or needs special steps.
- A copy with no `.onedrop/dev` should start, from the repository's top folder:
    - **Docker Compose with the app in it** (a service built from, or mounting, the repository): `docker compose up`, showing the app's web port.
    - **Node** (`package.json`'s `dev` script, else `start`) and **Deno** (`deno.json`'s `dev` task): its packages with the package manager its lockfile names, then the script on `$PORT` (with `--port` for Vite, Astro, Nuxt, Angular and the like).
    - **Laravel** (`artisan`): Composer's packages, a `.env` from `.env.example` with a key, migrations, the assets built as they change, the queue, and `php artisan serve`. **Symfony** and other PHP (`public/index.php` or `index.php`): Composer's packages and PHP's server.
    - **Django** (`manage.py`), **FastAPI**, **Starlette** and **Flask** (the file that makes the app): its packages (uv, Poetry or `requirements.txt`) in a virtualenv outside the folder, Django's migrations, and its server with reload.
    - **Rails** (`bin/rails`): its Ruby (`.ruby-version`, `.tool-versions` or the Gemfile), its gems, `db:prepare`, `Procfile.dev`'s other processes (CSS and JS watchers), and its server on `$PORT`. **Rack** (`config.ru`) and **Jekyll** too. A Rails app's own `config.hosts` (and its CSRF Origin check) should let the address in, and Active Storage's image library (libvips) should be there.
    - **Go** (a main package at the top or a single one in `cmd/`) and **Rust** (a crate with one binary): run again on every change.
    - **Phoenix** (`mix.exs`): its Erlang and Elixir, packages, migrations and `mix phx.server`. **Spring Boot** (with its `mvnw` or `gradlew`): its Java and `spring-boot:run` or `bootRun`. **.NET** (one project at the top): `dotnet watch run`. **Hugo**: `hugo server`.
    - A **static site** (only an `index.html`): served as files.
    - Before any of these, the repository's Compose services (databases, Redis) when it has a Compose file without the app in it.
- Languages the sandbox doesn't have (Ruby, Rust, Java, Elixir, .NET, Hugo, Go, Deno, Bun) should install on first use at the version the repository names, and local stacks should share them and their packages, so a new worktree doesn't download them again.
- It should not guess when the app could start more than one way (a Django app with a `dev` script, two kinds of app, a Go app with several commands, a Cargo workspace) or when it's none of these (an Elixir app that isn't Phoenix, a Dockerfile alone): the placeholder and `up` say why, and to ask a coding agent for `.onedrop/dev`. A file for tooling (a Gemfile for CocoaPods) shouldn't stop another app from starting.
- `.onedrop/dev` should always win when the repository has one.
- `up` should say how the app was started ("Started with npm run dev (package.json's dev script)"), and the app's output (`onedrop logs`) should start with the same line.
- OneDrop's previews should start a project the same way when it has no `.onedrop/dev`.
