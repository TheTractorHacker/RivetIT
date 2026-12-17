# Facts and limits

One page of exact numbers, defaults, limits and names for RivetIT beta 26.10.91. Use it to check an answer before you give it. Every row was checked against the code or against a concept page that was checked against the code. Where a row could not be confirmed in this repository it says "not verified".

## In one minute

Most limits in RivetIT are either a setting an administrator can change or a fixed value in the program. The **Where it can change** column says which. "Fixed" means no screen, setting or environment variable changes it. A number marked "default" is what a new installation starts with; an older installation may have changed it.

## How to read the tables

- **Value** gives the default first, then the allowed range and the unit.
- **At the limit** facts (what happens when you hit the number) are written in the value cell.
- **Source page** is the guide page that explains the fact and links to the settings reference chapter for each setting.
- Times are minutes unless a unit is written. "Per address" means per client network address as RivetIT sees it; an IPv6 address counts as its /64 network in the PHP guards only; the nginx limits and fail2ban use the full address.

## Versions and requirements

| Fact | Value | Where it can change | Source page |
|---|---|---|---|
| Application version | beta 26.10.91 | Each release | [Upgrade and roll back](../operators/04-upgrade-and-rollback.md) |
| Database version | 2.6.257. Steps are numbered 2.6.x. One run of the database update applies every pending step | Each release | [Upgrade and roll back](../operators/04-upgrade-and-rollback.md) |
| Release channels | Production (follows the git branch `production`, called `main` before) or Beta | Administration, Maintenance, Update, card Release channel | [Upgrade and roll back](../operators/04-upgrade-and-rollback.md) |
| PHP | The setup page checks for 8.2.0 or newer. The bare-metal installer installs 8.5. The Docker image uses 8.5 | Server | [Install on a server](../operators/02-install-baremetal.md) |
| PHP extensions the setup page checks | mysqli, intl, curl, mbstring, gd, xml. The installer also adds zip and bcmath (the Docker image builds mysqli, pdo_mysql, gd, intl, zip, bcmath, opcache, mbstring and curl) | Server | [Install on a server](../operators/02-install-baremetal.md) |
| Operating system for the installer | Ubuntu or Debian only; the scripts stop on other systems | Fixed | [Install on a server](../operators/02-install-baremetal.md) |
| Database server | MariaDB (bare-metal installer), MariaDB 11 (Docker image). The application also accepts MySQL | Server | [Architecture and the life of a request](../concepts/01-architecture-and-request-lifecycle.md) |
| Web server | nginx has an installer, hardening script and route check. Apache has none of these; the program ships `.htaccess` files and how complete they are is not verified | Server | [Server hardening and web routes](../operators/03-hardening-and-web-routes.md) |
| Docker | Two containers (web with PHP, nginx, Redis and three scheduler loops; MariaDB 11). Web port 8080 on 127.0.0.1 by default | `.env`: `APP_PORT`, `APP_BIND` | [Install with Docker Compose](../operators/01-install-docker.md) |
| Docker protections | No login rate limit in the container's nginx, no `disable_functions`, no fail2ban. The setup wizard is open to anyone who can reach the port until setup finishes | Put a reverse proxy in front | [Install with Docker Compose](../operators/01-install-docker.md) |
| Health pages | `/health/live.php` answers `{"status":"ok"}`. `/health/ready.php` answers 200 `ready` when the database answers and the schema version is at least the code's version, otherwise 503 `not_ready`. The `checks` object has database, schema and redis. Redis is reported but never makes the answer 503. The finer check is run by RivetCore (not verified here) | Fixed | [Architecture and the life of a request](../concepts/01-architecture-and-request-lifecycle.md) |
| Product name for the department | The screen says **Department**; the code, database and API say `client` | Fixed | [Architecture and the life of a request](../concepts/01-architecture-and-request-lifecycle.md) |

## Server limits

