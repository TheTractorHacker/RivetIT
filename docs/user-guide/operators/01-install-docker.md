# Install with Docker Compose

How to start RivetIT in containers with Docker Compose, finish the first-run setup in the browser, and keep it running. For the person who runs the server.

## In one minute

Docker Compose starts two containers: one that runs the web server, PHP, a small Redis and the scheduler loops, and one that runs the database. The application code is not copied into the image. The containers read it from the folder you cloned, so your settings file, uploaded files and backups stay in that folder and survive a rebuild. This path is quick and good for trying RivetIT or a small self-hosted setup. It has no HTTPS and none of the server hardening the bare-metal installer applies, so put a reverse proxy with a certificate in front of anything real. For a long-running production server use [Install on a server (bare metal)](02-install-baremetal.md).

## Before you start

- Docker with the Compose plugin (the `docker compose` command), and `git`.
- A clone of the repository, owned by the account you will use to update it.
- A free port on the host. The default is 8080, published on the loopback address only (`127.0.0.1`).
- For anything beyond local testing: a reverse proxy (Traefik, Caddy, nginx or a cloud load balancer) that terminates HTTPS and forwards plain HTTP to the container port.

The Docker path has less protection than bare metal: the container's nginx has no login rate limit, its PHP settings have no `disable_functions` and no ini-level session hardening (the application still sets the secure and HttpOnly cookie flags itself), and there is no fail2ban. The setup wizard is open to anyone who can reach the port until setup finishes. If you set `APP_BIND` to a public address, Docker's own firewall rules can bypass ufw. The image also installs no `whois` or `dig`, so those rows (and the HTTPS and certificate rows) show as failed on the setup `?checks` page.

The image uses PHP 8.5 with the extensions the bare-metal installer also installs (mysqli, pdo_mysql, gd, intl, zip, bcmath, opcache, mbstring, curl). The setup page's own check asks for PHP 8.2 or newer.

## Steps

1. Clone and enter the folder.

   ```bash
   git clone https://github.com/TheTractorHacker/RivetIT.git
   cd RivetIT
   ```

2. Create your settings file and edit it.

   ```bash
   cp .env.example .env
   id -u && id -g
   ```

   In `.env`, set `DB_PASSWORD` and `DB_ROOT_PASSWORD` to long random values (Compose refuses to start without them). Set `DOCKER_UID` and `DOCKER_GID` to the two numbers printed above. The container remaps its web account to those numbers so it can write `config.php` and `uploads/` into your clone. With the default 33/33 this only works if your clone is already writable by that account, which it normally is not.

3. Start the stack.

   ```bash
   docker compose up -d --build
   ```

4. Open `http://localhost:8080/` (or the `APP_PORT` you set). It redirects to the `/setup/` wizard. In the **Connect your Database** step enter host `db` and the database name, user and password from `.env`. Finish the wizard as described in [First-time setup](../00-first-time-setup.md).

