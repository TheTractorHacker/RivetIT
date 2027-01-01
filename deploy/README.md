# deploy/ — RivetIT deployment tooling

Scripts to stand up, harden, back up, and update a **standalone** RivetIT instance on a
fresh (or already-running) Ubuntu/Debian box. This is **not** a multi-tenant installer — every company
gets its own app directory, its own database, its own database user, and its own nginx vhost. Running
these scripts a second time with a different `--domain` adds a second, fully independent company's
instance alongside the first, on the same box.

| Script | What it's for |
|---|---|
| `full-restore-deploy.sh` | Interactive front-end for `install.sh` (and optionally `harden.sh`) — asks restore-vs-fresh, database name, and SSL certificate questions, then hands off with the answers as flags. The easiest way to run either script without already knowing their flags. |
| `install.sh` | Stand up a brand-new instance end to end: packages, code, database, TLS/vhost, hardening, firewall, cron, and the app's own first-run setup. |
| `harden.sh` | A standalone, idempotent, re-runnable hardening pass — the fuller superset of what `install.sh` applies inline during a fresh install. |
| `backup.sh` (+ systemd timer) | Encrypted, scheduled backups of the database and `uploads/`. |
| `restore_drill.sh` | Root-side restore drill for the encrypted archives: checks the `.sha256`, decrypts to a private directory, restores into a scratch `drill_*` database with the scoped drill account, verifies and drops it. Setup, off-site copies (`etc/offsite.conf.example`) and the full recovery order: [`docs/RECOVERY_RUNBOOK.md`](../docs/RECOVERY_RUNBOOK.md). |
| `restore.sh` | Restore a `backup.sh` archive (`backup-*.tar.gz.enc`) into an instance — standalone, or via `install.sh --restore-from` to stand up a brand-new box straight from a backup. |
| `restore_admin_zip.sh` | Restore the *other* backup format — the admin-panel zip from Settings → Backup / the cron auto-backup — with a master-key fallback (`--admin-user`) for when the backup passphrase is lost. |
| `setup-build-host.sh` | Optional "RMM Agent Builder": installs Docker, the locked-down `rivetit-build` user and the pinned build-host script/timer so this server can build the Windows agent from Agent updates. Idempotent; `--check`, `--uninstall`. `install.sh --with-build-host` runs it. See `docs/ENDPOINT_AGENT.md` section 24. |
| `update.sh` | Pull application updates and run any pending database migrations. |
| `lib/common.sh` | Shared helpers (logging, `gen_secret`, OS detection, service checks, manifest reading) — sourced by every script above, never run directly. |
| `lib/admin_auth_check.php` | PHP shim `restore_admin_zip.sh` shells out to for `--admin-user` mode — real `password_verify()`/role checks against the target's own database, not reimplemented in bash. |
| `lib/safe_zip_extract.php` | PHP shim `restore_admin_zip.sh` shells out to for extracting the admin-panel zip (boundary/symlink-checked via the app's own `safeExtractZip()`), not reimplemented in bash. |
| `templates/` | The actual config content applied by `install.sh`/`harden.sh` — nginx vhost, PHP-FPM hardening ini, MariaDB hardening cnf, fail2ban jail. Read these if you want to see exactly what gets changed on your box before running anything. |

All scripts must be run as **root** (`sudo`) — they touch `/etc`, install packages, and manage
services. All of them log what they're about to do before doing anything invasive (a service restart,
`ufw enable`, a destructive file write), and none of them will disable SSH access as a side effect.

**Names that still say `itflow`.** RivetIT was called ITFlow Internal IT before, and the names these
scripts give to things on the server were kept so that existing boxes keep working and re-runs find what
earlier runs installed: some log files (`/var/log/itflow-*.log`), legacy cron files,
the systemd units (`itflow-backup.service` / `.timer`), the passphrase file (`/etc/itflow/backup-passphrase`),
the fail2ban jail and filter (`itflow-auth`), the nginx rate-limit zone (`itflow_login`,
`/etc/nginx/conf.d/itflow-rate-limit.conf`) and the PHP-FPM / MariaDB / unattended-upgrades drop-ins
(`99-itflow-hardening.*`, `51-itflow-unattended-upgrades`) — and, following the same convention,
`restore_admin_zip.sh`'s own log file (`/var/log/itflow-restore-admin-zip.log`). The text of the files `harden.sh` and
`install.sh` compare byte for byte before writing (the hardening templates and the inline fail2ban
filter, rate-limit and unattended-upgrades files) is unchanged too, so a re-run does not restart
PHP-FPM, MariaDB or fail2ban just for a renamed comment. See [`../REBRANDING.md`](../REBRANDING.md).

---

## full-restore-deploy.sh

```
sudo deploy/full-restore-deploy.sh [any install.sh flag]
sudo deploy/full-restore-deploy.sh --help
```

The interactive way to run `install.sh` (below) without already knowing which flags you need. It
asks about whichever of the following wasn't already given on the command line, then hands off to
`install.sh` with the resolved flags — every other `install.sh` flag or prompt (`--domain`,
`--app-dir`, `--admin-*`, `--company-*`, `--skip-*`, ...) is passed straight through and behaves
exactly as it does when you call `install.sh` directly:

1. **Restore vs. fresh** — restore an existing backup onto this box instead of setting up a
   brand-new company: either the app's own `itflow_<timestamp>_*.zip` (Settings > Backup — see
   `restore_admin_zip.sh` below) or an encrypted `backup.sh` archive (see `restore.sh`
   below), auto-detected by the file extension you give. Answering yes prompts for the backup file;
   a `.tar.gz.enc` always then asks for its passphrase file, a `.zip` only asks whether one was set
   for that specific backup — fills in `--restore-from`/`--restore-passphrase-file`.
2. **Database name** — pick one, or leave it blank to auto-generate one from the domain
   (`--db-name`).
3. **SSL certificate** — a real Let's Encrypt certificate now (prompts for `--email`), a self-signed
   one behind your own reverse proxy (`--proxy-mode`), or a self-signed placeholder to replace with
   real TLS later (`--skip-tls`).
4. **Extra hardening** — also run `harden.sh` (below) once `install.sh` finishes. This is this
   script's own `--harden`/`--skip-harden` flag, not an `install.sh` flag.

