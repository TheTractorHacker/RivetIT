1. **You:** On the server: create a test department and a fleet token for many machines → go to step 2.
2. **You:** On a separate VM: install Docker, copy the Linux agent and the script → go to step 3.
3. **Swarm script:** plan: print the container ceiling for this VM → go to step 4.
4. **Swarm script:** up: refuse a non-https server, an empty token file or an agent that does not run on this host (security check) → go to step 5.
5. **Swarm script:** Copy token owner-only; give each container its own hostname and machine-id (stored data) → go to step 6.
6. **Swarm script:** Start containers in batches; each enrolls with the token; a failed enrollment is retried after a random wait → go to step 7.
7. **RivetIT:** Devices appear in Agent Fleet and check in (outside service) → go to step 8.
8. **You:** Fleet healthy at this size? → yes: add more with up --count: go to step 6; no: go to step 12; enough: go to step 9.
9. **Swarm script:** sample: append one CSV row per interval for the whole test (start it with the first batch), with an optional web probe → go to step 10.
10. **You:** Watch the server for 72 hours and compare with the CSV → go to step 11.
11. **Swarm script:** down: remove containers and the stored token copy (devices stay enrolled) → go to step 13.
12. **You:** Stop adding devices and investigate the server
13. **You:** Retire or revoke the test devices on the server, then revoke the token
