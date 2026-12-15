# Administration: Backups, Updates, Jobs and Server Status

This guide is for whoever keeps the RivetIT server healthy. It covers the **Maintenance** directory: the backup page (encrypted backups, remote storage, recovery status and the nightly restore drill), the Update page (release channel, checks, database updates, history), the scheduled jobs page (the Cron Manager), the job queue, the Server status and tasks page with its copy-ready server commands, the Redis page and the API rate limit, and the deploy scripts that ship with RivetIT. Several of these pages were rebuilt in 26.10.

| | |
|---|---|
| **Where to find it** | Administration → **Maintenance**. Sidebar entries: **Maintenance → Backups**, **Update**, **Scheduled jobs**, **Server status & tasks**, **Redis**, **Credential restore**. The **Job queue** tile is under **Settings**. |
| **Who can use it** | Administrators only. |
| **Turn it on** | Backups and updates work as soon as a backup passphrase is saved. Scheduled work also needs **Settings → Notifications → Enable Cron Job** and a cron entry on the server. |

**UNVERIFIED LIVE.** The pictures come from a demo server that has no git remote, no cron entries, no Redis, no S3 bucket, no drill database account and no nginx. Backup runs and the drill history are example rows made for the pictures. Behaviour on those pages is read from the application code and the maintainers' deployment notes; test each piece on your own server.

## What it's for

- Take backups that you can restore on a new server, and prove that they restore.
- Update RivetIT and its database safely, and choose between the Production and Beta channels.
- See what the server runs on a schedule, run a job now, and change a schedule.
- Watch background work (webhook deliveries, rule actions) and retry what failed.
- Check disk space, Redis, backups and web-server routes from one page, with the exact root commands for anything the web page cannot do.

## A quick tour

![The Maintenance directory with numbered call-outs](images/admin-config/71-maintenance-hub.png)

*Figure 1 — The Maintenance directory. (1) **Scheduled jobs**. (2) **Server status & tasks**. (3) **Backups**. (4) **Update**. Other tiles: Mail queue, Email log, Audit log, Audit trail, App log, Debug, Redis and Credential restore.*

The directory groups its tiles as **Jobs & mail**, **Activity & diagnostics**, **Server** and **Recovery & updates**. Mail queue and Email log are in [Mail Intake and Email Templates](91-mail-intake-and-email-templates.md); the audit and app logs are in [Audit, Compliance and Trust](82-audit-compliance-and-trust.md).

## Common tasks

### Back up RivetIT

Go to **Maintenance → Backups** (titled **System Backup**).

![The Backup page with numbered call-outs](images/admin-config/72-backup.png)

*Figure 2 — Backup. (1) **Download Backup**. (2) **Save to Server**. (3) **Enable automatic backups via cron**. (4) **Backup encryption passphrase**. (5) **Reveal** the encryption key.*

**First, set the backup passphrase.** New in 26.10: no backup is built until a passphrase of at least 16 characters is saved. Until then the page shows a red notice and the download and save buttons are disabled. Enter it in **Scheduled Backups → Backup encryption passphrase** and click **Save Schedule**. Every backup carries the key that unlocks your stored secrets (SMTP and IMAP passwords, RMM and webhook secrets, the credentials vault). That key sits only inside a small manifest, `backup-manifest.json.enc`, encrypted with your passphrase. Keep the passphrase somewhere other than this server: if you lose it you cannot recover the key from a backup.

1. **Download Backup** builds a fresh zip and sends it to your browser without keeping a copy. **Save to Server** stores it in the server's `backups` folder as `itflow_<timestamp>_manual.zip`.
2. Each zip holds `db.sql` (the database), `uploads.zip` (uploaded files), `version.txt` (with checksums and versions), the encrypted manifest and, when the RMM data store is PostgreSQL, `rmm-postgres.dump`. Only the manifest is encrypted. The database and uploads inside the zip are not, so store backups securely.
3. For automatic backups, tick **Enable automatic backups via cron**, choose **Daily** or **Weekly (Sunday)**, set **Keep last N backups** (1 to 90; older ones are deleted) and click **Save Schedule**. The `cron/backup_cron.php` script builds the backup when one is due. Automatic files end in `_auto.zip`. The tiles at the top show the time of the last manual and automatic backup and whether the schedule is on.
4. Under **Encryption Key Backup**, enter your own account password and click **Reveal** to see the master key that decrypts stored credentials after a restore. Keep a copy offline. Revealing it is written to the audit log and raises an in-app notification.

