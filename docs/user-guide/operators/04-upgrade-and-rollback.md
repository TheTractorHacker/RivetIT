# Upgrade and roll back

How to update a RivetIT server to a newer release, what the update does and in which order, the one-time step after the production branch was renamed from `main` to `production`, and how to go back if something goes wrong. For the person who runs the server.

## In one minute

An update has three parts: new code, new database structure, and a reload so the server uses the new code. RivetIT does them in that order and takes a backup before any of it. The code only ever moves forward along the release channel you chose (Production or Beta). The database changes are one-way: there is no "undo" for them. So the way back is always the backup taken right before the update. Take it every time, and check that it can be restored before you rely on it.

## How it works

![A flow chart of update.sh: it checks it runs from the root-owned copy, takes a backup and checks the dump, checks the git folder is safe, moves the code forward, applies every pending database step, reloads PHP, checks web routes without changing them, and then you verify the health page. A failure before the code changes stops the update; a failed pull or composer step stops it before any database change; a failed database step can be fixed and re-run, or leads to restoring the pre-update backup, as does a failed health check.](../concepts/diagrams/update-and-rollback.png)

<details><summary>Where this comes from in the code</summary>

| Step | Code |
|---|---|
| 1, 2 | deploy/update.sh (the check at the top of the file that the script directory is the trusted copy) |
| 3, 4 | deploy/update.sh, functions validate_args and run_pre_update_backup (exit codes of deploy/backup.sh) |
| 5 | deploy/update.sh, function git_repo_guard; includes/release_channel.php, function releaseGitRepoGuard |
| 6 | deploy/update.sh, main (stops with an error before run_git_pull) |
| 7 | deploy/update.sh, main (run_git_pull and run_composer_install each stop the update on failure; migrations are not run) |
| 8 | deploy/update.sh, functions run_git_pull and run_composer_install; scripts/update_cli.php; includes/release_channel.php, functions releaseApplyUpdate and releaseApplyUpdateGit |
| 9, 10, 11 | deploy/update.sh, function run_db_migrations; scripts/update_cli.php (--update_db); admin/database_updates.php; includes/core_migrations.php |
| 12 | deploy/update.sh, functions ensure_rivetit_redis (deploy/lib/common.sh) and reload_php_fpm |
| 13 | deploy/update.sh, function apply_web_routes |
| 14 | deploy/update.sh, functions refresh_trusted_copy and ensure_trusted_tooling |
| 15, 16 | health/ready.php |
| 17 | deploy/restore.sh (--confirm-restore); docs/KEY_MANAGEMENT.md, "Rolling back" |

</details>

### The same flow as text

Docker installs do not use update.sh: they pull the code and rebuild the containers.

1. **You:** As root, run update.sh from the root-owned copy of the tooling → go to step 2.
2. **RivetIT:** Is the script running from the root-owned copy? (security check) → yes: go to step 3; no: go to step 6.
3. **RivetIT:** Take the encrypted backup first (or you confirm you have none) → go to step 4.
4. **RivetIT:** Backup written and its database dump passes the restore check? (security check) → yes: go to step 5; no: go to step 6.
5. **RivetIT:** Is .git owned by the update user, not group-writable, with no command-running settings? (security check) → yes: go to step 8; no: go to step 6.
6. **RivetIT:** Update stops before any change to the code
7. **RivetIT:** Update stops: the pull or composer failed, database migrations were NOT run
8. **RivetIT:** Fast-forward the code to the release channel branch, then refresh PHP packages → failed: go to step 7; ok: go to step 9.
9. **Database:** Apply every pending database step, then RivetCore migrations (stored data) → ok: go to step 12; failed: go to step 10.
10. **RivetIT:** A step failed: code is new, database may be behind → fixable: go to step 11; not fixable: go to step 17.
11. **You:** Fix the cause, then re-run the database step (update_cli.php --update_db, safe to repeat) → go to step 15.
12. **RivetIT:** Make sure Redis is set up, reload PHP-FPM → go to step 13.
13. **RivetIT:** Dry-run check of web routes; if out of date it only prints a command, nginx is never changed → go to step 14.
14. **You:** Optional: refresh the root-owned tooling from a commit you name, with --trust-commit → go to step 15.
15. **You:** Does /health/ready.php answer ready? → yes: go to step 16; no, and no fix: go to step 17.
16. **RivetIT:** Update done
17. **You:** Rollback: restore the pre-update backup with restore.sh --confirm-restore

