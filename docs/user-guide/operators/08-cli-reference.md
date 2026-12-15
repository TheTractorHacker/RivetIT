# CLI reference

Every command-line tool in `scripts/` and `deploy/` that an operator can run: what it is for, its options, an example, and when to use it. For the person who runs the server.

## In one minute

RivetIT ships two folders of tools. `deploy/` holds shell scripts that run as root and change the server: install, harden, back up, restore, update. `scripts/` holds PHP programs that run as the web account (usually `www-data`) and work on the application: keys, database updates, publishing the endpoint agent, reports. Run each as the account named in its entry. Running a root tool from a folder that is not root-owned is refused on purpose, because that account could otherwise get root. Most tools print `--help`. Use `--dry-run` or `--status` first where the tool offers it.

## Before you start

- Shell access. Examples use `rivetit.example.com` and `/var/www/rivetit.example.com` as the site name and application folder.
- For `deploy/` tools: root, and the root-owned copy described next.
- For `scripts/` tools: run from the application folder as `sudo -u www-data php scripts/<name>.php ...` unless the entry says otherwise.

## Root-owned tooling

`backup.sh`, `restore.sh`, `restore_admin_zip.sh`, `restore_drill.sh` and `update.sh` run as root. They refuse to run unless the script and every folder above it is owned by root and not writable by group or others (`update.sh` must run from `/usr/local/lib/rivetit/deploy`), because another account could replace the scripts. The root-owned copy lives in `/usr/local/lib/rivetit/deploy`. The installer and `update.sh` maintain it.

| Command | What it does |
|---|---|
| `sudo deploy/install-trusted-tooling.sh --web-user=www-data --app-dir=/var/www/rivetit.example.com` | Copies `deploy/` to `/usr/local/lib/rivetit/deploy` as root-owned and read-only. |
| `... --repoint-units` | Also points the backup and drill systemd units at that copy. |
| `... --units-only` | Only repairs unit drop-ins (sandbox paths, off-site paths); copies nothing. |
| `... --rmm-from-ref=<40-hex commit>` (also `--rmm-git-url`, `--yes`), `--rmm-trusted-dir=DIR`, or `--rmm-sha256-backup=HEX --rmm-sha256-restore=HEX` | Chooses the trusted source for the endpoint PostgreSQL backup and restore helper scripts, which are pinned by checksum. Without one, those helpers are not installed and a PostgreSQL data store is not backed up. |
| `--dest=DIR`, `--src=DIR`, `--fix-git-perms`, `--web-user-only` | Other locations and repairs (see `--help`). |

Check: `ls -ld /usr/local/lib/rivetit/deploy` shows `root root`. Run tools as `sudo /usr/local/lib/rivetit/deploy/<tool>`. Undo: delete the folder (the timers then fail until it is installed again).

## deploy/ tools (run as root)

### install.sh

Stands up a complete instance: packages, database, web server, TLS, hardening, Redis, cron entries, then the first-run setup. Re-running with another `--domain` adds a second, independent instance on the same box. The Docker alternative is in [Install with Docker Compose](01-install-docker.md).

Required: `--domain=<fqdn>`.

| Option | Meaning |
|---|---|
| `--app-dir`, `--db-name` | Application folder (default `/var/www/<domain>`) and database name and user (derived from the domain). |
| `--keyfile=<abs path>`, `--use-existing-keyfile` | A key file of its own for this instance, or accept one that already exists. Not with `--restore-from`. |
| `--proxy-mode`, `--proxy-cidr=<list>`, `--local-proxies=<0-10>`, `--cloudflare=yes\|no` | The box sits behind your reverse proxy; which addresses to trust for the real client address. |
| `--skip-tls`, `--skip-firewall`, `--skip-fail2ban`, `--skip-dependencies` | Leave that part alone. |
| `--email=<address>` | Let's Encrypt contact; required unless `--proxy-mode` or `--skip-tls`. |
| `--install-backup-timers` | Install the 02:30 backup and 03:30 drill timers and create the passphrase file. |
| `--with-build-host`, `--no-build-host` | Also install the agent builder (see `setup-build-host.sh`). `RIVETIT_WITH_BUILD_HOST=1` or `0` does the same. |
| `--non-interactive` | Never prompt; every needed value must be given. |
| `--admin-name`, `--admin-email`, `--admin-password`, `--locale`, `--timezone`, `--currency`, `--company-name`, `--country`, `--address`, `--city`, `--state`, `--zip`, `--phone`, `--company-email`, `--website` | First administrator and company details. `--admin-password` is visible in the process list while it runs; prefer the prompt. |
| `--restore-from=<file>`, `--restore-passphrase-file=<file>`, `--allow-unsigned`, `--settings-key-file=<file>`, `--allow-unauthenticated` | Restore a backup in the same step instead of creating a new company. |

