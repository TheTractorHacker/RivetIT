# FAQ: questions people often get wrong

Short, checked answers to the questions that people (and AI assistants) most often answer wrongly about RivetIT beta 26.10.91. Each answer is in bold, followed by the detail and a link to the page that explains it. For exact numbers see [Facts and limits](facts-and-limits.md). For error messages see [Troubleshooting](troubleshooting.md).

## In one minute

Most wrong answers come from five habits: assuming a number that was true in an older release, assuming a setting exists because the code has a column for it, assuming a word on a button means the usual thing (Delete that only archives), assuming everything needs Redis or nothing does, and mixing two features that share a word (two kinds of ring, two kinds of log, two kinds of backup). The sections below take them area by area. The table straight after this paragraph is the quick version.

## Common wrong assumptions at a glance

| People assume | What is true | Entry |
|---|---|---|
| Permission levels are 0, 1, 2 | They are 0 to 3 (None, Read, Modify, Full) | [Permission levels](#what-are-the-permission-levels) |
| The API key goes in `X-Api-Key` | That header is refused with 401; use Client ID and secret to get a token | [API key header](#can-i-send-my-api-key-in-the-x-api-key-header) |
| Invoices, payments and accounting exist | They do not; Price Quotes are a separate record-keeping tool | [Billing](#is-there-billing-invoicing-payroll-or-crm) |
| Delete removes the record | For Knowledge Base articles and categories and for contracts it only archives; assets go to a 30-day Trash first | [Archive, Trash, Delete](#what-is-the-difference-between-archive-trash-and-delete) |
| Redis is required | Almost everything keeps working without it; three paths refuse (employee-API sign-in, the build host failed-token counter and Remote MCP metadata fetches in "Any https website" mode) | [Redis](#does-rivetit-need-redis) |
| Turning on cron is automatic | A new install has the cron line but **Enable Cron Job** is off | [Cron](#does-rivetit-need-cron) |
| The backup contains everything | It never contains the key file, `config.php` or the passphrase | [Key file](#is-the-key-file-in-the-backup) |
| The in-app backup zip is encrypted | Only its small manifest is | [In-app zip](#is-the-in-app-backup-zip-encrypted) |
| The rollout percentage is a share of the ring | It is a fixed bucket per device and version, applied after the ring | [Rollout](#what-does-the-rollout-percentage-mean) |
| My to-do list is shared or visible to administrators | It is private to its owner; nobody else can open it, administrators included | [My to-do](#where-is-my-to-do-list) |
| Parked tickets stop the SLA clock | They do not; only **Pauses the SLA clock** does | [Parked](#does-parked-pause-the-sla-clock) |
| A module switch is an access control | It hides menus and some pages; roles decide access | [Module switch](#is-the-install-wide-module-switch-an-access-control) |
| Empty department list means no access | It means every department | [Department ticks](#what-does-an-empty-department-list-mean) |

## Sign-in and sessions

### What is the minimum password length?

**12 characters by default, and an administrator can set it from 12 to 128 (12 is the floor; it cannot be lowered).** The hint under the password box in New User and Edit User shows the configured number; older builds printed a fixed "Minimum 8 characters" there, which was wrong for staff. There are no "complexity" rules (capitals, symbols). A check against known breached passwords exists but is off by default and lets the password through if the check cannot run. The same minimum applies when a portal person changes or resets their password; a password an administrator types for a portal login is held to 8 characters on the Department logins page (every time it is set there), and the contact add and edit forms do not check its length. Only a level-3 user can type a portal password; a technician at Modify gets the invite and reset flow instead. A typed password lets whoever knows it sign in to the portal as that contact, so share it with care. See [Sign-in and sessions](../concepts/03-sign-in-and-sessions.md).

### Does turning on two-factor lock people out at once?

**No. A person who is required to use two-factor but has not set it up gets a grace period, 7 days by default (0 to 90).** After that they must set up an authenticator app. The per-user "require two-factor" flag has no grace period. See [Sign-in and sessions](../concepts/03-sign-in-and-sessions.md) and [Users, roles and security settings reference](../reference/04-users-roles-and-security-a.md).

### How long does a sign-in last?

**Until 8 hours of inactivity or 14 days in total, whichever comes first, by default.** Both are settings (**Idle timeout** 5 to 129600 minutes, **Maximum session length** 60 to 129600 minutes). Background polling is not activity. A trusted device ("Stay signed in") can restore a session after either limit, so it can keep you signed in longer than the maximum. See [Sign-in and sessions](../concepts/03-sign-in-and-sessions.md).

### Does a passkey count as two-factor?

**Not for the "who must use two-factor" rule.** A passkey signs staff in without a code, but the rule counts only an authenticator app, so a required person with only a passkey is still sent to set one up. See [Sign-in and sessions](../concepts/03-sign-in-and-sessions.md).

### Can "Stay signed in" skip the second factor for administrators?

**Not unless an administrator turns on "Allow remember-me to skip two-factor", which is off by default.** For administrators and people with credential-vault access the cookie never replaces the code without that switch. Signing out, or changing the password, deletes the trusted-device token. See [Sign-in and sessions](../concepts/03-sign-in-and-sessions.md).

### Are staff who use company single sign-on exempt from two-factor?

**No.** Only department (portal) logins whose method is Entra, OpenID Connect or Odoo are exempt, because the provider does the second step. Staff who use company SSO follow the same rule, grace period and code step as everyone else. See [Sign-in and sessions](../concepts/03-sign-in-and-sessions.md).

### Why does the sign-in say only "Incorrect username or password."?

**It is the same answer for a wrong password, an unknown email, a disabled or archived account, a switched-off portal and a missing login key.** That is on purpose, so the screen does not reveal which accounts exist. The sign-in log (**Login** entries) shows the real reason. See [Sign-in and sessions](../concepts/03-sign-in-and-sessions.md).

### Is a sign-in lockout permanent?

**No. It is a window.** One address is blocked after 15 failed sign-ins in 10 minutes (60 across an IPv6 /64), and only for POSTs, so the page still opens. The per-account limits count over 5 minutes. An address that has signed in to that account before is let through to the account's own limits. See [Sign-in and sessions](../concepts/03-sign-in-and-sessions.md).

### Does changing my password sign me out?

**Yes for staff: every session, including this browser, and every remember-me token.** A department contact who changes their password keeps the current session and loses the others. An administrator reset signs out all of them. See [Sign-in and sessions](../concepts/03-sign-in-and-sessions.md).

### Does the portal have "Stay signed in"?

**No.** Portal sessions follow the same idle and maximum limits as staff, and there is no trusted-device cookie for portal logins. See [Employee portal and guest links](../concepts/04-portal-and-guest-access.md).

## Permissions

### What are the permission levels?

**0 None, 1 Read, 2 Modify, 3 Full. An administrator is always 3.** A code comment on an internal class says levels run 0 to 2; that comment is out of date. Read views, Modify adds, edits, archives and restores, Full also deletes. See [Permissions: who can do what](../concepts/02-permissions-who-can-do-what.md).

### What does an empty department list mean?

**No restriction: the person sees every department.** Ticking departments restricts to those. The exception is Training, where at Read and Modify no ticks means the person sees nobody. See [Permissions: who can do what](../concepts/02-permissions-who-can-do-what.md).

### Is there a separate administrator login?

**No.** An administrator is a staff account whose role has **Admin access** switched on. The same sign-in is used and the Administration pages add one more check. A technician who opens an administration address gets a 403 page. See [Permissions: who can do what](../concepts/02-permissions-who-can-do-what.md).

### Is the install-wide module switch an access control?

**No.** **Settings, General, Modules** hides menu entries and some module pages check it, but not every optional-module page does, so a typed address can still open for a role that holds the level. Use roles for access. See [Permissions: who can do what](../concepts/02-permissions-who-can-do-what.md).

### Can a portal login be given a staff role?

**Only a module-only role, and only an administrator can do it.** It opens that one module (for example Training) in the staff area. A role holding Departments, Tickets assets and docs, Assets or Admin access cannot be given to a portal login. See [Permissions: who can do what](../concepts/02-permissions-who-can-do-what.md).

### I changed a role and nothing happened. Why?

**Check the module switch for that module first, then whether the person has already reloaded.** Roles are checked on every request, so a change applies from the next click. Where a page enforces the install-wide switch, the switch wins. See [Permissions: who can do what](../concepts/02-permissions-who-can-do-what.md).

## API and Remote MCP

### Can I send my API key in the X-Api-Key header?

**No. That header was removed and gets a 401 that points at the token endpoint.** Create an API key (Client ID and secret) under Administration, API Keys, post them to `/api/v1/oauth/token` with `grant_type=client_credentials`, and send the access token as a Bearer token. The `?api_key=` query form is refused too. See [API authentication](../concepts/07-api-authentication.md) and [API: getting started](../110-api-getting-started.md).

### How long does an API access token last?

**600 seconds (10 minutes).** Ask for a new one when it expires and reuse it until then, because the token endpoint has its own limits. A user token (for a signed-in person, mainly the mobile app) has no fixed expiry and stops after 90 days without use. Remote MCP access tokens last 15 minutes. See [API authentication](../concepts/07-api-authentication.md).

### Does an API key act as an administrator?

**No.** It acts as a fixed, disabled, role-less service identity that cannot sign in, never an administrator. Its authority is its scopes and its department list. Some routes (`/credentials`, `/me`, `/notifications`, `/approvals` and others) are closed to keys and need a user token. See [API authentication](../concepts/07-api-authentication.md).

### Can I use the API for invoices or quotes?

**No.** The quote, invoice, expense and product REST paths answer 404. This edition has no billing. See [API authentication](../concepts/07-api-authentication.md).

### What is the API rate limit?

**300 requests a minute per token by default, set between 10 and 100,000 on the Redis page.** Over the limit the answer is 429 with `Retry-After`. Without Redis this limit is not enforced. Other routes have their own, lower limits, listed in [Facts and limits](facts-and-limits.md#api-and-rate-limits).

### Is /api/v2 the new API?

**No. It is a one-endpoint stub.** `GET /api/v2/workflow-runs` takes only a user token and is not in the OpenAPI document. Build integrations on `/api/v1`. See [API authentication](../concepts/07-api-authentication.md).

### Is Remote MCP read-only?

**Yes. It offers ten tools and all are marked read-only.** It cannot create, change or delete anything. Asset PINs, contact PINs, credentials and vault data are never selected. It is off until an administrator switches it on, and `RIVETIT_MCP_ENABLED=0` is a hard off. Treat ticket text as untrusted: an AI tool that reads it can be misled. See [Remote MCP](../concepts/08-remote-mcp.md).

### Does an MCP connection keep working if I remove the person's access?

**No. Every call is checked against the person's current role and departments.** Roles are never stored in a token. Revoking the connection, disabling the person or taking the module away ends it at the next call. See [Remote MCP](../concepts/08-remote-mcp.md).

### Does a webhook rule action send the V2 signature?

**No.** A normal webhook sends `X-Rivet-Signature-V2` and the older signature headers. The "send a webhook" action inside an event rule sends only the older headers, and only when a secret is set. A receiver that insists on V2 must be a normal webhook. See [Webhooks and event rules](../concepts/09-webhooks-and-event-rules.md).

### Can a webhook call a server inside my network?

**Only if that network is listed under Allowed internal networks.** Public addresses are allowed; private ranges only when listed; loopback and link-local addresses never. The address is checked when saved and on every attempt. `RIVETIT_WEBHOOK_ALLOW_PRIVATE=1` switches the test off and is for test setups only. See [Webhooks and event rules](../concepts/09-webhooks-and-event-rules.md).

### Do Slack and Teams need a public address?

**For two-way features, yes.** Slack events, interactive buttons and the `/ticket` command call RivetIT, and the Teams bot's messaging endpoint is called by Microsoft, so those addresses must be reachable over https from the internet. Posting a message to a Slack or Teams webhook only needs outbound access. The five addresses are `/slack_interactive.php`, `/slack_events.php`, `/slack_commands.php`, `/teams_bot.php` and `/teams_interactive.php` (the last is called by your own relay flow, not by Teams). Each one checks a Slack signature, a Bot Framework token or a relay token and answers 401 with an empty `{}` and no detail when it fails. See [Inbound endpoints, signing and public reachability](../101-webhooks-chat-and-notifications.md#inbound-endpoints-signing-and-public-reachability).

## Mail

### Why did an email not become a ticket?

**It was dropped as a duplicate or automatic mail, held, rate limited, or the sender is unknown and the mailbox does not queue unknown senders.** Search the sender in Maintenance, Email log; the detail names the rule. Held mail is on the Mail requests page and is never thrown away. See [Mail in and out](../concepts/10-mail-in-and-out.md).

### Can a stranger write into someone else's ticket by guessing the number?

**No.** For a reply the sender must be the ticket contact (exact address) or a contact of the same department, otherwise the message is held as "Not the ticket contact". Ticket numbers are sequential and appear in subjects, which is why this check exists. See [Mail in and out](../concepts/10-mail-in-and-out.md).

### What happens to a reply to a Closed ticket?

**It is not added.** Agents get a notification, and only the ticket's own contact (or a contact of the same department) is told to open a new ticket. The test is the status named **Closed**: a reply to a ticket in another counts-as-closed status (for example Unresolved) is added and reopens it. See [Mail in and out](../concepts/10-mail-in-and-out.md) and [Ticket lifecycle](../concepts/11-ticket-lifecycle.md).

### Is SPF checked on every incoming message?

**No. SPF is used only if you declared your mail server trusted, which is off by default.** On a default install, DKIM (and a trusted `Authentication-Results` header, if you listed a server) decide. If the sender's domain enforces DMARC and nothing aligned passed, the message is held as **Unauthenticated**. See [Mail in and out](../concepts/10-mail-in-and-out.md).

### Is mail dropped when sender checks fail?

**No. It is held on Mail requests, where an administrator converts it to a ticket or dismisses it.** Only auto-replies, bounces and duplicates are logged and not turned into tickets. See [Mail in and out](../concepts/10-mail-in-and-out.md).

### Does sending mail need the cron job?

**Yes.** Outgoing mail goes into a queue and a separate job (every 5 minutes as installed) sends it. It needs **Enable Cron Job** and an SMTP provider or host. With either missing, mail sits in the queue. See [Mail in and out](../concepts/10-mail-in-and-out.md) and [Scheduled jobs](../concepts/12-scheduled-jobs.md).

## Tickets and SLA

### Does Parked pause the SLA clock?

**No.** Parked only hides a ticket from dashboards, the default list, stat cards, overdue alerts and SLA warning or breach events. A parked ticket can breach its SLA unseen unless its status also ticks **Pauses the SLA clock**. See [Ticket lifecycle](../concepts/11-ticket-lifecycle.md).

### What does "Counts as closed" do?

**It makes a status behave like Closed for lists, counts and time stamps. It sends nothing.** No closing email, no rating request and no "closed" entry are created. Only the Resolve and Close actions (and the auto-close job) email the contact. See [Ticket lifecycle](../concepts/11-ticket-lifecycle.md).

### If I choose Resolved, does the ticket stay Resolved?

**No. In the app, the API and the board, choosing Resolved closes the ticket at once.** The auto-close setting (default 72 hours) matters only for tickets that sit in a status named Resolved some other way. See [Ticket lifecycle](../concepts/11-ticket-lifecycle.md).

### Why can't I close this ticket?

**An outtake form is unsigned or an outtake worksheet is not finalized.** Closing by hand, by the scheduler, by automation and by monitoring integrations all stop there; the scheduler leaves one internal note. See [Ticket lifecycle](../concepts/11-ticket-lifecycle.md).

### Are status ids the same on every install?

**No, so look statuses up by name.** The five built-in statuses are ids 1 to 5 on a standard install, but RivetIT finds Resolved and Closed by name. A customer reply moves an unclosed ticket to the status with id 2, which is Open on a standard install. See [Ticket lifecycle](../concepts/11-ticket-lifecycle.md).

### Why does the single Delete on a ticket do nothing?

**The ticket is closed.** The single Delete removes only tickets that are not closed. A ticket cannot be archived. See [Data retention: Archive, Trash and Delete](../concepts/14-data-retention-archive-trash-delete.md).

### Do rules run on tickets made in the portal?

**The older ticket rules do not.** They run on tickets created by email, an agent, the API or an RMM alert; tickets raised in the portal and recurring tickets do not run them. Event rules react to events whatever their source. See [Ticket lifecycle](../concepts/11-ticket-lifecycle.md).

## My to-do list

### Where is my to-do list?

**Work, My to-do, in the sidebar.** A red badge on the entry counts your overdue to-dos. The entry is for technician and administrator accounts with at least Read on Tickets, assets & docs; a module-only login does not see it, and there is no switch to turn it on. If the page says the list needs a database update, an administrator runs **Administration, Update** (the list needs database version 2.6.257 and RivetCore rc.83 or later). See [Your own to-do list](../20-projects-and-tasks.md#your-own-to-do-list).

### Can anyone else see my to-do list?

**No. A to-do is a private task that only its owner can open, and administrators cannot either.** Anyone else, the REST API included, gets "Task not found", as if it did not exist. Each to-do opens in the same pop-up as a project task (checklist, subtasks, comments, files, priority, labels). The board has the lanes To do, In progress, Back burner and Done; Back burner exists only for personal to-dos, and Blocked only for project tasks. See [Your own to-do list](../20-projects-and-tasks.md#your-own-to-do-list).

## Archive, Trash and Delete

### What is the difference between Archive, Trash and Delete?

**Archive hides a record and Restore brings it back. Delete is permanent for most records. Assets have a Trash step in between.** A few Deletes only archive: Knowledge Base articles, Knowledge Base categories and contracts. Modify is enough to archive and restore; Full is needed to delete. See [Data retention: Archive, Trash and Delete](../concepts/14-data-retention-archive-trash-delete.md).

### How long does an asset stay in the Trash?

**30 days, and that period is not a setting.** After 30 days the daily job revokes the agent and deletes the asset for good. If the asset still has a live agent and remote management is off, nothing is deleted and the Trash shows "waiting: reason" until it is fixed. See [Data retention: Archive, Trash and Delete](../concepts/14-data-retention-archive-trash-delete.md).

### I deleted a Knowledge Base article. Is it gone?

**No. Staff Delete archives it.** Only an administrator can remove an archived article for good, on the Archived articles page. A category Delete archives it and moves its articles to Uncategorized. See [Data retention: Archive, Trash and Delete](../concepts/14-data-retention-archive-trash-delete.md).

### Does log retention delete tickets?

**No.** Retention deletes log rows, finished jobs, old queued mail and similar housekeeping data. Tickets, documents and credentials are never removed by a timer. The only record a timer deletes is an asset left in the Trash for 30 days. See [Data retention: Archive, Trash and Delete](../concepts/14-data-retention-archive-trash-delete.md).

### Can I delete a department?

**The Delete Department button appears only on an archived department and needs Full. It is refused if the department has training records.** The server itself checks Full, department access and training records; it does not re-check the archived state. Deleting removes the department and its people, assets, documents, files, credentials, tickets and uploads, with no undo. Archive it instead if it has training records. See [Data retention: Archive, Trash and Delete](../concepts/14-data-retention-archive-trash-delete.md).

### Why are some Delete buttons missing?

**The buttons for people, locations, printers, network drives, software and vendors are hidden unless an administrator turns on "Allow permanent deletes of archived records".** The server still checks role and department either way. See [Data retention: Archive, Trash and Delete](../concepts/14-data-retention-archive-trash-delete.md).

## Backups, keys and the audit trail

### Is the key file in the backup?

**Never.** Neither backup kind contains the key file (`/etc/rivetit/keys.json`), `config.php` or the backup passphrase. Without a copy of the key file, secrets sealed with it (mail and API passwords, webhook and single sign-on secrets, two-factor seeds) cannot be opened after a restore. Keep an offline copy. See [Keys and escrow](../operators/07-keys-and-escrow.md) and [Backup formats](../operators/05-backup-formats.md).

### Is the in-app backup zip encrypted?

**Only its small manifest is.** The database dump and the uploads inside the zip are not encrypted. The server archive made by `backup.sh` is encrypted as a whole. Treat the in-app zip as sensitive data. See [Backup formats](../operators/05-backup-formats.md).

### Does a restore drill touch live data?

**No.** It imports the newest backup into a scratch database named `drill_*` using its own database account, checks it, drops the scratch database and records the result. See [Disaster recovery and the restore drill](../operators/06-disaster-recovery-and-drill.md).

### Can an administrator read vault passwords?

**Only through the reveal path, which is checked and audited.** It needs access to the department, a recent password check (15 minutes by default), an unlocked vault and room under the per-person cap (30 per 10 minutes); the audit entry never holds the value. Two limits: the company copy of the master key kept on the server means a database copy plus the server's key material can open the vault, and a passkey sign-in recovers the vault without a password. See [Encryption keys and the credential vault](../concepts/05-encryption-keys-and-the-vault.md).

### Is vault v3 on?

**No. It is off by default and is switched on from the server, never by an update.** Administration, Settings, Security shows whether it is on. See [Keys and escrow](../operators/07-keys-and-escrow.md).

### Can the audit log be edited?

**Not from the app, and edits to the audit trail show up as a broken chain.** The Audit log (plain activity log) has no tamper check; the Audit trail has a hash chain checked once a day (the daily check needs the cron job; **Verify now** works without it). Without a settings key the chain is plain SHA-256, so anyone with database write access can recompute it; with a key, an administrator with database and key access still can, which is why an optional copy to a file or syslog exists. See [The audit log and the hash chain](../concepts/06-audit-log-and-chain.md).

### Are the Audit log and the Audit trail the same thing?

**No.** The Audit log is the plain activity log (kept for **Activity log retention**). The Audit trail is the structured record of security events with the hash chain (kept for **Audit trail retention**). See [The audit log and the hash chain](../concepts/06-audit-log-and-chain.md).

### Does "Key changed" in the audit check mean tampering?

**No.** "Key changed" or "Key missing" means the settings key is not the one that sealed the chain. Restore the old key. "BROKEN" is the tamper finding. See [The audit log and the hash chain](../concepts/06-audit-log-and-chain.md).

### Does an update have an undo?

**No. Database steps are one-way, so the way back is the backup taken right before the update.** The restore replaces the database and uploads, not the code; putting the older code back is a manual git step. See [Upgrade and roll back](../operators/04-upgrade-and-rollback.md).

### Is the Update button the same as update.sh?

**No.** The Update page in Administration does the code and database steps as the web account. It cannot do the root-only steps (refreshing the root-owned tooling, the web server routes); the page shows "Server step required" when one is needed. `update.sh` takes a backup first and runs only from the root-owned copy. See [Upgrade and roll back](../operators/04-upgrade-and-rollback.md).

### Do I restore a backup straight onto a second server and switch everything on?

**No. Quarantine integrations first.** A restored database still carries live integration settings, queued mail and tokens, so a second server could send mail, poll the mailbox or call outside systems. The recovery page lists what to switch off before the checks pass. See [Disaster recovery and the restore drill](../operators/06-disaster-recovery-and-drill.md).

## Redis, cron and the server

### Does RivetIT need Redis?

**No, with three exceptions.** Without Redis live updates pause, the API rate limit is not enforced, job locks are skipped (two copies of a job can overlap) and some limits use a local counter. The "stay reachable" login-key cookie and the web sign-in throttle's account limit are kept in the database and keep working. Employee-API (mobile portal) sign-in is refused with 429 until Redis is back, the build host's failed-token counter refuses, and Remote MCP client metadata document fetches in "Any https website" mode are refused (not with a 429). Tickets, settings, passwords and files are never held only in Redis. See [Redis: what depends on it](../concepts/13-redis-what-depends-on-it.md).

### Does RivetIT need cron?

**Yes, and the switch is off in a new install.** The installer adds the cron line (every 5 minutes), but the main job does nothing until **Enable Cron Job** is on in Settings, Notifications. Mail, recurring tickets, reports, backups, domain and certificate refresh, training upkeep and retention all depend on it. See [Scheduled jobs](../concepts/12-scheduled-jobs.md).

### Why does the hourly backup job do nothing?

**With Enable Cron Job on, the main job builds the due backup and the standalone backup job stands aside.** That is expected. See [Scheduled jobs](../concepts/12-scheduled-jobs.md) and [Backup formats](../operators/05-backup-formats.md).

### Does the Docker image run every scheduled job?

**No. It runs three loops, each every 300 seconds: the main job, the outgoing mail queue and the ticket email parser.** Anything else needs its own runner, and the Docker setup has less protection than bare metal. See [Install with Docker Compose](../operators/01-install-docker.md) and [Scheduled jobs](../concepts/12-scheduled-jobs.md).

### Is Apache supported?

**Not by the installer.** The installer, hardening script and route check are for nginx. The program ships `.htaccess` files that deny the private folders, but how complete Apache support is has not been verified. See [Server hardening and web routes](../operators/03-hardening-and-web-routes.md).

### What does the version number mean?

**26.10.91 is the application release (year, month, build). The database has its own version, 2.6.257 in this release, with steps numbered 2.6.x.** Both appear on the Update page. See [Upgrade and roll back](../operators/04-upgrade-and-rollback.md).

## Endpoint agent

### What does the rollout percentage mean?

**It is not a share of the ring and not a schedule.** The ring (pilot or stable) first decides which devices may see the release. Each device then has a fixed bucket from 0 to 99 worked out from its id and the release version, and is offered the release when the bucket is below the percentage. Raising the percentage only adds devices. A pilot release left at the default 10 percent reaches only about one pilot device in ten. See [Agent updates and rollout](../concepts/16-agent-updates-and-rollout.md). The bucket formula is documented in the reference chapter; the code that applies it is in the RivetCore package, which this repository does not hold.

### A device failed an agent update. How do I get it to try again?

**Press Clear failed updates in that device's row, or Push the version from the device page.** A failed version is remembered per device and is not offered to it again. **Administration, Settings, Endpoint agent, Overview, Devices** shows "Update to X failed" with the reason under the agent version; **Clear failed updates** removes the device's failed versions, and the device is offered the version again at its next check-in if its ring and the rollout allow it. The **Agent update** line on the device page says why a device is not offered the newest agent and offers **Push X now** when the cause is the ring, the rollout percent, a failed mark or the minimum version. Neither screen is shown for revoked or retired devices. See [Agent updates and rollout](../concepts/16-agent-updates-and-rollout.md).

### Are agent update rings and patch rings the same?

**No.** Agent update rings (pilot, stable) decide who may be offered a new agent program. Patch rings are delays in days (pilot 0, broad 7, last 14) before operating system updates are approved automatically. See [Agent updates and rollout](../concepts/16-agent-updates-and-rollout.md) and [Patching](../53-patching-software-logs-and-hypervisors.md).

### Does a device link to an asset by hostname?

**Never by hostname alone.** It links automatically only when exactly one asset matches by serial number or MAC address, that asset belongs to the token's department and no other live device owns it. Every unclear case waits for approval. The **A device that matches no asset** setting applies only when nothing at all matched. See [Endpoint agent lifecycle](../concepts/15-endpoint-agent-lifecycle.md).

### A device says "pending approval". Is it broken?

**No. It is waiting for a person.** A pending device can check in and report but is offered no jobs until an administrator approves it. Rejecting it revokes its credential. See [Endpoint agent lifecycle](../concepts/15-endpoint-agent-lifecycle.md).

### How long does an enrollment token last and how many PCs can use it?

**It depends on where you made it.** The token form defaults to 24 hours and 1 use; the department installer card defaults to 72 hours and 25 uses; the Add device page defaults to 1 machine and 24 hours, and the "several PCs" switch sets 25. The ceiling is **Longest enrollment token life** (default 72 hours, up to 720), and a token can be used 1 to 5000 times. See [Endpoint agent lifecycle](../concepts/15-endpoint-agent-lifecycle.md).

### Is Windows patch installation proven?

**No.** The project states that the Windows install path has never been run on a real machine (the read-only scan has). Dry run first, then one machine in the pilot ring. The same applies to Windows software installs and the MSI installer. See [Endpoint agent lifecycle](../concepts/15-endpoint-agent-lifecycle.md).

### Why was a script job refused or expired?

**Jobs expire if not started (default 3600 seconds), and a risky job is offered once.** The agent also refuses a job whose signature, expiry or device binding is wrong, or whose execution context it cannot provide. A job for a context the device did not announce is refused at queue time. See [Endpoint agent lifecycle](../concepts/15-endpoint-agent-lifecycle.md).

### Does rotating the signing key affect agents?

**Yes: every agent rejects new jobs until each device is enrolled again, and update manifests use the same key.** Do not rotate it casually. See [Endpoint agent lifecycle](../concepts/15-endpoint-agent-lifecycle.md) and [Agent updates and rollout](../concepts/16-agent-updates-and-rollout.md).

## Training and the kiosk

### Does the kiosk need an account?

**No.** An administrator sets the device up once; employees find their name and type a personal 6-digit PIN. The device is trusted through a secret link stored as a cookie, and no staff session stays on a kiosk. See [Training and the kiosk](../concepts/17-training-and-the-kiosk.md).

### What happens after wrong PINs?

**5 wrong PINs lock the person for 15 minutes and the 10th wrong PIN locks them until an administrator unlocks them (defaults).** One device pauses for 10 minutes after 15 wrong PINs in 10 minutes, and all devices pause for 10 minutes after 40, so a busy shift start can lock everyone out. See [Training and the kiosk](../concepts/17-training-and-the-kiosk.md).

### What breaks every training PIN?

**Rotating the settings encryption key in `config.php`.** Every PIN hash, setup code and setup slip is derived from it, so all PINs and setup codes become invalid. Device cookies stay valid. See [Training and the kiosk](../concepts/17-training-and-the-kiosk.md).

### Why does the kiosk say it is off or the device is not set up?

**The device was revoked or expired, its asset changed, or the database updates the kiosk needs are missing.** Without the 2.6.93 and 2.6.94 steps the kiosk answers 404 as if it were off. Use **New start URL** or set the device up again. See [Training and the kiosk](../concepts/17-training-and-the-kiosk.md).

### What can someone see when they scan a certificate QR code?

**Only the name, course, issue and expiry dates, the certificate number and the status.** The page `/verify/` needs no sign-in, starts no session, sets no cookie and runs no JavaScript. It answers Valid, Expiring soon, Expired or Revoked, or Not found for an unknown code. It is limited to 240 checks a minute overall and 20 a minute per visitor, and an administrator can switch it off, after which every printed QR code shows "Not available". See [Training and the kiosk](../concepts/17-training-and-the-kiosk.md#checking-a-certificate-from-its-qr-code).

### Do printed QR codes stop working if the settings key changes?

**No, they keep verifying; reprints are the problem.** The page looks up a stored hash of the code, so printed codes stay valid. A reprint cannot rebuild the code, so it has no QR code. See [Training and the kiosk](../concepts/17-training-and-the-kiosk.md#checking-a-certificate-from-its-qr-code).

## Portal and guest links

### Who sees what in the portal?

**A contact sees their own tickets, devices and the knowledge base. The primary contact and technical contacts also see the department's tickets, assets, contacts and more.** Portal users have no roles or modules; what they see follows their department, flags and portal role. See [Employee portal and guest links](../concepts/04-portal-and-guest-access.md).

### Does a guest link need a login?

**No, and whoever has the link can use it.** Each link opens exactly one record (one ticket, one shared file, one approval, one form). Ticket links never expire; shared items and report links do. Treat a link like a password. See [Employee portal and guest links](../concepts/04-portal-and-guest-access.md).

### Can a guest decline an approval?

**No. The guest link can only approve.** A second click does nothing. Mail scanners that open links can also answer an approval or use up a "view once" share, so prefer an expiry over "view once" for recipients behind a scanner. See [Employee portal and guest links](../concepts/04-portal-and-guest-access.md).

## The product itself

### Is there billing, invoicing, payroll or CRM?

**No billing, invoices, payments, expenses or accounting. Payroll and CRM are switched off and not offered.** Saving the Modules page forces billing, ticket charges, payroll and CRM off, and the menu entries stay hidden. Two caveats for accuracy: the program still contains payroll administration pages and CRM pages (pipeline, opportunities, campaigns, segments). They do not check the module switch. The payroll pages open by typed address for administrators; the CRM pages open by typed address for staff whose role holds Sales at Read or more (the Technician role starts with Sales at Modify). Whether they work correctly in this edition is not verified, so do not rely on them. The old billing tables still exist in the database schema, but no screen reads them. See [Facts and limits](facts-and-limits.md#what-is-not-in-this-edition).

### Do Price Quotes replace invoices?

**They replace the quote screens only, and they are not billing.** A price quote is a record you keep and print, with statuses Draft, Sent, Accepted and Declined. It creates no invoice, takes no payment, applies no tax and talks to no accounting system. See [Price quotes](../35-price-quotes.md).

### Is a "client" the same as a "department"?

**Yes.** The screen says Department. The code, database and API say `client` (`client_id`). In an API response or log line, "client" means department. See [Architecture and the life of a request](../concepts/01-architecture-and-request-lifecycle.md).

### Does the Credentials page store passwords in plain text?

**No.** Credential fields are encrypted with the vault master key (AES-128-CBC in the default vault, AES-256-GCM in vault v3). Showing one is a controlled act and the audit entry never holds the value. See [Encryption keys and the credential vault](../concepts/05-encryption-keys-and-the-vault.md).

### Is RivetIT ISO certified?

**No. RivetIT holds no certification and has had no independent security review.** The Security and trust page says so, and the project's wording rules forbid phrases such as "ISO 27001 certified" (a test scans the page for a fixed list of them). What exists is a self-assessment (3 controls enforced and tested, 15 partial, 2 gaps in this release) and a gap analysis of the 93 ISO 27001 Annex A controls: 15 automated by the install tooling, 15 supported by the application, and 63 that are your organisation's own policy, people or facilities work. The nightly security notes come from reading the code; no live system was contacted, and the only runtime check was a loopback test with PHP's built-in server, and the one shipped note records tools that were not executed. See [How the trust page maps to ISO 27001](../82-audit-compliance-and-trust.md#how-the-trust-page-maps-to-iso-27001-and-what-is-not-claimed).

### Where do I find the settings behind an answer?

**Each concept page links to the settings reference chapter for every setting it names.** Start at the [settings reference index](../reference/README.md) or the [glossary](glossary.md).

## Related guides

- [Facts and limits](facts-and-limits.md)
- [Troubleshooting](troubleshooting.md)
- [Glossary](glossary.md)
- [Architecture and the life of a request](../concepts/01-architecture-and-request-lifecycle.md)
