1. **You:** Set up a device (Training kiosk level 3); its start link is shown once → go to step 2.
2. **Browser:** Kiosk page keeps the link's token in a protected device cookie → go to step 3.
3. **RivetIT:** Device still valid: not revoked, not expired, asset unchanged? (security check) → no: go to step 4; yes: go to step 5.
4. **RivetIT:** Screen says this device is not set up for training
5. **Employee:** Finds their name (searches are rate limited) and types their PIN → go to step 6.
6. **RivetIT:** Not paused, in cooldown or locked, and PIN matches its stored hash? (security check) → paused or locked: go to step 14; wrong PIN: go to step 7; yes: go to step 8.
7. **RivetIT:** Wrong PIN counted; 5 wrong lock for 15 min, the 10th wrong PIN locks until an admin unlocks → try again (until locked): go to step 5.
8. **RivetIT:** Starts a kiosk session: signed out when idle (3 min) or after 60 min → go to step 9.
9. **Employee:** Works through assigned lessons and quiz; reading time and grading are counted by the server → go to step 10.
10. **RivetIT:** Sign to finish: PIN typed again, plus a finger signature if the course needs it (security check) → yes: go to step 11; no: go to step 15.
11. **Database:** Online-only course: completion record and certificate number saved. Blended course: online part saved, record follows after the class or evaluation. Event added to the hash chain (stored data) → go to step 12; go to step 13.
12. **Employee:** Receipt shown (pending for a blended course); assignment closes when complete; certificate can be checked by its public link
13. **Cron:** Cron jobs (installed by default): every 10 min end stale sessions and expire temporary devices; daily the record chain is verified
14. **RivetIT:** Paused, device cooldown or lock: stopped before any try is charged; wait or ask an admin
15. **RivetIT:** Wrong PIN or too little ink: not signed; try again → try again: go to step 10.