```bash
sudo deploy/full-restore-deploy.sh --domain=rivetit.example.com
# Prompts for restore-vs-fresh, database name, SSL certificate, and extra hardening;
# everything else (admin user, company details, ...) is prompted for by install.sh itself,
# exactly as it would be if you ran install.sh directly.
```

`--non-interactive` skips every question here too and passes your flags straight to `install.sh`,
exactly as if you'd run `install.sh` directly — `harden.sh` then only runs if you also pass
`--harden` explicitly (the safer default for scripted/automated runs).

---

## install.sh

```
sudo deploy/install.sh --domain=<fqdn> [options]
sudo deploy/install.sh --help
```

### What it does, in order

1. **Packages** — asks first ("Install dependencies? [Y/n]"; answer no, or pass `--skip-dependencies`,
   to skip this step entirely if you already have them set up the way you want), then installs nginx,
   MariaDB, Redis (a dedicated `rivetit-redis` instance on `127.0.0.1:6380`, see `docs/REDIS.md`), cron, PHP 8.5 (Ubuntu 26.04 from its own repos; 24.04 from [packages.sury.org](../docs/DEPLOYMENT.md#php-package-source)),
   certbot, ufw, fail2ban, git, composer, and friends. Anything already installed (e.g. because another
   instance is already running on this box) is left alone.
   Before anything is added, the server is checked: the installer stops if MySQL is on it, or if a package step
   would remove a package. An installed MariaDB keeps its version.
2. **Application code** — if run from inside an existing checkout of this repo, that checkout is copied
   into the new instance's app directory (so a second company doesn't need its own GitHub network
   access); otherwise it's cloned fresh from GitHub. `composer install --no-dev` runs if `composer.json`
   is present.
3. **Uploads/backups directories + permissions** — creates every `uploads/*` subdirectory with its
   directory-listing-denial placeholder, then sets the whole app directory to `www-data:www-data`,
   `750` directories / `640` files, widening only `uploads/` and `backups/` back to writable.
4. **Database** — generates a random 32-character password (`gen_secret`), creates a MariaDB database
   and a same-named user bound to `localhost` only, with exactly the grants the app needs
   (`SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, DROP, REFERENCES, LOCK TABLES, CREATE
   TEMPORARY TABLES` on that one database — nothing global, no `SUPER`/`FILE`/`GRANT OPTION`).
5. **Certificate + nginx vhost** — bootstraps a self-signed certificate (needed before `nginx -t` will
   accept a config referencing it), installs the shared routes file
   (`templates/rivetit-locations.conf` -> `/etc/nginx/snippets/rivetit-locations.conf`), renders
   `templates/nginx-vhost.conf.template` (the per-site part) for your domain, and
   either runs certbot (direct-TLS mode) or leaves the self-signed cert in place long-term (`--proxy-mode`
   or `--skip-tls`).
6. **PHP-FPM + MariaDB hardening** — applies `templates/php-hardening.ini` and
   `templates/mariadb-hardening.cnf` (see `harden.sh` below for what's in them), validating each with a
   config test before restarting the service, and rolling back automatically if the test fails.
7. **Firewall + fail2ban** — allows SSH (auto-detected port) and HTTP/HTTPS through `ufw` *before*
   enabling it, then installs the `sshd` and `itflow-auth` fail2ban jails.
8. **Cron** — installs and starts the cron service, creates writable per-instance logs, and installs
   `/etc/cron.d/rivetit-<domain>` with the main dispatcher plus standalone mail, backup,
   metrics, Outlook, domain/certificate, and training jobs. Each standalone script checks its
   feature setting; the backup runner defers to the main dispatcher when it is enabled. A prior
   `/etc/cron.d/itflow-<domain>` for the same app is backed up and removed to avoid duplicate runs.
   The main job is inert until an admin turns on **Enable Cron** in Settings. The installer also registers
   a root-owned schedule helper so administrators can edit this installation's job schedules in
   **Maintenance → Cron** without granting the web process general write access to `/etc/cron.d`.
   Re-running the installer preserves an existing schedule. For an existing installation with
   other cron jobs but no main job, it leaves the main job absent to avoid duplicate work.
9. **Application setup** — runs `scripts/setup_cli.php` as `www-data` to write `config.php`, import
   `db.sql`, and create the first admin user. Skipped automatically if `config.php` already exists
   (re-running `install.sh` against an already-set-up instance is safe).

### Key flags

Full reference: `sudo deploy/install.sh --help`. The ones worth knowing up front:

- `--domain=<fqdn>` — **required.** Public hostname for this instance.
- `--proxy-mode` — this box sits behind an *external* reverse proxy that already terminates public TLS
  (a common production pattern). Skips certbot, serves a self-signed
  backend cert on `:8443`, and keeps nginx's own redirects relative so the internal hostname/port never
  leaks to an end user.
- `--skip-tls` — no public DNS yet / TLS will be configured later by hand. Serves self-signed directly.
- `--local-proxies=<N>` / `--cloudflare=<yes|no>` — what sits in front of the app, so the real client
  address is recorded instead of a proxy's. `N` is the number of reverse proxies on your side (0-10,
  not counting Cloudflare); default 1 with `--proxy-mode`, else 0. Asked interactively when omitted,
  defaulted with `--non-interactive`. Saved to the app's settings (`scripts/set_network_cli.php`) and
  editable later under Admin > Security > Network path, which also shows a self-check of the address
  the app sees. After the app is set up the installer also runs `scripts/update_cli.php --update_db`
  until the schema is current (db.sql is an older snapshot).
- `--proxy-cidr=<list>` (with `--proxy-mode`; `harden.sh --proxy-cidr <list>`) — address(es) or CIDR range(s) of the
  reverse proxy(ies) that connect to this box, e.g. `10.0.0.5` or `10.0.0.0/24`. Written into the vhost as nginx
  `set_real_ip_from` + `real_ip_header X-Forwarded-For` + `real_ip_recursive on`, so the login rate limit (5 POSTs a
  minute per client, GETs are never counted) and fail2ban see the real client instead of the proxy. Without it, or
  with `--local-proxies=0`, no real_ip rules are written (X-Forwarded-For is never trusted from an unknown source) and
  the limit is one bucket for everybody. `0.0.0.0/0` and IPv4 prefixes shorter than /8 are refused. An existing
  `itflow-rate-limit.conf` written by an earlier installer is upgraded in place; a hand-edited one is left alone.
- `--skip-dependencies` — don't install nginx, PHP, MariaDB, Redis or cron, and don't ask about it
  either. Use this when they're already provisioned the way you want (a different PHP build, a managed
  database, etc.) and you only want install.sh's other steps (app code, vhost, TLS, hardening, cron,
  first-run setup). Without this flag, an interactive run always asks first; `--non-interactive` installs
  them by default unless this flag is also given.
