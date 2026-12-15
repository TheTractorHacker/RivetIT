# Server hardening and web routes

What `deploy/harden.sh` changes on a server, what the web server must be told about (the routes), and how to keep that current with `deploy/apply-web-routes.sh`. For the person who runs the server.

## In one minute

Hardening means closing doors that a normal install leaves open: limiting what PHP may do, keeping the database reachable only from the machine itself, banning addresses that guess passwords, allowing only the network ports you need, and installing security updates automatically. `deploy/install.sh` already applies most of this during a fresh install. `deploy/harden.sh` is the same work as a separate, repeatable script, with a few extra steps, so you can add it to an older server or repeat it later. "Web routes" are the rules that tell the web server which addresses belong to RivetIT and which folders must never be served. They live in one shared file, and one command keeps every server's copy current. The web application can read this file but can never change it.

## Before you start

- Ubuntu or Debian, with root access. nginx, php-fpm and MariaDB must already be installed: `harden.sh` hardens them, it does not install them. It does install `fail2ban`, `ufw` and `unattended-upgrades` if they are missing.
- A clone you own, as for [the installer](02-install-baremetal.md). On the first run `harden.sh` copies `deploy/` to the root-owned `/usr/local/lib/rivetit/deploy` and runs from there; later runs can start from that copy. The script refuses to run as root from a clone that is writable by group or others, is owned by the web account (`www-data`) or by anyone other than root or the account that ran `sudo`, or contains symlinks. Clone as your own user into a private folder. With `--dry-run` nothing is copied and the script does not restart from the copy: it checks the clone and previews from it.
- A way back in if SSH stops answering: console access to the machine. The script opens the SSH ports it finds in the SSH settings before it turns the firewall on, and never turns SSH off. It then adds allow rules for SSH, 80 and 443 (and 8443 in proxy mode) and enables ufw if it was off. It does not change ufw's default policy: a fresh ufw denies incoming traffic by default, but an already-active ufw keeps whatever default it had. If SSH listens on a port set another way (a `Match` block, `ssh.socket` on Ubuntu 24.04, `sshd -o`), the script does not see it and you can be locked out: pass that port with `--allow-port` first.

## Steps: run the hardening pass

1. Preview. This prints every action and changes nothing.

   ```bash
   sudo deploy/harden.sh --dry-run
   ```

2. Apply to the whole machine.

   ```bash
   sudo deploy/harden.sh
   ```

3. To also re-render the web site file for one installation (for example an older hand-made one), add its values:

   ```bash
   sudo deploy/harden.sh --domain rivetit.example.com --app-root /var/www/rivetit.example.com \
       --ssl-cert /etc/ssl/certs/rivetit.example.com.crt \
       --ssl-cert-key /etc/ssl/private/rivetit.example.com.key
   ```

   Behind a reverse proxy, add `--proxy-mode --proxy-cidr <proxy address or range>`.

Skip a part with `--skip-php`, `--skip-mariadb`, `--skip-mysql-secure`, `--skip-fail2ban`, `--skip-ufw`, `--skip-unattended-upgrades` or `--skip-nginx`. Add a firewall rule with `--allow-port 9000/tcp` (repeatable).

Each change is written, then tested (`php-fpm -t`, a MariaDB option check, `fail2ban-client -t`, `nginx -t`). If the php-fpm, MariaDB or fail2ban test fails, the previous file is put back and the service is not touched. If `nginx -t` fails, nginx is not reloaded and only the site file is put back. A changed rate-limit file or routes file stays on disk, so check them by hand.

