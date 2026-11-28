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
  - *Shared /64.* IPv6 clients are throttled and locked out per /64 (web sign-in, the token endpoints). A hostile host in the same /64 can make sign-in wait for everyone in it. An allow-listed API client is throttled per exact address (help text under "Allowed IP addresses / CIDR" on the key dialogs, `docs/API.md`).
  - *No install-wide verify ceiling.* Each attempt at `api/v1/auth.php`, `api/v1/oauth.php` and `/oidc/token` runs one bcrypt or Argon2 verify. Total verify work is bounded only per source slice and by the database-counted per-address and per-client failure rows, not install-wide.
  - *Timing linkage on a refused sign-in.* The silent-refusal path does extra work (recognition lookup, a throttled log row, an audit event, a notification) that a normal failure does not, so its latency differs. The leak is confined to the caller's own address bucket.
  - *Owner lockout from unrecognised networks.* An attacker who spends a real account's 60 failed web passwords (or 10 second-factor codes) per 5 minutes from other addresses delays sign-in from addresses that account has not used before; recognised addresses keep their own limits. A break-glass unlock (an e-mailed one-time link or an administrator action) is not built.
  - *Shared address bucket.* Anyone sharing an office NAT or a /64 who types your e-mail 10 times from that address can make your sign-ins from it wait up to 5 minutes.
  - *API sign-in dummy hash.* A 429 and the verify time on the mobile endpoints use one fixed dummy hash, so the cost can differ from a real bcrypt account by a small amount of time.
  - *Redis-down mobile sign-in.* `/api/v1/auth` (the mobile staff sign-in) uses a small local counter plus the database-counted failure gate while Redis is down (IT-RT14; it used to answer 429). `/api/v1/portal_auth` (the employee API) still fails closed: it answers 429 until Redis is back. Web sign-in is not affected.
  - *Allow-listed clients.* Only an allow-list entry that names ONE address (a bare address, `/32` or `/128`) gets a throttle of its own, on its exact address. A host inside a listed range (`10.0.0.0/24`, `2001:db8:1::/64`) still shares the IPv4 address or IPv6 /64 bucket and its lockout with its neighbours.
  - *Recognised-address relief.* Once an address is locked out, a recognised owner is still let through to the account's own limits. The relief is a per-(address bucket, typed e-mail) budget (20 per 10 minutes), so someone who shares the bucket, knows the owner's e-mail and has already tripped the address lockout can spend that budget and delay the owner's sign-in from that shared address for up to 10 minutes. It guesses nothing and gives no access; the account's own failure ceilings still apply. The same relief makes a locked-out address answer 401 or 429 differently depending on whether the typed e-mail has signed in from this bucket in the last 30 days: the leak stays inside the caller's own bucket.
  - *Install-wide token CPU.* Each attempt at `/oauth/token`, `/oidc/token` and `/api/v1/auth` runs one bcrypt or Argon2 verify, and the per-source and per-client ceilings do not bound the total work of a DISTRIBUTED caller (many /64s). The failure rows that the database-counted ceilings read have their own install-wide ceiling of 4000 per window (counted OIDC rows are not exempt from the row budgets; they have a family of their own). If a distributed caller is a concern, put an nginx `limit_req` zone (or a Cloudflare rate-limit rule) in front of these three paths; the application does not add one.
- **Why.** Each is bounded (5-minute windows, per-address buckets, database-counted ceilings), none yields access, and removing it would need either account existence to be visible or a second authentication channel.
- **Reverse.** See `docs/REDIS.md` (Redis-down posture) and `includes/redis_guards.php` (budgets).
