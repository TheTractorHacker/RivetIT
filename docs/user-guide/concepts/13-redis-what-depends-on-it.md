# Redis: what depends on it

What Redis is used for in RivetIT, what breaks if it stops, and what does not. For administrators and for the person who runs the server.

## In one minute

Redis is a small, fast memory store that runs next to RivetIT. RivetIT uses it for things that need speed or a shared clock: pushing live updates to open tickets, counting requests for rate limits, and making sure only one copy of a background job runs at a time. It never holds the only copy of anything. Tickets, settings, passwords and files are in the database and on disk.

If Redis stops or is switched off, RivetIT keeps working. Live updates pause, some limits are counted a different way and background jobs lose their one-at-a-time lock. Three things are deliberately stricter: the employee-API sign-in, the endpoint build host's failed-token counter and the Remote MCP client metadata document fetch in "Any https website" mode refuse requests while Redis is unavailable (for the build host, only a request with a bad or missing token gets 429 instead of 401; valid tokens still work; the metadata fetch is refused as a failed fetch, not a 429), so an attacker cannot lift a throttle by knocking Redis over.

## How it works

![A flow chart: Redis becomes unavailable, RivetIT tells administrators at most once an hour when a sign-in throttle meets it, then each feature either carries on, falls back to database counts, or refuses](diagrams/redis-dependency-map.png)

<details><summary>Where this comes from in the code</summary>

| Step | Code |
|---|---|
| 2 | includes/redis_guards.php, function rivetRedisDownNote (called only from rivetRateLimit) |
| 4 | includes/redis_functions.php, functions publishTicketEvent and publishUserNotification; includes/sse_ticket_stream.php |
| 5 | api/v1/includes/api_ratelimit.php, function api_rate_limit; includes/redis_guards.php, function rivetRateLimit |
| 6 | api/v1/index.php (auth_ip bucket), api/v1/oauth.php, includes/redis_guards.php (local fallback) |
| 7 | api/v1/index.php (portal_auth_ip bucket with fail closed), api/v1/build_host.php (bh_fail bucket), src/Mcp/OAuth/OAuthHttp.php (limitedFetcher, fail closed when oauth/authorize.php and oauth/token.php pass the "any" mode) |
| 8 | includes/redis_guards.php, function rivetCronGuard; src/Redis/CronGuard.php |
| 9 | src/Mcp/OAuth/OAuthHttp.php; mcp_server/ReadTools.php (RateLimiter, 60 per 60 seconds) |
| 10 | health/ready.php |

</details>

### The same flow as text

Redis never holds the only copy of anything. Almost every feature carries on; the employee-API sign-in and the build-host failure counter refuse instead.

1. **Redis:** Redis is stopped, unreachable or switched off → go to step 2.
2. **RivetIT:** A sign-in or token-endpoint throttle finds Redis unreachable while switched on and tells administrators, at most once an hour; other features skip Redis silently → go to step 3.
3. **RivetIT:** Which feature needs Redis? → live push: go to step 4; API limit: go to step 5; sign-in: go to step 6; employee API: go to step 7; cron: go to step 8; MCP: go to step 9; health: go to step 10.
4. **RivetIT:** Live ticket, chat and notification push: skipped. Saves still succeed
5. **RivetIT:** API rate limit per token: not enforced, requests are allowed
6. **RivetIT:** Staff sign-in, token endpoints, password reset: database ceilings and a small local counter still limit (security check)
7. **RivetIT:** Employee-API sign-in and the build-host failure counter: refused with 429 (fail closed). Remote MCP metadata fetch in "Any https website" mode: refused as a failed fetch (fail closed) (security check)
8. **Cron:** Cron job locks: no lock, jobs run unguarded
9. **RivetIT:** Remote MCP sign-in cache: cache miss, fetched again
10. **RivetIT:** Health check: Redis shown as unavailable, readiness still passes

*Note: Not in Redis at all: sessions (files), the job queue (database), all stored records.*

## Details

### What a standard install runs

The installer starts a dedicated Redis as the service `rivetit-redis` on `127.0.0.1:6380`, separate from the system's own Redis on 6379. Its configuration file is `/etc/redis-rivetit/redis.conf`, written once and never overwritten. Defaults: loopback only, no saving to disk, `maxmemory 256mb`, `maxmemory-policy volatile-lru` (every key RivetIT writes has an expiry, so only those are evicted). The Docker image runs its own Redis on the same port with no saving to disk; its start command sets no memory limit. Never expose Redis on a public address.

Every key name carries a prefix that is specific to the install (a hash of its folder and database name), so two installs sharing one Redis do not see each other's locks and counters.

### What uses it, and what happens without it

