# Findings decisions (issue #29)

Product decisions taken while closing out the application findings from the user-guide review. In every case the
owner's chosen option was "apply the recommended option". Each entry gives the finding, the options considered, what
was chosen, why, and how to reverse it. The per-item outcome for the whole list is in `FINDINGS-STATUS.md`.

## 1. Automatic system notes no longer log time

- **Finding.** Every automatic ticket note (closed, re-assigned, priority changed, merged, invoice/quote created,
  Outlook sync and so on) inserted `ticket_reply_time_worked = '00:01:00'`, so each one added a billable minute.
- **Options.** (a) Leave it. (b) Write `00:00:00` for automatic notes. (c) Write `00:00:00` and rewrite history.
- **Chosen.** (b). All automatic notes now write `00:00:00`: `agent/post/ticket.php` (22 inserts, including the
  automatic "Ticket re-assigned/unassigned" notes), `api/v1/tickets.php` ("Ticket closed."),
  `cron/outlook_schedule_sync.php`. Time a person types (reply forms, bulk reply/resolve, Log Time, task time) is
  untouched, and the bulk reply/resolve dialogs keep their 00:01:00 suggestion because a person confirms it.
- **Why.** The reports (`functions.php` billable totals, Time by Technician, Department ticket time, client time
  detail) all `SUM(TIME_TO_SEC(ticket_reply_time_worked))`, so a note that did no work must be zero. Zero is also
  already what the RMM, automation-engine and task-undo notes write.
- **Existing data is not rewritten** (no migration). Notes created before this change keep their minute; only new
  notes are zero. An admin who wants history cleaned can, after a backup, run
  `UPDATE ticket_replies SET ticket_reply_time_worked = '00:00:00' WHERE ticket_reply_type = 'System' AND ticket_reply_time_worked = '00:01:00'`.
- **Reverse.** Put `'00:01:00'` back in those inserts.

## 2. Edit schedule is reachable again (`ticket_onsite`)

- **Finding.** `agent/modals/ticket/ticket_edit_schedule.php` (the only writer of `tickets.ticket_onsite`, appointment
  start/end and notes) had no link.
