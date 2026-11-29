# Redis in RivetIT

Redis is an acceleration and coordination layer. **It never holds the only copy of anything**: losing it
(or leaving it off) must only cost speed and live updates. Every Redis feature below fails open.

## Installing it

`deploy/install.sh` installs Redis and starts a **dedicated instance** as the systemd unit `rivetit-redis` on `127.0.0.1:6380`, the address
RivetIT expects. It is separate from the distribution's own `redis-server` (port 6379), so nothing else on the box shares its memory limit,
keys or settings. `deploy/update.sh` does the same on existing installs, so a server installed before this existed gets it on its next update.
The Docker image runs its own copy under supervisord on the same port.

- Config: `/etc/redis-rivetit/redis.conf`, written once and never overwritten (your edits, and memory limits saved from Administration → Redis, survive re-runs).
- Defaults: loopback only, no persistence (`save ""`, no append-only file), `maxmemory 256mb`, `maxmemory-policy volatile-lru` (every key RivetIT writes has an expiry).
- Check it: `systemctl status rivetit-redis`, `redis-cli -p 6380 ping`, or `/health/ready.php` (`"redis":"ok"`).
- Skipped, with a warning rather than an error, if Redis is not installed, systemd is not running, or something else already listens on 6380.
- To use a different Redis instead, point RivetIT at it in Administration → Redis (or the `RIVETIT_REDIS_*` variables); the installer leaves a listener it did not create alone.

## Connection and settings (Administration → Redis)

Open **Administration → Maintenance → Redis**. From there you can:

- see whether Redis is connected, its version, uptime, memory use, clients, cache hit rate and whether it saves to disk;
- change the **host, port, database number, password, ACL username and TLS** (TLS on/off, CA file, "verify the server certificate", optional client certificate and key). The password is stored encrypted and never shown again. Saving runs a connection test first and is refused if it fails, unless you tick "Save even if it cannot connect right now";
- set the **memory limit and eviction policy** (`allkeys-lru` is the safe choice). It applies immediately; if Redis cannot save it to its own config file you are shown the two lines to add to `redis.conf`;
- **clear** rate-limit counters, the MCP discovery cache, or job locks. Only those allowlisted key groups can be cleared, never the whole database.

"Test only" and "Test and save" say why a connection failed: a sign-in problem (wrong or missing password/username), a TLS problem (handshake or certificate), Redis not reachable, or settings that are not valid (for example a certificate file that is not readable). Messages never contain the password.

Where the connection comes from, in order: the `RIVETIT_REDIS_HOST`, `_PORT`, `_PASSWORD`, `_DB`, `_USERNAME`, `_TLS`, `_TLS_VERIFY`, `_TLS_CA_FILE`, `_TLS_CERT_FILE` and `_TLS_KEY_FILE` environment variables (PHP-FPM pool `env[...]`, or the shell for cron), then the values saved on that page, then the built-in default `127.0.0.1:6380`. A field set by the environment is shown read-only on the page. The same `KEY=VALUE` lines may be put in `/etc/rivetit/redis.env` (readable by the web server user, e.g. `root:www-data 0640`): web, cron and CLI all read it, which PHP-FPM's cleared environment does not allow. A real environment variable still beats the file, and anything from either is shown as set by the server. Each field is decided on its own, so the environment can set only some of them. Needs database updates 2.6.123 and 2.6.143 (TLS and username). Keep Redis on loopback or a private network and never expose it publicly.

## What uses it

| Feature | Where | Behaviour when Redis is down |
| --- | --- | --- |
| Live ticket, chat and notification push (pub/sub) | `includes/redis_functions.php`, SSE streams | Saves still succeed; the live push is skipped |
| REST API rate limiting (default 300 requests/min per token, set on the Redis page; `429` + `Retry-After`) | `api/v1/includes/api_ratelimit.php` over `rivetRateLimit()` | Allowed. The staff sign-in `/api/v1/auth` uses a small local burst counter and the database-counted failure gate in `auth.php` (it no longer answers `429` just because Redis is down); `/api/v1/portal_auth` (the employee API) is still set to fail closed |
| MCP OAuth discovery/JWKS cache | `mcp_server/RedisMetadataCache.php` | Cache miss |
| MCP per-agent rate limit (60/min) | `src/Redis/RateLimit.php` | Allowed |
| Job mutex for CLI scripts | `src/Redis/Lock.php`, `CronGuard.php` (used by `cron/integration_worker.php`) | Runs unguarded, as before |
| Readiness report | `health/ready.php` | Reported as `unavailable`; does not fail readiness |