Example: `sudo deploy/install.sh --domain=rivetit.example.com --email=admin@example.com --install-backup-timers`.

### full-restore-deploy.sh

An interactive wrapper around `install.sh` (and optionally `harden.sh`). It asks about restore versus fresh install, database name, certificate type and extra hardening, then passes every other `install.sh` flag through. Its own flags: `--harden`, `--skip-harden`, `--non-interactive`. Use it when you want questions instead of a flag list.

### harden.sh

Applies server hardening (PHP, MariaDB, nginx, fail2ban, firewall, unattended upgrades). Safe to run again. Run alone to retrofit an older server: `sudo deploy/harden.sh --dry-run` first.

Options: `--dry-run`, `--domain`, `--app-root`, `--php-sock`, `--ssl-cert`, `--ssl-cert-key`, `--proxy-mode`, `--proxy-cidr`, `--allow-port PORT[/PROTO]` (repeatable), `--skip-php`, `--skip-mariadb`, `--skip-mysql-secure`, `--skip-fail2ban`, `--skip-ufw`, `--skip-unattended-upgrades`, `--skip-nginx`. With `--domain` it also needs `--app-root`, `--ssl-cert` and `--ssl-cert-key`.

### apply-web-routes.sh

Brings the nginx routes up to date in one command, never by hand. It validates the result, shows a diff, backs up what it changes, runs `nginx -t`, reloads only if the test passes and rolls back on failure. Not for Docker installs.

| Option | Meaning |
|---|---|
| `--domain NAME` (repeatable), `--vhost FILE`, `--all` | Which sites. |
| `--dry-run` | Show the diff and its hash; change nothing. |
| `--yes-diff-sha HASH` | Apply only if the diff has exactly that hash. `--yes` applies if a dry run in the last hour showed this diff. |
| `--check` | Change nothing; exit 2 if the routes are out of date (for monitoring). |
| `--rollback DIR` | Put back a previous run's backup folder. |
| `--install-root-copy` | Install a root-owned copy of this script. |
| `--php-sock`, `--php-sock-for`, `--hsts direct\|proxy`, `--snippet-dir`, `--legacy-snippet`, `--backup-dir`, `--allow-untrusted-script`, `--check-trust PATH` | Other options (see `--help`). |

Exit codes: 0 done or current, 1 failed (rolled back), 2 out of date with `--check`, 3 done but a site needs the printed manual steps. Example: `sudo deploy/apply-web-routes.sh --domain rivetit.example.com --dry-run`.

### backup.sh

The root-only encrypted backup. Format and contents: [Backup formats](05-backup-formats.md).

`sudo /usr/local/lib/rivetit/deploy/backup.sh --app-dir=/var/www/rivetit.example.com --passphrase-file=/etc/itflow/backup-passphrase`