- **Options.** (a) Delete the modal and the column. (b) Restore a link.
- **Chosen.** (b). The ticket page now shows a schedule line (the formatted appointment plus Remote/Onsite, or "Edit
  schedule") and a menu item **Edit schedule**, both opening the modal. Both need Tickets, assets & docs at Modify and
  an open ticket, matching every other ticket edit. The modal itself now also enforces Modify plus department access
  (it only trusted the pop-up map before) and `includes/modal_permissions.php` lists it at level 2.
  `agent/calendar_feed.php` already selects `ticket_onsite` (it labels the event Onsite/Remote when the department
  has no address), so nothing changed there.
- **Why.** The Onsite filter and counter on the ticket list, the quote/invoice dialogs and the delivery-method default
  all read the column; without a writer they were permanently empty.
- **Reverse.** Remove the two links in `agent/ticket.php`.

## 3. RMM vendor warning is shown

- **Finding.** Acknowledging or resolving an alert for a vendor that cannot do it (Sophos, Level) returns
  `vendor_warning`; the UI did not show it properly.
- **Chosen.** A single alert shows a toast ("Updated here, but not synced to the RMM: ..."). A bulk action shows
  ONE summary toast ("... 3 of 12 alert(s) could not be synced ...") and delays the page reload until it has been
  readable. Text is set with `textContent`. Local state is still updated either way (unchanged).
- **Reverse.** Drop `rmmToast`/`rmmVendorSummary` in `agent/rmm_alerts.php`.

## 4. Comet "Auto-create tickets" is now honoured

- **Finding.** `config_comet_auto_ticket` was saved and never read. `includes/comet.php` created a ticket for every
  failed or missed backup regardless.
- **Options.** (a) Remove the checkbox. (b) Make the flag decide.
- **Chosen.** (b). Flag **on**: a failed or missed backup opens ONE ticket (High priority, status by name, same
  assignee rule as every other path). The existing open `comet_backup_alerts` row per device and username is the
  dedupe key, so repeats and the 48-hour missed check never open a second one, and the recovery path (a success job)
  adds the note and closes that ticket as it already did. Flag **off** (the default): the alert row and the in-app
  notification are still created (Backups page, Alerts) with `alert_ticket_id = 0`, and recovery just resolves the
  alert.
- **Behaviour change to be aware of.** Installs that never ticked the box were getting tickets anyway; they now get
  alerts only until an admin ticks **Auto-create tickets** under Settings > Integrations > Comet (the label now says
  so). This is the one place "off" is not identical to the old behaviour, because the old behaviour made the checkbox
  meaningless. Cron now also reads `config_comet_auto_ticket` (it builds its own settings variables).
- **Reverse.** In `comet_process_job()` and `comet_check_missed_backups()`, call `comet_create_alert_ticket()`
  unconditionally.

## 5. `/api/v1/metrics-ingest` stays unreleased

- **Finding.** `api/v1/metrics_ingest.php` exists with no route, no token table and no UI.
- **Chosen.** Keep it unreleased and unwired. The handler header and `docs/API.md` ("Not available yet") say so. No
  metric tables, routes or settings were touched; the endpoint agent being built separately decides how to report.
- **Reverse.** Wire the route in `api/v1/index.php` above the pre-auth body read (see the handler header), add the
  `device_metric_tokens` table through a migration, and move the doc entry into the endpoint tables.

## 6. Custom fields are labelled "Stored only"

- **Finding.** `admin/settings_custom_fields.php` stores fields that no record page displays.
- **Chosen.** No new behaviour. The page opens with a warning "Stored only: not shown on records yet", the Settings
  hub card says the same, and the page is in the Settings side-nav open-list (it already was, so the group stays open
  and highlighted). It stays reachable from the hub and settings search.
- **Reverse.** Remove the alert and the hub text once records render the fields.

## 7. A kiosk-only role can use Devices & PINs

- **Finding.** `itflow_limited_home_for()` sends a role with only `module_training_kiosk` to Devices & PINs, whose
  guard (`Access::pageGuardKiosk`) also required Training Read, and the Training JSON router required it for every
  action.
- **Chosen.** `pageGuardKiosk($min)` now needs Training switched on and `module_training_kiosk >= $min`, nothing else
  (pure rule: `Access::kioskDecision`). The router lets the `kiosk_admin.php` actions through on
  `module_training_kiosk >= 1` (`Access::apiKioskRoute`); every handler still applies its own `apiKiosk()` level, and
  `trainerPinAdminSet` is still Administrator-only. Every other route and every other page guard is unchanged
  (Training >= 1 as before). Covered by `tests/findings_round.php`.
- **Reverse.** Restore `pageGuard(1)` in `pageGuardKiosk` and the single `Access::api(1)` in the router.

## 8. Session length labels state the effective values

- **Finding.** The code enforces a 30-day minimum (`includes/session_init.php`, `includes/load_global_settings.php`);
  the stored defaults are 480 minutes and 3 days.
- **Chosen.** Enforcement untouched. The Security settings page shows the value in effect, adds the unit, and the
  help text says that lower values (including the old stored defaults 480 and 3) are raised to 30 days, with a 90-day
  ceiling on the session. The column defaults in `db.sql` are left alone (changing them needs a migration for no
  behavioural gain).
- **Reverse.** Remove the two help lines in `admin/settings_security.php`.

## 9. Calendar "Repeat" removed

- **Finding.** The Repeat select was disabled, posted nothing useful and `calendar.php` never expanded repeats.
- **Chosen.** The control is gone from the add and edit dialogs, and the handlers no longer write `event_repeat`.
  The column and existing values are untouched (previously every save wrote `0` over it).
- **Reverse.** Restore the select, `$repeat` in `event_model.php`, and the `event_repeat = '$repeat'` writes in
  `agent/post/event.php`; implementing repeats would also need expansion in the calendar feed.

## 10. Permanent deletes can be switched on

- **Finding.** `config_destructive_deletes_enable` gates the Delete buttons on people, locations, printers, network
  drives, software and products, but nothing wrote it.
- **Chosen.** A switch under Administration > Settings > Security > "Permanent deletes", with a red warning. Saved
  through the existing security handler, only when the form carries its marker (a partial post cannot switch it off),
  default off, and each change is written to the audit log. The Delete buttons already test the setting on page load.
- **Reverse.** Remove the switch and the handler block; the column stays.

## 11. Company-wide vendors stay Financial-only (SUPERSEDED by 13)

- **Finding.** Vendors that belong to no department need `module_financial` (Modify) to add or edit
  (`agent/post/vendor.php`), while department vendors follow the department and Tickets, assets & docs permissions.
- **Chosen.** Keep as is. Only the guide wording changed (`docs/user-guide/01-getting-started.md`,
  `12-administration-users-and-security.md`).
- **Permissions note.** A role that should manage company-wide vendors needs Financial at Modify; deleting needs
  Financial at Full. Department vendors need Departments at Modify and department access. Reverse: change the
  `enforceUserPermission('module_financial', ...)` branches in `agent/post/vendor.php`.

## 12. Decided "no change"

| Finding | Decision | Reason |
|---|---|---|
| No UI moves a person to another department | No change (SUPERSEDED by 14) | People move between departments only through People Import, deliberately: a move changes who can see the person, their assets and tickets, so it is an audited bulk operation, not a field on the edit form. |
| Technician role has no Reporting or Knowledge Base rows | No change | The built-in Administrator and Technician roles are protected and migrations must not change their permissions (module-only logins stay contained). Admins grant those modules by creating or copying a role. |
| `admin/category.php` opens on the Expense tab | No change | The default tab is kept. |

## Verified and not a bug

- **"Portal-created documents store a contact id in `document_created_by`."** In the portal `$session_user_id` is the
  signed-in portal account's own `users.user_id` (`client/includes/check_login.php` loads `users` by it; portal
  tickets use it for `ticket_created_by` the same way), never a contact id. The agent views join `users` on it and so
  show the portal account's name. Guarded by a test; no code change.