5. Put a reverse proxy in front (a worked nginx recipe is in [Put a reverse proxy in front](#put-a-reverse-proxy-in-front)). To let other machines reach the published port directly instead, set `APP_BIND=0.0.0.0` in `.env`. Do this only on a network you trust, because the container itself speaks plain HTTP. The proxy must not buffer responses for the live-update streams, or open pages stop updating by themselves. See [Live updates behind a reverse proxy](03-hardening-and-web-routes.md#live-updates-behind-a-reverse-proxy).

6. After the wizard, switch on the scheduler: Administration, Settings, Notifications, **Enable Cron Job**. The container runs the job every 5 minutes, but it does nothing until that switch is on.

## Put a reverse proxy in front

The container's own nginx has no login rate limit and no fail2ban, and the setup wizard is open until setup finishes (see "Before you start"). A reverse proxy in front of it can restore the rate limit and keep the wizard private. This section gives a worked recipe for nginx. For Traefik, Caddy, HAProxy or a cloud load balancer the setting names differ and are not verified here; apply the same four ideas.

### In one minute

A bare-metal install limits sign-in attempts inside its own web server. The Docker image does not, so the proxy has to do it. The proxy also has to do two other jobs. It must tell RivetIT the real visitor address, because otherwise every visitor looks like the proxy and one person can lock everyone out. And it must not hold back the live-update streams. The four things to set are: a sign-in rate limit that counts only POST requests, the forwarded address headers plus the **Reverse proxies on your side** setting, response buffering off, and an address allow list for the setup wizard.

### How it works

![A flow chart of a sign-in through a reverse proxy: the proxy counts only POST requests to the sign-in page against a limit of 5 a minute with a burst of 3, forwards the request with the forwarded address headers, and RivetIT reads the visitor address from them only when the sender is a private or loopback address and the proxy count is 1 or more (otherwise the older config.php method applies)](../concepts/diagrams/docker-proxy-signin.png)

<details><summary>Where this comes from in the code</summary>

| Step | Code |
|---|---|
| 2, 3, 4 | deploy/lib/nginx_login_limit.sh, function rivetit_login_limit_conf (map on the request method, zone `itflow_login`, 5r/m); deploy/templates/rivetit-locations.conf, location for login.php and setup.php (`limit_req zone=itflow_login burst=3 nodelay`) |
| 5 | includes/security_policy.php (reads X-Forwarded-Proto for HTTPS detection); functions.php, function getIP |
| 6, 7, 8 | functions.php, functions resolveClientIP, isPrivateOrLoopbackIP and getIP |
| 9 | includes/redis_guards.php (sign-in guards use the address getIP returns) |

</details>

### The same flow as text

1. **You:** Submit the sign-in form → go to step 2.
2. **Reverse proxy:** Is it a POST to the sign-in page? (security check) → no, not counted: go to step 5; yes: go to step 3.
3. **Reverse proxy:** Has this address used its 5 a minute plus burst of 3? (security check) → yes: go to step 4; no: go to step 5.
4. **Reverse proxy:** Refuses with nginx's default 503 answer
5. **Reverse proxy:** Forwards the request with X-Forwarded-For and X-Forwarded-Proto → go to step 6.
6. **RivetIT:** Is a proxy count of 1 or more set, and is the direct sender a private or loopback address? (security check) → no: go to step 7; yes: go to step 8.
7. **RivetIT:** Uses the sender's own address (or, with the count Not set, the older config.php method) → go to step 9.
8. **RivetIT:** Takes the Nth entry from the right of X-Forwarded-For (N = the count; the last entry for 1), falling back to the sender if it is not a valid address → go to step 9.
9. **RivetIT:** Applies its own sign-in limits to that address

### Before you start

- RivetIT is running and reachable from the proxy, for example at `http://127.0.0.1:8080` (the default `APP_BIND` and `APP_PORT`).
- nginx on the proxy host, with a certificate for your domain (`rivetit.example.com` below).
- The proxy sits in front of RivetIT directly. If there are two proxies in a row, use 2 in step 4.

### Steps

1. In the `http {}` context (for example `/etc/nginx/conf.d/rivetit-rate-limit.conf`) add the rate zone. This is the same text the bare-metal installer writes, so the zone has the same name, `itflow_login`:

   ```nginx
   map $request_method $itflow_login_key {
       default "";
       POST    $binary_remote_addr;
   }
   limit_req_zone $itflow_login_key zone=itflow_login:10m rate=5r/m;
   ```

   Only POST requests (password and second-factor submissions) are counted, per client address. An empty key is never limited, so opening the sign-in page does not use the allowance. If this nginx also runs a bare-metal RivetIT, do not define the zone twice: nginx refuses to start.

2. In the site's `server {}` block add the locations. Put the sign-in and stream locations before the generic one; nginx picks the first matching regular-expression location.

   ```nginx
   server {
       listen 443 ssl;
       server_name rivetit.example.com;
       # ssl_certificate and ssl_certificate_key: your own certificate

       client_max_body_size 500M;

       # Setup wizard: only your own address, until setup has finished.
       location ^~ /setup/ {
           allow 203.0.113.10;     # documentation address: use your own
           deny all;
           include /etc/nginx/rivetit-proxy.conf;
           proxy_pass http://127.0.0.1:8080;
       }

       # Sign-in: 5 POSTs a minute per address, burst of 3 on top.
       # (There is no setup.php in the repository; the wizard is /setup/index.php, covered by the first location.)
       location ~ ^/(login|setup)\.php$ {
           limit_req zone=itflow_login burst=3 nodelay;
           include /etc/nginx/rivetit-proxy.conf;
           proxy_pass http://127.0.0.1:8080;
       }

       # Live-update streams: no buffering. The API streams use clean public
       # addresses; /api/v1/index.php is an internal name your proxy never sees.
       location ~ /sse_ticket_stream\.php$ {
           include /etc/nginx/rivetit-proxy.conf;
           proxy_buffering off;
           proxy_pass http://127.0.0.1:8080;
       }
       location ~ ^/api/v1/(notifications/stream|tickets/[0-9]+/chat) {
           include /etc/nginx/rivetit-proxy.conf;
           proxy_buffering off;
           proxy_pass http://127.0.0.1:8080;
       }

       location / {
           include /etc/nginx/rivetit-proxy.conf;
           proxy_pass http://127.0.0.1:8080;
       }
   }
   ```

3. Create the shared header file `/etc/nginx/rivetit-proxy.conf`:

   ```nginx
   proxy_set_header Host $host;
   proxy_set_header X-Forwarded-For $remote_addr;
   proxy_set_header X-Forwarded-Proto $scheme;
   proxy_read_timeout 300s;
   ```

   `X-Forwarded-For $remote_addr` replaces anything the visitor sent, so a forged header never reaches RivetIT. A proxy that appends instead also works, because RivetIT reads the entry nearest to it (the right end).

4. Tell RivetIT how many proxies are in front: Administration, Security, **Reverse proxies on your side**, set to **1**, then Save. Or from a shell: `docker compose exec -u www-data app php scripts/set_network_cli.php --proxies=1`. See [Reverse proxies on your side](../reference/04-users-roles-and-security-a.md#reverse-proxies-on-your-side) and [Sign-in security and single sign-on](../81-sign-in-security-and-single-sign-on.md). RivetIT believes the forwarded address only when the direct sender is a private or loopback address. The container's nginx has no `real_ip` handling, so a proxy that reaches the container from a public address (for example a proxy on the host network with a public IP) is not trusted. The container's nginx never sends HSTS, and RivetIT detects HTTPS (for secure cookies and links) from `X-Forwarded-Proto`, so keep that header in step 3. Whether the Docker network shows your proxy as a private address was not verified in a live container, so use the self-check in the next section. Also note that the `/setup/` allow list is the only protection of the wizard (the sign-in rate zone does not cover `/setup/`), and the wizard stays reachable at `/setup/` after setup unless you keep the allow list; setup redirects away only when `config_enable_setup` is 0. The allow list protects only the proxy: if you set `APP_BIND` to a public address, port 8080 is open to anyone who can reach it.

5. Test and reload: `sudo nginx -t && sudo systemctl reload nginx`.

### Check it worked

- `sudo nginx -T | grep -n itflow_login` shows the zone line and the `limit_req` line. The zone name `itflow_login` is the same one the bare-metal hardening writes, so the same search finds both. See [Server hardening and web routes](03-hardening-and-web-routes.md#what-it-changes).
- Administration, Security, **Network path**, "Self-check (this request)": **Client address the app records** is your own public address, not the proxy's.
- Submit 5 wrong passwords in quick succession (within a few seconds) from one address. The first 4 are served and the 5th gets 503 (nginx's default answer for a refused request). Later attempts are allowed again at one every 12 seconds, so slower attempts are not refused. Counting is by address, so test from your own machine only.
- With `curl -N` on a stream address (see [Live updates behind a reverse proxy](03-hardening-and-web-routes.md#live-updates-behind-a-reverse-proxy)) a heartbeat line appears about every 15 seconds (every 20 seconds on the chat and notification streams).

### Undo

Remove the locations and header file, delete the zone file, run `sudo nginx -t`, reload. Set **Reverse proxies on your side** back to **Not set** if the proxy is gone, so the old detection applies again.

### What can go wrong

| Problem | Cause and fix |
|---|---|
| nginx will not start: "zone ... already defined" | The zone is defined in two files. Keep one definition. |
| Everyone gets locked out together | RivetIT sees the proxy's address for every visitor. Check step 3 and step 4 and read the self-check row. |
| Sign-in limit never triggers | The `limit_req` location is not the one that matches. It must be a regular-expression location that comes before any generic one, with its own `proxy_pass`. |
| A rejected sign-in shows a bare 503 page | That is nginx's default answer. It is not counted by fail2ban, which the Docker path does not have anyway. |
| Pages stop updating by themselves | Buffering is still on for a stream address. See above. |

### Details

| Item | Value | Where to change it |
|---|---|---|
| Zone name | `itflow_login`, 10 MB of state | The `limit_req_zone` line |
| Rate | 5 requests a minute per address (one every 12 seconds) | `rate=5r/m` |
| Burst | 3 requests on top, served at once (`nodelay`); beyond that refused | `burst=3 nodelay` |
| What is counted | POST only; GET and HEAD use an empty key and are never limited | The `map` block |
| Proxy count | 0 to 5 on the screen | [Reverse proxies on your side](../reference/04-users-roles-and-security-a.md#reverse-proxies-on-your-side) |
| What differs from bare metal | No fail2ban jail and no `real_ip` rules in the container's nginx; the container's nginx does not limit sign-in itself | Set up the proxy as above |

If the proxy does not turn buffering off, the application's `X-Accel-Buffering: no` header is the fallback that an nginx proxy honours with `proxy_pass`. The sign-in limit above is the proxy's own and is separate from RivetIT's per-address and per-account sign-in limits, which live in the application and stay on.

## What starts inside the containers

| Container | Runs | Notes |
|---|---|---|
| `rivetit-web` | nginx, PHP-FPM, Redis, and three loops | The loops run `cron/cron.php`, `cron/mail_queue.php` and `cron/ticket_email_parser.php` as the web account; each loop waits 300 seconds after the previous run ends |
| `rivetit-db` | MariaDB 11 | Data lives in the named volume `itflow_db_data` |

Redis listens on `127.0.0.1:6380` inside the web container, with no saving to disk. The three loops are all the container schedules. `cron.php` runs the in-app scheduled backup itself (Administration, Maintenance, Backups; a schedule and a passphrase are needed), so the container's loop takes those backups once **Enable Cron Job** is on. The standalone `backup_cron.php` is not needed for that. It also runs the Odoo directory sync. Scripts that `cron.php` does not run are not scheduled in Docker: the restore drill, `metrics_collect`, `workflow_cron`, the training workers (`training_cron.php` daily and `training_kiosk_cron.php` every 10 minutes on bare metal; neither is in the container), `quality_worker`, `agent_build_check`, `outlook_schedule_sync` and the domain and certificate refreshers. Also not scheduled is `cron/integration_worker.php` (the file's own note in `cron.php` says it is not scheduled), so webhook retries and queued integration jobs do not run in Docker until you schedule it. Run those yourself on a schedule if you need them.

## Check it worked

- `docker compose ps` shows both containers running.
- `curl -s http://127.0.0.1:8080/health/live.php` answers `{"status":"ok"}`.
- After setup, `curl -s http://127.0.0.1:8080/health/ready.php` answers status `ready` with HTTP 200, or `not_ready` with HTTP 503, and a `checks` object with `database`, `schema` and `redis`. The exact check values come from RivetCore and were not verified here; confirm them on a live install.

## Restore a backup instead of a fresh install

1. Create the folder first (`mkdir restore`; it is not in a fresh clone, and Compose would create it root-owned). Copy the `backup-*.tar.gz.enc` file made by `deploy/backup.sh` and its passphrase file into it, and keep the passphrase file private (`chmod 600`). Compose mounts it read-only inside the container at `/var/www/restore`.
2. In `.env` set `RESTORE_FROM` and `RESTORE_PASSPHRASE_FILE` to the in-container paths, for example `/var/www/restore/<backup file>` and `/var/www/restore/passphrase`.
3. Run `docker compose up -d --build`. On first boot the container writes `config.php` and calls the restore tool. If it fails part-way, fix the cause and restart the container: it retries until setup has really finished.
4. When it works, delete the backup and passphrase from `./restore/` and remove both variables from `.env`.

Only this encrypted archive format is accepted here. The in-app zip is restored from the setup wizard instead.

## Update

1. Take a backup first: Administration, Maintenance, **Backups** (set the backup passphrase before the first one). See [Backups, updates, jobs and server](../93-backup-update-jobs-and-server.md#back-up-rivetit).
2. In the clone: `git pull`, then `docker compose up -d --build`. The rebuild is needed because the nginx and PHP settings are inside the image.
3. Apply the database steps: Administration, Maintenance, **Update**, **Update Database**; or run `docker compose exec -u www-data app php scripts/update_cli.php --update_db` (the command needs the web account to own the files, which `DOCKER_UID` and `DOCKER_GID` arrange). This exec command was read from the code and not run in a live container.
4. Check `/health/ready.php` as above.

The container's PHP setting `opcache.validate_timestamps` is on, so changed files are noticed without a restart. There is no update script for Docker and no systemd unit, so the root-owned tooling step in [Upgrade and roll back](04-upgrade-and-rollback.md) does not apply.

## Undo

- Stop the stack and keep data: `docker compose down`. Data stays in `itflow_db_data` and in your clone.
- Remove the database too: `docker compose down -v`. This deletes the database volume permanently.
- Go back to an earlier release: restore a backup taken before the update (see [Upgrade and roll back](04-upgrade-and-rollback.md)).

## What can go wrong

| Problem | Cause and fix |
|---|---|
| The wizard cannot write `config.php` | `DOCKER_UID` and `DOCKER_GID` do not match the owner of the clone. Fix `.env`, then `docker compose up -d`. The container prints a hint when both are left at 33. |
| "container name is already in use" | A second stack on the same host. Give each stack its own `RIVETIT_CONTAINER_PREFIX` in its `.env` before the first start. |
| The wizard shows an empty database after an upgrade of an old stack | `DB_NAME` and `DB_USER` fall back to `itflow` when `.env` sets neither, because old stacks were created with that name. Set them to the values the stack was created with. |
| Pages do not update by themselves behind my proxy | The proxy buffers the event streams. Turn buffering off for them: [Live updates behind a reverse proxy](03-hardening-and-web-routes.md#live-updates-behind-a-reverse-proxy). |
| Cannot reach the site from another machine | The port is published on `127.0.0.1` by default. Use a reverse proxy, or set `APP_BIND`. |
| Scheduled work does not run | **Enable Cron Job** is still off, or the job you need is not one of the three loops (see above). |

## Details

Settings in `.env` (the full commented list is in `.env.example`):

| Setting | Default | What it does |
|---|---|---|
| `APP_PORT` | 8080 | Host port |
| `APP_BIND` | `127.0.0.1` | Host address the port is published on |
| `DB_NAME`, `DB_USER` | `rivetit` in `.env.example`, `itflow` if unset | Database name and user created on first start |
| `DB_PASSWORD`, `DB_ROOT_PASSWORD` | none, required | Database passwords |
| `DOCKER_UID`, `DOCKER_GID` | 1000 in `.env.example`, 33 if unset | Account the web server and PHP run as |
| `APP_BASE_URL` | `localhost:8080` | Used only for the unattended restore |
| `RESTORE_FROM`, `RESTORE_PASSPHRASE_FILE` | empty | First-boot restore |
| `RIVETIT_CONTAINER_PREFIX` | `rivetit` | Prefix of the container names and the image tag |
| `RIVETIT_APP_NAME` and the other `RIVETIT_APP_*` values | empty | Product name and link overrides |

The `.env` file and the database passwords sit in your bind-mounted clone and are readable on the host; the container's nginx denies dotfiles, but protect the folder itself. The database container publishes no port. The `backups` folder is inside the web root and is hidden only by the nginx deny rules, and `config.php` is owned by the host account set by `DOCKER_UID`. Upload limits in the container are 500 MB for files and for a whole request, memory 256 MB and 300 seconds per request, matching the server settings the bare-metal installer applies. The web server inside the container denies dotfiles (including `.env`), `/restore/`, `/deploy/`, `/docker/`, `/docs/`, source folders, `config.php` and `.git`. It is a subset of the bare-metal routes and is kept in step by hand, so after a release that adds a route, rebuild the image. The web-routes tool in [Server hardening and web routes](03-hardening-and-web-routes.md) does not apply to Docker.

## Related guides

- [Install on a server (bare metal)](02-install-baremetal.md)
- [Server hardening and web routes](03-hardening-and-web-routes.md)
- [Reverse proxies on your side (settings reference)](../reference/04-users-roles-and-security-a.md#reverse-proxies-on-your-side)
- [Upgrade and roll back](04-upgrade-and-rollback.md)
- [First-time setup](../00-first-time-setup.md)
- [Backups, updates, jobs and server status](../93-backup-update-jobs-and-server.md)
- [Maintenance settings reference](../reference/10-operations-and-maintenance.md)
