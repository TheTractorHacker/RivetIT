# Instant "Run now"

A job that a person queues for an online computer (run a script, "run now", a remote action) starts within seconds
instead of at the next check-in. **Off by default.** It is only a shortcut: if any part is missing or broken, jobs are
delivered at the check-in as before. The mechanism is RivetCore's instant job delivery
(`vendor/rivet/rivet-core/docs/rmm/INSTANT_JOBS.md`); it needs no database update.

Jobs of recurring schedules and of the background scans are not signalled; they wait for the check-in. The agent must
be a version that announces `instant:jobs`.

## Requirements

nginx, systemd, and the RivetIT routes managed by `apply-web-routes.sh`. Not supported: Apache (each waiting agent would
hold a worker), several web servers behind one installation (the signal reaches only the server that queued the job),
and the Docker image (nothing sets the service up there; leave the switch off). One installation per server can use it.

## What the server owner does (once, as root)

Use the root-owned copy of the server tools ([Running the server tools as root](DEPLOYMENT.md#running-the-server-tools-as-root)).
It must be at this release: with the automatic refresh on, wait for it (up to about 20 minutes after the app update) or
start it now; without it, refresh the tools the way that section describes.

```bash
# only when the automatic refresh is on and you do not want to wait
sudo /usr/local/lib/rivetit/deploy/auto-refresh-tooling.sh

# 1. the service (runs as the web server's account, never root)
sudo /usr/local/lib/rivetit/deploy/install-instant-delivery.sh --app-dir=<app folder>

# 2. the web server route: read the change, then apply exactly that change
sudo /usr/local/lib/rivetit/deploy/apply-web-routes.sh --domain <your domain> --dry-run
sudo /usr/local/lib/rivetit/deploy/apply-web-routes.sh --domain <your domain> --yes-diff-sha <DIFF-SHA from the dry run>
```

Then, in the app: **Administration > Endpoint agent > Instant Run now**, switch it on and save. Agents connect after
their next check-in; the card then says **On**.

If the installer stops with an error after it began, it takes its unit and record away again: fix what it names and
run it once more. This is also so when you run it again over a working setup: until a run finishes, agents use their
check-ins.

Check: `sudo /usr/local/lib/rivetit/deploy/install-instant-delivery.sh --status`, `journalctl -u rivetit-instant`.
Remove: `sudo /usr/local/lib/rivetit/deploy/install-instant-delivery.sh --remove`.

While the switch is off, a routes file without this route counts as up to date, so updating RivetIT shows no routes
warning on a server that does not use the feature.

Nothing applies these by itself: the automatic tool refresh only copies the new tools, and `update.sh` only restarts an
already installed service and shows the routes diff. No page of the app can run any of it.

If the installer says nginx cannot enter the service's directory (nginx runs under another account than PHP-FPM), run
the `gpasswd` command it prints and restart nginx.

## What the card shows

| State | Meaning |
|---|---|
| Off | The switch is off. |
| On | The service runs; the number of connected agents is shown. |
| Not reachable | The switch is on but the service is not set up for this installation, is not running, the web route is missing, or no agent gets through. Jobs use the check-in. |

## Large fleets

The service accepts 190 agents per processor by default, so a stock nginx keeps half its connections for web pages.
Beyond that, raise `worker_connections` and add `--max-connections=N` with a systemd drop-in that overrides `ExecStart`
(Core's INSTANT_JOBS.md, section 4). Agents over the limit use their check-ins.

## Trust model

* **The new path** is `GET /api/v1/agent_instant`. nginx forwards it to a Unix socket in `/run/rivetit-instant`
  (mode 0750, web account and its group). No network port is opened and PHP-FPM is not involved.
* **Who is answered:** only a request with a valid ticket, an HMAC over device id and expiry with a key that stays in
  that directory. A device gets it in the answer to its authenticated check-in, only while the switch is on. Anything
  else is refused (401/404/405) without a database query. It is reachable from the network like the other device
  endpoints, so an anonymous request costs the service a few hundred bytes of parsing; unfinished requests are limited.
* **What a ticket is worth:** its holder learns "check for jobs now" or "nothing yet" for that one device. No job id,
  script or parameter travels here, and the job path does not accept the ticket. The jobs are fetched as before, with
  the device token, signed.
* **Switch off:** no tickets are handed out, nothing is signalled, held connections are ended and the tickets handed out
  so far are refused. The service does not read the database, so after a restart of the service an old ticket is
  accepted again until it expires (at most 5 hours); it still receives nothing but "nothing yet".
* **Root:** the installer runs only from the root-owned copy, takes the account from the root-owned web-user record,
  refuses root, and writes a unit that runs the application's code with the web account's rights only. The root-side
  validator of `apply-web-routes.sh` allows `proxy_pass` only as one exact block with a fixed socket path.
* **The record** `/usr/local/lib/rivetit/instant.conf` (root-owned) names the application folder the service belongs
  to, so a second installation on the same server does not use it.