![The Remote Storage card with numbered call-outs](images/admin-config/73-backup-remote-storage.png)

*Figure 3 — Remote Storage (S3-compatible). (1) The upload switch. (2) **Bucket**. (3) **Test Connection**.*

To keep a copy off the server, fill in **Remote Storage (S3-compatible)**: **Endpoint URL** (blank means AWS S3), **Region**, **Bucket**, **Access Key**, **Secret Key**, an optional **Key Prefix** and **Path-style addressing** (on by default, needed by self-hosted services such as MinIO). Tick **Upload backups to S3-compatible storage** to send every manual and automatic backup, then click **Save Remote Storage** and **Test Connection**. A failed upload never undoes the local backup. Once a bucket is saved, **Backup to S3** appears beside **Save to Server** (builds a backup and uploads it without keeping a copy), and each history row gets an upload button.

![The Backup history card with numbered call-outs](images/admin-config/76-backup-history.png)

*Figure 4 — Backup History. (1) Download. (2) Delete (asks to confirm).*

**Restoring** is not done on this page. Restore a backup zip from the setup wizard's **Restore from Backup** step (it has a **Backup passphrase** field for the encrypted manifest) or with `deploy/restore_admin_zip.sh` on the server. A restore replaces the whole database and the uploads folder. **Maintenance → Credential restore** is a narrower tool: upload a manual backup zip to load its credentials and clients tables, decrypt them with a master key you provide, and restore single credentials into your current vault.

### Know that your backups work

Under the backup settings are two cards that answer "would a restore work?".

![The Recovery status card with numbered call-outs](images/admin-config/74-backup-recovery-status.png)

*Figure 5 — Recovery status. (1) **Newest good backup**: **Fresh**, **Stale** or **None**, with the alert age. (2) **Last backup run**: **OK** or **Failed**, its kind and size. (3) **Last restore drill**.*

- **Newest good backup** turns **Stale** when the newest good backup is older than **Backup stale after (hours)** (default 26). It raises an alert.
- **Integration sync watch** (next card) watches every enabled RMM, Intune, UniFi and ManageEngine MDM integration, and scheduled directory syncs, through their sync logs. Each row shows **healthy**, **stale**, failing or dormant, with **Mute**, **Forget history** and **Expected interval** controls. A preview (dry run) never counts as a run.
- **Restore drill** proves a restore. Every night the newest backup is restored into a scratch database named `drill_<date>` using a database account that can touch only `drill_*` databases. It then checks file checksums, the schema version, the table list, row counts against the snapshot in the backup, the training ledger chain, one stored secret and the uploads archive. The scratch database and files are always removed, and the application is never started against it. It is off by default.

![The Restore drill card with numbered call-outs](images/admin-config/75-restore-drill.png)

*Figure 6 — Restore drill. (1) **Run drill now**. (2) The nightly switch. (3) **Drill DB user**. (4) **Backup stale after (hours)**. The drill history at the bottom is example data.*

To set the drill up, a database administrator runs the SQL shown on the card once (it creates an account such as `rivet_drill` with rights only on `drill_%` databases). Then enter the **Drill DB user**, **Drill DB password**, optional **DB host** and the **Row-count tolerance %** (default 5), tick **Run the restore drill every night** and click **Save**. **Run drill now** runs it at once and adds a row to **Recent drills** with **pass**, **warn** or **fail**, the restore time (useful evidence of how long recovery takes) and a **checks** list.

The **Alerts** fields on the same form: **Backup stale after (hours)**, **Failed sync runs in a row** (default 3), **Repeat a problem alert after (hours)** (default 24), **Sync dormant after (days, 0 = never)** (default 14), **Alert email** (blank means every administrator) and the sync intervals for RMM, Intune and UniFi.

### Update RivetIT

Go to **Maintenance → Update**. The page is status first: the top card tells you in one line whether anything needs doing.

![The Update page top card with numbered call-outs](images/admin-config/77-update-status.png)

*Figure 7 — Update. (1) The status banner. (2) The version tiles: **Running**, **Latest on Production**, **Database**, **RivetCore** and **RMM data store**. This demo cannot reach an update source, so the banner reads "Could not check for updates".*

| Banner | Meaning |
|---|---|
| **Up to date** | This server runs the latest release on its channel |
| **Update available** | New changes are waiting on the channel (the count is shown) |
| **Database update needed** | The code is newer than the database |
| **Database is newer than this code** or **Database and code do not match** | Do not run more updates; see **Checks** |
| **Could not check for updates** | The update source could not be reached; the tiles show what is installed |

