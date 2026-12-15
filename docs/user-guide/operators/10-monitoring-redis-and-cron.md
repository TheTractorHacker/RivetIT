# Monitoring Redis and cron

How to check that RivetIT's health endpoints, Redis and scheduled jobs are working, and what to do when they are not. For the person who runs the server.

## In one minute

Three things keep a RivetIT server doing its background work: the web process answers, Redis (if used) is up, and cron fires the scheduled scripts. Two small web addresses tell a monitoring tool whether the app is alive and ready. Redis and cron each have a one-line check on the server and a status page in the app. Redis is optional: if it is down, the app still works. Cron is not optional for mail, reports and backups, and on a new install it needs a switch turned on in the app.

## Before you start

- Shell access to the server, and `sudo`.
- An administrator login to RivetIT for the status pages.
- The app folder path (written below as `<app-dir>`) and your site name (`<site>`, for example `rivetit.example`).

## 1. Check the health endpoints

1. From any machine that can reach the site:

   ```
   curl -s -o /dev/null -w "%{http_code}\n" https://<site>/health/live.php
   curl -s -w "\n%{http_code}\n" https://<site>/health/ready.php
   ```

2. `live.php` answers `{"status":"ok"}` whenever PHP is serving. It touches nothing else, so use it to ask "is the process up".
3. `ready.php` answers HTTP 200 with `{"status":"ready","checks":{"database":"ok","schema":"ok","redis":"ok"}}` only when the database answers and its schema version is at least what this code needs. Otherwise it answers 503 with `not_ready`. A database update that has not run yet shows as `"schema":"fail"`.
4. `redis` shows `ok` or `unavailable` and never changes the status code. External integrations (mail, Microsoft, Slack) are not checked. The answer holds no host names, versions or error text.

Check it worked: 200 on both. Whether your front web server or firewall lets `/health/` through is not verified here; test from the machine your monitor runs on.

What can go wrong: 503 with `"schema":"fail"` after an update means open Administration, Update and press Update database (or run the update command from [Upgrade and rollback](../93-backup-update-jobs-and-server.md#update-rivetit)).

## 2. Check Redis

1. On a standard install:

   ```
   systemctl status rivetit-redis
   redis-cli -p 6380 ping
   redis-cli -p 6380 info memory | grep -E "used_memory_human|maxmemory_human|maxmemory_policy"
   ss -ltn | grep 6380
   ```

2. Expect `active (running)`, `PONG`, a memory limit of 256M with `volatile-lru` unless you changed it, and a listener on loopback only (`127.0.0.1:6380` and `[::1]:6380`). A listener on any other address is wrong; fix the `bind` line in `/etc/redis-rivetit/redis.conf` and restart.
3. In the app: Administration, Maintenance, **Server status & tasks** shows "Connected (version, memory used)" and warns "No limit is set" if `maxmemory` is missing. **Redis** shows the same with the connection settings.
4. To restart: `sudo systemctl restart rivetit-redis`. Redis keeps nothing on disk by design, so counters and locks start empty; nothing is lost that matters.
5. In Docker, Redis is a program inside the container started by the supervisor; check it with the container's logs.

How to undo a change to the config: the file is written once and never overwritten, so keep a copy before you edit it. Memory changes saved from the **Redis** page are written into the same file.

What can go wrong: see [Redis: what depends on it](../concepts/13-redis-what-depends-on-it.md). If Redis is down for hours, administrators get an in-app notice; these paths refuse requests until Redis is back: employee-API sign-in, the build host's bad-token counter (a bad or missing token gets 429) and Remote MCP metadata fetches in "Any https website" mode.

## 3. Check cron

1. Confirm the lines exist:

   ```
   ls /etc/cron.d/ | grep rivetit
   sudo cat /etc/cron.d/rivetit-<site-with-dashes>
   ```

   The installer names the file after the site with every non-letter and non-digit turned into a dash, and writes logs to `/var/log/rivetit-*-<site-with-dashes>.log` (cron, mail, mail-parser, backup, training, metrics, sync, refresh).
2. Confirm the switch: Settings, Notifications, **Enable Cron Job** must be on. It is off on a new install and the scripts exit at once when it is off.
3. Confirm it ran: Administration, Maintenance, **Server status & tasks**, "Main cron". It warns if no run is recorded, or if the last run finished more than 3 hours ago. **Scheduled jobs** shows **Last successful run**.
4. Read the log: `sudo tail -n 50 /var/log/rivetit-cron-<site-with-dashes>.log`, and the App log (category Cron) in the app. A failed section is logged there and does not stop the others.
5. To run the main job once by hand (it can send real email, so only on a server you mean to run it on):

   ```
   sudo -u www-data /usr/bin/php <app-dir>/cron/cron.php
   ```

   Or use **Run Now** on the Scheduled jobs page.
6. If **Edit schedule** is missing, the Cron Manager helper is not installed. As root: `sudo /usr/local/lib/rivetit/deploy/install-cron-manager.sh --domain=<site> --app-dir=<app-dir>` (both options required; it is safe to run again).
7. Backup and restore-drill timers, if you installed them with `--install-backup-timers`: `systemctl list-timers | grep -i -E "backup|restore"`. The shipped templates fire the backup at 02:30 and the drill at 03:30 server time.

Check it worked: a fresh **Last successful run** within a few minutes.

What can go wrong: a log file the web user cannot write makes the shell fail before PHP starts (the installer creates them owned by the web user); two main lines for one install show as a red notice; the hourly backup line exits quietly while the main job is on, as designed.

## 4. What to alert on

| Check | Healthy | Alert when |
|---|---|---|
| `/health/ready.php` | 200 | not 200 for a few minutes |
| `/health/live.php` | 200 | not 200 |
| Last successful cron run | within 3 hours (Server status warns at 3 h) | older, with Enable Cron Job on |
| Redis | PONG, listener on loopback | down more than a short restart |
| Failed jobs | none "Failed for good" | any (Job queue page, Server status) |
| Disk | Server status warns under 15% or 5 GB free and fails under 5% or 2 GB free | warn level |

## Not verified

Whether a given front proxy exposes `/health/`; the exact file names of backup timer units on your host (they carry the site name).

## Related guides

- [Scheduled jobs](../concepts/12-scheduled-jobs.md)
- [Redis: what depends on it](../concepts/13-redis-what-depends-on-it.md)
- [Backup, update, jobs and server](../93-backup-update-jobs-and-server.md#check-the-server)
- [Maintenance settings reference](../reference/10-operations-and-maintenance.md#redis)