| Feature | What Redis does | When Redis is down |
|---|---|---|
| Live ticket, chat and notification updates | Carries messages between a save and the open browser pages | Saves succeed; the live push is skipped |
| REST API rate limit (default 300 requests a minute per token, set on the Redis page) | Counts requests | Not enforced; requests are allowed |
| Staff sign-in, token endpoints, portal password reset, crash intake | Counts attempts per address and per account | Database-counted limits stay in force, plus a small local counter on the web server that slows a burst and never locks anyone out |
| Employee-API sign-in (`portal_auth`) | Counts sign-in attempts per address | **Refused with 429 until Redis is back** (fail closed). Web sign-in is not affected |
| Endpoint build host | Counts requests and failed tokens | Only a request with a bad or missing token is refused (429 instead of 401); valid tokens still work, and the request counter is allowed or uses the local counter |
| Endpoint agent (RMM) read cache and per-client token buckets (the buckets exist only when a limit is set) | Cache and counters | Core uses its own tables instead; both Redis features fail open |
| Background job locks | One copy of a cron script at a time | No lock; overlapping runs are possible |
| Remote MCP | Caches sign-in discovery data; counts calls (60 a minute per user); counts client metadata document fetches | Cache miss; the call limit is allowed (this fail-open behaviour lives in the separate core package and is not verified here). Metadata document fetches in "Any https website" mode are **refused** (fail closed, "fetch limits unavailable"; not a 429); in "Only the hosts listed" mode a local counter takes over |
| Health check `/health/ready.php` | Answered with `"redis":"ok"` or `"unavailable"` | Readiness still passes |

The web sessions are stored in files, not Redis. The job queue is in the database. Sign-in address recognition (which addresses an account has signed in from) is a database table, so letting a known owner through a lockout does not depend on Redis.

### What administrators see

When Redis is switched on in settings but unreachable, administrators get one in-app notice, at most once an hour for the whole install. The notice is raised only when a sign-in throttle meets the failure, so an install with no sign-in traffic may not raise it; the Server status page shows the state only when someone opens it. If an administrator dismisses it, it is not raised again for 7 days from that dismissal, even for a new outage. Dismissing is the way to say this install runs without Redis. Administration, Maintenance, **Server status & tasks** shows Redis as connected (with version and memory) or "Not reachable", and warns if no memory limit is set.

### Live updates and your reverse proxy

Live push needs two things: Redis, and a path to the browser that does not buffer. When the first is missing the stream sends an error event ("Live updates unavailable" for tickets, "Live chat unavailable", "Live notifications unavailable") with HTTP 200 and ends; the browser keeps reconnecting every few seconds and does not show the message. When the second is missing the stream is open but the browser sees nothing. Each person can hold 6 open streams; more are refused with 429 until the 75-second counter expires, and the browser does not retry a 429 on its own. The count is shared by all three stream types and is kept per signed-in agent, API user or portal contact (otherwise per client address); it lets streams through if Redis errors. Streams end by themselves after 45 seconds (ticket pages) or 60 seconds (chat and notifications) and the browser reconnects automatically. A separate request, `keepalive.php`, runs every 8 minutes from every signed-in page, when the browser comes back online and when a hidden tab is shown again. It only touches the session so PHP does not discard it; it does not extend the idle timeout. For the proxy settings and checks see [Live updates behind a reverse proxy](../operators/03-hardening-and-web-routes.md#live-updates-behind-a-reverse-proxy).

### Settings that change it

Administration, Maintenance, **Redis** (administrators only). Full list: [Redis reference](../reference/10-operations-and-maintenance.md#redis).

| Setting | Effect | Reference |
|---|---|---|
| Host, Port, Database, Username, Password, TLS options | Where RivetIT looks for Redis. Saving runs a connection test first. | [Connection](../reference/10-operations-and-maintenance.md#redis-connection-password-and-tls) |
| **Requests per minute, per token** | The API limit (10 to 100,000; default 300) | [REST API rate limit](../reference/10-operations-and-maintenance.md#rest-api-rate-limit) |
| **Limit (MB)** and **When full** | Memory cap and what Redis drops at the cap | [Memory limit](../reference/10-operations-and-maintenance.md#memory-limit-and-when-full) |
| **Clear cached data** | Clears rate-limit counters, the MCP discovery cache, or job locks, never the whole database | [Redis reference](../reference/10-operations-and-maintenance.md#redis) |

The connection is read in this order: `RIVETIT_REDIS_*` environment variables, then lines in `/etc/rivetit/redis.env`, then the values saved on the page, then the default `127.0.0.1:6380`. A field set by the server shows as read-only on the page.

### What goes wrong

| Symptom | Cause | What to do |
|---|---|---|
| Open tickets do not update by themselves | Redis down or wrong host | Check **Redis** page and `systemctl status rivetit-redis` |
| Employee mobile app cannot sign in, others can | Redis unavailable and employee API fails closed | Restore Redis |
| An integration gets 429 | API limit too low | Raise **Requests per minute, per token** |
| Cron jobs overlap | No lock without Redis | Restore Redis |
| "Not reachable" after a wrong save | Saved with **Save even if it cannot connect right now** | Fix host and port, **Test and save** |

### Not verified

The 60 calls per 60 seconds per user is set in `mcp_server/ReadTools.php`. Only the fail-open behaviour without Redis lives in the separate core package (RivetCore RateLimiter) and is not verified here.

## Related guides

- [Monitoring Redis and cron](../operators/10-monitoring-redis-and-cron.md)
- [Scheduled jobs](12-scheduled-jobs.md)
- [Sign-in and sessions](03-sign-in-and-sessions.md)
- [API authentication](07-api-authentication.md)
- [Remote MCP](08-remote-mcp.md)
- [Backup, update, jobs and server: Redis](../93-backup-update-jobs-and-server.md#redis-and-the-api-rate-limit)