When something is pending, a card opens with the install button and a **Back up first** switch, on by default and marked **Recommended**:

1. Leave **Back up first** on. It saves a full backup to the server's backups folder (and to remote storage when enabled) before anything changes. If the backup fails, the update does not run. A backup taken in the last ten minutes counts, so a database update straight after an app update does not back up twice. Turn the switch off only to update without a backup.
2. If new code is available, click **Update App** and confirm. It fetches from the channel and installs, then refreshes the PHP packages. A **What this update installs** list shows each pending change. Under the button, **FORCE Update App** discards files changed by hand on the server.
3. If the database is behind the code, click **Update Database**. New in 26.10: one click applies every pending step in order (older versions needed a click per step), and only one database update can run at a time. The **Database** tile then reads **Matches the code**.

A progress panel stays up while the update runs; keep the page open. The updater refuses to start, with a plain explanation, when the server cannot update itself (the **Checks** below) and throttles repeated clicks. Container installs are updated differently; see the deployment notes.

![The Checks card with numbered call-outs](images/admin-config/78-update-checks.png)

*Figure 8 — Checks. (1) What the updater needs, checked on this server without contacting the update source. Red items stop an update.*

The checks cover: PHP can run `git`, git is installed, the folder is a git checkout, the web user can write to `.git` and to the app files, the update source (git remote) is set, updates have been fetched before, no hand-edited files, the database matches the code and the PHP libraries are present. Each says what it found and, if it is wrong, how to fix it.

![The Release channel card with numbered call-outs](images/admin-config/79-update-channel.png)

*Figure 9 — Release channel. (1) **Production**: tested, stable releases, recommended for a live system; it follows `origin/production`. (2) **Beta**: early access, may include unfinished work; use it on a test server; it follows `origin/beta`. (3) **Save channel**.*

After you save a channel, **Update App** moves the server to that channel's branch. Switching never installs older code: a switch that would go backwards is refused. Take a backup first.

New in 26.10.84 to 26.10.91: the Production channel follows the git branch `production`, which was called `main` before. New installs already use it. A server that was already on the Production channel needs this one step on the server after the update (it cannot be done from the page): `git fetch origin && git branch -m main production && git branch -u origin/production production`. Servers on Beta are not affected.

![The Update history card](images/admin-config/80-update-history.png)

*Figure 10 — Update history, newest first: **App**, **Database** and **Channel** entries read from the activity log. The log does not record version numbers.*

If the web server needs a new route after an update (for example for Remote MCP sign-in), a yellow notice appears with the command to run; see **Server status & tasks** below.

A second yellow notice, **Server step required**, appears only when it applies: when a backup or restore-drill timer on the server still runs its script from the web folder, or the root-owned copy of the tooling is behind this install's. Its command now uses this install's own deploy folder and the account PHP runs as. With neither condition true, nothing is shown. Until the step is done the nightly backup fails and the Backup page shows it as failed.

### Scheduled jobs (cron)

Ticket automation, recurring tickets, reminders, expiry alerts, queued email and automatic backups all depend on the scheduler:

1. Tick **Enable Cron Job** in **Settings → Notifications** and save.
2. Make sure the server runs `cron/cron.php` every few minutes. The bare-metal installer writes `/etc/cron.d/rivetit-<domain>` for this, and the container image loops it every five minutes.
3. Separate scripts exist for queued mail (`mail_queue.php`) and mailbox reading (`ticket_email_parser.php`). The bare-metal installer schedules them too; container installs need their own runners.

Open **Maintenance → Scheduled jobs**. The page is the **Cron Manager**.

![The Cron Manager page with numbered call-outs](images/admin-config/81-scheduled-jobs.png)

*Figure 11 — Scheduled jobs on the demo, which has no installed cron entry. (1) **Run Now**, disabled here. (2) The warning that no main `cron/cron.php` job is installed.*

| Part | What it shows |
|---|---|
| **Run Now** | Starts `cron/cron.php` in the background. It works only when exactly one main job is installed for this instance and **Enable Cron Job** is on. |
| Notices | **Last successful run** (from the App log); a warning when no main job is installed; a red notice when several main jobs target this instance (clean up on the server); the schedule of the main job; a reminder when **Enable Cron Job** is off. |
| **Scheduled jobs for this installation** | One row per job found in `/etc/cron.d`: the job, its **Schedule** in plain language, **Last activity** and an **Action** column. |
| **Available but not scheduled here** | Jobs the app has but this server does not schedule (mail queue, mailbox parser, calendar sync, scheduled reports, domain and certificate refresh, scheduled backup, restore drill, training and kiosk upkeep, device metrics, endpoint agent build check, Odoo sync, UniFi sync and more). Each notes what it touches, for example "Sends real email". |

