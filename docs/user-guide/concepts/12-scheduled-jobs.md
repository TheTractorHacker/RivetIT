# Scheduled jobs

What runs in the background on a RivetIT server, when, and what stops it. For administrators and for the person who runs the server.

## In one minute

RivetIT does a lot of work when nobody is clicking: it sends queued email, reads the support mailbox, creates recurring tickets, closes resolved tickets, builds backups, refreshes domain and certificate details and removes old log rows. None of that happens inside the web pages. The server's clock (cron) starts small scripts at fixed times, and the main script, `cron/cron.php`, runs every 5 minutes on a standard install.

Two things must be true for the main script to do anything: a cron line exists on the server, and **Enable Cron Job** is switched on in Settings. A new install has the line but not the switch, so nothing runs until an administrator turns it on. Redis is not required; it only stops two copies of the same job from running at once.

## How it works

![A flow chart of the main cron job: lock check, the Enable Cron Job switch, housekeeping, a bounded pass over queued jobs, retention, the sections run one after another with failures logged, then the closing log line](diagrams/scheduled-jobs.png)

<details><summary>Where this comes from in the code</summary>

| Step | Code |
|---|---|
| 1 | deploy/install.sh, function install_cron_entry (writes /etc/cron.d/rivetit-DOMAIN); docker/supervisord.conf for containers |
| 2, 14 | cron/cron.php (call to rivetCronGuard with 1800 s); includes/redis_guards.php, functions rivetCronGuard and rivetLocks |
| 4 | cron/cron.php (config_enable_cron check) |
| 6 | cron/cron.php, section "CLEAN UP (OLD) DATA" |
| 7 | cron/cron.php (call to rivetRunJobWorker with 50 and 25); includes/event_bus.php |
| 8 | cron/cron.php, section "Retention"; see the data retention page |
| 9, 10, 11 | cron/cron.php (the sections); includes/cron_guard.php, function cronSectionFailed |
| 12 | cron/cron.php, block "ANALYTICS DELIVERY" (requires metrics_rollup, report_scheduler, crm_reminders, task_reminders, catalog_approvals, then asset_trash) |
| 13 | cron/cron.php (last logApp line); admin/cron.php (Last successful run) |

</details>

### The same flow as text

The main job fires every 5 minutes as installed. Separate system cron lines start the other scripts on their own schedules; those use the same lock idea but each has its own checks.

1. **Cron:** The server clock starts the main cron script as the web server user → go to step 2.
2. **Redis:** Is another copy of this job still running? (lock held) → yes: go to step 3; no: go to step 4.
3. **RivetIT:** Print 'already running' and stop quietly
4. **RivetIT:** Is Enable Cron Job switched on in Settings? → no: go to step 5; yes: go to step 6.
5. **RivetIT:** Print 'Cron is not enabled' and stop; nothing else runs
6. **Database:** Housekeeping: delete expired links, old notifications, old queued mail and sign-in records → go to step 7.
7. **RivetIT:** Work through up to 50 queued jobs for at most 25 seconds (webhooks, rule actions) → go to step 8.
8. **Database:** Retention: delete log rows older than your Log retention and Audit trail retention → go to step 9.
9. **RivetIT:** Run each section in turn: alerts, recurring tickets, auto-close, backups, syncs, rules → go to step 10.
10. **RivetIT:** Did one section or row fail? → yes: go to step 11; no: go to step 12.
11. **RivetIT:** Write the error to the App log and carry on with the next section → go to step 12.
12. **RivetIT:** Write the daily ticket snapshot, run reports, CRM and task reminders, catalog approvals, then the asset Trash clean-up → go to step 13.
13. **RivetIT:** Write 'Cron executed successfully' to the App log; the Scheduled jobs page shows it → go to step 14.
14. **Redis:** Release the lock when the script ends (or it expires after 30 minutes)

*Note: Without Redis there is no lock: two overlapping runs can both go ahead.*

## Details

### Two kinds of schedule

- **The main job**, `cron/cron.php`. One cron line, every 5 minutes as installed. It contains most of the work as sections (see step 9 above).
- **Separate scripts**, each with its own cron line and its own checks. The installer adds them once each and never overwrites a schedule an administrator changed.

On bare metal the lines live in `/etc/cron.d/rivetit-<domain>` and run as the web server user. In the Docker image a supervisor loop runs only three scripts, each every 300 seconds: the main job, the outgoing mail queue and the ticket email parser. Any other script needs its own runner in a container install.

