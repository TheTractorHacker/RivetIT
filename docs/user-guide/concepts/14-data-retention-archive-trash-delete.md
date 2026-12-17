# Data retention: Archive, Trash and Delete

What the Archive, Trash and Delete buttons really do for each kind of record, who may use them, whether they can be undone, and what RivetIT removes by itself over time. For administrators.

## In one minute

The words on the buttons are not always what happens. **Archive** hides a record and can be undone with **Restore**. **Delete** is permanent for most records, but for a few it only archives: a Knowledge Base article, a Knowledge Base category and a contract are "deleted" by hiding them. Assets have a third step, the **Trash**, where a deleted asset waits 30 days before RivetIT removes it for good.

Roles decide who may do what: **Modify** is enough to archive and restore; **Full** is needed to delete. A private to-do on **My to-do** is a task that belongs to one person; it is deleted for good by its owner and is not part of the Trash. Separately, RivetIT deletes old log rows, old queued mail and similar housekeeping data on a timer, using the retention numbers an administrator sets. Records you work with (tickets, documents, credentials) are never removed by a timer, except an asset left in the Trash for 30 days.

## How it works

![A flow chart: a permission check, then Archive stamps the record and Restore clears it; an asset delete goes to the Trash for 30 days and a daily job revokes its agent and deletes it, trying again the next day if the agent cannot be revoked; a permanent delete removes the record and cannot be undone](diagrams/data-retention-and-deletion.png)

<details><summary>Where this comes from in the code</summary>

