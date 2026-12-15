1. **You:** Make an installer or enrollment token for one department (shown once) → go to step 2.
2. **Agent:** Installer runs on the PC and sends the token to RivetIT over https → go to step 3.
3. **RivetIT:** Module on, https used, token valid and not used up, device limit not reached, not too many tries from this address? (security check) → no: go to step 4; yes: go to step 5.
4. **RivetIT:** Refused with an error code (invalid, revoked, expired or used-up token, too many tries, https required, device limit); nothing is created
5. **Database:** Device record and 64-character credential created at once; only a hash is kept (365 days) (stored data) → go to step 6.
6. **RivetIT:** Exactly one asset matches by serial or MAC, in this department, not owned by another device? Or nothing matched and auto-create is on? → yes: linked: go to step 9; no or unclear: go to step 7.
7. **You:** Device is pending approval: it checks in but gets no jobs until an administrator approves (link or create asset) or rejects → approved: go to step 9; rejected: go to step 8.
8. **RivetIT:** Rejected: the credential is revoked
9. **Agent:** Every check-in interval (default 5 min): send inventory, metrics, check results → go to step 10.
10. **RivetIT:** Credential valid, not revoked or expired, module on, under 40 check-ins per minute (Redis only)? (security check) → yes: go to step 12; no: go to step 11.
11. **RivetIT:** Refused: 401 revoked, invalid or expired, 403 module off, or 429; the agent must enroll again if revoked or expired
12. **RivetIT:** Store the data, raise alerts, reply with signed checks, next interval and any update offer → go to step 13.
13. **RivetIT:** Technician queues a job: role level, suspension and approvals all allow it? (security check) → no: go to step 14; yes: go to step 15.
14. **RivetIT:** Job refused or waits for a second person
15. **Database:** Job queued and signed; offered only to a linked device; dropped if not started in time (default 1 hour) (stored data) → go to step 16.
16. **Agent:** Fetches its own jobs; checks signature, expiry and that the job is for this device (security check) → yes: go to step 18; no: go to step 17.
17. **Agent:** Job refused; the agent executes nothing and reports refused
18. **Agent:** Runs the job and reports; RivetIT hides secrets and caps the output → go to step 9.
19. **You:** Administrator revokes or retires a device: queued jobs are cancelled, its next check-in is refused as revoked