| Option | Meaning |
|---|---|
| `--app-dir=<path>` | Required. The folder that holds `config.php`. |
| `--passphrase-file=<path>` | Required. Must be owner-only (mode 600). The script never publishes an unencrypted archive. The plaintext dump exists only briefly in a root-only staging folder and is shredded when the run ends; the final file is always encrypted. A run killed with SIGKILL leaves the staging folder until a later run removes folders older than a day. |
| `--retention-days=<N>` | Delete archives older than N days from `--dest` (default 14). The newest restorable archive of each instance is kept whatever its age. |
| `--dest=<dir>` | Where archives go (default `<app-dir>/backups`). A custom folder must also be added to the systemd unit's writable paths. |
| `--offsite[=<config>]`, `--no-offsite`, `--offsite-retention-days=<N>` | Off-site copy (see [recovery](06-disaster-recovery-and-drill.md#copy-backups-off-the-server)). |
| `--result-file=<path>` | Write the path of the published archive there. |
| `--no-retention` | Skip the age-based clean-up. |

Exit codes: 0 ok; 3 off-site copy failed; 4 no table snapshot; 5 the restore tools would refuse the dump (archive written and marked `.unrestorable`); 6 the dump check did not finish; any other value is a failed backup. Log: `/var/log/itflow-backup.log`.

### restore.sh

Restores a `backup-*.tar.gz.enc` into an already installed instance. This replaces every table and the whole `uploads` folder.

`sudo /usr/local/lib/rivetit/deploy/restore.sh --app-dir=/var/www/rivetit.example.com --backup=<file.enc> --passphrase-file=<file> --confirm-restore`

| Option | Meaning |
|---|---|
| `--app-dir`, `--backup`, `--passphrase-file`, `--confirm-restore` | Required. There is no yes/no prompt; `--confirm-restore` is the confirmation. |
| `--key-file=<path>`, `--key-file-dest=<path>` | Put your offline copy of the core key file back (default destination `/etc/rivetit/keys.json`, mode 0640). Without it the script warns. |
| `--settings-key-file=<path>` | The original settings key. A `.settings-key` file beside the archive is used automatically (a symlink there is ignored). |
| `--allow-unauthenticated` | Accept an archive from before the integrity tag existed. Only for files whose origin you verified. |
| `--no-pre-restore-backup-confirmed` | Skip the safety backup of the target. |
| `--strict-safety-backup` | Stop if the safety backup was written but `backup.sh` reported a problem (exit 3 to 6). Default: warn and continue. |
| `--skip-test-import` | Do not test-import on an isolated server first. Needed when the host has no `mariadbd` or `mysqld` program and `RIVETIT_RESTORE_SCRATCH_DEFAULTS` is not set; otherwise the test import fails. |
| `--unattended` | Log only, no terminal output. |

Database account: the restore refuses to run as an account that is not confined to the target schema (a server-wide account such as root), unless `RIVETIT_RESTORE_ALLOW_PRIVILEGED=1`. The same applies to `restore_admin_zip.sh`.

Order of work: decrypt and extract, read the manifest, check the dump and test-import it on an isolated server, take the safety backup, import the database, replace `uploads`, apply the settings key, install the key file, restore the PostgreSQL store when the manifest names one. Log: `/var/log/itflow-restore.log`. The target must already have a `config.php` (run `install.sh` first, or `setup_cli.php --config-only` for a test target).

### restore_admin_zip.sh

Restores an in-app zip (`itflow_<timestamp>_manual.zip` or `_auto.zip`). It needs `--app-dir`, `--backup`, `--confirm-restore` and one way to recover the master key: `--passphrase-file` or `--admin-user`. A key file option alone is not enough.

| Option | Meaning |
|---|---|
| `--passphrase-file=<path>` | The backup passphrase set on the Backups page when the zip was made. Works on a brand-new server. |
| `--admin-user=<email>`, `--admin-password-file=<path>` | Fallback without the passphrase: an active administrator on the target as it is now. The password is read from a mode-600 file or prompted. Recovers the vault master key only when this is the same server rolled back. |
| `--key-file`, `--key-file-dest`, `--settings-key-file` | As for `restore.sh`. |
| `--allow-unsigned` | Accept a zip whose signature is missing or does not verify. Only after verifying where it came from. |
| `--no-pre-restore-backup-confirmed`, `--strict-safety-backup`, `--skip-test-import`, `--unattended` | As for `restore.sh`. Without a passphrase file the safety backup uses a one-off passphrase saved beside the safety archive as `<archive>.passphrase`. |

Log: `/var/log/itflow-restore-admin-zip.log`. Needs PHP's zip extension.

### restore_drill.sh

The root-side restore drill for `backup.sh` archives. `sudo /usr/local/lib/rivetit/deploy/restore_drill.sh --app-dir=<app> --passphrase-file=<file>`. Options: `--backup=<file>` (default newest in `--dest`), `--dest=<dir>`, `--settings-key-file=<file>`, `--php=<bin>`, `--allow-unauthenticated`. It never touches live data. Exit code is that of the drill: 0 pass or warn, 1 fail or error, 2 not configured. Log: `/var/log/itflow-restore-drill.log`. Setup: [recovery page](06-disaster-recovery-and-drill.md#set-up-the-drill-account-once).

### update.sh

Backs up, updates the code and runs database updates. `sudo /usr/local/lib/rivetit/deploy/update.sh --app-dir=<app> --passphrase-file=/etc/itflow/backup-passphrase`.

| Option | Meaning |
|---|---|
| `--app-dir` | Required. |
| `--passphrase-file=<path>` or `--no-backup-confirmed` | Exactly one is required. The first takes a backup with `backup.sh` and aborts the update if it fails. |
| `--accept-unverified-backup` | Go on when the backup was written but exited 3, 4 or 6. Never after exit 5. |
| `--trust-commit=<40-hex>`, `--refresh-tooling` | Refresh the root-owned tooling copy from a commit you verified. With `--refresh-tooling` only that is done. |
| `--web-user=<name>` | Record the application account. |
| `--unattended` | Log only (`/var/log/itflow-update.log`). |

Steps: backup, `update_cli.php --update`, composer install, `update_cli.php --update_db`, the dedicated Redis step (an existing install gains the dedicated Redis instance on its next update), PHP-FPM reload, a dry-run route check (it prints the `apply-web-routes.sh` command, it never changes nginx). The tooling copy is refreshed only with `--trust-commit`. Docker installs update differently: see [Update](01-install-docker.md#update).

### install-cron-manager.sh

Installs only the helper behind **Edit schedule** on the Scheduled jobs page: `sudo /usr/local/lib/rivetit/deploy/install-cron-manager.sh --domain=<site> --app-dir=<path>`. Both options are required. It installs `/usr/local/sbin/rivetit-cron-schedule`, a config file in `/etc/rivetit/` and one sudoers rule for the web account. Safe to repeat. `cron_schedule.py` is the helper itself; it is not run by hand.

### setup-build-host.sh

Sets up this server to build the endpoint agent (Windows and, optionally, Linux files) from the web UI. `sudo deploy/setup-build-host.sh` (asks one question about Docker), `--yes`, `--check` (changes nothing), `--uninstall` (`--purge-docker` also removes Docker). Other options: `--app-dir`, `--site-url`, `--name`, `--core-repo`, `--allowed-refs`, `--web-user`, `--rotate-token`, `--allow-http` (development only), `--no-register`. It adds one account, `rivetit-build`, to the `docker` group. That membership is equivalent to root on this machine, so do not add other accounts.

### stress/agent_swarm.sh

A load-test tool, not for production. It runs many tiny agent containers against a server: `plan`, `up --server <url> --token-file <file> --agent <binary> --count N`, `status`, `sample`, `logs`, `down`. Run it on a separate small machine. It needs Docker and `curl`. `down` removes the containers and the token copy but not the enrolled devices; retire or revoke them on the server. Full steps: [Stress and soak testing](12-stress-and-soak-testing.md).

## scripts/ tools (run as the web account)

### setup_cli.php

Command-line first-run setup (the web wizard is `setup/index.php`). It stops without changing anything if `config.php` exists, and exits 0 (success) in that case, so check for the message "Database is already configured". Exit codes: 2 for a missing required value or key file problem under `--non-interactive`, 1 for an admin password the staff password policy rejects. If a key file already exists, it deletes the new `config.php` and exits 2 unless `--use-existing-keyfile` is given. Required: `--host --username --password --database --base-url --locale --timezone --currency --company-name --country --user-name --user-email --user-password` (12 characters or more). Optional: `--address --city --state --zip --phone --company-email --website`.

Other options: `--non-interactive` (a missing value exits 2), `--config-only` (write `config.php` only, for a target that a restore will fill), `--settings-enc-key=<hex>` (with `--config-only`), `--keyfile=<path>`, `--use-existing-keyfile`. The secrets can come from `RIVETIT_DB_PASSWORD` and `RIVETIT_ADMIN_PASSWORD` instead of the command line, so they do not show in the process list.

Example: `RIVETIT_DB_PASSWORD=... RIVETIT_ADMIN_PASSWORD=... php scripts/setup_cli.php --non-interactive --host=localhost --username=rivetit --database=rivetit --base-url=rivetit.example.com ...`. Undo: delete `config.php` and the database.

### update_cli.php

Updates the code and the database. It must run as the owner of the file (`sudo -u <owner> php update_cli.php`). Options: `--update` (git pull on the release channel's branch; the default), `--force_update` (fetch and hard reset to the channel's branch, discarding hand edits), `--update_db` (apply every pending database step, including core migrations). Exit 1 on failure, including a failed core migration. Take a backup first (`update.sh` does).

### keys_cli.php

Key file management. Never prints key material. Commands: `status [--json] [--inventory]`, `generate [--fresh] [--path=...]`, `fingerprint [<kid>]`, `add-key [--no-activate]`, `set-active <kid>`, `retire <kid> [--force]`. Run it as the key file owner (root for `/etc/rivetit/keys.json`). Steps, rotation and escrow: [Keys and escrow](07-keys-and-escrow.md).

### rewrap_cli.php

Moves stored secrets to the active key. Resumable and safe to repeat. Options: `--dry-run`, `--status`, `--only=<column or table>`, `--vault`, `--batch=N` (1 to 2000, default 200), `--max-batches=N`, `--passes=N` (1 to 20, default 5), `--actor=<user id>`, `--json`. Exit 0 clean, 1 failures remain, 2 refused. Always run `--dry-run` first.

### vault_v3_cli.php

Switches the credential vault format. Commands: `status`, `prepare`, `enable`, `disable`. Order and warnings: [Keys and escrow](07-keys-and-escrow.md#vault-v3-switch-on-from-the-server). Take a database dump first.

### set_network_cli.php

Records what sits in front of the app, so real client addresses are read correctly (same fields as Administration, Security, Network path). Needs database version 2.6.106 or newer. `--proxies=<0-10|unset>`, `--cloudflare=yes|no`, `--show`. Example: `php scripts/set_network_cli.php --proxies=1 --cloudflare=no`.

### endpoint_agent_publish.php

Publishes an agent program (or an MSI template with `--msi`) to the server, with the same checks as the upload form. `php scripts/endpoint_agent_publish.php <file> --version X.Y.Z --arch amd64|arm64 [--activate] [--release stable|pilot [--rollout N] [--notes TEXT]]`. `--activate` makes it the file that new installers are made from. `--release` also offers it to enrolled agents as an update, staged by `--rollout` percent (default 10). `--release`, `--rollout` and `--notes` do not apply to `--msi`. Run as the web account or root. Needs the endpoint tables (run `update_cli.php --update_db`).

### build_host_setup.php

The small helper behind `setup-build-host.sh`. `build_host_setup.php create|rotate|status|disable --name=NAME` and `server-url`. `create` and `rotate` print one line `TOKEN=...` on standard output; treat it as a secret. `rotate` also re-enables a disabled build host. Exit 3 means the name already exists (create) or is unknown (rotate, disable). Not normally run by hand.

### unifi_sync_cli.php

Runs the sync for every enabled UniFi integration now and prints counts. No options. It exits 0 even when a sync failed; read the printed `FAILED` lines. Typical use: a cron entry if you moved UniFi syncing out of the web application.

### training_ledger_verify.php

Checks the training records' hash chain and prints JSON. `sudo -u www-data php scripts/training_ledger_verify.php [--deep] [--max-breaks=N]`. `--deep` also re-hashes media files. Exit 0 verified, 2 a break found (or an incomplete run), 1 usage or connection error. A `--db` mode exists for two fixed scratch database names only and can never point at the live database.

### report_render.php

Renders one report as CSV, HTML or PDF for the scheduled-report job: `--user=ID --report=KEY --format=csv|html|pdf [--params=BASE64(JSON)]`. It runs with that user's real role and department limits and exits 2 if the user cannot open the report. The scheduler starts it; you rarely run it.

### guard_upload_folders.php

Adds the empty `index.php` guard to every folder under `uploads/` that lacks one, and a deny-all `.htaccess` to `kb`, `training` and `task_attachments`. `sudo -u www-data php scripts/guard_upload_folders.php [--dry-run] [uploads-dir]`. Run it once on an older install and after any restore of `uploads/`. It refuses to run as root. Exit 0 done, 1 a write failed, 2 bad argument.

### rename_legacy_uploads.php

Renames uploads that still have old guessable names. A dry run unless you pass `--apply`. Old links to renamed files stop working, so take a backup first. Refuses to run as root.

### edition-baseline-check.php and check_openapi_drift.sh

Developer checks. Operators do not need them. This is what each one does.

**edition-baseline-check.php** checks that the edition baseline file (`docs/security/EDITION_BASELINE.json`) can be trusted. That file is RivetIT's self-assessment of the security controls the shared RivetCore library leaves to the edition (see [What this edition guarantees it does not contain](../answers/facts-and-limits.md#what-this-edition-guarantees-it-does-not-contain)). The check reads that file and the pinned RivetCore baseline (`vendor/rivet/rivet-core/docs/security/baseline.json`, installed by `composer install`). It reports a problem when:

- an entry lacks one of the fields `core_control`, `status`, `how`, `files`, `tests`, `note`, or has a status other than `enforced`, `partial` or `gap`;
- a control appears twice, or is not a control of the pinned RivetCore baseline;
- RivetCore marks a control as the edition's responsibility and the file has no entry for it;
- a listed file does not exist, or a listed test file or test method does not exist (when the checkout has no `tests/` folder this is only a warning);
- an `enforced` entry names no test, or a `gap` entry names one.

Run `php scripts/edition-baseline-check.php [--core=vendor/rivet/rivet-core]` from the application folder. It changes nothing. Exit 0 prints one line with the counts, for example `OK  20 edition controls ... 3 enforced, 15 partial, 2 gap`. Exit 1 prints each problem on standard error: that includes a missing or invalid baseline file and a missing RivetCore baseline ("run composer install"). A passing check proves the file is consistent, not that RivetIT is secure.

**check_openapi_drift.sh** compares the API router with `openapi.yaml`. It reads a mobile-client source file whose path comes from `APISERVICE_KT`, defaulting to a developer's home folder path; if the file is not there the Kotlin check is skipped with a notice. The other two checks (router against `openapi.yaml`) always run.

### collector and custom

`scripts/collector/` holds a Windows metrics collector script for a third-party RMM tool (its README explains it). `scripts/custom/` is an empty place for your own pages.

## Cron scripts you can run by hand

The scheduler runs the files in `cron/` (see [Scheduled jobs](../concepts/12-scheduled-jobs.md)). Two are useful on their own, as the web account:

| Command | Effect |
|---|---|
| `php cron/restore_drill.php [--force]` | Runs the in-app restore drill now, even if switched off with `--force`. Exit 0 pass, warn or off; 1 fail; 2 enabled but not configured. |
| `php cron/backup_cron.php` | Builds an in-app backup if one is due. Does nothing while the main cron is on. |

## What can go wrong

| Symptom | Fix |
|---|---|
| "This script must be run as root" | Use `sudo`. |
| "Refusing to run as root from a tree the web user can modify" | Run the tool from `/usr/local/lib/rivetit/deploy`, installed with `install-trusted-tooling.sh`. |
| "must be run by the file owner" (`update_cli.php`) | Run it as the owner named in the message, with `sudo -u`. |
| "do not run this as root" (`guard_upload_folders.php`, `rename_legacy_uploads.php`) | Run as the web account. |

## Related guides

- [Backup formats](05-backup-formats.md)
- [Disaster recovery and the restore drill](06-disaster-recovery-and-drill.md)
- [Keys and escrow](07-keys-and-escrow.md)
- [Configuration and environment reference](09-config-and-env-reference.md)
- [Monitoring Redis and cron](10-monitoring-redis-and-cron.md)
- [Stress and soak testing](12-stress-and-soak-testing.md)
- [Backups, updates, jobs and server status](../93-backup-update-jobs-and-server.md)
