# Architecture and the life of a request

## In one minute

RivetIT is one PHP application that runs behind an nginx web server and keeps its records in one MariaDB or MySQL database. Everyone reaches it through the same web address, but through different doors: staff use the agent and admin areas, employees use the portal, people with a private link use the guest pages, shared training devices use the kiosk, and other programs use the API or Remote MCP. Each door has its own way of proving who you are, and none of them trusts the others. Redis, a small in-memory store, is optional for almost everything: it powers live updates, rate limits and job locks. If it is down, live updates pause, the API rate limit is not enforced and job locks are skipped. Three paths are the exception and are refused until Redis is back, by design: employee-API (mobile portal) sign-in (429), the endpoint build host's failed-token counter (20 failed tokens a minute per address, 429), and the Remote MCP client metadata document fetch in "Any https website" mode (a failed fetch, not a 429). Scheduled jobs (cron) run from the command line, not from a web request. Knowing which door a person used tells you which rules apply to them.

## How it works

![Flow chart of one request: browser, nginx, PHP, the five doors, then page code, database, Redis and disk, with cron feeding the database](diagrams/architecture-request-lifecycle.png)

<details><summary>Where this comes from in the code</summary>

| Step | Code |
|---|---|
| 2, 3 | deploy/templates/nginx-vhost.conf.template (TLS, headers); deploy/templates/rivetit-locations.conf (location blocks and denials) |
| 4 | deploy/templates/php-hardening.ini (PHP settings); the nginx `fastcgi_pass` lines |
| 5 | index.php (redirects the root address only); the door is chosen by the URL path: deploy/templates/rivetit-locations.conf and one folder per door: agent/, admin/, client/, guest/, kiosk/, api/v1/, mcp_server/ |
| 6 | includes/check_login.php (session_init, auth_check, load_user_session, load_company_settings, load_global_settings); agent/includes/inc_all.php; admin/includes/inc_all_admin.php |
| 7 | client/includes/check_login.php |
| 8 | guest/guest_view_item.php, guest_view_ticket.php, worksheet_sign.php, report_download.php (each checks its own token); guest/includes/inc_all_guest.php sets security headers and layout only |
| 9 | kiosk/includes/guard.php; src/Training/Kiosk/Core/KioskAuth.php |
| 10 | api/v1/index.php (IntegrationAuth bearer check; the old X-Api-Key header is refused with 401); api/v1/includes/api_permissions.php; mcp_server/index.php; mcp_server/McpIdentityMiddleware.php |
| 11 to 14 | includes/db.php (database); includes/redis_functions.php, getRedisClient (returns null when Redis cannot be reached); health/ready.php (the checks themselves are in the rivet-core package) |
| 16 | cron/cron.php (refuses to run outside the command line) |

</details>

### The same flow as text

Redis is optional for almost everything: live updates pause, the API rate limit is not enforced and job locks are skipped. Three paths are the exception and are refused until Redis is back, by design: employee-API (mobile portal) sign-in (429), the endpoint build host's failed-token counter (20 failed tokens a minute per address, 429), and the Remote MCP client metadata document fetch in "Any https website" mode (a failed fetch, not a 429).

1. **You:** Open a RivetIT address in the browser → go to step 2.
2. **Web server:** nginx ends the HTTPS connection and picks a route → go to step 3.
3. **Web server:** Private folders, dotfiles and PHP files in uploads are refused (security check) → go to step 4.
4. **PHP-FPM:** Hands the request to PHP → go to step 5.
5. **RivetIT:** Which door is the address under? → /agent/ /admin/: go to step 6; /client/: go to step 7; /guest/: go to step 8; /kiosk/: go to step 9; /api/ /mcp: go to step 10.
6. **RivetIT:** Staff door (agent, admin): signed-in session and role checked on every request (security check) → go to step 11.
7. **RivetIT:** Portal door (client): portal login tied to one contact and department (security check) → go to step 11.
8. **RivetIT:** Guest door: a private link; each guest page checks its own token and expiry (security check) → go to step 11.
9. **RivetIT:** Kiosk door: enrolled device cookie, then a training PIN (security check) → go to step 11.
10. **RivetIT:** API and MCP door: integration access token with scopes, or a staff user's token (MCP: OAuth token of one staff user) (security check) → go to step 11.
11. **RivetIT:** Page code does the work → go to step 12; if Redis is up: go to step 13; go to step 14; go to step 15.
12. **Database:** MariaDB or MySQL holds the records (stored data)
13. **Redis:** Optional: live updates, locks, rate limits (employee-API sign-in needs it) (stored data)
14. **Disk:** Uploaded files and backups (stored data)
15. **Browser:** Page or data comes back
16. **Cron:** Scheduled jobs run from the command line, outside the web server (outside service) → go to step 12.

### The steps in plain words

1. **The web server.** nginx ends the HTTPS connection, adds security headers (no framing, no content-type guessing, a strict referrer policy) and decides what to do with the address. It refuses direct requests for source folders, dotfiles, deployment files, backups and any script uploaded into the uploads folder. Only the sign-in and setup pages are limited to a few password attempts per minute per address, and only for form submissions.
2. **PHP.** nginx passes page requests to PHP-FPM. PHP settings are tightened by the installer (no version header, secure session cookies, a few unused functions disabled).
3. **The door.** The first part of the address picks the door. The root address sends a signed-in staff member to the start page, a signed-in portal user to the portal, and everyone else to the sign-in page.
4. **The check at the door.** Each door re-checks on every request. For staff, the role, the admin flag and the department ticks are read from the database on every request; the session keeps only the user id, the user type and session bookkeeping. Portal sessions also keep the department and contact id, which are re-checked against the database each request. So a change to a role or a disabled account takes effect on the next click.
5. **The work.** The page code reads and writes the database, and writes files to disk where needed.
6. **Redis and cron.** Live ticket updates, locks and rate limits use Redis when it is reachable. Cron jobs (mail, backups, reminders, syncs) run separately and talk to the same database.