### The jobs the Scheduled jobs page knows

Administration, Maintenance, **Scheduled jobs** (the Cron Manager) describes 23 scripts. The **Run now** column says whether the page offers a **Run now** button; a job that sends real email, reads the live mailbox or writes to outside systems is deliberately without one and only runs on its schedule.

| Job (script) | What it does | Installer schedule | Run now |
|---|---|---|---|
| Main cron (`cron.php`) | Recurring tickets, overdue notices, reminders, housekeeping, retention | every 5 min | Own **Run Now** button at the top |
| Outgoing mail queue (`mail_queue.php`) | Sends queued email | every 5 min | No (sends real email) |
| Ticket email parser (`ticket_email_parser.php`) | Reads the support mailbox into tickets and replies | every 5 min | No (reads the live mailbox) |
| Outlook calendar sync (`outlook_schedule_sync.php`) | Keeps scheduled tickets and Outlook calendars in step | every 15 min | No |
| CRM reminders (`crm_reminders.php`) | Follow-up reminders | inside the main job | No (sends real email) |
| Task reminders (`task_reminders.php`) | Notifies people on a project task when its reminder arrives | inside the main job | No (in-app and push, no email) |
| Service catalog approvals (`catalog_approvals.php`) | Reminders, delegation, escalation, timeouts for approvals | inside the main job | No |
| Quality integration worker (`quality_worker.php`) | Sends queued events to the separate quality system | every 5 min | No |
| Scheduled reports (`report_scheduler.php`) | Emails reports on their schedules | inside the main job | No (sends real email) |
| Domain refresh (`domain_refresher.php`) | Domain expiry and DNS details | daily 03:00 | Yes |
| Certificate refresh (`certificate_refresher.php`) | Certificate expiry dates | daily 04:00 | Yes |
| Scheduled backup (`backup_cron.php`) | Builds an encrypted backup when due, removes old ones | hourly at minute 7 | Yes |
| Restore drill (`restore_drill.php`) | Restores the newest backup into a scratch database and checks it | daily 03:45 | Yes |
| Device metrics collection (`metrics_collect.php`) | The script that collects, rolls up and prunes device metrics | every 5 min | Yes |
| Ticket metrics roll-up (`metrics_rollup.php`) | Writes a daily ticket-flow snapshot (opened, resolved, closed, open backlog) used by dashboards and reports | inside the main job | Yes |
| Endpoint agent build check (`agent_build_check.php`) | Follows an agent build and publishes it | every 5 min | Yes |
| Integration job worker (`integration_worker.php`) | Processes queued integration jobs | not installed; the main job does a bounded pass | Yes |
| Odoo directory sync (`odoo_sync_cron.php`) | Nightly employee directory sync | daily 04:30 | Yes |
| Employee workflow reminders (`workflow_cron.php`) | Reminds assignees of due and overdue workflow tasks | every 15 min | Yes |
| Training daily tasks (`training_cron.php`) | Ledger check, reconcile assignments, compliance snapshot | daily 05:15 | Yes |
| Training kiosk upkeep (`training_kiosk_cron.php`) | Closes stale kiosk sessions | every 10 min | Yes |
| Training worker (`training_worker.php`) | Odoo, daily and discovery tasks | `--task=odoo` every 10 min; `--task=daily` 05:40 | Only from its schedule line (needs an argument) |
| UniFi sync (`unifi_sync_cli.php`) | Pulls devices and clients from UniFi into assets | not installed; the main job syncs each enabled controller at most every 15 minutes | Yes |

The daily asset Trash script (`asset_trash.php`) runs inside the main job and is not in this list (see [Data retention](14-data-retention-archive-trash-delete.md)). Times are the server's time zone.

### Settings and switches that change it