| Fact | Value | Where it can change | Source page |
|---|---|---|---|
| Largest upload (nginx and PHP) | 500 MB per file and per request. Raise nginx and PHP together | Server settings from the installer | [Architecture and the life of a request](../concepts/01-architecture-and-request-lifecycle.md) |
| PHP memory per request | 256 MB | Server settings from the installer | [Architecture and the life of a request](../concepts/01-architecture-and-request-lifecycle.md) |
| Longest page run | 300 seconds for most pages and the API. MCP, OAuth and OIDC routes use nginx's default fastcgi read timeout (60 seconds) | Server settings | [Architecture and the life of a request](../concepts/01-architecture-and-request-lifecycle.md) |
| nginx limit on the sign-in and setup pages | 5 POSTs a minute per full client address (an IPv6 /64 is not grouped here), burst of 3, on `/login.php` and `/setup.php` only. The answer is nginx's default error status (503), which fail2ban does not count. Not present in the Docker image | Server | [Server hardening and web routes](../operators/03-hardening-and-web-routes.md) |
| fail2ban | Counts only 401, 403 and 429 answers to POSTs on the sign-in and post pages | Server | [Server hardening and web routes](../operators/03-hardening-and-web-routes.md) |
| Redis location | 127.0.0.1 port 6380 (the system's own Redis stays on 6379). Order: `RIVETIT_REDIS_*` environment variables, then `/etc/rivetit/redis.env`, then the Redis page, then the default; each field is decided on its own | Environment, file or Administration, Maintenance, Redis | [Redis: what depends on it](../concepts/13-redis-what-depends-on-it.md) |
| Redis memory | 256 MB, `volatile-lru`, no saving to disk, loopback only (bare metal). The Docker image sets no memory limit | `/etc/redis-rivetit/redis.conf`, Redis page | [Redis: what depends on it](../concepts/13-redis-what-depends-on-it.md) |
| Redis warning in the app | One in-app notice at most once an hour; after a dismissal not raised again for 7 days | Fixed | [Redis: what depends on it](../concepts/13-redis-what-depends-on-it.md) |
| Redis down: what fails closed | Three paths refuse while Redis is unavailable: employee-API sign-in (`portal_auth`, 30 a minute per address, 429), the endpoint build host's failed-token counter (20 failed tokens a minute per address, 429) and the Remote MCP client metadata document fetch in "Any https website" mode (refused as a failed fetch with "fetch limits unavailable", not as a 429). Everything else keeps working, with limits counted a different way or not enforced | Fixed | [Redis: what depends on it](../concepts/13-redis-what-depends-on-it.md) |
| Main cron entry | Every 5 minutes. Does nothing until **Enable Cron Job** is on (off in a new installation) | Settings, Notifications, Enable Cron Job | [Scheduled jobs](../concepts/12-scheduled-jobs.md) |
| Docker scheduler | Three loops, each every 300 seconds: main job, outgoing mail queue, ticket email parser. Other scripts need their own runner | Container setup | [Scheduled jobs](../concepts/12-scheduled-jobs.md) |
| Scheduled jobs the Cron Manager page describes | 23 scripts | Each release | [Scheduled jobs](../concepts/12-scheduled-jobs.md) |
| Run now button | 3 starts per job per minute. Nine jobs have no button (each flagged `run_now` false): main job, outgoing mail queue, ticket email parser, Outlook calendar sync, CRM reminders, task reminders, service catalog approvals, Quality integration worker, scheduled reports. The others can be started | Fixed | [Scheduled jobs](../concepts/12-scheduled-jobs.md) |
| Job queue | Retry waits 1, 5, 30, then 120 minutes (not verified here: the wait times are in the RivetCore package). Webhook delivery 5 tries, event-rule action 3, chat sync 3; then "Failed for good". The main cron runs 50 jobs for up to 25 seconds per run; the integration worker cron 50 jobs for up to 50 seconds; the Run button on the Job queue page 50 jobs for 20 seconds; the after-response pass 10 jobs for 8 seconds. Completed jobs older than 30 days are removed by a button on the Job queue page, not automatically | Fixed (retry buttons on the Job queue page) | [Scheduled jobs](../concepts/12-scheduled-jobs.md) |
| Lock expiry for cron scripts | 5 minutes (mailbox parser, integration worker; Redis lock only), 5 minutes for the mail queue's Redis lock plus a lock file removed as stale after 10 minutes, 10 minutes (most small jobs), 15 minutes (build check, certificate refresh), 30 minutes (main job, domain refresh, Training daily), 1 hour (backup, Odoo sync). With Redis off the Redis lock is skipped; the mail queue's file lock still applies. The Quality worker and the Training worker use an operating-system file lock (flock) instead of a timed Redis lock; it is held only while the script runs and is unaffected by Redis | Fixed | [Scheduled jobs](../concepts/12-scheduled-jobs.md) |

## Sign-in and sessions

| Fact | Value | Where it can change | Source page |
|---|---|---|---|
| Staff password minimum length | 12 by default, range 12 to 128; a lower value is raised to 12 and a higher one is clamped to 128. A password is also refused when it is longer than 1024 characters, or when it is exactly the person's name, username, e-mail address or the part of the e-mail before the @. There are no other composition rules (no required digits, symbols or mixed case). The same minimum applies to portal passwords a person sets or resets. A portal password set by an administrator is not checked against the 12-character policy. The Department logins page requires at least 8 characters for a password an administrator types, on create and on every new password; the contact add and edit forms apply no length check, and only level 3 can type one. The New User and Edit User forms show the configured staff minimum in their hint (they printed a fixed 8 in older builds). A typed portal password lets whoever knows it sign in to the portal as that contact | Sign-in policy, **Minimum length** | [Sign-in and sessions](../concepts/03-sign-in-and-sessions.md) |
| Breached-password check | Off by default; when on, it checks a range of known breached passwords and lets the password through if the check cannot run | Sign-in policy | [Sign-in and sessions](../concepts/03-sign-in-and-sessions.md) |
| Who must use two-factor | Nobody (default), Administrators, or All agents | Sign-in policy, **Who must use two-factor** | [Sign-in and sessions](../concepts/03-sign-in-and-sessions.md) |
| Two-factor grace period | 7 days by default, 0 to 90. The per-user "require two-factor" flag has no grace period | Sign-in policy, **Grace period** | [Sign-in and sessions](../concepts/03-sign-in-and-sessions.md) |
| Authenticator code | 6 digits, 30-second step; the step before and after are also accepted; a code works once | Fixed | [Sign-in and sessions](../concepts/03-sign-in-and-sessions.md) |
| Recovery codes | 10 single-use codes, each 10 characters shown as `xxxxx-xxxxx`; only a hash is stored; a new set cancels the old; the sign-in screen shows the count only when 3 or fewer remain | Fixed | [Sign-in and sessions](../concepts/03-sign-in-and-sessions.md) |
| Passkeys and the two-factor rule | A passkey signs staff in without a code, but the "who must use two-factor" rule counts only an authenticator app | Fixed | [Sign-in and sessions](../concepts/03-sign-in-and-sessions.md) |
| Idle timeout | 480 minutes (8 hours); range 5 to 129600 | Sign-in policy, **Idle timeout** | [Sign-in and sessions](../concepts/03-sign-in-and-sessions.md) |
| Maximum session length | 20160 minutes (14 days); range 60 to 129600 (90 days). The shorter of the two limits ends the session. Background polling is not activity | Settings, Security, card **Security**, field **Maximum session length** | [Sign-in and sessions](../concepts/03-sign-in-and-sessions.md) |
| Trusted device ("Stay signed in") | Lifetime is the field **2FA Remember Me Expire**, at least 30 days. It never replaces the code for administrators or vault users unless **Allow remember-me to skip two-factor for administrators and users with vault access** is on (off by default). It can also restore a session after an idle or maximum-length sign-out | Settings, Security: card **Security** (**2FA Remember Me Expire**); card **Sign-in policy** (the remember-me switch) | [Sign-in and sessions](../concepts/03-sign-in-and-sessions.md) |
| Active sessions list | Rows are removed after 30 quiet days. A password change by a staff user signs out every session and deletes every remember-me token | Fixed | [Sign-in and sessions](../concepts/03-sign-in-and-sessions.md) |
| Address lockout (web sign-in) | 15 failed sign-ins from one address in 10 minutes, or 60 across an IPv6 /64. Applies to POST only, so the page still opens. Answer is 429 "Your IP address has been blocked due to repeated failed login attempts. Please try again later." with no `Retry-After`. An address that signed in to the same account before is let through to the account's own limits | Fixed | [Sign-in and sessions](../concepts/03-sign-in-and-sessions.md) |
| Sign-in throttle (web) | 30 password attempts per address in 5 minutes; 10 per account and address; 60 password failures per account; 10 wrong second-factor codes per account. Answer is 429 "Too many sign-in attempts. Please wait a few minutes and try again." with `Retry-After` | Fixed | [Sign-in and sessions](../concepts/03-sign-in-and-sessions.md) |
| Second-factor step lifetime | 2 minutes for staff, 5 minutes for department logins (each wrong code restarts the window); department logins also end after 5 wrong codes | Fixed | [Sign-in and sessions](../concepts/03-sign-in-and-sessions.md) |
| Mobile app and API sign-in failures | In 5 minutes: 5 per account and address, 25 per address (100 if some account has signed in from it), 25 per account. Delay of up to 1.5 seconds after the 4th failure | Fixed | [API authentication](../concepts/07-api-authentication.md) |
| Passkey sign-in | Not covered by the address lockout, the throttle or the second-factor limit; a bad assertion writes a "Login Failed" row | Fixed | [Sign-in and sessions](../concepts/03-sign-in-and-sessions.md) |
| Login key | When on, staff sign-in is hidden; the "stay reachable" cookie after sign-out lasts 15 minutes. Department logins are not affected | Login key setting | [Sign-in and sessions](../concepts/03-sign-in-and-sessions.md) |
| Single sign-on transactions | OpenID Connect and Odoo: 5 minutes, single use, PKCE. Entra: single-use state and nonce, no 5-minute limit, no PKCE. Starting an OpenID Connect sign-in: 20 per address per minute | Fixed | [Sign-in and sessions](../concepts/03-sign-in-and-sessions.md) |
| Pending role choice at sign-in | 120 seconds | Fixed | [Sign-in and sessions](../concepts/03-sign-in-and-sessions.md) |
| Cookie flags | Session cookie is HttpOnly and SameSite Lax. It is Secure when `$config_https_only` is TRUE in config.php (the default written by setup). While it is true, sign-in over plain http is refused | Edit `$config_https_only` in config.php; there is no screen for it | [Sign-in and sessions](../concepts/03-sign-in-and-sessions.md) |

## Permissions

| Fact | Value | Where it can change | Source page |
|---|---|---|---|
| Permission levels | 0 None, 1 Read, 2 Modify, 3 Full. An administrator resolves to 3 everywhere. A code comment that says levels run 0 to 2 is out of date | Administration, Roles | [Permissions: who can do what](../concepts/02-permissions-who-can-do-what.md) |
| What each level means | Read views; Modify adds and edits (and archives and restores); Full also deletes and a few extra actions | Administration, Roles | [Permissions: who can do what](../concepts/02-permissions-who-can-do-what.md) |
| Switch-style modules | Reporting, RMM alerts, Acknowledge RMM alerts, RMM sync, RMM remote connect, RMM final approval ask only "above zero" and show as Off or On. RMM execution control stops at 2; RMM devices treats 3 as 2 | Administration, Roles | [Permissions: who can do what](../concepts/02-permissions-who-can-do-what.md) |
| Roles at the start | Administrator (Admin access), Technician (Departments, Tickets assets and docs, Credentials, Sales, Knowledge base, Assets at Modify; no Reporting), Accountant (Departments, Tickets assets and docs, Sales, Assets at Read; Financial at Modify; Reporting on) | Administration, Roles | [Permissions: who can do what](../concepts/02-permissions-who-can-do-what.md) |
| Department ticks | No ticks means every department. Some ticks mean only those. A record with no department is open to any staff member who passes the role check. Training is the exception: at Read and Modify no ticks means nobody | Users, Edit, Access | [Permissions: who can do what](../concepts/02-permissions-who-can-do-what.md) |
| Module-only login | A non-administrator role holding none of Departments, Tickets assets and docs, Assets at Read or above. Fenced to its modules' pages, account pages and notifications; other pages answer 403 | Administration, Roles | [Permissions: who can do what](../concepts/02-permissions-who-can-do-what.md) |
| Administration pages | Need Admin access on the role; no separate administrator login. A technician gets 403 | Administration, Roles | [Permissions: who can do what](../concepts/02-permissions-who-can-do-what.md) |
| Last administrator role | The last administrator role that still has an active user cannot lose admin access or be archived | Fixed | [Permissions: who can do what](../concepts/02-permissions-who-can-do-what.md) |
| Install-wide module switch | Hides menu entries and is enforced by some pages only. Do not use it as access control | Settings, General, Modules | [Permissions: who can do what](../concepts/02-permissions-who-can-do-what.md) |
| Role checks apply | On every request, so a change applies from the person's next click | n/a | [Permissions: who can do what](../concepts/02-permissions-who-can-do-what.md) |

## API and rate limits

| Fact | Value | Where it can change | Source page |
|---|---|---|---|
| API credential kinds | API key (Client ID plus secret, becomes an access token) or user token (a signed-in person). They are not interchangeable | Administration, API Keys | [API authentication](../concepts/07-api-authentication.md) |
| Legacy `X-Api-Key` header | Not accepted. Answer 401 pointing at `/oauth/token` | Fixed | [API authentication](../concepts/07-api-authentication.md) |
| Access token life (API key) | 600 seconds | Fixed | [API authentication](../concepts/07-api-authentication.md) |
| User token life | No fixed expiry. Stops after 90 days without use (the next call deletes it), on sign-out, or when the account is disabled or archived | Fixed | [API authentication](../concepts/07-api-authentication.md) |
| Secrets per key | At most two active secrets, so a secret can be replaced with an overlap | Administration, API Keys | [API authentication](../concepts/07-api-authentication.md) |
| Scope shape | `api:<resource>:read`, `:write`, `:delete`. GET and HEAD need read; POST, PUT and PATCH need write; DELETE needs delete. Write does not include read. No wildcard. A route with no scope is refused with 403 | Key's access options | [API authentication](../concepts/07-api-authentication.md) |
| Routes closed to API keys | `/credentials`, `/me`, `/notifications`, `/approvals`, `/endpoint_devices`, `/service_catalog`, `/workflow_tasks`, `/hr_requests`, `/automation_rules` answer 403 | Fixed | [API authentication](../concepts/07-api-authentication.md) |
| Default API rate | 300 requests a minute per token; range 10 to 100,000. Fixed window. Over the limit: 429 with `Retry-After`. Not enforced while Redis is down | Administration, Maintenance, Redis, **Requests per minute, per token** | [API authentication](../concepts/07-api-authentication.md) |
| Rate for training, employee, department and integration routes with a key | `/lms`, `/employees`, `/departments` and `/integrations`: 600 a minute per API key, fixed. All other routes with a key: the configurable per-token limit above (default 300) | Fixed | [API authentication](../concepts/07-api-authentication.md) |
| Token endpoint limits | 30 a minute per address; 10 a minute per Client ID and address; 120 a minute per key after the secret is right; failures 20 in 10 minutes per address and 8 in 10 minutes per Client ID and address; rejected access tokens 60 a minute per address | Fixed | [API authentication](../concepts/07-api-authentication.md) |
| `/auth` sign-in | 30 a minute per address, plus the failed-attempt limits above. The lockout answers 429 "Too many failed attempts. Try again in 5 minutes." without `Retry-After` | Fixed | [API authentication](../concepts/07-api-authentication.md) |
| Employee app (`/portal_auth`) | 30 a minute per address. With Redis down every sign-in is refused with 429. Other employee routes 120 a minute per token | Fixed | [API authentication](../concepts/07-api-authentication.md) |
| Other unauthenticated routes | `/branding` and `/openapi` and `/docs`: 60 a minute per address; `/csat`: 60 in 5 minutes; crash reports (anonymous): 20 in 5 minutes and 100 a day per address, 200 in 10 minutes and 2,000 a day for the install | Fixed | [API authentication](../concepts/07-api-authentication.md) |
| Rate limit exemption list | Setting `CONST_API_RATE_LIMIT_ALLOWLIST` in `config.php`; compares the real connecting address, never a forwarded header | `config.php` | [API authentication](../concepts/07-api-authentication.md) |
| Cross-origin browser calls | Refused unless same origin or listed in `RIVETIT_API_CORS_ORIGINS`. Native apps are not affected | Server environment | [API authentication](../concepts/07-api-authentication.md) |
| API version 2 | A stub. One endpoint, `GET /api/v2/workflow-runs`, user tokens only, needs Departments at Read, no rate limit, not in the OpenAPI document. Build on `/api/v1` | Fixed | [API authentication](../concepts/07-api-authentication.md) |
| Billing endpoints | Quotes, invoices, expenses and products paths answer 404 | Fixed | [API authentication](../concepts/07-api-authentication.md) |
| Remote MCP tools | Ten tools, all read-only. Searches return at most 25 rows. `rivetit_get_ticket` returns the 10 most recent replies | Fixed | [Remote MCP](../concepts/08-remote-mcp.md) |
| Remote MCP rate | 60 calls a minute per person (all of that person's connections share it); not enforced while Redis is down | Fixed | [Remote MCP](../concepts/08-remote-mcp.md) |
| Remote MCP lifetimes | Authorization code 60 seconds, single use. Access token 15 minutes. Refresh token 30 days, single use (using one twice revokes the connection). Connection 180 days. Request body at most 65,536 bytes | Fixed | [Remote MCP](../concepts/08-remote-mcp.md) |
| Remote MCP switch | Off until an administrator switches it on. `RIVETIT_MCP_ENABLED=0` is a hard off that no setting can undo | Administration, Settings, Remote MCP, or **Enable Remote MCP** on the Modules page; server environment | [Remote MCP](../concepts/08-remote-mcp.md) |
| Remote MCP self-registration | 30 requests an hour and 10 successes an hour per address, 60 requests an hour for the install, 500 self-registered apps in all | Fixed (the switch is a setting) | [Remote MCP](../concepts/08-remote-mcp.md) |

## Webhooks and event rules

| Fact | Value | Where it can change | Source page |
|---|---|---|---|
| Event name format | Lower case letters, digits, dots and underscores, up to 150 characters; patterns such as `ticket.*` or `*` | Fixed | [Webhooks and event rules](../concepts/09-webhooks-and-event-rules.md) |
| Webhook delivery tries | 5. Waits 1, 5, 30, then 120 minutes. Success is any answer 200 to 299. After the fifth failure the job is a dead letter, retryable by hand on the Job queue page | Fixed | [Webhooks and event rules](../concepts/09-webhooks-and-event-rules.md) |
| Webhook attempt time | 10 seconds; redirects are not followed; TLS is always verified; plain `http://` is refused unless allowed on that webhook | Per webhook | [Webhooks and event rules](../concepts/09-webhooks-and-event-rules.md) |
| Webhook destinations | Public addresses; private ranges only inside **Allowed internal networks**; loopback and link-local never. `RIVETIT_WEBHOOK_ALLOW_PRIVATE=1` switches the test off and is for test setups only | Webhooks page; server environment | [Webhooks and event rules](../concepts/09-webhooks-and-event-rules.md) |
| Webhook signature | `X-Rivet-Signature-V2` (`t=...,v1=...` over "timestamp.body"), plus the older `X-ITFlow-Signature` and `X-RivetIT-Signature`. Refuse a timestamp more than 5 minutes off | Fixed | [Webhooks and event rules](../concepts/09-webhooks-and-event-rules.md) |
| Delivery log | The first 1,000 characters of the reply are kept | Fixed | [Webhooks and event rules](../concepts/09-webhooks-and-event-rules.md) |
| Event rule limits | At most 20 conditions per rule; chain no longer than 3 rules; 30 runs a minute by default (1 to 1,000) per rule; 3 tries per action waiting 1 then 5 minutes | Per rule | [Webhooks and event rules](../concepts/09-webhooks-and-event-rules.md) |
| Rule "send a webhook" action | Does not refuse plain `http://`; waits 10 seconds; reads at most 1 MiB; signs with the older headers only, when a secret is set; never sends the V2 signature | Fixed | [Webhooks and event rules](../concepts/09-webhooks-and-event-rules.md) |
| Rules that run RMM scripts | Off by default | Allow rules to run RMM scripts | [Webhooks and event rules](../concepts/09-webhooks-and-event-rules.md) |
| Slack and Teams requests to RivetIT | Slack signature must verify and be within 5 minutes; an accepted signature is remembered for 10 minutes. Teams relay timestamp within 5 minutes. Chat endpoints must be reachable from the internet over https | Chat page | [Webhooks, chat and notifications](../101-webhooks-chat-and-notifications.md) |

## Mail

| Fact | Value | Where it can change | Source page |
|---|---|---|---|
| Mailbox poll and queue send | Each every 5 minutes as installed. Reader needs **Email-to-ticket parsing** on; sender needs **Enable Cron Job** and an SMTP provider or host | Settings; Scheduled jobs | [Mail in and out](../concepts/10-mail-in-and-out.md) |
| Mail poller silent alert | Raised when a mailbox is not polled for 15 minutes (a setting) while parsing is on | Mailbox settings | [Mail in and out](../concepts/10-mail-in-and-out.md) |
| Incoming attachments | 25 MB per file and 50 MB per message by default; larger files are not imported. Inline images up to 1 MB are embedded. The virus scan, if on and its scanner is down, lets the file through | Intake limits; Virus scan | [Mail in and out](../concepts/10-mail-in-and-out.md) |
| Reply matching | Message-ID chain first, then a `[PREFIX-123]` tag, then a subject at least 95% like an unresolved ticket of the same department created in the last 7 days (known contact or routed domain, subject longer than 10 characters) | Ticket prefix setting | [Mail in and out](../concepts/10-mail-in-and-out.md) |
| Reply to a ticket in the status named Closed | Not added; agents are notified. A reply to any other ticket is added and the ticket moves to the status with id 2 (Open on a standard install) | Fixed | [Mail in and out](../concepts/10-mail-in-and-out.md) |
| Mail set aside after failures | 3 failures (**Failures before quarantine**); roughly 10 to 15 minutes at the 5-minute schedule | Mailbox settings | [Mail in and out](../concepts/10-mail-in-and-out.md) |
| Held mail "Rate limited" | A sender who sends more than **Messages per sender per hour** (default 20, range 1 to 100000) has the extra mail held as "rate limited". At most 50 such messages per sender are stored per hour. The flood alert is once per sender per alert window (6 hours by default) | Intake limits | [Mail in and out](../concepts/10-mail-in-and-out.md) |
| Held mail body | Rate limited and authentication holds keep the first 20000 characters and no attachments; attachments are recovered from the stored original when converted | Fixed | [Mail in and out](../concepts/10-mail-in-and-out.md) |
| DNS error holds | Re-checked when DNS works; gives up after 7 days ("DNS error (gave up)"); administrator alert at most once an hour | Fixed | [Mail in and out](../concepts/10-mail-in-and-out.md) |
| SPF | Used only if the mail server is declared trusted (off by default) | Mailbox settings | [Mail in and out](../concepts/10-mail-in-and-out.md) |
| Outgoing mail retries | Waits 5, 15, 60 and 240 minutes before attempts 2 to 5; after the fifth the row is exhausted and one "Outbound email gave up" alert is raised. Rows stuck in sending over 10 minutes return to the queue | Fixed | [Mail in and out](../concepts/10-mail-in-and-out.md) |
| Outgoing mail speed | 120 messages a minute by default (setting `outbound_rate_per_min`) | Setting | [Mail in and out](../concepts/10-mail-in-and-out.md) |
| Never retried | Invalid sender or recipient address, or a recipient domain with no MX record | Fixed (`--no-mx-validation` on the command line skips the MX check) | [Mail in and out](../concepts/10-mail-in-and-out.md) |
| Stale unsent mail | With only an SMTP host set (no provider), mail unsent for more than 48 hours is cancelled | Fixed | [Mail in and out](../concepts/10-mail-in-and-out.md) |
| Queued mail history | Removed 90 days after it was queued, whatever its status | Fixed | [Data retention: Archive, Trash and Delete](../concepts/14-data-retention-archive-trash-delete.md) |
| Password reset e-mails | Link valid up to 1 hour and works once; cron clears pending links on each run. At most 3 per account in 15 minutes, 20 requests per address in 15 minutes, and no second e-mail within 2 minutes | Fixed | [Portal and guest access](../concepts/04-portal-and-guest-access.md) |

## Tickets and SLA

| Fact | Value | Where it can change | Source page |
|---|---|---|---|
| Built-in statuses | New, Open, On Hold, Resolved, Closed (ids 1 to 5). Statuses 1 to 5 cannot be deleted (the server refuses). The edit form locks their name and hides Inactive for them, but the server does not enforce that on a hand-made request. Unresolved (id 6) is created by the setup of a new installation and by a database update on an older one, and behaves like one you made | Administration, ticket statuses | [Ticket lifecycle](../concepts/11-ticket-lifecycle.md) |
| Status switches | **Counts as closed**, **Pauses the SLA clock**, **Parked**. Independent. Only an administrator sets Parked | Ticket statuses | [Ticket lifecycle](../concepts/11-ticket-lifecycle.md) |
| Auto-close resolved tickets | **Number of hours to auto close resolved tickets**, default 72. Applies to tickets still sitting in a status named Resolved. Skipped (with an internal note) while an outtake is incomplete | Ticket Settings | [Ticket lifecycle](../concepts/11-ticket-lifecycle.md) |
| Choosing Resolved in the app | Closes the ticket at once (status Closed). Resolved is not a resting state | Fixed | [Ticket lifecycle](../concepts/11-ticket-lifecycle.md) |
| SLA warning | `ticket.sla_warning` fires once a clock passes 80% used. The 80% is fixed in the program and no screen changes it. `ticket.sla_breached` fires once per ticket and clock. Both fire only for open, unparked tickets and only while an enabled webhook or event rule listens | Fixed | [Ticket lifecycle](../concepts/11-ticket-lifecycle.md) |
| SLA priorities | Targets are set per tier for Low, Medium and High. A ticket whose priority is neither Low nor Medium uses the High tier targets | SLA policies | [Ticket lifecycle](../concepts/11-ticket-lifecycle.md) |
| SLA without a calendar | The clock runs around the clock | SLA business hours calendars | [Ticket lifecycle](../concepts/11-ticket-lifecycle.md) |
| CSAT reminder | One reminder if a Closed ticket has no rating after the set days (default 3); never a second | Ticket Settings | [Ticket lifecycle](../concepts/11-ticket-lifecycle.md) |
| CSAT rating | 1 to 5 plus an optional comment of up to 1000 characters; the first rating wins | Enable CSAT ratings | [Portal and guest access](../concepts/04-portal-and-guest-access.md) |
| Event rule loop guard | A rule runs once per chain; chains stop at 3 rules | Fixed | [Ticket lifecycle](../concepts/11-ticket-lifecycle.md) |
| Approvals | Held in status Pending Approval if one exists, else On Hold. Reminders, escalation and time-outs run only when the **Approval worker** is on (off by default) | Administration, Service Catalog | [Ticket lifecycle](../concepts/11-ticket-lifecycle.md) |
| Single ticket Delete | Removes only a ticket that is not closed; does nothing for a closed one. A ticket cannot be archived | Fixed | [Data retention: Archive, Trash and Delete](../concepts/14-data-retention-archive-trash-delete.md) |

## Files and uploads

| Fact | Value | Where it can change | Source page |
|---|---|---|---|
| Ceiling for any upload | 500 MB per file, also the nginx and PHP limit above | Server settings | [Architecture and the life of a request](../concepts/01-architecture-and-request-lifecycle.md) |
| Stored file names | Random 32 hex characters plus the extension; the original name is not used for the stored file | Fixed | [Data retention: Archive, Trash and Delete](../concepts/14-data-retention-archive-trash-delete.md) |
| Ticket attachments (e-mail) | Extensions allowed: jpg, jpeg, gif, png, webp, pdf, txt, md, doc, docx, csv, xls, xlsx, xlsm, zip, tar, gz | Fixed | [Mail in and out](../concepts/10-mail-in-and-out.md) |
| Ticket attachments (web app) | Uploaded by an agent (**Add attachment**) or in a portal reply. Extensions allowed: jpg, jpeg, gif, png, webp, pdf, txt, md, doc, docx, odt, csv, xls, xlsx, ods, pptx, odp, zip, tar, gz, xml, msg, json, wav, mp3, ogg, mov, mp4, av1, ovpn. Inline editor images: jpg, jpeg, gif, png, webp | Fixed | [Mail in and out](../concepts/10-mail-in-and-out.md) |
| Pictures (avatars, asset, contact, location and rack pictures) | jpg, jpeg, gif, png, webp only | Fixed | [Assets](../32-assets.md) |
| Files page | A longer list than tickets, including office, audio, video and some configuration file types; a file with another extension is skipped and the page says how many were skipped | Fixed | [Networks, racks, services, contracts and files](../34-networks-racks-services-contracts-files.md) |
| Project task attachments | 25 MB per file, lowered further by the PHP upload limit | Fixed | [Projects and tasks](../20-projects-and-tasks.md) |
| Knowledge Base imports | docx, pdf and html or htm files; editor images jpg, jpeg, gif, png, webp | Fixed | [Knowledge base](../30-knowledge-base.md) |
| Uploads and backups folders | Not served directly: a direct address answers 404. Private files are handed out by a page that checks access | Server routes | [Architecture and the life of a request](../concepts/01-architecture-and-request-lifecycle.md) |
| Trash bulk action | Up to 200 selected assets at once | Fixed | [Data retention: Archive, Trash and Delete](../concepts/14-data-retention-archive-trash-delete.md) |

## Backups and keys

| Fact | Value | Where it can change | Source page |
|---|---|---|---|
| Two backup kinds | In-app zip (Backups page or scheduler) and server archive (`backup.sh` as root). Different tools restore each | n/a | [Backup formats](../operators/05-backup-formats.md) |
| In-app zip encryption | Only a small manifest is encrypted. The database dump and uploads inside the zip are not | Fixed | [Backup formats](../operators/05-backup-formats.md) |
| Server archive encryption | Everything is encrypted; file `backup-<database>-<UTC timestamp>.tar.gz.enc`, root-only (mode 600), with a `.sha256` file | Fixed | [Backup formats](../operators/05-backup-formats.md) |
| Backup passphrase | 16 characters or more; required, backup buttons stay disabled without it | Backups page | [Backup formats](../operators/05-backup-formats.md) |
| Automatic in-app backups | Off by default. Frequency Daily or Weekly (Sunday); the "Sunday" label is misleading because the code builds one per calendar week at the first run that finds none due | Backups page | [Backup formats](../operators/05-backup-formats.md) |
| Backups kept | **Keep last N backups** 7 by default, 1 to 90. A zip the restore tools would refuse does not use a slot | Backups page | [Backup formats](../operators/05-backup-formats.md) |
| Manual backup speed | 3 builds a minute per administrator (when Redis is up) | Fixed | [Backup formats](../operators/05-backup-formats.md) |
| Server archive retention | `--retention-days` default 14; the newest restorable archive of each installation is always kept. Off-site retention default is the same number, but the example file sets 30 | Command option; `/etc/itflow/offsite.conf` | [Disaster recovery and the restore drill](../operators/06-disaster-recovery-and-drill.md) |
| Never inside a backup | `config.php`, the key file, the backup passphrase, Redis, web server and database configuration, agent program files, the `backups/rmm-state/` cache. The in-app zip also leaves out the rows of the raw device metric samples table | Fixed | [Backup formats](../operators/05-backup-formats.md) |
| Backup and drill timers | About 02:30 (up to 10 minutes random delay) and about 03:30 (up to 5 minutes), server local time; the in-app zip drill runs at 03:45 by cron | Timer units | [Disaster recovery and the restore drill](../operators/06-disaster-recovery-and-drill.md) |
| Backup exit codes | 3 off-site copy failed; 4 no table snapshot; 5 dump refused by the restore filter (archive marked unrestorable); 6 dump check did not finish. Default dump-check time limit 1800 seconds (`RIVETIT_BACKUP_DUMP_CHECK_TIMEOUT`) | Environment | [Backup formats](../operators/05-backup-formats.md) |
| Restore drill | Uses a scratch database named `drill_*`, never live data. Row counts of 24 core tables within **Row-count tolerance %** (default 5, slack of 2 rows) | Backups page, Restore drill card | [Disaster recovery and the restore drill](../operators/06-disaster-recovery-and-drill.md) |
| Backup stale alert | **Backup stale after (hours)**, default 26 | Backups page | [Disaster recovery and the restore drill](../operators/06-disaster-recovery-and-drill.md) |
| Compliance check on restores | "A restore was proven in the last 35 days" | Fixed | [Disaster recovery and the restore drill](../operators/06-disaster-recovery-and-drill.md) |
| Key file | `/etc/rivetit/keys.json`, owner root, group web server, mode 0640, outside the web root. Lookup order: `$config_keyfile`, then `RIVETIT_KEYFILE`, then the default | `config.php`, environment | [Keys and escrow](../operators/07-keys-and-escrow.md) |
| Sealed value format | `v3:<key id>:...`, AES-256-GCM. Older `ENC2:` and `ENC:` values stay readable. The legacy settings key becomes key `k1` | Fixed | [Encryption keys and the vault](../concepts/05-encryption-keys-and-the-vault.md) |
| Key rotation reminder | The panel warns when the active key is 12 months old | Fixed | [Keys and escrow](../operators/07-keys-and-escrow.md) |
| Key file backups | Every change copies the previous file to `keys.json.bak-N`; they hold key material; `status` warns while they exist | Delete after confirming | [Keys and escrow](../operators/07-keys-and-escrow.md) |
| Vault master key (default vault) | AES-128-CBC; each user's personal copy uses PBKDF2 with 100000 rounds | Fixed | [Encryption keys and the vault](../concepts/05-encryption-keys-and-the-vault.md) |
| Vault v3 | Off by default; switched on from the server, never by an update. AES-256-GCM, Argon2id user wraps | Server command | [Keys and escrow](../operators/07-keys-and-escrow.md) |
| Vault password step-up | After 15 minutes without a password check (0 to 1440; 0 never asks). Five wrong tries in 5 minutes per session lock the step | Sign-in policy, **Ask for the password again after (minutes)** | [Encryption keys and the vault](../concepts/05-encryption-keys-and-the-vault.md) |
| Vault reveal cap | 30 per user per 10 minutes (1 to 1000); an export larger than the room left is refused whole | Sign-in policy, **Reveal limit (per user, per 10 minutes)** | [Encryption keys and the vault](../concepts/05-encryption-keys-and-the-vault.md) |
| Master key display | Five wrong tries in 15 minutes lock the form; each display is logged and notified | Fixed | [Encryption keys and the vault](../concepts/05-encryption-keys-and-the-vault.md) |
| Audit trail | Hash chain (HMAC-SHA-256 with a key derived from the settings key). Checked daily and on demand. Copy to a file or syslog is off by default | Administration, Compliance | [The audit log and the hash chain](../concepts/06-audit-log-and-chain.md) |

## Agent and updates

| Fact | Value | Where it can change | Source page |
|---|---|---|---|
| Endpoint agent service | Off until an administrator switches on **Turn on the endpoint agent service** and sets an https **Service URL**. Module off answers `503 module_disabled`; if the gate's state file is missing or stale, `403 forbidden` | Administration, Endpoint agent | [Endpoint agent lifecycle](../concepts/15-endpoint-agent-lifecycle.md) |
| Agent traffic | https only; plain http is refused with `426 tls_required` (documented; the check lives in the RivetCore package, not verified here) | `EA_ALLOW_INSECURE_HTTP` (tests only) | [Endpoint agent lifecycle](../concepts/15-endpoint-agent-lifecycle.md) |
| Enrollment token | Shown once, only a hash stored. Token form defaults to 24 hours and 1 use; the department installer card defaults to 72 hours and 25 uses; ceiling **Longest enrollment token life** default 72 hours, up to 720; 1 to 5000 uses | Add device; Endpoint agent settings | [Endpoint agent lifecycle](../concepts/15-endpoint-agent-lifecycle.md) |
| Enrollment failures | Per address 10 failures or 60 attempts in 600 seconds, then 429 with a 600-second retry delay (not verified in this repository: RivetCore). Kept in the database, so it holds without Redis | Fixed | [Endpoint agent lifecycle](../concepts/15-endpoint-agent-lifecycle.md) |
| Device credential | Only a hash is stored. 64 characters, 365 days validity and the `401 revoked`, `401 invalid_token` and `401 expired` answers: not verified in this repository (RivetCore) | Revoke, retire, rotate on the device page | [Endpoint agent lifecycle](../concepts/15-endpoint-agent-lifecycle.md) |
| Check-in interval | 300 seconds by default. The global setting form allows 30 to 3600; a device policy allows 60 to 3600 (the global value is used where the policy has none). **Offline** after more than 900 seconds silent; **Stale** after more than 7 days (the 30 to 3600 and 60 to 3600 ranges and these two thresholds: not verified in this repository, RivetCore) | Endpoint agent settings; device policy | [Endpoint agent lifecycle](../concepts/15-endpoint-agent-lifecycle.md) |
| Device request limits | Check-ins 40 a minute per device, jobs 120 a minute, update 60 a minute, download 10 an hour. Counted in Redis; not applied without Redis. Body at most 1 MiB. A clock more than 900 seconds in the future is refused. These device limits are not verified in this repository (RivetCore) | Fixed | [Endpoint agent lifecycle](../concepts/15-endpoint-agent-lifecycle.md) |
| Device matching | By serial number and MAC address; placeholder serials are ignored; a hostname alone never links a device. Linked automatically only when exactly one asset in the token's department matches | **A device that matches no asset** setting (applies only when nothing matched) | [Endpoint agent lifecycle](../concepts/15-endpoint-agent-lifecycle.md) |
| Job offer | Agent receives at most 5 jobs at a time (not verified in this repository, RivetCore). **Job expires if not started (s)** default 3600. **Attempts (harmless jobs)** default 3, re-offered only if not started within 120 seconds (not verified in this repository, RivetCore). Risky jobs offered once. **Job output limit (bytes)** default 65536 | Endpoint agent settings | [Endpoint agent lifecycle](../concepts/15-endpoint-agent-lifecycle.md) |
| Execution contexts | System (default), Restricted, Current user. A Current user job cannot carry secret parameters and needs RMM scripts level 3 | Per job | [Endpoint agent lifecycle](../concepts/15-endpoint-agent-lifecycle.md) |
| RMM scripts levels | Level 2 runs saved scripts; level 3 also free-form scripts, patch installs and software deployments | Administration, Roles | [Endpoint agent lifecycle](../concepts/15-endpoint-agent-lifecycle.md) |
| Run approvals | **Approval needed above (devices)** default 0 (never). A request lapses after 48 hours by default. Nobody approves their own request. Only administrators approve unless **Technicians with RMM scripts level 3 may approve runs** is ticked (off) | Endpoint agent settings | [Endpoint agent lifecycle](../concepts/15-endpoint-agent-lifecycle.md) |
| Alert storm control | Needs the **Alerting** switch on (off by default). Defaults: one department may open 100 alerts and all departments together 500 in 10 minutes; the rest wait and one summary alert says so. 0 turns a limit off | Endpoint agent settings, Alerting | [Settings reference: endpoints and RMM](../reference/08-endpoints-and-rmm-b.md) |
| Agent update rings | Pilot or Stable. A pilot device is eligible for pilot and stable releases; a stable device for stable only | Set at enrollment (token or **Add device**); a policy **Update ring** changes the offer but the download re-checks the ring stored on the device; no screen changes a device's ring later | [Agent updates and rollout](../concepts/16-agent-updates-and-rollout.md) |
| Rollout percentage | Bucket `crc32(device id | version) mod 100` below the percentage. 0 or less offers nobody; 100 or more everybody. Defaults: drop-zone Publish, Offer as update, single-file upload and manual form 10; Linux upload, GitHub release and Build 100. The bucket function is in the RivetCore package: documented in the reference chapter, not verified in this repository | Release row (percentage and Active flag) | [Agent updates and rollout](../concepts/16-agent-updates-and-rollout.md) |
| Agent update safety | Offer signed with the instance key over the package checksum. Probation default 10 minutes, up to 3 start attempts, then rollback; the last 20 failed versions are kept per device (these numbers: not verified in this repository, RivetCore) | Fixed | [Agent updates and rollout](../concepts/16-agent-updates-and-rollout.md) |
| Failed agent update memory | A device that reports a failed update will not be offered that version again; the list keeps the last 20 failed versions. Cleared per device by **Clear failed updates** (all its failed versions) or **Push** (the version pushed), and per operating system by offering the same build again | Devices table; device page | [Agent updates and rollout](../concepts/16-agent-updates-and-rollout.md) |
| Agent binaries list | One card per version with a chip per build (operating system, architecture, size). Shown: the current version, anything newer and the version before it; the rest fold under **Older versions**. Whole-version buttons act on every build of the version; **Advanced: per build** acts on one file | Administration, Endpoint agent, Agent updates | [Agent updates and rollout](../concepts/16-agent-updates-and-rollout.md) |
| Agent update line | Shown on the device page after the device has checked in; needs RivetCore rc.83 or later (older Core hides it). **Push X now** appears for four causes (ring, rollout percent, failed mark, minimum version) and needs administrator rights | Device page | [Agent updates and rollout](../concepts/16-agent-updates-and-rollout.md) |
| Execution control list | Lists active and lifted suspensions (up to 100); a lifted one shows who lifted it and why, and has no **Resume** | RMM, Execution control | [Endpoint agent lifecycle](../concepts/15-endpoint-agent-lifecycle.md) |
| Patch rings | Delays in days for automatic approval: pilot 0, broad 7, last 14 (you can add more). Unrelated to agent update rings | Patching | [Patching](../53-patching-software-logs-and-hypervisors.md) |
| Device metrics retention | Raw 14 days, hourly 90 days, daily kept forever (defaults; settings exist) | Device metrics settings | [Data retention: Archive, Trash and Delete](../concepts/14-data-retention-archive-trash-delete.md) |
| Windows patch installs | The Windows install path has never been run on a real machine (the read-only scan has). Treat the first install as a test | n/a | [Endpoint agent lifecycle](../concepts/15-endpoint-agent-lifecycle.md) |
| Build host limits | 600 requests a minute per address, 300 a minute per host, 20 failed tokens a minute per address; uploads in chunks of up to 1 MiB | Fixed | [Agent build host](../operators/11-agent-build-host.md) |

## Training and kiosk

| Fact | Value | Where it can change | Source page |
|---|---|---|---|
| Training PIN | Exactly 6 digits. Repeats, runs (123456), repeated pairs and triples, a list of 100 common PINs and the previous PIN are refused | Fixed | [Training and the kiosk](../concepts/17-training-and-the-kiosk.md) |
| PIN check time | At least 800 ms for every check; PIN sign-ins for one person run one at a time | Fixed | [Training and the kiosk](../concepts/17-training-and-the-kiosk.md) |
| PIN lockouts (defaults) | 5 wrong PINs lock the person 15 minutes; the 10th wrong PIN locks until an administrator unlocks. One device pauses 10 minutes after 15 wrong PINs in 10 minutes; all devices pause 10 minutes after 40 | Training settings, PIN lockouts and caps | [Training and the kiosk](../concepts/17-training-and-the-kiosk.md) |
| Setup slip and codes | Slip code 8 digits, valid 7 days by default; device setup code 10 characters, 3 days; at most 96 slips at once. More than 10 misses in 10 minutes pauses all device enrollment 30 minutes | Training settings | [Training and the kiosk](../concepts/17-training-and-the-kiosk.md) |
| Device cookie | Lives about 400 days; Secure, HttpOnly, SameSite Strict; the kiosk works only over https | Fixed | [Training and the kiosk](../concepts/17-training-and-the-kiosk.md) |
| Temporary device | Up to 30 days | Device setup | [Training and the kiosk](../concepts/17-training-and-the-kiosk.md) |
| Fleet link | Up to 5000 uses and up to 90 days of life | Fleet link form | [Training and the kiosk](../concepts/17-training-and-the-kiosk.md) |
| Learner session | Signed out after 180 seconds without touching the screen (warning 30 seconds earlier, plus 30 seconds grace) and after 60 minutes in total. Trainers 300 seconds and 240 minutes | Training settings, Session timers | [Training and the kiosk](../concepts/17-training-and-the-kiosk.md) |
| Kiosk upkeep jobs | `training_kiosk_cron.php` every 10 minutes, `training_cron.php` daily at 05:15 (as installed) | Scheduled jobs page | [Training and the kiosk](../concepts/17-training-and-the-kiosk.md) |
| Signature | Accepted only as a 1200 by 400 image with enough ink | Fixed | [Training and the kiosk](../concepts/17-training-and-the-kiosk.md) |
| Certificate number | `LMS-<year>-<six digits>` for online-only completions | Fixed | [Training and the kiosk](../concepts/17-training-and-the-kiosk.md) |
| Extra quiz tries | 1 to 5; reason of 5 to 255 characters required | Fixed | [Training and the kiosk](../concepts/17-training-and-the-kiosk.md) |
| Training record chain | Verified daily by the training cron (Sundays also re-hash media files); an administrator can run `php scripts/training_ledger_verify.php` | Fixed | [Training and the kiosk](../concepts/17-training-and-the-kiosk.md) |
| Odoo time-clock PINs | Off by default | Training settings | [Training and the kiosk](../concepts/17-training-and-the-kiosk.md) |

## Portal and guest links

| Fact | Value | Where it can change | Source page |
|---|---|---|---|
| Portal switch | **Enable Department Portal** (Settings, Modules). Off blocks new sign-ins and ends open sessions at their next page | Settings, Modules | [Portal and guest access](../concepts/04-portal-and-guest-access.md) |
| Portal sessions | Same idle and maximum limits as staff. No "Stay signed in" for portal logins | Sign-in policy | [Portal and guest access](../concepts/04-portal-and-guest-access.md) |
| Ticket link | 32-character key stored on the ticket; no expiry; shows public replies only; cannot post a reply | Fixed | [Portal and guest access](../concepts/04-portal-and-guest-access.md) |
| Shared document, file or login | Expiry choices 1 hour, 1 day, 1 week, 1 month; a login always expires (1 week if none chosen). **Delete after view** allows one view. A login's key sits after the `#` in the link | Share pop-up | [Portal and guest access](../concepts/04-portal-and-guest-access.md) |
| Task approval link | 32-character key per approval (plus a key per recipient); approve only, no decline; answered once | Fixed | [Portal and guest access](../concepts/04-portal-and-guest-access.md) |
| Equipment return or worksheet link | 64-character token; one signature; no expiry | Fixed | [Portal and guest access](../concepts/04-portal-and-guest-access.md) |
| Scheduled report CSV link | 64-character token, only its hash stored; expires after 7 days; any number of downloads | Fixed | [Portal and guest access](../concepts/04-portal-and-guest-access.md) |
| Portal data per person | Any contact: own tickets, own devices, knowledge base. Primary or technical contact: whole department's tickets, assets and more. Portal role manager or supervisor lands on Training | Department login settings | [Portal and guest access](../concepts/04-portal-and-guest-access.md) |

## My to-do list

| Fact | Value | Where it can change | Source page |
|---|---|---|---|
| Who may use it | Technician and administrator accounts with at least Read on Tickets, assets & docs; never a module-only login. No switch; needs database 2.6.257 and RivetCore rc.83 or later | Administration, Roles | [Projects and tasks](../20-projects-and-tasks.md#your-own-to-do-list) |
| Privacy | A to-do is a task with an owner and no project or ticket. Only the owner opens it; administrators and the API get "Task not found" | Fixed | [Projects and tasks](../20-projects-and-tasks.md#your-own-to-do-list) |
| Views and statuses | List, Board, Schedule, Calendar. Board lanes: To do, In progress, Back burner, Done. **Back Burner** is for personal to-dos only and **Blocked** for project tasks only. The star is High priority | Fixed | [Projects and tasks](../20-projects-and-tasks.md#your-own-to-do-list) |
| Deleting a to-do | Deleting one also deletes its subtasks. **Clear done** removes the Done items after a confirmation | Fixed | [Projects and tasks](../20-projects-and-tasks.md#your-own-to-do-list) |

## Retention and deletion

| Fact | Value | Where it can change | Source page |
|---|---|---|---|
| Asset Trash period | 30 days, fixed (unchanged in this beta). After 30 days archived (not in Trash) the agent is retired; after 30 days in Trash the agent is revoked and the asset deleted. Up to 100 assets per run | Not a setting | [Data retention: Archive, Trash and Delete](../concepts/14-data-retention-archive-trash-delete.md) |
| Log retention | Activity log, App log, sign-in log, event-rule run log, webhook delivery log and finished jobs: 90 days by default; 0 keeps forever | Settings, Security or Compliance, **Log retention** | [Data retention: Archive, Trash and Delete](../concepts/14-data-retention-archive-trash-delete.md) |
| Audit trail retention | 365 days by default; 0 keeps forever; RivetCore raises the value to a floor (1 to 89 to 90, and preset minimums 365 and HIPAA 2190: not verified in this repository). The settings form accepts 0 to 36500; a preset is a floor and 0 is always allowed | Administration, Compliance | [The audit log and the hash chain](../concepts/06-audit-log-and-chain.md) |
| Other automatic deletion | Queued webhooks 30 days; dismissed notifications 90 days after dismissal; sign-in address recognition 31 days after last sign-in; domain history keeps the newest 25 entries per domain | Fixed | [Data retention: Archive, Trash and Delete](../concepts/14-data-retention-archive-trash-delete.md) |
| Who may archive, restore, delete | Modify archives and restores; Full deletes. Every action also needs access to the record's department | Administration, Roles | [Data retention: Archive, Trash and Delete](../concepts/14-data-retention-archive-trash-delete.md) |
| Delete buttons that are hidden | People, locations, printers, network drives, software and vendors: hidden unless **Allow permanent deletes of archived records** is on. The server itself still checks role and department | Settings, Security | [Data retention: Archive, Trash and Delete](../concepts/14-data-retention-archive-trash-delete.md) |
| "Delete" that only archives | Knowledge Base article, Knowledge Base category and contract | Fixed | [Data retention: Archive, Trash and Delete](../concepts/14-data-retention-archive-trash-delete.md) |
| Departments and people with training records | Cannot be deleted; archive them | Fixed | [Data retention: Archive, Trash and Delete](../concepts/14-data-retention-archive-trash-delete.md) |

## What is NOT in this edition

| Fact | Value | Where it can change | Source page |
|---|---|---|---|
| Billing, invoices, payments, expenses, products, recurring invoices, accounting reports | Not offered. No staff or portal screen reads the old tables (they still exist in the database schema), and the REST paths answer 404 | Not changeable | [Price quotes](../35-price-quotes.md) |
| Price Quotes | A separate, small feature: a record you keep and print, with statuses Draft, Sent, Accepted, Declined. It creates no invoice, takes no payment, applies no tax and talks to no accounting system. Needs Departments at Read or Modify | Always available to roles with Departments | [Price quotes](../35-price-quotes.md) |
| Ticket charges | Off. No switch on the Modules page; saving the Modules page forces it off. A new installation starts with it off. An older installation that never saved the Modules page may still hold the older value, and the effect of that value on screen is not verified | Not changeable from the screen | [Ticket lifecycle](../concepts/11-ticket-lifecycle.md) |
| Payroll | Forced off every time the Modules page is saved; its menu entry is hidden while off. The administration pages for it still exist in the program and open by typed address for an administrator (they do not check the switch). Treat them as unsupported | Not offered | See the FAQ entry on payroll and CRM |
| CRM (pipeline, opportunities, campaigns, segments) | Forced off every time the Modules page is saved; the menu entry is hidden while off. The pages still exist and open by typed address for a staff user whose role holds Sales at Read or more (the Technician role starts with Sales at Modify). Treat them as unsupported | Not offered | See the FAQ entry on payroll and CRM |
| Apache installer or route check | None | n/a | [Server hardening and web routes](../operators/03-hardening-and-web-routes.md) |
| Operating systems for the installer | Only Ubuntu and Debian | n/a | [Install on a server](../operators/02-install-baremetal.md) |
| Remote MCP write tools | None. All ten tools are read-only | n/a | [Remote MCP](../concepts/08-remote-mcp.md) |
| Product API version 2 | Only a one-endpoint stub | n/a | [API authentication](../concepts/07-api-authentication.md) |
| Automatic rollback of an update | None. Database steps are one-way; the way back is the backup taken before the update | n/a | [Upgrade and roll back](../operators/04-upgrade-and-rollback.md) |
| Uninstall script | None | n/a | [Install on a server](../operators/02-install-baremetal.md) |
| Safe off-site example file | The shipped off-site example is active as written; installed unedited every backup run tries it and exits 3 | Edit the file | [Disaster recovery and the restore drill](../operators/06-disaster-recovery-and-drill.md) |

## What this edition guarantees it does not contain

The edition baseline file is not a list of things that are absent. It is a self-assessment of 20 security controls that the shared RivetCore library leaves to RivetIT. For each control it records a status, how RivetIT does it, which files and tests back it, and a note. The only absences it records are the two gaps below. Do not tell a customer that the file "guarantees" anything beyond what each status says.

| Fact | Value | Where it can change | Source page |
|---|---|---|---|
| Statuses | `enforced` (a named test in the repository proves it), `partial` (done in part, or off until an administrator switches it on), `gap` (not done) | Not changeable | [Audit, compliance and trust](../82-audit-compliance-and-trust.md) |
| Counts in this release | 20 controls: 3 enforced, 15 partial, 2 gap. The Security and trust page reads the counts from the file each time it is shown | Changes only when the file changes in a release | [Audit, compliance and trust](../82-audit-compliance-and-trust.md) |
| Enforced | Staff password rules (minimum length never below 12), password hashing (Argon2id; older bcrypt hashes are upgraded at the next sign-in), a CSRF token check on cookie-authenticated form posts | Password minimum: **Settings, Security** | [Sign-in and sessions](../concepts/03-sign-in-and-sessions.md) |
| Gap: antivirus scan of uploads | Not present. Uploads are checked by type and size only. An optional scan is recorded as not built | Not changeable | [Audit, compliance and trust](../82-audit-compliance-and-trust.md) |
| Gap: encrypted in-app backup | The in-app backup zip is not encrypted as a whole (only its manifest, which holds the settings key, is). The root backup tool always encrypts its archive | Use the root backup tool for encrypted backups | [Disaster recovery and the restore drill](../operators/06-disaster-recovery-and-drill.md) |
| Notable partial: second factor | The policy default is off, so administrators are not forced to enrol until an administrator sets the policy | **Settings, Security** | [Sign-in and sessions](../concepts/03-sign-in-and-sessions.md) |
| Notable partial: session cookie name | Not prefixed with `__Host-` | Not changeable | [Sign-in and sessions](../concepts/03-sign-in-and-sessions.md) |
| Notable partial: idle timeout | Default 480 minutes, longer than the shared baseline's 30 | **Settings, Security** | [Sign-in and sessions](../concepts/03-sign-in-and-sessions.md) |
| Not a certificate | The file and the Security and trust page are self-assessments. No independent review has been done and no certification is held | n/a | [Audit, compliance and trust](../82-audit-compliance-and-trust.md) |

How the file is checked is in the [CLI reference](../operators/08-cli-reference.md#edition-baseline-checkphp-and-check_openapi_driftsh).

## Related guides

- [FAQ: questions people often get wrong](faq.md)
- [Troubleshooting](troubleshooting.md)
- [Glossary](glossary.md)
- [Settings reference](../reference/README.md)

<details><summary>Where this comes from in the code</summary>

Rows added or re-checked for this page, beyond the concept pages they link to.

| Row | Code |
|---|---|
| Application and database version | includes/app_version.php; admin/database_updates.php (the 2.6.257 step) |
| Password, idle, grace, vault defaults | includes/security_policy.php, function secSettingDefaults |
| Session length floor and cap | includes/security_sessions.php |
| Address lockout 15 and 60 | login.php (near the top) |
| Asset Trash 30 days | includes/rmm_asset_lifecycle.php (ASSET_TRASH_DAYS); includes/asset_trash.php |
| Upload ceiling and name format | functions.php, function checkFileUpload |
| Ticket attachment extensions | functions.php, function ticketAttachmentAllowedExtensions |
| Files page and picture extension lists | agent/post/file.php; agent/post/asset.php and the other picture uploads |
| Project task attachment limit | includes/project_task_extras.php |
| MCP tools read-only | mcp_server/ReadTools.php (readOnlyHint, RATE_LIMIT) |
| Legacy API key message | src/Integration/LegacyKeys.php |
| Billing, payroll, CRM switches forced off | admin/post/settings_module.php; includes/load_global_settings.php |
| Payroll and CRM pages still present | admin/payroll_*.php; agent/pipeline.php, opportunities.php, campaigns.php, segments.php, crm_ajax.php (permission check only) |
| No invoice, payment, expense or product pages | agent/ and admin/ (no such files); only admin/database_updates.php names the tables |
| PHP 8.2 setup check | setup/index.php |
| Docker database image | docker-compose.yml |
| Edition baseline file and counts | docs/security/EDITION_BASELINE.json; scripts/edition-baseline-check.php; src/Security/TrustPage.php, function editionBaseline |
| Nginx and PHP upload limits | deploy/templates/nginx-vhost.conf.template; deploy/templates/php-hardening.ini |

</details>
