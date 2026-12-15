Most record types have two steps, Archive (hides, reversible) and Delete (permanent). Assets add a Trash step with a 30-day timer. Knowledge Base articles are archived by their Delete button.

1. **You:** Choose Archive, Move to Trash or Delete on a record → go to step 2.
2. **RivetIT:** Does your role have the needed level (Modify for archive, Full for delete) and the department? (security check) → no: go to step 3; yes: go to step 4.
3. **RivetIT:** Refused
4. **RivetIT:** Which action? → archive: go to step 5; asset delete: go to step 7; permanent delete: go to step 12.
5. **Database:** Archive: stamp the record with an archived time; it leaves normal lists → go to step 6.
6. **You:** Restore clears the stamp and the record is back in the lists (some links or sign-in methods are not restored, see the table)
7. **Database:** Asset delete: move to the Trash and start a 30-day timer → go to step 8; after 30 days: go to step 9.
8. **You:** Restore from the Trash within 30 days (a revoked agent stays revoked)
9. **Cron:** Daily job: revoke the asset's agent through remote management → go to step 10.
10. **RivetIT:** Is there no live agent, or could it be revoked? → no: go to step 11; yes: go to step 12.
11. **RivetIT:** Keep the asset, show 'waiting: reason', try again the next day → go to step 9.
12. **Database:** Delete permanently: row and dependent rows removed; cannot be undone → go to step 13.
13. **Database:** The Activity log keeps a line about who did it (until log retention removes it) (stored data)
