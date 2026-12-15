# Power BI and reporting views

RivetIT's built-in reports cover the everyday questions. When you want your own charts, a data model that joins tickets with devices, or a dashboard in Power BI, Excel or any other tool that can read a SQL database, use the **reporting views**. They are read-only views of your tickets, assets, devices and alerts that a dedicated database account can read, and nothing else. This page is for administrators who set that up.

New in 26.10: the Administration page **Reporting / Power BI** creates the read-only account for you, shows its password once, tests the connection and prints a ready-to-paste Power Query for each view. Ticket and asset views were added next to the device and alert views.

| | |
|---|---|
| **Where to find it** | Administration → Settings → search for **Reporting / Power BI** (press Ctrl+K and type "power bi"), or open `/admin/reporting.php`. The Settings hub has a **Reporting / Power BI** tile under **Access & communication** (since 26.10.84). |
| **Who can use it** | Administrators only. The views hold every department's data, so a technician restricted to some departments cannot open the page. |
| **Turn it on** | The views are created by the database update (Administration → Update). Then create the reporting account on this page. The database server must accept connections from the machine that runs Power BI. |

## What it's for

- **Your own analysis.** Chart ticket volume, SLA, device health, patch compliance or alert history with Power BI, Excel, Grafana or a SQL client, with history longer than RivetIT keeps.
- **One safe door.** Instead of giving a BI tool the application's database password, you give it an account that can only run SELECT on the `rpt_` views. It cannot read password hashes, tokens, credentials, ticket text or the audit log (unless you tick that box), and it cannot change anything.
- **Management dashboards.** Combine tickets and device data in one report for people who do not use RivetIT.

For the built-in reports see [Report reference](62-report-reference.md).

## A quick tour

![The Reporting / Power BI page with the status paragraph and the Rebuild button](images/reports/60-reporting-page.png)

*Figure 1 — The top of Reporting / Power BI. Example data, not a live connection.*

1. The introduction and status: how many views exist (**23 of 23 views exist in** the database), whether the Core migration is applied, and a time zone note.
2. **Rebuild the RivetIT views**: recreates the ticket, asset and department views. Use it after changing the company time zone or after loading the database's time zone tables.

The time zone note matters. RivetIT stores ticket and asset times in the company time zone, while BI tools expect UTC. When the database server has its time zone tables loaded, the RivetIT views convert for you; when it has not, the page says the views are **not** converted and tells an administrator to run `mariadb-tzinfo-to-sql` and then rebuild. The demo shown here has no time zone tables, which is why the note is red.

![The table of the 23 reporting views with what a row is, store and whether it exists](images/reports/61-reporting-views.png)

*Figure 2 — The Views table: 17 views from the RMM engine and 6 from RivetIT.*

Below the status is the **Views** table. For each view it shows what one row means, whether it carries a `client_id` (**Client scoped**), whether it lives in the **control** database or the high-volume **hot** store, and whether it **Exists**.

## Common tasks

### Create the reporting account

You need a database administrator login once, to create the account. RivetIT does not store it.

1. Open Administration → Settings and search **Reporting / Power BI**.
2. In **Create or rotate the reporting account**, read any yellow warnings. In the demo they say the host part is `%`, the server offers no TLS and listens on the loopback address only; on a real server they tell you what to fix first.
3. Fill the form (see the figure below).
4. Click **Create / rotate account**.
5. The next page, **Reporting account ready**, shows the server, database, user, password and TLS setting. Copy the password with the **Copy** button now. It is shown once and is not stored anywhere; reloading the page cannot show it again.

![The create or rotate account form with call-outs on the fields](images/reports/62-create-account.png)

*Figure 3 — The create form. 1 Account name, 2 Host part, 3 Require TLS, 4 the one-time administrator login, 5 the button.*

