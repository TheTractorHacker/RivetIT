The in-app zip restore (restore_admin_zip.sh). The server-archive restore (restore.sh) has the same dump, account and test-import checks, but checks the archive tag before decrypting instead of unpacking a zip. Failures at the first seven checks leave live data untouched. A failure in the import or in unpacking uploads.zip happens after the database is changed.

1. **You:** Run restore_admin_zip.sh as root with --confirm-restore → go to step 2.
2. **RivetIT:** Only with --admin-user: is this an active Administrator with the right password? (the script needs --passphrase-file or --admin-user) (security check) → yes, or not used: go to step 3; no: go to step 13.
3. **RivetIT:** Unpack the zip into a private folder, refusing absolute paths and escapes out of the folder (security check) → all safe: go to step 4; rejected: go to step 13.
4. **RivetIT:** Does the signature over every file match the settings key? (security check) → match: go to step 5; unsigned, changed or no key: go to step 13.
5. **RivetIT:** Is the restore account limited to the application's own database? (RIVETIT_RESTORE_ALLOW_PRIVILEGED=1 continues with a warning) (security check) → yes: go to step 6; no: go to step 13.
6. **RivetIT:** Does every statement in db.sql pass the strict allowlist? (security check) → pass: go to step 7; refused: go to step 13.
7. **RivetIT:** Test-import the dump on a private temporary server (can be skipped) → imports cleanly: go to step 8; fails: go to step 13.
8. **RivetIT:** Take a safety backup of the current data → go to step 9.
9. **Database:** Drop the old tables and import db.sql (a failure here can leave a partial database) (stored data) → go to step 10; import fails: go to step 12.
10. **RivetIT:** Unpack uploads.zip with the same checks and replace the uploads folder (rsync --delete: files added since the backup are removed) → go to step 11; uploads rejected: go to step 12.
11. **RivetIT:** Restore complete
12. **RivetIT:** Stop with a message. The database may be partly or fully replaced: restore the safety backup before starting the application
13. **RivetIT:** Stop with a message. The live database and uploads are still untouched
