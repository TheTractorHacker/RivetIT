# Troubleshooting

Symptom, likely cause, what to check and the fix, grouped by area. Message text in quotes is what the program shows or returns; where a message is built from variable parts, the variable part is written in angle brackets. Each row links to the page that explains the area.

## In one minute

Start with the symptom's area below. If nothing scheduled happens (mail, backups, reports), check cron first, because many symptoms in other areas come from it. If something works for most people but not one, check that person's role and department ticks. If an error is a number (401, 403, 429, 503), the status tells you who refused: 401 means "who are you", 403 means "you may not", 429 means "too many tries, wait", 503 means "switched off or unavailable".

## How to use this page

1. Find the row whose symptom matches, using the quoted text if there is one.
2. Read **What to check** before you change anything. Most fixes are a setting or a restart of a job, not a reinstall.
3. If the fix needs a command, it is in the linked operator page.
4. Rows marked "not verified" quote a message that comes from a package this repository does not hold, or describe behaviour that was not tested.

## Sign-in and sessions

| Symptom | Likely cause | What to check | Fix |
|---|---|---|---|
| "Incorrect username or password." for a person who knows their password | The same message covers a wrong password, an unknown email, a disabled or archived account, a switched-off portal and a missing login key | Sign-in log, **Login** entries; the account's state; **Login key** setting | Correct the cause the log shows. See [Sign-in and sessions](../concepts/03-sign-in-and-sessions.md) |
| "Too many sign-in attempts. Please wait a few minutes and try again." (429, with `Retry-After`) | A per-address, per-account or second-factor limit was reached in the last 5 minutes | How many people share the address; the account's failures in the sign-in log | Wait the `Retry-After` time. An office behind one address can spend the per-address budget on names nobody used from there before. See [Sign-in and sessions](../concepts/03-sign-in-and-sessions.md) |
| "Your IP address has been blocked due to repeated failed login attempts. Please try again later." (429, no `Retry-After`) | 15 failed sign-ins from one address in 10 minutes (60 for an IPv6 /64) | The sign-in log row "blocked access to login due to IP lockout" | Wait 10 minutes, or sign in from another address. An address that signed in to that account before is let through to the account's own limits |
| Everyone behind a reverse proxy is locked out together | Every sign-in looks like it comes from the proxy's address | **Reverse proxies on your side** (Administration, Security, Network path); installer `--proxy-cidr` | Set the number of proxies in front (1 for one proxy) so the real client address is used. The installer flag `--proxy-cidr` takes the proxy's address range instead. See [Server hardening and web routes](../operators/03-hardening-and-web-routes.md) |
| The sign-in page itself stops answering form posts after a few tries | nginx limits posts to the sign-in and setup pages to 5 a minute per address (burst 3) and answers with its default error status | nginx error log; whether fail2ban banned the address | Wait a minute; `fail2ban-client set itflow-auth unbanip <address>` if banned. See [Server hardening and web routes](../operators/03-hardening-and-web-routes.md) |
| "Two-factor authentication is unavailable for this account" | The stored second-factor seed cannot be opened, often because the key file is missing after a restore | **Encryption keys** panel; whether the key file was put back | Restore the key file from escrow, or have an administrator reset the person's two-factor. See [Encryption keys and the credential vault](../concepts/05-encryption-keys-and-the-vault.md) |
| API sign-in: "Two-factor authentication must be set up in the web app before you can sign in here." (403 `mfa_required`) | The policy requires two-factor and the person has not set it up | The person's two-factor state | Set up an authenticator app in the web app, then sign in again. See [API authentication](../concepts/07-api-authentication.md) |
| "You were signed out after a period of inactivity." | The **Idle timeout** (default 480 minutes) passed | **Idle timeout** and **Maximum session length**; background polling does not count as activity | Sign in again, or raise the timeout. See [Sign-in and sessions](../concepts/03-sign-in-and-sessions.md) |
| "Your session reached its maximum length. Please sign in again." | **Maximum session length** (default 20160 minutes) reached | Same settings | Sign in again. A trusted device can restore the session silently |
| "This session was signed out from another place." | The session was ended from the Active sessions list, or an administrator changed the password or disabled the account | **Account, Security, Active sessions** | Sign in again |
| Signed in again unexpectedly after a sign-out | A trusted-device cookie ("Stay signed in") restored the session | **2FA Remember Me Expire**; the revoke remember-me tokens button | Revoke the tokens, or change the password |
| A correct staff password is answered "Incorrect username or password." and the form's email box says "Department Email" | **Login key** is on and the key is missing from the address | **Login key** setting | Open the sign-in address with the key (`?key=...`). After sign-out a 15-minute cookie lets you back in. Department logins are not affected |
| Passkey sign-in refused | The passkey's site address no longer matches the base URL, or the login key is on (the passkey button is refused too) | `$config_base_url` in `config.php`; **Login key** | Correct the base URL; sign in with the key present. See [Configuration and environment reference](../operators/09-config-and-env-reference.md) |
| "If your account exists, a reset link is on its way. Please allow a few minutes for it to reach you." but no email comes | The message is shown for every address on purpose. Outgoing mail is not set up, the mail queue job is not running, or the limit of 3 emails per account in 15 minutes was reached | Maintenance, Mail Queue; Scheduled jobs | Fix outgoing mail. The link is valid up to 1 hour and works once; cron clears pending links on each run, so use it straight away. See [Employee portal and guest links](../concepts/04-portal-and-guest-access.md) |
| A department contact cannot sign in after a move | The contact's department was archived or the contact moved, which ends the portal session | The login's status and department | Re-create or re-link the login. See [Employee portal and guest links](../concepts/04-portal-and-guest-access.md) |
| Portal sign-in works for nobody | **Enable Department Portal** is off | Settings, Modules | Switch it on |
| Single sign-on says the base URL is not set | The base URL is empty | **The server base URL is not set, so single sign-on cannot be switched on.** | Set the base URL on the settings page, then switch single sign-on on |

