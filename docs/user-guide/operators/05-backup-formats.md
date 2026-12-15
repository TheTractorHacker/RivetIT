# Backup formats

The two kinds of backup RivetIT makes, what is inside each, what is never inside, and how to check a backup. For the person who runs the server.

## In one minute

RivetIT can make two different backups. The in-app backup is a zip file made from the Backups page or by the scheduler. The server backup is an encrypted archive made by `backup.sh`, which runs as root. They hold the same core data (the database and the uploaded files) but differ in encryption and in a few details, and are opened with different tools, so you must know which one you hold before you restore. Take care with the in-app zip: it is not encrypted as a whole. Only its manifest is. Anyone who gets the zip (for example through **Download Backup** or **Backup to S3**) can read the database dump and the uploads, and the file is readable by the web group (mode 0640). The server archive is encrypted entirely. Neither one contains your `config.php`, your key file or your backup passphrase. Keep those apart, or a restored copy cannot read the secrets stored in it. A backup you never restored is only a guess, so also set up the restore drill in [Disaster recovery and the restore drill](06-disaster-recovery-and-drill.md).

## How it works

| | In-app zip | Server archive |
|---|---|---|
| Made by | Backups page (**Download Backup**, **Save to Server**, **Backup to S3**) and the scheduler (`cron/backup_cron.php`, or the main cron) | `deploy/backup.sh`, run as root (systemd timer, cron, or `update.sh` before an update) |
| File name | `itflow_<timestamp>_manual.zip` or `_auto.zip` | `backup-<database>-<UTC timestamp>.tar.gz.enc` |
| Where it is saved | The `backups` folder of the application | `<app folder>/backups` unless you pass `--dest` |
| Who can read the file | The web server account | Root only (mode 600) |
| Encryption | Only a small manifest is encrypted. The database dump and the uploads inside the zip are not. | Everything is encrypted |
| Passphrase | Saved in **Backup encryption passphrase** (16 characters or more). No backup is built without it. | A file you name with `--passphrase-file`, owner-only |
| Integrity | A signed list of every entry (`backup-integrity.json`) | A tag over the whole file, checked before decrypting, plus a `.sha256` file beside it |
| Restored with | `deploy/restore_admin_zip.sh` | `deploy/restore.sh` |
| Checked nightly by | The in-app restore drill (`cron/restore_drill.php`) | `deploy/restore_drill.sh` |

### What is inside

| Item | In-app zip | Server archive |
|---|---|---|
| Database dump | `db.sql` | `backup-<database>-<timestamp>.sql` |
| Uploaded files | `uploads.zip` (a zip inside the zip) | the `uploads/` folder |
| Checksums and versions | `version.txt` (SHA-256 of `db.sql` and `uploads.zip`, application and database version, training ledger head) | none (the manifest below has the key fingerprint and database name) |
| Manifest | `backup-manifest.json.enc` (encrypted with the saved passphrase and holding the settings key); without a passphrase it would be `backup-manifest.json` with a fingerprint only | `backup-manifest.json` (database name, installation id, key fingerprint; plain text inside the encrypted archive) |
| Table snapshot | `table-snapshot.json` (table names and row counts, no data) | `table-snapshot.json` |
| Integrity list | `backup-integrity.json` (written last; needs a settings key) | not used |
| Remote monitoring store | `rmm-postgres.dump` only when the endpoint data store is PostgreSQL (`restore_admin_zip.sh` does not restore it: restore it by hand) | `rmm-postgres-<timestamp>.dump` only when the data store is PostgreSQL; the manifest then names it |

<details><summary>Where this comes from in the code</summary>

| Step | Code |
|---|---|
| In-app contents and names | admin/post/backup.php, functions build_backup, build_backup_manifest, prune_backups |
| In-app schedule | cron/backup_cron.php; cron/cron.php (AUTO-BACKUP block) |
| Passphrase length | admin/post/backup.php, constant BACKUP_PASSPHRASE_MIN_LENGTH, function backup_require_passphrase() and the save_backup_settings POST block; admin/backup.php |
| Server archive contents | deploy/backup.sh, function do_backup |
| Encryption format | deploy/lib/backup_ae.php (header comment) |
| Checksum, off-site, status | deploy/lib/backup_extras.sh; deploy/lib/offsite.sh |
| Table snapshot list | src/Recovery/TableSnapshot.php |
| Signed list | src/Recovery/BackupIntegrity.php |

</details>

## Details

### What is never in a backup

| Item | Why it matters |
|---|---|
| `config.php` | Holds the database login and the settings key. Keep an offline copy. |
| The core key file (`/etc/rivetit/keys.json`) | The in-app zip's manifest names its keys by id and fingerprint; the server archive records only a fingerprint of the settings key. Without your copy, secrets sealed with it cannot be opened. See [Keys and escrow](07-keys-and-escrow.md). |
| The backup passphrase | A passphrase stored inside what it protects would protect nothing. |
| The settings key (server archive) | `backup.sh` writes it to a separate file, `backup-<database>-<timestamp>.settings-key` (mode 600), beside the archive. Move that file off the server. The in-app zip carries the key only inside the passphrase-encrypted manifest. |
| Redis | It holds cache, locks and rate-limit counters only. A restore starts with it empty. |
| Web server, PHP and database configuration, certificates | `install.sh` recreates them. |
| Endpoint agent program files | Publish them again after a restore (see the recovery page). |
| `backups/rmm-state/` | A cache that rebuilds itself. |
| Rows of `device_metric_samples` (in-app zip only) | The in-app dump keeps the table structure but not these rows (raw metrics that can be collected again). The server archive is a full database dump and includes them. |