## 13. Company-wide vendors: Support manages them, Finance keeps the money data (supersedes 11)

- **Finding.** Vendors that belong to no department needed `module_financial` for details, add and edit, although the
  Vendors page itself only needs Tickets, assets & docs.
- **Chosen (issue #29 leftovers, rc2-i29).** One rule in `functions.php` (`enforceVendorPermission`): a department vendor
  follows Departments + department access, as before; a company-wide vendor needs Financial OR Tickets, assets & docs at
  the same level for Read (level 1) and Modify (level 2: add, edit, archive, restore, add from template). Delete (level 3),
  the vendor CSV export, and the **account number** stay Financial-only. The account number is hidden from the list, the
  list search, the details dialog and the add/edit forms for roles without Financial, is never stored when such a role
  adds a vendor, and is kept as stored when such a role edits one (a forged value is ignored).
- **Why.** Vendors are reference data every technician needs; the account number is the only finance-sensitive field.
- **Reverse.** Make `vendorCanManageCompanyWide()` return only the `module_financial` test.

## 14. Move department is a dialog, audited, through the lifecycle event (supersedes the "No change" row in 12)

- **Finding.** Only People Import could move a person to another department.
- **Chosen.** Row menu **Move department** on People (Departments at Modify and access to BOTH departments, destination
  active). In one step: the person's department changes; they stop being the old department's primary contact; their
  location is kept only if the new department can use it (own site or a shared one); their devices and licence seats in the
  old department are unassigned by default (a box keeps them) and stay in the old department; tickets, notes and credentials
  stay where they were created. The move is an audit-log line and is compared with the before-snapshot through
  `LifecycleEvents::afterChange`, so `employee.transferred` (webhooks, event rules, the transfer workflow) is raised exactly
  as for a contact edit or import, when Employee workflows auto-start is on.
- **Why.** The earlier reason (a move changes who can see the person and their assets) is exactly what the dialog states
  and handles; an unaudited field on the edit form is still not offered.
- **Reverse.** Remove the `move_contact_department` handler in `agent/post/contact.php` and the row-menu entry.

## 15. Accepted limitations of the sign-in and token-endpoint throttles (red-team rounds 13 to 15)

- **Finding.** Several throttle properties were reported as exploitable only by a neighbour on the same network, or only at a cost that is deliberately bounded.
- **Chosen (accepted, documented, not changed).**
  - *Shared /64.* IPv6 clients are throttled and locked out per /64 (web sign-in, the token endpoints). A hostile host in the same /64 can make sign-in wait for everyone in it. An allow-listed API client that names ONE address (a bare address, `/32` or `/128`) is throttled per exact address; a listed range shares the bucket (see "Allow-listed clients" below; help text under "Allowed IP addresses / CIDR" on the key dialogs, `docs/API.md`).
  - *No install-wide verify ceiling (see "Install-wide token CPU" below).* Total verify work is bounded only per source slice and by the database-counted per-address and per-client failure rows, not install-wide.
  - *Timing linkage on a refused sign-in.* The silent-refusal path does extra work (recognition lookup, a throttled log row, an audit event, a notification) that a normal failure does not, so its latency differs. The leak is confined to the caller's own address bucket.
  - *Owner lockout from unrecognised networks.* An attacker who spends a real account's 60 failed web passwords (or 10 second-factor codes) per 5 minutes from other addresses delays sign-in from addresses that account has not used before; recognised addresses keep their own limits. A break-glass unlock (an e-mailed one-time link or an administrator action) is not built.
  - *Shared address bucket.* Anyone sharing an office NAT or a /64 who types your e-mail 10 times from that address can make your sign-ins from it wait up to 5 minutes.
  - *API sign-in dummy hash.* A 429 and the verify time on the mobile endpoints use one fixed dummy hash, so the cost can differ from a real bcrypt account by a small amount of time.
  - *Redis-down mobile sign-in.* `/api/v1/auth` (the mobile staff sign-in) uses a small local counter plus the database-counted failure gate while Redis is down (IT-RT14; it used to answer 429). `/api/v1/portal_auth` (the employee API) still fails closed: it answers 429 until Redis is back. Web sign-in is not affected.
  - *Allow-listed clients.* Only an allow-list entry that names ONE address (a bare address, `/32` or `/128`) gets a throttle of its own, on its exact address. A host inside a listed range (`10.0.0.0/24`, `2001:db8:1::/64`) still shares the IPv4 address or IPv6 /64 bucket and its lockout with its neighbours.
  - *Recognised-address relief.* Once an address is locked out, a recognised owner is still let through to the account's own limits. The relief is a per-(address bucket, typed e-mail) budget (20 per 10 minutes), so someone who shares the bucket, knows the owner's e-mail and has already tripped the address lockout can spend that budget and delay the owner's sign-in from that shared address for up to 10 minutes. It guesses nothing and gives no access; the account's own failure ceilings still apply. The same relief makes a locked-out address answer 401 or 429 differently depending on whether the typed e-mail has signed in from this bucket in the last 30 days: the leak stays inside the caller's own bucket.
  - *Install-wide token CPU.* Every attempt at `/api/v1/auth`, `/api/v1/portal_auth`, `/api/v1/oauth/token` (Integration Token, bcrypt), `/oauth/token` (MCP), `/oidc/token` and the web and portal sign-in POSTs runs one bcrypt or Argon2 verify, and the per-source and per-client ceilings do not bound the total work of a DISTRIBUTED caller (many /64s). The failure rows that the database-counted ceilings read have their own install-wide ceiling of 4000 per window (counted OIDC rows are not exempt from the row budgets; they have a family of their own). Mitigation for a distributed caller is OUTSIDE the application: a Cloudflare (or other edge) rate-limit rule keyed on the whole site for those paths, or an nginx `limit_req` zone with a CONSTANT key (for example `limit_req_zone $server_name zone=rivetit_verify:1m rate=20r/s`). NOTE: the managed routes file (`deploy/apply-web-routes.sh`) currently only accepts the shipped `itflow_login` zone, which is keyed per address and so does not bound a distributed caller; a constant-key zone has to go in a hand-maintained include until the validator allows it (tracked for the deploy lane). An in-app install-wide verify semaphore is deferred (decision 16).
- **Why.** Each is bounded (5-minute windows, per-address buckets, database-counted ceilings), none yields access, and removing it would need either account existence to be visible or a second authentication channel.
- **Reverse.** See `docs/REDIS.md` (Redis-down posture) and `includes/redis_guards.php` (budgets).

## 16. Deferred and accepted at launch (red-team round 15 and 16)

Each item: what, who owns the follow-up, why it is acceptable for the 2027-01-01 launch, how to reverse or finish it.

- **DST double-count in the guard windows (`rivetGuardNow`).** Database-counted windows are read in server local time, so at the autumn fall-back an hour of rows counts twice (a window briefly reads fuller), and at the spring-forward (2027-03-14, after launch) a window reads empty for up to an hour. Owner: platform. Acceptable: a one-hour wobble twice a year, in the cautious direction in the autumn. Finish: a UTC timestamp column for the guard and log rows (a migration after 2.6.239, held on purpose). Reverse: nothing to reverse.
- **The backup-time restorability check skips DEFINER and privilege checks.** The check proves the dump imports and passes the filter; the filter REFUSES (it does not strip) a DEFINER that is another account than the one the restore runs as (`deploy/lib/sql_dump_filter.php`, given `--current-user`), and the in-app backup can only log a foreign DEFINER because it does not know the restore account. So an operator who restores a dump whose objects carry another account's DEFINER is stopped by the restore tools and must run the restore as that account, or as a server-wide account with `RIVETIT_RESTORE_ALLOW_PRIVILEGED=1` (see docs/RECOVERY_RUNBOOK.md). The DEFINER-stripping copy of the restore drill (beta only, commit 16cd30069) is not part of this branch. Owner: deploy lane. Finish: run the import as a restricted user in the check, or merge the strip.
- **No re-mail after a department move.** A pending approval e-mail is not re-sent to the new department's contacts after a ticket is moved; the approval is withdrawn or stays with the old recipients (see the sign-off rule). Owner: tickets. Finish: re-ask from the ticket after the move.
- **Approvals list and withdraw screen for project-only tasks.** Tasks that belong to a project but to no ticket have no approvals list in the UI; they can be answered or withdrawn from the task itself. Owner: projects.
- **Off-site retention prunes by age only** (it does not look at the `.unrestorable` marker), and the setup wizard's PHP import is not `time_zone`-pinned (the restore tools are). Owner: deploy lane.
- **Kiosk name search is install-wide.** `PreauthActions::search` lists the eligible people (name, department, title when names are duplicated) of EVERY department to an enrolled device, 8 per query, 2000 per device per day and 300 per minute system-wide: a training kiosk is a shared sign-in screen at which any eligible person must be able to find themselves, whichever department the device was enrolled for. A department-scoped administrator who enrolls a device can therefore enumerate eligible names by redeeming its code. Accepted because the data (a display name and a department) is what the kiosk screen shows to anyone standing at it, and the rate caps bound enumeration. Reverse: filter the query on the device's `kiosk_default_client_id` when it is above zero (departments that share a kiosk would then be hidden from each other).
- **A contact's one-word name survives in department log rows after anonymisation.** `agent/post/contact.php` redacts a one-word name only in log rows about that contact (otherwise a name like "Ed" would corrupt other people's rows). Owner: contacts. Accepted: agent-only audit text; reverse: widen the match for names of at least 4 letters.
- **Install-wide bcrypt CPU** (decision 15): no in-app semaphore at launch; the edge rate-limit above is the control.

