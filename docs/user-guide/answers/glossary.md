# Glossary

Every product term in RivetIT beta 26.10.91 with a one-line definition and a link to the page that explains it. Terms are in alphabetical order. Where the screen and the code use different words, both are given.

## In one minute

RivetIT uses a few words in a special way: a **Department** is what the code calls a client, a **ring** can mean two unrelated things, and **Parked**, **Counts as closed** and **Pauses the SLA clock** are three separate switches on a ticket status. Look the word up here first; the linked page has the detail and the settings.

## Terms

| Term | Meaning | Page |
|---|---|---|
| Access (tab) | The part of a user's form where departments are ticked. No ticks means every department | [Permissions: who can do what](../concepts/02-permissions-who-can-do-what.md) |
| Active sessions | The list on Account, Security of every browser signed in, with address, browser and last seen; each can be signed out | [Sign-in and sessions](../concepts/03-sign-in-and-sessions.md) |
| Admin access | The switch on a role that makes its users administrators. There is no separate administrator login | [Permissions: who can do what](../concepts/02-permissions-who-can-do-what.md) |
| Administrator | A staff account whose role has Admin access. Level 3 on every module and every department | [Permissions: who can do what](../concepts/02-permissions-who-can-do-what.md) |
| Agent (person) | A staff member who works tickets. Also called a technician. Not the endpoint agent | [Users, roles and department logins](../80-users-roles-and-department-logins.md) |
| Agent (endpoint) | The small program on a managed Windows or Linux computer that reports and takes jobs. Also "endpoint agent" | [Endpoint agent lifecycle](../concepts/15-endpoint-agent-lifecycle.md) |
| Agent update line | A line on the device page, filled in after the page opens, that says whether the device is offered the newest endpoint agent and, when not, why. It shows **Push X now** for four causes (ring, rollout percent, failed mark, minimum version). Needs RivetCore rc.83 or later | [Agent updates and rollout](../concepts/16-agent-updates-and-rollout.md) |
| Agent updates | The switch and releases that offer new endpoint agent versions to devices | [Agent updates and rollout](../concepts/16-agent-updates-and-rollout.md) |
| Alerting | The endpoint feature (off by default) for thresholds, maintenance windows, dependencies, storm control and escalation | [Settings reference: endpoints and RMM](../reference/08-endpoints-and-rmm-b.md) |
| API key | A Client ID plus a secret created under Administration, API Keys, for programs. Swapped for a 10-minute access token. Never acts as a person | [API authentication](../concepts/07-api-authentication.md) |
| Approval (catalog) | A step that must be agreed before a service-catalog request is released; the ticket waits in Pending Approval or On Hold | [Ticket lifecycle](../concepts/11-ticket-lifecycle.md) |
| Approval (task) | An approval attached to a project task, answered by a guest link or in the app; blocks completing the task until approved | [Employee portal and guest links](../concepts/04-portal-and-guest-access.md) |
| Approval (script run) | A second person agreeing to an endpoint script run; nobody approves their own request; lapses after 48 hours by default | [Endpoint agent lifecycle](../concepts/15-endpoint-agent-lifecycle.md) |
| Archive | Hides a record and can be undone with Restore. Needs Modify | [Data retention: Archive, Trash and Delete](../concepts/14-data-retention-archive-trash-delete.md) |
| Archived articles page | Where an administrator restores or permanently removes Knowledge Base articles that staff "deleted" | [Data retention: Archive, Trash and Delete](../concepts/14-data-retention-archive-trash-delete.md) |
| Asset | A tracked item (computer, phone, printer and so on). Deleting moves it to the Trash | [Assets](../32-assets.md) |
| Audit chain | The hash chain that locks each Audit trail entry to the one before it, so an edit, deletion or reorder shows as BROKEN | [The audit log and the hash chain](../concepts/06-audit-log-and-chain.md) |
| Audit log | The plain activity log. No tamper check. Kept for Activity log retention | [The audit log and the hash chain](../concepts/06-audit-log-and-chain.md) |
| Audit trail | The structured record of security events (sign-ins, setting changes, credential reveals, key changes) with the hash chain | [The audit log and the hash chain](../concepts/06-audit-log-and-chain.md) |
| Bounce (NDR) | A delivery failure report received in the mailbox; logged, never turned into a ticket | [Mail in and out](../concepts/10-mail-in-and-out.md) |
| Back Burner | The lane of a personal to-do for items you are parking. It replaces Blocked, which exists only for project tasks | [Projects and tasks](../20-projects-and-tasks.md#your-own-to-do-list) |
| Bucket | A device's fixed number 0 to 99 for one agent release, worked out from the device id and the version (formula not verified in this repository); the device is offered the release when the bucket is below the rollout percentage | [Agent updates and rollout](../concepts/16-agent-updates-and-rollout.md) |
| Build host | A machine that builds the endpoint agent in Docker and uploads the files to the server | [Agent build host](../operators/11-agent-build-host.md) |
| Check-in | The agent's regular call to RivetIT: it reports and asks for work. Default every 300 seconds (the stored default) | [Endpoint agent lifecycle](../concepts/15-endpoint-agent-lifecycle.md) |
| Client | The code, database and API name for a Department (`client_id`) | [Architecture and the life of a request](../concepts/01-architecture-and-request-lifecycle.md) |
| Client ID | The public half of an API key | [API authentication](../concepts/07-api-authentication.md) |
| Company copy (vault) | The master key of the credential vault kept sealed on the server, used to recover a vault for a returning user or a passkey sign-in | [Encryption keys and the credential vault](../concepts/05-encryption-keys-and-the-vault.md) |
| Company single sign-on | Signing in through Microsoft Entra, OpenID Connect or Odoo instead of a local password | [Sign-in and sessions](../concepts/03-sign-in-and-sessions.md) |
| Contact | A person record inside a Department. A portal login is tied to one contact. Also called Person | [Departments and people](../22-departments-and-people.md) |
| Counts as closed | A status switch: the ticket leaves open lists and counts like Closed. Sends no email and no rating request | [Ticket lifecycle](../concepts/11-ticket-lifecycle.md) |
| Credential | A stored login on the Credentials page, kept in the vault | [Encryption keys and the credential vault](../concepts/05-encryption-keys-and-the-vault.md) |
| Cron | The server's clock that starts RivetIT's background scripts. The main script runs every 5 minutes and needs Enable Cron Job on | [Scheduled jobs](../concepts/12-scheduled-jobs.md) |
| Cron Manager | The Scheduled jobs page where an administrator sees and edits the schedule of each script | [Scheduled jobs](../concepts/12-scheduled-jobs.md) |
| CSAT | Customer satisfaction rating, 1 to 5 with an optional comment, asked for when a ticket is closed | [Problems, changes and CSAT](../13-problems-changes-and-csat.md) |
| Dead letter | A queued job that used all its tries; shown as "Failed for good" on the Job queue page | [Scheduled jobs](../concepts/12-scheduled-jobs.md) |
| Delete | Permanent for most records. For Knowledge Base articles and categories and for contracts it only archives; assets go to the Trash first | [Data retention: Archive, Trash and Delete](../concepts/14-data-retention-archive-trash-delete.md) |
| Department | The screen name for a customer or business unit that owns people, assets, documents and tickets. The code and API say client | [Departments and people](../22-departments-and-people.md) |
| Department login | A portal sign-in tied to one contact in one department | [Employee portal and guest links](../concepts/04-portal-and-guest-access.md) |
| Device (endpoint) | A computer enrolled with the endpoint agent, linked to an asset | [Endpoint agent lifecycle](../concepts/15-endpoint-agent-lifecycle.md) |
| Device credential | The secret an enrolled agent holds (the 64 characters, 365 days and the `401` answers are not verified in this repository: they live in RivetCore, and the Facts and limits page says the same); only its hash is stored | [Endpoint agent lifecycle](../concepts/15-endpoint-agent-lifecycle.md) |
| Door | This guide's word for one way into RivetIT: staff, portal, guest, kiosk, or API and Remote MCP | [Architecture and the life of a request](../concepts/01-architecture-and-request-lifecycle.md) |
| Drill | See Restore drill | [Disaster recovery and the restore drill](../operators/06-disaster-recovery-and-drill.md) |
| Edition baseline | A security-control baseline file checked by a developer script; operators do not need it | [CLI reference](../operators/08-cli-reference.md) |
| Enable Cron Job | The setting (Settings, Notifications) that lets the main script do anything. Off in a new installation | [Scheduled jobs](../concepts/12-scheduled-jobs.md) |
| Enrollment token | A one-time-shown token tied to one department and ring that lets an installer enrol a computer | [Endpoint agent lifecycle](../concepts/15-endpoint-agent-lifecycle.md) |
| Escrow | The separate safe copies of the key file, the settings key and the backup passphrase | [Keys and escrow](../operators/07-keys-and-escrow.md) |
| Event | A named fact such as `ticket.created`, announced on the event bus | [Webhooks and event rules](../concepts/09-webhooks-and-event-rules.md) |
| Event rule | "When this event happens and these conditions are true, do this action". Has a loop guard and a per-minute limit | [Webhooks and event rules](../concepts/09-webhooks-and-event-rules.md) |
| Execution context | Who the agent runs a job as: System (default), Restricted or Current user | [Endpoint agent lifecycle](../concepts/15-endpoint-agent-lifecycle.md) |
| Failed for good | The Job queue status of a job that used all its tries | [Scheduled jobs](../concepts/12-scheduled-jobs.md) |
| Fleet link | An MDM link (up to 5000 uses, up to 90 days) that enrols many kiosk tablets | [Training and the kiosk](../concepts/17-training-and-the-kiosk.md) |
| Fails open, fails closed | A guard that lets requests through when its helper (Redis) is down is "open"; one that refuses is "closed". Three paths fail closed: employee-API sign-in (429), the endpoint build host's failed-token counter (429), and Remote MCP client metadata document fetches when the policy is "Any https website" (refused with "fetch limits unavailable"; "Only the hosts listed" mode uses a local counter) | [Redis: what depends on it](../concepts/13-redis-what-depends-on-it.md) |
| Full | Permission level 3: also deletes | [Permissions: who can do what](../concepts/02-permissions-who-can-do-what.md) |
| Guest link | A long random address that opens exactly one record without a sign-in | [Employee portal and guest links](../concepts/04-portal-and-guest-access.md) |
| Held (mail) | A message waiting on Mail requests for a person. The code calls it quarantined | [Mail in and out](../concepts/10-mail-in-and-out.md) |
| Identity link | A link between a provider's user and a RivetIT agent, for external-provider Remote MCP and company sign-in | [Remote MCP](../concepts/08-remote-mcp.md) |
| Idle timeout | Minutes without activity before a session ends. Default 480 | [Sign-in and sessions](../concepts/03-sign-in-and-sessions.md) |
| Intake | The path by which email becomes tickets and replies | [Mail in and out](../concepts/10-mail-in-and-out.md) |
| Job (agent) | A signed instruction queued for an endpoint agent; expires if not started | [Endpoint agent lifecycle](../concepts/15-endpoint-agent-lifecycle.md) |
| Job queue | The database queue for webhook deliveries, event-rule actions and chat sync, with retries | [Scheduled jobs](../concepts/12-scheduled-jobs.md) |
| Key file | `/etc/rivetit/keys.json`; holds the encryption keys by id. Never in a backup | [Keys and escrow](../operators/07-keys-and-escrow.md) |
| Key id (kid) | The name of one key in the key file; sealed values read `v3:<key id>:...` | [Encryption keys and the credential vault](../concepts/05-encryption-keys-and-the-vault.md) |
| Kiosk | A shared iPad or PC browser, set up once by an administrator, where employees take training with a name and a 6-digit PIN | [Training and the kiosk](../concepts/17-training-and-the-kiosk.md) |
| Knowledge base (KB) | The article library for staff and portal users | [Knowledge base](../30-knowledge-base.md) |
| Ledger (training) | The hash chain that locks every training record event to the one before it | [Training and the kiosk](../concepts/17-training-and-the-kiosk.md) |
| Legacy settings key | The older key from install time kept in `config.php` (`$config_settings_enc_key`); becomes key `k1` | [Encryption keys and the credential vault](../concepts/05-encryption-keys-and-the-vault.md) |
| Level | One of None, Read, Modify, Full (0 to 3) a role holds for a module | [Permissions: who can do what](../concepts/02-permissions-who-can-do-what.md) |
| Login key | An optional secret in the sign-in address that hides staff sign-in. Department logins are not affected | [Sign-in and sessions](../concepts/03-sign-in-and-sessions.md) |
| Mail request | A held message on the Mail requests page, convertible to a ticket or dismissible | [Mail in and out](../concepts/10-mail-in-and-out.md) |
| MCP (Model Context Protocol) | A standard way for an AI tool to call tools on another system. RivetIT's server is read-only | [Remote MCP](../concepts/08-remote-mcp.md) |
| Modify | Permission level 2: adds, edits, archives and restores | [Permissions: who can do what](../concepts/02-permissions-who-can-do-what.md) |
| Module | A part of RivetIT a role holds a level for. Also an install-wide switch for optional parts (Training, Knowledge Base, Remote MCP and others). The two are separate | [Permissions: who can do what](../concepts/02-permissions-who-can-do-what.md) |
| Module-only login | A non-administrator role holding none of Departments, Tickets assets and docs, Assets; fenced to its own modules | [Permissions: who can do what](../concepts/02-permissions-who-can-do-what.md) |
| My to-do | Your private list under Work in the sidebar. Each to-do is a task only its owner can open (administrators cannot), with List, Board, Schedule and Calendar views | [Projects and tasks](../20-projects-and-tasks.md#your-own-to-do-list) |
| Outtake | The equipment-return form and worksheet that must be signed or finalized before a ticket can close | [Ticket lifecycle](../concepts/11-ticket-lifecycle.md) |
| Parked | A status switch that hides a ticket from dashboards, the default list and alerts while keeping it unresolved. Does not pause the SLA clock | [Ticket lifecycle](../concepts/11-ticket-lifecycle.md) |
| Passkey | A sign-in credential held by a browser or device, used without a password. It signs staff in without a code but does not count for the two-factor rule | [Sign-in and sessions](../concepts/03-sign-in-and-sessions.md) |
| Patch ring | A delay in days (pilot 0, broad 7, last 14) before operating system updates are approved automatically. Not an agent update ring | [Patching](../53-patching-software-logs-and-hypervisors.md) |
| Pauses the SLA clock | A status switch that stops the SLA clock; the paused business time is added to the due times on resume | [Ticket lifecycle](../concepts/11-ticket-lifecycle.md) |
| Pending device | A device that enrolled but has not been approved; it can check in but is offered no jobs | [Endpoint agent lifecycle](../concepts/15-endpoint-agent-lifecycle.md) |
| Person | See Contact | [Departments and people](../22-departments-and-people.md) |
| PIN (training) | A personal 6-digit code used at the kiosk; stored as a keyed hash | [Training and the kiosk](../concepts/17-training-and-the-kiosk.md) |
| Portal | The signed-in web site for employees and department leads | [Employee portal and guest links](../concepts/04-portal-and-guest-access.md) |
| Portal role | None, supervisor or manager on a portal contact; decides training visibility | [Employee portal and guest links](../concepts/04-portal-and-guest-access.md) |
| Price quote | A small record of a price for a department (Draft, Sent, Accepted, Declined). It is not an invoice and not billing | [Price quotes](../35-price-quotes.md) |
| Primary contact, technical contact | Flags on a contact that let a portal person see the department's tickets, assets and more | [Employee portal and guest links](../concepts/04-portal-and-guest-access.md) |
| Quarantine (mail) | The code's word for held mail; also the `ITFlow-Quarantine` mailbox folder for messages that failed processing 3 times ("set aside") | [Mail in and out](../concepts/10-mail-in-and-out.md) |
| Read | Permission level 1: view | [Permissions: who can do what](../concepts/02-permissions-who-can-do-what.md) |
| Recovery code | One of ten single-use codes that replace an authenticator code | [Sign-in and sessions](../concepts/03-sign-in-and-sessions.md) |
| Redis | An optional in-memory store used for live updates, rate limits and job locks. Holds nothing that cannot be rebuilt | [Redis: what depends on it](../concepts/13-redis-what-depends-on-it.md) |
| Release channel | Production (branch `production`) or Beta; decides which code the Update page follows | [Upgrade and roll back](../operators/04-upgrade-and-rollback.md) |
| Remember me | See Trusted device | [Sign-in and sessions](../concepts/03-sign-in-and-sessions.md) |
| Remote MCP | The read-only `/mcp` service that lets an AI tool read RivetIT for a person who approved it | [Remote MCP](../concepts/08-remote-mcp.md) |
| Restore drill | A nightly proof that the newest backup restores: it imports into a scratch database, checks it, deletes it. Never touches live data | [Disaster recovery and the restore drill](../operators/06-disaster-recovery-and-drill.md) |
| Rewrap | Re-sealing stored values with the active key after a key rotation | [Keys and escrow](../operators/07-keys-and-escrow.md) |
| Ring (agent update) | Pilot or stable: decides which devices may be offered a release. Not a share of devices | [Agent updates and rollout](../concepts/16-agent-updates-and-rollout.md) |
| Ring (patch) | See Patch ring | [Patching](../53-patching-software-logs-and-hypervisors.md) |
| RMM | Remote monitoring and management: the endpoint agent features | [Managed devices overview and alerts](../50-managed-devices-overview-and-alerts.md) |
| Role | One set of levels per module plus the Admin access switch; every staff person has exactly one | [Users, roles and department logins](../80-users-roles-and-department-logins.md) |
| Rollout percentage | The share of a release's eligible devices, by fixed bucket, that is offered it. 0 offers nobody, 100 everybody | [Agent updates and rollout](../concepts/16-agent-updates-and-rollout.md) |
| Scope (API) | A permission on an API key, `api:<resource>:read`, `write` or `delete` | [API authentication](../concepts/07-api-authentication.md) |
| Service URL | The https address the endpoint agent talks to | [Administration: endpoint agent](../56-administration-endpoint-agent.md) |
| Session | The signed-in state kept in a cookie; ends at the idle or maximum limit | [Sign-in and sessions](../concepts/03-sign-in-and-sessions.md) |
| Set aside (mail) | A message that failed processing 3 times and is parked in its own folder | [Mail in and out](../concepts/10-mail-in-and-out.md) |
| Setup slip | A printed sheet with an 8-digit code that lets a person set their first kiosk PIN | [Training and the kiosk](../concepts/17-training-and-the-kiosk.md) |
| Settings key | See Legacy settings key | [Keys and escrow](../operators/07-keys-and-escrow.md) |
| Share (guest) | A link to a document, file or login with an expiry and optionally one view | [Employee portal and guest links](../concepts/04-portal-and-guest-access.md) |
| SLA | The due times for first response and resolution, counted in business hours if a calendar is set | [Ticket lifecycle](../concepts/11-ticket-lifecycle.md) |
| SLA calendar | Business hours and holidays used to count SLA time | [Ticketing set-up](../92-ticketing-setup-templates-and-categories.md) |
| SLA exempt | A category whose tickets have no SLA policy and no due dates | [Ticket lifecycle](../concepts/11-ticket-lifecycle.md) |
| SLA policy | Response and resolution targets in minutes by priority | [Ticket lifecycle](../concepts/11-ticket-lifecycle.md) |
| Staff | People who work in the agent and administration areas | [Permissions: who can do what](../concepts/02-permissions-who-can-do-what.md) |
| Status | A ticket's state; each has the switches Counts as closed, Pauses the SLA clock and Parked | [Ticket lifecycle](../concepts/11-ticket-lifecycle.md) |
| Step-up | Asking for the password again before a credential reveal after 15 minutes without one | [Encryption keys and the credential vault](../concepts/05-encryption-keys-and-the-vault.md) |
| Technician | A staff person (agent). Also the name of a starting role | [Permissions: who can do what](../concepts/02-permissions-who-can-do-what.md) |
| TOTP | The 6-digit authenticator-app code (time-based) | [Sign-in and sessions](../concepts/03-sign-in-and-sessions.md) |
| Trash (asset) | Where a deleted asset waits 30 days before it is deleted for good | [Data retention: Archive, Trash and Delete](../concepts/14-data-retention-archive-trash-delete.md) |
| Trusted device | A browser holding a long-lived cookie ("Stay signed in") that replaces the second-factor code, except for administrators and vault users unless allowed | [Sign-in and sessions](../concepts/03-sign-in-and-sessions.md) |
| User token | An API token for a signed-in person (mainly the mobile app) that acts as that person | [API authentication](../concepts/07-api-authentication.md) |
| v3 | The sealed-value format `v3:<key id>:...` (AES-256-GCM), and the name of the optional newer vault format | [Encryption keys and the credential vault](../concepts/05-encryption-keys-and-the-vault.md) |
| Vault | The encrypted store behind the Credentials page | [Encryption keys and the credential vault](../concepts/05-encryption-keys-and-the-vault.md) |
| Vault master key | The key that encrypts every credential field in the default vault | [Encryption keys and the credential vault](../concepts/05-encryption-keys-and-the-vault.md) |
| Webhook | A signed message RivetIT sends to an address you choose when an event happens, retried up to 5 times | [Webhooks and event rules](../concepts/09-webhooks-and-event-rules.md) |
| Worksheet | A form with a drawn signature, opened by a guest link, for example equipment return | [Employee portal and guest links](../concepts/04-portal-and-guest-access.md) |

## Related guides

- [Facts and limits](facts-and-limits.md)
- [FAQ: questions people often get wrong](faq.md)
- [Troubleshooting](troubleshooting.md)
- [Settings reference](../reference/README.md)
