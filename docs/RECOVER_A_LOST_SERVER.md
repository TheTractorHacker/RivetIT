# What to do when the server is gone

Read this first, then follow one of the three procedures. Nothing here needs the old server.
`helpdesk.example.com`, file names and paths are examples: use your own.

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

## 2. Get the software

```bash
git clone https://github.com/TheTractorHacker/RivetIT.git
cd RivetIT
```

Then follow **one** procedure. `sudo deploy/install.sh --help` lists every option, including
`--proxy-mode` (behind your own reverse proxy) and `--skip-tls`, which replace `--email`.

## Procedure A: an encrypted archive (`backup-*.tar.gz.enc`)

Install a fresh instance. The account and company it asks for are replaced by the restore.

```bash
sudo deploy/install.sh --domain=helpdesk.example.com --email=you@example.com
```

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

If `/usr/local/lib/rivetit/deploy` does not exist, run `sudo deploy/install-trusted-tooling.sh --web-user=www-data` from
the cloned folder and try again.

## Procedure B: a zip from Admin > Backup (`itflow_*.zip`)

```bash
sudo deploy/install.sh --domain=helpdesk.example.com --email=you@example.com

sudo /usr/local/lib/rivetit/deploy/restore_admin_zip.sh \
  --app-dir=/var/www/helpdesk.example.com \
  --backup=/root/restore/itflow_NAME.zip \
  --passphrase-file=/root/restore/passphrase \
  --confirm-restore --no-pre-restore-backup-confirmed
```

If the old server had a key file, add `--key-file=/root/restore/keys.json`.

## Procedure C: a zip, in one command

Only when the old server had **no** key file (this way cannot take one).

```bash
sudo deploy/install.sh --domain=helpdesk.example.com --email=you@example.com \
  --restore-from=/root/restore/itflow_NAME.zip \
  --restore-passphrase-file=/root/restore/passphrase
```

`--restore-from` also takes a `.tar.gz.enc` archive (see `--help`).

## 3. After the restore

A backup from an older version needs its database brought up to date (safe to run either way):

```bash
cd /var/www/helpdesk.example.com/scripts
sudo -u www-data php update_cli.php --update_db
```

The restored system still holds your mail and integration settings. Before you let it sync or send anything, read steps 10
and 11 of the [recovery runbook](RECOVERY_RUNBOOK.md#6-full-recovery-order).

## 4. Check that it worked

1. Sign in with an administrator account **from the old server**.
2. Open a stored password (a client credential). It must show the real value, not blank.
3. Open a ticket or document that has an attachment, and download it. The logo and other uploads should show.
4. Admin > Backup: take a new backup, and set up the off-site copy again if it is not there.

Then delete `/root/restore/passphrase`.

## If it stops with an error

A wrong or missing passphrase is refused and nothing is changed: correct the passphrase file and run the same command
again. For anything else, read the message and see the [recovery runbook](RECOVERY_RUNBOOK.md).

## How long it takes

In a drill on fresh machines with a small amount of test data, `install.sh` took 35 to 45 seconds (some packages were
already installed) and the restore about 10 seconds. A real server takes longer: installing everything from nothing,
copying the backup, DNS and certificates all add time, and the restore grows with the amount of data.
