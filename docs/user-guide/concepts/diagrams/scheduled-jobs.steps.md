The main job fires every 5 minutes as installed. Separate system cron lines start the other scripts on their own schedules; those use the same lock idea but each has its own checks.

1. **Cron:** The server clock starts the main cron script as the web server user → go to step 2.
2. **Redis:** Is another copy of this job still running? (lock held) → yes: go to step 3; no: go to step 4.
3. **RivetIT:** Print 'already running' and stop quietly
4. **RivetIT:** Is Enable Cron Job switched on in Settings? → no: go to step 5; yes: go to step 6.
5. **RivetIT:** Print 'Cron is not enabled' and stop; nothing else runs
6. **Database:** Housekeeping: delete expired links, old notifications, old queued mail and sign-in records → go to step 7.
7. **RivetIT:** Work through up to 50 queued jobs for at most 25 seconds (webhooks, rule actions) → go to step 8.
8. **Database:** Retention: delete log rows older than your Log retention and Audit trail retention → go to step 9.
9. **RivetIT:** Run each section in turn: alerts, recurring tickets, auto-close, backups, syncs, rules → go to step 10.
10. **RivetIT:** Did one section or row fail? → yes: go to step 11; no: go to step 12.
11. **RivetIT:** Write the error to the App log and carry on with the next section → go to step 12.
12. **RivetIT:** Write the daily ticket snapshot, run reports, CRM and task reminders, catalog approvals, then the asset Trash clean-up → go to step 13.
13. **RivetIT:** Write 'Cron executed successfully' to the App log; the Scheduled jobs page shows it → go to step 14.
14. **Redis:** Release the lock when the script ends (or it expires after 30 minutes)

*Note: Without Redis there is no lock: two overlapping runs can both go ahead.*