## Permissions and access

| Symptom | Likely cause | What to check | Fix |
|---|---|---|---|
| "Your role needs view access to `<module>`." | The role was lowered or archived, or the module was switched off | The person's role in Administration, Roles | Ask an administrator. Changes apply from the next request. See [Permissions: who can do what](../concepts/02-permissions-who-can-do-what.md) |
| "Access Denied" and a return to the department list | The person has department ticks and this department is not among them | Users, Edit, Access | Tick the department or clear the ticks (no ticks means all). The refusal is logged |
| A technician sees no departments, or too many | Unticked means all departments; ticks restrict | Users, Edit, Access | Adjust the ticks |
| A page answers 403 for a login that used to work | The role became module-only (no Departments, Tickets assets and docs, or Assets at Read) and the page is outside its fence | Administration, Roles | Give the role the needed module, or use the module's own pages |
| Administration pages answer 403 | The role does not have **Admin access** | The role | Use an administrator account |
| A role editor change does nothing | The install-wide module switch for that module is off and the page enforces it | Settings, General, Modules | Switch the module on |
| **Devices & PINs** is missing from the Training menu | The menu sits inside the Training menu, which needs Training at Read; the page itself needs only Training kiosk | The role's Training level | Give Training at Read, or open the page directly |
| A department contact cannot edit contact sign-off details | Editing email or the primary, technical or billing flags needs Full in both Departments and Tickets assets and docs | The role | Give both, or have an administrator do it |
| "A department and a title are required" or "No departments selected." on a form | A required field was left empty | The form | Fill the field |
| New User or Edit User says "Minimum 8 characters" but a password of 8 to 11 characters is refused | An older build showed a fixed 8; the server has always enforced the sign-in policy minimum (12 by default) | **Settings, Security, Minimum length** | Use a password at least that long. Current builds show the configured number in the hint. The 8 characters on the Department logins page is a separate portal rule |
| **My to-do** is missing from the Work menu | The account is a module-only login or has less than Read on Tickets, assets & docs, or the database update has not reached 2.6.257 | **Administration, Roles**; **Administration, Update** | Use a technician or administrator account with Read or more; run the database update. There is no switch for it |
| My to-do says the list needs a database update | The 2.6.255 to 2.6.257 database steps have not run, or RivetCore is older than rc.83 | **Administration, Update** | Run the database update (one run applies every pending step). The 2.6.257 step copies the first to-do list across once. See [Projects and tasks](../20-projects-and-tasks.md#your-own-to-do-list) |
| A colleague cannot open my to-do, or the API answers 404 "Task not found" for it | A to-do is private to its owner; administrators get the same answer, as if it did not exist | The owner of the to-do | Not a fault. Put shared work in a project task instead |
| The API answers 400 "status must be one of:" for **Back Burner** or **Blocked** | **Back Burner** exists only for personal to-dos, and **Blocked** only for project tasks | The lanes listed in the answer | Use a status that task type offers. See [API reference guide](../111-api-reference-guide.md) |

## API and integrations

| Symptom | Likely cause | What to check | Fix |
|---|---|---|---|
| 401 "The X-Api-Key header is no longer accepted. Authenticate with an API key (Client ID + secret): POST /api/v1/oauth/token with grant_type=client_credentials, then send Authorization: Bearer `<access token>`." | The old header (or `?api_key=`) was used | The request | Use the token endpoint. See [API authentication](../concepts/07-api-authentication.md) |
| 401 `invalid_client` | Wrong Client ID or secret, the key or secret is revoked or expired, or the address is not on the key's IP list (all look the same on purpose) | Administration, API Keys | Correct the credentials or the IP list |
| 401 `invalid_token` | The access token expired (10 minutes), was revoked or belongs to a removed key | The token's age | Ask for a new token |
| 403 "No scope grants access to this route." | The path matches no API route that has a scope (a mistyped or unsupported path) | The request URL against the API reference | Correct the path; editing the key does not help. A missing scope on a real route gives the "does not hold the scope" message instead |
| 403 "This integration client does not hold the scope api:`<resource>`:`<action>`" | The key lacks that one scope | The key | Tick the scope |
| 403 "This endpoint is only available to a signed-in user (user API token), not to an integration client." | The route is person-bound (credentials, me, notifications, approvals and others) | The route | Use a user token |
| 404 on invoices, quotes, expenses or products | Billing is not in this edition | n/a | None |
| 429 "Rate limit exceeded" with `Retry-After` | Over the per-token limit (default 300 a minute) | **Requests per minute, per token** on the Redis page | Wait, reuse the token for its 10 minutes, or raise the limit |
| 429 "Too many failed attempts. Try again in 5 minutes." on `/auth` | 5 failures for the same typed name from one address, 25 failures from one address across all names (100 if some account has signed in from that address), or the second-factor ceiling, in 5 minutes. Many failures against one account from other addresses are refused silently as "Invalid credentials" (401), not 429 | The sign-in log | Wait 5 minutes (no `Retry-After` is sent) |
| Every employee mobile app sign-in answers 429 while the web works | Redis is down and the employee API sign-in fails closed | **Redis** page; `systemctl status rivetit-redis` | Restore Redis. See [Redis: what depends on it](../concepts/13-redis-what-depends-on-it.md) |
| "This key already has two active secrets. Revoke one (or wait for the older one to expire) before rotating again." | A key holds at most two active secrets | The key's secrets | Revoke the old secret |
| "Could not update the API key: choose at least one access option and use a future expiry date (or leave it blank)." | No access option ticked, or an expiry in the past | The form | Tick an option; fix the date |
| "That API key is not active." | The key was revoked or has expired | The key | Create a new key |
| Browser call to the API is blocked | Cross-origin: the page's origin is not the site's own or listed | `RIVETIT_API_CORS_ORIGINS` | List the exact origin. Native apps are not affected. See [API authentication](../concepts/07-api-authentication.md) |
| 404 at `/mcp` | Remote MCP is off, or `RIVETIT_MCP_ENABLED=0` | Administration, Settings, Remote MCP | Switch it on; remove the server switch. See [Remote MCP](../concepts/08-remote-mcp.md) |
| 503 at `/mcp` | External mode without an issuer and audience, or the protocol session folder is missing, not owned by the web user, or open to others | The Remote MCP page; the folder | Finish setup; fix the folder |
| MCP 403 with no body | External mode and the person is not linked | The identity links list | Link the identity |
| MCP tool answer `RATE_LIMITED`, `PERMISSION_DENIED` or `NOT_FOUND` | 60 calls a minute used; the role lacks the module; the record is missing or outside the person's departments | The role; the departments | Wait; change the role; check scope |
| MCP 413 | Request body over 65,536 bytes | The request | Send less |
| "A redirect URI was not accepted: `<reason>`" or "At most 10 redirect URIs." | An address on the single sign-on client is not valid, or there are too many | The client form | Correct the list |
| Webhook delivery log says the address is not allowed | The address is inside your network and not listed, or is loopback or link-local (the log reads "Endpoint URL rejected (allowed: public addresses only, no internal networks). Loopback, link-local and cloud-metadata addresses are never allowed."; the text changes when networks are listed) | Webhooks page, **Allowed internal networks** | Add the network, or use a public address. See [Webhooks and event rules](../concepts/09-webhooks-and-event-rules.md) |
| Webhook delivery log says plain http is refused | The address starts with `http://` | The webhook's address | Use https, or allow plain http on that webhook |
| Webhook deliveries stop after five tries (the first try plus four retries, after 1, 5, 30 and 120 minutes) | The receiver kept failing, or the cron job is off; the job is "Failed for good" | Administration, Settings, Job queue | Fix the receiver, then retry the job |
| The same event arrives twice | A retry | The delivery log | Make the receiver ignore repeats |
| A rule shows "loop blocked" or "throttled" | It would trigger itself, or ran more than its per-minute limit | The rule's run log | Change the rule; raise its limit if the volume is real |
| "Create the outbound signing secret first (Signing secrets), then switch events on." (Quality module) | Quality events were switched on before the outbound signing secret was created | Administration, Quality, Signing secrets | Create the outbound signing secret there, then switch events on |
| Slack or Teams calls RivetIT and gets 401, or the Slack Request URL will not save | The signing secret is missing or wrong, the timestamp is more than 5 minutes off, the Teams App ID does not match, the Teams bot switch is off, or the address is not reachable from the internet | Chat page: signing secret, App ID, **Teams bot** switch, base address in Settings, General; the server clock | Save the correct secret or App ID, switch the feature on, make the address reachable over https. See [Inbound endpoints](../101-webhooks-chat-and-notifications.md#inbound-endpoints-signing-and-public-reachability) |

## Mail

| Symptom | Likely cause | What to check | Fix |
|---|---|---|---|
| A customer's email never became a ticket | Dropped as a duplicate or auto-reply, held, rate limited, or an unknown sender on a mailbox that does not queue unknown senders | Maintenance, Email log (search the sender); Mail requests | Convert the held request, or switch on **Queue unknown senders as Requests**. See [Mail in and out](../concepts/10-mail-in-and-out.md) |
| Nothing arrives at all | The reader job is not scheduled, **Email-to-ticket parsing** is off, or the mailbox sign-in failed | Admin, Mailboxes health columns; Scheduled jobs | Schedule the job; switch parsing on; fix the mailbox login |
| "Mail poller silent" alert | A mailbox was not polled for 15 minutes (setting) while parsing is on | Mailbox health; Scheduled jobs | Check that the parser job runs. See [Mail in and out](../concepts/10-mail-in-and-out.md) |
| Real mail held as "Unauthenticated" | The sender's domain enforces DMARC and your server is not in the trusted list | Mail requests; sender authentication settings | Declare your trusted server, or convert the request by hand |
| Mail held as "Failed authentication" | The domain enforces DMARC and the DKIM or SPF check failed | Mail requests | Check the sender; convert or dismiss |
| Mail held as "DNS error", later "DNS error (gave up)" | The DMARC or DKIM lookup failed; RivetIT re-checks for 7 days then stops | DNS from the server; the administrator alert | Fix DNS, then convert the request by hand |
| Mail held as "Not the ticket contact" | The sender is not the ticket's contact or a contact of the same department | Mail requests | Convert it, or add the sender to the department |
| Mail held as "Rate limited" | More than the hourly cap from one "From" address (a forged "From" can use a real customer's cap) | Mail requests | Convert the genuine ones; at most 50 are stored per sender per hour |
| A ticket note says "Sender not verified" | The sender's DKIM or SPF check failed but the domain does not enforce DMARC, so it was processed | The ticket's internal note | Treat with care; a setting can hold these instead |
| Mail logged as "Suppressed (auto-reply)" or "Bounce (NDR)" | An auto-reply, out-of-office, loop or delivery failure report | Email log | None; they never become tickets. They are moved to the `ITFlow` folder |
| A message moved to the `ITFlow-Quarantine` folder | It failed processing 3 times (**Failures before quarantine**) | Admin, Mailboxes, Quarantined mail | Fix the cause, then **Reset** to retry or **Dismiss** |
| Every reply makes a new ticket | A gateway rewrote the Message-ID chain and the subject lost its `[PREFIX-123]` tag | The outgoing Message-ID and the reply's In-Reply-To | Keep the tag in the subject; fix the gateway |
| A reply to a closed ticket did not appear | The ticket is in the status named Closed; the sender was told to open a new ticket | The ticket status | Open a new ticket, or Reopen |
| Nothing is sent | The queue job is not running, no SMTP settings, or rows are exhausted | Maintenance, Mail Queue; Scheduled jobs | Schedule the job; set SMTP; press **Resend this email** |
| "Outbound email gave up" alert | A message failed all 5 attempts (waits 5, 15, 60, 240 minutes) | Mail Queue | Fix the cause; **Resend this email** resets attempts to 0 |
| A message fails at once and is never retried | Invalid sender or recipient address, or a recipient domain with no MX record (a DNS outage can look the same) | Mail Queue row | Correct the address; check DNS |
| Mail unsent for two days was cancelled | With only an SMTP host set (no provider), mail waiting over 48 hours is cancelled | Mail Queue | Resend if still needed |
| A large attachment is missing from the ticket | Files over 25 MB (50 MB per message) are not imported; the message says what was left out | The ticket's note; **Intake limits** | Raise the limits, or get the file another way |
| "`<N>` file(s) uploaded, `<M>` skipped (invalid or unsupported type)" | The extension is not on the allow-list for that page | The file types | Zip the file, or use a page that accepts the type. See [Facts and limits](facts-and-limits.md#files-and-uploads) |

## Tickets and SLA

| Symptom | Likely cause | What to check | Fix |
|---|---|---|---|
| A ticket vanished from the default list | Its status is Parked | The status | Use **Show parked**, or untick Parked |
| A parked ticket breached its SLA unseen | Parked does not pause the clock | The status switches | Also tick **Pauses the SLA clock** |
| A ticket will not close | An outtake form is unsigned or an outtake worksheet is not finalized | The ticket's outtake section | Complete the outtake |
| "Nothing to submit: write a reply, log some time or choose a different status." | The reply form was submitted empty | The form | Write a reply, log time or change the status |
| The single Delete on a ticket does nothing | The ticket is closed | The status | Tickets cannot be archived; see [Data retention: Archive, Trash and Delete](../concepts/14-data-retention-archive-trash-delete.md) |
| Open counts differ between pages | Parked and counts-as-closed statuses are left out of different views | The status switches | Compare the switches. See [Ticket lifecycle](../concepts/11-ticket-lifecycle.md) |
| A request that needs approval never moves | Approval reminders, escalation and time-outs run only when the **Approval worker** is on (off by default), or the approver has not answered | Settings; the approval list | Switch the worker on; chase the approver |
| No SLA warning or breach event arrives | The events are sent only for open, unparked tickets and only when a webhook or rule listens | The listeners | Add a webhook or rule for `ticket.sla_warning` and `ticket.sla_breached` |
| A rating shows that the customer did not give, or cannot be changed | The star links in the email rate with one click and the first rating wins, so a mail scanner that opens links can use it | The ticket's rating | The first rating is kept; prefer scanner exclusions for the link |

## Scheduled jobs and Redis

| Symptom | Likely cause | What to check | Fix |
|---|---|---|---|
| Nothing scheduled happens | **Enable Cron Job** is off, or no cron line exists | Scheduled jobs notices; Server status "Main cron" | Switch the setting on; add the line. See [Scheduled jobs](../concepts/12-scheduled-jobs.md) |
| "Enable Cron Job in Settings before running the main cron job." | You pressed **Run Now** with the switch off | Settings, Notifications | Switch it on |
| "Run Now is unavailable until exactly one main cron job is installed for this instance." | None or several main cron lines | `/etc/cron.d/rivetit-<domain>` | Install the line, or remove the extras |
| "No main cron/cron.php job is installed for this instance." | The installer skipped it because jobs for this folder already existed | The cron.d file | Add the line by hand after reading the warning about duplicate mail |
| "Multiple main cron jobs target this instance." (red notice) | Duplicate lines | `/etc/cron.d` | Remove the extras |
| "Could not save the cron schedule. Check the five timing fields or ask the server administrator to check the Cron Manager helper." | A timing field is invalid, the line changed since the page loaded, or the helper is missing | The five fields; the helper | Re-open the page and retry; install the helper as root |
| "This cron job is not available for editing. Reload the page or ask the server administrator to install the Cron Manager helper." | The helper is not installed on a host that predates it | The helper | `install-cron-manager.sh` as root. See [Upgrade and roll back](../operators/04-upgrade-and-rollback.md) |
| A job prints "is already running" and stops | Its lock is held by another run | The lock's age (5 minutes to 1 hour by job) | Wait for the lock to expire; it also clears when the script ends |
| Jobs run twice | Redis is down, so there is no lock | **Redis** page | Restore Redis |
| Last successful run is old | The main job stopped finishing | Server status warns at 3 hours; App log category Cron | Check the cron line, the log file permissions and Redis |
| A page says it is "reconnecting", or live updates never arrive behind my proxy (the wording is not in RivetIT itself; it may come from the browser or proxy: not verified) | The reverse proxy buffers the event streams, so nothing reaches the browser until the stream ends. Streams are short on purpose (45 or 60 seconds) and the browser opens a new one each time | Browser developer tools, Network tab: is the stream request held with no data? Is Redis connected? | Turn response buffering off for the stream addresses and keep the idle timeout above 20 seconds. See [Live updates behind a reverse proxy](../operators/03-hardening-and-web-routes.md#live-updates-behind-a-reverse-proxy) |
| A stream answers 429 | That person already has 6 open streams (many tabs) | Open tabs | Close tabs; the counter expires after 75 seconds |
| Signed out although the tab stayed open | A tab does not keep you signed in: the 8-minute keepalive only stops PHP discarding the session file, and the idle timeout (default 480 minutes) counts real activity only | **Idle timeout**, **Maximum session length** | See [Sign-in and sessions](../concepts/03-sign-in-and-sessions.md#sessions) |
| Open tickets do not update by themselves | Redis is down or the host is wrong, so live push is skipped | **Redis** page; `systemctl status rivetit-redis` | Fix Redis; saving still works. See [Redis: what depends on it](../concepts/13-redis-what-depends-on-it.md) |
| Server status shows Redis "Not reachable" after a save (the Redis page shows "Redis settings saved, but it could not connect.") | It was saved with **Save even if it cannot connect right now** | The host and port | Fix them, then **Test and save** |
| An integration gets 429 | The API limit is too low | **Requests per minute, per token** | Raise it |
| Job queue shows "Failed for good" | A job used all its tries (webhook 5, rule action 3, chat sync 3) | Administration, Settings, Job queue | Fix the cause, then retry the job |
| "Redis settings saved, but it could not connect." | The saved details do not work | The details | Correct them |
| "The Redis address changed, so the stored password was removed. Enter the password again if the new server needs one." | A different host or port was saved | The password field | Enter the password |

## Backups, updates and keys

| Symptom | Likely cause | What to check | Fix |
|---|---|---|---|
| Backup buttons are disabled | No passphrase of 16 or more characters is saved | **Backup encryption passphrase** | Save one. See [Backup formats](../operators/05-backup-formats.md) |
| `backup.sh`: "Refusing to run as root from a tree the web user can modify" | The script was run from the application folder | The path | Run the root-owned copy in `/usr/local/lib/rivetit/deploy` |
| Backup runs end in exit 6 every night | The dump check times out | The timer's environment | Raise `RIVETIT_BACKUP_DUMP_CHECK_TIMEOUT` |
| Backup exit 5, archive marked unrestorable | The dump holds something the restore tools refuse (for example an object created under another database account) | The message names the object | Fix the object and back up again |
| Backup exit 4 | No table snapshot | The log | The archive is usable but the drill skips its row-count check |
| Backup exit 3 | The off-site copy failed | `/etc/itflow/offsite.conf`; credentials; network | Fix and run again. The local archive is intact. The shipped example file is active as written, so installing it unedited makes every run exit 3 |
| Drill says "not configured" (exit 2) | The drill account or password is missing | **Restore drill** card | Create the account, save the card. See [Disaster recovery and the restore drill](../operators/06-disaster-recovery-and-drill.md) |
| Drill fails with a checksum or decrypt message | The archive is damaged or the passphrase is wrong | The `.sha256` file | Fetch the archive again; check the passphrase |
| "Settings key for this backup" fails in the drill | The `.settings-key` file or escrow copy is missing or from another installation | The file next to the archive | Supply it |
| Secrets read as empty after a restore | The settings key or key file was not put back | `php scripts/keys_cli.php status --inventory` | Restore with `--key-file` and `--settings-key-file`. See [Keys and escrow](../operators/07-keys-and-escrow.md) |
| "key file unusable" on the Encryption keys panel | The key file is damaged or the wrong one | The file and its mode | Restore the offline copy. RivetIT does not fall back to the legacy key |
| "A key file already exists" | `generate` never overwrites | `keys_cli.php status` | Use `add-key` to rotate |
| "The directory of the key file is not writable by this user" | `keys_cli.php` was run as the web user | The user | Run it as root |
| "N stored value(s) still use key" | Rewrap is not finished | `rewrap_cli.php --dry-run` | Repeat the rewrap until 0, then retire the key |
| "Credential vault is locked for this session - sign in with your password to view, copy, or add credentials." | The sign-in did not unlock the vault (single sign-on, or a passkey without a recoverable copy) | How the person signed in | Sign in again with the password. Writes are refused while locked |
| Vault v3 fields unreadable on the mobile app | Tokens issued before the switch have no data key | The app | Sign in again |
| `update.sh`: "update.sh must be run from the root-owned copy of the deploy tooling" | The script was started from the application folder | The path | Run `sudo /usr/local/lib/rivetit/deploy/update.sh ...`. See [Upgrade and roll back](../operators/04-upgrade-and-rollback.md) |
| "Refusing to update without a backup." | Neither `--passphrase-file` nor `--no-backup-confirmed` was passed | The command | Pass one |
| "Pre-update backup failed ... Aborting the update" | The backup failed; nothing was changed | The backup log | Fix and run again |
| "Refusing to update: .git is owned by ..." or "writable by group or others" | The git folder is not owned by the update user, or is group-writable | The owner and mode | `sudo chmod -R go-w <app>/.git && sudo chown -R <update user> <app>/.git` |
| "the update cannot fast-forward" | The server has commits the channel lacks | `git status` | Nothing was changed; resolve the local commits |
| "Switching now would install older code on a newer database" | A channel switch that would go backwards | The channel | Refused on purpose |
| Composer errors during an update | The server cannot reach `github.com`, or composer is missing | Outbound access | The code was updated but the database steps did not run; fix and run `update_cli.php --update_db` |
| Update page shows "Server step required after this update." | The backup, restore-drill and update tooling must be installed as a root-owned copy. Web routes have their own banner, "Web server routes need attention" (see [Server hardening and web routes](../operators/03-hardening-and-web-routes.md#the-web-route-check-server-status)) | The page's note | Run the root steps. See [Upgrade and roll back](../operators/04-upgrade-and-rollback.md) |
| `/health/ready.php` answers 503 `not_ready` | A check in the `checks` object failed, for example a database older than the code | The `checks` object | Run the database step (the exact check values come from the core package: not verified) |
| A backup or drill timer fails with `[REFUSED]` | It still runs from the web folder | The unit file | `sudo deploy/install-trusted-tooling.sh --repoint-units` |
| Administration, Settings, RivetDocs says "Run the database update first" and cannot be saved | Known problem in builds before database 2.6.256: the page and its save handler used two settings columns that no update created | **Administration, Update**, the database version tile | Run the database update so it reaches 2.6.256 or later (the beta is at 2.6.257); then switch **Show the RivetDocs link on client pages** on and save the address |

## Server install and web routes

| Symptom | Likely cause | What to check | Fix |
|---|---|---|---|
| Installer: "composer install failed" | The machine cannot reach `github.com` | Outbound access | Fix the network and run again. See [Install on a server](../operators/02-install-baremetal.md) |
| Installer: "Refusing to run as root from ..." | The clone is writable by someone else, owned by the web account, or holds a symbolic link | The clone | Clone again as your own user in a private folder |
| Installer: "already exists, is non-empty, and does not look like a RivetIT checkout" | The app folder holds something else | The folder | Pick another `--app-dir` or empty it |
| Installer: "nginx -t failed" | The new site file has an error; it was disabled again | `sites-available` | Read the file and fix |
| "php-fpm config test failed - NOT reloading" | A hardening setting clashes with your PHP build | The file; the `.bak` copy | The file is put back as it was; adjust |
| The sign-in page asks for setup again | The setup did not finish | `/setup/` | Open `/setup/` or restore |
| Docker: the wizard cannot write `config.php` | `DOCKER_UID` and `DOCKER_GID` do not match the owner of the clone | `.env` | Fix and run `docker compose up -d`. See [Install with Docker Compose](../operators/01-install-docker.md) |
| Docker: "container name is already in use" | A second stack on the same host | `RIVETIT_CONTAINER_PREFIX` | Give each stack its own prefix |
| Docker: an empty database after upgrading an old stack | `DB_NAME` and `DB_USER` fall back to `itflow` when unset | `.env` | Set them to the original values |
| Docker: cannot reach the site from another machine | The port is published on 127.0.0.1 | `APP_BIND` | Use a reverse proxy, or set `APP_BIND` |
| A page answers 404 for an uploads or backups address | Backups and the private upload folders (`/backups/`, `/uploads/kb/`, `/uploads/task_attachments/`) answer 403, denied on purpose. An uploads file that does not exist answers 404 | The access path | Use the page that hands the file out |
| Server status shows "Web server is missing routes (`<N>`)" | The routes file is out of date after a release | `apply-web-routes.sh --check` | Preview with `--dry-run`, then apply. See [Server hardening and web routes](../operators/03-hardening-and-web-routes.md) |
| Server status, Web server group: "answered HTTP N, expected X" or "the NAME header is missing" | A test page got a different answer than the shipped routes promise: the route or its header is not in the web server | The row names the feature and the nginx location | Run the command in the row, then **check it now**. See [The web route check](../operators/03-hardening-and-web-routes.md#the-web-route-check-server-status) |
| Server status, Web server routes shows SKIP with a note | The check could not judge: Docker, not nginx, the server cannot reach its own address, or a proxy changes answers | The note | Run `apply-web-routes.sh --check` on the server. See [The web route check](../operators/03-hardening-and-web-routes.md#the-web-route-check-server-status) |
| Server status: "Web server routes file" is amber | The installed routes file differs from the shipped one, or is absent (older inline install) | The row | Run the command shown, preview with `--dry-run` first |
| `apply-web-routes.sh`: "No nginx vhost with server_name ... was found" | The domain is not in a `server_name` under `sites-enabled` or `conf.d`, or the site file is not readable by the application account | The site file | Name it with `--vhost` |
| `apply-web-routes.sh`: "Needs a manual change" | An `allow`, `deny` or redirect sits inside a RivetIT location, or there is a second PHP socket | The site file | Follow the printed steps |
| Passkeys or emails show the wrong address | `$config_base_url` is wrong | `config.php` | Correct it and reload PHP-FPM. See [Configuration and environment reference](../operators/09-config-and-env-reference.md) |
| A `RIVETIT_REDIS_*` variable is ignored | PHP workers do not see your shell environment | `/etc/rivetit/redis.env` | Put the value in `/etc/rivetit/redis.env` |
| "The module state file could not be written (`<folder>`). Make that directory writable by the web server user, then save the switch again." | The endpoint module's state folder is not writable | `RMM_STATE_DIR` | Make the folder writable |
| Locked out by ufw | The SSH port is read from SSH configuration files and a port set another way is not seen | Console access | Add it with `--allow-port` |

## Endpoint agent

| Symptom | Likely cause | What to check | Fix |
|---|---|---|---|
| A device sits on "pending approval" | It is waiting for a person; a pending device is offered no jobs | Device approvals list | Approve or reject it. See [Endpoint agent lifecycle](../concepts/15-endpoint-agent-lifecycle.md) |
| Enrollment answers 503 `module_disabled` | The endpoint agent service is off | **Turn on the endpoint agent service**; Service URL | Switch it on. Enrolled agents back off to about one attempt an hour |
| Enrollment answers 403 `forbidden` instead | The module gate's state file is missing, stale or unreadable | `backups/rmm-state/rmm_state.json` | Fix the folder, then save the endpoint agent switch again (the page writes the state file when you save it) |
| Enrollment answers 426 `tls_required` (documented; not verified in this repository) | Plain http, or a public proxy sending `X-Forwarded-Proto` | The service URL and proxy | Use https; a proxy on a public address is not trusted |
| Enrollment answers 401 | Invalid, revoked or expired token (one uniform message) | The token's age and uses | Make a new token |
| Enrollment answers 403 `device_limit` (not verified in this repository) | A new device is over the installation's device limit | The limit | Raise it; a re-enrollment is not counted |
| Enrollment answers 429 (numbers not verified in this repository) | 10 failures or 60 attempts in 600 seconds from one address | The address | Wait 600 seconds |
| Check-in answers 401 `revoked`, `invalid_token` or `expired` | The device was revoked or retired; was rotated; or its credential ran out (the 365-day life is not verified in this repository) | The device page | Enroll the device again |
| Check-in refused, clock far wrong | The device's time stamp is more than 900 seconds in the future (not verified in this repository) | The device clock | Fix the clock |
| A job shows **expired** | The agent did not start it within **Job expires if not started (s)** (3600 by default) | The device's last check-in | Queue it again |
| A job is stored as failed with reason `context_mismatch` | The agent ran in a different execution context than asked | The job's context | Run it as System, or fix the device |
| Queueing a job is refused with `context_unsupported` | The device did not announce that context (Restricted or Current user) | The device's capabilities | Use another context |
| Agent updates: the test device is not updating | A pilot release left at 10 percent; the device's bucket is not below it, or the device runs an older version than the release's **Min version** | The release row | Raise the percentage. See [Agent updates and rollout](../concepts/16-agent-updates-and-rollout.md) |
| A version is skipped for one device, and the Devices table shows "Update to X failed" | The device reported that version failed or rolled back (the reason it gave is shown after the colon) | The red note under the agent version in **Administration, Settings, Endpoint agent, Overview, Devices**; the **Agent update** line on the device page | Fix the cause, then press **Clear failed updates** in that device's row and confirm: the device is offered the version again at its next check-in if its ring and the rollout allow it. **Push X now** on the device page does the same for one version. Offering the same build again (**Offer as update**, **Publish** or **Publish release**) clears the version for every device of that operating system. The button is not shown for revoked or retired devices |
| The Agent update line on the device page is missing | The line is filled in after the page opens and needs RivetCore rc.83 or later; an older Core hides it and the **Push** button. The device must also have checked in | The installed RivetCore version | Update RivetCore; nothing else changes meanwhile |
| The Agent update line says the device is not offered the newest agent | The line names the reason: another ring, outside the rollout percent, marked failed, agent too old for the **Min version**, no build for this operating system or architecture, no https service URL, or agent updates switched off | The words on the line | For the first four reasons press **Push X now** (administrator rights; it is audited as "Agent Update Pushed"). The other three need a build uploaded, an https Service URL or the **Agent updates** switch. See [Agent updates and rollout](../concepts/16-agent-updates-and-rollout.md) |
| The same agent version seems to appear several times in Agent binaries | Older releases listed one row per build, and Windows and Linux builds of a version are separate rows | **Administration, Settings, Endpoint agent, Agent updates** | The table now shows one card per version with a chip for each build ("Windows x64", "Linux arm64"). **Make current**, **Offer as update**, **Deactivate** and **Reactivate** act on every build of the version; the old per-build table is under **Advanced: per build**. Versions older than the one before the current one fold under **Older versions** |
| Execution control shows no lifted suspension, or a red banner for a suspension that was lifted | Older builds asked only for active suspensions, and treated a lifted whole-instance suspension as a banner | **RMM, Execution control** | Current builds list lifted suspensions too, as **Lifted** with who lifted them and the reason, and show the red banner only for an active whole-instance suspension. A lifted suspension has no **Resume** box |
| Hosted release never offered | The Service URL is not https, or **Agent updates** is off (the update endpoint answers 503 `feature_disabled`) | The settings | Fix them |
| Windows patch run did not install | The Windows install path has never been run on a real machine | The patch run | Dry run first, then one machine in the pilot ring |

## Training and the kiosk

| Symptom | Likely cause | What to check | Fix |
|---|---|---|---|
| "This device is not set up for training." | The device was revoked, expired, or its asset changed or was archived | The device in Devices & PINs | **New start URL**, or set the device up again. See [Training and the kiosk](../concepts/17-training-and-the-kiosk.md) |
| The kiosk answers 404 as if it were off | The 2.6.93 and 2.6.94 database updates are missing | The Update page | Run the database update |
| Everyone is locked out at shift start | The caps count honest typos too | **Device and system caps** | Raise the all-devices cap; unlock people. See [Kiosks, devices, PINs and fleet links](../45-kiosks-devices-pins-and-fleet-links.md) |
| All PINs and setup codes stopped working | The settings encryption key in `config.php` was rotated | `$config_settings_enc_key` | Restore the old key, or issue new PINs |
| A start link will not open the kiosk | Start links are shown once; the cookie was cleared | The device | Issue a new start link |
| An iPad enrolled in Safari does not share the Home Screen app's cookies | They are separate cookie stores | The enrolment method | Enroll from the Home Screen app |
| The nightly record chain check never runs, temporary devices expire late | The two training cron jobs are not scheduled | Scheduled jobs | Schedule `training_kiosk_cron.php` (10 minutes) and `training_cron.php` (daily) |
| A must-pass quiz is locked | The learner used all tries | The course run | A trainer or agent grants 1 to 5 extra tries (reason of 5 to 255 characters) or restarts the run (the old run is abandoned and a new one opens on the current version). Needs Training edit access (level 2) or administrator |

## Guest links and files

| Symptom | Likely cause | What to check | Fix |
|---|---|---|---|
| "No item to view. Check with the person that sent you this link to ensure it is correct and has not expired." | The key is wrong, the share expired, or the record was deleted. "Item cannot be viewed at this time..." means the share was deactivated or its view limit was used | The share's expiry and views | Send a new link. See [Employee portal and guest links](../concepts/04-portal-and-guest-access.md) |
| "Oops, something went wrong! Please raise a ticket if you believe this is an error." on a ticket link | The key is wrong or the ticket no longer exists | The ticket | Send the current link |
| A credential link says the key is missing | The part after `#` was cut off when copied | The link | Send it again whole |
| A "view once" share was used before the recipient opened it | A mail scanner opened the link | The Share Viewed notification | Use an expiry instead of "view once" |
| An approval was answered without the approver | A mail scanner opened the approval link (it changes state when opened) | The recorded answer ("Guest link" and the address) | Re-ask; consider scanner exclusions |
| Equipment return paperwork blocks closing | An outtake form is unsigned | The ticket | Get the signature |
| A file upload is refused | The extension is not allowed, or the file is over 500 MB | The type; the size | See [Facts and limits](facts-and-limits.md#files-and-uploads) |

## Audit trail

| Symptom | Likely cause | What to check | Fix |
|---|---|---|---|
| Audit check shows BROKEN | An entry was edited, removed or reordered, or one verified earlier is gone | The message names the entry number; the optional file copy | Review the trail, compare, restore from a backup if the change was not yours. See [The audit log and the hash chain](../concepts/06-audit-log-and-chain.md) |
| Audit check shows "Key changed" or "Key missing" | The settings key is not the one that sealed the chain | `$config_settings_enc_key` | Restore the old key. This is not a tamper finding |
| Audit check shows "Nothing sealed yet" | No sealed entries | The cron | Wait for the next cron run |
| Audit check shows "Not checked yet" | No check has run | The page | Press **Verify now** |
| An old log entry I need is gone | It is older than the retention number; deletion is permanent | **Log retention**, **Audit trail retention** | Restore from a backup. See [Data retention: Archive, Trash and Delete](../concepts/14-data-retention-archive-trash-delete.md) |
| An asset sits in the Trash past 30 days with "waiting: `<reason>`" | It still has a live agent and remote management is off, or the agent could not be revoked | The reason on the Trash page | Fix it; the job retries the next day |
| A department "cannot be deleted" | It has training records | The department | Archive it |
| A Knowledge Base article is still on disk after Delete | Staff Delete only archives | The Archived articles page | An administrator removes it for good |

## Related guides

- [FAQ: questions people often get wrong](faq.md)
- [Facts and limits](facts-and-limits.md)
- [Glossary](glossary.md)
- [Scheduled jobs](../concepts/12-scheduled-jobs.md)
- [Redis: what depends on it](../concepts/13-redis-what-depends-on-it.md)
