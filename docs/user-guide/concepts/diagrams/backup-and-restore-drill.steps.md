Top half: the root-only encrypted backup (backup.sh, about 02:30 server local time). Bottom half: the restore drill for those archives (restore_drill.sh, about 03:30 server local time). The in-app zip backup has its own, shorter path and its own nightly drill (cron at 03:45); see the page text.

1. **Cron:** Timer starts backup.sh as root (about 02:30 server local time, up to 10 minutes random delay) → go to step 2.
2. **RivetIT:** Refuse unless the tooling is root-owned and the passphrase file is owner-only (security check) → go to step 3.
3. **Database:** Dump the database as one consistent snapshot into a root-only staging folder → go to step 4.
4. **RivetIT:** Would the restore tools accept this dump? (security check) → yes: go to step 6; no: go to step 5.
5. **RivetIT:** Run ends in failure (exit 5 refused, exit 6 check unfinished); a refused archive is marked unrestorable → archive is still written: go to step 6.
6. **RivetIT:** Bundle dump, manifest, table snapshot and uploads/ into one archive → go to step 7.
7. **RivetIT:** Encrypt with the passphrase and add an integrity tag; file is root-only (security check) → go to step 8.
8. **Disk:** backup-*.tar.gz.enc, its .sha256 and a separate .settings-key file (stored data) → go to step 9.
9. **Off-site:** If configured: copy archive and checksum, verify size, apply retention (outside service) → go to step 10.
10. **RivetIT:** Record the run on the Backups page; a failure or stale backup raises an alert → about an hour later: go to step 11.
11. **Cron:** Timer starts restore_drill.sh as root (about 03:30 server local time, up to 5 minutes random delay); it drills the newest archive present → go to step 12.
12. **RivetIT:** If a .sha256 file is present, does the checksum match? Is the integrity tag valid (verified before any byte is decrypted)? (security check) → yes: go to step 13; no: go to step 20.
13. **Database:** Decrypt privately; the drill account imports into scratch drill_date_enc and runs the checks; the import is timed → go to step 14; import or dump check fails: result is error: go to step 17.
14. **RivetIT:** Does any check fail? → no: go to step 15; yes: go to step 16.
15. **RivetIT:** Result so far: pass or warn → go to step 17.
16. **RivetIT:** Result so far: fail → go to step 17.
17. **RivetIT:** Drop the scratch database and delete the work files (security check) → go to step 18.
18. **RivetIT:** Did the cleanup work? → yes: go to step 20; no: go to step 19.
19. **RivetIT:** Cleanup failed: a pass or warn becomes fail → go to step 20.
20. **RivetIT:** Record the result with the restore time; a fail raises the restore_drill.failed alert → go to step 21.
21. **RivetIT:** restore_drill.sh shreds the decrypted copy when it exits, whatever the result (security check)
