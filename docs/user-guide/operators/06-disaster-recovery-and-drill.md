# Disaster recovery and the restore drill

How backups are copied off the server, proven nightly, and used to rebuild a server. For the person who runs the server and for whoever is on call when it is gone.

## In one minute

A backup on the same disk as the server is lost with the server, so RivetIT can copy each encrypted archive to another place. A restore drill then proves, every night, that the newest backup really restores: it loads the backup into a throwaway database, checks it, and deletes it. The drill never touches live data. If the server is lost, you rebuild a clean server, put the keys back first, then the data, and only then reconnect anything to the outside world. Decide your targets now: how much data you can lose (RPO) and how long you can be down (RTO). The drill measures the restore part of that time for you.

## How it works

![Flow chart: the root-only encrypted backup, its checks, off-site copy and status record, then the restore drill about an hour later that decrypts privately, imports into a scratch database, runs checks, cleans up and records the result](../concepts/diagrams/backup-and-restore-drill.png)

<details><summary>Where this comes from in the code</summary>

| Step | Code |
|---|---|
| 1 | deploy/templates/itflow-backup.timer, itflow-backup.service |
| 2 | deploy/lib/common.sh, functions require_root, require_trusted_tooling; deploy/backup.sh, function validate_args |
| 3 | deploy/backup.sh, function do_backup (mysqldump --single-transaction) |
| 4, 5 | deploy/backup.sh (dump check); deploy/lib/common.sh, function rivetit_backup_dump_check; deploy/lib/backup_extras.sh, function backup_post_steps |
| 6 | deploy/backup.sh, function do_backup |
| 7 | deploy/lib/backup_ae.php; deploy/backup.sh |
| 8 | deploy/backup.sh; deploy/lib/backup_extras.sh, function backup_write_checksum |
| 9 | deploy/lib/offsite.sh, functions offsite_push, offsite_apply_retention |
| 10 | deploy/lib/backup_extras.sh, function backup_report_status; deploy/lib/backup_status.php; src/Recovery/BackupStatus.php |
| 11 | deploy/templates/itflow-restore-drill.timer |
| 12 | deploy/restore_drill.sh (checksum step); deploy/lib/common.sh, function rivetit_ae_decrypt |
| 13 | deploy/restore_drill.sh; cron/restore_drill.php; src/Recovery/RestoreDrill.php, function execute |
| 14 | src/Recovery/DrillVerifier.php; src/Recovery/RestoreDrill.php |
| 15, 16 | src/Recovery/RestoreDrill.php, function run (status before cleanup) |
| 17, 18, 19 | src/Recovery/RestoreDrill.php, functions run (finally block), cleanup |
| 20 | src/Recovery/RestoreDrill.php, function finish |
| 21 | deploy/restore_drill.sh (exit hook _drill_shred_as_owner, shared EXIT trap) |

</details>

### The same flow as text

Top half: the root-only encrypted backup (backup.sh, about 02:30 server local time). Bottom half: the restore drill for those archives (restore_drill.sh, about 03:30 server local time). The in-app zip backup has its own, shorter path and its own nightly drill (cron at 03:45); see the page text.