| Field | What to enter |
|---|---|
| **Account name (1)** | Defaults to `rivet_reporting`. Letters, digits and underscores, starting with a letter, up to 32 characters. |
| **Host part (who may connect) (2)** | The address of the Power BI gateway or computer that will connect (for example `10.0.5.20`). `%` allows any address and is flagged as a warning; use it only on a private network. |
| **Host name Power BI will use** | The public name of the database server, shown with the password. The application's own host (often `localhost`) is usually not reachable from Power BI. |
| **Require TLS (recommended) (3)** | On by default. The database server must have TLS configured or the account cannot connect. |
| **Also grant `rpt_audit_events`** | Off by default. Adds the audit trail summary, which is not limited to any department. |
| **Database server, Port** | Where RivetIT creates the account. Default is the application's own database host and 3306. |
| **Administrator login, Administrator password (4)** | A database login that may create users and grant rights. Used once, never stored, logged or shown. |

The account gets SELECT on the `rpt_` views only, a limit of five connections and, with TLS required, `REQUIRE SSL`. Running the form again for the same account **rotates** its password and re-applies exactly those rights. The action is recorded in the audit log (account name and host, never a password) and in the activity log.

**UNVERIFIED LIVE:** creating the account was not performed in the demo, because it needs a database administrator login and a server reachable from outside. The behaviour above comes from the product's code and its own documentation.

### Test the connection

1. In **Test the connection**, enter the **Server**, **Port**, the **Account name** and the **Account password (not stored)**.
2. Leave **Connect with TLS** ticked if you required TLS.
3. Click **Test**. A table of checks appears with **PASS** or **FAIL** and a detail for each check.

Run the test from a computer that is allowed by the host part, otherwise the server refuses the connection before any check starts.

### Get a Power Query for a view

1. Scroll to **Power Query for this install (MariaDB / MySQL)**.
2. Choose a **View**, type the **Server Power BI connects to (host:port)** and click **Show**.
3. Click **Copy** and paste the text into Power BI (*Home > Transform data > New source > Blank query > Advanced editor*).

![The Power Query panel with a view list, a server box and a sample for rpt_alerts](images/reports/63-power-query.png)

*Figure 4 — The Power Query for `rpt_alerts` on a placeholder server. 1 View, 2 Server, 3 Copy.*

The sample names the server and the database, opens the view and sets the column types. The sample's own comment says the M text is structure-checked and **not verified in Power BI Desktop**: the SQL and the column names are tested, the Power BI menus were not available to the authors. Treat the first connection as something to confirm. Samples exist only for the RMM-engine views, not for the six RivetIT views; for those, connect to the view by name in the Navigator.

### Connect Power BI Desktop

The product's guide (`POWER_BI.md` in the RivetCore package) gives the full procedure. In short:

1. Install MySQL Connector/NET on the computer and on the gateway server. It works with MariaDB.
2. In Power BI: *Home > Get data > MySQL database*. Server `host:3306`, Database = your RivetIT database, mode **Import**.
3. On the **Database** tab enter the account name and the password from the one-time page. Keep **Encrypt connection** ticked.
4. In the Navigator tick the views you need and choose *Transform data*.
5. Set **ServerName** and **DatabaseName** parameters if you use the Power Query samples.

Import is recommended for everything; use DirectQuery only for a small live "right now" page, because every viewer click becomes a query on your RivetIT database. For large history tables use incremental refresh, which also lets you keep history longer than RivetIT does. The Power BI service reaches your database through the **on-premises data gateway**, so the database port never has to face the internet.

**UNVERIFIED LIVE:** Power BI itself could not be run here or by the product's authors; menu names and limits in Power BI may differ.

### Rotate or drop the account

- **Rotate** by running the create form again with the same account name and host part. Every report file that stores the old password stops refreshing until you paste the new one.
- **Drop** with **Drop the reporting account**: enter the account name, host part, the account name again to confirm, and the administrator login, then click **Drop account**. A confirmation dialog warns that Power BI loses access immediately.

Rotate the password when people who knew it leave, and drop the account when you stop using it.

### PostgreSQL data store (beta)

If you moved RMM history to PostgreSQL (see [Administration: the endpoint agent](56-administration-endpoint-agent.md)), an extra panel **PostgreSQL reporting role** appears. **Create / rotate role** makes a read-only role on the PostgreSQL store; **Drop role** removes it after you type its name. Power BI then needs two connections: PostgreSQL for the "hot" history views and MariaDB or MySQL for the rest, joined on `device_id` or `asset_id`. This panel does not appear on a standard installation.