### Settings that change it

| Setting | Default | Effect | Where |
|---|---|---|---|
| **Enable automatic backups via cron** | Off | Whether the scheduler builds in-app zips | [reference](../reference/10-operations-and-maintenance.md#scheduled-backups-switch-frequency-and-keep-count) |
| **Frequency** | Daily | **Daily** or **Weekly (Sunday)**. The label is misleading: the code has no Sunday rule. It builds one when none exists yet for today, or for the current week (calendar year plus week number, weeks start on Monday), at the first scheduler run that finds none due. Around 29 December to 3 January the year-and-week test can build a second "weekly" zip in the same ISO week. | same |
| **Keep last N backups** | 7 | 1 to 90. Counts restorable zips. A zip the restore tools would refuse does not use a slot; it is kept only while it is among the newest N files, and at most half of N (at least 1) such zips are kept. | same |
| **Backup encryption passphrase** | none | 16 or more characters, required | [reference](../reference/10-operations-and-maintenance.md#backup-encryption-passphrase) |
| **Remote Storage (S3-compatible)** | Off | Also uploads each in-app zip to a bucket | [reference](../reference/10-operations-and-maintenance.md) |
| `--retention-days` (server archive) | 14 | Deletes archives older than N days from `--dest`. The newest restorable archive of each instance is always kept. | [CLI reference](08-cli-reference.md#backupsh) |

Two details of the scheduler: when **Enable Cron Job** is on, the main `cron.php` builds the due backup and `backup_cron.php` stands aside. A manual **Download Backup**, **Save to Server** or **Backup to S3** is limited to 3 builds per minute per administrator (when Redis is up).

### Check that a backup is usable

1. Server archive: `sha256sum -c backup-<database>-<timestamp>.tar.gz.enc.sha256` in the folder that holds both files. It must print `OK`.
2. Run the drill against it: see [Disaster recovery and the restore drill](06-disaster-recovery-and-drill.md).
3. Look at the **Recovery status** card on the Backups page: **Newest good backup**, **Last backup run** and **Last restore drill**.

### The restore-time dump check

`backup.sh` runs the restore-time dump check, account checks included (DEFINER, object privileges, binary-log gate). The in-app builder runs only the statement allowlist, so a DEFINER or privilege problem in an in-app zip can be found only at restore time. A dump the restore would refuse (for example, an object created under another database account) makes the run a failure on the day of the backup, not on the day of the disaster. For `backup.sh` that is exit code 5 and the archive gets an `.unrestorable` marker. If the check itself cannot finish within `RIVETIT_BACKUP_DUMP_CHECK_TIMEOUT` seconds (default 1800), the run ends with exit code 6. A very large database needs a larger value. See [Configuration and environment reference](09-config-and-env-reference.md#environment-variables-read-by-the-deploy-scripts).

### Why restore tools do not trust a backup

A backup file is untrusted input and the restore runs as root. The in-app zip is signed with a key derived from the install's settings key, the server archive carries a tag checked before decryption, the dump is read against a strict allowlist, and unpacking cannot write outside its folder. A tampered or foreign file is refused before live data changes. Details: [What the restore tools verify](06-disaster-recovery-and-drill.md#what-the-restore-tools-verify-before-they-touch-data).

### What can go wrong

| Symptom | Cause and fix |
|---|---|
| Backup buttons are disabled | No passphrase of 16 or more characters is saved. Save one. |
| `backup.sh` says "Refusing to run as root from a tree the web user can modify" | Run the root-owned copy in `/usr/local/lib/rivetit/deploy` (see [CLI reference](08-cli-reference.md#root-owned-tooling)). |
| Backup runs end in exit 6 every night | The dump check times out. Raise `RIVETIT_BACKUP_DUMP_CHECK_TIMEOUT` in the environment of the timer. |
| Exit 4 | No table snapshot could be made. The archive is usable, but the drill skips its row-count check. |
| Exit 3 | The off-site copy failed. The local archive is fine. |
| Restored secrets read as empty | The settings key or key file was not supplied. Use the `.settings-key` file or your escrow copy. |

## Related guides

- [Disaster recovery and the restore drill](06-disaster-recovery-and-drill.md)
- [Keys and escrow](07-keys-and-escrow.md)
- [CLI reference](08-cli-reference.md)
- [Configuration and environment reference](09-config-and-env-reference.md)
- [Backups, updates, jobs and server status](../93-backup-update-jobs-and-server.md)
- [Maintenance settings reference](../reference/10-operations-and-maintenance.md)