| Step | Code |
|---|---|
| 2 | agent/post/*.php, calls to enforceUserPermission (level 2 for archive, 3 for delete) and enforceClientAccess |
| 5, 6 | agent/post/document.php and others, the archive_* and restore_* handlers (a time stamp such as document_archived_at) |
| 7, 8 | includes/rmm_asset_lifecycle.php, function rivetAssetLcApply; agent/post/asset_trash.php |
| 9, 10, 11 | cron/asset_trash.php; includes/asset_trash.php, function rivetAssetTrashRun |
| 12 | includes/rmm_asset_lifecycle.php, function rivetAssetLcDeleteRow; agent/post/client.php and similar delete_* handlers |
| 13 | function logAction in the same handlers; cron/cron.php (log retention) |

</details>

### The same flow as text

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

## Details

Levels below are the role permission levels: **Read**, **Modify**, **Full** (see [Permissions](02-permissions-who-can-do-what.md)). Every action also needs access to the record's department.

### Archive, Restore and Delete by record

| Record | Archive | Restore | Delete | Can it be undone? |
|---|---|---|---|---|
| Asset | Modify. Hides it; the agent keeps working. After 30 days archived, the daily job retires the agent | Modify. A retired or revoked agent does not come back | **Move to Trash** needs Full; see the Trash below | Archive and Trash: yes. Permanent delete: no |
| Department | Modify | Modify | Full, on an archived department only (button), name typed to confirm. Removes the department and its people, assets, documents, files, credentials, tickets and uploads. Refused if it has training records | No |
| Person (contact) | Modify | Modify | Full. Button only when **Allow permanent deletes of archived records** is on. Also removes the plain portal login. Refused if the person has training records | No |
| Location, printer, network drive, software licence | Modify | Modify (no restore found for software) | Full. Button only when **Allow permanent deletes of archived records** is on | No |
| Ticket | Not offered (a ticket cannot be archived) | n/a | Full. The single **Delete** removes only a ticket that is not closed and does nothing for a closed one. Removes replies, attachments, watchers, chat and tasks | No |
| My to-do item (private task) | Not offered | n/a | Its owner only: the task pop-up, and **Clear done** on the List view for finished items. Removes the to-do with its subtasks, checklist, comments and files. Administrators cannot see or delete another person's to-do | No. There is no Trash and no archive, and no timer removes a to-do |
| Ticket reply | Modify. Hides the reply | none found | Modify. Removes the reply and its attachments | Archive: no restore found. Delete: no |
| Document | Modify. Also removes its links to people, assets, software, vendors, services and files | Modify. The links are not restored | Full. Removes the document, all versions and uploaded files. A single version: Full | Restore brings the text back, not the links. Delete: no |
| Credential, domain, certificate, network, rack, project | Modify | Modify | Full | Delete: no |
| Vendor | Modify | Modify | Full (department vendors: Clients module; company-wide vendors: Financial module). Button only when **Allow permanent deletes of archived records** is on | Delete: no |
| File | Modify | Modify | Full | Delete: no |
| Price quote | Modify | Modify | No whole-quote delete found; items can be removed | Yes |
| Contract | The **Delete** button archives it (Modify) | none found | none | Not from the app |
| Knowledge Base article | Staff **Delete** (Full) archives it | Administrator, on the Archived articles page | Administrator only, archived articles only: removes text, versions and attachment files | Restore: yes. Permanent delete: no |
| Knowledge Base category | **Delete** (Full) archives it; its articles move to Uncategorized | none found | none | Not from the app |
| User (technician login) | Administrator. Scrambles the password, disables the login, ends API tokens, passkeys, remember-me and MCP grants, reassigns open tickets | Administrator. Sets a role and optionally a new password; old passkeys and tokens stay gone | None in the app | Restore: yes, but the sign-in methods must be set up again |
| Role | Administrator. Refused while active users have it, and for the last administrator role | Not found | none | n/a |

The Delete buttons for people, locations, printers, network drives, software and vendors are hidden unless an administrator turns on the setting; the server itself checks the role level and department, not the setting. See [Log retention and permanent deletes](../81-sign-in-security-and-single-sign-on.md#log-retention-and-permanent-deletes) and the [settings reference](../reference/04-users-roles-and-security-a.md#allow-permanent-deletes-of-archived-records).

### To-do items

Items on **Work → My to-do** are stored as tasks owned by one user. Deleting one, or pressing **Clear done**, removes it at once with its subtasks, checklist, comments and attached files. It does not go to a Trash, and no setting or timer removes to-dos by themselves, so finished items stay until their owner clears them. The items of the first to-do list were copied across once by the 2.6.257 database update; the old rows were left in place and are no longer used, so deleting a to-do does not touch them. See [Your own to-do list](../20-projects-and-tasks.md#your-own-to-do-list).

### The asset Trash

- **Delete** on an asset (**Move to Trash**, Full) hides it and starts a fixed 30-day timer. The 30 days are not a setting.
- **Restore** from the Trash (Full) puts it back as an active asset. Its agent is not brought back if it was retired or revoked; the computer must enrol again.
- **Delete permanently** (Full) asks for the asset name. It revokes the agent first. From the Trash page you can act on up to 200 selected assets, and the permanent delete needs the word DELETE typed.
- Every day the main cron job: (a) retires the agent of an asset archived for 30 days and not in the Trash; (b) revokes the agent of an asset in the Trash for 30 days and deletes the asset with its interfaces, links, notes and history.
- It fails safe. If the asset still has a live computer agent and remote management is off (or the agent cannot be revoked), nothing is deleted; the Trash shows "waiting: reason" and the job tries again the next calendar day. An asset with no live agent is deleted on schedule regardless. It handles up to 100 assets per pass per run. Tickets that mention the asset stay.
- Each automatic action is written to the activity log; a refusal is written to the App log. No notification is sent.

Page and menus: [Assets](../32-assets.md#asset-trash).

### What RivetIT deletes by itself

Run by the main cron job (see [Scheduled jobs](12-scheduled-jobs.md)), only while **Enable Cron Job** is on.

| Data | Kept for | Set by |
|---|---|---|
| Activity log, App log, sign-in log, event-rule run log | **Log retention** (default 90 days; 0 keeps forever) | Settings, Security or Compliance |
| Audit trail | **Audit trail retention** (default 365; 0 keeps forever; 1 to 89 is raised to 90). A compliance preset raises both numbers to its minimum (365 days; HIPAA 2190). Also never shorter than the execution audit period of endpoint jobs | Settings, Compliance |
| Webhook delivery log and finished background jobs | Log retention | Same as activity log |
| Event-rule once-only markers | Twice the log retention | Same |
| Old queued webhooks (delivered or failed) | 30 days | fixed |
| Dismissed notifications | 90 days after dismissal | fixed |
| Queued email (any status, including unsent or retrying) | 90 days after it was queued | fixed |
| Mail intake: stuck "pending" counters; alert de-duplication rows | 30 days; 90 days | fixed. Quarantined mail stays until an administrator dismisses it |
| Remember-me tokens | The remember-me expiry setting (at least 30 days) | Settings, Security |
| Sign-in sessions list | Rows that ended or went quiet over 30 days ago | fixed |
| Sign-in address recognition | 31 days after the last sign-in, and with the account | fixed, whatever log retention says |
| Share links | Removed once expired or their view limit is used | per link |
| Password reset tokens | Cleared on every main run | fixed |
| Domain history | Newest 25 entries per domain | fixed |
| Device metrics | Raw 14 days, hourly 90 days, daily kept forever (defaults; settings exist) | Device metrics settings |
| Backups | The newest N backups (1 to 90) | **Keep last N backups** |

Audit rows are removed oldest first, so the hash chain still verifies (see [The audit log and the hash chain](06-audit-log-and-chain.md)). Compliance snapshots are never removed by retention.

### Who can change it

Roles decide archive and delete rights (Administration, Roles). Administrators set retention numbers, the permanent-delete switch and run the KB archive page. Nobody can change the 30-day asset Trash period.

### What goes wrong

| Symptom | Cause |
|---|---|
| "I deleted a Knowledge Base article but it is still on disk" | Staff Delete only archives; an administrator removes it for good |
| An asset sits in the Trash past 30 days with "waiting" | The asset still has a live agent and remote management is off, or the agent could not be revoked; fix and it is retried next day |
| Single ticket Delete does nothing | The ticket is closed |
| A deleted department "cannot be deleted" | It has training records; archive it |
| An old log entry I need is gone | It is older than the retention number; deletion is permanent |

## Related guides

- [Assets](../32-assets.md#asset-trash)
- [Knowledge base](../30-knowledge-base.md#archive-or-delete-an-article)
- [Audit, compliance and trust](../82-audit-compliance-and-trust.md#choose-how-long-records-are-kept)
- [Scheduled jobs](12-scheduled-jobs.md)
- [The audit log and the hash chain](06-audit-log-and-chain.md)