- `--non-interactive` — fail instead of prompting for anything missing (see `--help` for the full list of
  flags it then requires).
- `--admin-password=...` — **avoid this flag on an interactive terminal.** `install.sh` forwards it to
  `setup_cli.php` via the `RIVETIT_ADMIN_PASSWORD` environment variable (it also sets the deprecated
  `ITFLOW_ADMIN_PASSWORD`, which `setup_cli.php` still honours), never on `setup_cli.php`'s own
  argv, so it's not visible to other users on the box via `ps`. It IS visible on *this* script's own
  command line and shell history, though — leave it out and answer `setup_cli.php`'s interactive prompt
  instead whenever you have a terminal in front of you, which touches neither.
- `--restore-from=<path>` — restore onto this new box instead of a fresh company setup; every
  company/localization/admin-user flag above is ignored when this is given. Accepts either an
  in-app `itflow_<timestamp>_*.zip` (see `restore_admin_zip.sh` below — `--restore-passphrase-file`
  only needed if that specific backup had one set) or an encrypted `backup.sh` archive (see
  `restore.sh` below, which always needs `--restore-passphrase-file=<path>`) — picked by the file
  extension you give.
- `--allow-unsigned` (`.zip` only), `--settings-key-file=<path>` and `--allow-unauthenticated`
  (`backup-*.tar.gz.enc` only) — passed straight through to `restore_admin_zip.sh` / `restore.sh`
  for backups those scripts now refuse by default: an in-app zip made before backup signing (or by an
  install whose settings key was empty) needs `--allow-unsigned`; a `backup.sh` archive from before
  IT-DS-8 (unauthenticated format) needs `--allow-unauthenticated`; `--settings-key-file` names the file
  holding the original `config_settings_enc_key` when no `.settings-key` sidecar sits next to the archive.
  Use the unsafe two only after verifying where the file came from. `full-restore-deploy.sh` forwards
  all three unchanged. Giving one with the wrong backup format, or without `--restore-from`, is refused.

### Worked example 1 — fresh dedicated box

```bash
sudo deploy/install.sh \
  --domain=rivetit.example.com \
  --email=admin@example.com \
  --company-name="Example Co" --country="United States" \
  --locale=en_US --timezone=America/New_York --currency=USD
# (admin name/email/password prompted interactively)
```

This installs everything from scratch, gets a real Let's Encrypt certificate for
`rivetit.example.com`, and finishes with a working instance at `https://rivetit.example.com/`.

### Worked example 2 — adding a second company to a box that already runs one instance

```bash
sudo deploy/install.sh \
  --domain=rivetit2.example.com \
  --db-name=itflow2 \
  --email=admin@example.com \
  --company-name="Second Co" --country="United States" \
  --locale=en_US --timezone=America/New_York --currency=USD
```

Nginx, PHP-FPM, and MariaDB are already installed and running from the first instance — `install.sh`
detects that and skips reinstalling them. It provisions a brand-new app directory
(`/var/www/rivetit2.example.com` by default), a brand-new database/user, and a second nginx vhost,
side by side with the first. The shared `ufw`/`fail2ban` state and the shared nginx rate-limit zone
(`/etc/nginx/conf.d/itflow-rate-limit.conf`) are reused, not duplicated.

---

## harden.sh

```
sudo /usr/local/lib/rivetit/deploy/harden.sh                    # box-wide hardening only
sudo /usr/local/lib/rivetit/deploy/harden.sh --dry-run          # preview every action, change nothing
sudo /usr/local/lib/rivetit/deploy/harden.sh --domain rivetit.example.com --app-root /var/www/rivetit.example.com \
    --ssl-cert /etc/ssl/certs/rivetit.example.com.crt \
    --ssl-cert-key /etc/ssl/private/rivetit.example.com.key
                                          # also (re)render that vhost hardened
```

### What it applies

1. PHP-FPM hardening (`templates/php-hardening.ini`) — validated with a config test, service reloaded
   only on success, rolled back automatically otherwise.
2. MariaDB hardening (`templates/mariadb-hardening.cnf`) — same validate-then-restart-then-rollback
   pattern.
3. A **mysql_secure_installation-equivalent cleanup** — removes anonymous MySQL users and the `test`
   database via direct, idempotent SQL (skipped, with a warning, if MariaDB's root account isn't using
   the default `unix_socket` auth this expects).
4. fail2ban (`templates/jail-itflow.local` + its `filter.d` companion).
5. `ufw` — auto-detects every port `sshd` actually listens on (main config *and* any
   `sshd_config.d/*.conf` drop-in) and allows all of them, plus 80/443 (and 8443 in `--proxy-mode`),
   *before* enabling the firewall.
6. **unattended-upgrades**, restricted to `-security` origin packages only, with automatic reboot
   explicitly disabled (a live app rebooting itself unattended is its own outage).
7. nginx — the shared rate-limit zone unconditionally, plus (only if `--domain`/`--app-root`/`--ssl-cert`/
   `--ssl-cert-key` are given) a re-rendered vhost for that domain.

Every step is check-before-act and skips (not re-does) anything already in place, so this is safe to run
repeatedly — including against a box that already has one or more *other* RivetIT instances hardened by
an earlier run.

### Standalone vs. letting install.sh call it

**In this version, `install.sh` does not invoke `harden.sh`.** It applies its own inline copy of the
PHP-FPM/MariaDB hardening (steps 1–2 above, from the exact same template files), plus its own firewall
and fail2ban setup (steps 4–5) as part of a fresh install. What `install.sh` does **not** do on its own
is the mysql_secure_installation-equivalent cleanup (step 3) or unattended-upgrades (step 6).

