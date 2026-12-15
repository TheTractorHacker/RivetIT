Redis is optional for almost everything: live updates pause, the API rate limit is not enforced and job locks are skipped. Two paths are the exception and are refused with 429 until Redis is back, by design: employee-API (mobile portal) sign-in, and the endpoint build host's failed-token counter.

1. **You:** Open a RivetIT address in the browser → go to step 2.
2. **Web server:** nginx ends the HTTPS connection and picks a route → go to step 3.
3. **Web server:** Private folders, dotfiles and PHP files in uploads are refused (security check) → go to step 4.
4. **PHP-FPM:** Hands the request to PHP → go to step 5.
5. **RivetIT:** Which door is the address under? → /agent/ /admin/: go to step 6; /client/: go to step 7; /guest/: go to step 8; /kiosk/: go to step 9; /api/ /mcp: go to step 10.
6. **RivetIT:** Staff door (agent, admin): signed-in session and role checked on every request (security check) → go to step 11.
7. **RivetIT:** Portal door (client): portal login tied to one contact and department (security check) → go to step 11.
8. **RivetIT:** Guest door: a private link; each guest page checks its own token and expiry (security check) → go to step 11.
9. **RivetIT:** Kiosk door: enrolled device cookie, then a training PIN (security check) → go to step 11.
10. **RivetIT:** API and MCP door: integration access token with scopes, or a staff user's token (MCP: OAuth token of one staff user) (security check) → go to step 11.
11. **RivetIT:** Page code does the work → go to step 12; if Redis is up: go to step 13; go to step 14; go to step 15.
12. **Database:** MariaDB or MySQL holds the records (stored data)
13. **Redis:** Optional: live updates, locks, rate limits (employee-API sign-in needs it) (stored data)
14. **Disk:** Uploaded files and backups (stored data)
15. **Browser:** Page or data comes back
16. **Cron:** Scheduled jobs run from the command line, outside the web server (outside service) → go to step 12.