## When Redis is down or switched off (IT-RT13)

The sign-in, token-endpoint, portal-reset and crash-intake throttles keep working without Redis, but on a deliberately smaller footing:

- The **database-counted ceilings are the real limit**: failed sign-in rows per account (failed web password rows are counted on their own; the mobile API has its own budget; failed second-factor codes are counted across web and mobile), the token endpoints' failure rows per address and client, the portal password reset (at most 3 reset mails per account per 15 minutes, counted in the database from the sent-mail log rows, whether or not Redis answers) and the anonymous crash-report count (200 per 10 minutes, read from the application log).
- A **small local counter** (one 130 KB file in a private 0700 folder of the system temp directory, per web server host) only slows a burst from a single source. Each source (an IPv4 address or an IPv6 /64) has its own slice of 32 counters, chosen by a keyed hash into 128 slices: two sources share a slice only by a 1-in-128 hash collision, and a collision can only make counting more lenient for them (a full slice allows, it never refuses).
- The local counter **fails open**: when it cannot count (its slice is full, the lock times out, the disk or the folder is unusable) it answers "allowed" and the database ceilings apply. It never refuses a new key because it is full, so filling it cannot lock anybody out.
- When Redis is switched on but unreachable, administrators get one in-app notification per hour, install-wide (the dedupe is a database query, so two web hosts do not each post one); once an administrator dismisses it, it is not raised again for 7 days, counted from the dismissal (IT-RT15, IT-RT16). The 7-day silence also covers a NEW outage that starts inside it; a dismissal is the way to say "this install runs without Redis".
- Install-wide audit-row dedupes (log-room "first" rows, the crash-refused note) live in a shared slice of the same file; with Redis down a spray of them can only cause extra audit rows, never a refusal.

**Not covered, and what each surface really has (IT-RT16).**
- `/api/v1/portal_auth` (the employee API) fails closed: it refuses every request (`429`) while Redis is down, so the employee API cannot sign in during an outage (web sign-in and the mobile staff sign-in `/api/v1/auth` keep working, on the ceilings above). The administrator notice about a Redis outage says sign-in throttling runs on those ceilings; it does not say that employee-API sign-in is refused until Redis is back.
- **MCP OAuth token endpoint**: a database ceiling that counts only failed CLIENT authentication (`invalid_client`): 20 per (address bucket, client id) in 10 minutes, so one disabled or misconfigured client behind a shared egress locks only itself, and 60 per address bucket across made-up client ids (IT-RT16). The counted rows are capped at 70 per bucket and 4000 install-wide; when the install-wide cap is reached NOTHING is deleted to make room (IT-RT17): a failure of a bucket that has no counted row yet is not counted in the database (the per-minute counters still apply to it), and every bucket that is already counted keeps its rows and its lock until the 10-minute window passes. About 160 buckets at 25 failures fill the cap: the accepted residual is that a bucket arriving after that is limited by the per-minute counters only. Guessing a refresh token or authorization code (`invalid_grant`) is not counted: those secrets are 256-bit random values, so the exposure is bcrypt/hash work, not a guessable secret.
- **Portal SSO (`oidc/authorize.php`, `oidc/token.php`)**: per address bucket and per client rows, plus the shared rivetRateLimit local fallback (it is not part of the per-source slice file). `oidc/authorize.php` also has database caps that hold with Redis down: a bucket that already holds 600 live pending requests gets a 429, and above 5000 live pending requests install-wide rows younger than 2 minutes (a sign-in in flight) are never evicted; older rows are trimmed from the HEAVIEST buckets first, whatever the bucket size and never below the newest 5 rows of a bucket, then the oldest old rows of any bucket, down to about 4500 (the table may stay over the mark for a few minutes) (one audit row per 5 minutes says how many were dropped); expired pending rows are pruned after 15 minutes. The audit-row counting of the token endpoints is row-budgeted: a caller that spends the install-wide budget for these rows (about 4000 per window) switches the counting off for that window, so the ceiling stops a single source, not a distributed one. Authorization codes and tokens are still purged only after one day, and there is no cron prune for them.
- **Comet webhook**: wrong secrets are counted in the database per address bucket (30 per 10 minutes, a correct secret from a blocked bucket is refused too) from the application log, whether or not Redis answers. Two rules sit on top (IT-RT16). (1) A **known sender** is an exact address that delivered a correct secret in the last 7 days (one row per address per day): its correct secret is still answered when a neighbour in its /64 spent the bucket; its WRONG secrets are counted and refused like anybody's. (2) The wrong-secret rows are written within an install-wide room of 3000 per 10 minutes; while that room is spent (a **flood**), an address that is NOT a known sender is refused (429) BEFORE its secret is compared, so there is no guessing and no oracle during a flood. The cost is that a legitimate Comet server whose address changed (a new address, or a new IPv6 interface id) is refused until the flood ages out (up to 10 minutes after it stops) and a correct delivery from its new address has not yet been recorded: deliver from the known address, or wait. The secret is typed by an administrator in Settings and is not checked for strength: use a long random value (the application does not enforce a minimum).
- **Endpoint build host**: NO database ceiling. It has a per-bucket local counter (600 per minute), a fail-closed failure counter (20 failed tokens per minute per bucket) and a per-host counter. With Redis down the local counter fails open and the failure counter refuses; the token is a long random value.
- Install-wide CPU for password and secret verifies is not bounded by the application (decision 15 in `docs/FINDINGS-DECISIONS.md`).