Scheduling a new job still needs a server administrator. Beside each job that runs as the web user and can run on demand, a **Run now** button starts it once in the background. **Edit schedule** appears when the Cron Manager helper is installed (the bare-metal installer installs it). Without the helper the page says schedules are visible but a server administrator must install it to enable editing.

![The schedule builder dialog with numbered call-outs](images/admin-config/82-scheduled-jobs-edit.png)

*Figure 12 — The schedule builder, shown for the installer's five-minute entry changed to Mon, Wed and Fri at 02:30. The demo cannot edit jobs, so this picture opens the app's own dialog on a sample job. (1) **Repeat**. (2) The controls that match the choice. (3) The resulting cron expression. (4) **Save schedule**.*

1. Choose **Repeat**: **Every few minutes** (1 to 59; intervals restart each hour), **Hourly** (minute of the hour), **Daily**, **Weekly** (tick the days), **Monthly** (day of the month; days 29 to 31 are skipped in shorter months) or **Custom cron expression**.
2. For Daily, Weekly and Monthly, set **Time of day**. It follows the server's cron time zone.
3. Check the **Cron expression** and the plain-language summary under it. Only a custom schedule lets you type in the box.
4. Click **Save schedule**. The button stays disabled until the schedule is valid and different from the current one.

Only the five timing fields change; the command stays fixed.

### Job queue

Go to **Settings → Job queue**. It holds background work that should not slow a page: webhook deliveries and event-rule actions (job types `webhook.deliver`, `chat.sync`, `automation.action` and `rmm.ingest`).

![The Job queue with numbered call-outs](images/admin-config/83-job-queue.png)

*Figure 13 — Job queue. (1) **Waiting / retrying**. (2) **Failed for good**. (3) **Retry all failed**. (4) **Process jobs now**. All rows are example data, not a live connection.*

A job that fails is retried after 1, 5, 30 and 120 minutes, then set aside as failed (status **dead letter**, shown as **Failed for good**) so you can look at it. The four tiles (**Waiting / retrying**, **Running**, **Completed**, **Failed for good**) filter the list when clicked. When jobs failed for good, a red box groups them by error: fix the cause first (for example a webhook address), then click **Retry all failed**, or use **Retry** on one row. **Process jobs now** runs the worker once. **Clear old completed** removes completed jobs older than 30 days. The main cron and the scheduled job worker also process the queue, and a job queued by a page is sent right after the page responds. Rules and webhooks are covered in [Automation and Event Rules](100-automation-and-event-rules.md) and [Webhooks, Chat and Notifications](101-webhooks-chat-and-notifications.md).

### Check the server

Go to **Maintenance → Server status & tasks**. It collects what used to need a terminal.

![Server status with numbered call-outs](images/admin-config/84-server-status.png)

*Figure 14 — Server status & tasks. (1) The overall badge: **All healthy**, **Mostly healthy** or **Needs attention**. (2) Shortcuts to Update, Backups, Scheduled jobs, Redis and Remote MCP.*

The page counts checks as OK, to review (**WARN**) or failing, and caches the web-route check for a few minutes. Groups of checks:

| Group | Checks |
|---|---|
| Application and database | Database version, application version, PHP extensions |
| Storage and backups | Disk space, `uploads/` and `backups/` writable, in-app backups, encrypted disaster-recovery backups |
| Scheduled work | Scheduled jobs, schedule editing (Cron Manager helper), main cron, integration job queue |
| Redis | Whether Redis is reachable |
| Web server | Whether the nginx routes the app needs exist (skipped when the server is not served by nginx) |

Below the checks, **Tasks that need the server itself** lists commands to copy into a terminal on the server, because they change the operating system or replace data.

![The server tasks card with numbered call-outs](images/admin-config/85-server-tasks.png)

*Figure 15 — Tasks that need the server itself. (1) Open a task to read why it exists and its warning. (2) **Copy** puts the exact command for this install on the clipboard. The folder names shown are the demo's.*

