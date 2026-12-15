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
