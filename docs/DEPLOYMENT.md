# Deployment

This document is the narrative overview of how to get a RivetIT instance running, how to
choose between the two supported paths, and how backup/restore actually works end to end. It complements
two more detailed references rather than replacing them:

- [`deploy/README.md`](../deploy/README.md) — the full flag-by-flag reference for every script under
  `deploy/` (`full-restore-deploy.sh`, `install.sh`, `harden.sh`, `backup.sh`, `restore.sh`,
  `restore_admin_zip.sh`, `update.sh`).
- [`.env.example`](../.env.example) — every Docker Compose environment variable, with inline comments.

See [`ARCHITECTURE.md`](ARCHITECTURE.md) for how the codebase itself is organized, and
[`ISO27001-COMPLIANCE.md`](ISO27001-COMPLIANCE.md) for a control-by-control mapping of what this
deployment tooling covers from a security standpoint.

## 1. Two paths — which one do you want?

| | Docker Compose | Bare-metal (`deploy/install.sh`) |
|---|---|---|
| Best for | Trying it out, a lightweight self-hosted deployment, a homelab | A production instance you're running long-term |
| What it sets up | nginx + PHP-FPM + MariaDB + Redis in containers | nginx, PHP 8.5, MariaDB, Redis, TLS, and OS-level hardening directly on the box |
| TLS | None — put a reverse proxy in front | Built in (Let's Encrypt via certbot, or your own reverse proxy with `--proxy-mode`) |
| Hardening | None (a container has no fail2ban/ufw/unattended-upgrades equivalent) | `fail2ban`, `ufw`, PHP-FPM/MariaDB hardening drop-ins, unattended security upgrades |
| Update path | `git pull` + `docker compose up -d --build` | `deploy/update.sh` (pulls code, runs pending DB migrations) |
| Multi-company on one box | Not designed for it | Yes — re-run `install.sh` with a different `--domain`/`--db-name` |

If you're not sure, start with Docker Compose to evaluate the app, then move to `deploy/install.sh` for
anything you intend to keep running and trust with real data.

## 2. Docker Compose

```bash
git clone https://github.com/TheTractorHacker/RivetIT.git
cd RivetIT
cp .env.example .env
# edit DB_PASSWORD / DB_ROOT_PASSWORD, and DOCKER_UID / DOCKER_GID (run `id -u` / `id -g`)
docker compose up -d --build
```

Visit `http://localhost:8080/` (or whatever `APP_PORT` you set) — it redirects to the browser-based
`/setup/` wizard, the same one a manual/bare-metal install would use. Enter database host `db` and the
credentials from your `.env`.

**Architecture, briefly:** the `app` container runs nginx + PHP-FPM + a Redis instance (for live
ticket/chat updates) + a `cron/cron.php` loop, all under `supervisord`. Application code is **bind-mounted**
from your checkout (`.:/var/www/html`), not baked into the image — this keeps `config.php`, `uploads/`,
`backups/`, and `vendor/` on the host, persisting across `docker compose down` and image rebuilds, and
makes `git pull` the update path (matching `deploy/update.sh`'s model on bare metal, just without the
wrapper script). `DOCKER_UID`/`DOCKER_GID` in `.env` remap the container's `www-data` to your host user so
it can actually write into that bind-mounted checkout.

**Names.** The containers are `rivetit-web` and `rivetit-db` and the built image is tagged
`rivetit-web:local`. To run a second stack on the same host, set `RIVETIT_CONTAINER_PREFIX` in that stack's
`.env`; it prefixes both container names and the image tag, so the stacks neither collide nor overwrite each
other's image. The compose service keys (`app`, `db`) and the `itflow_db_data` volume keep the names they
had before the RivetIT rename, so an existing stack comes back up on its existing database. Upgrading such
a stack: `git checkout -- vendor/composer vendor/autoload.php` (see [Updating](#5-updating)), `git pull`, then `docker compose up -d --build`; Compose recreates both containers under the new
names and reattaches the same volume. `docker-compose.yml`'s own `DB_NAME`/`DB_USER` fallback (used only
when `.env` sets neither) stays `itflow` for the same reason — a stack that never set them explicitly really
does have a database named `itflow` inside that volume. `.env.example`'s suggested values for a **new**
install are `rivetit`; copy it to `.env` and set your own before the first `docker compose up`. **A host that already runs
two or more stacks** must give every stack but one its own `RIVETIT_CONTAINER_PREFIX` before that
`docker compose up`: before the rename Compose named containers per project, and now the second stack
would stop with "container name /rivetit-db is already in use". Use `docker compose exec app …` /
`docker compose exec db …` (service names) in your own scripts rather than container names.

**No TLS termination and no hardening** are built into the container — this is intentional, to keep the
image simple and portable. Put a real reverse proxy (Traefik, Caddy, nginx-proxy, a cloud load balancer)
in front for anything beyond local evaluation.

### Restoring a backup instead of a fresh install

If you already have a `deploy/backup.sh` backup (see [§4](#4-backup--disaster-recovery) below) and want
this container to come up with that data instead of an empty instance:

1. Drop the backup file and its passphrase file under `./restore/` (already bind-mounted read-only into
   the container at `/var/www/restore`).
2. Set `RESTORE_FROM` and `RESTORE_PASSPHRASE_FILE` in `.env` to their in-container paths.
3. `docker compose up -d --build`.

The entrypoint writes `config.php` and hands off to `deploy/restore.sh` automatically on first boot; a
container that already finished setup (fresh or restored) skips this and starts normally. If a restore
attempt fails partway (e.g. a permissions problem with the passphrase file), it's safe to fix the issue
and just restart the container — it retries rather than getting stuck, because it checks whether setup
actually *completed*, not merely whether `config.php` exists.

Once the restore succeeds, **delete the backup and passphrase from `./restore/`** and remove
`RESTORE_FROM`/`RESTORE_PASSPHRASE_FILE` from `.env`. `./restore/` sits inside the same checkout nginx
serves; `docker/nginx.conf` denies `/restore/` and every dotfile (including `.env`), but a decryption
passphrase shouldn't outlive the one restore it was needed for.

## 3. Bare-metal (`deploy/install.sh`)

```bash
git clone https://github.com/TheTractorHacker/RivetIT.git
cd RivetIT
sudo deploy/install.sh --domain=rivetit.example.com
```

Run it with `sudo` from a clone **you own** (as above). Because these scripts run as root, `install.sh`, `full-restore-deploy.sh` and the
first run of `harden.sh` first check the clone: it must be owned by root or by the account that ran `sudo` (`SUDO_UID`; a plain `su -` root
shell loses it), must not be owned by the web user, and nothing in `deploy/` or above it may be group- or world-writable or a symlink;
otherwise they refuse and say why. They then **print what they trust** (path, owner rule and a fingerprint of `deploy/`), copy `deploy/`
into the root-owned `/usr/local/lib/rivetit/deploy`, and **re-run themselves from that copy**, so everything after the first step runs from
the root-owned tooling. The clone is still the source of the application code (it is copied to the web root instead of cloning from GitHub).
`install.sh` also records the PHP-FPM account in `/usr/local/lib/rivetit/web-user` for the backup and restore tools. To add another company
from an installed web root (owned by the web user) run `sudo /usr/local/lib/rivetit/deploy/install.sh ...` instead (that clones from GitHub).

This provisions the whole box — packages, database, TLS/vhost, PHP-FPM/MariaDB hardening, `ufw`,
`fail2ban`, a cron entry — then runs the app's own first-run setup. See
[`deploy/README.md`](../deploy/README.md) for the full flag reference, worked examples (including adding
a second company's instance to a box that already runs one), and the hardening/backup/update tooling that
ships alongside it.

Don't already know which flags you want? Run `sudo deploy/full-restore-deploy.sh --domain=rivetit.example.com`
instead — it asks about restoring from a backup, the database name, an SSL certificate, and the extra
`harden.sh` pass below, then calls `install.sh` with the answers.

**Restoring onto a brand-new box** instead of a fresh company setup is a single extra pair of flags:

```bash
sudo deploy/install.sh --domain=rivetit.example.com \
    --restore-from=/path/to/backup-itflow-<timestamp>.tar.gz.enc \
    --restore-passphrase-file=/etc/itflow/backup-passphrase
```

This is the disaster-recovery path: box died, stand up a new one, get your data back. It skips every
company/localization/admin-user prompt — the restored data already has all of that — and provisions the
box exactly as a fresh install would otherwise. `--restore-from` also accepts an in-app
`itflow_<timestamp>_*.zip` here (`--restore-passphrase-file` is passed through when given) — see §4.1 below.

Old backups the restore scripts now refuse by default need an explicit pass-through flag on the same
`install.sh` (or `full-restore-deploy.sh`) command line: `--allow-unsigned` for an in-app zip made before backup
signing or by an install with an empty settings key, `--allow-unauthenticated` for a `backup.sh` archive from
before IT-DS-8, and `--settings-key-file=<path>` to supply the original `config_settings_enc_key` when no
`.settings-key` file sits next to the archive. Use the first two only after verifying where the file came from.

## RivetIT needs MariaDB

RivetIT needs **MariaDB 10.6 or newer**. MySQL (and Percona) do not work: the database updates use statements only MariaDB has, so an update would stop half way. `deploy/install.sh`, setup, the Update page, `deploy/update.sh` and `update_cli.php` refuse a MySQL server before anything changes. A MariaDB server is accepted whatever its version text says (a proxy, a custom version string); when it cannot be told, they warn and go on. CI installs and updates on MariaDB 10.6 and 11.

**Already running on MySQL?** Stay on the version you have until the database is moved. An outline, **not tested with a real installation** (only the tables of an empty RivetIT database were moved from MySQL 8.0 to MariaDB 10.11 this way), so keep the old server unchanged until you have checked the new one:

1. Stop the web server and cron on the RivetIT machine, so nothing writes. Make a backup, and keep the key file (`/etc/rivetit/keys.json`) and `config.php`.
2. Dump the database on the MySQL server: `mysqldump --single-transaction --routines --triggers <database> > rivetit.sql`.
3. MariaDB older than 11.4.5 does not know MySQL 8's default collation. Replace it in the dump: `sed 's/utf8mb4_0900_ai_ci/utf8mb4_unicode_ci/g' rivetit.sql > rivetit-mariadb.sql`. This also changes that text where it stands inside your own data.
4. Install MariaDB on a **new** server (installing it over MySQL replaces MySQL). Create the database (`CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci`) and an account with the rights `deploy/install.sh` grants (its `GRANT` lines), then load the dump: `mariadb <database> < rivetit-mariadb.sql`.
5. Point `config.php` at the new server, start the web server and cron, sign in, open a few records and a stored password, then run the update.

## PHP package source

Ubuntu 26.04 ships PHP 8.5 and Ubuntu fixes it: add no third-party source there. Ubuntu 24.04 ships PHP 8.3, which is too old, so PHP 8.5
comes from [packages.sury.org/php](https://packages.sury.org/php/); `deploy/install.sh` adds it there through the publisher's
keyring package, after checking that the package's key files hold only the signing key `15058500A0235D97F5D10063B188E2B695BD4743`.
That check is about the keys only: installing the package runs its scripts as root, so what you trust is HTTPS to packages.sury.org.
Its keyring package also adds its key system-wide (`/etc/apt/trusted.gpg.d/`), and the repository upgrades some system libraries (for
example libpcre2), so `apt upgrade` lists more than PHP.

Other systems (22.04, Debian and so on) are not tested. The installer goes on there only when PHP 8.5 and its extensions are already
installed or offered by the sources you configured; it adds no repository, and keeping PHP updated is your job.

**`ppa:ondrej/php` is frozen and gets no more PHP security updates.** Its packages moved to packages.sury.org. The installer, the Update page and `update_cli.php` say so on a server
that still has it; nothing is switched for you. On 24.04:

```bash
sudo apt update
sudo apt install debsuryorg-repository-php
sudo add-apt-repository --remove ppa:ondrej/php
sudo apt update
sudo apt upgrade      # read the list before you answer yes
sudo systemctl restart php8.5-fpm
```

On 26.04, if the PPA was added: `sudo add-apt-repository --remove ppa:ondrej/php && sudo apt update`. Packages already installed from the
PPA stay until Ubuntu's version is newer (`apt policy php8.5-fpm` shows which one is installed).

To add the source to a 24.04 server by hand (not needed after `deploy/install.sh`, or after the commands above). Paste it into a root
shell; it adds no source when the download or the key check fails, or when `php.sources` already exists:

```bash
apt-get update && apt-get install ca-certificates curl gpg
d=$(mktemp -d)
want=15058500A0235D97F5D10063B188E2B695BD4743
if [ -e /etc/apt/sources.list.d/php.sources ]; then
    echo "STOPPED: /etc/apt/sources.list.d/php.sources already exists; it was not changed. Look at it first."
elif curl -fsSL --proto '=https' --proto-redir '=https' -o "$d/keyring.deb" https://packages.sury.org/debsuryorg-archive-keyring.deb &&
     dpkg-deb -x "$d/keyring.deb" "$d/x" && [ -f "$d/x/usr/share/keyrings/debsuryorg-archive-keyring.gpg" ] &&
     ( find "$d/x/usr/share/keyrings" "$d/x/etc/apt/trusted.gpg.d" ! -type d 2>/dev/null | while read -r f; do
           [ ! -L "$f" ] && [ "$(gpg --homedir "$d" --show-keys --with-colons "$f" |
               awk -F: '$1 == "pub" { p = 1; next } p && $1 == "fpr" { print $10; p = 0 }')" = "$want" ] || exit 1
       done ) &&
     dpkg -i "$d/keyring.deb"; then
    printf 'Types: deb\nURIs: https://packages.sury.org/php/\nSuites: noble\nComponents: main\nSigned-By: /usr/share/keyrings/debsuryorg-archive-keyring.gpg\n' \
        > /etc/apt/sources.list.d/php.sources && echo "Source added."
else
    echo "STOPPED: the download, the key check or the package install failed; no source was added."
fi
rm -rf "$d"
apt-get update
```

## 4. Backup & disaster recovery

**Two independent backup systems exist. Knowing which one you're restoring matters — they use different
formats and different restore tools.**

### 4.1 In-app backup (quick snapshots)

Reachable from inside the app at **Settings → Backup**, this produces a plain (unencrypted) zip
containing `db.sql` + `uploads.zip` + `version.txt`. It runs two ways:

- On demand ("Download Backup" / "Save to Server").
- Automatically, once an hour, if enabled — and optionally pushed to S3-compatible remote storage (also
  configured under Settings → Backup).

**Restore it from the browser or the command line**: the `/setup` wizard has a "Restore from Backup" step
(reachable from the Welcome screen, or the `?restore` Utilities link) that accepts exactly this zip format;
`deploy/restore_admin_zip.sh` restores the same zip from an SSH session instead, with a master-key
fallback (`--admin-user`) for when the backup passphrase is lost — something the browser wizard has no
equivalent for at all (see [`deploy/README.md`](../deploy/README.md#restore_admin_zipsh)). Useful for
"undo my last change" or moving a quick snapshot between instances — the zip bytes themselves aren't
encrypted, so it's not on its own the tool for genuine disaster recovery; pair it with a backup passphrase
(Settings → Backup) if that matters for your threat model.

### 4.2 `deploy/backup.sh` (the actual DR mechanism)

Scheduled via a systemd timer, root-only, and **encrypted** — this is what the deployment tooling
considers the real disaster-recovery backup. It produces one file,
`backup-<database>-<timestamp>.tar.gz.enc`, containing the SQL dump, the full `uploads/` tree, and a
small `backup-manifest.json` (see below), all encrypted together with `openssl`. See
[`deploy/README.md`](../deploy/README.md#backupsh--systemd-timer) for setting up the passphrase file and
the scheduled timer.

**Restoring it** is `deploy/restore.sh` (a command-line tool, not the browser wizard — the `/setup`
`?restore` form does not accept this format):

```bash
sudo /usr/local/lib/rivetit/deploy/restore.sh --app-dir=/var/www/rivetit.example.com \
    --backup=/path/to/backup-itflow-<timestamp>.tar.gz.enc \
    --passphrase-file=/etc/itflow/backup-passphrase \
    --confirm-restore
```

`--confirm-restore` is mandatory — there is no interactive prompt to click through, since this replaces
every table in the target database and everything under `uploads/`. By default it takes a fresh safety
backup of the target's *current* state first and aborts before touching anything if that fails.

**Why the settings key matters:** `config_settings_enc_key` — the key that decrypts every stored SMTP/IMAP
password, RMM/UniFi API key, webhook secret, and the wrapped credential-vault master key — lives only in
`config.php`, which is deliberately never included in the backup itself. The key must also not travel in the same
file as the data it unlocks, so `backup.sh` writes it to a separate `backup-<db>-<timestamp>.settings-key` file
(mode 0600) next to the archive; the archive's `backup-manifest.json` holds only a fingerprint of it. Move that
file off the server. `restore.sh` finds the file next to the archive (or takes `--settings-key-file`), checks it
against the fingerprint and applies it to the new instance's `config.php` after import. Archives made before this
change still hold the key in their manifest and restore as before. The in-app zip refuses to build without a backup
passphrase (16+ characters) and keeps the key only inside its passphrase-encrypted manifest. Archives are now
encrypted with 600000 PBKDF2 iterations; `restore.sh` falls back to the old default for older archives.
Archives are also authenticated (HMAC, verified before anything is decrypted): an archive written before
that (IT-DS-8) is refused unless you pass `--allow-unauthenticated`, and an in-app zip whose signature is
missing or does not verify (older zips, or an install that had an empty settings key) is refused by
`restore_admin_zip.sh` unless you pass `--allow-unsigned`; both only after verifying where the file came from.

**Standing up a brand-new server from a backup** in one step: see [§3](#3-bare-metal-deployinstallsh)
above (`install.sh --restore-from`, which also accepts an in-app `.zip` — see §4.1) or
[§2](#restoring-a-backup-instead-of-a-fresh-install) (Docker's `RESTORE_FROM`, which for now only accepts
this encrypted format and calls `restore.sh` internally after provisioning).

**Testing a restore without touching a real instance**: point `--app-dir` at a disposable one — either a
throwaway `install.sh` run with `--skip-tls --skip-firewall --skip-fail2ban`, or just
`scripts/setup_cli.php --config-only` against a scratch database — then inspect it and throw it away.
`restore.sh` never creates an instance from nothing; the target must already have a `config.php`.

## 5. Updating

Updates need MariaDB: see [RivetIT needs MariaDB](#rivetit-needs-mariadb).

Use **Administration > Update**, `php scripts/update_cli.php --update` or `deploy/update.sh`. Each update needs a connection to
github.com. If the package step cannot finish, the site says so and the Update page has a **Finish the update** button (on the
command line, run `update_cli.php --update` again).

The packages are prepared in `vendor-next/` and replace `vendor/` only when complete, so keep free disk space for a second copy of
`vendor/`. A server that shows only "RivetIT is being updated" has incomplete packages: run `php scripts/update_cli.php --update`
in the install folder, as the user that owns the files.

**A plain `git pull` can refuse** with "Your local changes to vendor/composer/... would be overwritten": composer rewrites those
files on every server. Restore them first, then install the packages again:

```bash
git checkout -- vendor/composer vendor/autoload.php
git pull --ff-only
composer install --no-dev
```

- **Docker Compose:** the two `git` lines above, then `docker compose up -d --build` (the container installs the packages when it starts).
- **Bare-metal:** `sudo /usr/local/lib/rivetit/deploy/update.sh` — pulls code and runs any pending database migrations. Always
  take a fresh backup (or confirm the scheduled timer ran recently) before updating a production
  instance.

## Running the server tools as root

The app folder belongs to the web server account, so nothing in it is started as root. Use one of two forms:

1. **The root-owned copy**, `/usr/local/lib/rivetit/deploy/` (backup, restore, update, hardening, web routes, build host).
2. **A fresh download made by root in a folder only root can write**, to install or replace that copy. In a root shell:

```bash
d=$(mktemp -d /root/rivetit.XXXXXX) && git clone -q https://github.com/TheTractorHacker/RivetIT.git "$d" && git -C "$d" checkout -q <commit id from the release page>
bash "$d"/deploy/install-trusted-tooling.sh --web-user=www-data --app-dir=<app> --repoint-units
systemctl daemon-reload
rm -rf "${d:?}"   # delete the download when you are done
```

`deploy/install.sh` on a new server is run from your own private clone, as described under Bare-metal.

## Required host step after updating (root-owned deploy tooling)

The privileged scripts (`backup.sh`, `restore_drill.sh`, `restore.sh`, `restore_admin_zip.sh`) refuse to run as root from a folder the web
user can write, and fail loudly (non-zero exit, `rivetit-deploy` syslog entry, `[REFUSED]` line in their log, a FAILED backup run in
Administration > Backup). After updating, on bare metal run once, in the root shell from the section above:

```bash
bash "$d"/deploy/install-trusted-tooling.sh --repoint-units
systemctl daemon-reload
```

`deploy/update.sh` does this for you when it finds units still pointing into the app folder; the in-app Update App page cannot (it runs as
the web user). Docker installs have no systemd units and are not affected. See `deploy/README.md`.

> **HOST STEP (web user and git protection, IT-DS-twin-RR1/RR2).** Root tooling no longer guesses the web account: run
> `bash "$d"/deploy/install-trusted-tooling.sh --repoint-units --web-user=www-data` (the account PHP-FPM runs as) once. It records the name in the
> root-owned `/usr/local/lib/rivetit/web-user` and **refuses a sudo-capable account** (member of sudo/admin/wheel, or `ALL` in sudoers);
> without the record, backup, restore and the drill refuse to run application code. Separately, **Update App and `update.sh` refuse to run
> git unless `.git` and `.git/config` are owned by the update user and not group/other-writable**, and name no command-running key
> (`core.sshCommand`, `remote.*.uploadpack`, `filter.*.smudge`, `include.path`, `credential.helper`, ...). There is no override. Do not change its
> owner or permissions by hand: see "When an update refuses the .git folder" in docs/DEPLOYMENT.md. On mw-itflow the `.git` is `www-data:sysadmin` group-writable, so
> **Update App will be refused there until the host layout is changed** (by the RivetCore / host owner); that is intended.
> **HOST STEP after updating to the hardened Cron Manager helper (IT-DS-cronmgr).** The helper now accepts only an exact
> `--check|--set INSTANCE FILE LINE HASH "SCHEDULE"` call, validates every argument itself, and the sudoers rule has no argument list. It also
> needs the installation name in `/etc/rivetit/cron-manager-<site>.json`. Until the step below is run on each existing host, the Cron page
> refuses schedule edits (the old registration lacks the name) and the old wildcard sudoers rule stays in place. This applies only the Cron
> Manager (no nginx, TLS, firewall or database work); it is idempotent and refuses to run from a web-writable tree:
>
> ```bash
> bash "$d"/deploy/install-trusted-tooling.sh        # refresh the root-owned copy of deploy/ first (from a clone you own and reviewed; update.sh only refreshes it with `--trust-commit`)
> sudo /usr/local/lib/rivetit/deploy/install-cron-manager.sh --domain=<site> --app-dir=<path>
> ```
> 
> `<site>` is the domain the instance was installed with and `<path>` its application directory; both are required.

## When an update refuses the .git folder

Update App and `update.sh` stop when another account could write `.git`. It may then hold planted settings that run when git is used, so
there is one answer, also for code files that another account changed or could have replaced with a link:

1. Do not run git there, and do not change owners or permissions.
2. Make a backup (Administration > Backup).
3. Set up a fresh installation from the official address and restore the backup there ([RECOVER_A_LOST_SERVER.md](RECOVER_A_LOST_SERVER.md)).
4. Check the restored uploads for files you do not recognise, above all anything that is a script.

If `.git` is protected but **Update App cannot write to it or to the app files**, do not open them up to more accounts. Update from the
command line instead: `sudo /usr/local/lib/rivetit/deploy/update.sh --app-dir=<app folder>`.

Run root commands only from `/usr/local/lib/rivetit` or from a fresh download in a folder only root can write to, never from the web folder.
