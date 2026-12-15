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