The tasks are: **Bring the web server routes up to date** (`apply-web-routes.sh`; it backs up the nginx files it changes, tests the result and reloads nginx only if the test passes), **Create the backup passphrase file (once)**, **Encrypted disaster-recovery backup** (`backup.sh`), **Update with a backup first** (`update.sh`), **Preview server hardening (changes nothing)** and **Restore an encrypted backup** (`restore.sh`).

### Redis and the API rate limit

Go to **Maintenance → Redis**. Redis speeds things up: live ticket and chat updates, API rate limits and job locks. It never holds the only copy of anything; if it is down, the app keeps working and only those extras pause.

![The Redis page with numbered call-outs](images/admin-config/86-redis.png)

*Figure 16 — Redis. (1) **Requests per minute, per token**, the REST API rate limit. (2) **Save**. This demo has no Redis, so the badge reads **Not connected**.*

The **Connection** card sets **Host**, **Port**, **Database**, **Password**, an optional **Username (ACL)** and TLS options (CA file, verify the server certificate, client certificate and key). **Test only** checks the connection; **Test and save** refuses to save unless the test passes (tick **Save even if it cannot connect right now** to override). The password is stored encrypted and never shown again. The installer starts a dedicated Redis instance on `127.0.0.1:6380`, which is the address RivetIT expects.

The **REST API rate limit** is the number of requests per minute allowed per token (10 to 100,000; default 300). Over the limit, the API answers `429` with a `Retry-After` header. The counters live in Redis: if Redis is down, the limit is not enforced and the API keeps serving. See [API Getting Started](110-api-getting-started.md).

### The deploy scripts

The `deploy/` folder ships the tools behind these pages. Run them on the server as root; `deploy/README.md` has every flag.

| Script | Does |
|---|---|
| `install.sh` | Provisions a whole bare-metal server: packages, database, TLS and web server, hardening, Redis, the cron entries, the optional RMM agent builder, then the first-run setup |
| `full-restore-deploy.sh` | Asks about restoring from a backup, then calls `install.sh` with the answers |
| `harden.sh` | Applies server hardening (PHP, MariaDB, nginx, firewall, unattended upgrades); a preview mode changes nothing |
| `backup.sh` | The root-only encrypted disaster-recovery backup (database, uploads and a manifest in one encrypted archive; the settings key is written to a separate file to keep off the server) |
| `restore.sh` | Restores that encrypted archive onto an instance (needs `--confirm-restore`) |
| `restore_admin_zip.sh` | Restores the in-app zip from an SSH session |
| `restore_drill.sh` | The root-side restore drill for the encrypted `backup.sh` archives (the nightly drill on the Backup page covers the in-app zips): decrypts to a private folder, restores into a scratch `drill_*` database, verifies and drops it |
| `update.sh` | Backs up, updates the code and runs database updates |
| `apply-web-routes.sh` | Brings the nginx routes up to date |

Two backup systems exist and use different formats: the in-app zip (this page) and the encrypted `deploy/backup.sh` archive. Know which one you are restoring.

## Reference

| Setting | Default |
|---|---|
| Backup passphrase | Required, at least 16 characters |
| Automatic backups | Off; Daily or Weekly (Sunday); keep last 7 (range 1 to 90) |
| Backup stale after | 26 hours |
| Restore drill | Off; row-count tolerance 5% |
| Failed job retries | After 1, 5, 30 and 120 minutes |
| API rate limit | 300 requests per minute per token |
| Mail queue rows kept | 90 days |

| Backup file | Contents |
|---|---|
| `itflow_<timestamp>_manual.zip` / `_auto.zip` | `db.sql`, `uploads.zip`, `version.txt`, `backup-manifest.json.enc`, and `rmm-postgres.dump` when the RMM data store is PostgreSQL |

## Tips and good practice

- Save the backup passphrase first, store it away from the server, and write down where.
- Copy backups off the server (S3 storage or `scp`). A backup on the same disk is not a disaster-recovery plan.
- Turn on the nightly restore drill. An untested backup is unproven.
- Keep a separate offline copy of the master key and of `config.php`.
- Update on the Production channel unless you run a test server. Always leave **Back up first** on.
- Read the **Checks** card whenever an update refuses to start.
- Review **Server status & tasks** after every update; it flags missing web routes.

## Related guides

- [Settings Reference](90-settings-reference.md)
- [Mail Intake and Email Templates](91-mail-intake-and-email-templates.md)
- [First-Time Setup](00-first-time-setup.md)
- [Audit, Compliance and Trust](82-audit-compliance-and-trust.md)