Practical recommendation: **run `deploy/harden.sh` once, standalone, after `deploy/install.sh`
completes.** Because `harden.sh`'s file-deploy step compares content before writing anything, it will
find the PHP-FPM/MariaDB/fail2ban config `install.sh` already applied unchanged and skip re-writing it —
you'll only actually pick up the two extra steps `install.sh` doesn't do itself:

```bash
sudo deploy/install.sh --domain=rivetit.example.com ...
sudo /usr/local/lib/rivetit/deploy/harden.sh
```

`harden.sh` is also the right tool, entirely on its own, for a company that already has
RivetIT (or its predecessor, ITFlow Internal IT) running from a manual or older setup and just wants
to retrofit this hardening onto it — it installs the hardening tools themselves (fail2ban, ufw, unattended-upgrades) if they're missing,
since a retrofit target may well not have them yet. Always preview first with `--dry-run` on a box you
didn't just build with `install.sh`, so you know exactly what's about to change before it does.

Selective skips are available for every section (`--skip-php`, `--skip-mariadb`,
`--skip-mysql-secure`, `--skip-fail2ban`, `--skip-ufw`, `--skip-unattended-upgrades`, `--skip-nginx`) —
see `--help` for the full list.

---

## Uploads on another disk

`uploads/` must be a real folder, not a link: `restore.sh` and `restore_admin_zip.sh` refuse a linked one, and `backup.sh` leaves its files out
and reports the backup as failed. A linked `backups/` folder is refused: no backup is made. To keep the files on another disk, mount a folder of that disk at `uploads/` with a bind mount. As root, for an
app in `/var/www/rivetit.example.com` and the new disk at `/mnt/data`:

```bash
app=/var/www/rivetit.example.com
mkdir -p /mnt/data/rivetit-uploads
cp -a "$app/uploads/." /mnt/data/rivetit-uploads/     # skip if the files are already there (uploads is a link to this folder)
if [ -L "$app/uploads" ]; then rm "$app/uploads"; else mv "$app/uploads" /root/rivetit-uploads.old; fi   # not inside the web folder
mkdir "$app/uploads"
echo "/mnt/data/rivetit-uploads $app/uploads none bind 0 0" >> /etc/fstab
mount "$app/uploads"
chown -R www-data:www-data "$app/uploads"
```

Check that the files are there and the app opens them, then delete `/root/rivetit-uploads.old`.

## When uploads cannot be replaced

A restore removes what is in `uploads/` and copies the backup's files, as the web server account. It stops before anything changes when a
**folder** inside `uploads/` belongs to another account, a file or folder there cannot be read by the web server account, or something is marked
immutable or append-only. Give an unreadable one back to the web server account, or put the whole folder aside and create a new one (as root; keep the old one outside the web folder):

```bash
app=/var/www/rivetit.example.com
mv "$app/uploads" /root/rivetit-uploads.old
install -d -o www-data -g www-data -m 770 "$app/uploads"
```

Run the restore again, then delete `/root/rivetit-uploads.old` once you have what you need from it. With a bind mount, move the folder on the
other disk aside instead and create a new one in its place, then mount it again.

## backup.sh + systemd timer

Scheduled, encrypted backups of the database and `uploads/`, run automatically via a companion systemd
timer rather than depending on someone remembering to run a script by hand.

### Setting up the passphrase file

Backups are encrypted with a passphrase that lives **only** in a root-only file on the server,
`/etc/itflow/backup-passphrase` — never on argv, never in the systemd unit itself:

```bash
sudo mkdir -p /etc/itflow
sudo bash -c 'openssl rand -base64 48 > /etc/itflow/backup-passphrase'
sudo chmod 600 /etc/itflow/backup-passphrase
sudo chown root:root /etc/itflow/backup-passphrase
```

**Immediately copy that passphrase somewhere other than this server** — a password manager, a printed
copy in a safe, a secrets vault, anything off-box. An encrypted backup whose only decryption passphrase
lives on the same disk as the backup provides no real protection if that disk is what's lost, stolen, or
ransomwared — you'd be encrypting a backup against a threat model where the key is guaranteed to be
right next to it.

### Archive key derivation and the settings-key file

`backup.sh` writes **authenticated** archives (IT-DS-8): AES-256-CBC encrypt-then-MAC, with an HMAC-SHA256 over the whole
ciphertext (`deploy/lib/backup_ae.php`; format magic `RIVETIT-BACKUP-AE2`). The encryption and MAC keys are derived separately from
the passphrase (PBKDF2, 600000 iterations, then HKDF). `restore.sh` and `restore_drill.sh` verify the tag in constant time **before**
decrypting or extracting anything, so a tampered, truncated or wrong-passphrase archive is refused. Archives made by earlier versions
(unauthenticated `openssl enc` CBC) are refused unless you pass `--allow-unauthenticated`, which prints a loud warning; take a fresh
backup after restoring one.

The archive **no longer contains `config_settings_enc_key`**. That key unlocks every stored SMTP/IMAP password,
RMM/webhook secret and the wrapped credential-vault master key in the dump, so it must not sit in the same file as
the data it unlocks. Each run now writes it to a separate file next to the archive:

```
backup-<db>-<timestamp>.tar.gz.enc          the encrypted archive (database + uploads + manifest with a key fingerprint)
backup-<db>-<timestamp>.settings-key        the settings key, mode 0600 root:root, one line plus # comments
```

Copy the `.settings-key` file **off the server**, and keep it apart from both the archive and the passphrase: the dump,
the settings key and the passphrase should never share one file or one disk copy. Delete the server's copy once it is
stored elsewhere (old key files are pruned with their archives by `--retention-days`).

To restore, `restore.sh` uses `<archive>.settings-key` automatically when it sits next to `--backup`, or you name
it with `--settings-key-file=<path>`. The key is checked against the fingerprint stored in the archive's manifest and
the restore stops if they differ. An archive written before this change still carries the key in its manifest and
restores exactly as before.

### Enabling the scheduled timer

```bash
sudo systemctl enable --now itflow-backup.timer
sudo systemctl list-timers itflow-backup.timer     # confirm the next scheduled run
```

Run `deploy/backup.sh` once by hand first (`sudo /usr/local/lib/rivetit/deploy/backup.sh`) to confirm it succeeds and to see
where it writes output, before trusting the timer to run it unattended.

