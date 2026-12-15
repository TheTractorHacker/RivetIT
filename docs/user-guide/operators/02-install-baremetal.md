# Install on a server (bare metal)

How to install RivetIT on an Ubuntu or Debian server with `deploy/install.sh`: what it needs, the commands, what it changes, and how to check and undo it. For the person who runs the server.

## In one minute

`deploy/install.sh` turns a fresh Ubuntu or Debian machine into a RivetIT server in one run. It installs the web server, PHP, the database and Redis, creates a database and a database account for this one installation, sets up HTTPS, applies the server hardening, adds the scheduled jobs and runs the application's own first-run setup. It is built for a server you keep. Each installation gets its own folder, database, database user and web server site, so running it again with another domain name adds a second installation on the same machine. The installations share the host key file `/etc/rivetit/keys.json` (unless you pass `--keyfile`), the Redis instance on port 6380, the PHP and MariaDB hardening files and the fail2ban jail, so losing or restoring that one key file affects all of them. For trying RivetIT out, [Install with Docker Compose](01-install-docker.md) is quicker.

## Before you start

- A machine running Ubuntu or Debian, with root access (`sudo`). The scripts stop on other systems.
- A host name that points at the machine, for example `rivetit.example.com`, if you want a Let's Encrypt certificate. Ports 80 and 443 must be reachable.
- A clone of the repository that **you** own, in a private folder (for example your home folder). The scripts run as root, so they check the clone first. It must be owned by root or by the account that ran `sudo`, not by the web account. Nothing from `deploy/` up to `/` may be writable by group or others (a sticky root-owned folder such as `/tmp` is fine). `deploy/` must contain no symbolic links or special files.
- Outbound access to `github.com`: the PHP libraries, including RivetCore, are downloaded from there during the install.
- An email address for the certificate registration (not needed with `--proxy-mode` or `--skip-tls`).

What the installer puts on the machine, when you answer yes to installing dependencies:

| Part | Detail |
|---|---|
| Web server | nginx |
| PHP | 8.5 (php-fpm, cli, mysql, curl, gd, mbstring, intl, xml, zip, bcmath). If the system packages do not offer 8.5, it adds the `ondrej/php` package source |
| Database | MariaDB |
| Redis | `redis-server`, plus a separate RivetIT instance on `127.0.0.1:6380` (optional; see below) |
| Also | certbot, ufw, fail2ban, git, composer, openssl, unattended-upgrades, gettext-base, rsync, poppler-utils, util-linux, cron |