1. **Cron:** Timer starts backup.sh as root (about 02:30 server local time, up to 10 minutes random delay) → go to step 2.
2. **RivetIT:** Refuse unless the tooling is root-owned and the passphrase file is owner-only (security check) → go to step 3.
3. **Database:** Dump the database as one consistent snapshot into a root-only staging folder → go to step 4.
4. **RivetIT:** Would the restore tools accept this dump? (security check) → yes: go to step 6; no: go to step 5.
5. **RivetIT:** Run ends in failure (exit 5 refused, exit 6 check unfinished); a refused archive is marked unrestorable → archive is still written: go to step 6.
6. **RivetIT:** Bundle dump, manifest, table snapshot and uploads/ into one archive → go to step 7.
7. **RivetIT:** Encrypt with the passphrase and add an integrity tag; file is root-only (security check) → go to step 8.
8. **Disk:** backup-*.tar.gz.enc, its .sha256 and a separate .settings-key file (stored data) → go to step 9.
9. **Off-site:** If configured: copy archive and checksum, verify size, apply retention (outside service) → go to step 10.
10. **RivetIT:** Record the run on the Backups page; a failure or stale backup raises an alert → about an hour later: go to step 11.
11. **Cron:** Timer starts restore_drill.sh as root (about 03:30 server local time, up to 5 minutes random delay); it drills the newest archive present → go to step 12.
12. **RivetIT:** If a .sha256 file is present, does the checksum match? Is the integrity tag valid (verified before any byte is decrypted)? (security check) → yes: go to step 13; no: go to step 20.
13. **Database:** Decrypt privately; the drill account imports into scratch drill_date_enc and runs the checks; the import is timed → go to step 14; import or dump check fails: result is error: go to step 17.
14. **RivetIT:** Does any check fail? → no: go to step 15; yes: go to step 16.
15. **RivetIT:** Result so far: pass or warn → go to step 17.
16. **RivetIT:** Result so far: fail → go to step 17.
17. **RivetIT:** Drop the scratch database and delete the work files (security check) → go to step 18.
18. **RivetIT:** Did the cleanup work? → yes: go to step 20; no: go to step 19.
19. **RivetIT:** Cleanup failed: a pass or warn becomes fail → go to step 20.
20. **RivetIT:** Record the result with the restore time; a fail raises the restore_drill.failed alert → go to step 21.
21. **RivetIT:** restore_drill.sh shreds the decrypted copy when it exits, whatever the result (security check)

### The steps in plain words

1. **Backup.** Root runs `backup.sh` at about 02:30 server local time (up to 10 minutes of random delay; a missed run starts at the next boot). It refuses to run unless the script and every folder above it are root-owned and not writable by others, and refuses a passphrase file that other accounts can read.
2. **Dump check.** Before the archive is kept, the dump is read by the same filter the restore tools use. If the restore would refuse it, the run fails now, not on the day of the disaster. The archive is still written.
3. **Encrypt, copy, record.** The archive is encrypted, a checksum file is written beside it, an optional off-site copy is made and verified by size, and the result is recorded for the Backups page.
4. **Drill.** About an hour later (about 03:30 server local time, up to 5 minutes of random delay, so the gap is roughly 50 to 65 minutes) `restore_drill.sh` takes the newest archive present when it starts. If a backup is still running or delayed, the previous night's archive is drilled. It checks the `.sha256` file when there is one (without it, it only warns), checks the integrity tag, decrypts into a private folder, and has the web application's drill code import it into a scratch database named `drill_<date>_enc`. The in-app zip is drilled separately by `cron/restore_drill.php` into `drill_<date>`. That is a cron job (03:45) installed by `install.sh`; it runs only when the drill switch is on, and it tests only the newest in-app zip.
5. **Checks.** Schema version, table list, row counts against the snapshot, the training ledger chain, one stored secret, and a sample of the uploaded files. For the in-app zip also the checksums. The full list is under Details.
6. **Clean up and record.** The PHP drill drops the scratch database and deletes its work files first, then records the result. If that cleanup fails, a pass or warn is recorded as fail (check "Scratch cleanup"). Only after the drill returns does `restore_drill.sh` shred the decrypted copy as it exits. The application is never started against the scratch database.

## Before you start

