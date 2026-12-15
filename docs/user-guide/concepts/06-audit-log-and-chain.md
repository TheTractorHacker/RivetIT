# The audit log and the hash chain

What RivetIT records about who did what, and how it shows that the record was not edited afterwards. For administrators, auditors and anyone asked "can the log be tampered with?".

## In one minute

RivetIT keeps two records. The Audit log is the plain activity log. The Audit trail is a structured record of the events that matter most for security: sign-ins, setting changes, credential reveals, key changes and more. Each entry in the audit trail is locked to the one before it with a fingerprint (a hash). If someone edits an entry, deletes one or reorders them, the fingerprints stop matching and RivetIT raises an alert.

The fingerprints are made with a secret derived from the install's settings key, so a person who can write to the database but does not hold the key cannot quietly recompute them. There are honest limits: an administrator with both database access and the key can rebuild the chain. An optional second copy sent to a file or syslog protects against that.

## How it works

![A flow chart of the audit trail: an event is recorded under a lock, sealed with a hash of the previous entry, optionally copied out, then checked daily for key changes, broken links, missing entries and unsealed entries](diagrams/audit-log-and-chain.png)

<details><summary>Where this comes from in the code</summary>

| Step | Code |
|---|---|
| 2 | src/Audit/AuditService.php, method log |
| 3 | src/Audit/AuditChain.php, methods lock and unlock (named lock rivetit_audit_chain) |
| 4 | src/Audit/AuditService.php (core service insert), the audit_events table |
| 5 | src/Audit/AuditChain.php, methods rowHash, seal and deriveKey |
| 6 | src/Audit/AuditSink.php, method write |
| 7 | src/Platform/Nightly.php, method run (called from cron/cron.php) |
| 8 | src/Platform/Nightly.php (daily gate, verifyAuditChain); admin/post/audit_trail.php (Verify now) |
| 9, 10 | src/Audit/AuditChain.php, method verify (audit_chain_mode, audit_chain_key_id); Nightly.php (alert audit_chain.key) |
| 11, 13 | src/Audit/AuditChain.php, method verify (prev_hash link and row hash); Nightly.php (alert audit_chain.broken) |
| 12 | src/Audit/AuditChain.php, methods verify and record (audit_chain_head) |
| 14, 15 | src/Audit/AuditChain.php (late_unsealed); Nightly.php (alert audit_chain.late_unsealed) |
| 16 | src/Audit/AuditChain.php, method record |

</details>

### The same flow as text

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

## Details

### The two records

| | Audit log | Audit trail |
|---|---|---|
| Where | Administration > Maintenance > Activity & diagnostics > Audit log | same group > Audit trail |
| Stored in | the activity log table | the structured events table (with the chain columns) |
| Tamper check | none | hash chain, daily and on demand |
| Kept for | **Activity log retention** (Administration > Compliance; the same value as Log retention under Security; also covers app, sign-in and webhook delivery logs and finished jobs) | **Audit trail retention** (Administration > Compliance) |

0 keeps either one forever.

Two other pages in the same group show other logs (application log and email log); they are not chained.

### What is hashed

Each sealed entry stores the previous entry's hash and its own hash. The hash covers: id, event type, actor, entity type and id, action, summary, metadata, address, browser string, request id and time, plus the previous hash. The first entry links to a block of zeros. With a settings key the hash is an HMAC-SHA-256 keyed from that key; without one it is plain SHA-256. The mode and a short key identifier are saved the first time the chain is used, so a changed key shows as "Key changed" rather than as tampering.

### What the check reports

| Badge | Meaning | What to do |
|---|---|---|
| Intact | Every link and hash matched. | Nothing. |
| BROKEN | An entry was edited, removed or reordered, or an entry verified earlier is gone or changed. The message names the entry number. | Review the Audit trail, compare with the optional file copy, restore from a backup if the change was not yours. |
| Key changed / Key missing | The settings key is not the one that sealed the chain, or there is none. | Restore the old key in `config.php`. This is not a tamper finding. |
| Nothing sealed yet | No sealed entries. | Wait for the next cron run. |
| Not checked yet | No check has run. | Press **Verify now**. |

A separate alert reports entries that sit before the newest sealed entry but were never sealed. That can follow a restore or an entry inserted out of order.

### Limits and settings that change it

- Retention deletes the oldest entries. The chain accepts losing its head this way and starts trusting from the oldest surviving entry; any other missing entry is a break. Cleanup runs with the main cron. A floor applies (the page says 1 to 89 days becomes 90, and a chosen compliance preset can raise it). A retention of 0 keeps the trail forever. See [Preset and retention](../reference/04-users-roles-and-security-b.md#preset-and-retention) and [Audit trail](../reference/04-users-roles-and-security-b.md#audit-trail).
- Sealing is on by default (an internal platform setting `audit_chain_seal_enabled`, not shown on screen); when it is off, nothing is sealed. The lock taken while writing is best effort: if it cannot be had within 3 seconds the entry is written without it, and cron seals the row later. Entries written by another path are sealed at the next cron run or the next event.
- **Copy to a file or syslog** (JSON-lines file, and a syslog switch): off by default. The file must be an absolute path outside the application folder, not a symbolic link, in an existing directory the web server user can write.
- Honest limits: an administrator with database and key access can rebuild the chain; the newest entries are covered only from the moment they are sealed; the check needs the key that sealed the chain.
- Credential reveal limits are counted from this table, so retention below the reveal window is not an issue in practice.
- Not verified: how often the main cron runs on a given install (the seal happens at each run; the check once per UTC day).

### Who can change it

Only administrators see and use the page. Nobody can edit an entry from the app; the page can filter, export CSV (the export itself is recorded), verify now, and save the JSON-lines file path and the syslog switch for the optional copy.

## Related guides

- [Audit, compliance and trust](../82-audit-compliance-and-trust.md)
- [Encryption keys and the credential vault](05-encryption-keys-and-the-vault.md)
- [Keys and escrow](../operators/07-keys-and-escrow.md)
- [Users, roles and security settings reference, part B](../reference/04-users-roles-and-security-b.md#audit-trail)