Files that already match are not rewritten, but `harden.sh` still reloads php-fpm and restarts MariaDB and fail2ban on every run (a restart drops live database connections and fail2ban's in-memory bans). Run it in a quiet window. Only `install.sh` skips the restart when nothing changed. `--skip-mariadb` is the only way to avoid the MariaDB restart. The database cleanup runs `mysql -u root` without a password; if that does not connect (it expects the Debian socket sign-in and the OS root user), the cleanup is skipped with a warning.

## What it changes

| Area | File or action | Effect |
|---|---|---|
| PHP | `99-itflow-hardening.ini` in the php-fpm `conf.d` folder | Hides the PHP version; disables `phpinfo`, `show_source`, `highlight_file`, `posix_kill`, `posix_mkfifo`, `putenv`, `create_function`, `system`, `passthru` and `assert`; session cookies are HttpOnly, Secure, SameSite Lax with strict mode; `allow_url_include` off; upload and post limit 500M, memory 256M, 300 seconds per request; opcache keeps checking file times so updates take effect |
| MariaDB | `99-itflow-hardening.cnf` in `/etc/mysql/mariadb.conf.d/` | Listens on `127.0.0.1` only (the application never needs another address); `LOAD DATA LOCAL INFILE` off; at most 150 connections (raise it if you set php-fpm `pm.max_children` above about 130); slow-query and error logs under `/var/log/mysql/mariadb-slow.log` and `mariadb-error.log`. The `99-` prefix makes it load after the other files so nothing overrides it. Restarting it drops live connections briefly. `--skip-mariadb` leaves it out |
| MariaDB cleanup | SQL run as the database root | Removes anonymous users, the `test` database and the `test` and `test_%` entries in `mysql.db`. Skipped with a warning if `mysql -u root` cannot connect without a password (it expects the Debian socket sign-in and the OS root user) |
| fail2ban | jail `itflow-auth` plus its filter (`/etc/fail2ban/filter.d/itflow-auth.conf`), and the `sshd` jail | Bans an address for 3600 seconds after 5 matching failures within 600 seconds. The app jail reads `/var/log/nginx/access.log` only (a site that logs to another `access_log`, such as a per-site file or the kiosk-safe format below, is not covered) and counts POSTs whose path is exactly `/login.php` (or `/post.php` at the web root, which does not exist) that answer 401, 403 or 429; requests to `/agent/post.php` or `/client/post.php` are not counted. The `sshd` jail uses the same 3600 seconds, 5 failures and 600 seconds |
| Firewall | ufw | Allows the SSH port(s) found in the SSH configuration (22 if none), 80 and 443, and 8443 with `--proxy-mode`; turns ufw on if it was off |
| Updates | `51-itflow-unattended-upgrades` and `20auto-upgrades` | Installs security-origin updates only, daily; never reboots by itself |
| nginx | shared file `/etc/nginx/conf.d/itflow-rate-limit.conf` | Login limit zone named `itflow_login` (10 MB of state): 5 POST requests a minute per client address, keyed through a `map` on `$itflow_login_key`. Only POSTs count. The site's routes file applies it to `login.php` and `setup.php` with `limit_req zone=itflow_login burst=3 nodelay`. To find it in a running server: `sudo nginx -T \| grep -n itflow_login` |
| nginx, with `--domain` | the site file and the routes file | See "Web routes" below |

Things to know:

- `install.sh` applies the PHP, MariaDB, ufw and fail2ban parts itself. The extra steps in `harden.sh` are the database cleanup, unattended upgrades and the box-wide re-render. The installer only installs the unattended-upgrades package; `harden.sh` writes its settings.
- The upload size in PHP and in nginx (`client_max_body_size 500M`) are meant to match. Raise both together.
- The MariaDB file does not set `skip-networking`: some clients reach `localhost` over TCP on `127.0.0.1`, and binding to loopback already blocks other addresses. The template is `deploy/templates/mariadb-hardening.cnf`. The one-time cleanup (anonymous users, `test` database) is SQL run by `harden.sh`, not part of this file.
- The names say `itflow` on purpose. Old and new servers use the same names so re-runs find what earlier runs wrote. The legacy names you will meet in `nginx -T`, `fail2ban-client` and the file list are: zone `itflow_login`, map variable `$itflow_login_key`, file `itflow-rate-limit.conf`, jail `itflow-auth` and the `99-itflow-hardening` PHP and MariaDB files. The same zone name is used in the Docker reverse proxy recipe in [Install with Docker Compose](01-install-docker.md#put-a-reverse-proxy-in-front).
- `exec`, `shell_exec`, `popen` and `proc_open` are deliberately **not** disabled: updates, backups, cron work, mail sending and PDF import need them.
- The PHP file sets no `open_basedir`: that needs a full audit of every folder the app writes to and has not been done.
- `harden.sh` falls back to PHP 8.4 file locations if it cannot detect the PHP version; the installer's own version is 8.5. On an unusual setup, pass `--php-sock` and check the printed "Detected PHP-FPM" line.

## Check it worked

- `sudo deploy/harden.sh --dry-run` again prints "Already up to date" for every file.
- `sudo fail2ban-client status itflow-auth` and `sudo ufw status` list the rule and the ports.
- `curl -sI https://rivetit.example.com/ | grep -i x-powered-by` prints nothing.
- Administration, Maintenance, **Server status & tasks** has a **Web server** group that checks the routes (below).

## Undo

Each hardening file can be removed and the service restarted: the PHP file (then restart php-fpm), the MariaDB file (then restart `mariadb`), `/etc/fail2ban/jail.d/itflow.local` and the filter `/etc/fail2ban/filter.d/itflow-auth.conf` (then restart fail2ban), the two apt files (the `apt-daily-upgrade.timer` that `harden.sh` enabled stays on; turn it off with `systemctl disable --now apt-daily-upgrade.timer` if you want that too), and `sudo ufw delete allow <port>` for the rules you do not want. `harden.sh` keeps the earlier copy of any file it replaces as `<file>.bak-<timestamp>`. The nginx rate-limit file and the routes file are not removed by any of this. Removing the rate-limit file also needs its use removed from the site, or nginx will not start.

## What can go wrong

| Symptom | Cause |
|---|---|
| "Existing ... itflow-rate-limit.conf defines a different zone than expected" | The file was edited by hand. The run stops at the nginx step, after the PHP, MariaDB, cleanup, fail2ban, firewall and update steps were already applied. Compare and merge, or remove the file and run again |
| "php-fpm config test failed - NOT reloading" | A setting in the hardening file clashes with your PHP build. The file is put back as it was |
| You were banned by fail2ban | Repeated failed sign-ins. Wait out the ban or unban with `fail2ban-client set itflow-auth unbanip <address>`. A ban from the SSH jail needs `fail2ban-client set sshd unbanip <address>` |
| Everyone shares one login limit behind a proxy | `--proxy-cidr` was not given, so the proxy address is counted for all users |
| Locked out by ufw | The SSH port is read from the SSH configuration files. A port set another way is not seen. Use console access, and add it with `--allow-port` |

## Web routes

The web server needs rules for: the PHP front pages, the API, Remote MCP sign-in and its discovery addresses, the OAuth endpoints, the training kiosk start link, single sign-on discovery, caching of static files, and denials for everything that must never be served (`.git`, `config.php`, dotfiles, `deploy/`, `docs/`, source folders, `backups/`, `scripts/`, `cron/`, uploaded scripts, the knowledge-base media folder and more). All of these locations sit in one file, `/etc/nginx/snippets/rivetit-locations.conf`. Each site file holds the domain, certificate, security headers and a small managed block that sets its PHP socket and whether it sends HSTS, then includes that file.

Why it matters: a feature added in a release (for example the Remote MCP discovery address) does not work until the web server knows the route. When a release adds one, update the routes file; do not edit nginx by hand.

### Steps: bring the routes up to date

1. Preview:

   ```bash
   sudo deploy/apply-web-routes.sh --domain rivetit.example.com --dry-run
   ```

   It prints the exact change and a hash called `DIFF-SHA`.
2. Read it. Then apply, either interactively (it asks `y/N`) or with the hash:

   ```bash
   sudo deploy/apply-web-routes.sh --domain rivetit.example.com --yes-diff-sha <hash>
   ```

3. It backs up every file it touches to `/var/backups/rivetit/nginx-<time>/`, writes the new files, runs `nginx -t` and reloads nginx only if the test passes. On any failure it puts everything back.

On a server whose application folder the web account can write, install a root-owned copy of the tool and run that copy. The copy is a snapshot of the tool, the PHP classes and the routes template, so run `--install-root-copy` again (dry run, then `--yes-diff-sha`) after every app update: an old copy keeps applying the old routes, and `update.sh` does not refresh it.

```bash
sudo deploy/apply-web-routes.sh --install-root-copy --dry-run
sudo deploy/apply-web-routes.sh --install-root-copy --yes-diff-sha <hash>
sudo /usr/local/lib/rivetit/deploy/apply-web-routes.sh --domain rivetit.example.com
```

After a PHP upgrade, run the command again with `--php-sock /run/php/php<version>-fpm.sock`. For several sites on one machine use `--all`. For monitoring, `--check` exits with 2 when the routes are out of date. Exit codes: 0 done or current, 1 failed (nothing half-done), 2 out of date (`--check`), 3 done but one site needs manual steps that were printed.

### Check it worked

- Run the same command with `--check`: exit 0.
- Administration, Maintenance, **Server status & tasks**, group **Web server**: the app asks its own public address for harmless test paths and shows "Web server is missing routes (N)" when an answer is wrong (see [The web route check](#the-web-route-check-server-status)). It stands down with a note when it cannot judge (not nginx, Docker, the server cannot reach its own address, or a proxy in front changes the answers). Results are cached for five minutes.

### Undo

```bash
sudo deploy/apply-web-routes.sh --rollback /var/backups/rivetit/nginx-<time>
```

### What can go wrong

- "No nginx vhost with server_name ... was found": the domain is not in a `server_name` under `sites-enabled` or `conf.d`, or the site file is not readable by the application account (the analysis runs unprivileged). Name the file with `--vhost`.
- "Needs a manual change": the tool refuses to guess when your site file has an `allow`, `deny` or redirect inside a RivetIT location, a second PHP socket, or your own regex location in the middle. It leaves that site alone and prints the steps.
- "nginx rejected the new configuration": nothing was kept. Fix the cause and run again.
- Without a terminal, apply is refused unless you pass `--yes-diff-sha <hash>` of the diff it has computed (or `--yes` after a dry run in the last hour showed exactly that diff).
- The tool refuses to run as `www-data`, directly or through `sudo` from that account. Never run it from the web account, whatever its name: the check is for the name `www-data` only.

### Docker, Apache and other setups

- **Docker:** the routes are in the image. There is nothing to run. Rebuild after an update. The web route check is skipped in Docker, so an image that was not rebuilt silently misses new deny rules until you rebuild it. Do not run `deploy/harden.sh` inside the Docker image. The image's nginx sends no HSTS and has no `real_ip` handling, and fail2ban and ufw advice does not apply behind a proxy. See [Install with Docker Compose](01-install-docker.md).
- **Apache:** no installer, hardening script or route check supports Apache. The application ships `.htaccess` files (in the root and in `backups/`, `cron/`, `scripts/`, `uploads/`, `tests/`, `api/v1/`, `api/v2/` and the TCPDF tools folder) that deny the private folders and route Remote MCP and single sign-on addresses. How complete these are compared with the nginx routes is not verified. Apache needs its own configuration for HTTPS, PHP and logging. The training kiosk start link carries a token in its address, so use the log format in `deploy/templates/apache-kiosk-log.conf` to keep it out of the access log.
- **nginx managed by something else** (a configuration tool or hosting panel): include `deploy/templates/rivetit-locations.conf` from your own site file with the managed block (set the PHP socket and HSTS value, then include the file), and copy the shipped file again after each release. `--check` tells you when it differs.
- **Kiosk logs on nginx:** `deploy/templates/nginx-kiosk-log.conf` adds a log format that never writes the query string of kiosk requests. Install it as `/etc/nginx/conf.d/rivetit-kiosk-log.conf` and use `rivetit_kiosk_safe` in the site's `access_log` line.

## The web route check (Server status)

What the **Web server** group on Administration, Maintenance, **Server status & tasks** checks, and how to read a row that is not green.

### In one minute

RivetIT can test its own web server. It asks its own public address for a few dozen harmless test pages and compares each answer with what the shipped routes file promises. Pages that must stay hidden (the configuration file, backups, source folders, dotfiles) must be refused. Features that need a route (Remote MCP sign-in, kiosk links, caching) must answer. A wrong answer is named by the feature it breaks and comes with the one command that fixes it. The check only asks questions. It cannot change nginx, and it cannot take the page down: if it cannot run or cannot judge, it shows a grey SKIP row instead of an error.

### How it works

![A flow chart of the web route check: it skips when the site is not on nginx or cannot ask itself, otherwise asks for test pages, compares the answers and shows OK, a red or amber missing-routes row, and a warning if the routes file is out of date](../concepts/diagrams/web-route-check.png)

<details><summary>Where this comes from in the code</summary>

| Step | Code |
|---|---|
| 1 | admin/server_tasks.php (the check it now link adds `?recheck=1`) |
| 2, 3 | src/Ops/WebRouteCheck.php, function forApp |
| 4, 5 | src/Ops/WebRouteCheck.php, function run (cache, 300 seconds) |
| 6, 7 | src/Ops/WebRouteCheck.php, function probe (the two control requests) |
| 8 | src/Ops/WebRouteCheck.php, functions probe and curlFetch (4 at a time, 3 s connect, 5 s per request, 12 s deadline checked between batches) |
| 9 | src/Ops/WebRouteCheck.php, function mismatch; src/Ops/WebRoutes.php, function all |
| 10 to 13 | src/Ops/WebRouteCheck.php, function rows |
| 14, 15 | src/Ops/WebRouteCheck.php, functions fileState and rows |

</details>

### The same flow as text

The check only asks questions and never changes nginx. A check that cannot judge says so and is shown as skipped, not as a failure.

1. **You:** Open Server status (or choose check it now) → go to step 2.
2. **RivetIT:** Is the site served by nginx, outside Docker, with a plain host name as site address? → no: go to step 3; yes: go to step 4.
3. **RivetIT:** Skipped with a note: nothing to apply here, or the site address is unusable. The routes file is still compared (step 14) → go to step 14.
4. **RivetIT:** Is there a result less than 5 minutes old, and no check it now? → yes: go to step 5; no: go to step 6.
5. **RivetIT:** Shows the saved result → go to step 14.
6. **RivetIT:** Asks only its own site address for /health/live.php and an unknown page. Does it get 200 and a plain 404? (security check) → no: go to step 7; yes: go to step 8.
7. **RivetIT:** Skipped with a note: a proxy, firewall or blocked loopback is in the way. The routes file is still compared (step 14) → go to step 14.
8. **RivetIT:** Sends harmless GET requests for the test paths, in batches of 4. No new batch starts after 12 seconds; routes not reached count as could not be judged → go to step 9.
9. **RivetIT:** Does each answer match the expected status and headers? (security check) → yes: go to step 10; no: go to step 11.
10. **RivetIT:** OK: all checked routes answer correctly → go to step 14.
11. **RivetIT:** Is one of the wrong routes a security route? → yes: go to step 12; no: go to step 13.
12. **RivetIT:** FAIL (red): missing routes, with the command to run as root → go to step 14.
13. **RivetIT:** WARN (amber): missing routes, with the command to run as root → go to step 14.
14. **RivetIT:** Does the installed routes file match the shipped one? (every path ends here; after a skip only an outdated file adds a warning) → no: go to step 15.
15. **RivetIT:** Adds a WARN row about the routes file

### Details

**What the rows can say**

| Row | Colour | Meaning |
|---|---|---|
| Web server routes: "All N checked routes answer correctly" | OK | Every test page answered as expected. A note such as "(3 could not be judged right now)" counts routes that gave no usable answer: the server was busy (HTTP 429, 502, 503 or 504), the request failed or timed out, or there was no real file to test with (the folder was empty) |
| Web server is missing routes (N) | red if any wrong route is a security route, otherwise amber | The row lists each feature, the nginx location, and what was wrong, then the command to run as root |
| Web server routes (skipped) | grey SKIP | The check could not judge. The note says why (below) and repeats the command |
| Web server routes file | amber | The installed file `/etc/nginx/snippets/rivetit-locations.conf` differs from the one shipped with this version, or it does not exist (an older install that still carries its rules inline). The "does not exist" row is hidden when the route check itself was skipped; the "differs" row is shown even then. Run the command shown |

SKIP rows are not counted in the page totals (OK, to review, failing). Amber rows count as "to review" and red rows as "failing".

**When the check stands down (SKIP)**

| Note says | Why |
|---|---|
| The install runs in Docker | The routes come with the image (`docker/nginx.conf`); there is nothing to apply |
| Not served by nginx | These are nginx routes. Apache has no equivalent check |
| The configured site address is empty or not a plain host name | The check contacts only the host in `$config_base_url` (config.php; see [Configuration and environment reference](09-config-and-env-reference.md)), with no scheme, path, user name or query. A port is allowed. It always asks over https |
| PHP curl is not available | No request can be sent. The row shows the "could not reach its own public address" note |
| The server could not reach its own public address | Loopback or hairpin traffic is blocked, or another proxy is in front. Run `apply-web-routes.sh --check` on the server instead |
| The site's own health check answered HTTP N | `/health/live.php` must answer 200 through the public address first. Fix the site, then check again |
| Something in front does not return a plain 404 for an unknown address | A proxy or firewall rewrites answers, so they cannot be compared |

**Reading a wrong answer.** Each missing route shows one of three problems:

- **"answered HTTP N, expected X"**: the status is wrong. A denial that answers 200 or 404 instead of 403 means the deny rule is not in the web server. A feature that answers 404 means its route is missing.
- **"the NAME header is missing (or wrong)"**: the page answers, but a header the route adds is not there. For example the cache header on static files, `Content-Disposition: attachment` on uploads, or `Pragma: no-cache` on the sign-in token pages.
- **"answered by the application instead of the web server"**: a header that only the application sets is present, so nginx did not handle the request itself (used for the kiosk start link).

In every case the fix is the same command, `sudo deploy/apply-web-routes.sh --domain <your domain>` (the row shows it ready to copy). Preview it with `--dry-run` first, as described above. After applying, choose **check it now** on the Server status page; otherwise the page can show the previous result for up to five minutes.

**What is tested.** The registry holds 43 routes. 32 have a test page. The other 11 cannot be told apart from the fallback by a harmless request (for example the internal training-media folder, the sign-in rate limit, the API front controllers and the `.htaccess` rule). The `--check` file comparison covers those. All tests are GET requests, use paths that do not exist where possible, and follow no redirects.

| Feature named in the row | Red or amber | Test page and expected answer |
|---|---|---|
| Basic site security | red | `/config.php` 404; a dotfile, `/restore/`, `/docs/`, `/src/`, a root `.md` file, `/composer.json`, a `.php` file under `/uploads/`, `/scripts/`, `/backups/`, `/config/`, `/plugins/TCPDF/tools/` all 403; an uploaded `.txt` 404 with `Content-Disposition: attachment` |
| The application itself | red | `/health/live.php` 200 (PHP runs) |
| Knowledge base, Project task attachments | red | `/uploads/kb/` and `/uploads/task_attachments/` 403 (served only through the app) |
| Training kiosk | red | `/kiosk/includes/` 403 |
| Training kiosk (device and fleet links) | amber | A kiosk start link answers 302 and carries no `Cross-Origin-Opener-Policy` header |
| API | red | A per-resource script under `/api/v1/` 403 (only the router is reachable) |
| API documentation | amber | `/api/v1/docs` 200 with `X-Frame-Options: SAMEORIGIN` |
| Certificate renewal (certbot) | amber | `/.well-known/acme-challenge/` answers 404 (reachable, not denied as a dotfile) |
| Remote MCP | amber | `/mcp` 401 and `/.well-known/oauth-protected-resource` 200, only when Remote MCP is switched on and set up |
| Remote MCP built-in sign-in | amber | `/.well-known/oauth-authorization-server` 200 with a JSON type, only when built-in sign-in is on. Always tested, on every install: `/oauth/token.php` (400, 401, 403, 404 or 405) and `/oauth/authorize.php` (200, 302, 400, 401, 403 or 404), both with `Pragma: no-cache` |
| Single sign-on to Quality | amber | `/.well-known/openid-configuration` 200 with a JSON type, only when the provider is switched on. Always tested, on every install: `/oidc/token` answers 404 or 405 with `Pragma: no-cache` |
| Page speed and the portal TOTP QR code | amber | First real file under `/plugins/` answers 200 with `Cache-Control` containing `immutable` |
| Page speed | amber | First real file under `/fonts/` and `/css/` answers 200 with `Cache-Control` containing `immutable`; under `/js/` with `max-age=3600` |

**Where else it shows.** The Remote MCP settings page shows a red banner, with the command, only when built-in sign-in is on and the authorization-server metadata address fails; that page runs its own live probe of only the three Remote MCP routes (cached, so not on every view), and the banner needs only the authorization-server metadata route to fail. The Update page shows a hint when the cached result has missing routes or when the routes file is older than the code. It never runs the check itself, so it can be silent until the Server status page has run it.

**Limits.** At most 4 requests at once, 3 seconds to connect and 5 seconds per request, and a soft budget of 12 seconds for the whole check. No new batch of requests is started after 12 seconds, and routes not reached count as "could not be judged right now", not as failed. A batch already running can finish, and the two control requests run first and count toward the budget, so the total can slightly exceed 12 seconds (up to about 17). The check always asks `https://` and the host in `$config_base_url` (config.php); a site that answers only on plain http is skipped as unreachable. A plain page reload shows the saved result; only the check it now link (`?recheck=1`) asks again. A result is saved for 5 minutes, and a changed route list, site address, routes file or Remote MCP state makes a fresh check. Only an administrator can open these pages. The check never changes the web server: the web account cannot write nginx files. The site address comes from config.php, not from a settings page. The Remote MCP and single sign-on switches; see [Maintenance settings reference](../reference/10-operations-and-maintenance.md) for the Maintenance pages, and [Remote MCP](../concepts/08-remote-mcp.md) for the MCP switches.

### Related guides

- [Backups, updates, jobs and server status](../93-backup-update-jobs-and-server.md)
- [Remote MCP](../concepts/08-remote-mcp.md)
- [Upgrade and roll back](04-upgrade-and-rollback.md)

## Live updates behind a reverse proxy

### In one minute

Open tickets, the live chat and notifications update by themselves. RivetIT does this with a long-lived connection called an event stream: the server keeps the response open and sends a small message each time something changes. A reverse proxy in front of RivetIT (Traefik, Caddy, nginx, a cloud load balancer) often collects a response in memory until it is finished before passing it on. For an event stream that means nothing reaches the browser, so the page looks stale. Turn response buffering off for the stream addresses and live updates work. Everything else on the site works either way. Saving a reply never depends on the stream.

### How it works

![A flow chart: the browser opens an event stream, RivetIT checks Redis and the limit of 6 open streams, sends updates and a heartbeat, and the reverse proxy either passes them on at once or holds them back](../concepts/diagrams/live-updates-proxy.png)

<details><summary>Where this comes from in the code</summary>

| Step | Code |
|---|---|
| 1 | js/live_ticket.js, function connect (EventSource) |
| 2, 3 | includes/sse_ticket_stream.php (the "Live updates unavailable" message) |
| 4, 5 | includes/redis_channels.php, functions sseAcquireSlot and sseGuardOrExit (limit 6, Retry-After 15) |
| 6 | includes/sse_ticket_stream.php (header X-Accel-Buffering: no, Redis subscribe) |
| 7, 11 | includes/sse_ticket_stream.php (heartbeat 15 s, run time 45 s); includes/sse_ticket_chat_stream.php and includes/sse_notifications_stream.php (20 s, 60 s) |
| 8, 9, 10 | deploy/templates/rivetit-locations.conf and docker/nginx.conf (fastcgi_buffering off on the stream locations) |

</details>

### The same flow as text

1. **Browser:** A ticket page opens an event stream to RivetIT → go to step 2.
2. **RivetIT:** Can it reach Redis? → no: go to step 3; yes: go to step 4.
3. **RivetIT:** Sends an error event ("Live updates unavailable") with HTTP 200 and ends the stream; the browser keeps retrying every few seconds
4. **RivetIT:** Does this person already hold 6 open streams? (security check) → yes: go to step 5; no: go to step 6.
5. **RivetIT:** Refuses with 429 and Retry-After 15; the browser does not retry on its own
6. **RivetIT:** Subscribes to the ticket channel in Redis and asks proxies not to buffer → go to step 7.
7. **RivetIT:** Sends each update at once, and a heartbeat every 15 seconds when quiet → go to step 8.
8. **Reverse proxy:** Is response buffering off for this address? → no: go to step 9; yes: go to step 10.
9. **Reverse proxy:** Holds the data back: the page shows nothing new
10. **Browser:** Updates arrive as they happen → go to step 11.
11. **RivetIT:** Ends the stream after 45 seconds (60 for chat and notifications) → go to step 12.
12. **Browser:** The browser reconnects automatically (built-in EventSource retry)

### Before you start

- Redis is switched on and reachable (Administration, Maintenance, **Redis**). Without it there is no live push at all. See [Redis: what depends on it](../concepts/13-redis-what-depends-on-it.md).
- You know which addresses carry a stream (the table below) and which proxy is in front.

### Steps

1. Find the streams. These addresses must not be buffered:

   | Address | Used for |
   |---|---|
   | `/agent/sse_ticket_stream.php` | Live ticket updates for staff |
   | `/client/sse_ticket_stream.php` | Live ticket updates in the employee portal |
   | `/api/v1/notifications/stream` | Live notifications (mobile and API) |
   | `/api/v1/tickets/<id>/chat?stream=1` | Live chat on a ticket |

   The last two are public clean URLs. Inside RivetIT's own web server they are rewritten to `/api/v1/index.php` (the API front controller), which is why the shipped files turn buffering off for that name. Your own proxy never sees `/api/v1/index.php`: a proxy rule must match the public address (for example `^/api/v1/(notifications/stream|tickets/[0-9]+/chat)`), or cover the whole `/api/v1/` prefix.
2. The web server inside RivetIT is already set. The shipped nginx files (`deploy/templates/rivetit-locations.conf` for the bare-metal install, `docker/nginx.conf` for Docker) set `fastcgi_buffering off` for the ticket stream and for the API front controller. There is nothing to change there. The header `X-Accel-Buffering: no` that the application sends does not act on PHP-FPM connections, which is why those settings exist.
3. In your own proxy, turn buffering off for those addresses. For an nginx proxy that uses `proxy_pass`, add to the location that serves RivetIT:

   ```nginx
   proxy_buffering off;
   proxy_read_timeout 300s;
   ```

   RivetIT also sends `X-Accel-Buffering: no`, which an nginx proxy normally honours when it uses `proxy_pass`. That header is the fallback; setting `proxy_buffering off` yourself on the stream addresses removes any doubt. For Traefik, Caddy, HAProxy, cloud load balancers and CDNs the setting name differs and is not verified here; look for "response buffering", "streaming" or "flush interval" in that product's documentation.
4. Check that your proxy's idle timeout is longer than 20 seconds. RivetIT sends a heartbeat at least every 15 seconds on ticket streams and every 20 seconds on chat and notification streams, and a proxy that closes quiet connections sooner than that will cut the stream.
5. Reload the proxy.

### Check it worked

1. Open the same ticket in two browsers, one as staff and one as another staff member (or the portal).
2. Reply or change the status in one. The other should show the change within a few seconds without a reload.
3. Optional, from a shell (replace the placeholders; use a session cookie copied from a signed-in browser, never share it):

   ```bash
   curl -N -H "Cookie: <session cookie>" "https://rivetit.example.com/agent/sse_ticket_stream.php?ticket_id=<id>"
   ```

   You should see a line starting with `: heartbeat` about every 15 seconds. If no heartbeat line appears within about 20 seconds, something between you and RivetIT is buffering. The stream then ends by itself after 45 seconds (60 for chat and notification streams); that is normal.

### Undo

Remove the two proxy lines and reload the proxy. Live updates stop arriving; nothing else changes.

### What can go wrong

| Problem | Cause and fix |
|---|---|
| Pages never show new replies until reloaded | The proxy is buffering. Turn it off for the addresses above. Also check that Redis is connected. |
| Updates arrive in bursts, or only every few minutes | Buffering or compression in a proxy or CDN. Turn off buffering for those addresses. |
| The stream ends at once with an error event ("Live updates unavailable"; the chat and notification streams say "Live chat unavailable" and "Live notifications unavailable") | Redis is switched off or unreachable. The answer is still HTTP 200, so the browser keeps reconnecting every few seconds; the message is not shown on the page. Fix Redis. |
| The stream answers 429 | That person already has 6 open streams across all three stream types (for example many tabs). The count is per signed-in agent, API user or portal contact, otherwise per client address, and it lets streams through if Redis errors. Behind a proxy that does not pass the real client address, the address is the proxy's, shared by everyone. The slot counter expires 75 seconds after the last stream was opened (each new stream renews it), and a slot is released when its stream ends. "Person" here means the signed-in user, portal contact or API user, otherwise the client address. A browser does not retry a 429 on its own: close tabs, wait, then reload the page. |
| The page works but updates stop after a proxy change | A new proxy rule matched the stream address first. Put the no-buffering rule before the generic one. |

## Details

- Bare-metal sites rendered from `deploy/templates/nginx-vhost.conf.template` send `Permissions-Policy` (no geolocation, microphone or camera), `X-Content-Type-Options: nosniff`, `Referrer-Policy: strict-origin-when-cross-origin` and `X-Frame-Options: DENY`, and allow TLS 1.2 and 1.3 only. Docker's nginx sets the headers but terminates no TLS. A few locations differ (API documentation sends `X-Frame-Options: SAMEORIGIN`; the kiosk locations set their own headers). HSTS (two years, including subdomains) is sent only when this machine ends the public HTTPS; in proxy mode the proxy owns it.
- The login rate limit applies to `login.php` and `setup.php` (burst of 3 on top of 5 a minute). Requests the nginx limit rejects get nginx's default 503 answer, which fail2ban does not count: its filter counts only 401, 403 and 429 POSTs to `/login.php`; `/agent/post.php` and `/client/post.php` are not counted. API rate limits are separate and live in the application; see Administration, Maintenance, **Redis** and [Maintenance settings reference](../reference/10-operations-and-maintenance.md).
- A trust model protects the root-run tools: nothing from the web-writable application folder is run as root. The PHP analysis runs as an unprivileged account and root treats its output as untrusted, checking it against a fixed list of allowed directives, then shows you the diff.
- Two behaviour changes when the shared file replaced the old inline rules: every PHP file under `/plugins/` now answers 403, and in proxy mode static folders no longer send HSTS.
- Adding a route for a new feature (for developers) is described in `docs/WEB_ROUTES.md`.

## Related guides

- [Install on a server (bare metal)](02-install-baremetal.md)
- [Install with Docker Compose](01-install-docker.md)
- [Redis: what depends on it](../concepts/13-redis-what-depends-on-it.md)
- [Upgrade and roll back](04-upgrade-and-rollback.md)
- [Sign-in security and single sign-on](../81-sign-in-security-and-single-sign-on.md)
- [Backups, updates, jobs and server status](../93-backup-update-jobs-and-server.md)
- [Maintenance settings reference](../reference/10-operations-and-maintenance.md)