- A server with RivetIT installed. For the drill: the `mysql` or `mariadb` command-line client and free disk in the temporary folder. In-app zip drill: room for `db.sql`, a second copy with `DEFINER` clauses removed, and (if space allows) `uploads.zip`. Server-archive drill: the unpacked archive plus one more copy of the dump, plus the decrypted `.tar.gz` while it is unpacked. Also free space on the database server for the scratch database. The drill unit uses its own private temporary folder (`PrivateTmp`).
- Root access (restore tools also need a database account confined to the target schema, and a MariaDB or MySQL server program for the test import: see step 4), and the root-owned copy of the tooling in `/usr/local/lib/rivetit/deploy` (see [CLI reference](08-cli-reference.md#root-owned-tooling)).
- A backup passphrase file, normally `/etc/itflow/backup-passphrase`.

## Set up the nightly backup timers

1. Run the installer option: `sudo deploy/install.sh --domain=rivetit.example.com --install-backup-timers`. It creates `/etc/itflow/backup-passphrase` if it is missing (random, mode 600) and installs `rivetit-backup-<domain>.timer` (about 02:30 server local time, up to 10 minutes random delay) and `rivetit-restore-drill-<domain>.timer` (about 03:30, up to 5 minutes random delay). Both are persistent: a run missed while the server was off starts at the next boot. The name uses the domain with every character other than letters and digits turned into `-`.
2. **Copy the passphrase offline now.** Without it no archive can be opened.
3. Check: `systemctl list-timers 'rivetit-*'` lists both timers.
4. Undo: `sudo systemctl disable --now rivetit-backup-<name>.timer rivetit-restore-drill-<name>.timer`.

The installer skips this step when a backup unit for the same application folder already exists.

## Set up the drill account (once)

The drill uses its own database account. It can create and fill only databases named `drill_*` and has no rights on the live database. As a database administrator:

```sql
CREATE USER 'rivet_drill'@'localhost' IDENTIFIED BY '<a long random password>';
GRANT ALL PRIVILEGES ON `drill\_%`.* TO 'rivet_drill'@'localhost';
FLUSH PRIVILEGES;
```

Then open Administration, Maintenance, **Backups**, card **Restore drill**: enter **Drill DB user** and **Drill DB password**, tick **Run the restore drill every night (cron restore_drill.php)**, click **Save**, then **Run drill now**. Until the account works the drill reports "not configured" and exits 2. It never fails silently. The systemd drill (`restore_drill.sh`) ignores the nightly switch but still needs this account; the timers are installed before the account exists, so the unit shows failed until you set it up. The switch, **Run drill now** and the 03:45 cron drill test only the newest in-app zip (`itflow_*.zip`). If you use only `backup.sh` and in-app automatic backups are off, they report "there is no backup archive to restore". The **Last restore drill** tile can therefore show a server-archive drill or an in-app drill. Settings are in the [reference](../reference/10-operations-and-maintenance.md#restore-drill-switch-and-database-account).

Undo: untick the switch and `DROP USER 'rivet_drill'@'localhost';`. Leftover `drill_*` databases from an interrupted run are dropped by the next drill.

## Copy backups off the server

1. Create the config file from the template (root only):
   ```
   sudo install -d -m 700 /etc/itflow
   sudo install -m 600 -o root -g root deploy/etc/offsite.conf.example /etc/itflow/offsite.conf
   ```
2. Edit it. The shipped example is already active (`OFFSITE_METHOD=rclone`, remote `b2:my-rivetit-backups/mwa`, `OFFSITE_RETENTION_DAYS=30`). Installed unedited, every run tries that copy and exits 3. The file must be owned by root and not writable by group or others, or it is refused. Pick one `OFFSITE_METHOD`: `rclone`, `s3` (needs the `aws` command), `sftp` (a dedicated key; `OFFSITE_SFTP_KNOWN_HOSTS` with a pinned known_hosts file is optional in code, and host keys are checked strictly) or `local` (a mounted directory; make sure it is really mounted). Put no secrets in this file: each method reads its credentials from its own file.
3. While `/etc/itflow/offsite.conf` exists, every run of `backup.sh` copies the archive and its `.sha256` file, checks the size at the destination, then deletes off-site archives older than `OFFSITE_RETENTION_DAYS` (0 turns off-site retention off; default: `--retention-days`, 14; the shipped example sets 30). Pass `--no-offsite` to skip one run, or `--offsite=<file>` for another config.
4. Check: after the next backup the log line "Off-site: ok" appears in `/var/log/itflow-backup.log`.
5. Undo: remove the file.

The off-site copy never includes the `.settings-key` file: fetch the settings key from escrow. Off-site retention reads the date from the file name, touches only `backup-*.tar.gz.enc` and its `.sha256`, and never deletes the last remaining archive. A failed copy keeps the local archive, is recorded, raises an alert and makes `backup.sh` exit 3.

## Recover a lost server

The order matters: keys before data, schema before services, checks before the outside world.

1. **Declare and freeze.** Decide who runs the recovery. If the old server is reachable, stop its cron and web service. On the new server, disable `/etc/cron.d/rivetit-<domain>` (or stop cron) and any backup or drill timers before step 4, so nothing sends mail or polls mailboxes until the checks pass. Note the time of the last good backup: that is your real RPO.
2. **Gather.** The newest archive and its `.sha256` (from the off-site copy), the backup passphrase, the settings key (the off-site copy does not hold it) and `config.php` from escrow, and the core key file copy. Check the archive: `sha256sum -c <file>.sha256`.
3. **Provision a clean host** with `install.sh`. With an archive you can restore in the same step: `--restore-from=<archive> --restore-passphrase-file=<file>` (add `--settings-key-file=<file>` when no `.settings-key` sits beside the archive).
4. **Restore the data** (the install step above does this for you):
   - Server archive: `sudo /usr/local/lib/rivetit/deploy/restore.sh --app-dir=/var/www/rivetit.example.com --backup=<file.enc> --passphrase-file=<file> --key-file=<keys.json copy> --confirm-restore`
   - In-app zip: `sudo /usr/local/lib/rivetit/deploy/restore_admin_zip.sh --app-dir=/var/www/rivetit.example.com --backup=<zip> --passphrase-file=<file> --key-file=<keys.json copy> --confirm-restore`
   Both check the dump, test-import it on an isolated server, take a safety backup of the target, then replace every table and the `uploads` folder (`uploads` is synced with `rsync --delete`, so files added since the backup are removed). `restore_admin_zip.sh` needs `--passphrase-file` or `--admin-user`. It does not restore `rmm-postgres.dump` from an in-app zip: only `restore.sh` restores a PostgreSQL RMM store, so restore it by hand from the zip. Both refuse to run as a database account that is not confined to the target schema (a server-wide account such as root is refused unless `RIVETIT_RESTORE_ALLOW_PRIVILEGED=1`, which continues with a warning). The test import needs a MariaDB or MySQL server program (`mariadbd` or `mysqld`) or `RIVETIT_RESTORE_SCRATCH_DEFAULTS`; without either, the test import fails and you must pass `--skip-test-import`. Details of every option: [CLI reference](08-cli-reference.md#restoresh).
5. **Config and keys.** The restore tools write the settings key into `config.php` for you when you give them the `.settings-key` file (or the in-app zip passphrase). Otherwise put the key in `config.php` yourself before the application serves a request. Do this before the first request.
6. **Bring the schema forward** if the archive is from an older version: `cd scripts && sudo -u www-data php update_cli.php --update_db`, then reload PHP-FPM.
7. **Endpoint agent files.** Publish the current agent build again: `sudo -u www-data php scripts/endpoint_agent_publish.php <file> --version <x.y.z> --arch amd64 --activate`. Installed agents keep working; new installers and self-updates need the file.
8. **Redis** is not needed; it starts empty.
9. **Verify before reconnecting anything.** `/health/ready.php` is healthy; sign in as an administrator; open a department, a ticket, an asset and a document with an attachment; open a stored credential (proves the keys); run **Run drill now**; read **Server status & tasks**.
10. **Quarantine integrations if this is not the only production server.** A restored database still carries live integration settings and queued mail. Switch these off as soon as the data is restored. This list is not complete: it also leaves out, for example, ManageEngine, Comet, Slack and Teams connectors, mail credentials stored in settings, and API or MCP tokens in `integration_clients`, which stay valid. Review every integration before you reconnect.

    ```sql
    UPDATE settings SET config_enable_cron = 0, config_ticket_email_parse = 0;
    UPDATE odoo_integrations SET enabled = 0;
    UPDATE rmm_integrations SET enabled = 0;
    UPDATE microsoft_integrations SET enabled = 0, intune_sync_enabled = 0, directory_sync_enabled = 0;
    UPDATE unifi_integrations SET enabled = 0;
    UPDATE webhooks SET webhook_enabled = 0;
    DELETE FROM email_queue;
    ```
    `config_enable_cron` does not stop the standalone cron jobs that `install.sh` adds. The ticket email parser, Outlook sync, Odoo sync, quality worker, report scheduler and integration worker each have their own switch. Stop the system cron and systemd timers until the checks pass.

    Re-enable each piece only when you have decided it is the source of truth again.
11. **Record it.** Write down the time each step took and the real RPO.

Undo: the restore tools take a safety backup of the target first (unless you pass `--no-pre-restore-backup-confirmed`). Restore that archive to go back. Without `--passphrase-file`, the safety backup uses a generated passphrase saved only as `<archive>.passphrase`. A failed safety backup aborts the restore unless you pass `--no-pre-restore-backup-confirmed`; `--strict-safety-backup` also stops the restore when the safety archive was written but may not be restorable. If the import (step 9) or the uploads unpack (step 10) fails, the database may be partly or fully replaced: restore the safety backup before starting the application.

## What the restore tools verify before they touch data

### In one minute

A backup file is untrusted input: it may be damaged, edited, or swapped for a hostile one, and the restore runs as root. So the restore tools check the file before they change anything. They confirm the zip was signed by this install's key and not changed since. They unpack it in a way that cannot write outside a private folder. They read every database statement against a strict allowlist and try the import on a throwaway server. If a check fails before the import, the live data is not touched and you get a message saying why. If the import or the uploads unpack fails, the database may already be replaced and you restore the safety backup.

### How it works

![Flow chart: restoring an in-app zip. Checks in order: administrator login (only with --admin-user), safe unpacking, signature, restore account limited to the application database, statement allowlist, test import. A failure in these checks stops the restore before live data changes. Then safety backup, import, uploads, done. A failure in the import or uploads steps stops with the database possibly partly or fully replaced.](../concepts/diagrams/restore-safety-checks.png)

<details><summary>Where this comes from in the code</summary>

| Step | Code |
|---|---|
| 2 | deploy/restore_admin_zip.sh, function verify_admin_auth; deploy/lib/admin_auth_check.php, mode verify |
| 3, 10 | deploy/restore_admin_zip.sh, functions extract_zip and restore_uploads; deploy/lib/safe_zip_extract.php |
| 4 | deploy/lib/common.sh, function rivetit_verify_backup_integrity; deploy/lib/backup_integrity_verify.php |
| 5, 6, 7 | deploy/lib/common.sh, function sql_dump_preflight; deploy/lib/sql_dump_filter.php |
| 8 | deploy/restore_admin_zip.sh, function run_pre_restore_backup |
| 9 | deploy/restore_admin_zip.sh, function import_database |
| Order of steps | deploy/restore_admin_zip.sh, function main |

</details>

The in-app zip restore (restore_admin_zip.sh). The server-archive restore (restore.sh) has the same dump, account and test-import checks, but checks the archive tag before decrypting instead of unpacking a zip. Failures at the first seven checks leave live data untouched. A failure in the import or in unpacking uploads.zip happens after the database is changed.

### The same flow as text

1. **You:** Run restore_admin_zip.sh as root with --confirm-restore → go to step 2.
2. **RivetIT:** Only with --admin-user: is this an active Administrator with the right password? (the script needs --passphrase-file or --admin-user) (security check) → yes, or not used: go to step 3; no: go to step 13.
3. **RivetIT:** Unpack the zip into a private folder, refusing absolute paths and escapes out of the folder (security check) → all safe: go to step 4; rejected: go to step 13.
4. **RivetIT:** Does the signature over every file match the settings key? (security check) → match: go to step 5; unsigned, changed or no key: go to step 13.
5. **RivetIT:** Is the restore account limited to the application's own database? (RIVETIT_RESTORE_ALLOW_PRIVILEGED=1 continues with a warning) (security check) → yes: go to step 6; no: go to step 13.
6. **RivetIT:** Does every statement in db.sql pass the strict allowlist? (security check) → pass: go to step 7; refused: go to step 13.
7. **RivetIT:** Test-import the dump on a private temporary server (can be skipped) → imports cleanly: go to step 8; fails: go to step 13.
8. **RivetIT:** Take a safety backup of the current data → go to step 9.
9. **Database:** Drop the old tables and import db.sql (a failure here can leave a partial database) (stored data) → go to step 10; import fails: go to step 12.
10. **RivetIT:** Unpack uploads.zip with the same checks and replace the uploads folder (rsync --delete: files added since the backup are removed) → go to step 11; uploads rejected: go to step 12.
11. **RivetIT:** Restore complete
12. **RivetIT:** Stop with a message. The database may be partly or fully replaced: restore the safety backup before starting the application
13. **RivetIT:** Stop with a message. The live database and uploads are still untouched

The server-archive restore (`restore.sh`) differs in two ways: it checks an authentication tag over the whole archive before it decrypts anything (an old archive without a tag needs `--allow-unauthenticated`), and it unpacks with `tar`, not the zip extractor.

### Details

**Signature check (`backup_integrity_verify.php`).** Every in-app zip carries `backup-integrity.json`: an HMAC-SHA256 over the SHA-256 of every file in the zip and the list of file names, keyed from the install's settings key. The verifier prints one word and exits with a code:

| Word | Exit | Meaning |
|---|---|---|
| `OK` | 0 | The signature matches these files under this key |
| `ERROR` | 2 | Bad usage, or no key was given |
| `MISMATCH` | 3 | A file was changed, added or removed, a symlink or special file is present, or the key is wrong |
| `UNSIGNED` | 4 | No usable signature entry |

The restore tries each key it has (the one from your key file or the passphrase-opened manifest, then the target's own). If the zip is unsigned, mismatched, or signed with no key available, the restore stops and imports nothing. `--allow-unsigned` continues anyway with a loud warning: use it only for a zip you made yourself and kept on media you control.

**Safe unpacking (`safe_zip_extract.php`).** It runs for both the outer zip and the nested `uploads.zip`. It rejects absolute and drive-letter paths, resolves `..` segments, checks with the real path before and after each write that the file stays inside the destination folder, and refuses a link already present at the target path. A symlink entry inside the zip is written as a regular file, not as a link. It skips `__MACOSX`, `.DS_Store` and `Thumbs.db` entries. It does **not** limit file size, entry count or file type: a real backup can hold any old attachment, so it gives no protection against a zip that is very large. Exit codes: 0 done, 1 usage or setup problem (for example the PHP zip extension is missing), 2 the zip cannot be opened, 3 an entry was rejected (the reason is printed). The uploads are unpacked after the database is imported, so if that step is rejected the database is already restored: investigate before running the application.

**Statement allowlist (`sql_dump_filter.php`).** It reads `db.sql` as a tokenizer and accepts only what the database dump tools write: a short list of `SET` session variables, `CREATE`, `ALTER` (keys on or off only) and `DROP` of tables, views, triggers, routines and indexes, `INSERT`, `REPLACE`, `LOCK`, `UNLOCK`, transactions and `DELIMITER`. It refuses client backslash commands, `USE`, `CONNECT`, `SOURCE`, `LOAD DATA`, `GRANT`, `CREATE DATABASE`, `SELECT`, file functions, blocking functions such as `SLEEP`, events, names qualified with another schema, and comments it does not recognise. It also checks the account that will run the import: a trigger, view or routine owned by another account, or one the account has no right to create, is refused before anything is dropped. A restore account that is not limited to the application's schema is refused unless `RIVETIT_RESTORE_ALLOW_PRIVILEGED=1`. The test import needs `mariadbd` or `mysqld`, or `--skip-test-import`.

**Checks at backup time.** `backup.sh` runs the restore-time dump check, account checks included, on its own dump so a dump the restore would refuse is found the same night (exit 5, 6 as in the [CLI reference](08-cli-reference.md#backupsh)). It also writes a table snapshot (`table_snapshot.php`: table names, row estimates and exact counts of the core tables, no row data) into the archive so the drill can compare row counts; if no snapshot can be written, the run warns, the archive has none and `backup.sh` exits 4. When the RMM data store is PostgreSQL, `pg_dump_env.php` reads the stored connection and prints it for the backup and restore scripts, with the password as a base64 value, never on a command line; it prints nothing when the data store is MariaDB.

**The `--admin-user` fallback (`admin_auth_check.php`).** Before anything is changed it proves you hold a real, active administrator account on this server now. It runs as the web user, reading the password from a file or standard input. Verify exit codes: 0 ok, 2 usage, 3 database unreachable or the target was never set up (use `--passphrase-file` for a brand-new server), 4 no such user, 5 not a staff account, 6 inactive, 7 archived, 8 not an Administrator role, 9 wrong password. After the restore it tries to recover the vault master key from that administrator's restored record; this works reliably only when you restore a server onto an earlier backup of itself, and it warns if it fails.

**Settings that change it:** the options `--allow-unsigned`, `--allow-unauthenticated`, `--skip-test-import` and `--admin-user` ([CLI reference](08-cli-reference.md#restore_admin_zipsh)); `RIVETIT_RESTORE_ALLOW_PRIVILEGED`, `RIVETIT_RESTORE_SCRATCH_DEFAULTS` and `RIVETIT_BACKUP_DUMP_CHECK_TIMEOUT` ([configuration reference](09-config-and-env-reference.md)). Only root on the server can run these tools.

## Details

### Targets to fill in

| | Target | Basis |
|---|---|---|
| RPO | your number | One backup interval plus the stale limit (**Backup stale after (hours)**, default 26). This is guidance, not a code guarantee: the stale limit is an alert threshold, not a bound on data loss. Add the off-site interval if the off-site copy is the only survivor. |
| RTO | your number | The measured restore time from the drill, plus provisioning, DNS and TLS, verification and decision time. |
| Last proven restore | date | From the drill and your quarterly test. |

The measured restore time covers reading the archive and importing the dump. For a server archive it does not include decrypting and unpacking (done in the shell before the PHP drill starts), so it understates the real time. It does not include provisioning or verification.

### What the drill checks

| # | Check | In-app zip | Server archive (`backup.sh`) |
|---|---|---|---|
| 1 | Archive integrity | Checksums of `db.sql` and `uploads.zip` match `version.txt` | No `version.txt`. The `.sha256` file (when present) and the integrity tag replace it. |
| 2 | Schema version | Matches the version recorded in the backup | Compared with the live database: pass if the restored one is the same or older, warn if newer |
| 3 | Table list | Matches the live one (a missing table fails on the same schema; on an older schema it is a warning) | Same |
| 4 | Row counts of 24 core tables | Within **Row-count tolerance %** (default 5) of the stored counts. Slack of 2 rows. A table recorded with more than 2 rows that comes back empty always fails. Tables this edition does not have are skipped. | Same |
| 5 | Training ledger | Hash chain verifies and its head matches the head recorded outside the database | Chain verifies; the archive records no outside anchor, so there is no head to compare |
| 6 | Sample secret decrypts | One stored secret decrypts with the current key (fail if it does not) | Same |
| 6a | Settings key for this backup | The manifest key matches the live key: a mismatch is a warning. A supplied `.settings-key` file that does not match, or a manifest that cannot be opened with the passphrase, fails. | Same |
| 6b | Key file for this backup | Key-ring mismatch is a warning | Same |
| 7 | Uploads archive | `uploads.zip` opens and a sample of 8 files passes its CRC check | Sample of 5 files is read (SHA-256) |

The training-ledger walk has a time budget of 120 seconds; if it does not finish, the check warns. The drill also refuses (fails the run) a dump that the statement allowlist rejects, and removes `DEFINER` clauses before importing, so it proves the dump imports under the drill account, not under the original definers. If the import or the dump check itself fails, or the archive cannot be read, the status is `error` (exit 1, raises `restore_drill.failed`): no checks are evaluated and the flow goes straight to cleanup. The overall result is fail if any check fails (or no check passes), otherwise warn if any check warns, otherwise pass. The drill unit has `TimeoutStartSec=1h` and the import has a 3600 second limit, so a very large database may exceed them. Drill scratch names (`drill_<date>`, `drill_<date>_enc`) are not per instance, and the drill drops every other `drill_*` database its account can see: do not let two RivetIT instances share one database server and one drill account.

The result appears on the Backups page and feeds the Compliance check "A restore was proven in the last 35 days".

### Alerts

`backup.failed`, `backup.offsite_failed` (event `backup.failed`), `backup.stale` (newest good backup older than **Backup stale after (hours)**, default 26), `restore_drill.failed`, `restore_drill.stale` (event `restore_drill.failed`), `restore_drill.notconfigured`, `integration.sync_failed` and `integration.sync_stale` raise an in-app notice, an email to **Alert email** (blank means every active administrator) and an event for webhooks and event rules. One alert per problem is sent per **Repeat a problem alert after (hours)** (default 24). The email needs a sender: if the outgoing mail sender (`config_mail_from_email`) is empty, only the in-app notice is sent. The stale-backup watcher runs only from `cron/cron.php` or `cron/backup_cron.php`. It measures the age of the newest good backup from the Backups-page run records plus `backup-*.enc` and `itflow_*.zip` files in `<app>/backups`. Runs of `backup.sh` with a custom `--dest` still count through their run record. On a server where neither cron job runs, `backup.stale` is never raised. Alert emails go through the mail queue, so they also need the mail-queue cron job. Settings: [reference](../reference/10-operations-and-maintenance.md#alert-email-and-repeat-time).

### Quarterly checklist

Do this on a throwaway server, using only what you would have in a disaster.

- [ ] Date, person, second person watching.
- [ ] Fetched the newest archive from the off-site place, not from the server; the checksum passes.
- [ ] Got the passphrase, the settings key (not in the off-site copy) and the keys from escrow without asking the usual administrator.
- [ ] Provisioned a clean host (minutes taken).
- [ ] Restored data; cron and integrations quarantined (cron stopped before the restore).
- [ ] Published the agent file again.
- [ ] Verification list green; vault opens; training ledger verifies.
- [ ] Total time recorded as the measured RTO; age of the archive as the measured RPO.
- [ ] Fixed anything that was missing, unclear or slow.
- [ ] Destroyed the throwaway host (it holds production data).
- [ ] Escrow current and reachable by two people; passphrase changed if staff left; off-site credentials valid.

### What can go wrong

| Symptom | Cause and fix |
|---|---|
| Drill says "not configured" (exit 2) | The drill account or password is missing. Repeat the SQL above and save the card. |
| Drill fails with a checksum or decrypt message | The archive is damaged or the passphrase is wrong. The failure is recorded as the drill result. |
| "Settings key for this backup" fails | The `.settings-key` file or escrow copy is missing or belongs to another install. |
| Timer unit fails after an update | The unit still points into the web folder. `update.sh` repoints it, or run `install-trusted-tooling.sh --repoint-units`. |
| Off-site copy fails | Credentials, mount or network. The local archive is intact; fix and run the backup again. |

### Who can change it

Administrators change the card settings. Timers, the passphrase file, the off-site config and the drill database account need root and database administrator access on the server.

## Related guides

- [Backup formats](05-backup-formats.md)
- [Server hardening](03-hardening-and-web-routes.md)
- [Keys and escrow](07-keys-and-escrow.md)
- [CLI reference](08-cli-reference.md)
- [Configuration and environment reference](09-config-and-env-reference.md)
- [Backups, updates, jobs and server status](../93-backup-update-jobs-and-server.md)
- [Maintenance settings reference](../reference/10-operations-and-maintenance.md)