## 17. Accepted and deferred after red-team round 16 (decided in round 17)

Each item: what, why it is acceptable for the 2027-01-01 launch, how to finish or reverse it. Nothing here gives access; each is a limit on availability, on audit detail or on a convenience.

- **Daily anonymous crash-report budget (2000 per day, install-wide).** Once spent, anonymous crash reports are refused for the rest of the 24-hour window (the window is fixed, not sliding); signed-in callers have their own budget of 30 per 5 minutes and are never refused by it, repeats of one stack are answered and dropped without spending it, and the first refusal writes a `mobile_crash` warning (at most one per 10 minutes). Accepted: lost telemetry, not lost access. Finish: a sliding window or hourly slices.
- **Recognised-address relief can be spent by a co-located stranger** (a stranger on the same address bucket who knows the owner's e-mail can send 20 attempts per 10 minutes naming it and delay the owner's sign-in from that shared address for up to 10 minutes), and **the relief is an existence oracle inside the caller's own bucket** (a locked-out address answers differently depending on whether the typed e-mail has signed in from this bucket in the last 30 days). Both are decision 15 ("Recognised-address relief"). Finish: count only attempts that failed against a real account.
- **Dynamic client registration (`oauth/register.php`).** Only a successful registration spends the install-wide 60 per hour budget; two address networks that register 30 clients each in an hour use it up and block new ANONYMOUS registration for the rest of the hour (existing and administrator-registered clients are unaffected). A concurrent burst can overshoot the budget by the number of requests in flight. Accepted. Finish: count the per-address success cap per /64.
- **Silent account refusal on the mobile sign-in.** The owner of an account that is being guessed from other addresses is refused from an unrecognised address for a few minutes and is told "Invalid credentials" (a neutral message would reveal that the account exists). No break-glass unlock exists (decision 15). The Android app maps a 403 `mfa_required` and a 429 to a password error message; that fix belongs to the mobile repository and is listed there, not here.
- **A distributed caller can park PHP workers** in the progressive sign-in delay (at most 1.5 seconds per request, only after the cheap refusals) and in the log-room lock wait, and can spend the per-source local slice so peek-checked guess counters (`oauth-fail`, `oidc-guess`) get no slot while Redis is down; the database-counted ceilings and the edge rate limit of decision 15 are the controls. Finish: a shared in-flight semaphore, reserved slots per slice.
- **With Redis down the log-room ceiling can switch the MCP and Integration token endpoints' database throttle off for a fresh address bucket**, and the OIDC counted rows (4000 install-wide, 60 per bucket) go quiet in a very wide spread attack: the per-address and per-client guess counters still apply (they are charged before the row budget). Accepted, documented in docs/REDIS.md. The OIDC code, token and event tables have no short purge and no cron prune (codes and tokens are purged after one day).
- **Global log-room ceiling** (400 rows per type and action per 5 minutes): filling it takes dozens of distinct address buckets, and the suppression itself is recorded and sized in one summary row and one audit event. Accepted; finish: an administrator notification when the ceiling row is first written.
- **A deduplicated "Throttled" log row does not say how many attempts were refused** (only that a flood happened). Accepted (forensic detail only).
- **`/oidc/token` guess counters are checked before and charged after the bcrypt verify**, so parallel guesses overshoot the cap by the number in flight (bounded by the worker count and the 300 per minute limit); the client secret is 256-bit random, so a few dozen extra guesses cannot succeed. Accepted race.
- **Linux fleet file endpoint**: `lx_ip` is counted per /64 (60 per minute), so a fleet behind one NAT or in one /64 shares one budget; a mass install can see a short, self-clearing 429 with `Retry-After`. Accepted; finish: retry with back-off in the install script.
- **Training roster: restore and archive of a people record is ungated**, and `archive_contact` keeps `contact_primary` set. The client-approval binding neutralises both (a restored or archived contact that is no longer a valid recipient simply cannot answer). Owner: contacts; the gating of restore for level 2 is in the IT-RT17 sign-off rule.
- **Off-site retention prunes by age only and ignores the `.unrestorable` marker; local retention keeps one archive.** A run of refused dumps can age out every restorable off-site copy. Accepted for launch; operators who use off-site copies should watch the backup status (exit 5 and 6, see docs/RECOVERY_RUNBOOK.md). Finish: skip marked archives when counting retention.
- **`admin/post/backup.php` (in-app backup) restorability check differs from what the restore applies** (it cannot know the restore account, so it logs a foreign DEFINER instead of refusing). Documented above (decision 16, DEFINER).
- **Sign-in recognition after the 2.6.238 migration**: a lookup in `login_recognition` is final; an address recognised only through Redis is forgotten at the update and re-learned at the next successful sign-in.
- **Recipient and shared link keys compare case-insensitively** (`recipient_key` and `approval_url_key` use `utf8mb4_general_ci`, so the upper-cased key also matches). Entropy is still about 165 bits, so this is not exploitable; making the columns binary is a migration, which is not worth one at launch. Finish: `utf8mb4_bin` in the next schema change.
- **Restore-contact in the Training people list** and the other doors of the sign-off rule that sit outside the agent contact handlers (API, MCP, directory mapper) are listed in the IT-RT17 round report for their lanes.