## Reference

### RivetIT views

| View | One row is | Columns |
|---|---|---|
| `rpt_clients` | A department | `client_id`, `client_name`, `created_at`, `archived_at` |
| `rpt_sites` | A location | `site_id`, `client_id`, `site_name`, `archived_at` |
| `rpt_assets` | An asset | `asset_id`, `client_id`, `site_id`, `asset_type`, `asset_name`, `asset_status`, `created_at`, `archived_at` |
| `rpt_tickets` | A ticket (archived ones are left out) | `ticket_id`, `client_id`, `site_id`, `asset_id`, `priority`, `status_name`, `is_open`, `created_at`, `first_response_at`, `resolved_at`, `closed_at`, `sla_applies`, `sla_response_due_at`, `sla_resolution_due_at`, `sla_response_met`, `sla_resolution_met`, `first_response_s`, `resolution_s`, `csat_rating`, `is_parked` |
| `rpt_alert_tickets` | An alert that became a ticket | `alert_id`, `client_id`, `ticket_id` |
| `rpt_sla` | An SLA policy | `policy_id`, `policy_name`, and response and resolution minutes for low, medium and high priority |

`is_open` is 1 while the ticket has neither a resolved time nor a closed time; it does not look at the status name. `is_parked` (new in 26.10.84 to 26.10.91, database update 2.6.238) is 1 when the ticket's status is marked **Parked** under **Ticket Statuses** (**On Hold** is ticked by the update, and you may change that). Parked tickets are still unresolved, so they stay in `is_open`; the app hides them from dashboards, the default ticket list and open counts, so to match those numbers filter `is_open = 1 AND is_parked = 0`. The update replaces the view in place; existing Power BI reports keep working and the new column appears after a refresh.

The views contain no ticket subject or text, no replies, contact names, serial numbers, vendor details or credentials. They use the product's internal name "client" for what the app calls a department.

### RMM-engine views

| View | One row is |
|---|---|
| `rpt_devices` | An enrolled device (current state) |
| `rpt_device_groups`, `rpt_device_tags` | A device and a group, or a device and a tag |
| `rpt_device_health_hourly`, `rpt_device_health_daily` | An asset, metric, instance and UTC hour or day |
| `rpt_alerts` | An alert episode, open and history |
| `rpt_check_status`, `rpt_check_results` | A device and check (current), or a recorded result |
| `rpt_patch_compliance`, `rpt_patch_updates`, `rpt_patch_history` | Scan state, available updates, patch actions |
| `rpt_software_inventory`, `rpt_software_changes` | Installed software (current), installs and removals |
| `rpt_hypervisor_hosts`, `rpt_hypervisor_vms` | Hypervisor hosts and virtual machines |
| `rpt_change_events` | A recorded configuration change |
| `rpt_audit_events` | An audit event (summary only; not limited to a department; granted only if you tick the box) |

### Limits and warnings

| Topic | What to know |
|---|---|
| Who sees what | The account sees every department. Row-level security in Power BI limits viewers to a department's rows (every scoped view has `client_id`), but it is not a tenant boundary: anyone who can open the report file or knows the password can read all rows. |
| Connections | Five at a time per account. |
| Time | Ticket and asset timestamps are UTC only when the views were built with time zone conversion. |
| Freshness | Import refreshes on a schedule (a few times a day on a Pro workspace); DirectQuery is live but loads the database. |

## Tips and good practice

- Create the account for the gateway's address, not `%`, and keep TLS on.
- Never put the application's own database password into a report file.
- Keep a short record of who holds the reporting password and rotate it when they leave.
- Start with `rpt_tickets` and `rpt_clients`: they answer most service desk questions with a date table and a few measures.
- For one-off questions, the built-in reports and their CSV export are faster than a BI model. See [Reports, saved views, exports and schedules](61-reports-saved-views-exports-and-schedules.md).

## Related guides

- [Report reference](62-report-reference.md)
- [Reports, saved views, exports and schedules](61-reports-saved-views-exports-and-schedules.md)
- [Settings reference](90-settings-reference.md): where the Settings hub and search live.
- [Backup, update, jobs and server](93-backup-update-jobs-and-server.md): running the database update.