*Note: The restore replaces the database and uploads, not the code. Putting the older code back is a manual git step.*

## Before you start

- Bare metal: root access, and the root-owned tooling in `/usr/local/lib/rivetit/deploy` (the installer creates it). `update.sh` refuses to run from anywhere else, because root would otherwise run files the web account can rewrite.
- A backup passphrase file for `backup.sh` (for example `/etc/itflow/backup-passphrase`), kept as well in a place that is not this server.
- The git folder of the installation (`.git` and `.git/config`) owned by the account that owns `scripts/update_cli.php`, not writable by group or others, with no setting that makes git run a command. Without that, both `update.sh` and the Update App button refuse, and there is no override. Fix: `sudo chmod -R go-w <app>/.git && sudo chown -R <update user> <app>/.git`, or `sudo deploy/install-trusted-tooling.sh --fix-git-perms --app-dir=<app>` (it prints what it would change and changes it only with that flag).
- The server can reach the git remote (`origin`) and `github.com` for the PHP libraries.
- Read the release notes (`CHANGELOG.md`) for the releases you skip over.

## Steps: update a bare-metal server

1. Run the update with a backup first:

   ```bash
   sudo /usr/local/lib/rivetit/deploy/update.sh --app-dir=/var/www/rivetit.example.com \
       --passphrase-file=/etc/itflow/backup-passphrase
   ```

   Exactly one of `--passphrase-file=<path>` or `--no-backup-confirmed` is required. Use the second only when you already hold a fresh backup from elsewhere; the script then warns that there is nothing from this run to go back to. Add `--unattended` for a run from cron (output goes only to `/var/log/itflow-update.log`).

2. The script, in order: repairs the root-owned tooling's timers and unit drop-ins (this changes systemd units even if the backup then fails); takes the backup and stops if it failed; moves the code forward (a fast-forward pull on the channel's branch, run as the owner of `update_cli.php`, never a forced reset); refreshes the PHP packages with composer; applies every pending database step and the RivetCore migrations in one run; makes sure the dedicated Redis exists; reloads PHP-FPM; and does a dry-run check of the web routes.

3. If it prints that the web routes are out of date, read the diff and apply it as described in [Server hardening and web routes](03-hardening-and-web-routes.md). The update itself never changes nginx.

4. If it warns that the root-owned tooling was not refreshed, and `deploy/` changed in this release, check the commit it shows against the project's release. Then refresh the copy from that commit:

   ```bash
   sudo /usr/local/lib/rivetit/deploy/update.sh --app-dir=/var/www/rivetit.example.com \
       --refresh-tooling --trust-commit=<the full 40-character commit id>
   ```

   On a normal run you can also pass `--trust-commit=<id>` to refresh the copy at the end of the update; without it the script only warns. The copy is only ever refreshed from a commit you name, read from the repository's object store with checks, never from the web folder.

5. After the first update that introduces the root-owned tooling, the backup and restore-drill timers must run from that copy. `update.sh` repoints them for you when it finds them still pointing into the web folder. By hand: `sudo deploy/install-trusted-tooling.sh --repoint-units && sudo systemctl daemon-reload`. A timer that still points into the web folder fails, with a `[REFUSED]` line in its log and a failed backup run in Administration, Maintenance, Backups.

6. Check it worked (below).

### Update from the browser instead

