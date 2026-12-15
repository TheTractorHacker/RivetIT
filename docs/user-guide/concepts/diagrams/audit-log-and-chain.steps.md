Left: recording and sealing. Right: the daily check. Retention can remove the oldest entries; the chain accepts that and treats any other missing entry as a break.

1. **RivetIT:** Something worth recording happens: a sign-in, a setting change, a credential reveal, a key change → go to step 2.
2. **RivetIT:** Make the summary one line (control characters removed) → go to step 3.
3. **Database:** Try for a named lock (up to 3 seconds) so entries are sealed in order; if it cannot be had, the write goes ahead and cron seals the row later → go to step 4.
4. **Database:** Add the entry to the audit trail: who, what, when, address, request id (stored data) → go to step 5.
5. **RivetIT:** Seal it: hash of the previous entry's hash plus this entry's fields, keyed from the settings key (security check) → go to step 6.
6. **RivetIT:** Optional: copy the sealed entry to a JSON-lines file and syslog (outside service) → go to step 7.
7. **Cron:** Every cron run seals any entry no writer sealed (when sealing is on, as it is by default) → go to step 8.
8. **Cron:** Once a day, or when you press Verify now: read the sealed entries oldest first → go to step 9.
9. **RivetIT:** Is the settings key the one that sealed the chain? (security check) → no: go to step 10; yes: go to step 11.
10. **RivetIT:** Key changed or Key missing: cannot verify, alert raised. Not a tamper finding
11. **RivetIT:** Does every entry point to the one before it and match its own hash? (security check) → no: go to step 13; yes: go to step 12.
12. **RivetIT:** Is the newest entry seen at the last check still there and unchanged? (security check) → no: go to step 13; yes: go to step 14.
13. **RivetIT:** BROKEN at entry number N: alert 'Audit trail tampering suspected'
14. **RivetIT:** Intact: remember the newest entry for the next check → go to step 15.
15. **RivetIT:** After a pass: any unsealed entry older than the newest sealed one? (security check) → yes: go to step 16.
16. **RivetIT:** Alert: unsealed historical entries (after a restore, or an out-of-order insert)
