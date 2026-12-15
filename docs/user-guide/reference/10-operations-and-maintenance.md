# Backups, updates, jobs and server maintenance: settings reference

This chapter lists every setting on the Maintenance pages that have settings: **Backups** (including remote storage, the restore drill and recovery alerts), **Update** (release channel), **Scheduled jobs** (the Cron Manager schedule editor), **Redis** (connection, API rate limit, memory) and **App log** (search filters). The task-by-task story is in [Backups, Updates, Jobs and Server Status](../93-backup-update-jobs-and-server.md); the audit side of the logs is in [Audit, Compliance and Trust](../82-audit-compliance-and-trust.md); the first-run install is in [First-time setup](../00-first-time-setup.md).

**How to read this chapter.** Each page starts with a table that has one row per setting: label, real default (taken from the code, not from the form), and what it does. Settings that can lose data, stop backups, break sign-in to a service or are hard to notice when wrong also have a **detailed block** under the table, linked from the row. Every page here is for **administrators only**: there are no module levels, and a non-administrator gets an "access denied" page. These pages are not hidden behind a module toggle, but scheduled work needs **Enable Cron Job** (Administration → Settings → Notifications) and a cron entry on the server.

> **Careful.** Backups, restores and updates can change or replace live data. This chapter describes buttons such as **Update App**, **FORCE Update App**, **Clear** and the setup-wizard restore; it never asks you to press them. Try changes on a test server first.

All examples use made-up hosts, keys and addresses.

## Backups: scheduled backups and encryption key

**Where:** Administration → Maintenance → **Backups** (page title **System Backup**). **Permission:** administrators only. **Turn on:** nothing to switch on, but no backup is built until a backup passphrase is saved. Automatic backups also need **Enable Cron Job** and the server's cron entry.

![The Backup page](../images/admin-config/72-backup.png)

*Figure 1: The Backups page. The scheduled-backup form and the encryption key card are in the middle; this picture is from the guide.*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Enable automatic backups via cron** <!--f:backup.php#config_backup_auto_enabled--> | Off | Lets the nightly cron script build a backup when one is due. Turn it on for any live server. [Details](#scheduled-backups-switch-frequency-and-keep-count) |
| **Frequency** <!--f:backup.php#config_backup_frequency--> | Daily | **Daily** or **Weekly (Sunday)**: how often a new automatic backup is made. Daily for live systems. [Details](#scheduled-backups-switch-frequency-and-keep-count) |
| **Keep last N backups** <!--f:backup.php#config_backup_retain_count--> | 7 | Backups kept on the server (1 to 90); older ones are deleted after each automatic backup. [Details](#scheduled-backups-switch-frequency-and-keep-count) |
| **Backup encryption passphrase (required, 16+ characters)** <!--f:backup.php#config_backup_passphrase--> | Empty (backups blocked) | Encrypts the manifest that holds the key to your stored secrets. Blank on save keeps the saved one. [Details](#backup-encryption-passphrase) |
| **Your account password** <!--f:backup.php#password--> | Empty | Your own sign-in password, needed to **Reveal** the master encryption key. [Details](#encryption-key-backup-reveal) |