## 18. Round-18 contract and accepted residuals (red-team round 18)

Contract (the code of lanes B and D implements it; this record is the reference when one of them is questioned):

- **Backup publishing pins its destination (`deploy/lib/common.sh` `rivetit_publish`).** The web user owns the app directory and can rename `<app>/backups` to a symlink at any moment, so root must never act on a destination by PATH twice. The destination is looked at once (a symlink or a non-directory is refused), its device:inode and owner are recorded, every step runs after `cd -P` into it with a re-check of device:inode, and only base names are used. The settings key (`SETTINGS_ENC_KEY`) must match `^[0-9a-fA-F]{32,128}$` before it is read from the app config or written to a key file; anything else aborts or skips. `itflow-backup.service` and `itflow-restore-drill.service` run with `ProtectSystem=strict` and an explicit `ReadWritePaths`. The install leaves the backups PARENT writable by root only.
- **Root never shreds inside a web-owned tree.** The restore drill and `_cleanup_tmpfiles` keep their work directory root-only; the unpacked tree (which the web user can influence) is removed with `rm -rf --one-file-system`, or shredded as the app user, never with `find ... -exec shred -u` as root (a directory swapped for a symlink would make root shred arbitrary files).
- **Dump filter: names that look like numbers.** `12e` and `1e` are real object names. The overflow check treats only `^(\d+(E\d+)?|0X[0-9A-F]+)$` (case-insensitive) as a number, so `1e5` is a number and `12e` / `1e` are names.
- **Closing a ticket withdraws a client approval, it does not delete it.** The row stays with `approval_status = 'withdrawn'` and blocks completion of the gated task exactly like a pending approval (the approval gate SQL and the project-task done check include it). Only a Service Desk level 3 user asking again clears it. A level 2 technician can no longer close a ticket and then complete the gated task with no approval row.
- **The recipient must be older than the ask.** An approval cannot be answered when its recipient contact was created or re-pointed (e-mail or flags changed) after the approval was asked, and creating or re-pointing a ticket contact on a client with an approval policy needs level 3.
- **Contacts whose login uses OIDC or Odoo keep their sign-in method.** The contact form shows the current method; a posted empty method revokes the login only when the stored method is local or Azure, so a plain save of such a contact no longer blanks the method and revokes the API tokens.

Accepted residuals (Low or Info, no change in round 18):

- **MCP OAuth install-wide guess ceiling (`OAuthHttp::guessCeilingSpent`).** Once the 4000-row cap is full, a bucket that first appears afterwards has no counted rows and is held back only by the per-minute counters. About 160 distinct buckets (IPv6 /64s, a proxy pool) are needed to fill the cap at 25 rows each, every counted bucket keeps its lock until its window passes, and the client secret is 256-bit random. The alternative (evicting old rows) was worse: about 70 rotating /64s were enough to unlock buckets that had hit the ceiling. Test 1j in `tests/it_rt14_mcp_guess_ceiling.php` records it. Finish if wanted: reserve a counted-row quota per client id.
- **`cometKnownSenderTouch` resets the failure counter** of an address that delivered a correct secret (at most once a day, and only a sender holding the real secret reaches it). The docblock now says so; there is no guessing gain.
- **Test hygiene.** The three old scratch-database tests now drop their databases in a shutdown handler; the guard for a database test run prints a NOTE when `RIVETIT_KEYFILE` names a file that does not exist yet (the run still starts, because a test that never encrypts a setting does not need it). Empty `tmp.*` directories and 0-byte `rewrap_skip` markers left by older runs are harmless and may be deleted.