Administration, Maintenance, **Update** does the same code and database steps as the web account, with a **Back up first** switch that is on by default. It cannot do the root-only steps (the tooling copy and nginx routes); the page shows a **Server step required** notice when one is needed. See [Backups, updates, jobs and server status](../93-backup-update-jobs-and-server.md#update-rivetit).

### Update a Docker install

`git pull`, then `docker compose up -d --build`, then the database step (Update Database in the app, or `docker compose exec -u www-data app php scripts/update_cli.php --update_db`). Details and the backup step are in [Install with Docker Compose](01-install-docker.md#update).

## The production branch rename (`main` to `production`)

The Production channel follows the git branch `production`. It was called `main` before. New installs and the setup script already use `production`.

The Update App button and `update_cli.php` move a checkout from `main` onto `production` by themselves, provided the checkout has no commits the channel lacks. If the server has local-only commits, or git refuses the checkout, the move is refused and you rename the branch by hand:

```bash
cd /var/www/rivetit.example.com
git fetch origin && git branch -m main production && git branch -u origin/production production
```

Run it as the account that owns the checkout. Servers on the Beta channel are not affected. The automatic move was read from the code and not tested on a live server.

Check: `git -C /var/www/rivetit.example.com branch` lists `production`, and the Update page says **Up to date** or shows the pending changes.

## Check it worked

- `curl -s https://rivetit.example.com/health/ready.php` answers status `ready` with HTTP 200. A 503 (`not_ready`) means a check in the `checks` object failed, for example a database that is unreachable or older than the code: run the database step. The exact check values come from RivetCore and were not verified here.
- Administration, Maintenance, **Update**: the banner says **Up to date**, and the **Database** tile reads **Matches the code**. The page footer and the **Running** tile show the new version.
- `sudo tail /var/log/itflow-update.log` ends with "Update complete".

## Undo: go back to the state before the update

There is no automatic rollback. Database steps are not reversible, so the way back is the backup taken at the start.

1. Stop traffic to the site if you can: the restore does not put the site in maintenance mode.
2. Restore the backup:

   ```bash
   sudo /usr/local/lib/rivetit/deploy/restore.sh --app-dir=/var/www/rivetit.example.com \
       --backup=<the backup-*.tar.gz.enc written before the update> \
       --passphrase-file=/etc/itflow/backup-passphrase --confirm-restore
   ```

   It replaces every table and everything in `uploads/`. It takes a safety backup of the current state first and stops if that fails. It does not restore the key file (the archive never contains `keys.json`), and it needs the app's `config.php` to exist. A safety backup that was written but reports exit 3 to 6 only warns and continues; `--strict-safety-backup` stops instead. A backup made in the app is restored with `restore_admin_zip.sh` instead. Formats and options: [Backups, updates, jobs and server status](../93-backup-update-jobs-and-server.md).
3. Put the older code back. The restore does not touch the application code, and no script does this for you: check out the previous release in the git folder as the account that owns it (for example a release tag, see `git tag` and the **Running** tile you noted before updating). Not verified here: the Update App button refuses to go backwards only when switching channels, and the code was not tested for a manual checkout of an older commit. Test this on a copy before you need it.
4. Run the tooling copy that matches the code you put back if `deploy/` changed.
5. If you had turned on the credential vault or key-file features during or after the update, see the key rollback notes below.
6. Check `/health/ready.php`.

If the database is behind the code instead (for example a database step failed): do not use the app. Fix the cause shown in the message and run this again from the application folder, as the account that owns `scripts/update_cli.php` (`www-data` on a default install): `sudo -u www-data php scripts/update_cli.php --update_db`. It is safe to repeat and continues from the step the database is at.

### Key settings and rolling back

If you switched on the newer sealed-secret format with `keys_cli.php generate`, then to roll back the setting set `$config_crypto_v3_settings = false;` in `config.php`: new values are written in the older form again. Values already written in the newer form can only be read by this release or later, so a downgrade of the code needs them moved back first or a restore of the pre-upgrade dump. Keep the key file when you restore: see [Keys and escrow](07-keys-and-escrow.md).

## What can go wrong

| Message | Meaning and fix |
|---|---|
| "update.sh must be run from the root-owned copy of the deploy tooling" | Run `sudo /usr/local/lib/rivetit/deploy/update.sh ...`. If the copy does not exist, install it from a clone you own and have reviewed: `sudo deploy/install-trusted-tooling.sh --web-user=www-data --repoint-units` |
| "Refusing to update without a backup" | Pass `--passphrase-file` or `--no-backup-confirmed` |
| "Pre-update backup failed ... Aborting the update" | Nothing was changed. Fix the backup error and run again |
| "would be REFUSED by the restore tools" (backup exit 5) | The archive was written but its database dump could not be restored. The update stops and cannot be forced past this. Fix the object it names and back up again, or use `--no-backup-confirmed` knowingly |
| "restore check did not complete" (exit 6) | The dump check did not complete, so the archive is not proven restorable. The update stops |
| Backup exit 3 or 4 | The local archive is written and its dump passed the check, but the off-site copy (3) or the table snapshot (4) is missing. The update stops. `--accept-unverified-backup` goes on after exits 3, 4 and 6, and never overrides exit 5. For a very large database raise `RIVETIT_BACKUP_DUMP_CHECK_TIMEOUT` (seconds, default 1800) |
| "Refusing to update: .git is owned by ..." or "writable by group or others" | See the git folder fix under Before you start |
| "the update cannot fast-forward" | The server has commits the channel lacks, and the channel has others. Nothing was changed |
| "Switching now would install older code on a newer database" | A channel switch that would go backwards is refused on purpose |
| composer errors | The server cannot reach `github.com`, or `composer` is missing. The code was updated but the database steps did not run |
| A backup or drill timer fails with `[REFUSED]` | It still runs from the web folder. Repoint it (step 5) |

## Details

- The release channel (Production or Beta) is a setting in Administration, Maintenance, Update, card **Release channel**; see [Maintenance settings reference](../reference/10-operations-and-maintenance.md#release-channel). The server only moves forward along a branch.
- The database version in this release is 2.6.257, shown in the **Database** tile. Step numbers are 2.6.x. One run of `update_cli.php --update_db` applies all pending steps; older documentation that says one step per run is out of date. The installer repeats the command until it reports "already at the latest version".
- `update.sh` deliberately never uses `--force_update`. The in-app **FORCE Update App** discards files changed by hand on the server by resetting to the channel's branch.
- Every git command in the update runs with system and user git settings ignored, hooks and command-running options switched off, and only for the one checkout.
- Root-owned tooling: a root-owned copy of `deploy/` in `/usr/local/lib/rivetit/deploy` is what the timers and the update run. It records the web account name in `/usr/local/lib/rivetit/web-user` (run `sudo deploy/install-trusted-tooling.sh --repoint-units --web-user=www-data` once if backups refuse to run). Docker installs have no systemd units and are not affected.
- Existing hosts that predate the hardened Cron Manager helper need one step so the Maintenance, Scheduled jobs page can edit schedules: `sudo /usr/local/lib/rivetit/deploy/install-cron-manager.sh --domain=<site> --app-dir=<path>`, after refreshing the root-owned copy.
- Existing installs gain the dedicated Redis on `127.0.0.1:6380` at their next update.
- What the steps from 2.6.255 to 2.6.257 do (the update applies them on its own, in order, and each is safe to run again):
  - **2.6.255** needs RivetCore 1.0.0-rc.83, which the `composer install` step of the update fetches (`composer.json` asks for `^1.0.0-rc.83`, and `composer.lock` changes with it). It runs six RivetCore migrations: 0059 audit chain start, 0060 storage scan, 0061 reporting feed tokens, 0062 document templates, 0063 personal to-do items and 0064 vulnerability scanning. They only create tables and one guarded column, write no rows, and switch nothing on: every new feature stays off until you enable it. If the installed RivetCore is older, the step is skipped and the version does not advance, so it retries after composer has run.
  - **2.6.256** adds the two RivetDocs settings columns (Administration, Settings, RivetDocs). Until it runs, that page shows "Run the database update first".
  - **2.6.257** adds `task_owner_user_id` to the `tasks` table, which marks a task as a private personal to-do, and copies the items of the first to-do list across once (owner, due date, star as high priority, notes and done state). The old rows stay in place. See [Projects and tasks](../20-projects-and-tasks.md).

## Related guides

- [Install on a server (bare metal)](02-install-baremetal.md)
- [Install with Docker Compose](01-install-docker.md)
- [Server hardening and web routes](03-hardening-and-web-routes.md)
- [Keys and escrow](07-keys-and-escrow.md)
- [Backups, updates, jobs and server status](../93-backup-update-jobs-and-server.md)
- [Maintenance settings reference: release channel](../reference/10-operations-and-maintenance.md#release-channel)
- [Encryption keys and the vault](../concepts/05-encryption-keys-and-the-vault.md)