One app-specific wrinkle worth knowing: credential vault data in the database is encrypted with each
user's own zero-knowledge key, derived from their password — not a separate recoverable secret bundled
into the SQL dump. As long as the admin account's password is unchanged after a restore, vault data
decrypts normally; there is also an in-app "retrieve master key" option (Settings → Backup, admin only)
for the rare case a full DR situation needs it. A restore that changes the admin password will need that
step.

The application also has its own independent backup feature reachable from inside the
app (Settings → Backup → "Download Backup" / "Save to Server", `admin/backup.php`) that produces the same
kind of database-dump-plus-uploads-zip — useful before a risky change. **It refuses to build a backup until a
backup passphrase of at least 16 characters is saved** (Admin → Backup → Backup encryption passphrase); the zip's
`backup-manifest.json.enc` is encrypted with that passphrase and is the only place the settings key is written.
The `db.sql` and `uploads.zip` inside the zip are not themselves encrypted and the in-app schedule is
cron-driven, so it does not replace `deploy/backup.sh` + the systemd timer for actual disaster-recovery
purposes. It has its own restore paths too — from the browser, the `/setup` wizard's
"Restore from Backup" option (reachable from the Welcome screen, or the `?restore` Utilities link) accepts
a zip from that feature; from the command line, `restore_admin_zip.sh` (below) does the same thing with a
required safety backup, `--admin-user`/`--passphrase-file` master-key recovery, and unattended/cron
support the browser wizard doesn't have. Neither accepts a `deploy/backup.sh` archive — that's handled by
`restore.sh` below instead.

**Which database a restore may overwrite.** `restore.sh`, `restore_admin_zip.sh` and the setup wizard's restore check the database
`config.php` names before they change anything: it must be empty or marked as this installation's own (setup, updates and restores record
that mark as a database comment). Otherwise they ask you to type its name, or take `--confirm-database=<name>`. The server's own
databases are never accepted. Setup writes only into an empty database. A server without database comments (MySQL) asks each time, and
so does a database that also holds tables of something else (they are named; it is never marked).

The mark is a safeguard against mistakes, not a security boundary: whoever holds the app's database account (the web user) can set it.

The mark cannot tell a copy from the original: a copied server (same `config.php`, so the same installation id and database name) that
still points at the original's database passes without a question. The restore prints the database name and host before it starts:
check them. The RMM PostgreSQL database is not checked in this way.

## restore.sh

The counterpart `backup.sh` didn't have until now: decrypts a `backup-*.tar.gz.enc` archive and restores
it into an already-installed instance (run `install.sh` first on a fresh box — or pass `install.sh`
`--restore-from`/`--restore-passphrase-file` to do both in one step, see below).

```bash
sudo /usr/local/lib/rivetit/deploy/restore.sh --app-dir=/var/www/rivetit.example.com \
    --backup=/path/to/backup-itflow-20260101T000000Z.tar.gz.enc \
    --passphrase-file=/etc/itflow/backup-passphrase \
    --confirm-restore
```

`--confirm-restore` is mandatory and has no interactive y/n prompt to click through — this REPLACES every
table in the target database and everything under `--app-dir/uploads`. By default it takes a fresh safety
backup of the target's *current* state first (via `backup.sh` itself) and aborts before touching anything
if that fails; pass `--no-pre-restore-backup-confirmed` only when the target has nothing worth keeping
(e.g. it was just created and never used).

If the archive's manifest holds the key (archives from before the key file existed) or you supply the key
file (see above), `restore.sh` also applies the `settings_enc_key` to the target's `config.php` after import — without this, SMTP/IMAP
passwords, RMM/UniFi API keys, webhook secrets, and the wrapped credential-vault master key would decrypt
to garbage under a *different* instance's own randomly-generated key. A pre-existing backup taken before
this shipped has no manifest; `restore.sh` warns loudly and leaves those secrets for you to re-enter by
hand instead of silently producing an instance with broken integrations.

Archives written before IT-DS-8 are in the old unauthenticated format and are refused unless you pass
`--allow-unauthenticated` (a warning is printed; only for archives whose origin you have verified).

**Standing up a brand-new server straight from a backup** (the disaster-recovery scenario this exists
for): `install.sh` accepts the same restore in one step instead of its normal fresh-company setup:

```bash
sudo deploy/install.sh --domain=rivetit.example.com \
    --restore-from=/path/to/backup-itflow-20260101T000000Z.tar.gz.enc \
    --restore-passphrase-file=/etc/itflow/backup-passphrase
```

This skips every company/localization/admin-user prompt (the restored data already has all of that) —
`install.sh` provisions the box and an empty database exactly as it normally would, then hands off to
`restore.sh` to fill it in.

**What is checked before anything is dropped (both restore scripts).** The dump goes through `lib/sql_dump_filter.php`, an exact
allowlist: anything it does not recognise (a comment that is not a plain `-- ` line or one of the executable comments mysqldump writes, a
backslash command, a `DELIMITER` that is not on its own line, `SET` with hex values, `CREATE TABLE ... AS SELECT`, `ALTER ... RENAME`, a body
that names another schema on the server, ...) is refused. Then the dump is **test-imported** on an isolated database server, so a dump that
passes the filter but fails in the server never reaches the target: by default a private temporary `mariadbd` is started on a unix socket
under `RIVETIT_RESTORE_TMPDIR` (default `/var/tmp`) and removed again on exit, interrupt and termination;
`RIVETIT_RESTORE_SCRATCH_DEFAULTS=<mysql defaults file>` names your own isolated server instead (a root-owned file; the server must hold no
schemas of its own and must not be the target or a replica of it); `--skip-test-import` goes without, with a warning. The statement filter is
defence in depth: the real isolation is the sandboxed client (`--sandbox --binary-mode --local-infile=0`), the test import, and a restore
account that has rights on the target schema only.

