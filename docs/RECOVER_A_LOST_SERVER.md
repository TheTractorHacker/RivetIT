# What to do when the server is gone

Read this first, then follow procedure A or B, whichever matches your backup. Nothing here needs the old server.
`helpdesk.example.com`, file names and paths are examples: use your own.

## Do this today, while the server still works

- Keep backup files somewhere other than this server (Admin > Backup: off-site copy, or download them).
- Keep the backup passphrase somewhere that is not this server.
- For `.tar.gz.enc` archives, copy each `.settings-key` file off the server too, stored apart from the archive. If `/etc/rivetit/keys.json` exists, keep an offline copy of it as well.
- Write down the version and the branch this server follows (Admin > Update shows "follows origin/..."), and keep the login for your DNS. Keep a copy of this page with those notes.

## What you need at hand

| Item | Which backups need it |
|---|---|
| The backup file: `backup-*.tar.gz.enc` (from `deploy/backup.sh`) or `itflow_*.zip` (from Admin > Backup) | all |
| The backup passphrase that was in use **when that backup was taken** | all |
| The `.settings-key` file with the same name as the archive | `.tar.gz.enc` only |
| Your offline copy of the key file (`keys.json`), if the old server had one (`/etc/rivetit/keys.json`) | all. A backup never contains it |
| A new server, root access, and the DNS name | all |

If the old server still runs, stop its web service and cron first, so two copies do not work on the same data.

## 1. Put the files on the new server

```bash
sudo mkdir -m 700 /root/restore
# copy the backup file (and, for .tar.gz.enc, its .settings-key file) into /root/restore
sudo install -m 600 /dev/null /root/restore/passphrase
sudo nano /root/restore/passphrase          # type the passphrase, one line
```

For a `.tar.gz.enc` backup, keep the `.settings-key` file next to the archive, with the same name
(`backup-x.tar.gz.enc` and `backup-x.settings-key`). The restore finds it there:

```bash
sudo chown root:root /root/restore/*.settings-key
sudo chmod 600 /root/restore/*.settings-key
```

## 2. Get the software, in the right version

**Never restore onto code that is older than the server you lost.** The restore does not check this: it accepts a newer
database on older code without any warning, and the application is then not safe to use. Newer code with an older backup
is fine: the database update brings it up to date.

Use the branch the old server followed: `production` (stable) or `beta`. If you do not know, use `beta`: it carries the
newest database version, so no backup is newer than it.

A zip from Admin > Backup names it, without the passphrase:

```bash
sudo apt-get install -y unzip
sudo unzip -p /root/restore/itflow_NAME.zip version.txt
```

Look at the `Version` and `DB Version` lines. If `unzip` asks for a password, the zip is encrypted: use
`sudo 7z e -so /root/restore/itflow_NAME.zip version.txt` (package `7zip` on Ubuntu 26.04), which asks for the backup
passphrase. A `.tar.gz.enc` archive does not record the version anywhere you can read without decrypting it.

```bash
git clone --branch production https://github.com/TheTractorHacker/RivetIT.git     # or: --branch beta
cd RivetIT
grep DEFINE includes/database_version.php
```

The number printed must be the same as the backup's `DB Version`, or higher. If it is lower, use `beta`.

Then follow **one** procedure. `sudo deploy/install.sh --help` lists every option, including
`--proxy-mode` (behind your own reverse proxy) and `--skip-tls`, which replace `--email`.

## Procedure A: an encrypted archive (`backup-*.tar.gz.enc`)

Install a fresh instance. The account and company it asks for are replaced by the restore.

```bash
sudo deploy/install.sh --domain=helpdesk.example.com --email=you@example.com
```

**Stop the scheduled jobs before restoring.** The restored database still holds your mail and integration settings, and
the installer has already scheduled the jobs that use them. They would start by themselves within minutes:

```bash
sudo systemctl disable --now cron
```

This stops every scheduled job on the new server. You start it again in step 4, after you have checked the result.

Restore. The app folder is `/var/www/<domain>` unless you chose another with `--app-dir`.

```bash
sudo /usr/local/lib/rivetit/deploy/restore.sh \
  --app-dir=/var/www/helpdesk.example.com \
  --backup=/root/restore/backup-NAME.tar.gz.enc \
  --passphrase-file=/root/restore/passphrase \
  --confirm-restore --no-pre-restore-backup-confirmed
```

If the old server had a key file, add `--key-file=/root/restore/keys.json` to that command.

`--no-pre-restore-backup-confirmed` skips the safety copy of what is on the server now. That is right only on a fresh
install like this one.

`"$d"` is the fresh download from [Running the server tools as root](DEPLOYMENT.md#running-the-server-tools-as-root).

If `/usr/local/lib/rivetit/deploy` does not exist, run `bash "$d"/deploy/install-trusted-tooling.sh --web-user=www-data` from
the cloned folder and try again.

## Procedure B: a zip from Admin > Backup (`itflow_*.zip`)

```bash
sudo deploy/install.sh --domain=helpdesk.example.com --email=you@example.com

sudo systemctl disable --now cron      # stop scheduled jobs before restoring (see Procedure A)

sudo /usr/local/lib/rivetit/deploy/restore_admin_zip.sh \
  --app-dir=/var/www/helpdesk.example.com \
  --backup=/root/restore/itflow_NAME.zip \
  --passphrase-file=/root/restore/passphrase \
  --confirm-restore --no-pre-restore-backup-confirmed
```

If the old server had a key file, add `--key-file=/root/restore/keys.json`.

`deploy/install.sh --restore-from=...` can also restore in one command, but then mail and syncs start by themselves as soon
as it finishes, so this page does not use it.

## 3. After the restore

A backup from an older version needs its database brought up to date (safe to run either way):

```bash
cd /var/www/helpdesk.example.com/scripts
sudo -u www-data php update_cli.php --update_db
```

## 4. Check that it worked

1. Sign in with an administrator account **from the old server**.
2. Open a stored password (a client credential). It must show the real value, not blank.
3. Open a ticket or document that has an attachment, and download it. The logo and other uploads should show.

Then read steps 10 and 11 of the [recovery runbook](RECOVERY_RUNBOOK.md#6-full-recovery-order): mail that was waiting when
the backup was taken is still queued, and syncs will talk to your live systems. Check you want that. Then start the
scheduled jobs again:

```bash
sudo systemctl enable --now cron
```

Take a new backup (Admin > Backup), set up the off-site copy again if it is not there, and delete
`/root/restore/passphrase`.

## If it stops with an error

A wrong or missing passphrase is refused and nothing is changed: correct the passphrase file and run the same command
again. For anything else, read the message and see the [recovery runbook](RECOVERY_RUNBOOK.md).

## How long it takes

In a drill on fresh machines with a small amount of test data, `install.sh` took 35 to 45 seconds (some packages were
already installed) and the restore about 10 seconds. A real server takes longer: installing everything from nothing,
copying the backup, DNS and certificates all add time, and the restore grows with the amount of data.