| Setting | Where | Effect |
|---|---|---|
| **Enable Cron Job** | Settings, Notifications ([reference](../reference/02-mail-and-notifications.md#enable-cron-job)) | Off: the main job, the mail queue, the domain and certificate refreshers and the metrics collector exit at once. Default off. |
| Schedule of each line | Scheduled jobs, **Edit schedule** ([reference](../reference/10-operations-and-maintenance.md#scheduled-jobs-schedule-editor)) | Changes only the five timing fields of one line. Needs the Cron Manager helper installed by root. |
| Log retention, Audit trail retention | Settings, Security and Compliance ([reference](../reference/04-users-roles-and-security-a.md#log-retention)) | How much the main job deletes each run. |

Other scripts also check their own feature switch (for example mailbox reading, the Quality module, the restore drill, device metrics). Those switches are covered on the pages for each feature; they are not all listed here.

### Locks: one copy at a time

Most scripts take a lock named after the job in Redis before they start. If it is held they print "is already running" and stop. The lock is released when the script ends and expires on its own if the script dies. The expiry differs by job: 5 minutes for the mail queue, the mailbox parser and the integration worker; 10 minutes for most small jobs (reports, calendar sync, reminders, workflow reminders, kiosk upkeep, device metrics collection, the standalone Trash script); 15 minutes for the build check and certificate refresh; 30 minutes for the main job, domain refresh and the Training daily job (the ticket metrics roll-up has a 30 minute lock only when run on its own, not inside the main job); 1 hour for the backup script and the Odoo sync. The mail queue and the mailbox parser also use a lock file in the system temp folder, treated as stale after 10 and 5 minutes. The Quality worker and the Training worker use a lock file in the system temp folder instead of Redis, so they still run one at a time with Redis off. The restore drill and the UniFi CLI script take no lock. With Redis off or unreachable the Redis lock is skipped and the script runs anyway ("fails open"). See [Redis: what depends on it](13-redis-what-depends-on-it.md).

### What the page shows

**Last successful run** comes from the App log line "Cron executed successfully", written at the end of every complete main run. **Last activity** for other jobs is the time their log file last changed; a quiet job prints nothing when it has nothing to do, so an old time does not prove the job is stuck. The mail queue row also shows how many messages are waiting and failed. **Run now** starts a script once in the background and is limited to 3 starts per job per minute. Saving a schedule and starting a job with a table row's **Run now** button are written to the activity log, and **Run now** also writes an audit entry. The main job's **Run Now** button at the top writes no log or audit line; check the App log (category Cron) for the run itself. Only administrators reach these pages.

The schedule helper accepts exactly five timing fields (numbers, `*`, ranges, steps), refuses anything outside a RivetIT `cron/` script line run as the web server user, and refuses if the line changed since the page loaded.

### Job queue

Webhook deliveries and event-rule actions are queued, not sent inside your page request. A failed job is retried after 1, 5, 30 and then 120 minutes. A webhook delivery gets 5 tries, an event-rule action 3 and a chat sync 3; after the last try the job is marked **Failed for good** (dead letter). Administration, Settings, **Job queue** lets an administrator retry one or all failed jobs, run the worker now, and remove completed jobs older than 30 days. The main job processes up to 50 jobs for up to 25 seconds per run; the integration worker script does up to 50 jobs for up to 50 seconds. Finished jobs are also removed by log retention. Details: [Backup, update, jobs and server](../93-backup-update-jobs-and-server.md#job-queue) and [Automation and event rules](../100-automation-and-event-rules.md).

### What goes wrong

| Symptom | Likely cause | Check |
|---|---|---|
| Nothing scheduled happens | **Enable Cron Job** is off, or no cron line exists | Scheduled jobs page notices; Server status "Main cron" |
| "No main cron job is installed" | The installer skipped it because jobs for this folder already existed | Add the line by hand, after reading the warning about duplicate mail |
| A red notice about several main jobs | Duplicate lines for one install | Remove extras in `/etc/cron.d` |
| Hourly backup job does nothing | With **Enable Cron Job** on, the main job builds due backups and `backup_cron.php` exits | Expected |
| Jobs run twice | Redis is down, so there is no lock | Fix Redis |
| Mail sits in the queue | `mail_queue.php` not scheduled, SMTP not configured, or a stale lock file | Mail queue line on the Scheduled jobs page |

### Who can change it

Administrators change the switch, the schedules and run jobs. The server administrator (root) installs the cron lines and the Cron Manager helper.

## Related guides

- [Backup, update, jobs and server](../93-backup-update-jobs-and-server.md#scheduled-jobs-cron)
- [Monitoring Redis and cron](../operators/10-monitoring-redis-and-cron.md)
- [Redis: what depends on it](13-redis-what-depends-on-it.md)
- [Data retention: archive, Trash, delete](14-data-retention-archive-trash-delete.md)
- [Webhooks and event rules](09-webhooks-and-event-rules.md)
- [Maintenance settings reference](../reference/10-operations-and-maintenance.md#scheduled-jobs-schedule-editor)