The temporary server needs the database **server** package on the restoring host (`mariadbd` and `mariadb-install-db`; a host with only the client
cannot start one). As root it is started **as** an unprivileged system account (privileges are dropped with `setpriv` before the server and
`mariadb-install-db` start; `--user` is never passed, which would hand the live server's PAM helper folder to that account and cannot work under
AppArmor). The account is `rivetit-restore` (created on demand; override with `RIVETIT_RESTORE_TEMP_USER`) and is refused when it is root, the
web user, the owner of the live data directory or the application folder, or has a login shell; there is no fallback to `nobody`. Once the server is up its folder is
taken back by root (mode `0700`, so no other account can reach the socket) and its SQL `root` is **socket-authenticated** (`--auth-root-authentication-method=socket`:
only the OS account that runs the restore maps to it, so there is no password and no passwordless window; a server without that option falls back to a
random root password sent on stdin, never in a command line). The wait for the server's socket is `RIVETIT_RESTORE_TEMP_START_TIMEOUT` seconds (default 180). It runs in a root-only work folder under `/var/tmp` or `/tmp` (an AppArmor-confined mariadbd may not use
other places). On a client-only host (the Docker image, a remote database) set `RIVETIT_RESTORE_SCRATCH_DEFAULTS` to an isolated server, or
skip the test import with `--skip-test-import` or `RIVETIT_RESTORE_SKIP_TEST_IMPORT=1` (the Docker entrypoint does this by itself when the image has
no server binary). Every connection of the restore is **pinned** (`--default-character-set=utf8mb4`, a plain `sql_mode`, and on MariaDB a
per-statement `max_statement_time` (set inside a MariaDB-only executable comment, so a MySQL server ignores it), `RIVETIT_RESTORE_STATEMENT_TIMEOUT`, default 900 s; the test import has an overall limit,
`RIVETIT_RESTORE_TEST_IMPORT_TIMEOUT`, default 7200 s, and so does the real import, `RIVETIT_RESTORE_IMPORT_TIMEOUT`, default 14400 s; a trigger or routine body
may not `SET` anything but `NEW.column`, `@user_variables`, its parameters and variables it declared, so it cannot lift these limits or change the session), so a target whose `sql_mode` contains `NO_BACKSLASH_ESCAPES` or `ANSI_QUOTES`, or a
client defaults file with a multi-byte character set, cannot change how the dump is read; the dump may only restore those values from the user
variable it saved them in (`SET @OLD_SQL_MODE=@@SQL_MODE` ... `SET SQL_MODE=@OLD_SQL_MODE`), which no trigger/routine body may touch. The restore
account must be confined to the target schema: `SHOW GRANTS` must be only `USAGE ON *.*` and grants on that exact schema (a role, a wildcard schema,
another schema, the `mysql` schema or `GRANT OPTION` is refused, as is a session that can see other schemas or has a role;
`RIVETIT_RESTORE_ALLOW_PRIVILEGED=1` accepts it knowingly). A dump whose triggers, views or routines carry another DEFINER than the restoring account
(needs `SET USER`), or that need `TRIGGER` / `CREATE VIEW` / `CREATE ROUTINE` the account lacks, is refused up front, before anything is dropped; grant those
privileges on the application schema or restore as a privileged account. `/*M!100616` executable comments are trusted only when the target is MariaDB 10.6.16
or newer (older MariaDB and MySQL ignore them); otherwise only the two exact `NOTE_VERBOSITY` lines mariadb-dump writes are accepted, and no executable
comment is accepted inside a view, trigger or routine body. The dump
(statement allowlist, scratch test import) is checked **before** the pre-restore safety backup is taken. The scratch-defaults file is an
allowlist (client groups and connection options only; no `!include`, no `loose-`/`enable-` forms).

**Testing a restore without touching a real instance:** point `--app-dir` at a disposable one instead —
either `install.sh --domain=restore-test.local --skip-tls --skip-firewall --skip-fail2ban` on a spare box
or VM, or just `scripts/setup_cli.php --config-only` against a scratch database on this one — then inspect
it and throw it away. `--app-dir`'s target must already have a `config.php` either way; `restore.sh` never
creates an instance from nothing, only restores data into one that already exists.

---

## restore_admin_zip.sh

Both restore scripts check the whole backup before anything changes: it may only hold the files a backup holds (no links or special
files), the database may not be one of the server's own, and the upload guard files must be writable.

Both restore scripts (and the setup wizard) prepare a backup before anything is changed: `DEFINER=` account names in view/trigger/routine/event
headers are replaced by the restoring account (`lib/sql_restore.php`; row data is not changed), an app database account that lacks part of what
`install.sh` grants on its own database (such as `CREATE VIEW`/`SHOW VIEW`) stops the restore with the `GRANT` command to run (nothing is
granted by the restore itself), and after the import every object the backup lists is
checked. From `uploads/` only documents are restored: files whose name could run and server-configuration files go to a quarantine folder next to the restore log (the wizard uses
`/var/lib/rivetit/restore-quarantine`) and are listed; content is never judged, and the
guard files are written by the tooling (`lib/upload_guard.php`). If the backup's manifest is encrypted and its passphrase is lost,
`restore_admin_zip.sh` needs `--restore-without-settings-key` (with `--admin-user`): saved passwords and keys will not be readable.