Already provisioned the services your own way? Answer `n` to the dependency question, or pass `--skip-dependencies`. Then nginx, PHP, MariaDB, Redis and cron must already be installed. The application itself needs PHP 8.2 or newer (the setup page checks this), the PHP extensions mysqli, intl, curl, mbstring, gd and xml (the installer's package list also adds zip, which the setup page does not check), PHP's `shell_exec` enabled, `upload_max_filesize` and `post_max_size` of at least 500M, and the commands `git`, `whois` and `dig`. The installer does not install `whois` or `dig`, so add them yourself (Debian packages `whois` and `dnsutils`) if you use the features that call them. Redis is optional: without it live ticket and chat updates and some rate limits and job locks are reduced, and everything keeps working.

## Steps

1. Clone and enter the folder.

   ```bash
   git clone https://github.com/TheTractorHacker/RivetIT.git
   cd RivetIT
   ```

2. Run the installer with your host name. It asks the remaining questions (admin account, company details, certificate).

   ```bash
   sudo deploy/install.sh --domain=rivetit.example.com
   ```

   It prints what it trusts (the clone's path, owner and a fingerprint of `deploy/`), copies `deploy/` to the root-owned folder `/usr/local/lib/rivetit/deploy` and re-runs itself from that copy. Read that output before you let it go on.

   For a run with no questions, add `--non-interactive` and give every value: `--admin-name`, `--admin-email`, `--admin-password`, `--locale`, `--timezone`, `--currency`, `--company-name`, `--country`, and `--email` (unless `--proxy-mode` or `--skip-tls`). Avoid `--admin-password` on a terminal where you can type the answer instead: it stays in your shell history.

3. Choose the network path when asked, or pass it:

   | Situation | Flags |
   |---|---|
   | Users reach this machine directly | none (HTTPS with Let's Encrypt) |
   | An existing reverse proxy ends HTTPS | `--proxy-mode --proxy-cidr=<proxy address or range>`. The machine serves a self-signed certificate on port 8443 to the proxy |
   | No public DNS yet | `--skip-tls`. It serves a self-signed certificate; run `certbot --nginx -d <domain>` later |
   | Cloudflare in front | `--cloudflare=yes` |
   | Number of proxies on your side | `--local-proxies=<0 to 10>` (not counting Cloudflare) |

   In proxy mode the installer opens only SSH and ports 80 and 443 in ufw, not 8443, which is where the proxy connects. Allow the proxy's address to port 8443 yourself, or run `deploy/harden.sh --proxy-mode`, which opens it.

   `--proxy-cidr` is what lets the login limit and fail2ban see the real visitor instead of the proxy. Without it no forwarded address is trusted. Ranges shorter than /8 and `0.0.0.0/0` are refused. The answers are saved and can be changed later in Administration, Security, Network path.

4. Other useful flags (the complete list is `sudo deploy/install.sh --help`):

   | Flag | Effect |
   |---|---|
   | `--app-dir=<path>` | Web folder. Default `/var/www/<domain>` |
   | `--db-name=<name>` | Database and database user name. Must start with a lowercase letter, then lowercase letters, digits or underscore, 32 characters at most. The default is derived from the domain: lowercased, with runs of other characters turned into underscores (and a `db_` prefix if it would start with a digit) |
   | `--keyfile=<absolute path>` | A key file of its own for this installation instead of the shared `/etc/rivetit/keys.json` (see [Keys and escrow](07-keys-and-escrow.md)) |
   | `--install-backup-timers` | Also install the nightly encrypted backup (02:30) and restore drill (03:30) timers, and create the backup passphrase file if missing |
   | `--with-build-host` or `--no-build-host` | Install the agent build host, or skip it without asking (see [Agent build host](11-agent-build-host.md)) |
   | `--skip-firewall`, `--skip-fail2ban` | Leave ufw or fail2ban alone |
   | `--restore-from=<file>` and `--restore-passphrase-file=<file>` | Stand up a new machine from a backup (a `backup.sh` archive, or an in-app `.zip`) |

   If you do not know which flags you need, `sudo deploy/full-restore-deploy.sh --domain=rivetit.example.com` asks about restoring, the database name, the certificate and an extra hardening pass, then calls `install.sh` for you.

5. When it finishes, open `https://rivetit.example.com/` and sign in with the admin account. Then do these first:
   - Switch on the scheduler: Administration, Settings, Notifications, **Enable Cron Job**. The system cron entry fires every 5 minutes at once, but `cron/cron.php` does nothing until the switch is on.
   - Copy the backup passphrase file `/etc/itflow/backup-passphrase` (if you used `--install-backup-timers`) and the key file to a place that is not this server. See [Keys and escrow](07-keys-and-escrow.md).
   - Turn on two-factor sign-in for the admin account. It is not on by default.
   - Run the hardening pass described in [Server hardening and web routes](03-hardening-and-web-routes.md) if you want the extra steps it adds.

## What the installer does, in order

1. Packages (if you agreed), and makes sure php-fpm, MariaDB, nginx and cron are running.
2. Puts the application code in the web folder (copied from your clone, including its git history so updates work) and installs the PHP libraries with composer. Existing code in a non-empty folder that does not look like RivetIT stops the run.
3. Creates the upload folders and sets ownership to the web account, with folders at mode 750 and files at 640, except `uploads/` and `backups/`, which are made group-writable (folders 770, files 660). A few scripts get the execute bit.
4. Generates a random database password and starts the dedicated Redis on `127.0.0.1:6380` if possible (it only warns when it cannot).
5. Creates the database and a database user limited to `localhost` with rights on that one database only: SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, DROP, REFERENCES, LOCK TABLES and CREATE TEMPORARY TABLES. No server-wide rights.
6. Makes a self-signed certificate (valid 10 years) so nginx can start, writes the site file and the shared routes file, tests the nginx configuration, and then runs certbot unless you chose proxy mode or `--skip-tls`.
7. Applies the PHP and MariaDB hardening files, opens ufw for SSH and web traffic, and adds the fail2ban rules (details in the hardening page).
8. Adds `/etc/cron.d/rivetit-<domain with every character other than letters and digits turned into a hyphen>` (for example `rivetit-rivetit-example-com`) with the main job and the standalone jobs, and registers a root-owned helper so administrators can edit job schedules in the app.
9. Optionally installs the backup timers.
10. Runs the application setup as the web account, which writes `config.php`. The database password goes straight into that file and is not printed or logged.
11. Runs `scripts/update_cli.php --update_db` until the database is current, saves the network path, and optionally installs the agent build host.

The run is logged to `/var/log/itflow-install.log`. The installer can be run again with the same domain: it keeps the existing database, user and password, schedule and network settings, and does not run the application setup again once `config.php` exists.

## Check it worked

- `https://rivetit.example.com/health/live.php` answers `{"status":"ok"}`.
- `https://rivetit.example.com/health/ready.php` answers status `ready` with HTTP 200, or `not_ready` with HTTP 503, and a `checks` object with `database`, `schema` and `redis`. The exact check values come from RivetCore and were not verified here; confirm them on a live install.
- `systemctl status nginx mariadb cron` and `systemctl status php8.5-fpm` show active. `systemctl status rivetit-redis` and `redis-cli -p 6380 ping` answer `PONG` if Redis was set up.
- Administration, Maintenance, **Server status & tasks** lists the state of the server and the web routes.
- `https://rivetit.example.com/setup/?checks` shows the checks: PHP 8.2 or newer, mysqli, intl, curl, mbstring, gd and xml, `shell_exec`, `upload_max_filesize` and `post_max_size` of at least 500M, the commands `whois`, `dig` and `git`, and also HTTPS, certificate validity, a valid FQDN and write access to the web folder. With a self-signed or proxy-mode install the HTTPS and certificate rows show as failed.

## Undo

There is no uninstall script. To remove one installation by hand: take a backup, remove its site file from `/etc/nginx/sites-enabled/` and `sites-available/`, its cron file `/etc/cron.d/rivetit-<domain with dots replaced by hyphens>` (for example `rivetit-rivetit-example-com`), drop its database and database user, and delete its web folder. The shared pieces (the PHP and MariaDB hardening files, the rate-limit file, ufw and fail2ban rules, `rivetit-redis`) serve every installation on the machine, so leave them while another installation exists. This list is derived from what the installer creates and has not been run as a removal.

## What can go wrong

| Message or symptom | Meaning |
|---|---|
| "Refusing to run as root from ..." | The clone is writable by someone else, owned by the web account, or contains a symbolic link. Clone again as your own user in a private folder and run with `sudo` from there. |
| "composer install failed" | The machine cannot reach `github.com`. Fix the network and run the installer again. |
| "already exists, is non-empty, and does not look like a RivetIT checkout" | Pick another `--app-dir` or empty the folder. |
| "nginx -t failed" | The new site was disabled again and left in `sites-available` for you to read. |
| `php-fpm -t` fails on the new hardening file | The installer stops and leaves the new file in place (a `.bak` copy of the old one is kept). The service is not restarted. |
| A service fails to restart after a hardening file | The installer removes the new file, restarts the service on the old settings and stops. MariaDB and fail2ban have no test step before the restart. |
| Certificate request fails | DNS or port 80 is not ready. Re-run, or use `--skip-tls` now and run certbot later. |
| The sign-in page asks for setup again | The setup did not finish. Open `/setup/`, or restore with the scripts described in [Backups, updates, jobs and server](../93-backup-update-jobs-and-server.md). |

## Details

- Add a second company to the same machine: run `sudo /usr/local/lib/rivetit/deploy/install.sh --domain=other.example.com --db-name=other` from the root-owned copy. Run from there, the installer always clones the `production` branch from GitHub, so the machine needs `github.com` access and gets the production branch, not the code of the first installation. To install from the code you already have, run `deploy/install.sh` from a clone you own. Each installation gets its own `config.php`.
- The web account is read from the PHP-FPM pool file (default `www-data`) and recorded in `/usr/local/lib/rivetit/web-user`; the backup and restore tools refuse to run without that record. A sudo-capable account is refused as the web user.
- Redis is separate from the distribution's own (port 6379). Its settings file `/etc/redis-rivetit/redis.conf` is written once and never overwritten. More on Redis and the connection settings: Administration, Maintenance, **Redis**, and [Maintenance settings reference](../reference/10-operations-and-maintenance.md).
- Names that still say `itflow` (log files, the passphrase folder, the fail2ban jail, the nginx rate-limit zone, hardening file names) are kept on purpose so older servers and newer ones are handled the same way.
- The installer needs systemd for Redis and the backup timers. Without it, it warns and carries on.

## Related guides

- [Install with Docker Compose](01-install-docker.md)
- [Server hardening and web routes](03-hardening-and-web-routes.md)
- [Upgrade and roll back](04-upgrade-and-rollback.md)
- [Agent build host](11-agent-build-host.md)
- [Keys and escrow](07-keys-and-escrow.md)
- [First-time setup](../00-first-time-setup.md)
- [Backups, updates, jobs and server status](../93-backup-update-jobs-and-server.md)