## Sign-in recognition history (`login_recognition`)

"This account has signed in from this address before" lives in the table `login_recognition` (DB 2.6.238), independent of Redis: user id, address bucket (an IPv4 address, or an IPv6 /64) and last-seen time. It is personal data held outside the activity log: rows are removed 31 days after the last sign-in from that bucket (a fixed horizon, written every 5 minutes by the main cron prune) and when the account is deleted, **whatever the log-retention setting is** (Administration > Compliance and Security > Log retention say so). An install that keeps logs for 7 days therefore still holds up to 31 days of address buckets per account. The owner's own password change from an already recognised address keeps ONLY that address's row (every other recognised address is forgotten and re-learned at the next sign-in); an administrator reset, a disable, sign-out-everywhere and MFA or passkey changes clear them.

## Building blocks (`src/Redis/`)

- `Lock::acquire($name, $ttl)` returns a lock; check `held()` (proceed) and `degraded()` (Redis was unreachable, so
  no real exclusion). Release is compare-and-delete, so a slow job can never free someone else's lock.
  `Lock::run($name, $ttl, $fn)` wraps it.
- `CronGuard::acquireOrExit($job, $ttl)` is the one-line guard for a CLI script.
- `RateLimit::hit($bucket, $limit, $window)` is a fixed-window limiter that sets the counter and its TTL atomically.

## Deliberately not done

- **Sessions stay on files.** The app sets 30-90 day sessions, concurrent requests (SSE streams) share them, and Redis
  has no locking or persistence guarantee here. Moving them would risk lost logins and lost CSRF tokens for no gain on a
  single web node. Revisit when running more than one web node.
- **The job queue stays DB-backed.** `integration_jobs` is durable and already has retry and dead-letter handling.
- **No general cache layer.** Nothing is cached without a clear invalidation point; add one per hot path when
  profiling shows a need.

## Server status page

**Administration → Maintenance → Server status & tasks** shows disk space, backup freshness (in-app zips and the encrypted disaster-recovery archives), scheduled jobs, the job queue, PHP and Redis in one place, and lists the few tasks that genuinely need root (encrypted backup, safe update, hardening preview, restore) with the exact command for this install ready to copy. It changes nothing itself.

## Health endpoints

`/health/live.php` answers if PHP is serving. `/health/ready.php` returns 200 only when the database is reachable and
its schema version is at least this code's version; it reports Redis status without failing on it, and returns no
hostnames, versions or error text.