The counterpart to `restore.sh` above, for the *other* backup format this app produces: the
`itflow_<timestamp>_<manual|auto>.zip` an admin gets from Settings → Backup's "Save to Server" /
"Download Backup" (`admin/post/backup.php`), and what the daily cron auto-backup writes to
`<app-dir>/backups/`. `restore.sh` cannot open this format — it only understands its own
`backup-*.tar.gz.enc`; this script is that zip's restore counterpart, following the same safety
conventions (`--confirm-restore` required with no y/n prompt to click through, a pre-restore safety
backup of the target's current state by default, root-required). It replaces the app's own browser-based
`/setup` wizard restore for command-line/scripted use, sharing the same hardened extraction (`setup/
setup_functions.php`'s `safeExtractZip()`) rather than reimplementing it.

```bash
sudo /usr/local/lib/rivetit/deploy/restore_admin_zip.sh --app-dir=/var/www/rivetit.example.com \
    --backup=/var/www/rivetit.example.com/backups/itflow_20260101000001_auto.zip \
    --passphrase-file=/etc/itflow/backup-passphrase \
    --confirm-restore
```

Master-key recovery needs exactly one of two flags — this is the fallback the browser wizard has no
equivalent for at all:

- **`--passphrase-file=<path>`** — required if the backup's manifest is encrypted (an admin had a backup
  passphrase set in Admin → Backup when it was taken). Works even against a brand-new, never-set-up
  `--app-dir` — true from-scratch disaster recovery.
- **`--admin-user=<email>` + `--admin-password-file=<path>`** — the fallback when the passphrase is lost:
  an existing, active **Administrator**-role (not Technician) account's login email and password, already
  on `--app-dir` *right now*, verified with the same `password_verify()` + `role_is_admin=1` check the web
  app's own admin session gate enforces. Proves real application-level authority over this specific box —
  not just root/SSH access to it — before anything is touched. Requires `--app-dir` to already be a
  reachable, already-set-up instance with its own live `users`/`user_roles` tables; refused with a clear
  message otherwise (use `--passphrase-file` instead for a truly from-scratch target). After the restore,
  this mode also recovers `site_encryption_master_key` by decrypting that same admin's *restored* account
  with the same password — reliable for rolling a box back onto an earlier backup of itself, not
  guaranteed across two independently-set-up boxes. It never recovers `config_settings_enc_key` itself
  (SMTP/IMAP passwords, RMM/webhook secrets) — use `--passphrase-file` for that.

A zip from before the in-app passphrase became mandatory may have a plain `backup-manifest.json` that still
contains the key; the script reads it with no flag. A plain manifest written by this version holds only a key
fingerprint: pass `--settings-key-file=<path>` with a file holding the original `config_settings_enc_key` (checked
against the fingerprint). Pass `--no-pre-restore-backup-confirmed` to skip the automatic pre-restore safety backup, same as
`restore.sh`.

Full flag reference, exact steps performed and in what order, and what each master-key-recovery mode can
and cannot guarantee: `sudo /usr/local/lib/rivetit/deploy/restore_admin_zip.sh --help`, and the doc comments at the top of
`restore_admin_zip.sh` and `deploy/lib/admin_auth_check.php` themselves.

### Finishing a restore without the root-owned tools

If `/usr/local/lib/rivetit/deploy` does not exist, do not run scripts from the web folder as root. In a root shell, download the tools into a
root-only folder, with the commit id you read on the release page on GitHub (not from this server), install the root-owned copy and restore from it:

```bash
d=$(mktemp -d /root/rivetit.XXXXXX) && git clone -q https://github.com/TheTractorHacker/RivetIT.git "$d" && git -C "$d" checkout -q <commit id from the release page>
bash "$d"/deploy/install-trusted-tooling.sh --web-user=www-data --app-dir=/var/www/rivetit.example.com --repoint-units
systemctl daemon-reload
/usr/local/lib/rivetit/deploy/restore_admin_zip.sh --app-dir=/var/www/rivetit.example.com \
    --backup=/path/to/the-backup.zip --passphrase-file=/root/backup.pass --confirm-restore
rm /root/backup.pass
```

`/root/backup.pass` holds the backup passphrase, readable by root only (`chmod 600`).

**Standing up a brand-new server straight from an in-app backup:** `install.sh --restore-from` accepts a
`.zip` here too — only add `--restore-passphrase-file` if that specific backup had one set (a fresh box has
no admin account of its own yet, so `--admin-user` mode never applies here):

```bash
sudo deploy/install.sh --domain=rivetit.example.com \
    --restore-from=/path/to/itflow_20260101120000_manual.zip
```

**Testing a restore without touching a real instance:** same approach as `restore.sh` above — point
`--app-dir` at a disposable instance (`scripts/setup_cli.php --config-only` against a scratch database is
the quickest) and inspect/throw it away afterward.

---

## update.sh

```bash
sudo /usr/local/lib/rivetit/deploy/update.sh
```

> **REQUIRED host step after updating to a version with the root-owned tooling copy (IT-DS-28).**
> `backup.sh`, `restore_drill.sh`, `restore.sh` and `restore_admin_zip.sh` now **refuse to run as root from a folder the web user can
> write** (exit 1, a `rivetit-deploy` syslog line at `auth.err`, a `[REFUSED]` line in their `/var/log/itflow-*.log`, and, for the
> backup, a FAILED backup run in Administration > Backup). The systemd backup and restore-drill units installed by older versions
> still point into the web folder, so **the nightly backup stops until you do this once on the server**:
>
`"$d"` is the fresh download from [Running the server tools as root](../docs/DEPLOYMENT.md#running-the-server-tools-as-root).

> ```bash
> bash "$d"/deploy/install-trusted-tooling.sh --repoint-units   # copies deploy/ to /usr/local/lib/rivetit/deploy (root:root) and repoints the units
> sudo systemctl daemon-reload
> ```
>
> `deploy/update.sh` (run it from `/usr/local/lib/rivetit/deploy/update.sh`: as root it **refuses to run from the web folder**) detects units that
> still point into the app tree, prints a loud warning and repoints them at the root-owned copy. The in-app **Update App** page cannot do this (it runs as the web user), so after an in-app update run the two
> commands above. A copy installed from release 26.10.91 or earlier cannot do this on the standard git of Ubuntu 22.04 and 24.04: replace it with a fresh download first ([Running the server tools as root](../docs/DEPLOYMENT.md#running-the-server-tools-as-root)). After a release that changes `deploy/`, refresh the copy from the **commit you verified**, never from the web folder: `sudo /usr/local/lib/rivetit/deploy/update.sh --app-dir=<app> --refresh-tooling --trust-commit=<40-char id>` (or add `--trust-commit` to a normal update). It reads `deploy/` of that commit from the git object database (the checkout's config, hooks and working tree are never read), prints the commit, and runs that commit's own installer. Without the flag update.sh copies nothing and warns that the copy may be stale. Run manual
> backups and restores from `/usr/local/lib/rivetit/deploy/`.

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

Wraps `scripts/update_cli.php`: pulls application code updates, then runs any pending database
migrations from `admin/database_updates.php` up to `includes/database_version.php`'s
`LATEST_DATABASE_VERSION`.

**Recommended cadence:** monthly, or immediately after `deploy/harden.sh`'s unattended-upgrades has kept
the OS current but a known application-level fix has shipped. Always take a fresh `deploy/backup.sh` run
(or confirm the scheduled timer ran recently) before updating a production instance — a schema migration
is exactly the kind of change you want a tested rollback path for.

**Known issue: avoid `scripts/update_cli.php --force_update`.** It hardcodes `git fetch --all && git
reset --hard origin/master` — but this repository's real default branch is `production`, not `master`. In
practice that means `--force_update` will not track this repo correctly. `deploy/update.sh` uses a plain
`git pull` instead, which is branch-correct and is the recommended update path until that mismatch is
fixed upstream in `scripts/update_cli.php` itself (not something this deployment tooling patches around
— see `docs/ISO27001-COMPLIANCE.md`'s "Known gaps").

### Upgrading an EXISTING instance to authenticated KB media serving (database 2.6.78)

This one change has an order, and getting it wrong is the difference between a clean rollout and a
Knowledge Base full of broken images. A fresh `install.sh` needs none of this — it renders the vhost
template and imports `db.sql`, so it starts in the finished state.

1. **Deploy the code.** `agent/kb_media.php`, `client/kb_media.php`, `agent/kb_article_attachment.php`
   and `src/KB/` are what serve KB media with authentication. Nothing changes for users at this point:
   stored article HTML still points at `/uploads/kb/...`, the web server still serves that, and
   `api/v1/kb.php` deliberately keeps emitting those same URLs while it cannot sign, so the Android app
   is unaffected.
2. **Run the database update** (`deploy/update.sh`, or `scripts/update_cli.php --update_db`). The
   2.6.77 → 2.6.78 block adds `settings.config_kb_media_key` and rewrites every stored KB media URL onto
   the authenticated endpoint. It **refuses to run and modifies nothing** if step 1 has not happened —
   it checks that `agent/kb_media.php` is on disk first — so the order cannot be inverted by accident.
   It prints how many rows it migrated, and warns about any it deliberately skipped (a path shape
   neither importer produces; those images need re-inserting through the editor).
3. **Add the `/uploads/kb/` deny to nginx and reload.** Until this lands the old unauthenticated path is
   still open, so the defect is not actually closed; after it lands, the authenticated endpoints are the
   only way to the bytes. The block is already in `templates/rivetit-locations.conf`, so instances
   built by `install.sh` from this version have it; an existing hand-maintained vhost (or a shared
   `snippets/` include) gets it with `sudo /usr/local/lib/rivetit/deploy/apply-web-routes.sh --domain <domain>` (see
   [`docs/WEB_ROUTES.md`](../docs/WEB_ROUTES.md)); by hand it is:

   ```nginx
   location ^~ /uploads/kb/ {
       deny all;
   }
   ```

   It must sit beside the existing `location ^~ /uploads/`, not inside it — nginx picks the longest
   matching prefix, which is what makes `/uploads/kb/...` land here while everything else (avatars,
   company logos, ticket and document files) keeps working untouched. Verify with `nginx -t`, reload,
   then confirm a KB media path returns 403 while `/uploads/users/<file>` still returns 200. If a shared
   snippet serves several vhosts the rule applies to all of them, which is harmless for any instance
   with no `uploads/kb` directory — it turns a 404 into a 403.

Rolling back is step 3 in reverse (remove the block, `nginx -t`, reload); the migrated URLs keep working
either way, because the authenticated endpoints do not depend on the deny.

---

## apply-web-routes.sh

Keeps the web server's routes (nginx) in step with the app so nobody hand-edits nginx again: one
command backs up, converts an older inline vhost safely (or declines and prints exact manual steps),
installs the shared routes file, runs `nginx -t`, reloads only if it passes and rolls everything back
otherwise. Nothing from the app tree runs as root (the PHP analysis is dropped to the unprivileged user, and
root validates its output strictly), and a human confirms the diff (`y/N`, or `--yes-diff-sha <hash>` from a
`--dry-run`). Idempotent; `--dry-run` shows a diff, `--check` exits 2 when out of date. `update.sh` only
checks (dry run, from a root-owned copy) and prints the command; `install-trusted-tooling.sh` sets that copy up. Full guide: [`docs/WEB_ROUTES.md`](../docs/WEB_ROUTES.md).

```bash
sudo /usr/local/lib/rivetit/deploy/apply-web-routes.sh --domain rivetit.example.com --dry-run   # look first (prints DIFF-SHA)
sudo /usr/local/lib/rivetit/deploy/apply-web-routes.sh --domain rivetit.example.com             # shows the diff, asks y/N
```

## Security model

The full, control-by-control picture of what this tooling does and doesn't cover is in
[`../docs/ISO27001-COMPLIANCE.md`](../docs/ISO27001-COMPLIANCE.md) — read that for the honest version of
"is this secure," including what's deliberately out of scope and why.

A handful of manual follow-ups matter enough that every company deploying this should do them,
regardless of anything else in that document:

1. **Rotate the generated database password if it was ever displayed on a screen someone else could
   see.** `install.sh` generates it and writes it straight into `config.php` without printing it to the
   terminal or the install log — but if you ever typed `--password=...` on a command line yourself, or
   looked at it over someone's shoulder, treat it as exposed and rotate it.
2. **Enable "Enable Cron" in the app's own Settings once the instance is fully configured.** The system
   cron entry `install.sh` installs fires every 5 minutes unconditionally, but `cron/cron.php` does
   nothing at all until that setting is turned on — it defaults to off.
3. **Set up the backup passphrase file and store a copy of the passphrase somewhere other than the
   server itself**, per the `backup.sh` section above — this is the single most common way an encrypted
   backup ends up providing zero real protection.
4. **Review and enable MFA for the admin account.** RivetIT genuinely supports this — TOTP
   (via `plugins/totp`) and WebAuthn/passkeys are both real, working authentication methods, and MFA can
   be force-required per user from the user administration screens (`user_config_force_mfa`). None of
   this is turned on by default for the account `scripts/setup_cli.php` creates; do it as one of the
   first things after logging in for the first time.

## Keeping the root-owned tools in step with the app

`sudo /usr/local/lib/rivetit/deploy/auto-refresh-tooling.sh --enable --app-dir=<app folder> --channel=production|beta` (once per server;
new installs do it themselves). A root timer then refreshes `/usr/local/lib/rivetit` within about 15 minutes of an app update. It fetches
from `https://github.com/TheTractorHacker/RivetIT` only; from the app it takes just the commit id, asked as the web user, and installs it only
if it is on the chosen channel there and newer than what is installed. `--status` shows the state, `--disable` switches it off; changing
the channel is `--enable` again.

**This makes the GitHub repository part of the server's security**: whoever can push to the channel branch can run code as root on the
server. Keep two-factor sign-in on the GitHub account and protect the `production` and `beta` branches.