#### Scheduled backups: switch, frequency and keep count
- **What it affects:** whether `cron/backup_cron.php` builds a backup, how often, and how many it leaves on disk. Automatic files are named `itflow_<timestamp>_auto.zip`. The cron script builds one only if none exists yet for today (**Daily**) or for this ISO week (**Weekly**), so running the job often does not create extra backups.
- **Default:** switch off, frequency Daily, keep 7. They come from the settings table defaults.
- **Example:** Daily with keep 14 gives about two weeks of restore points on the server.
- **If set badly:** with the switch off the cron log says "auto-backup disabled" and nothing is made, and the **Recovery status** card turns **Stale** after the alert age. A keep count that is too low deletes the only good copy after a few bad runs; the value is forced into 1 to 90 on save. Keep the copies off-server too (remote storage below), because the keep count only trims the local folder.
- **See also:** [Back up RivetIT](../93-backup-update-jobs-and-server.md#back-up-rivetit), [Scheduled jobs](#scheduled-jobs-schedule-editor).

#### Backup encryption passphrase
- **What it affects:** every backup (download, save to server, S3 and automatic). The backup carries the settings key, which unlocks SMTP and IMAP passwords, RMM and webhook secrets and the credentials vault. That key is only written inside `backup-manifest.json.enc`, encrypted with this passphrase. The database dump and uploads archive in the zip are **not** encrypted, so store the zip securely.
- **Default:** none. Until a passphrase of at least 16 characters is saved, the page shows a red notice, the **Download Backup**, **Save to Server** and **Backup to S3** buttons are disabled, and the cron job refuses to run and raises an in-app notice. **New in 26.10.**
- **Example:** a long random phrase from your password manager, for example `example-only-correct-horse-battery-staple`, saved with **Save Schedule**. Leaving the box blank later keeps the saved phrase. A phrase shorter than 16 characters is refused and nothing on the form is saved.
- **If set badly:** if you lose the passphrase you cannot recover the settings key from a backup, and a restore onto a new server will not be able to read stored secrets. Store a copy somewhere other than this server.
- **See also:** [Back up RivetIT](../93-backup-update-jobs-and-server.md#back-up-rivetit), [Know that your backups work](../93-backup-update-jobs-and-server.md#know-that-your-backups-work).

#### Encryption key backup (Reveal)
- **What it affects:** shows the master encryption key on screen after you type your own account password. Use it to keep an offline copy of the key. Revealing it, or a wrong password, is written to the activity log, and a reveal also raises an in-app notification.
- **Default:** empty field; nothing is stored.
- **Example:** an administrator types their own password, clicks **Reveal**, and files the key in a safe.
- **If set badly:** nothing is saved, but anyone who sees the screen sees the key. Reveal it only on a private screen and never paste it into tickets or chat.
- **See also:** [Audit, Compliance and Trust](../82-audit-compliance-and-trust.md).

## Backups: remote storage (S3-compatible)

**Where:** Administration → Maintenance → **Backups**, card **Remote Storage (S3-compatible)**. **Permission:** administrators only. **Turn on:** tick **Upload backups to S3-compatible storage**. The **Backup to S3** button appears beside **Save to Server** once a bucket is saved.

![The Remote Storage card](../images/admin-config/73-backup-remote-storage.png)

*Figure 2: Remote Storage (S3-compatible), from the guide. The sandbox demo has no bucket, so nothing here was tested against a live service.*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Upload backups to S3-compatible storage** <!--f:backup.php#config_backup_s3_enabled--> | Off | Also uploads every manual and automatic backup to the bucket. Turn on once **Test Connection** works. [Details](#remote-storage-upload-endpoint-and-key-prefix) |
| **Endpoint URL** <!--f:backup.php#config_backup_s3_endpoint--> | Empty (real AWS S3) | S3 API address of a self-hosted service such as MinIO or RustFS, for example `https://s3.example.com:9000`. Leave blank for AWS. [Details](#remote-storage-upload-endpoint-and-key-prefix) |
| **Region** <!--f:backup.php#config_backup_s3_region--> | us-east-1 | Region name your provider expects; blank saves as `us-east-1`. Self-hosted services usually accept the default. |
| **Bucket** <!--f:backup.php#config_backup_s3_bucket--> | Empty | Bucket that receives the files. The form will not submit without one, even to turn the switch off. |
| **Access Key** <!--f:backup.php#config_backup_s3_access_key--> | Empty | Access key id of an account that may write to the bucket. Use an account limited to this bucket. |
| **Secret Key** <!--f:backup.php#config_backup_s3_secret_key--> | Empty | Secret for that key. Stored encrypted; blank on save keeps the saved one. [Details](#remote-storage-secret-key) |
| **Key Prefix (optional)** <!--f:backup.php#config_backup_s3_prefix--> | Empty | Text put in front of each file name, so several servers can share a bucket. Include the trailing slash, for example `rivetit-backups/`. [Details](#remote-storage-upload-endpoint-and-key-prefix) |
| **Path-style addressing** <!--f:backup.php#config_backup_s3_path_style--> | On | Uses `host/bucket` URLs, which most self-hosted services require. Real AWS works either way. Turn off only if your provider insists on virtual-hosted URLs. |

#### Remote storage upload, endpoint and key prefix
- **What it affects:** where an off-site copy goes. With the switch on, each backup is uploaded after it is built; a failed upload is logged and shown in **Recovery status** but never undoes the local backup. **Backup to S3** builds a fresh backup, uploads it and keeps nothing on the server.
- **Default:** switch off; endpoint blank means AWS S3; no prefix. The object name is the prefix plus the file name, with any leading `/` removed.
- **Example:** endpoint `https://s3.example.com:9000`, bucket `rivet-backups`, prefix `summit-ridge/` stores `summit-ridge/itflow_20261215020000_auto.zip`.
- **If set badly:** a wrong endpoint or key shows as "off-site: failed" in the last backup run. A prefix without a trailing slash glues onto the file name (`summit-ridgeitflow_...`). **Test Connection** only checks that the bucket can be reached with the form's values; it does not prove you may write to it, so also run **Backup to S3** once (that is a real upload).
- **See also:** [Back up RivetIT](../93-backup-update-jobs-and-server.md#back-up-rivetit).

#### Remote storage secret key
- **What it affects:** the credential the server uses to write backups to your bucket. It is saved encrypted and never shown again; the field shows "(saved, leave blank to keep)".
- **Default:** none.
- **Example:** paste a new secret after you rotate the key at your provider, then **Save Remote Storage**.
- **If set badly:** an old or wrong secret makes every upload fail while local backups keep working, so a bucket outage can go unnoticed until you read **Last backup run**.
- **See also:** [Know that your backups work](../93-backup-update-jobs-and-server.md#know-that-your-backups-work).

## Backups: recovery status, restore drill and alerts

**Where:** Administration → Maintenance → **Backups**, cards **Recovery status**, **Restore drill** and the integration sync watch. **Permission:** administrators only. **Turn on:** the drill is off by default; the cards need the database update that adds the recovery tables (Administration → Maintenance → Update), otherwise the **Save** button is disabled.

![The Restore drill card](../images/admin-config/75-restore-drill.png)

*Figure 3: Restore drill, from the guide. The drill history at the bottom is example data.*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Run the restore drill every night (cron restore_drill.php)** <!--f:backup_recovery_panel.php#drill_enabled--> | Off | Restores the newest backup into a scratch database every night and checks it. Turn on after the drill account exists. [Details](#restore-drill-switch-and-database-account) |
| **Drill DB user** <!--f:backup_recovery_panel.php#drill_db_user--> | Empty | Database account allowed only on `drill_*` databases, for example `rivet_drill`. [Details](#restore-drill-switch-and-database-account) |
| **Drill DB password** <!--f:backup_recovery_panel.php#drill_db_pass--> | Empty | Password of that account; stored encrypted; blank keeps the saved one. |
| **DB host (blank = this server's)** <!--f:backup_recovery_panel.php#drill_db_host--> | Empty | Only set it if the scratch databases live on another database server. Letters, digits and `_ . : -` only. |
| **Row-count tolerance %** <!--f:backup_recovery_panel.php#drill_tolerance_pct--> | 5 | How far table row counts may differ from the snapshot stored in the backup before the drill warns (1 to 50). Raise it on a very busy server. [Details](#row-count-tolerance) |
| **Backup stale after (hours)** <!--f:backup_recovery_panel.php#backup_stale_hours--> | 26 | The newest good backup older than this turns **Stale** and raises an alert (2 to 720). [Details](#backup-stale-after-hours) |
| **Failed sync runs in a row** <!--f:backup_recovery_panel.php#sync_error_threshold--> | 3 | Number of consecutive errored sync runs before an integration is reported as failing (1 to 20). |
| **Repeat a problem alert after (hours)** <!--f:backup_recovery_panel.php#alert_repeat_hours--> | 24 | The same problem is mailed again no sooner than this (1 to 720); the first mail is always immediate. [Details](#alert-email-and-repeat-time) |
| **Sync dormant after (days, 0 = never)** <!--f:backup_recovery_panel.php#sync_dormant_days--> | 14 | An integration whose newest run is older than this is shown as dormant and no longer mailed (0 to 3650). |
| **Alert email (blank = every administrator)** <!--f:backup_recovery_panel.php#alert_email--> | Empty | Who gets backup and sync alerts. One or several addresses. [Details](#alert-email-and-repeat-time) |
| **RMM sync interval (min, 0 = off)** <!--f:backup_recovery_panel.php#sync_interval_rmm--> | 15 | How often the RMM sync should run; reported stopped after three times this with no run. 0 turns the watch off for RMM. [Details](#sync-intervals) |
| **Intune sync interval (min, 0 = off)** <!--f:backup_recovery_panel.php#sync_interval_intune--> | 15 | The same for the Intune sync. [Details](#sync-intervals) |
| **UniFi sync interval (min, auto, 0 = off)** <!--f:backup_recovery_panel.php#sync_interval_unifi--> | auto | A number of minutes, `auto` (worked out from its own scheduled runs) or 0 for off. [Details](#sync-intervals) |

All three interval fields accept 0 to 1440 minutes.

#### Restore drill switch and database account
- **What it affects:** the nightly proof that a backup restores. It restores the newest backup into a scratch database `drill_<date>`, checks file checksums, schema version, table list, row counts, the training ledger chain, one stored secret and the uploads archive, then removes everything. The app is never started against it. It runs `cron/restore_drill.php`; **Run drill now** starts the same thing once. Results appear under **Recent drills** and in the **Last restore drill** tile, with the measured restore time.
- **Default:** off, because the scoped account does not exist until a database administrator creates it. The card prints the exact SQL once; run it as a database administrator, then enter the account here. The drill account must only be able to touch `drill_*` databases, never the live one.
- **Example:** user `rivet_drill`, its password, host blank, switch on, **Save**.
- **If set badly:** switched on without a working account, the card says "enabled, but cannot run" and no proof is made. A drill account with broader rights defeats the safety design: use the scoped one. A drill that is never green means you do not know if your backups restore.
- **See also:** [Know that your backups work](../93-backup-update-jobs-and-server.md#know-that-your-backups-work), [Audit, Compliance and Trust](../82-audit-compliance-and-trust.md) (the compliance check wants a drill within 35 days).

#### Row-count tolerance
- **What it affects:** the drill's row-count check. The restored table may differ from the snapshot by this percentage, with a small minimum slack so tiny tables do not fail.
- **Default:** 5 (percent).
- **Example:** a server that adds many tickets between the snapshot and the dump: raise to 10.
- **If set badly:** too low gives false warnings; too high lets a half-empty restore pass. Values outside 1 to 50 are clamped.
- **See also:** [Know that your backups work](../93-backup-update-jobs-and-server.md#know-that-your-backups-work).

#### Backup stale after (hours)
- **What it affects:** when the **Newest good backup** tile turns red and an alert is mailed.
- **Default:** 26 hours, a day plus slack for a nightly job.
- **Example:** weekly backups: set 200 (8 days plus slack), otherwise you are told every day that backups are stale.
- **If set badly:** a value below your backup interval alerts constantly; a very high value hides a dead backup job. The page enforces 2 to 720.
- **See also:** [Scheduled backups](#scheduled-backups-switch-frequency-and-keep-count).

#### Alert email and repeat time
- **What it affects:** who is mailed when a backup goes stale, a backup run fails or an integration sync stops or fails, and how often the same problem is repeated. Mail delivery depends on your mail settings, which cannot run in the demo.
- **Default:** blank means every active administrator; repeat after 24 hours.
- **Example:** `it-alerts@example.com, oncall@example.com`. Separate addresses with commas, semicolons or spaces; entries that are not valid addresses are silently dropped on save, so check the field after saving.
- **If set badly:** a typo drops the address, and if all entered addresses are invalid the field becomes blank and every administrator is mailed. A repeat time that is too long delays a reminder about a still-broken backup.
- **See also:** [Mail intake and email templates](../91-mail-intake-and-email-templates.md).

#### Sync intervals
- **What it affects:** how late a sync may be before the watch flags it. A sync is "stopped" after three times its interval with no run. A preview (dry run) never counts as a run.
- **Default:** RMM 15, Intune 15, UniFi auto.
- **Example:** an Intune sync that runs hourly: set 60, or it is reported stopped after 45 minutes.
- **If set badly:** 0 turns the watch off for that source, so a dead sync is never reported. For UniFi, text other than `auto` is saved as 0 (off).
- **See also:** [Intune, MDM, UniFi, backups and third-party RMM](../55-intune-mdm-unifi-backups-and-third-party-rmm.md).

## Update: release channel

**Where:** Administration → Maintenance → **Update**, card **Release channel**. **Permission:** administrators only. **Turn on:** nothing; the server must be a git checkout that can fetch updates (see the **Checks** card).

![The Release channel card](../images/admin-config/79-update-channel.png)

*Figure 4: Release channel, from the guide. (1) Production. (2) Beta. (3) Save channel.*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Release channel** (Production / Beta) <!--f:update.php#release_channel--> | Production (a new install follows the branch it is on) | Which branch **Update App** follows. Production for a live system; Beta only for a test server. [Details](#release-channel) |

#### Release channel
- **What it affects:** which code **Update App** installs: Production follows `origin/production` (tested, stable; the branch was called `main` before 26.10.84, and a server already on Production renames its local branch once: `git fetch origin && git branch -m main production && git branch -u origin/production production`); Beta follows `origin/beta` (new features first, may be unfinished). Saving only records the choice; nothing installs until you run an update, and then the server switches to that branch.
- **Default:** Production. The code stores `production` for new settings, and when the setting is empty it is derived from the branch the server runs on.
- **Example:** a staging server on Beta, the live server on Production, so you see changes before they reach live.
- **If set badly:** moving a live server to Beta means unfinished work reaches your users. Switching never installs older code: a switch that would go backwards is refused. Take a backup before the next update.
- **See also:** [Update RivetIT](../93-backup-update-jobs-and-server.md#update-rivetit).

**Not a saved setting, but important:** the **Back up first** switch on the update card is on by default and not stored; it only decides whether the buttons add `no_backup=1`. Leave it on. Untick it only when the last backup is fresh. **FORCE Update App** discards files changed by hand on the server. The buttons are described in the guide and are not run for this chapter.

## Scheduled jobs: schedule editor

**Where:** Administration → Maintenance → **Scheduled jobs** (the Cron Manager), pop-up **Edit schedule**. **Permission:** administrators only. **Turn on:** **Enable Cron Job** in Settings → Notifications for the main job; **Edit schedule** appears only when the server's Cron Manager helper is installed (the bare-metal installer installs it).

![The schedule builder dialog](../images/admin-config/82-scheduled-jobs-edit.png)

*Figure 5: The schedule builder, from the guide, opened on a sample job. The demo has no installed cron entries, so it cannot save one.*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Days of the week** (Mon to Sun tick boxes) <!--f:cron.php#cron_weekday--> | Mon to Fri ticked | Which days a **Weekly** schedule runs. Only shown for Weekly. [Details](#cron-expression-and-days) |
| **Cron expression** <!--f:cron.php#cron_schedule--> | The job's current schedule | Five timing fields (minute, hour, day of month, month, day of week). Built from **Repeat**; only typed by hand for **Custom**. [Details](#cron-expression-and-days) |

The other controls in the pop-up (**Repeat**, **Run every** minutes, **Minute of each hour**, **Time of day**, **Day of the month**) are helpers that fill in the cron expression and are not saved on their own.

#### Cron expression and days
- **What it affects:** when one of the server's cron jobs runs. The save goes through a root-owned helper that checks the job, its exact command and the five fields before writing the schedule. Times follow the server's cron time zone, not your browser's.
- **Default:** the job's present schedule is shown as **Current**; **Save schedule** stays disabled until the new one is valid and different. Weekly starts with Monday to Friday ticked.
- **Example:** Mon, Wed and Fri at 02:30 becomes `30 2 * * 1,3,5`. Every five minutes is `*/5 * * * *`. Days 29 to 31 in a monthly schedule are skipped in shorter months.
- **If set badly:** running the main `cron/cron.php` job rarely delays ticket automation, queued mail and automatic backups; a schedule that never matches stops the job without an error. Each change is written to the activity log. Allowed values: numbers, `*`, ranges, steps (`*/5`) and comma lists.
- **See also:** [Scheduled jobs (cron)](../93-backup-update-jobs-and-server.md#scheduled-jobs-cron).

## Redis

**Where:** Administration → Maintenance → **Redis**. **Permission:** administrators only. **Turn on:** nothing; saving needs the database update that adds the Redis columns (until then the page shows the server's environment or the built-in `127.0.0.1:6380`).

![The Redis page](../images/reference/operations/02-redis.png)

*Figure 6: The Redis page on the demo, which has no Redis, so it reads **Not connected**. The memory limit and clear-cache cards only appear when Redis is connected, so they are not in the picture.*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Host** <!--f:settings_redis.php#redis_host--> | 127.0.0.1 | Address of the Redis server. Locked ("Set by the server") when `RIVETIT_REDIS_HOST` is set. |
| **Port** <!--f:settings_redis.php#redis_port--> | 6380 | Redis port (1 to 65535). The installer's dedicated instance listens on 6380. |
| **Database** <!--f:settings_redis.php#redis_db--> | 0 | Redis database number (0 to 15). Change it only to share one Redis with another app. |
| **Password** <!--f:settings_redis.php#redis_password--> | None | Redis password. Stored encrypted, never shown again; blank keeps the saved one. [Details](#redis-connection-password-and-tls) |
| **Username (ACL, optional)** <!--f:settings_redis.php#redis_username--> | Empty (default user) | Redis ACL user name; needs a password. Leave blank for password-only Redis. |
| **Encrypt the connection with TLS** <!--f:settings_redis.php#redis_tls--> | Off | Encrypts traffic to Redis. Turn on whenever Redis is on another machine. [Details](#redis-connection-password-and-tls) |
| **CA certificate file** <!--f:settings_redis.php#redis_tls_ca_file--> | Empty (system authorities) | Path on this server of the certificate authority that signed Redis's certificate, for example `/etc/ssl/redis/ca.crt`. |
| **Verify the server certificate** <!--f:settings_redis.php#redis_tls_verify--> | On | Checks that Redis is who it says it is. Turn off only for a short test. [Details](#redis-connection-password-and-tls) |
| **Client certificate (optional)** <!--f:settings_redis.php#redis_tls_cert_file--> | Empty | Path of the client certificate when Redis requires one. Must be readable by the web server user. |
| **Client key (optional)** <!--f:settings_redis.php#redis_tls_key_file--> | Empty | Path of the client certificate's private key. |
| **Remove the saved password** <!--f:settings_redis.php#redis_clear_password--> | Off | Clears the stored password on the next **Test and save**. Only shown when a password is saved and not set by the server. |
| **Save even if it cannot connect right now** <!--f:settings_redis.php#redis_force--> | Off | Saves although the test fails. For setting Redis up before it is running. [Details](#redis-connection-password-and-tls) |
| **Requests per minute, per token** <!--f:settings_redis.php#api_rate_limit--> | 300 | REST API calls allowed per token per minute (10 to 100,000). [Details](#rest-api-rate-limit) |
| **Limit (MB)** <!--f:settings_redis.php#redis_mb--> | 256 shown when no limit is set | Redis memory cap (64 to 65,536 MB), applied to Redis at once. Only shown when connected. [Details](#memory-limit-and-when-full) |
| **When full** <!--f:settings_redis.php#redis_policy--> | allkeys-lru | What Redis drops when the cap is reached. Only shown when connected. [Details](#memory-limit-and-when-full) |

Any value controlled by a `RIVETIT_REDIS_*` environment variable is read-only on the page; change it in the server's environment. **Test only** checks the connection without saving. The **Clear cached data** card (rate-limit counters, MCP sign-in cache, job locks) is a set of buttons rather than saved settings; clearing locks can let a job run twice, so clear them only when a job is stuck.

#### Redis connection, password and TLS
- **What it affects:** live ticket and chat updates, API rate limits and job locks. Redis never holds the only copy of anything: if it is down, the app keeps working and those extras pause. **Test and save** refuses to save unless the test passes.
- **Default:** `127.0.0.1:6380`, database 0, no password, TLS off, certificate checking on.
- **Example:** Redis on `redis.example.internal:6379` with TLS on, a CA file `/etc/ssl/redis/ca.crt`, a password and the check left on.
- **If set badly:** **Verify the server certificate** off means the link is encrypted but anyone can pose as Redis. **Save even if it cannot connect right now** saves a wrong host and the app silently loses live updates and rate limiting. Redis on another machine with no password triggers a warning on the page. The files you name must exist and be readable by the web server user.
- **See also:** [Redis and the API rate limit](../93-backup-update-jobs-and-server.md#redis-and-the-api-rate-limit).

#### REST API rate limit
- **What it affects:** how many calls one API token may make per minute. Over the limit the API answers `429` with a `Retry-After` header. Counters live in Redis, so with Redis down the limit is not enforced.
- **Default:** 300 per minute.
- **Example:** a reporting job that makes 600 calls a minute: raise to 1000, or ask the integrator to batch.
- **If set badly:** too low breaks integrations with 429 errors; too high weakens protection against a runaway script. Values outside 10 to 100,000 are rejected. The change is written to the activity and audit logs.
- **See also:** [API getting started](../110-api-getting-started.md).

#### Memory limit and when full
- **What it affects:** how much memory Redis may use and what it does at the cap. **allkeys-lru** drops the least recently used keys and is the safe choice; **noeviction** makes Redis refuse writes when full. The page warns when a limit is combined with noeviction or when no limit is set.
- **Default:** the current Redis setting is shown; with no limit, 256 MB and allkeys-lru are preselected.
- **Example:** 256 MB with allkeys-lru for a small server.
- **If set badly:** noeviction at the cap can break live updates and rate limiting. If Redis cannot save the change to its own config file, you are shown two lines to add so it survives a restart. Not verified in the demo (no Redis).
- **See also:** [Redis and the API rate limit](../93-backup-update-jobs-and-server.md#redis-and-the-api-rate-limit).

## App log: search and filters

**Where:** Administration → Maintenance → **App log**. **Permission:** administrators only. **Turn on:** nothing. The log fills from cron and background jobs; old rows are removed by the log retention period in Settings (see [Audit, Compliance and Trust](../82-audit-compliance-and-trust.md)).

![The App log](../images/reference/operations/01-app-log.png)

*Figure 7: The App log. (1) Search box. (2) Type filter. (3) Category filter. The funnel button opens the date range.*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Search app logs** <!--f:app_log.php#q--> | Empty | Finds text in type, category or details. Use a mailbox name or job name to trace a failure. |
| **All Types** <!--f:app_log.php#type--> | All Types | Shows only one type, such as `info`, `warning` or `error`. Pick `error` first when something is broken. |
| **All Categories** <!--f:app_log.php#category--> | All Categories | Shows only one category, such as `Cron`, `Cron-Email-Parser` or `Backup`. |

The page is read-only: nothing here changes data, and no filter is saved.

**Note.** In the demo the log shows a recorded mailbox failure and a "Lock file present" warning from the email parser. They are example rows; on a real server such a repeated warning means a parser run was still active when the next one started.