## Details

### The five doors side by side

| Door | Who it is for | How you prove who you are | What decides what you may do |
|---|---|---|---|
| Staff (`/agent/`, `/admin/`) | Technicians and administrators | Email and password, then two-factor, passkey or single sign-on as policy requires | Your role's level per module, then your department ticks. `/admin/` also needs an administrator role. See [Permissions: who can do what](02-permissions-who-can-do-what.md) |
| Portal (`/client/`) | Employees and department leads | A portal login tied to one contact in one department | The contact's own department and portal role. A department login an administrator gave a module-only staff role also opens that module in the staff area |
| Guest (`/guest/`) | Anyone with an emailed link | A random token inside the link; no account. Shared-item links stop working at their expiry time (if one is set) and cron purges expired or used ones; ticket links use the ticket's own link key | The one record the link was made for |
| Kiosk (`/kiosk/`) | Shared training devices | An enrolled device, then a training PIN | The learner or trainer session on that device |
| API and Remote MCP | Scripts and AI assistants | API: an integration access token (from a Client ID and secret, valid 10 minutes, with scopes) or a staff user's sign-in token; the old X-Api-Key header is no longer accepted. MCP: an OAuth token tied to one active staff user (a technician account, not the endpoint agent) | Token scopes for integration clients; the signed-in person's role for user tokens and MCP |

Other entry points sit beside the doors: `/verify/` (the public certificate check that the QR code on every training certificate opens: no sign-in, no session, no cookies, only name, course, dates, number and status; see [Training and the kiosk](17-training-and-the-kiosk.md#checking-a-certificate-from-its-qr-code)), `/login.php` and `/setup` (rate limited by nginx), the Remote MCP OAuth and OIDC routes (`/oauth/`, `/oidc/`), the health pages (`/health/live`, `/health/ready`), and webhook receivers. The API door also takes device credentials (endpoint agent, RivetPanel, build host) and employee-portal API tokens, which are not integration access tokens.

There is no separate administrator login. An administrator is a staff account whose role has **Admin access** switched on. The same sign-in is used, and the Administration pages add one more check.

### Names that differ between screen and code

The screen says **Department**. The code, database and API say `client` (`client_id`, `clients`). When you read an API response or a log line, "client" means department.

### Limits and settings that change the picture

| What | Value | Where it comes from |
|---|---|---|
| Largest upload through nginx and PHP | 500 MB | The installer's nginx and PHP settings must match. Raise both together |
| PHP memory per request | 256 MB | PHP settings from the installer |
| Longest page run | 300 seconds for most pages and the API; MCP, OAuth and OIDC routes use nginx's default fastcgi read timeout (60 seconds) | PHP and nginx settings from the installer |
| Redis address | 127.0.0.1, port 6380 unless changed | Environment variables or `/etc/rivetit/redis.env`, then the values saved at **Administration → Maintenance → Redis**, then 127.0.0.1:6380; each setting is decided on its own. See [Backups, updates, jobs and the server](../93-backup-update-jobs-and-server.md#redis-and-the-api-rate-limit) |
| Readiness check | The page reports database, schema and Redis status and returns 200 when ready, else 503. The exact rule is implemented in the rivet-core package | `health/ready.php` |

Who can change them: server settings are changed by whoever runs the server; Redis settings and module switches by administrators. The module switches are in **Administration → Settings → General → Modules** ([reference chapter](../reference/01-general-and-appearance.md#modules)).

### What goes wrong

- **Live updates stop but almost everything else works.** Redis is down. Saving still works; only the live push is skipped. Employee-API (mobile portal) sign-in is refused with 429 until Redis is back, a build host request with a bad token is refused with 429 because the failed-token counter fails closed too, and Remote MCP client metadata fetches in "Any https website" mode are refused as failed fetches. With Redis down two overlapping cron runs are possible because the cron lock is skipped.
- **A page answers 404 for an uploads or backups address.** That is on purpose: those folders are not served directly. Private files are handed out by a page that checks your access first.
- **Behind a reverse proxy, every sign-in looks like it comes from one address.** The installer's proxy mode needs the proxy's address range so the real client address is used for the login limit.
- **The sign-in page refuses a form post after several quick attempts.** nginx limits form posts to the sign-in and setup pages per address (5 a minute, with a burst of 3). The error status is nginx's default for this limit; the configuration does not set a different one.

### Not verified

- The exact cadence of the cron entry written by the installer. The guide for [scheduled jobs](../93-backup-update-jobs-and-server.md#scheduled-jobs-cron) describes what the server should run.
- Per-link use limits for guest links other than shared items.
- The exact Redis-never-fails-readiness rule: the checker class is in the rivet-core package, which is not in this repository.

## Related guides

- [Permissions: who can do what](02-permissions-who-can-do-what.md)
- [Signing in and the app shell](../01-signing-in-and-the-app-shell.md)
- [Sign-in security and single sign-on](../81-sign-in-security-and-single-sign-on.md)
- [Backups, updates, jobs and the server](../93-backup-update-jobs-and-server.md)
- [Settings reference: Modules](../reference/01-general-and-appearance.md#modules)
