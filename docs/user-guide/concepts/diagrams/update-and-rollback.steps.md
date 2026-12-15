Docker installs do not use update.sh: they pull the code and rebuild the containers.

1. **You:** As root, run update.sh from the root-owned copy of the tooling → go to step 2.
2. **RivetIT:** Is the script running from the root-owned copy? (security check) → yes: go to step 3; no: go to step 6.
3. **RivetIT:** Take the encrypted backup first (or you confirm you have none) → go to step 4.
4. **RivetIT:** Backup written and its database dump passes the restore check? (security check) → yes: go to step 5; no: go to step 6.
5. **RivetIT:** Is .git owned by the update user, not group-writable, with no command-running settings? (security check) → yes: go to step 8; no: go to step 6.
6. **RivetIT:** Update stops before any change to the code
7. **RivetIT:** Update stops: the pull or composer failed, database migrations were NOT run
8. **RivetIT:** Fast-forward the code to the release channel branch, then refresh PHP packages → failed: go to step 7; ok: go to step 9.
9. **Database:** Apply every pending database step, then RivetCore migrations (stored data) → ok: go to step 12; failed: go to step 10.
10. **RivetIT:** A step failed: code is new, database may be behind → fixable: go to step 11; not fixable: go to step 17.
11. **You:** Fix the cause, then re-run the database step (update_cli.php --update_db, safe to repeat) → go to step 15.
12. **RivetIT:** Make sure Redis is set up, reload PHP-FPM → go to step 13.
13. **RivetIT:** Dry-run check of web routes; if out of date it only prints a command, nginx is never changed → go to step 14.
14. **You:** Optional: refresh the root-owned tooling from a commit you name, with --trust-commit → go to step 15.
15. **You:** Does /health/ready.php answer ready? → yes: go to step 16; no, and no fix: go to step 17.
16. **RivetIT:** Update done
17. **You:** Rollback: restore the pre-update backup with restore.sh --confirm-restore

*Note: The restore replaces the database and uploads, not the code. Putting the older code back is a manual git step.*
