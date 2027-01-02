# Changelog

This file documents all notable changes made to RivetIT. RivetIT was called ITFlow Internal IT until September 2026
and is built on ITFlow; entries from before the rename keep the names used at the time, and the version history
continues unchanged.

## [Unreleased]
- **`harden.sh`** no longer reports at random that a service is missing, accepts a login rate-limit file that differs only in comments or spacing, and refuses a different zone before it changes or restarts anything.
- Scheduled backups record the database version in the zip's `version.txt`; it read "N/A".
- **Security:** in the department portal only the primary contact can give or remove a contact's Billing access. An e-mailed task approval is now confirmed with a button that sends a form, so opening the link alone approves nothing. The Add Schedule window checks your access to the ticket's department. predis is updated to 3.9.0 and Carbon to 3.17.0 (Composer audit).
- **Security maintenance:** the static and upload folder rules in the web server templates also refuse dot files. On an existing server apply the new routes file as in docs/WEB_ROUTES.md.
- **Instant Run now** (off by default): a job a person starts reaches an online computer within seconds instead of at the next check-in. It needs a small service and one web server route, which someone with root sets up once; nothing is applied by itself. Administration > Endpoint agent shows On, Off or Not reachable. While it is switched off, a server is not told its web server routes file is old. See docs/INSTANT_RUN.md.
- **Script schedules, also when a computer starts:** a new tick box under When, off by default. Waking from 15 minutes or more of sleep counts as a start; do not use it for a script that restarts the computer. Run the database update.
- **Script schedules, time zone:** daily, weekday and monthly times of new schedules are saved on the company clock with the company time zone, so daylight saving is handled. Schedules you already have stay in UTC and are shown as such; opening one offers "Follow local time from now on" (it changes what was approved, so approval may be asked again). Advanced cron has "Read its times in". The schedule page says why a run happened (its time, or a computer started) and when starts were held back.
- **Scripts that reach nobody say why**, after a run and on the schedule page. A run that queued nothing shows "Nothing ran", and "Run now" is not offered when no computer can run the script.
- **Archived departments:** their computers are left out of script schedules, runs on a group, tag, location, policy or department, fleet patch lists, automatic updates and software deployment (an app waiting to install with the agent ends as skipped). If it cannot be determined which departments are archived, the scheduler concerned stops and says so on the schedules page and Administration > Endpoint agent. You can still run a script on one single computer.
- **ClamAV:** a scan that did not say how many files it looked at shows "not reported", and the reasons for a restore that could not finish are written out.
- **PowerShell scripts:** the script editor warns when a script starts with a `param()` block, which the installed agent ignores.
- **RivetCore:** updated to the 1.0.0-rc.93. An audit write that finds the database has ended the transaction is no longer ignored.
- **Update App, safer:** the update is refused when its lock file cannot be opened, the leftover-lock button takes that lock too and does not trust "no git running" when the server hides other users' processes. A failed download stops the update (also a force update). Git checks may take 30 seconds and the download 270; a limit that is hit is reported as a slow server. All rewritten files under `vendor/` and `plugins/vendor/` are put back before the code changes. Update Database with nothing to apply says so instead of reporting a successful update. An error message can no longer come out empty.
- **Endpoint agent:** the device list and its "N of M" count include more than 500 devices; the database update that switches off overwritten releases also clears the cached release list.
- **Server tasks** no longer shows an empty command box when the server tools are not installed yet.
- **Run a script:** the script page shows how many computers the chosen target reaches, and how many of them are managed by another RMM, also in the confirmation.
- **PHP package source:** `ppa:ondrej/php` is frozen and gets no more PHP security updates. On Ubuntu 24.04 `deploy/install.sh` now adds https://packages.sury.org/php/ instead, through its keyring package (the key it ships is checked; the package itself is trusted over HTTPS); on 26.04 no third-party source is added. Other systems, which are not tested, go on only when PHP 8.5 is already there, with a notice that its updates are yours to look after. A server that still has the PPA is told so by the installer, the Update page and `update_cli.php`, with the commands; nothing is switched automatically. See docs/DEPLOYMENT.md, "PHP package source".
- **Installer: checks the server's database and packages before changing anything.** `deploy/install.sh` stops on a server that has MySQL, or when a step would remove a package; an installed MariaDB keeps its version. `deploy/harden.sh` and `deploy/setup-build-host.sh` check their package steps the same way.
- **Update one computer:** the computer's page has an "Agent updates" card for administrators: its update ring (Stable or Pilot) and "Update this computer to <version>", which sends the newest hosted version for its operating system and CPU to that computer alone. It updates at its next check-in; the computer does not restart. Both ask first and are audited. It replaces the "Push now" button in the agent update line.
- **Agent device lists:** Agent fleet and Administration > Endpoint agent > Devices can be filtered by ring and agent version.
- **Releasing Windows and Linux together on a newer installation:** publishing the Linux agent overwrote the Windows release of the same version and ring, so Windows computers were offered the Linux file. Run the database update; a release already overwritten this way is switched off, so publish a new version for those computers.
- **A restore run as root now stops its temporary test database server.** On the beta branch it kept running after the restore (no network port; released versions are not affected). If you restored on beta, stop a leftover when no restore is running: `sudo pkill -f '(mariadbd|mysqld) .*/rivetit-restore-test\.'` (a restart of the computer stops it too). Folders that a forced kill left in `/var/tmp` are removed by the next restore once they are a day old.
- **Update App and git:** a failed update now says why (it showed only git's download report). Pages that only look no longer take git's lock, two updates cannot run at once, a closed tab does not stop an update half way, and a lock file a stopped git left behind (older than ten minutes) can be removed with a button on the Update page, after checks.
- **Temporary copies of `config.php`** made while it is rewritten are private, are removed when the script is stopped, and `deploy/update.sh` deletes ones older than an hour that a killed run left.
- **RivetIT needs MariaDB 10.6 or newer:** on MySQL, setup, `deploy/install.sh`, the Update page, `deploy/update.sh` and `update_cli.php` now refuse with the reason before anything changes, instead of stopping part way through the database update. If you run on MySQL, stay on your version and see docs/DEPLOYMENT.md, "RivetIT needs MariaDB". The update to this release itself is run by the old updater, which fetches the files before the database step is refused; the message says how to go back.
- **Web server routes notice:** it now says that nothing applies the change by itself and gives both commands, the one that shows the change and the one that applies exactly it.
- **A backup that cannot be written now fails.** With a full disk the database dump could be cut off and the backup was still recorded as made; it could not be restored. The free space is checked first, the finished zip is read back before it counts, and older backups are only removed after a good one.
- **Backup and restore: stricter file handling.** A linked `backups/` folder is refused before anything is written (use a bind mount, or `--dest`). A backup without `uploads/` now shows as a problem in the off-site status and fails the restore drill. A restore stops before anything changes when the web server account cannot read something in `uploads/`. A database-only restore goes on when its safety backup ends with exit code 7. The `.htaccess` guard files stay in place while a command-line restore replaces `uploads/`.
- **Scripts on computers another RMM manages:** "Run now" and scripts you start now run on them, and each schedule has "Include computers managed by another RMM" (on for new schedules). **Schedules you already have keep it off:** open Script schedules and press "Include them". Patching and software installs stay off for those computers. Run the database update. Automation rules that run a script ran on these computers before and still do. An API call that starts a run or creates a schedule without `include_other_rmm` now reaches them too.
- **Debug page, Database Structure Comparison:** it compares with the schema of this release. It compared with `db.sql`, the old starting snapshot setup updates from, and so listed about 200 differences on a correct database.
- **Stored values that cannot be read** (their key is missing): the license key, the Comet webhook secret and the login key secret fields now say so, and saving the form with the field empty keeps the stored value. Before, saving overwrote it.
- **Encryption keys:** the Security page and a nightly alert now say when a stored secret names a key that is not in the key file, and docs/KEY_MANAGEMENT.md says what to keep until it can be repaired. If you have ever retired a key, look at that page after updating.
- **Encryption keys:** new server tool `deploy/keys.sh` creates, adds, activates and retires keys without running application code as root. It keeps a copy of the previous file, puts it back if the app can no longer open a stored secret, and prints no key.
- **Encryption keys:** the Security page and a nightly alert now say when a stored secret names a key that is not in the key file, and `deploy/keys.sh restore-key` puts it back from an older copy of the key file. If you have ever retired a key, look at that page after updating.
- **Automatic tool refresh:** a copy of the tools with a file missing is completed on the next run, also when the version is unchanged, and `--status` says `incomplete` until then. The server tools also check who owns their `lib/` folder before running as root.
- **A linked `uploads` folder:** `deploy/restore.sh` and `deploy/restore_admin_zip.sh` now refuse one before anything changes, and `deploy/backup.sh` leaves its files out and reports the backup as failed (the database is still in it). To keep uploads on another disk, use a bind mount: see "Uploads on another disk" in deploy/README.md. The restore scripts now write the files as the web server account. A customised `uploads/.htaccess` stays as it is when the disk fills during a restore in the setup page; a command-line restore replaces it, keeps the old file beside its log and names it at the end. The restored files replace the old content of `uploads/`; a folder of another account inside it, or an immutable file, stops the restore before anything changes (deploy/README.md, "When uploads cannot be replaced"). `deploy/backup.sh` ends with exit code 7 when the archive holds no `uploads/`, and `deploy/update.sh` goes on with a warning for that code.
- **Encryption keys:** the rewrap and the per-key use count now cover every value sealed under the key file. Run the rewrap again before retiring an old key.
- **Web server routes:** `apply-web-routes.sh --install-root-copy` was removed and now changes nothing. The routes tool is part of the root-owned copy of the tools, which replaces a copy the old option made (docs/DEPLOYMENT.md, "Running the server tools as root").
- **Older root tools:** tools installed from 26.10.91 or earlier cannot refresh themselves with `update.sh --refresh-tooling` on the standard git of Ubuntu 22.04 and 24.04. The Update and Backup pages now show the fresh-download commands for them instead.
- **Server commands:** every instruction now starts server tools from the root-owned copy or from a fresh download made by root. The tool installer and the build host setup refuse to run as root from a folder another account owns. The build host setup needs `--app-dir` when started from the root-owned copy.
- **Restore:** a wrong backup passphrase is now reported as wrong every time, and the restore stops before anything changes.
- **Root tools:** commands started as the web user no longer inherit the locks of the tools, and a failed `--enable` never puts the old tools back while a backup or restore is running. Group write also counts when another account gets the group through a second group of the same id, a running service or a service configuration.
- **Updates from the command line:** git, composer and the database update now write files without group write access (on Ubuntu, `sudo -u www-data` left files group-writable). Group write access on the app's files and `.git` folder now counts only when another account actually gets it. The "Git guard" message of the tool installer names what it found and no longer advises a fresh installation for the app's own group-writable files.
- **Automatic tool refresh:** `--enable` now reports failure when its second step cannot run, and a copy of the tools changed by hand no longer keeps the old version record.
- **Setup restore:** files of a type that is not restored (scripts a web server could run, such as `.php`, `.sh`, `.py`, and `.html`/`.js` pages) are named and nothing changes unless you tick "Restore without these files"; the files left out are listed on the result page. The server's own `uploads/` guard files stay as they are, the uploads folder is checked before anything changes, and a single file may be up to 500 MB. If a file still cannot be copied after the database is in, the database, the settings key and the folder protections are in place, the page names the files that were not restored and says how to put them back from the same zip with the root-owned restore tools.
- **Script schedules:** a schedule is now made with a simple form: pick the script, the computers (device groups come first, with their device count), and when: every day, chosen weekdays, monthly on a day, or every few minutes or hours, at a time in the company time zone. A plain sentence and the next three run times update as you change the form. Cron stays under "Advanced" and old schedules still work; a schedule with a simple timetable opens in the simple form and is shown in the list and details in company time as well as UTC. RivetCore only knows UTC, so the time is saved in UTC: when daylight saving time changes, the computers run one hour earlier or later by the clock until you set the time again. "Computers that are off wait up to" starts at 23 hours for a daily schedule.
- **Script schedules, Run now:** administrators can run a schedule's pinned script version at once, on its own computers, with its own settings. The schedule does not change. A paused schedule can be run too; a schedule that is not approved yet cannot. A secret parameter stays a `{{field.name}}` placeholder.
- **Script schedules, newest version:** when a newer version of the script exists, the schedule page offers "Use the newest version" (saved like any change, so approval rules apply again). The script page has a "Schedule this script" button, and a device group page has "Schedule a script".
- **Scripts:** the script page now says plainly that everyone who may run saved scripts can read the script text, so keys do not belong in it.
- **Setup:** after `config.php` was removed to run setup again, the database step could read PHP's cached copy of the old file and the restore then refused the database as not this installation's. It now reads the file it has just written.
- **PostgreSQL device history:** `deploy/backup.sh` and `deploy/restore.sh` can use a connection that has a password again (they could not open it, so no backup was made).
- **PostgreSQL device history, Admin > Backup:** the in-app backup now runs on a server set up by the installer (it stopped with "pg_dump could not be started"), and a failed one says why.
- **PostgreSQL device history:** restoring the zip from the command line brings it back; the setup page asks before leaving it out; refreshing the root-owned tools brings its scripts, and the update and backup pages say when they are missing.
- **Restore tools:** updating from the browser now records the database as this installation's own; refreshing the root-owned tools works on a standard install; commands shown to administrators no longer run scripts from the web folder.
- **Restore:** before it replaces anything, a restore checks that the database in `config.php` is empty or belongs to this installation; otherwise it asks for the database name (`--confirm-database=<name>`, or the "Database name" field in setup). Setup only writes into an empty database. Updating marks your existing database.
- **Before updating:** the app's database account needs `CREATE VIEW` and `SHOW VIEW`, which earlier installers did not grant ("Update Database" stopped with `CREATE VIEW command denied`). Run this on the server first, with `$database` and `$dbusername` from `config.php`: ``sudo mysql -e 'GRANT CREATE VIEW, SHOW VIEW ON `your_database`.* TO "your_user"@"localhost";'``. A fresh install now fails, instead of only warning, when the database update does not finish. If `SHOW GRANTS` shows the account's rights on a pattern (such as `itflow\_%`), name that pattern instead, or the account loses its other rights on this database.

### Before you update
- **Update the server first, then the agents.** Run **Update Database**; the Security tables change. On a server set up by the installer, check first that the database user may create views (CREATE VIEW).
- **Wazuh 5.0.0 or newer is required.** An older manager is shown as down.
- **Existing Wazuh links and their findings are hidden until a sync** (Administration > Security connections > Sync now, or the scheduled one). Computers with the same name in two departments are not matched by name: link those by hand with the agent id from Wazuh.
- **ClamAV findings recorded before this update read "unverified"** until an updated agent scans again, and quarantine needs the updated agent.
- **Security configuration profiles are per department for now:** one profile does not cover the whole company.

### Fixed
- When an update refuses the app's `.git` folder, RivetIT no longer suggests owner or permission changes; docs/DEPLOYMENT.md says what to do.
- The root-owned restore tools can now follow the app by themselves (one command once per server, automatic for new installs), so updating in the browser no longer leaves a "restore tool is older than the app" warning. The tools come from GitHub, never from the web folder; see deploy/README.md for what that means for security.
- Tactical RMM devices: the pages now say that only uptime and pending restart are recorded (CPU, memory and disk history comes from the built-in agent), and the log no longer repeats a warning about it on every run.
- Metric imports: history for a newly linked device is kept, nothing is lost when a cleanup is running at the same moment, the collector only waits for a cleanup when it brings old history, and a first import works device by device.
- Command-line update: on a server where the code belongs to an administrator account, the update stops if another account can change files it would load.
- Android app links: this server now lists the released RivetIT app, and only it.
- Docker: installing the PHP packages at container start runs as the web user.
- Updated the bundled HTTP and date libraries (symfony/http-foundation 7.4.27, nesbot/carbon 3.16.1); CI now checks the locked PHP packages for published advisories.
- Security findings: "Create ticket" fills in the finding and computer name exactly as written.
- Old device metric samples are removed again on installs where metric collection is switched off, on Docker, and on servers upgraded from before the collector had its own schedule. Each hour is summarized before it is deleted, the work is done in small batches, and the first cleanup of a large table takes many runs (`scripts/metrics_cleanup.php` does it in one go). It stops with a message when disk space is too short. Late samples from an offline device with the built-in agent are added to the summaries; repeated history from connected RMMs for hours already cleaned up is ignored. The database file does not shrink by itself. Settings > Integrations > RMM shows the size, oldest sample and last cleanup.
- Backup alert tickets and the RMM asset page show device names and error messages exactly as written.
- Missing off-site backups are easier to see: the notice on Admin > Backup is now a warning, and Server tasks shows an "Off-site copy" line. Both stay quiet when backups are marked as made outside RivetIT.
- Docker quick start: the image builds again (it tried to install OPcache, which PHP 8.5 already includes), and the README says that a new install needs HTTPS to sign in.
- Administration > Debug loads quickly on large installs: table row counts are now the database's estimates, the columns are read in one query, the certificate check gives up after 3 seconds, and the page no longer blocks your other tabs while it loads.
- Updating could leave an older RivetCore in place while the rest of RivetIT was new. The update now installs it again, including on a server already left that way, and Update Database stops with a message if RivetCore does not match the release. Updating needs a connection to github.com; if the packages cannot be installed, the site says so and Administration > Update has a "Finish the update" button. Docker installs now install changed packages when the container starts.
- An update that is stopped half way no longer leaves the site, or the command-line updater, answering with server errors. Later updates prepare the new PHP packages beside the running ones and switch only when they are complete (this needs room for a second copy of `vendor/`). If packages are incomplete, pages say the update is not finished and `php scripts/update_cli.php --update` finishes it.
- Updated the HTTP client library (guzzle 8.8.1). The advisory it fixes affects only command-line application servers, not PHP-FPM or a normal web server.
- A ticket that does not exist or that you may not see shows a "not found" page instead of a server error; exporting one department's software works again.
- CSV templates and exports follow department access, and a location lists only your own departments.
- Locations: bulk actions no longer carry the fields of the "Use" button for a seen public IP.
- Security connections: "Save changes" saves the Wazuh connection instead of removing it.
- API reports follow the same department access as the pages.
- **Check your off-site backups after updating.** If automatic backups run from the main cron (`cron/cron.php`) and off-site storage (S3) was on, no off-site copies were made until this version. Open Admin > Backup after updating. The next automatic backup is copied; older backups are not uploaded for you (use the upload button beside each one if you want them off-site).
- Backup messages: an off-site copy that is off or has no bucket is no longer logged as a failed upload.

### Changed
- Wazuh: hidden and waiting links show the agent the manager lists now next to the stored name, and can be linked by hand. After a rebuild, computers with the same name in two departments need that.
- Security configuration profiles are per department for now: one profile does not cover the whole company. Wazuh needs version 5.0.0 or newer. Hidden findings are not listed under Threat detections.
- Security: findings show whether a ClamAV detection is confirmed and why quarantine is not offered; publishing a configuration is bound to the draft you reviewed, and the button says when it also approves.
- API: the hours report shows a person their own hours unless they also have the right the web time detail page asks for. The asset type list and mappings sent by a department-limited integration client stay within its departments.
- Wazuh: the status shows what the last sync could not read and what is hidden; a server that looks rebuilt is held with a warning until an administrator accepts it; hidden and waiting links can be decided under Security connections. Wazuh 5.0.0 or newer is required.
- Adding a task on a ticket comes back to the task list; the By department report counts only departments; icon-only row buttons have a name for screen readers.
- Search on phones: the magnifier opens a search field with the cursor in it, and results are cards.
- A ticket reply survives the page's own forms (adding a task, changing status or time): no "leave site?" question, and the text is back by itself. Really leaving the page still asks.
- Security findings fit their card again with long file paths; "If this server is lost" is a formatted page with a copy button on each block of commands.
- E-mail addresses wrap only after "@" or "."; section tabs are one scrolling line on phones; the alert list's row actions are one line on laptop screens.
- Tickets without a department are now included for people limited to departments in search, the sidebar count, the dashboard, the calendar and the CSAT page, as the Tickets list already did, so some of their numbers go up. The 90-day CSAT summary now follows the same department access.
- Alerts: after Acknowledge or Resolve the row, the count tiles and the sidebar badge say so at once.
- Reply drafts are kept per person on a shared computer, and are removed at sign-out unless a sent reply is still unconfirmed. Drafts saved before this change are not offered again.
- Phone fixes: the ticket subject sits beside its number, empty contact dashes are gone, software assignment rows stack like the other software tables, and dashboard panels with nothing to show take one line.
- Employee portal: the top bar fits any width (what does not fit is under More, the account menu always shows). Home starts with How can we help, then what waits for you, your tickets and devices; empty sections are one line. Tables in articles keep addresses and codes whole and scroll in their own box.
- Admin > Backup: a failed off-site copy is shown as a warning beside the last backup run, with a short reason; the raw error is under "Technical details".
- New page: what to do when the server is gone (docs/RECOVER_A_LOST_SERVER.md), linked from Admin > Backup.
- Alerts on phones and tablets: one card per alert with its actions, filters behind one button, small count tiles. The table no longer clips its actions on a 1280px screen.
- A ticket on a phone: contact (call, e-mail) and asset are named above the conversation, and the reply editor opens from one button.
- Contacts on phones: one card per person, with Select all. The table fits a 1280px screen.
- Tickets list on phones: one card per ticket and all filters behind one Filters button that shows how many are on. Search and New ticket stay visible.
- A failed off-site copy notifies administrators once, weekly while it continues and once when it works again; an install more than 3 days old with no successful backup is told so; Admin > Backup says when backups are only on this server and has a setting for backups made outside RivetIT.
- Software catalog and Patch compliance on phones: table rows are cards, so starter template notes are readable. The compliance table fits a 1280px screen.
- Asset page: one header with the state, who has the device, who signed in, department, location and the actions; Intune and the vendor RMM are status lines in it instead of separate cards; each fact appears once; one Details card with technical details closed; less used tabs sit under More, and an address with a tab name opens that tab.
- A finding's details say what was found, who uses the computer, what to do next and which tickets are open for it, with a button to make one.
- On phones, Assets and the tables on an asset's page show one card per row. At 1280px the Tickets Created column and the asset page's interface actions stay on screen.
- Live ticket pages use far fewer PHP processes: a hidden tab holds none, one person may hold four streams, a page without a stream asks every 30 seconds, and the Server page warns when PHP has run out of processes.
- Security and Configuration on phones: each list row is a card. No status tiles on Configuration tabs; New profile opens on request and asks for a department; filters read "Any ..."; row details no longer repeat the row.
- Security and Configuration pages are less crowded: one sentence under each title (the rest under About this page), no status tiles repeated on every tab, numbers on tabs only where something needs doing.
- Endpoint agent releases: one row per version and ring instead of one per build, and one Save button for the whole table.
- Security and Configuration tabs on phones are one row that scrolls sideways and opens on the current tab, and show a number only above zero. Managed agents shows a set-up prompt instead of an error when Wazuh is not connected, and messages say "department".
- Configuration management is open to managers as well as administrators; through the API it follows the pages' permission rule.
- Read-only remote management users no longer see or use the ClamAV "Check now" and "Check all computers" actions.
- Security pages say what is really going on: the Wazuh connection shows Not configured, Configured but not checked, Connected but not synced, Connected, Degraded or Down with the reason. When scheduled checks cannot run, the page names the switch, the endpoint agent or cron that stops them.
- ClamAV: computers whose agent predates ClamAV support are counted and linked to the agent builds, instead of showing "No computers".
- **My to-do list now runs on tasks (DB 2.6.257).** Each to-do is a private task that only you can open (administrators too cannot), so it gets the same pop-up as a project task: view first, an Edit button, checklist, subtasks, comments, files, priority and labels. Click a to-do to open it. Views: List (Overdue / Today / Tomorrow / This week / Later / No date / Done), a status Board (To do, In progress, Back burner, Done; drag between columns and reorder), Schedule (the due-date columns) and Calendar. Items from the first to-do list are copied across once by the database update. A new Back Burner lane exists for personal to-dos only.
- **My to-do list has three views.** List (grouped Overdue, Today, Tomorrow, This week, Later, No date, Done), Board (drag a card to a column to change its due date, drop on Done to complete) and a month Calendar. Search and a starred-only filter, and an edit pop-up for title, date, star and notes. Board status, priority, lists and subtasks need the next RivetCore and come later.
- **Rivet Console links point at the renamed repository.** The GitHub repository `rivet-mesh` is now `rivet-console`: the default download link, the example text and the docs use the new name. A download link saved before the rename still works (GitHub redirects it) and is accepted without any message.
- **Mobile devices > Users to contacts: the search, status and Filter controls sit on one line.** They wrapped onto three lines on a wide screen because a Bootstrap utility overrode the page's own no-wrap rule.
- **Mobile devices > Needs review: tidier action column.** The Link and Create asset buttons now share one width so their labels are no longer cut, the pickers fill the rest of the row, and Ignore sits on its own line at the right.
- **Core 1.0.0-rc.83 (DB 2.6.255).** The update runs Core's six new migrations (audit chain start, storage scan, reporting feed tokens, document templates, personal to-do items, vulnerability scanning): empty tables, nothing is switched on. The update also brings the push-update and explain-offer calls used by the asset page, the fix for a pilot ring that comes from a policy (the device could be offered a pilot build and then get a 404 on the download), and batched reads for the asset and policy pages.
- **Administration > Settings > RivetDocs can be saved (DB 2.6.256).** The page and its save handler used two settings columns that no database update or db.sql created, so the page said "Run the database update first" forever. The update now adds them.
- **People import and Start a workflow for many people no longer offer onboarding/offboarding when that switch is off.** Every start was refused anyway; the workflow picker now lists only templates that can be started, and the breadcrumb matches the card title. The Approvals "Kind" column no longer wraps.
- **Execution control lists lifted suspensions too.** Only active suspensions were listed; the page already had the "Lifted" state and the lifting person, but asked the API for active ones only. It now asks for lifted ones as well, and a lifted whole-instance suspension no longer shows the red banner.
- **New User and Edit User: the password hint shows the real minimum.** It said "8 characters" while the server enforces the sign-in policy minimum (12 by default); it now shows the configured number.
- **Asset list: the row menu follows the permission levels.** Archive and Restore now show for anyone with Modify access to Assets and Move to Trash for Full, the same levels the server enforces; before, only administrators and custom roles saw them, so Technicians had to use the asset page.
- **Phone width: status badges in card headers are no longer cut off.** Badges such as "Cannot reach server" on the integration settings pages now wrap below the title instead of running off the card.
- **Workflows list scrolls sideways on a phone instead of widening the page.** The table sat in a plain wrapper; it now uses the responsive table wrapper.
- **A bare /agent/ticket.php no longer ends in a server error.** Without a ticket in the address it now opens the ticket list.
- **Service catalog: the item pop-up is wider.** The Request form and Approval steps tables were cramped at the large size; New and Edit now open at the extra-large size.
- **Endpoint agent, Devices:** a device whose last update failed shows "Update to X failed" with the reason, and a **Clear failed updates** button, so it is offered the version again (before, the handler existed but nothing in the page called it).
- **Endpoint agent, Metric storage and partitioning (PostgreSQL):** a switch that sets the `partitioning` limit, with a plain explanation (it was a read-only card with Off and no control). MariaDB keeps its probe and Enable buttons.
- **Policy page: clearer and about 2.5 times faster to open.** A new "What this policy does" card sums the policy up in plain sentences (what it sets, whether it is on, where it applies). The settings are grouped as Reporting schedule, Features, Update ring and Checks, each with a short plain-language help text, the global value it falls back to, and a badge showing whether the value is inherited or set by this policy (it follows the select as you change it). Assignments show a type badge and name for each place, and the Assign panel is now two steps: choose Everything, Department, Site, Group, Tag or Device, then search and pick one. The device, tag, group and department lists load when used (new `agent/rmm_scope_options.php`, with a search box) instead of being built on every page load, and Explain a device uses the same search. Scratch DB with 500 devices, 30 groups, 200 tags and 25 policies: opening a policy 179 ms to 70 ms and 127 to 62 queries. The list page and the remaining cost of Explain a device (one Core call per policy layer) need RivetCore changes that are queued.
- **Asset page loads about three times faster for a device with many checks.** The 24 hour check trends were read and drawn while the page was built (up to 20 history reads and several thousand time parses: the biggest cost by far). The Checks card now shows a placeholder and `js/rmm_panel.js` fills it from the new `agent/rmm_check_trends.php` when the card comes on screen; the trend drawing joins neighbouring same-status points into one segment and parses each time once; and the access policy reads a user's account row once per request instead of once per ability checked. On a scratch DB with a device of 60 checks, 12,000 history rows and 400 software entries among 500 devices: server time 211-242 ms to 70 ms, queries 144 to 94, page 485 KB to 187 KB.
- **Agent binaries: one row per version.** Since Core rc.30 Windows and Linux builds are separate rows keyed on version + architecture + OS, so one version appeared several times with no way to tell the rows apart. The table now has one card per version with its builds as labelled chips ("Windows x64 9.7 MiB", "Linux arm64 8.7 MiB"), SHA-256 and upload time behind an expand arrow, and Make current / Offer as update / Deactivate / Reactivate acting on every build of the version with the ring and rollout set once. Each build still goes through the same server-side publish/offer checks as before (the builds are read from the database by exact version, never from the form). Only the current version, anything newer and the one before it are shown; older versions fold under "Older versions". A fleet line above the cards ("5 devices: 0.9.6 (3), 0.9.7 (2)") shows which agent version the enrolled devices run. The old per-build table, with a Platform column, stays under "Advanced: per build" for single-file control. No schema change.
- **Asset page: the per-core CPU chart tooltip no longer runs off the chart.** With many cores it listed every one and was cut off; it now shows the eight busiest, busiest first, with a "+ N more" line.
- **Endpoint agent settings: the Online / Offline / Stale / Never legend is tidy.** The status badges were oversized and out of line with their text; they are now compact and centred.
- **Badges inside a line of small text are sized to it.** Status words such as "Not used" in the metric history card were oversized pills that dwarfed the sentence beside them.
- **Agent updates: the ring drop-down in each release row is wide enough.** "pilot" no longer runs into the select arrow.
- **Indexes for the notification bell and the ticket list (DB 2.6.254, issue #96).** Adds `idx_notifications_user_dismissed` on notifications and `idx_tickets_assigned_closed`, `idx_tickets_contact` and `idx_tickets_number` on tickets. Additive and idempotent; no data changes.
- **Add device / Build installer: a clear empty state for "Install with the agent".** When the catalog has no app for the department and OS, the block now shows a muted card with an icon, "No catalog apps for this department and OS yet" and a link to the software catalog, instead of one bare line (same for "software deployment is switched off"). App tick-boxes use the same size and spacing as the Mesh and Managed-by-another-RMM boxes above them. Both the full page and the installer pop-up.

### Fixed
- **Reports count tickets that have no department for people limited to some departments**, as the Tickets list already does, so some figures (including scheduled reports) can go up. Tickets by department, the time detail and the CSAT breakdown show them in a "No department" row.
- A sent reply is no longer offered back as an unsaved draft.
- A half-written reply survives adding a task or logging time, and a reply that did not reach the server (session expired, no connection) is offered back with its reply type.
- Departments on phones and tablets: one card per department. The list fits a 1280px screen.
- My dashboard on a phone starts with what needs you now (my overdue and due today, unassigned, new alerts, SLAs about to break); long lists show five with Show all, and empty panels take one line.
- For a technician limited to some departments, a license of another department on an asset is no longer a link that ends in "not found", and tickets without a department have no empty department link.
- Table cells no longer break words in the middle ("Producti / on") where the table has room for whole words.
- The Tickets list shows the SLA badge and the Merged label again.
- Finding details show ticket numbers and owner names only to people who may see them, and advise quarantine only where it can work.
- The configuration change view is readable in light mode; words no longer break mid-way in Security and Assets tables; Link agents waits for a tested connection; filters and the connections table fit a phone.
- Ticket page: one attachment query instead of one per reply, and much less HTML on a long ticket.
- Ticket page: a live page that cannot have a stream asks every 30 seconds and tries a stream again after a few minutes.
- A ticket whose vendor is no longer shared with its department can be saved again without changing the vendor.
- On PHP's built-in server (the demo), live update streams no longer hold a worker for a minute and make other requests wait.
- Workflows: the status and type filters work again (their inline handlers were blocked by the security policy).
- A department with its own Wazuh connection keeps its own row; a failed job never shows raw JSON as its reason; the Save bar no longer covers fields.
- A company-wide connection is shown once with one state; "Published by" names the person; scan history says why a job failed; row actions stay on screen on Profiles, Drift and Quarantine; the agent releases table fits a phone.
- Layout: the Assets row menu and the Tickets Created column stay on screen at laptop widths; on phones the Assets and Tickets headers take less room, Users and dashboard tables show as cards; dashboard dates use the company format and mark overdue; long warranty notes wrap.
- Push notifications are sent after the response, so submitting a request, approving or completing a task no longer waits for them.
- API: POST service_catalog accepts an optional request_id, and repeating it returns the first ticket instead of creating another.
- API: opening an endpoint file by its own path (/api/v1/<name>.php) answers 404 with an explanation instead of an empty success.
- ClamAV list: each row and the State filter use the same five groups as the counts; Scan is offered only where it can run.
- The API follows the pages: read-only remote management users cannot queue a ClamAV status check.
- ClamAV counts only computers that have ClamAV installed, and lists them first.
- Threat detections lists every open detection, and any list that is cut short now says so.
- New deployment: choosing another department now updates the form. A link to one deployment opens it, Retry is offered for an offline computer and Start for a deployment awaiting approval.
- Configuration management actions are limited to administrators and managers, and Security actions check the department they name.
- Text from alerts, computers and the requester panel is shown in tickets exactly as written.
- Satisfaction comments and worksheet signer names are shown in ticket notes exactly as written.
- Endpoint agent: a version card now shows what is offered as an update and keeps the ring and rollout you saved, instead of showing pilot and 10 again.
- Endpoint agent settings: the page also keeps its scroll position after actions that return to a card rather than a tab (for example the agent build settings).

### Added
- Security connections: a **Sync now** button next to Test connection. It checks the Wazuh manager, matches its agents to computers and reads findings right away (the same work the scheduler does every 15 minutes), then the status card shows the result. Test connection now also stores its health answer, so "Last check" no longer says "never" after a test.
- The status card reads "Computers matched" as matched of Wazuh agents (as of the last Sync now), and says "Not synced yet" instead of "0 of 0".
- **Security and Configuration pages: redesign on the shared list pattern.** Every list (Findings, Threat detections, ClamAV, Quarantine, Managed agents, Scan history, Profiles, Revisions, Pending approvals, Deployments, Drift) now has the same parts as the Assets list: a search box, filters (status, severity, tool, computer and more) with removable filter chips, sortable headers on a sticky header row, numbered pages, an empty state, and a row you can open to see the real detail (the full finding, the profile's settings, the revision's settings and what changed since the previous revision, each computer's deployment result, the two drift fingerprints). The tab bars show counts and mark the current tab. Configuration pages and the Security pages are company-wide by default; the department is a column, and `?client_id=` narrows a page to one department (shown as a removable chip). There is no department dropdown. Row actions sit in one Actions menu. New profiles and deployments choose their department inside the form, because a profile applies to one department's computers. Fixes a Managed agents "Add to group" form that posted no department. Built on `rivet_sortable_th`, `rivet_filter_chip` and `rivet_url_without` from `includes/list_ui.php`; no Core change, no database change.
- **RivetCore rc.90: automatic ClamAV status checks.** Core now queues a `clamav_status` job every 15 minutes (from the housekeeping the cron already runs) for each computer that announced ClamAV support and has no ClamAV state or one older than 24 hours, so computers no longer wait for a manual Check now. The Security overview and the status strip show when that pass last ran; Check all computers stays for an immediate check. No migration.
- **Security and Configuration pages: design pass.** Every Security page now opens with a status strip (Wazuh connection and health, ClamAV coverage, open findings with the critical count); the Configuration pages show profiles, revisions waiting for approval, deployments in progress and computers drifted. Administration > Security connections is rebuilt as a connection status card (status, manager, last check, computers matched, Test connection) above four numbered steps (Manager API, Indexer, Network and certificate, Dashboard links) with help text under every field, a sticky Save bar and a Match computers step. Empty states now offer the next action. The company-wide agent list stops after the first failed answer instead of waiting for the manager once per department, and a screen-reader label no longer widens the Managed agents table on a phone.
- **Assets list: a "Last signed in" column.** Pick **Last_Signed_In** under Show Columns on Infrastructure > Assets to see the user each computer's RMM or endpoint agent last reported (a dash when the asset has no RMM link or nothing was reported). Sortable, with blanks last. Needs RMM access; no database change.
- **ClamAV: Check all computers, and clearer "not checked" wording.** ClamAV state exists only after a computer has answered a signed `clamav_status` check, so a computer that was never checked used to look as if ClamAV was missing. The ClamAV page now says **Never checked** (and "Not installed (the computer answered)" only when it did answer), has a **Check all computers** button (one check per enrolled computer of the department in view, or all departments) that reports how many were queued and, when a computer cannot take it, why (for example the agent is too old and needs an update). A computer's Security tab offers **Check ClamAV now** when nothing has reported yet.
- **RivetCore rc.89** (no migration): the Wazuh transport honours the connection's own list of internal networks, so an internal manager needs only that list.
- **Wazuh is one connection for the whole company; the Security pages open company-wide.** Administration > Security connections shows only the company-wide Wazuh form (super administrator only; no department picker, no per-department connection) and a **Link agents** button that matches Wazuh agents to RivetIT computers by host name across the company (a host name that fits two departments is left for review, an agent with no computer is listed, nothing is created). On the Security pages (Overview, Findings, Threat detections, Managed agents, ClamAV, Quarantine, Scan history) the department dropdown is now an optional filter that defaults to **All departments**, so they open with company-wide data; computers show their department underneath in that view. Configuration management stays per department.
- **Company-wide Wazuh connection (RivetCore rc.88; no database change).** Administration > Security connections now opens on **Company-wide (all departments)**: one Wazuh manager can serve every department that has no connection of its own, and a department can still bring its own (the picker lists each department; a department's own connection, even a disabled one, always wins, and removing it falls back to the company-wide one). Only a super administrator can change the company-wide connection; everyone else with access sees it read-only. Each finding stays with the department of its computer and no computer is counted for two departments (a host name that fits computers of two departments is never linked). Test connection now says why a connection is not working: not configured, switched off, incomplete or unreachable, with the reason. The Security > Wazuh tab shows when a department uses the company-wide manager.
- **Security module (RivetCore rc.87, DB 2.6.258): Wazuh, ClamAV and configuration management. In beta, work in progress; everything is off by default.** Turn it on under Administration > Endpoint agent > Security module (five switches: Security, Provider connections and findings, Wazuh, ClamAV, Configuration management). With it off there is no menu entry, page or scheduled work. When on, technicians whose role allows it see **Security** in the menu: Overview, Managed agents (Wazuh agents linked to computers by host name, groups), Wazuh status, ClamAV (status, on-demand scans), Threat detections, Quarantine (restore, not a threat, delete), Scan history and Findings (acknowledge, resolve, ignore), plus a read-only Security tab on a computer's RMM panel. **Administration > Configuration management** (administrators) has profiles and templates, an editor, revisions, pending approvals, deployments and drift; a technician's change needs a super administrator or a manager (RMM scripts level 3 while "level 3 users may approve" is on), and nobody approves their own. **All connection settings live in Administration**: Settings > Security connections holds each department's Wazuh manager and indexer URL, credentials (stored sealed, never shown again), pinned certificate, internal networks and a Test connection button; the Security pages only show status and link there. Access: security.view needs RMM level 1, security.manage level 2, config.edit scripts level 2, config.deploy scripts level 3, config.approve scripts level 3 with the switch, wazuh.manager.edit administrators only. The database update (2.6.258) creates the Security tables through RivetCore migrations 0066 to 0072. The Wazuh and ClamAV parts have not been run against a real Wazuh manager or a real computer yet: try one department and one pilot computer first.
- **Security and Configuration pages: visual clean-up.** Page icons and empty-state icons were missing (the icon name lacked its `fa-` prefix; the shared page header and empty state now accept both forms). The department chooser moved into the page header, as on the other RMM pages, and shows as a plain label when there is only one department. Filter rows are one tidy strip with inline labels, tables keep one line per cell and scroll sideways inside their card on a phone (they used to wrap one letter per line), empty states sit in a card, and Critical is the one strong colour (it looked the same as High). The Administration page is titled Security connections. New stylesheet `css/itflow_security.css`.
- **Configuration management moved into Administration.** Its six pages (Profiles and templates, Editor, Revisions, Pending approvals, Deployments, Drift) now open at `/admin/config_*.php` inside the Administration shell with the administration sidebar and the administrators-only guard; RivetCore still checks the Configuration management abilities on every read and write. The old `/agent/config_*.php` addresses redirect (query string kept) and the `config_mgmt` form handler is unchanged apart from where it returns to. The sidebar entry is now **Security config** (shortened so it fits, with its own icon) and **Security connections** sits next to it. The Profiles page says in a sentence what Configuration management is.
- **Security overview: severity chart and by-tool bars.** Two new cards under the KPIs show open findings by severity (one stacked bar, a legend that opens the filtered Findings list) and per tool (Wazuh, ClamAV). Filter rows on Quarantine, Scan history and Revisions now use the same strip as Findings.
- **Navigation step 3: one Assets entry.** The sidebar has a single "Assets" item (Infrastructure); the second Assets and Asset Trash items under Managed devices and the separate Asset Trash item are gone. Assets has two tabs, Active and Trash (Trash for people with Assets level 3), and a Source row (All, Agent-managed, Vendor RMM, Mobile (MDM), Intune, Hypervisor hosts, Unmanaged) that shows only the sources you may use. Each source still opens its own list, because those lists carry columns the plain assets list does not. All old addresses keep working. No database change.
- **Navigation step 2: Patching and software, and Logs.** Patch compliance, Patch approvals, Patch policies, Software catalog, Assignments and Software report are one sidebar item, "Patching and software", with one tab strip on all six pages; Logs is one sidebar item. A tab shows only when its module switch is on and you hold the patch or software view ability (Logs needs the saved-job ability), as before. No database change.
- **Navigation moves onto the shared RivetCore manifest (step 1: Alerts and Automation).** RivetCore 1.0.0-rc.85 is pinned. RivetIT's side of the new navigation manifest is includes/nav_manifest.php: it maps the manifest's entries and tabs to RivetIT pages and answers its switch, ability and gate questions. Alerts now has one tab strip on every alerts page (Open alerts, Agent alerts, Maintenance windows, Escalation policies, Log rules). Automation is one sidebar item under Managed devices with one tab strip (Scripts, Schedules, Script approvals, Execution control, Execution audit, Policies, Check policies, Custom fields, Starter pack); the nine separate sidebar items are gone, and every old URL still works. Tabs appear only when their module switch, ability or gate allows. The Training section's "Overview" is now "Training overview" so no two menu labels match. No database change.
- **Task pop-up opens read-only first.** Opening an existing project task shows its fields as plain values (name, description, priority, status, labels, milestone, assignees, dates, estimate, progress, reminder, repeat, colour) with an Edit button; Save and Cancel go back to the view. The checklist, subtasks, comments and files stay usable without editing, and people who cannot edit tasks get no Edit button. The Reminder and Repeat fields now sit on their own rows, so the repeat number shows three digits and the unit is not clipped (phone width included). No database change.
- **My to-do list (Work > My to-do).** A small private list for each technician, on RivetCore's new to-do module: add an item with an optional date (Today, Tomorrow or a date), a star (starred items sort first) and notes; tick it to move it to a collapsed Done section; edit, delete, and Clear done. Overdue items show in red and as a badge on the menu entry. Only you can see your list: an administrator cannot either, and another person's item answers as missing. It is for technician and administrator accounts, never a module-only login. Needs Core rc.83 and the 2.6.255 database update; there is no switch (it is on for technicians).
- **Asset page, RMM panel: "Agent update" line and a Push button.** Under the device's facts it says whether the device is offered the newest agent and, when not, why (wrong ring, outside the rollout percent, marked failed, agent too old, no build for this OS or architecture, no https service URL, updates switched off). When the cause is the ring, the rollout percent, a failed mark or a minimum version, **Push X now** offers that version on the device's next check-in and clears the failed mark; it is audited ("Agent Update Pushed"). Needs RivetCore rc.83 (`explainAgentUpdate` / `pushAgentUpdate`); on an older Core the line stays hidden and nothing else changes.
- **Asset Trash and a 30-day grace period (DB 2.6.253).** Deleting an asset now moves it to a new Trash (Infrastructure > Asset Trash, for people who may delete assets) instead of deleting it; it is hidden everywhere else, and is deleted permanently after 30 days. Archiving no longer retires the computer agent at once: the agent keeps working and a daily job retires it 30 days after the archive if the asset is still archived (unarchive cancels it). In the Trash, the daily job revokes the agent through RivetCore (reason "asset in trash for 30 days") and then deletes the asset; if Core refuses or remote management is off nothing is deleted, the Trash shows "waiting: <reason>" and it is tried again the next day. Restore puts an asset back (a revoked or retired agent stays that way: re-enrol needed); Delete permanently asks for the asset name and revokes the agent first; both also work on a selection. The assets list and contact page row menus, the bulk archive/delete, and the REST API's asset delete all go through the same code, so nothing bypasses the Trash. "Retire device now" and "Revoke device now" stay in the Manage menu. The 30 days is a constant (ASSET_TRASH_DAYS), not a setting.
- **Asset page: Archive, Unarchive, Delete, Retire device and Revoke device.** A new Manage menu in the asset page header. Archive and Delete use the same permission levels as the assets list; an asset with a computer agent is never archived or deleted while its agent is still live: Archive retires the device first, Delete revokes it first (reason "asset deleted by <user>"), and if RivetCore refuses (no device permission, remote management off) the asset is left alone and the reason is shown. Unarchive never brings a retired or revoked device back (re-enrol needed). Retire device (for a decommissioned computer whose record you keep) and Revoke device (with a reason, for a lost or compromised one) show only to people who may manage devices in that department; assets without a computer agent get only Archive and Delete. Delete asks you to type the asset name. No database change.

## [26.10.91] - 2026-12-11

- **Fixed: Connect on the RMM Assets list, the asset page and the legacy asset page ignored the Rivet Console** and always opened the MeshCentral web tab. With the Console switched on it now opens the Rivet Console (same single-use link, Download / Open in browser instead / Try again beside it); with it off, or for a device linked through a vendor RMM, nothing changes. `agent/post/rmm_remote.php` returns the console link for endpoint-agent devices.
- **RMM devices: a custom name (display name) next to the hostname** (DB 2.6.252 adds `asset_rmm_links.display_name`, additive; run Administration > Updates). A pencil beside the device name (RMM Assets list, the asset's RMM panel, the vendor RMM card) sets a friendly name; the list and panel show it in bold with the hostname small under it, search matches either, sort by name uses the shown name, and the dashboard, script picker and ticket asset card show it too. Display only: the computer is not renamed, no agent or vendor sync writes it, and clearing it falls back to the hostname. Needs RMM write access and department access; audited as "Device Custom Name". Up to 100 characters. Docs: user guide, RMM Assets.

## [26.10.90] - 2026-12-08

- **Fixed: running a script or job from an asset or device page returned HTTP 500** (`rivetRmmExecReadPost()` was not loaded in `agent/post/rmm_agent.php`; broken since the execution-context change of 2026-11-29).
- RMM Assets: a long custom device name is cut with an ellipsis (full name in the tooltip) instead of widening the table and pushing the row buttons out of view, and the custom-name box stops at 100 characters instead of failing on save. Dialog prompts accept a maxLength option.
- **Rivet Console: Connect without a second sign-in (optional, off by default; DB 2.6.251).** RivetCore 1.0.0-rc.80 to 1.0.0-rc.82. The Rivet Console is an optional Windows app (`rivetconsole://`); with it switched on (Administration > Endpoint agent > Remote > Rivet Console: the switch, the public https address, the download link), Connect on the asset panel, the device page and the Remote tab mints a single-use link (60 seconds) and opens the app, with Download Rivet Console, Open in browser instead and Try again beside it. New public routes `POST /api/v1/endpoint_console/redeem` and `/events` (no session, no CORS, JSON only, `no-store`, rate limited, TLS through the trusted-proxy rule). No new permission; with the switch off nothing changes. DB 2.6.251 runs Core migration 0058 (additive; run Administration > Updates). Docs: `docs/CONSOLE_CONNECT.md`. Not yet verified with a real Windows PC.
- **Dependency security update.** PHPMailer 7.2.0 to 7.5.0 (eight advisories fixed in 7.4.0: header injection through Priority/type/DKIM properties, address handling, html2text ReDoS), moment 2.29.4 to 2.31.0 (locale-name path traversal), and patch updates to aws-sdk-php, guzzle, predis, firebase/php-jwt and nyholm/psr7. The one remaining composer advisory (mcp/sdk GHSA-f4rf-6ghj-mhr6, Low) only affects the SDK's OAuth proxy and registration middleware, which RivetIT does not use; it is recorded as an audit exception in composer.json.

- **Network interfaces: subnet mask, default gateway and DNS servers** (fields on the interface form, shown in the interface list; DB 2.6.250 adds the three columns, additive). Run Administration > Updates after deploying; until then the form saves without them.
- Script parameter editor: the "Longest, bytes" box is removed (Tactical RMM has no such setting). A length saved earlier is kept; otherwise Core's default applies.
### Changed
- Pickers inside a modal (asset Edit Status, etc.): when the list opens near the bottom of a short window the modal scrolls to show it, instead of leaving it cut off behind the footer.
- Pickers: picking a value in a single-choice picker after typing showed a blank box; the chosen value now shows straight away.
- Pickers: the blinking caret in a single-choice picker no longer sits far to the right of the chosen value; it shows once something is typed.
- Device Remote tab: the Mesh agent facts (Mesh agent, Node id, Mapping, Last reported) are one row each again (my earlier spacing change ran them together on a line), and starting a remote session from the header or from the tab clears the other one's old status message, so only one "Remote session ready" shows.
- Contact pickers (asset Edit and New ticket Assign To): typing no longer leaves "Select Contact" or the chosen contact beside the typed text, and the empty "Select Contact" row is no longer listed as a choice (a clear button replaces it). Applies to every single-choice picker.
- Buttons no longer shift down 1px while pressed (the "..." button in a button group jumped on click).
- RMM Assets: the row "..." menu fix never ran (it executed before Bootstrap was loaded); it now waits for the page, so the menu overlays the table instead of being clipped.
- Pickers: the double arrow on styled pickers is gone (the wrapper drew the select's own arrow as well as the picker's chevron).
- Pickers: typing in a single-choice picker hides the chosen value so the placeholder and the typed text no longer show side by side (New ticket Assign To).
- RMM Assets: the row "..." menu fix only applied to users with the bulk "managed by another RMM" ability; it now applies to everyone (the menu was still clipped and needed a scroll).
- RMM Assets bulk bar: the department, location, group and policy choices are the styled searchable pickers instead of the plain browser list.
- Device approvals: the Decision cell keeps a minimum width so the asset picker and its buttons are no longer squeezed.
- Device Remote tab: the Mesh agent facts use a tight label/value grid with even row spacing, and the Desktop, Terminal and Files buttons are all green like the header ones (Terminal and Files were red).
- Add device / Build installer: the Department, Location, Update ring and Device type pickers are now equal-width columns (they were 5/4/3/4 wide, so the row looked lopsided).
- Text editors (ticket reply and note, descriptions): the blank band under the last line is gone (the auto-grow editor added a fixed 50px of space; now about 12px).
- New ticket: the Asset list shows only the chosen department's devices (it also listed devices with no department). Long contact and asset names in a picker now end in an ellipsis instead of being cut off.
- Pickers inside a scrolling table (for example the Decision column on RMM > Device approvals) open over the page instead of being cut off by the table.
- Settings > Integrations > Backups: the Comet on/off switch is now its own card with its own Save button, separate from the credentials form. Turning it off dims the credentials and also switches off the Backups page, backup alerts, the cron poll and the webhook; saved credentials and mappings are kept.

### Fixed
- **Ticket "Change to another department": the New Contact list can no longer sit on "Loading..." forever.** The contact request now has a 15 second timeout and, on a timeout or error, shows "Could not load contacts - select this to retry" instead; a quick department change can no longer be overwritten by a slower earlier answer. The cause that could be reproduced: every request from one login is serialised by the PHP session lock, and the AI actions (reword, ticket summary, reply draft) held that lock for the whole model call, so the dialog (and its contact list) queued behind them; they now release it before calling the model. No database change.
- **Mesh agent is installed even for devices "managed by another RMM".** RivetCore 1.0.0-rc.60.1 (a patch on rc.60; the fix is also in rc.81). A device enrolled from an installer with "Also install the MeshCentral agent" ticked AND "managed by another RMM" set was left "Mesh agent: waiting for approval" forever, because Core treated the Mesh push as automation and skipped it. The tick is an explicit request, so it now installs; the switch still keeps scripts, patches and software deployment off the device. Devices already waiting get it at their next check-in. No database change.
- **Update page: the "Server step required" notice shows only when it applies** (a backup or restore-drill systemd unit still runs from the web folder, or the root-owned tooling copy is behind), and its command now uses this install's full path and the real web user.
- **Ticket list: category colours from Administration > Ticket Categories** now show on the Set Category menu and the row dot.
- **RMM data store card: the PostgreSQL setup script collapses** once a connection is saved and its last test passed.
- Ticket attachments: **View** now opens photos, PDFs and videos in a new tab instead of downloading them, on the agent ticket page (attachments card and reply attachments) and in the department portal. The links went straight to the static `/uploads/tickets/` file, which the web server deliberately sends as a download (so an uploaded .svg or .html can never run script). They now go through a login-checked page (`agent/ticket_attachment.php`, `client/ticket_attachment.php`) that picks inline or download from the file's real contents using the same safe allow-list as the Knowledge Base (PDF, images and now mp4/webm/ogg/mov video; never html, svg or xml). Download links add `&download=1` and still download. The portal only serves attachments of replies the portal shows (not internal notes). The shared serving code now supports HTTP Range requests, so video seeks and plays in Safari. Editor inline images and email attachments are unchanged. No database change.

- Managed devices menu: Approvals (script and schedule runs waiting for a second person) now sits in the Devices group instead of under Automation, so people who approve find it with the devices.
### Added
- **RMM execution security hardening** (RivetCore 1.0.0-rc.80; database update 2.6.245; see docs/RMM_EXECUTION_HARDENING.md). Scripts can now run in three contexts: System (as before), Restricted (a fixed non-administrative account the agent creates) and Current User (the signed-in person's session). A context selector is on the script run dialogs, the schedule form and the script editor (the default of a version); non-System choices appear only for devices whose agent announced them and for people holding the matching ability. New role modules: RMM final approval (the last approver of a System run, separate from administrator) and RMM execution control (level 1 reads the audit, level 2 also suspends). Approvals show the context, the chain and who approved which stage. New pages under Endpoints > Automation: Execution control (emergency suspension for the instance, a department, a site, a group or a device, with a reason; the approval-chain switch with a warning) and Execution audit (read-only, filterable). A device page shows a banner while execution is suspended. Job lists label the state Refused and the reason Context mismatch. Nothing changes for existing System runs until an administrator turns on "Enforce the approval chain"; the update only applies Core migrations 0056 and 0057 and adds the two role modules. The audit-pruning job keeps the execution audit trail at least as long as its jobs. Windows contexts stay off until verified on real machines.
- **Comet Backups tabs** (no database change). RMM > Backups now has Overview (the existing table), Jobs (24 hours, 7 or 30 days with department, status, type and device filters, success-rate cards and a per-job page with size, files, duration and, for failed jobs, the log), Storage (server free space with a low-space warning, buckets, shared quotas, usage per backup user, sortable), Devices (live online status and agent version from the Comet server, devices with nothing protected, devices with no backup in 7 days, policy) and Verification (Constellation status and last report, or "not enabled"). Read-only; each tab loads and fails on its own; results are cached for about a minute and capped at 500 rows. Technicians restricted to some departments see only those departments' backup users on every tab and job page; server-wide figures are for unrestricted technicians. The endpoints used are listed in `docs/COMET_BACKUPS.md`. Not yet checked against a live Comet server.
- **Device groups page** (no database change). Managed devices > Devices > Device groups lists the groups of RMM devices (name, description, device count, the tags a group follows), creates, renames and deletes them (with a confirmation), opens a group to show its members, adds devices found by name or serial and removes the members that were added by hand. A member that joins through a tag is marked "By tag" and is changed through the tag. Everything runs through RivetCore as the signed-in user, so only an administrator can change groups and a viewer sees them read-only; Core's own refusal text is shown. Editing the tags a group follows is not on the page yet. The "None exist yet" line of the policy and script scope pickers now links to the page.
- **RMM Assets bulk actions: Add to group, Remove from group and Assign policy.** Tick devices and use Bulk Action. Add to group takes an existing group or a new name (an existing group of that name is reused, otherwise it is created). Assign policy makes one device-scope assignment per computer (priority 100, not enforced) and skips computers that already have it. Each computer gets its own result line; computers without a RivetIT agent are skipped; at most 200 at a time; nothing destructive is offered in bulk.
- **Device approvals page** (no database change). Managed devices > Devices > Device approvals lists the enrolled devices waiting for approval with why each waits, and approves (link to a chosen asset, or a new asset) or rejects each one, or "Approve selected" (a device with one matching asset is linked to it, one with none gets a new asset, one with several matches is left to be chosen). Decisions are RivetCore's own, as the signed-in user, with its audit. No count badge in the menu: the count is not in the module's state file.
- **Linux fleet page** (no database change). RMM > Patching & software > Linux fleet shows Linux servers grouped by RMM group (cluster): online, overdue critical and security updates, restart pending, failing checks and a PostgreSQL column (any check whose key contains `postgres` or `pg_`). Read-only, reads up to 60 servers per view (not-online first; the rest are marked not loaded), needs the RMM module and the `patching` sub-switch. Only apt scanning is proven (dnf, yum, zypper unverified); RivetMSP does not include it yet. A read-only PostgreSQL check script to use as a script check is in `docs/rmm/POSTGRES_CHECK.md`.

### Changed
- New ticket > Asset & vendor: the Asset, Location and Vendor lists are searchable, assets read "name (type, make model) - user", and the open list is no longer clipped by the modal. The list still only shows the chosen department's devices.
- RMM device header strip (asset page): the CPU / RAM / Disk tiles and the tag box grow with the window width (capped) instead of staying a small fixed cluster, and wrap two per row on a phone.
- RMM Assets: the row "..." menu opens over the page instead of being clipped by the table (the last items needed a scroll). Locations: the "Seen: <ip>" chip is a soft blue (amber when it differs) with normal text and a proper Use button.
- Projects: the Hours and Budget bars now sit inside the project summary card next to Tasks (no separate Effort card), the Tasks list gets more width, the Gantt empty state is centred, and the task form's Priority, Status, reminder and repeat dropdowns use the same polished picker as the other fields (readable options in dark mode, no clipped "day(s)").
- Backup page: the Recovery status figures are bordered tiles (a running drill shows one "Running now" pill instead of "running" twice); the Integration sync watch explanation is a short line with a "How the watch works" fold-out, and on a phone each integration stacks as a labelled block with proper Mute / Forget history / Expected interval buttons.
- RMM script runs through Tactical RMM (Scripts > Run, device Run command) and the automation action "run script" now pass the same execution gate as agent runs: an active suspension stops them and the decision is written to the execution audit. While the approval chain is enforced they are refused (they cannot follow it); run the script through the RivetIT agent instead.
- Tickets: the quick-set menus (category, priority, status, assign) show a small round colour dot beside each choice instead of the tall grey ovals.
- Locations: a WAN IP address field (one or more public IPs, comma separated, for example a primary and a backup line) in the Add and Edit forms and as a column on the Locations list. Needs database update 2.6.243.
- Public IP: the RMM sync now saves the public (WAN) IP Tactical reports for each device (DB 2.6.244), and a RivetIT agent device counts by the address its last check-in came from. The asset page shows it under Interfaces. The Locations list compares it with the WAN IP entered: an address the location's devices report but nobody entered shows as "Seen: x" with a Use button that adds it. Private/reserved addresses are ignored.
- Relationships: the Relationships card is no longer shown at the bottom of every details page. It is a Relationships button in the Edit pop-up of assets, contacts, domains, certificates, documents, vendors and KB articles. The asset page has a Network card with the public (WAN) IP (copy button, source, whether it matches the location's WAN IP) and the LAN IP, instead of the small line under Interfaces.
- Credentials: the department folders are now cards with a login count and last-changed time, a "Find a department" box, sorting (A-Z, most logins, recently changed) and a breadcrumb back to all folders when you open one.
- Credentials: move a login to another department folder, one at a time (row menu, Move to department) or several at once (Bulk Action). It lands at the top level of the new department and clears links to people, devices and vendors of the old one.
- RMM Assets: Bulk Action > Set location for the ticked devices (a device in a different department than the location is skipped and reported); the row "..." button is now a plain icon button instead of a button with a caret; the department and location pickers in the bulk bar no longer both show before you choose one.
- Onboarding Packet PDF: uses the company accent colour (Appearance) for the header band, badges and tints; the wording (title, intro, privacy line, help box, footer) is editable under Administration > Templates > Onboarding packet (DB 2.6.241; blank = built-in text); new Administration > Settings > IT department details (name, phone, email, hours; DB 2.6.242) next to Company Details, shown in the packet's help box instead of the company details when set; the Department is now a dropdown in the packet window (Logins save under the chosen department; a copy can only be attached to the ticket in its own department).
- Onboarding Packet: the email address is the username (no separate username line); "Same password as the computer login" still copies the PC password. Ticking Save to Logins on both computer and email (same password) now saves ONE Login. Passwords are never included in the copy attached to a ticket, so they never reach the department portal.
- Credentials (all departments): departments show as folders with counts; open one to see its credentials ("Show every credential in one list" keeps the old view; search and filters still use the list).
- Department portal: the hovered row in the IT resources menu no longer goes blank (dark text on the dark panel).
- Portal: "Raise a ticket" is now "Submit a ticket" everywhere; the form button reads "Submit ticket". New tickets (portal form and the agent New Ticket window) start with the Remote category selected unless a default category is set under Settings > Tickets.
- Tickets: the filter chips' count badge no longer overlaps the label; the date-range panel no longer wraps labels; a "Hide filters" button collapses the stat cards and filter bar.
- Account menu is compact (small avatar beside the name), solid, and sits clear of the header; header search "Ctrl K" chip spacing; sidebar rows no longer touch each other.

### Added
- Notifications: "Clear all dismissed" permanently deletes your dismissed notifications.

## [26.10.89] - 2026-11-20

### Fixed
- New Ticket: contacts, assets, locations and vendors were empty after choosing a department (and contact search failed). The ajax endpoint now answers as JSON and the modal scripts tried to parse it a second time; they now accept either. Same fix for asset edit, share, SSL fetch, ticket collision, password generator and OTP scripts.

- **Shared central vendors** (DB 2.6.240, one additive column: `vendors.vendor_shared`, default 0, so every existing vendor stays as it is; take a database dump first, then Administration > Update > Update Database). On a central vendor (added in Vendors without a department) tick **Available to all departments**: every department then offers it in its pickers (tickets, assets, services, software, domains, document links, relationships) and lists it, read-only and marked Central, in its Vendors tab. The central list gets a Shared badge and a Shared filter, and each toggle is written to the audit log (who, vendor, old -> new). Unticking it later only stops it being offered for new use; records that already use it keep showing its name. The department view shows only the vendor's own contact fields (no account number, no internal notes, no links to other departments' records). The server refuses to store another department's vendor or an unshared central vendor on a department record. **Behaviour change:** the domain Registrar / Web host / DNS host / Mail host pickers used to offer every central vendor; they now offer only the shared ones (domains already linked to a central vendor keep it and keep saving).

- **RivetCore 1.0.0-rc.60** (DB 2.6.239, one additive column: `endpoint_agent_installer_options.managed_externally`; take a database dump first, then Administration > Update > Update Database). A device moved to another department now takes its alerts, jobs, patch, package and deployment state with it (Core fix); shared design CSS re-installed from Core (no link underline on hover, sticky table header).

- **Move to Department.** On the asset edit modal, the RMM panel of the asset page and the legacy device page, for assets with an endpoint device and users holding `rmm.device.manage`: pick a department (and optionally a site), confirm, and Core's `TechnicianActions::transfer()` moves the device and its asset; the agent's credential is untouched, so it keeps reporting without reinstalling. The bulk Assets "Transfer to Department" now sends every asset that has an endpoint device through the same call (the asset keeps its id; it is no longer copied and archived) and reports which were refused and why; assets without a device behave as before.

- **Managed by another RMM.** A check box on Download installer, Show deployment commands and Create enrollment token (off by default): computers enrolled with it start with automation off. The Bulk Action menu on RMM Assets gains Mark / Clear as managed by another RMM (up to 500 computers; computers you cannot manage, that have no RivetIT agent or that no longer exist are listed together as not changed).

- **Microsoft 365 mailbox alerts say why.** "could not find or create the ITFlow mail folder" now includes the HTTP status and Graph error code of the lookup and the create call (never a token or response body), so an alert tells you whether it is consent/permission (401/403), the mailbox (404), or Microsoft throttling/an outage (429/503). New `tests/graph_folder_error_detail.php`.

- **PHPMailer's `get_oauth_token.php` is no longer public.** It is PHPMailer's interactive refresh-token helper; nothing in the app calls it. It is removed from the shipped plugin and from the `/plugins/` PHP allow-list in `deploy/templates/rivetit-locations.conf`. The live nginx snippets (`rivetit-locations.conf`, `itflow-locations.conf`) still carry the old allow-list until the web-routes apply procedure is run (docs/WEB_ROUTES.md); with the file gone the old rule only produces a 404.

- **Quality is hidden while its module is off.** The admin side nav entries "Quality" and "Single sign-on provider" (the provider exists only to sign people in to Quality) and their settings-search results appear only when Admin > Modules > Quality is on. Single sign-on to Quality was already refused at `/oidc/authorize` and the "Open Quality" menu item already followed the switch. New `tests/quality_nav_gate.php`.

- **Parked ticket statuses.** An administrator can mark a ticket status (On Hold is ticked once on upgrade) as Parked in Administration, Ticket Statuses (DB 2.6.238). Tickets in it stay unresolved but leave the dashboards, the default ticket list and board, the stat cards, the open-ticket counts and the SLA warning / breach events and overdue rule pass. They stay in search, the client ticket tab, single-ticket views, the All view, a Status filter that picks the status, and a new Show parked toggle. Parking does not pause the SLA or change time or billing. The `rpt_tickets` reporting view gains a trailing `is_parked` column; `is_open` is unchanged, so "open and not parked" is `is_open = 1 AND is_parked = 0`. The nightly backlog rollup (`ticket_metrics_daily.backlog_open`) no longer counts parked tickets from the first run after the update; older rows keep the old definition, so the backlog trend steps down on that date.

- **Fix: beta log noise and missing compliance tables.** `includes/rmm_bootstrap.php` only reads the compliance retention floors when the compliance tables exist (every check-in on a database without Core migration 0046 logged "compliance retention floors unavailable" every few minutes). New DB step 2.6.237 re-runs RivetCore's migrations (idempotent), so a database whose step 2.6.199 ran against an older Core now gets 0045 to 0048.

- **Update script reloads the right PHP-FPM unit.** `deploy/update.sh` now tries `php<major.minor.patch>-fpm` (a PHP built from source, for example `php8.5.12-fpm`) before `php<major.minor>-fpm` and reloads whichever is running; before, a source build skipped the reload with a warning. New `tests/update_fpm_unit.php`. `deploy/harden.sh` picks its PHP-FPM unit the same way.


## [26.10.88] - 2026-11-16

- **Clone for worksheet templates and ticket automation rules.** Worksheet Templates list: Clone in the row menu (copies the fields). Ticket Automation: a Clone button per rule; the copy starts disabled until you edit and enable it.

- **Clone for templates.** Ticket templates (Templates > Ticket Templates, list menu or the template page) and Employee Workflow Templates (list menu or template page) have a **Clone** action. A cloned ticket template copies the subject, body, worksheet and tasks; a cloned workflow template copies its form questions and tasks (with their "waits for" links) and starts inactive until you switch it on.

- **Onboarding and offboarding are tickets now (DB 2.6.236).** New switch under Administration > Employee Workflow Templates, "Use workflows for onboarding and offboarding", **off by default**. Off: onboarding/offboarding templates cannot be started (contact page, Start workflow, event rules, HR request approval all skip them), the portal's "Request onboarding" and the onboarding/offboarding HR request types are hidden, and the department portal's Request something menu gets two items, **New hire** and **Leaver**, with a short form each that opens a ticket (edit them under Service Catalog). Role change and transfer workflows work as before; existing runs and templates are untouched.
- **Ticket templates can carry a worksheet.** Edit (or create) a ticket template and pick a Worksheet; every ticket an agent creates from that template gets it attached, ready to fill in.

- **Workflows page (Service Desk > Workflows).** One list of every employee workflow with search, status and type filters, a progress bar, and Open / Cancel / Delete (delete needs client-delete permission; tickets already opened are kept), plus Start workflow and (admins) Edit templates. The workflow page links back to it and has a Delete button.
- **Fix: adding a built-in preset from a template's page showed a blank page.** The page's save handler was never loaded (the same applied to editing or archiving the template from that page); presets, starters and template edit now work there.

- **Employee Workflows: one-click "Open an onboarding ticket" / "Open an offboarding ticket" presets** (template page > Add a built-in preset). The workflow opens a ticket in the person's department with the start/last day, manager and checklist name filled in, so you don't need a separate ticket template.

- **Tickets: "New from workflow..."** (arrow next to New Ticket). Agents pick a person and an Employee Workflow template (plus its form questions) without opening the contact first; the workflow starts exactly as from the contact page, so its "Create a ticket" steps open tickets and the other tasks appear on the workflow page. Needs client-edit permission and respects client access.

## [26.10.87] - 2026-11-16

- **Employee Workflow task editor redesigned.** The Edit Task dialog is wider and its fields flow in a clean responsive grid (they were squeezed into unreadable slivers); Required is a switch; the built-in preset picker shows the short name with the description underneath instead of one clipped line.

- **Asset details: the left card is fixed for assets with a description and photo.** The description no longer wraps one character per line, and the photo is a normal full-width picture under the name instead of a huge oval. **New asset types: Server Room, Rack, UPS/Power and Storage/NAS** (Other no longer needed for these); the RMM asset matcher knows them too.
Database 2.6.245 to 2.6.248 (deep-scan round 2 and the red-team rounds). Re-copy your calendar subscription link once (see below). The update to 2.6.246 adds one table and reads the activity log once (see "Sign-in recognition table"). The update to 2.6.247 adds the recipient columns of client approvals (see the IT-RT16 note); it is safe to run on a populated install. Upgrade note (IT-RT17): a client approval that was already pending before 2.6.247 and was asked by a technician below Service Desk level 3 cannot be answered from the link that was already e-mailed (portal or guest link: "This approval cannot be answered from this link"); a level-3 user has to withdraw and ask it again. Rolling back: the migration is additive, so the code can be rolled back to the 2.6.246 release with the database left at 2.6.247, but then every per-recipient link already mailed (or still waiting in the mail queue) answers "Cannot find/approve that task", and the shared approval link, which portal contacts can see, approves bound approvals through the old guest link again. Prefer rolling FORWARD, or restore the pre-update backup; after a code-only rollback withdraw and re-ask every pending client approval. Code before database: if "Update App" ran but "Update Database" has not yet, answers use the old strict rule instead of being refused (IT-RT17). The update to 2.6.248 (IT-RT20) adds three vetting columns to contacts; safe on a populated install. After it, EVERY existing contact is unvetted until a level-3 user opens and saves it (see the IT-RT20 note).

- **Backup publishing, shredding, approval withdrawal and contact sign-in method (IT-RT18).** Backups and restore tooling: `rivetit_publish` pins its destination once (a symlink or a non-directory is refused; device:inode and owner are recorded and re-checked; every step runs inside the pinned directory with base names only), so the web user can no longer rename `<app>/backups` to a symlink and make root create files, including the settings key file, in another directory; the settings key is accepted only when it is 32 to 128 hex characters (otherwise the run aborts or the key file is skipped); `itflow-backup.service` and `itflow-restore-drill.service` run with `ProtectSystem=strict` and a `ReadWritePaths` list; the install no longer leaves the backups parent writable by the web user. The restore drill and temporary-file cleanup no longer run `shred` as root inside a tree the web user owns (a directory swapped for a symlink could make root shred any file); the work directory stays root-only and is removed with `rm -rf --one-file-system`. The dump filter treats `12e` and `1e` as names, not numbers (`1e5` is still a number). Client approvals: closing a ticket no longer deletes its pending approval. The approval is kept as a DECLINED row (`approval_approved_by` = 'withdrawn: ticket closed'; the status list has no 'withdrawn' value and no migration was added), its link key is rotated and its recipient rows are removed; a declined approval still blocks completing the gated task, so a level 2 technician cannot close the ticket and then finish the task without sign-off, and reopening the ticket does not clear it; only a Service Desk level 3 user asking again (or deleting the row) does. The recipient list in the ask is now required (`recipients_digest`), is audited in full, flags a recipient last changed by a user below level 3, and an ask is refused when a recipient's address (plus-tags included) belongs to an active agent account below level 3. An agent below Support level 3 can no longer change his own e-mail in the profile (the change is held and audited). A contact added or re-pointed after the ask still cannot answer (the recipients are recorded at the ask). The ticket page shows the Approve link only to a viewer the answer rule would accept; the training roster archive/restore and the Workflow archive-contact step follow the same contact rules (restore of a flagged or portal-login contact needs level 3; archive is refused for a person in a pending approval). Contacts: saving a contact whose login signs in through OIDC or Odoo no longer blanks the sign-in method or revokes the API tokens (the form shows the current method; an empty posted method revokes only a local or Azure login, and 'No Access' also ends that login's portal sessions; for an OIDC or Odoo login 'No Access' in this form changes nothing). The sign-in `logs` floor is remembered in Redis for 20 seconds (reset, sign-in, API and MCP counters share it). `ReadWritePaths` of the two backup units is the app's `backups` folder (the drill also `uploads`), `/var/log`, `/var/lib/rivetit` and rclone's cache: anyone running `--dest` elsewhere must add that path to the unit; `install.sh` no longer chowns `config.php` as root and refuses symlinked `uploads` and `backups`. Tests and docs: the key guard for database test runs prints a NOTE when the scratch key file does not exist yet; three older tests drop their scratch databases even when they fail; the Redis-down notice test again checks the install-wide count; the Comet known-sender docblock says the failure counter is reset by a correct-secret refresh. Decision 18 in docs/FINDINGS-DECISIONS.md records the contract and the accepted MCP guess-ceiling residual. No migration in this round (2.6.247 is the last).
- **Self-service e-mail rule and unvetted sign-off recipients (IT-RT19).** One function (`userSelfEmailChange`) now governs every door where an agent changes his OWN e-mail: the profile page and `PUT /api/v1/me` (which skipped the level check). Below Support level 3 the address stays (the profile saves the rest; the API answers 403 and writes an audit row, after the password/MFA proof); at any level an address that belongs to an active customer contact or portal login (case, `+tag` and quoted local part folded) is refused. A quoted local part (`"name"@host`) is read as the same mailbox in the agent-identity check. The contact CSV import below level 3 no longer stores e-mail addresses (audited) and writes one Contact/Create audit row per imported contact. Asking a client approval now REFUSES a recipient that no level-3 user vetted (no audit row for the contact, or the newest one is by a user below level 3: a level-3 user opens and saves the contact to vet it), and below level 3 a ticket that has a client approval can only be pointed at a vetted contact. Contacts created before this release have no per-contact audit row from older paths: the first ask after the update tells a level-3 user to save each such recipient once. No migration.
- **Explicit contact vetting (IT-RT20, DB 2.6.248).** Whether a contact may be asked for a client sign-off no longer depends on who wrote its newest audit row. `contacts.contact_vetted_by / contact_vetted_hash / contact_vetted_at` are set ONLY when a level-3 or administrator user saves the contact in the add or edit form (or imports a CSV) with an address; the hash is sha256 of the lower-cased, trimmed e-mail, so any change of the address (by anyone) un-vets the contact, while a level-2 name or phone edit, a customer's own portal edit, notes, tags, bulk edits, workflow steps, the mail-request converter, the e-mail parser, portal and directory sync neither vet nor un-vet it, and the nightly log purge no longer lapses it. The vetting user must still be level 3 at ask time. Product decision: existing contacts start UNVETTED, so after the update a level-3 user has to open and save each contact that will be asked (a level-3 'any' ask to an unsaved contact is refused, with the reason named in the ask dialog, which now shows a red 'not vetted' badge; the 'changed by a user below level 3' badge stays). Code before database: until 2.6.248 is applied the old log-based rule still applies, never a refusal of everything. Also: refusing a level-2 re-point of a ticket contact to an unvetted contact now says the address was never checked (it said a sign-off was pending, and `approvalGateDeny` was missing its `$nothingPending` parameter, so the always-on wording never showed); a held e-mail change in the profile no longer also flashes 'User details updated'; the agent identity match folds Gmail dots, +tags and googlemail.com (hyphen and other providers' aliases are not folded). Rolling back: the columns are additive and unused by 2.6.247 code.
- **Sign-off recipients, closing a ticket, test and backup tooling (IT-RT17).** Client approvals (see IT-RT16): (1) changing a department contact's e-mail or its primary / technical / billing flags, adding a contact WITH any flag, and moving or changing the department of a flagged contact or a contact with a portal login now need the Support module (and the Clients module) at level 3 ALWAYS, not only while an approval is pending, in the contact forms, bulk edits, CSV import and "move contact to another department"; level 2 still edits name, phone, title, notes and location and adds UNFLAGGED contacts. (2) The level-3 user who asks for a client approval is SHOWN the recipient list (name, e-mail, flags, when the contact was last changed) in the ask dialog and confirms it; the list is written to the audit row. (3) A client approval is refused when the answering portal login or e-mail matches an ACTIVE agent account below level 3, on both the portal and the guest link. (4) Closing a ticket withdraws its pending client approvals (one audit row each; every close path in the agent pages, the kanban and the guest close withdraws at once; a ticket closed by the API, the portal, cron, an automation or chat is swept the next time a gate check or an answer runs, so its approval is never answerable in between), an approval whose ticket is closed cannot be answered, and reopening the ticket does not bring them back. (5) Setting a contact's portal access to "No Access" in the edit form revokes the portal sign-in (API tokens stay as documented). (6) Code before database: a deploy that runs "Update App" before "Update Database" no longer refuses every client approval; answers use the old strict rule until 2.6.247 is applied. Backups and tooling: `deploy/lib/common.sh` `rivetit_publish` creates its file with `ln -T`, so a directory or a symlink to a directory raced in at the destination can no longer make root write inside another directory; the dump filter's overflow-identifier check no longer drops every name that starts with a digit; the Comet webhook's known-sender memory is a small bounded store (chat_kv rows, at most 400, pruned after 8 days) read in constant time instead of a seven-day scan of the log table; the install-wide 'flood' rule is gone (a new Comet server is no longer refused because other buckets failed), each address bucket keeps its own brake, and a known address's own wrong secrets are counted (30 per 10 minutes). The MCP OAuth guess ceiling no longer deletes old rows to make room: when its 4000-row cap is full a bucket without rows is not counted in the database and only the per-minute counters apply. `backup.sh` records the exit hook's own failure message, exit 5 and 6 win over 3 and 4, `--result-file` and retention never follow a planted symlink, and passphrase sidecars are removed with their archive; the restore import also pins `character_set_collations`; the setup wizard reads the server version from `SELECT VERSION()`; `apply-web-routes.sh` accepts a constant-key `limit_req zone=itflow_token` (no route uses it yet). Approvals asked by a level-2 technician before 2.6.247 are not withdrawn by the update. Training devices: the asset picker no longer names another department's device; reissue, set-mode and the fleet list return no owner or asset name to a role without Assets access. Tests: a database test run (RIVETIT_TEST_DB or DSC_SOCK set) now refuses to start unless RIVETIT_KEYFILE names a scratch key file outside /etc/rivetit (the key store otherwise falls back to the host's LIVE key file); `launch_gate.sh` also asks for it. Backup exit codes 4, 5 and 6 and the check timeout are described in docs/RECOVERY_RUNBOOK.md. IT-RT21: `install-trusted-tooling.sh --units-only` no longer aborts (rc 1, before the daemon-reload) when `offsite.conf` names rclone without `OFFSITE_RCLONE_CONFIG` or a relative local directory (a false trailing `[[ ]] &&` inside a command substitution under `set -e`; no other such pattern is left in `deploy/` or `scripts/`), one unit's failure no longer skips the others, `update.sh` repairs the units with the NEW installer in the same run that refreshes the tooling copy, the rclone token file's whole DIRECTORY is writable in the sandbox, an off-site path the parser or systemd cannot take is reported instead of silently skipped, `apply-web-routes.sh --dry-run` no longer resets the mode of `/var/lib/rivetit`, and a contact's vet is stamped only if the stored address is still the one the save wrote; the Gmail match also folds a quoted local part. Releases older than IT-RT18 have no sandboxed units at all. The rclone config's directory must be at least two components deep and not a system directory (a drop-in for `/rc.conf` or `/etc/rclone.conf` would have opened the whole filesystem or `/etc`); a quote, backslash or `..` in an off-site path is refused like a space. IT-RT19: the backup and drill systemd units (sandboxed in IT-RT18) now list root's staging directory and create /var/lib/rivetit themselves (StateDirectory), so timer-run backups no longer die at mktemp; existing installs must re-render the units (`install-trusted-tooling.sh --repoint-units` adds a drop-in with the staging path and StateDirectory to units rendered by IT-RT18) and run `systemctl daemon-reload`; install.sh now widens uploads/ and backups/ and creates index.php as the web user, and writes a drop-in for a local off-site directory; hex-key checks are locale-independent; the drill shreds from a neutral directory. IT-RT20: the units now own only /var/lib/rivetit/stage (StateDirectory=rivetit/stage, 0711), because IT-RT19's StateDirectory=rivetit reset the shared /var/lib/rivetit to 0700 and chowned it to root on every run (hosts that rendered IT-RT19 units must run `systemctl daemon-reload` after the update; `update.sh` now re-renders the unit drop-ins itself via `install-trusted-tooling.sh --units-only`, including a `-`-prefixed off-site local directory and the rclone config file); install.sh runs its permission passes as the web user from `/`. No migration in this round; the DST UTC-column migration stays held. Reverse of the stricter contact rule: none needed (grant level 3).
- **Client approvals are bound to their recipient; kiosk batches; Redis-down documentation (IT-RT16).** A client approval now records WHO it was addressed to (the recipient contact and e-mail, DB 2.6.247) and who asked. When the approval is answered, in the client portal and through the e-mailed guest link alike (one shared rule), the answering identity must be that recipient, must not be the person who asked, and the recipient contact's e-mail and flags must not have changed since the ask; otherwise the answer is refused, an audit row is written and the approval stays pending. Approvals asked before the update carry no recipient: they are answered under the strictest existing rule (the round-15 approve-time rule), which for an approval asked below level 3 means the e-mailed link no longer works and a level-3 user must ask again (see the upgrade note above); that rule never covered the guest link, so it had no such check before this update. A database error while checking refuses the answer. Asking a CLIENT approval now needs the Support module at level 3 (internal approvals are unchanged; level 2 technicians can no longer request customer sign-off, and the 'Department' choice is hidden for them). While a client approval is pending, level 2 (the lower of the Support and Clients modules) still cannot edit the e-mail or flags of department contacts, add a flagged contact, or change a contact's portal login. Each mailed recipient gets their own link; the shared approval link no longer opens a bound approval, and moving a ticket or contact rotates the per-recipient links too. The portal answer also requires the session's department to be the task's department. Renaming a task that has a client approval is refused (web and API). Restoring an archived contact is refused at level 2 while a client approval is pending. Notification and approval mails no longer double-encode apostrophes and ampersands. A department-scoped Training kiosk administrator: a refused bulk enrolment now writes nothing and revokes nothing (no orphan pending code, no 're-enrolled' revoke), a device of another department on an in-scope asset can not be replaced and is not named in the enrolment refusals (IT-RT17: nor in the asset picker, which still showed its label and id in 2.6.247 as first released; the bulk enrolment is now one transaction, so a failure after the checks, such as an asset archived meanwhile, rolls the whole batch back instead of leaving the earlier items as orphan codes; the same asset twice in one batch is refused), and the device list hides asset name, serial and owner name from a role without Assets access. Documentation: `docs/REDIS.md` now states what the MCP OAuth, portal SSO, Comet and build-host surfaces really have while Redis is down (the build host has no database ceiling; a distributed caller can spend the row budgets), the 7-day dismissal of the Redis notice, and decision 15 lists every password-verify endpoint and the constant-key edge limit it needs; decision 16 records the deferred and accepted launch items (DST guard window, kiosk name search, one-word names in log rows). The DST UTC-column migration is still held. Also in IT-RT16: `api/v1/tasks.php` PATCH refuses to rename a task with a client approval below Service Desk level 3 (403). The portal password reset sends at most 3 mails per account per 15 minutes counted in the database, whatever the sources and whether Redis answers. Comet: an exact address that delivered a correct secret in the last 7 days is a known sender and is still answered when a neighbour in its /64 spent the bucket; unknown addresses are refused first when many failures are logged. OIDC sign-in: a bucket holding 600 live pending requests gets a 429; above 5000 live rows the heaviest buckets' oldest rows are trimmed first; expired pending rows are pruned after 15 minutes. The Redis-down notice's 7-day silence now runs from the dismissal (it also silences a NEW outage inside those 7 days; the notice is de-duplicated install-wide, not per web host). The crash-intake ceilings count a time window instead of the newest 20000 log rows. MCP OAuth guess ceiling: 20 per address bucket and client id, 60 per bucket for made-up ids. Backups and restore tools: `backup.sh --result-file=` and `--no-retention`; `restore_admin_zip.sh` reads the safety archive path from a root-only file and never scans `backups/`; retention can no longer stop a run; the dump filter refuses a statement that exceeds the name cap; the restore import session pins more settings (`div_precision_increment`, `lc_time_names`, `default_week_format`, `group_concat_max_len`, `collation_connection`); the in-app dump is written in UTC with a `SET TIME_ZONE` header; refused in-app zips are capped at half the retention count; `update.sh --accept-unverified-backup` goes on after exit 3, 4 or 6 (never 5); `launch_gate.sh` accepts only real test files and `--fail-on-skip` alone runs the default set (it_rt10..16; IT-RT17: it_rt10..17, files marked `gate:helper` are not tests, and an empty or symlinked leftover in the default set refuses the gate).
- **Backup scripts and restore tools (IT-RT15).** FIXED: `deploy/backup.sh` ended its argument check in a false `[[ ]] && ...`, so under `set -e` every run without `--no-offsite` exited 1 before it dumped anything (it affected every install that runs the script from a timer without that flag, since the off-site feature was added); `deploy/harden.sh` had the same pattern at its end and exited 1 on every real run. `backup.sh` now exits 5 when its dump check refuses the dump and 6 when the check did not complete; `restore.sh` and `restore_admin_zip.sh` warn and continue when their safety backup ends with exit 3, 4, 5 or 6 (a hard failure still aborts; `--strict-safety-backup` restores the old abort), and in `--admin-user` mode the generated passphrase is saved before that verdict. `update.sh` still stops. The `<archive>.unrestorable` marker is created in the root-only staging directory and published atomically (a planted symlink is replaced, not followed); retention keeps the newest archive without a marker. The restore import session and the scratch test server are pinned to `time_zone='+00:00'` (the setup wizard's PHP import is not); DROP and LOCK TABLES names in a dump must be backtick-quoted. Off-site retention still prunes by age only.
- **Sign-off, approvals and sign-in: behaviour notes (IT-RT15).** While a task has any pending client approval (or its ticket is gated by one), a user with the Support or Clients module below level 3 can no longer change the ticket's contact or department (edit form, contact picker, bulk edits, "move contact to another department", project moves), edit the flags, e-mail or portal login of ANY contact of that department, or ask a new client approval; level 3 is unaffected, and the refusal says why. A client-portal approval is refused (and the approval stays pending) when the approving contact's e-mail or portal login belongs to an active agent account and that agent is the person who asked for the approval, or the person who asked has the Support module below level 3; a level-3 requester can still route it to a colleague. "Ask again" at level 2 stays limited to internal approvals. `oidc/authorize.php` no longer refuses every sign-in when many requests are pending install-wide: once more than 5000 unconsumed pending requests exist, the oldest are deleted (down to about 4500) instead of refusing the new sign-in. The Comet webhook now counts wrong secrets in the database whether or not Redis answers, per address bucket (a whole IPv6 /64). The MCP OAuth token endpoint counts only failed CLIENT authentication (`invalid_client`) towards its address ceiling: an expired or replayed grant from a legitimate client no longer locks that address out. `deploy/backup.sh` exits 0 again on a normal run (a false trailing test made every run without `--no-offsite` stop before the dump, fixed in the shell scripts under `deploy/` and `scripts/` as well); a refused dump check (exit 5) no longer aborts `restore.sh` or `restore_admin_zip.sh` (it warns loudly, keeps the zip marked `.unrestorable` and its passphrase) unless the operator asks for that, while `update.sh` still stops. Training devices (kiosks): clearing a device's sign-in pause, confirming Odoo links in bulk and enrolling devices by code are limited to the user's own departments (a device of another department answers "not found"); the install-wide controls (clear the system-wide pause, refresh PIN sources) need a user who is not limited to some departments; a department-limited user must pick a department for a device that is not in Assets. An automation rule's audit entry and its rendered text can no longer contain U+2028/U+2029/U+0085 line breaks from an e-mailed subject. `tests/support/launch_gate.sh` and `run_tests.sh` refuse an unknown flag (`--fail-on-skip` is accepted by the gate as a no-op), a missing file, an empty selection and a run in which no test ran, and the gate stops up front without a scratch database (`DSC_DB`, `DSC_SOCK`). Documented, not changed: the recognised-address relief can be delayed for up to 10 minutes by a co-located stranger who knows the owner's e-mail; one install-wide CPU bound on the token endpoints is not built (put an edge rate limit or an nginx `limit_req` zone with a constant key in front of every password or secret verify: `/oauth/token`, `/oidc/token`, `/api/v1/auth`, `/api/v1/portal_auth`, `/api/v1/oauth/token` and the sign-in POSTs; see decision 15); only an API allow-list entry naming one address gets its own throttle (see docs/FINDINGS-DECISIONS.md, decision 15).
- **Redis-down ceilings, dump filter and backups: more behaviour notes (IT-RT14).** Database ceilings behind the local counter: the OAuth and OIDC token endpoints now count failures from rows capped at 4,000 install-wide (25 per address bucket), `comet_webhook.php` blocks an address after 30 wrong secrets in 10 minutes (a correct secret from it is refused too), anonymous crash reports read the newest 20,000 log rows (IT-RT16: a time window instead; a daily anonymous ceiling of 2000 can starve anonymous crash reports for up to 24 hours, accepted) and signed-in callers are limited to 30 per 5 minutes, the MCP OAuth token endpoint refuses an address bucket after 20 failed client authentications in 10 minutes (IT-RT15: an invalid grant no longer counts; IT-RT16: now 20 per address bucket AND client id, 60 per bucket across made-up client ids, and the 4000-row cap removes the oldest rows instead of stopping), and `oidc/authorize.php` limits pending requests per address bucket and per client (IT-RT15: above 5,000 unconsumed live rows install-wide the OLDEST are deleted instead of refusing the new sign-in). `/api/v1/auth` no longer answers 429 merely because Redis is down; `/api/v1/portal_auth` still fails closed (refused with 429 while Redis is down). The Redis-down admin notice is de-duplicated in the database (1 hour; IT-RT15: 7 days after an administrator dismisses it). A password change by the owner keeps only the CURRENT recognised address of that session (30-day window); admin reset, session revoke and a change from an unrecognised address clear them all. Dump filter: the kind of CREATE is read from the statement head only; `CONVERT_TZ` views read by a trigger, routine or event are refused; the zone `SYSTEM` and non-UTC `SET TIME_ZONE` are refused; the application's own schema may be named in views only. `backup.sh` exits 5 on a refused dump (`update.sh` stops), such zips get a `<zip>.unrestorable` marker and do not count toward retention.
- **Approvals, portal logins and Redis-down ceilings: behaviour notes (IT-RT14).** "Ask again" on a pending approval addressed to a CLIENT (a contact's sign-off) now needs the Support module at level 3; a level-2 technician can still re-ask an internal approval, or add a request when none is pending, and the old request is replaced in one database transaction so two simultaneous re-asks can no longer leave a task with no approval at all. Creating a portal login for a contact, or changing an existing login's e-mail address or sign-in method, now needs the Clients module at level 3 (level 2 still edits the name and the contact's own fields; the typed portal password already needed level 3). The owner changing their own password from the agent web or a department portal now keeps ONLY the recognised address the change is made from (the other recognised addresses are forgotten and re-learned at the next sign-in; before, only the API path kept any). With Redis down, the Comet webhook gets a database-backed ceiling (the endpoint build host keeps its local counter and a fail-closed failure counter only; see docs/REDIS.md), and the token endpoints count a failed credential in the database even when their local counter slice is full. IPv6 clients are throttled and locked out per /64: a hostile neighbour in the same /64 can make web or token sign-in wait for everyone in it, and an allow-listed API client is throttled per exact address (see docs/API.md and docs/FINDINGS-DECISIONS.md, decision 15).
- **Backup and restore checks (IT-RT13).** The dump filter now accepts `CONVERT_TZ()` inside views when both zone arguments are plain string literals (the shipped reporting views use it); triggers, routines and table expressions still refuse it (IT-RT14: whether a statement is a view is now decided from the head of the `CREATE ... VIEW` statement only, so a trigger or routine can no longer pass as a view, and a trigger or routine that reads from a `CONVERT_TZ()` view is refused too). The environment functions (`DATABASE()`, `USER()`, ...) are refused everywhere a body is checked: in views, triggers, routines and `CREATE TABLE` expressions (a dump written by RivetIT contains none). The setup wizard also refuses an archive that declares more than 6 GB, more than 20,000 entries or more than 64 times its own size (plus 64 MB), or that does not fit twice on the temp disk, and it unpacks only the entries a restore reads (`db.sql`, `uploads.zip`, `version.txt`, the manifest). The pre-update backup now aborts the update when its dump would be refused at restore time, the backup cron raises an error notification, and the download carries `X-Backup-Restorable: no`. The browser-restore directory cap is 200,000 and every staged file is charged 4 KB; a squatted reservation directory no longer blocks a restore (the free-space floor still applies). The main cron's built-in auto-backup now reports a dump the restore tools would refuse as an error (it used to log "Auto-backup saved"), like `cron/backup_cron.php` (IT-RT14). IT-RT14 closed the earlier gaps: `deploy/update.sh` stops when `backup.sh` exits 5 (a refused dump), and "Update Database" no longer reuses a zip marked `.unrestorable`. See docs/RECOVERY_RUNBOOK.md for what the checks do and do not prove.
- **Redis down or off: the local counter is now a small burst brake that fails open (IT-RT13).** With Redis unavailable the sign-in, token, portal-reset and crash-intake surfaces count in a small per-source file (32 counters per source, about 130 KB in all; a source owns its slice of 128, and two sources share one only by a 1-in-128 hash collision, which can only make counting more lenient, never refuse anybody). When it cannot count (its slice is full, a lock times out, the disk fails) it answers "allowed" and the database-counted ceilings decide: failed sign-in rows per account, the token endpoints' failure rows, one portal reset mail per account per 2 minutes (new, read from the reset token stamp) and 200 anonymous crash reports per 10 minutes (new, read from the application log). Nothing is refused because a table is full any more. Administrators get one notification per hour when Redis is on but unreachable. Not everything keeps working: the employee-API sign-in (`/api/v1/portal_auth`) is refused with 429 while Redis is down (it fails closed on purpose; IT-RT14 changed `/api/v1/auth`, the mobile staff sign-in, to use the local counter and the database gate, so it keeps working), and MCP OAuth, portal SSO, the endpoint build host and the Comet webhook are not covered by this per-source file (their limits are Redis-only or a separate local counter; see the IT-RT14 note for the database-backed ceilings added this round). The owner changing their own password from an address that is already recognised keeps only that address (IT-RT14; an administrator reset, a disable or a session revoke clears all of them). See docs/REDIS.md.
- **Sign-in budgets: the numbers (IT-RT13).** Web password sign-in: 30 attempts per address bucket and 10 per (account, address) every 5 minutes; per ACCOUNT 60 failed web passwords (counted from the web sign-in rows only; the mobile API has its own budget below) and 10 failed second-factor codes (counted across web and mobile) per 5 minutes, an address that has signed in to the account before is exempt from the password budget but keeps its own 10-code ceiling. Mobile API sign-in: 5 per (account, address), 25 per address bucket (100 when some account has signed in from it) and 25 per account per 5 minutes. The web and mobile password budgets are counted separately (so that the mobile endpoint cannot be used to tell whether an account exists), so an attacker spread over many unrecognised addresses can make 60 failed web passwords plus 25 failed mobile-API passwords per account per 5 minutes, 85 in all, as before.
- **Linking and approvals: behaviour notes (IT-RT9).** Company-wide tickets (no department) can only be linked into company-wide projects (never into a department's project, not even by an administrator); a department's project accepts only tickets of its own department, and a ticket that already sits in another project is not pulled out of it. Moving a ticket to another department now drops its project link, asset, location, vendor and additional assets that belong to the old department. Technical and billing approval e-mails (each carrying a sign-in-free approve link) go to the department's flagged technical or billing contacts that have a valid e-mail address; the department's primary contacts get them only when no flagged contact can be reached. With no outgoing mail configured (no SMTP host and no mail provider), a department approval is accepted only on a ticket task, only while the client portal is switched on, and only for a contact whose portal login is active and not archived; a billing approval additionally needs a contact the portal lets open the ticket (a primary or technical contact, or the ticket's own contact).
- **Sign-in lockout and budgets: behaviour notes (IT-RT9 to IT-RT11).** The web sign-in page now blocks one address (an IPv4 address or an exact IPv6 address) after 15 failed attempts in 10 minutes, and a whole IPv6 /64 only after 60; a GET of the sign-in page is never blocked, and an address that has signed in to an account before is let through to that account's own limits. Be aware that the shared per-address bucket (30 password steps per 5 minutes, keyed on the IPv4 address or the whole IPv6 /64) still applies to names nobody has signed in to from that address before: on a shared /64 or behind one office address, a noisy host can make its neighbours' sign-ins to unrecognised accounts wait up to 5 minutes. The mobile agent file endpoint (`agent_linux_file`) now counts its 60 requests a minute per address bucket (a whole IPv6 /64), so a fleet that shares one /64 shares one budget; requests over the limit get `429` with a `Retry-After` header. Web and API (mobile app) sign-in failures are counted separately. This replaces the older "10 attempts per account and 30 per address every 5 minutes" description under Redis guards below. When Redis is down the limits use a local file-based fallback; it is a degraded mode and its limits are approximate. Around a daylight-saving change the log clock that these windows use is an hour off for up to an hour; long-running processes now re-read the zone offset once a minute.
- **Approvals, ticket moves and logs: behaviour notes (IT-RT10, IT-RT11).** An internal approval on a project-only task is refused (its link pointed at a page with no approve action). With no outgoing mail, a department approval is accepted only when somebody can really answer it in the portal: an active login of a department that is not archived, with the portal switched on. Moving a ticket to another department gives the ticket's guest link and EVERY client approval link (pending and answered ones) new keys, so the e-mailed links stop working; nothing is re-sent, and the new department answers pending approvals in its portal. Changing only the ticket's contact re-keys the guest link and the approvals addressed to "any" contact only (technical and billing approval links went to other people and keep working). A moved ticket's watchers are removed. With the Support module at level 3, a pending approval that nobody in the new department can answer is withdrawn (deleted, one audit entry each) and the agent is told: "can answer" means a contact with an active portal login (for a technical or billing approval a flagged contact, or a primary contact when none is flagged; for an "any" approval the ticket's own contact, or a primary or technical contact, who sees every ticket of the department in the portal). A move to "no department" never withdraws anything, at any level. At level 2 pending approvals are never withdrawn: they stay pending (re-keyed, even if nobody there can answer them, and then they block their task until a level-3 user deletes them or asks again), and the agent is told and an audit entry says so. Every department move writes one short `ticket_history` row (counts of approvals re-keyed, withdrawn and kept, watchers removed, internal approvals stuck, and the agent), and a contact change inside the same department writes a history row too (from the edit form and from the contact picker). The ticket page shows these rows in its history card; the audit log carries the same facts. Moving a project to another department re-keys the client approval links of its project-only tasks in the same way (nothing is re-sent); a mover with the Support module at level 3 withdraws a pending approval nobody in the new department can answer, also when the project goes to "no department", while a level-2 mover leaves pending ones pending. The page shown for an answered approval link no longer shows the ticket's subject and details. The audit log now stores names with an apostrophe or a quote as typed (no backslash): only escaped quotes are undone, and only when every quote in the text is escaped. Text with a bare quote, and typed backslash sequences such as `\n`, are stored exactly as typed. `cron/mail_queue.php` now sends when only an SMTP host is set (it used to need a provider as well, although the rest of the application counted a host as mail on). On such an install (host set, provider empty) mail that has been waiting unsent for more than 48 hours is CANCELLED, not delivered months late: this is a permanent 48-hour expiry applied on every cron run for host-only installs (it is not a one-off at the update), so after a cron or server outage of more than 48 hours the queued mail that never got a send attempt is cancelled instead of sent; an install with a mail provider is not affected. Administration > Mail now shows a host-only install as Standard SMTP (saving the form unchanged keeps mail on).
- **Sign-in recognition table (DB 2.6.246, IT-RT11/IT-RT12).** "This account has signed in from this address before" is now kept in the table `login_recognition` (account, address bucket, last seen) for 30 days, written at every successful sign-in and read with one indexed lookup, independent of Redis; the old way scanned up to 3,000,000 log rows per anonymous request. The update creates the table and fills it once from the last 30 days of successful sign-ins in the activity log (an address that was recognised only through Redis, with no successful sign-in row in that log, is not carried over: it is forgotten at the update and re-learned at the next successful sign-in); the log is read in chunks by primary key (about 20,000 rows at a time) and each chunk holds short shared locks on the log rows it reads (writes to the log are not blocked for the duration), but expect the step to take a little longer on installs with a very large log. Every cron run (every 5 minutes) deletes recognition rows older than 31 days and those of deleted accounts. The 31 days are fixed: the table is functional data for the 30-day recognition window, not a log, so it ignores the log-retention setting (an install that keeps logs for 7 days still keeps each account's address buckets (an IPv4 address or an IPv6 /64), user id and last-seen time, for up to 31 days; deleting the account removes them). Disabled or archived accounts keep their rows until 31 days after their last sign-in. The prune (and the log-retention deletes of the automation tables) is wrapped so that a database that has not reached 2.6.246 yet, or a failed update, no longer stops the cron run: it skips the prune silently (a missing table is not an error) and carries on with the later work, including the inline auto-backup. Which actions keep or clear recognised addresses: the owner changing their own password from an address that is already recognised keeps ONLY that address (the others are forgotten and re-learned); an administrator reset, a disable, "sign out everywhere" and an MFA or passkey change clear them. The back-fill skips log rows whose address cannot be parsed (it used to abort the update on MySQL in strict mode) and jumps over gaps in the log id range.
- **Restore import hardened by construction (IT-RT5).** Every connection of `restore.sh`, `restore_admin_zip.sh` and the restore drill now starts from a pinned session (utf8mb4, a plain `sql_mode`, a per-statement time limit), so a target with `NO_BACKSLASH_ESCAPES`/`ANSI_QUOTES` or a multi-byte client character set can no longer change how a dump is read (such targets are no longer refused). The dump checker accepts only the statement shapes `mariadb-dump` and the in-app backup write (no MySQL-only `/*!50717`/`/*!80000` comments, `DELIMITER` only with a space and `;` `;;` `$$`, no trigger/routine body touching a saved `@OLD_*` variable, `BEGIN`/`END` by position only, `INSERT ... VALUES` of literals only), the restore account must not hold server-wide privileges (`RIVETIT_RESTORE_ALLOW_PRIVILEGED=1` overrides), the dump is checked before the pre-restore safety backup is written, and as root the temporary test server runs as the `rivetit-restore` account through `setpriv` (no `--user`, so the live server's PAM helper folder is left alone). The in-app backup writes the trigger/routine delimiter on its own line, routines before views and BIT columns as bit literals. `install.sh --keyfile` no longer reads a file out of a folder the web user owns, and `scripts/rename_legacy_uploads.php` refuses to run as root.
- **Calendar subscription links are now secret (IT-DS-88).** The feed token used to be derived from the user id and the installation id, which is not secret, so anyone could compute any user's link. Each user now has a random token created when they first open the Calendar page, and a "Regenerate calendar link" button replaces it. **Every existing subscription URL stops working after this update: open Calendar > Calendar Sync and paste the new link into Outlook/Apple/Google once.**
- **Comet Backup: TLS certificate verification is a setting (IT-DS-136).** New installs verify the Comet server's certificate. An install that already had Comet configured keeps verification off until an administrator ticks "Verify the Comet server's TLS certificate" (Admin > Integrations > Comet; optional CA bundle path for a private CA). Until then the settings page shows a warning and the cron log gets a warning on every run.
- **TOTP replay protection is stored in the database (IT-DS-150)** (table `totp_replay_steps`), not in the temp directory.
- **New admin screen Admin > Ticketing > Mail domain routing (IT-DS-27)** lists which department + domain pairs the email parser may file mail into automatically (public mail providers refused, audit-logged). The older JSON setting is copied across by the update.
- **Odoo employee links are unique per integration (IT-DS-33).** The update removes duplicate links (oldest kept, each removal logged under Odoo in the application log) and then adds a UNIQUE key.

- **Old guessable upload names: one-time rename tool (IT-DATA-1).** Files uploaded before 2026-11 are named md5(content) plus two characters, and `uploads/tickets/` and `uploads/clients/` are served statically, so someone who holds a file's exact bytes can compute its URL. New uploads are random. Run `sudo -u www-data php scripts/rename_legacy_uploads.php` (a dry run that lists everything; it refuses to run as root) and then `sudo -u www-data php scripts/rename_legacy_uploads.php --apply` once, after a backup. It renames attachments, client files, asset/contact/location/rack photos and ticket-note images, rewrites the links in ticket text, and lists every file it skipped and why. **Old URLs of renamed files stop working.** Also run `sudo -u www-data php scripts/guard_upload_folders.php` once, as the web user (it refuses to run as root, and never writes through a symlink), and after restoring uploads from a backup: it puts a blank `index.php` in every uploads folder so a web server with directory listing on shows nothing.

- **Ticket statuses: "Counts as closed" toggle (Administration > Ticket Statuses > edit/add).** Tick it on a status such as *Unresolved* (finished without a resolution) and a ticket in that status leaves the open lists and every open count (tiles, sidebar, dashboards) exactly like a Closed ticket, silently: no e-mail to the client, no "closed" entry, no rating request. It works from the list pill, the ticket page, the reply form, the Kanban board and the API; the Reopen button reopens such a ticket. Tickets already in a status are stamped closed (or reopened) when you change its setting. The status list shows an Open/Closed column. **Database 2.6.234 to 2.6.235** (one new column on `ticket_statuses`, off for every status until ticked).

- **Fix: ticket e-mails showed backslashes.** The "ticket created" e-mail (and the new-ticket notice, the scheduled-work and cancelled-work notices and others) read `\"Fw: ...\"` and `[\"https://...\"]View ticket`, with a broken logo: the body was escaped for SQL by the caller and the mail queue already binds parameters, so every quote got a backslash. Callers no longer pre-escape, and the template engine also undoes SQL escaping on values it is given (names, subjects with apostrophes or quotes).
- **Better "ticket created" e-mail for tickets that arrive by e-mail:** it now quotes the first 500 characters of what the person sent (it was an empty grey box), and an empty quote box is no longer sent at all.

## [26.10.86] - 2026-11-13

Database 2.6.233 to 2.6.234 (repairs ticket times the mobile API stamped in the future). Requires RivetCore 1.0.0-rc.60.

- **Ticket list calmer.** Only the status is a pill now; the ticket number is a plain chip, category and priority are a coloured dot and a word, the assignee is initials in the agent's colour and a name (quick-change dropdowns still work and update in place), the grey box around the filter bar is gone, and CSAT and Tags yield below 1500px so the table fits a laptop without sideways scrolling. Changing a status from the list now updates the pill colour immediately.

- **Database 2.6.233 to 2.6.234: repair ticket times stamped in the future by the API.** Tickets and replies created from the mobile app before this release were stored in the database server's time zone, so they read "in 5 hours". The update shifts only values that are provably wrong (a created, updated, first-response or reply time later than now; due dates are never touched) back into the company zone, and does nothing on a server whose zone already matches the company's. Idempotent. Rows stamped in the past by the same bug (a ticket made more than the zone offset ago) are not changed.

- **Credentials: live one-time codes (TOTP).** "Show code" (a click, not a hover) shows the code with a countdown ring to the next change (green, amber under 10 seconds, red under 5), a copy button and a hide button; the next code is fetched by itself when the ring runs out, the countdown comes from the server's clock, and a code hides itself after two minutes or when the tab was hidden for 30 seconds. Works on the credentials list, the credential dialog, asset, contact and department pages.
- **Credentials list is tighter:** the description is one line (full text on hover) so rows are two lines tall instead of five, the name column has a fixed comfortable width, and the Linked column yields below 1440px so the table fits.

- **Ticket reply/note editors no longer leave dead white space.** The reply, internal note and ticket-details editors had a 130px minimum (the edit-note and bulk reply/resolve editors 300px), so a one-line note sat above a hundred pixels of nothing; the minimum is now about three lines and the editor grows as you type.

- **Tickets: "Filtered by" chips only show filters you chose**, not the ones a saved default view applies (those are already shown on the pills). Active filter pills are marked quietly (ink outline and count) instead of in the accent colour; "Reset to my default" is just "Reset"; pagination links no longer underline at rest.
- **Fix: tickets created from the mobile app read "in 5 hours".** The API connection stamped times in the database server's zone instead of the company zone; `POST /api/v1/tickets` (and replies) now use the company time zone like the web app. Tickets already created that way keep their stored time.

- **Tickets filter bar tidied.** Search leads, the main filter pills share one height on one wrapping row, and the occasional filters (tags, date field, where, due, project) sit behind "More filters" with a count. What is narrowing the list shows as removable chips ("Filtered by Status: New, Open x, Due: Overdue x ... Clear all"); removing one no longer lets a saved default view quietly come back.
- **Default-view banner is one line** ("Your default view X is applied. Show all open tickets") instead of a wall of text; the filters it applies are the chips under the bar.

## [26.10.85] - 2026-11-12

Requires RivetCore 1.0.0-rc.60 (CSS/JS and agent fixes; its migration 0049, the "managed by another RMM" installer column, is not used by RivetIT yet and is applied by the database step that adopts the feature).

- **No underline on hover, anywhere.** One last rule in the shared design CSS overrides Tabler's hover underline and every per-page copy of it (asset names, interface links, report, training and webhook links, kanban task titles).
- **Assets list: no sliver above the sticky table header.** Collapsed borders painted the sticky header about a pixel low, so scrolled rows showed through above it.
- **RMM Assets: advanced filters.** Search, integration, status, department (including "none assigned"), last seen (within an hour to 30 days, or not seen for 7 or 30+ days), operating system, manufacturer and model, remote agent, asset record and rows per page; health checks (needs reboot, patches pending, maintenance mode, disk, CPU or memory 85% or more); removable filter chips, sortable columns, paging, status pills, disk-usage bars and reboot/patch badges, tiles for reboot and patches.
- **Fix: "N of N could not be assigned" on RMM Assets.** Assigning a department (single or bulk) failed with "No integration configured" when no default RMM integration was set; it needs none. The dialog now also says why a bulk assignment failed.
- **Hypervisor host page redesigned** (Proxmox/Hyper-V): at-a-glance tiles, a clear banner when the collector reports a problem or the host is stale, aligned cluster/storage/VM cards with usage bars, the VM filter in the card header. A Proxmox host with `ceph-common` but no Ceph cluster no longer shows "ceph: /usr/bin/ceph exited with status 1" (server drops it from reports of older agents; new agents do not send it).
- **API: `POST /api/v1/tickets` accepts `asset_id`** (must belong to `client_id`).
- **Alerts:** the Critical + error open tile is highlighted only when both its filters are active. **Asset edit modal:** the Details grid shows only while its tab is active.
- **Tickets: a ticket in a Resolved or Closed status is no longer counted or listed as unresolved.** The open/closed split also looks at the status name, so tickets moved to Resolved by the API, the Kanban board or an older version leave the Unresolved tile, the Open count and the open list.
- **Ticket status pills** use a light tint of the status colour with a darker shade for the text (deep tint, light text in dark mode), so neon, near-black and pastel status colours stay readable.
- **Empty ticket lists say why.** The empty state names the applied filters (including a saved default view) and offers "Show all open tickets", "Include closed" or "Clear filters".
- **Fix: beta log noise and missing compliance tables.** `includes/rmm_bootstrap.php` only reads the compliance retention floors when the compliance tables exist (every check-in on a database without Core migration 0046 logged "compliance retention floors unavailable" every few minutes). New DB step 2.6.234 re-runs RivetCore's migrations (idempotent), so a database whose step 2.6.199 ran against an older Core now gets 0045 to 0048.
- **PHPMailer's `get_oauth_token.php` is no longer public.** It is PHPMailer's interactive refresh-token helper; nothing in the app calls it. It is removed from the shipped plugin and from the `/plugins/` PHP allow-list in `deploy/templates/rivetit-locations.conf`. The live nginx snippets (`rivetit-locations.conf`, `itflow-locations.conf`) still carry the old allow-list until the web-routes apply procedure is run (docs/WEB_ROUTES.md); with the file gone the old rule only produces a 404.

## [26.10.84] - 2026-11-06

- **Production branch renamed.** The production release channel now follows the git branch `production` (it was `main`). New installs and the setup script use it. A server already on the Production channel needs one step after this release: `git fetch origin && git branch -m main production && git branch -u origin/production production`. Servers on Beta are not affected.
- **Settings.** Tiles for Compliance framework, Security and trust, and Reporting / Power BI on the settings hub.
- **Telemetry page removed.** RivetIT sends nothing anywhere; the Settings > Telemetry page and its installation-ID display are gone (the ID is still used internally to sign calendar-feed links).
- **Funding.** `.github/FUNDING.yml` (GitHub Sponsors).

## [26.10.83] - 2026-11-04

Release candidate 2 on top of 26.10.81: issue #29 leftovers, #31/#33 lifecycle follow-ups, #36 Teams/Slack buttons, #30 risk score display, plus test, accessibility and API-doc work. **Database 2.6.231 to 2.6.233** (2 additive, idempotent steps; take a database dump first, then Administration > Update > Update Database).

**Reversed decisions:** in `docs/FINDINGS-DECISIONS.md`, item 11 (company-wide vendors stay Financial-only) is superseded by item 13, and item 12's "no UI moves a person to another department" row is superseded by item 14 (Move department).

### Added
- **Move department** (issue #29 leftovers): People row menu. Moves a person to another active department (needs Departments at Modify and access to both). Their devices and licence seats in the old department are unassigned by default (a box keeps them), the location is kept only if the new department can use it, the primary, technical and billing flags are cleared, the person is removed as a watcher of the old department's tickets and the pending approval links of those tickets (and the technical/billing links of the old department) are re-keyed, the move is audited, and `employee.transferred` is raised through the existing lifecycle detection when Employee workflows auto-start is on. Web only, no API equivalent.
- Users export has an **Include archived users** box; archived agents are then listed with the status Archived.
- **HR requests from the employee portal** (issue #31): managers and department administrators can ask HR to start an onboarding, offboarding or role-change workflow (portal menu *HR requests*, off until Administration > Settings > Employee portal > "Allow HR requests from the portal" is ticked, DB 2.6.232). The request waits for an HR agent (*Service desk > HR requests*, also `GET/POST /api/v1/hr_requests`); nothing starts and no record changes until it is approved, and rejecting or withdrawing starts nothing. Department scoped (a manager can name only their reports), audited, in-app notification to eligible HR agents. Approving picks the template and starts the run through the normal workflow code.
- **Okta workflow actions** (issue #31): create a user (staged, no password, no activation email), suspend a user and clear their sessions (never delete), and add a user to groups, as workflow tasks. **Off by default** (Administration > Employee Workflow Templates > Okta actions; domain, encrypted API token and the "Allow workflows to change Okta" switch, DB 2.6.233). Department check, idempotent, token never in messages, logs or audit. Tested against a mock only; not verified against a real Okta org.
- **Legacy ticket rules in the Event rules tab** (issue #33): every older ticket rule is listed read-only with its state; a rule that has an event-rule equivalent has **Convert to event rule** (a switched-off copy, the legacy rule keeps running) and then **Switch over** (copy on, legacy off, one confirmed step). Rules with no equivalent stay as they are, with the reason.
- Workflow approval tasks reach approvers in Slack / Teams through the existing chat layer (`ChatNotifier::approvalRequested`); covered by a new end-to-end test. No new chat code.
- **Teams ticket buttons via a relay (issue #36).** A Microsoft Teams webhook destination with an **interactive-action token** (Edit webhook > Generate) posts **Acknowledge** and **Assign to me** (`Action.Submit`) next to **Open ticket**. A relay flow you own forwards each click to `/teams_interactive.php`, authenticated with that per-destination token (constant-time compare, never in the card), a 5 minute timestamp and single use; the clicker is matched to exactly one active agent by email with the same role and department rights as Slack. No migration. Loopback-tested only, never a real Teams tenant. See docs/SLACK_TEAMS_SETUP.md.
- **Service catalog risk score is visible (issue #30).** The admin-set risk score shows as a banded **Risk n (Low / Medium / High)** badge in the admin catalog list, the agent Request Something tiles, the ticket's Request details block, and the agent and portal approval inboxes. No migration.
- **One-click catalog request in chat (issue #36).** With "actions from chat" on, catalog results from the Slack and Teams virtual agent show a **Request this** / **Request** button that raises the request for the linked user (same rules as `request <id>`: required questions go to the portal, approval items wait for approval). Tested with signed Slack simulators and a mocked Teams connector only.

### Changed
- **Company-wide vendors** (reverses the earlier decision that they stay Financial-only): a role with Tickets, assets & docs can list and open them (Read) and add, edit, archive and restore them (Modify). The **account number**, Delete and the vendor CSV stay Financial-only; without Financial the account number is hidden from the list, search, details and forms and is never changed by that role's edits.
- **Deleting an RMM check policy** now asks the RMM to remove the checks it already pushed to agents. If any cannot be removed the policy is kept, those deployments are marked `remove_failed`, and **Delete anyway** (which writes the device names and check ids left on agents to the audit log) is offered.
- The Waiting on Employee dashboard tile also counts open tickets in any status flagged "waiting on someone else" (pauses the SLA clock), not only the two names.
- Mobile API: a catalog `table` answer now accepts JSON `null` for an empty cell (it was a 422). `docs/MOBILE_API.md` documents answering table questions with an example and the limits, and the new `/hr_requests` endpoint.

### Fixed
- Users CSV listed Department Portal logins; it is now agents only (what the Users list shows).
- Bulk department email mailed the contacts of an archived department when it was selected.
- Licence seat links: a forged asset or person id from another department was linked on add or edit; only the licence's own department can be linked now.
- Departments date range: a custom range with only a From (or only a To) date showed `... - Dec 31, 2099` (or 1970) after the page reloaded; it now reads `From Jan 15, 2026` / `Up to ...`.
- `deploy/restore.sh` refused a backup whose inner manifest is encrypted although it already requires `--passphrase-file`; it now decrypts the manifest with that file.

### Tests, accessibility and API docs
- API: `api/v1/openapi.yaml` now documents the endpoint agent's `agent_changes`, `agent_logs`, `agent_transfer`, `agent_software` and `agent_linux_file`, the local build host protocol `/build_host/{action}`, and the RivetPanel device API (`panel_enroll`, `panel_me`, `panel_categories`, `panel_tickets`, `panel_ticket_chat`), with the new `panelAuth` and `buildHostAuth` security schemes.
- `scripts/check_openapi_drift.sh` forces `LC_ALL=C` so `comm` sees byte-sorted input (it reported false drift for hyphenated resource names under a UTF-8 locale); it now exits 0.
- Accessibility: portal and announcement pages no longer skip heading levels; the amber "not verified" badge, amber device status text on portal cards on Chat settings, outline buttons in dark mode and urgent portal announcements in dark mode now meet WCAG AA contrast.
- Tests: the browser suites take their scratch database from `RIVETIT_TEST_DB_NAME` / `RIVETIT_TEST_DB_USER`; the portal seed wipes safely on an install that already holds demo data; `tests/reporting_views.php` sets a UTC company first and can load time zone tables into a private throwaway MariaDB without Docker; `tests/a11y_new_pages.js` is a repeatable accessibility probe; `tests/browser/lib` (the CDP driver and harness the browser suite needs) is tracked again. Status of every top-level test is in `docs/TEST_STATUS.md`.

### Notes
- New tests: `tests/i29_leftovers.php`, `tests/browser/i29_leftovers_seed.php`, `tests/browser/i29_leftovers_smoke.mjs`. Findings status tables are final in `docs/user-guide/tools/app-findings.md` and `docs/FINDINGS-STATUS.md`; decisions 13 and 14 in `docs/FINDINGS-DECISIONS.md` supersede 11 and 12.
- Database: 2.6.232 (`hr_workflow_requests`, `settings.config_portal_hr_requests`) and 2.6.233 (`settings.config_lifecycle_okta_*`). Everything new is off by default.

## [26.10.82] - 2026-11-03

- **Every-page UI pass.** Fixes and one user-facing improvement per area: collapsible Ticket Views rail, "Their other tickets" on the ticket page, similar-ticket hints in New Ticket, hidden-tab validation that opens the offending tab (about 95 dialogs), Health column on Departments and expiry chips on domains/certificates/software, project health chips, quote status pipeline, answer-first headlines on 12 reports, a device-status band on the asset page, training overdue banner and compliance matrix, admin jump bars on long settings pages (one shared look), grouped Ticket settings, status badges for SSO/mail/identity, retry-all on the job queue, and a 24-hour health banner on webhook deliveries.
- **Command palette.** Ctrl/Cmd+K jumps to any page or record (RivetCore rc.58).
- **Portal.** "How can we help?" box suggests knowledge-base articles and catalog requests before a ticket is raised; clearer no-access banner, ticket-detail summary, status tabs; tables stack as cards on phones.
- **Fixes.** Table badges and buttons no longer break mid-word, mailbox and credentials tables fit at 1366 wide, readable amber text, org chart Location column, panel_deploy 500 without a department.
- Requires RivetCore 1.0.0-rc.58 (CSS/JS only; no migration).

## [26.10.81] - 2026-11-02

Integration release of the issue #30-#36, #43, #52 / #55 work, #37 (docs) and #29 (docs and tests). **Database 2.6.211 to 2.6.231** (21 additive, idempotent steps; take a database dump first, then Administration > Update > Update Database, or `php scripts/update_cli.php --update_db`). Nothing risky is switched on by this release; several parts are verified against local mocks only and are marked UNVERIFIED LIVE.

- **Service catalog, issue #30: categories, computed risk and routing, parallel approvals, delegation and timeouts, repeating tables, catalog report** (database **2.6.211** and **2.6.212**). Everything is additive and off by default; existing catalog items behave exactly as before.
  - **Category tiles.** New **Categories** list on Administration > Service Catalog (name, description, icon, order); pick one per item. **Request Something** (agent and portal) shows a row of category tiles with request counts above the item tiles and filters when one is clicked. Items without a category are listed under **Other**.
  - **Computed risk score and risk-based routing.** An item's score is now a base plus **risk rules** (an answer equals / is one of / is answered / is at least / is at most a value: plus or minus points, kept between 0 and 100). The computed score and its breakdown are stored on the request and shown on the ticket page; it decides the auto-approve test and which **approval steps** apply (every step has a **risk band**, default 0 to 100), so a high-risk request can need an extra approver.
  - **Parallel approval steps.** Tick **Parallel** on a step to decide at the same time as the step above it; the next stage starts when every parallel step is satisfied. One rejection ends the request; one person in two parallel steps decides once.
  - **Out of office, reminders, escalation, timeouts.** Agents can hand their approvals to a colleague for a period (Approvals page). Each item can set a reminder interval, an escalation time (the active administrators are added and can decide the stage) and a timeout (the request is rejected and its ticket closed), in hours (0 = off). The new worker `cron/catalog_approvals.php` (required from `cron/cron.php`) does the work and stays **off** until an administrator ticks **Approval worker** on the Service Catalog admin page (`settings.config_catalog_approval_cron`).
  - **Repeating table questions and multi-condition show/hide.** A new **Table** question type (columns `Heading|text|number|date`, up to 8 columns and 25 rows, every cell validated on the server, shown as a table on the ticket and approval pages) and up to three conditions per question combined with all/any.
  - **Report.** Reports > **Service Catalog Requests**: request volume, approved / rejected / waiting, rejection rate and approval turnaround per item, category and day, department scoped, CSV export, saveable and schedulable.
  - **API.** `GET /api/v1/service_catalog.php` now also returns `categories`, each item's `category_id`, a table question's `columns` and compound `show_if` rules; `POST` is unchanged for existing clients and now runs through `ServiceCatalogService::createRequest()`, the entry point for chat integrations (issue #36). An older mobile app does not know the `table` question type.
  **Deploy notes:** take a database dump first, then run the database update. Two additive, idempotent steps (2.6.210 -> 2.6.211 -> 2.6.212). Reminders, escalation and timeouts only run after the Approval worker is switched on.

- **Employee lifecycle automation (issue #31)**
  - Role-change and department-transfer workflow templates, with `employee.role_changed` and `employee.transferred` events and start rules.
  - The Microsoft and Google directory syncs now raise hire / departure / role-change / transfer events (only when "Start workflows automatically" is on).
  - Onboarding form (questions asked when a workflow starts, usable as `{{var.name}}`) and conditional tasks (department, job title, employee type, form answer); the dry run shows what is left out.
  - Delayed tasks ("archive the record 30 days after the end date"): scheduled status, run now / skip, released by `cron/workflow_cron.php`.
  - New actions: assign / collect devices, archive the record, Microsoft 365 licences, mailbox automatic reply, Odoo create / archive (off by default, own setting), identity-system connectors (stubs).
  - Bulk start for many people (email list / CSV, and from the People import); built-in presets and starter templates.
  - Database 2.6.213 and 2.6.214.
  - Unverified on real systems: Entra licence / mailbox actions, Odoo actions, identity connectors, directory-sync events (see docs/EMPLOYEE-LIFECYCLE-WORKFLOWS.md).

- Employee portal (issue #32): announcements (new Settings > Portal announcements page; all departments or one; schedule, expiry, pin, plain text) shown at the top of the employee home and in a new notification feed with an unread badge.
- Help articles (popular this month, new and updated) on the employee home; portal article reads are counted.
- My devices shows a card per device with OS, last seen, warranty and restart-needed.
- Employee API: `/api/v1/portal_auth`, `portal_home`, `portal_devices`, `portal_checklist`, `portal_announcements`, `portal_notifications` with their own hashed tokens (not usable on the staff API). Not yet verified against a live install.
- The employee home no longer shows the stat tiles (department administrators keep the original page). Two new home sections, `announcements` and `kb`, are added to existing installs that had chosen their sections.
- Database 2.6.215-2.6.218 (new tables `portal_announcements`, `kb_article_views`, `portal_api_tokens`, `portal_feed_state`; settings column default).

- **Automation engine, issue #33: more triggers, more actions, an API and a retryable run log** (database **2.6.219 - 2.6.222**). Nothing risky is switched on by this change.
  - **New events for event rules:** `employee.created`, `employee.disabled` (needs Employee workflows auto-start, and only raised while a rule or webhook names them), `employee.offboarded` (an offboarding workflow completed), `asset.assigned` (every assignment path), and, raised by cron only for events something listens to and once each, `asset.offline`, `asset.online`, `certificate.expiring` (at the configured number of days, then 7, 1, 0), `credential.rotation_due` (never carries the username, password, OTP seed, note or URL) and `schedule.hourly|daily|weekly|monthly` clock ticks (conditions on `hour`, `weekday`, `day_of_month` make "every Monday at 8").
  - **Conditions beyond payload keys:** rules can now test `department`, `location_name`, `asset_type`, `asset_status`, `user_group`, `user_role`, `job_title`, `employment_status` and more; they are looked up from the ids in the event before matching (never overwriting what the event carries) and also fill `{placeholders}`.
  - **New rule actions:** **Run an RMM script** (OFF until *Allow rules to run RMM scripts* is switched on; the job is created as a named technician through the RMM module, so permissions, platform checks and second-person approval apply; the script and parameters are fixed in the rule), **Entra: disable the person's account** and **Entra: add the person to groups** (the workflow actions, reused: write switch OFF by default, department check, never deletes), **Send a chat message** (calls a pluggable `ChatNotifier`; no Slack/Teams sender ships here, issue #36 plugs in) and **Create an Odoo user** (switched OFF and no Odoo write connection ships: contract and tests only; production Odoo is never written).
  - **Run log:** each try of the job queue shows as **try N of 3** (and **gave up**); a failed run keeps its event so an administrator can **Run again** from the History drawer or the Run log tab (refused when it already succeeded on a retry, so nothing is done twice; audited).
  - **Legacy ticket rules:** Automation > Ticket rules lists which of them have an event-rule equivalent (asset online/offline + notify) and imports a **switched-off** copy on request; the old rules are untouched and keep running. The rest are listed with the reason they stay a separate engine.
  - **API:** `GET/POST /automation_rules`, `GET/PUT/PATCH/DELETE /automation_rules/{id}`, `GET /automation_rules/runs[/{id}]`, `POST /automation_rules/retry/{run_id}`, `GET /automation_rules/meta` (administrators, user token only; documented in `openapi.yaml` and `docs/API.md`).
  - **Not proven live:** running a script on a real device, the Entra actions against a real tenant, chat delivery and anything in Odoo; see `docs/AUTOMATION.md`, "What is not proven live".
  **Deploy notes:** take a database dump first, then run the database update. Four additive, idempotent steps: `automation_rules` (five new `action_type` values, `source_legacy_id` unique), `automation_rule_runs` (`context_json`, `attempt`, `trigger_source`, `retry_of_run_id`), new table `automation_emit_marks`, and three `settings.config_automation_*` columns (both risky-action switches default 0).

- **Reporting and dashboards, completed (issue #34; database 2.6.223 and 2.6.224).** Everything below is additive; existing reports, saved views and schedules behave as before. Nothing is switched on by this change.
  - **PDF reports.** Every catalogued report now has **Download PDF** in its toolbar (`?export=pdf`) next to Export CSV and Print. The PDF is made on the server with the TCPDF already bundled in `plugins/TCPDF` (no browser, no extra program) from the same tables as the CSV, so the three always agree; it states the date range and the filters used. A new schedule delivery, **PDF attached to the email**, sends the PDF as a real attachment: the mail queue can now carry attachments (`email_queue_attachments`, removed as soon as the message is sent or its queue row is deleted).
  - **Quarterly schedules.** A new **Quarterly** frequency (due again 3 months after the last send) for every schedule type, including the original headline summaries.
  - **Reports hub headline row.** Open Tickets, Mean Resolution Time (30 days), SLA Compliance (30 days), Tickets This Month and User Satisfaction (30 days, when CSAT is on), then Unassigned and Opened Today. All respect the viewer's department restriction.
  - **Universal report filters.** Service Desk and SLA, Tickets, Tickets: Day by Day, Time by Technician, Technician Performance and Customer Satisfaction (and the new SLA and backlog reports) now filter by **department, location, technician, category, priority, status and asset**. The **Filters** button in the report toolbar opens the panel; the filters are saved in saved views, replayed by schedules and shown on printed and PDF output. Values are validated against fixed lists or whole numbers, and combine with (never widen) a user's department restriction.
  - **New reports.** **SLA Breach and Aging** (response and resolution breaches in a date range, compliance, breaches by priority, technician and department, how long open tickets have been overdue, the breached tickets), **Ticket Backlog** (open tickets by age, status, priority, technician and department, a weekly backlog trend, the oldest open tickets) and **Asset Lifecycle and Warranty** (warranty expired or expiring, device age, replacement candidates, by type and department). Each is in the hub, the side menu, saved views, schedules, CSV and PDF.
  - **Recipient groups and per-group views.** On Scheduled Reports, create **recipient groups** (for example Executives, Service desk) and let one schedule send a different **saved view** to each group. Addresses must be active agents or administrator-approved recipients, checked when the group is saved and again each time cron sends. A failing group is named in the schedule's status without resending the groups that succeeded.
  - **Tests.** Six new test files under `tests/i34_*`: migrations (fresh vs upgraded `SHOW CREATE TABLE`), filters and PDF, report queries on fixture data, the existing report helpers with filters on, the scheduler with recorders, and a real SMTP hand-off to a throwaway local listener proving the PDF arrives byte for byte.
  **Deploy notes:** take a database dump first, then run the database update. Two additive, idempotent steps: 2.6.223 (`email_queue_attachments`) and 2.6.224 (`report_recipient_groups`, `report_schedule_targets`). No new settings, cron entries or permissions. Verify on the live mail setup that one PDF schedule arrives with its attachment (a real mailbox is the only thing the tests could not reach).

- **Entra ID / Intune sync, scheduled and incremental (issue #35, DB 2.6.225 to 2.6.226)**
  Everything new is off by default and read-only towards Microsoft. Mock-tested only (`tests/mock/graph_mock.php`); **UNVERIFIED LIVE**, see the live checklist in `docs/ENTRA_INTUNE_SETUP.md`.
  - **Scheduled Entra directory sync** from cron (opt-in, every 1 h to daily) beside the Intune device sync.
  - **Incremental sync with Graph delta queries.** The first run saves a delta token; later runs read only changed users; users deleted in Entra are archived like disabled ones; an invalid token (410) falls back to a full read by itself. New `microsoft_directory_users` link table (Entra user id to contact): a renamed mailbox now updates its contact instead of creating a second one.
  - **Previews (dry run)** for the directory sync, Intune device sync, groups, licenses and Intune details: the real counts, inside a rolled-back transaction, logged separately and ignored by the sync watch.
  - **Entra groups and members**, **license SKUs** (purchased/consumed, who holds what) and **Intune compliance policy states and detected apps** per device (shown on the asset page).
  - **Client-secret expiry**: date field plus an optional lookup in Entra; alerts at 30 days, 7 days and on expiry (event `integration.secret_expiring`).
  - **Stalled / failing sync watch** now covers the scheduled directory sync and the new syncs; **Admin > Update > Checks** and **Server status** show the secret expiry and sync health.
  - **Entra / Intune sync status page** (`/admin/entra_status.php`): per sync last run, counts, classified error, next due, run and preview buttons; license, group and Intune-detail summaries.
  - Test Connection now probes groups and licenses when they are switched on. New migrations: 2.6.225 (columns on `microsoft_integrations`, sync logs, `microsoft_directory_users`), 2.6.226 (`entra_sync_log`, `entra_groups`, `entra_group_members`, `entra_licenses`, `entra_user_licenses`, `intune_device_compliance`, `intune_device_apps`, `asset_intune_links.details_synced_at`).

- Slack and Microsoft Teams chat (issue #36), all off by default: Slack Events API (two-way ticket threads, direct messages and mentions to the virtual agent), `/ticket` slash command, ticket modal and message shortcut, status / priority / reply and approve / deny actions, explicit identity links with an optional email fallback, KB and service-catalog virtual agent, `ChatActions` / `ChatNotifier` services for other modules, Slack app manifest and Teams app package generators (Administration > Settings > Chat), and a Teams Bot Framework endpoint with JWT validation. Database 2.6.227 to 2.6.229. Proven against local mocks only; Teams and all Slack parts are unverified live (docs/CHAT_LIVE_VERIFICATION.md).

- **Quality module: the integration with the separate quality management system (issues #52 and #55; database 2.6.230 and 2.6.231).** Everything is **off** until an administrator turns it on. RivetIT does not become a QMS: it shows each person their own items from the QMS, sends it changes, and signs people in to it.
  - **Administration > Quality** (new): the module switch (also under Settings > Modules), the QMS address (https only, checked against SSRF when saved and before every call, connection pinned to the vetted address, no redirects), client id and secret (sealed, write-only), **Test connection**, two signing secrets (shown once), the departments and the features that are enabled, timeouts and sync intervals, **Sync health** (ok / degraded / failing, with reasons), **Run sync now**, **Queue full resync**, the outbound and inbound event lists with **Replay** for dead-lettered events, and the **integration error log** (no secrets or personal data; the same correlation id the QMS logs).
  - **Department portal:** a **Quality** tab with My tasks, Corrective actions, Documents, Training, Notifications and History, plus a **Department view** for managers (overview, corrective actions, overdue tasks, training compliance, pending acknowledgments). Items are read live for the signed-in person and shown with the time they were read; when the QMS cannot be reached the page says so with a reference and shows nothing rather than stale data. Acknowledging a document or answering a corrective action asks for the password again unless the sign-in is fresh. **Kiosk:** counts, required training and document acknowledgment with the PIN; corrective actions never appear on a shared screen.
  - **QMS client with a per-user context:** OAuth 2.0 client credentials; every request for a person's items also carries a 60 second signed context (ES256, the SSO provider's key) naming that person, their department and role; the client refuses a person's request without one, and the QMS must authorize per person. Bounded retries with backoff, timeouts, a 1 MiB response cap and correlation ids.
  - **Events:** signed (HMAC-SHA256, 5 minute window), versioned, deterministic ids. RivetIT queues `lms.assignment.*`, `lms.completion.*`, `employee.updated`, `employee.deactivated` and `department.updated` (identifiers only, only for the enabled departments) with retry, dead letter, replay, a daily reconciliation window and a manual full resync. New inbound endpoint `POST /api/v1/integrations/qms/events` (scope `quality:events`, also signed, replay-protected) stores the QMS's own ids for people and departments (never matched by name) and lets the QMS ask for a resync.
  - **Single sign-on (#55):** the Quality module switch and the department list now gate the OpenID Connect provider (`module_disabled`, `department_not_enabled`); the portal "Open Quality system" button and the administrator menu entry follow. The seed row of `oidc_provider_settings` is now in `db.sql` (a fresh install could not switch the provider on).
  - **Docs and tests:** `docs/QUALITY_CONTRACT.md` is the exact contract the QMS must implement; `docs/integrations/qms-configuration.md` and `qms-troubleshooting.md` are new; OpenAPI and `docs/API.md` list the new endpoint. `tests/quality_module.php` (mock QMS in `tests/support/mock_qms.php`) and `tests/quality_ssrf.php`.
  **Deploy notes:** take a database dump first, then Update Database. Two additive, idempotent steps (2.6.229 -> 2.6.230 -> 2.6.231): `settings.config_module_enable_quality` (0), `quality_settings`, `quality_features`, `quality_departments`, `quality_error_log`, `quality_outbox`, `quality_inbound_events`, `quality_sync_state`, `quality_id_map`. Nothing is switched on. New cron entry `cron/quality_worker.php` (every 5 minutes, written by `deploy/install.sh`; exits at once while the module is off); on an existing server add it to the cron file or re-run the installer's cron step. Not verified against the real QMS (Datum): see the go-live checklist in `docs/integrations/qms-configuration.md`.

- **Training kiosk: pick tablets, one Web Clip profile per iPad (issue #43)**
  - Fleet links > **Per-device URLs and profiles** now lists the department's tablets with a usable serial. Tick the ones you want, then download a **CSV** (device name, serial, type, start URL) or a **ZIP with one `.mobileconfig` Web Clip per iPad** (its own serial in the URL, Full Screen, not removable, kiosk icon embedded, stable PayloadUUIDs per device). Limit 300 tablets per ZIP; foreign-department, archived, non-device and unusable-serial assets are ignored. Needs the Training kiosk permission at level 3 plus Assets view, and the once-shown link token.
  - New API action `fleet_device_profiles` (Training kiosk admin API); each download is audited (`training.kiosk_fleet_profiles`).
  - No database change (the fleet-link schema is DB 2.6.151). Docs: `docs/training-kiosk-setup.md`. Tests: `tests/kiosk_fleet_links.php`.

Docs: added COMPETITOR_RESEARCH_FRESHSERVICE_JSM.md (Freshservice and Jira Service Management feature matrix, sourced 2026-11-01, prioritized gaps) and refreshed ROADMAP section 3.6 and open question 4. No code or database changes.

- **Security and permissions (issue #29)**
  - New installs now give the built-in Technician role Knowledge Base Modify access (browser installer and `setup_cli.php`). Reporting stays an explicit administrator grant. Existing installs are unchanged; no database change.
  - Re-verified the 22 security/permission items from the user-guide findings against current code; most were already fixed. `docs/user-guide/tools/app-findings.md` now carries a status table and `tests/security_findings_i29.php` pins the guards.

## [26.10.80] - 2026-11-01

- **Administration > Update:** the check for generated `vendor/composer` files that differ from the repository is now a **Note**, not a warning (those files are regenerated by `composer install`). The RMM data store tile shows the **short PostgreSQL version**; the full version string is on hover.
- **Project tasks, phase 1: priority, description, labels, colour, and a task detail pop-up** (database **2.6.207**). Every project task can now carry a **priority** (none, low, medium, high, urgent), a **description**, **labels** (global ones, or ones that belong to one project) and a **card colour**. The Kanban card shows the priority as a coloured left edge plus a badge with its name (never colour alone), the labels as chips, an icon when there is a description, an **Overdue** due date, a progress bar and the assignee, and is more compact so more cards fit on a phone. The board has a **Sort** (manual order or priority) and filters by **priority, label and assignee**; these only change what you see, never the saved order. Click a card title or the expand icon for the **task detail pop-up** with every field editable; New Task and Edit Task have the new fields too, and the project's task list shows the priority marker and label chips.
- **Task actions:** **Delete** (asks first; needs the same Service Desk level as before, removes the task's labels links), **Duplicate** (copies fields and labels, not completion) and **Move to another project** are in the detail pop-up, and a small **per-card menu** (Edit, Create ticket, Mark complete, Duplicate, Delete). The old Delete link in the task list now also applies the client-access check to project-only tasks (it only checked ticket tasks before).
- **Kanban drag fix.** The hamburger drag handle (which overlapped the ticket and edit icons on phones) is gone. Grab a card **anywhere** to drag it: with a mouse it drags at once; on a touch screen **press and hold for about a quarter of a second**, then drag, so a quick swipe still scrolls the board. Moving cards between lanes and the saved order work exactly as before.
- **API:** `GET/POST /tasks`, `GET/PATCH/PUT/DELETE /tasks/{id}` (new; scopes `api:tasks:read` / `write` / `delete`, role level 1 / 2 / 3, department scope), and `priority`, `priority_name`, `description`, `color`, `labels` on every task (including in `GET /projects/{id}`). Existing fields and clients are unchanged. See `docs/API.md` and `api/v1/openapi.yaml`.
  **Deploy notes:** take a database dump first, then Update Database (Administration > Update, or `php scripts/update_cli.php --update_db`). One additive, idempotent step (2.6.206 -> 2.6.207): `tasks.task_priority` (default 0), `tasks.task_description`, `tasks.task_color`, and the new `task_labels` / `task_label_links` tables. Nothing is back-filled. New code on a database that has not been updated yet keeps working (the new fields simply do not show).

- **Project tasks, phase 2: checklists, subtasks and comments** (database **2.6.208**). The task pop-up has a **Checklist** (add, tick, edit, delete, move up / down; the card shows `3/5`), **Subtasks** (add, tick to complete, make a regular task again; the card shows `2/3`; a subtask is a full task in the same project, one level deep, and shows in its parent's pop-up rather than as a card of its own) and **Comments** (add, edit your own, delete your own; administrators can delete any; shows author and time; the card shows a count). These save as you click, without leaving the pop-up. Deleting a task deletes its checklist and comments but **never its subtasks**: they stay in the project as ordinary tasks. Duplicate copies the checklist (unticked) and the subtasks. Moving a parent moves its subtasks; a subtask cannot be moved on its own.
- **Project tasks, phase 3: several assignees, files, reminders, repeating tasks** (database **2.6.209**). **Several people** can be on a task (the "Assigned To" person stays the primary, so older screens and apps keep working; the card shows avatars and the assignee filter matches anyone on the task; existing assignees are carried over). **Files** can be attached in the pop-up (scripts, web pages and installers are refused; downloads need the same department access as the task and are always sent as a download). A task can have a **reminder** (a date and time, or relative to the due date); the cron job (`cron/task_reminders.php`, run by the main cron) sends an in-app / push notification to everyone on the task once (administrators when nobody is assigned; no email). A task can **repeat** every N days / weeks / months / years: completing it (drag to Done, Mark complete, the pop-up, the API) creates the next occurrence once, with the due and start dates moved on (a task finished late gets a due date of today or later, month ends are clamped, not skipped), checklist unticked, same people, labels and reminder offset; comments and files are not copied.
- **API:** every task gains `parent_id`, `assignees`, `checklist`, `subtasks`, `comment_count`, `attachment_count`, `reminder_at`, `reminder_sent_at`, `repeat`; `parent_id`, `assignee_ids`, `reminder_at`, `repeat` are writable; new sub-resources `/tasks/{id}/checklist`, `/subtasks`, `/comments`, `/attachments`. Existing fields and clients are unchanged. See `docs/API.md` and `api/v1/openapi.yaml`.
  **Deploy notes (phases 2 and 3):** take a database dump first, then Update Database. Two additive, idempotent steps: 2.6.208 (`tasks.task_parent_id`, `task_checklist_items`, `task_comments`) and 2.6.209 (`tasks.task_reminder_at` / `task_reminder_sent_at` / `task_repeat_interval` / `task_repeat_unit` / `task_repeat_spawned_at`, `task_assignees` with a one-time back-fill from `tasks.task_assigned_to`, `task_attachments`). Attachments are stored in `uploads/task_attachments/` (created on first upload; the web server user must be able to write to `uploads/`; this folder is under `/uploads/`, so keep the nginx rule that stops scripts running there). New code on a database that has not been updated yet keeps working (the new panels and fields simply do not show).

- **RivetCore parity pass (Core 1.0.0-rc.55; database 2.6.210).** Everything RivetCore's edition prompts ask for that RivetIT did not have yet. Nothing is switched on by this change.
  - **Compliance frameworks (RivetCore #92 phase 4).** New page **Administration > Compliance framework**: select a built-in or custom framework, copy one, edit it (every save is a new version, a stale edit is refused, restore any older version), archive, delete (only a never-selected one), export and import (JSON, 64 KiB, hostile files change nothing), and record a restore test. Once a framework is selected its requirements (backup age, off-site copy, encryption, restore-test age, retention minimums, log presets) are checked on the Compliance status page and recorded in snapshots, its retention minimums are refused below in the RMM settings and raised in the audit-trail cleanup, and every change is audited. With no framework selected nothing differs from before.
  - **Backup facts.** Each backup run now records which stores it really contained, whether it was encrypted and how long its writer keeps sets (`backup_runs.run_stores`, `run_encrypted`, `run_retention_days`; filled by the in-app backup and by `deploy/backup.sh`). The compliance checks judge those facts and the backup file's header, not configuration. **The in-app backup now includes the RMM PostgreSQL store** (`rmm-postgres.dump`, through RivetCore's BackupHook, password through a 0600 PGPASSFILE only) when that store is in use; a dump that is expected and fails fails the whole run (no zip is written, the run is recorded as failed).
  - **Reporting / Power BI (RivetCore #91 phase 4).** New page **Administration > Reporting / Power BI** and RivetIT's own views `rpt_clients`, `rpt_sites`, `rpt_assets`, `rpt_tickets`, `rpt_alert_tickets`, `rpt_sla` (allow-listed columns, no free text, `client_id` on every row, frozen by a fixture). Create, rotate and drop a dedicated read-only database account (MariaDB/MySQL, and a PostgreSQL role when the RMM store is PostgreSQL) with a generated password shown once and an administrator login that is used once and never kept; test the connection as that account; copy Power Query for this install; computed warnings. Timestamps in the RivetIT views are converted to UTC from the company time zone by zone name (daylight saving time proven on MariaDB 10.11); on a server without time zone tables the views are created unconverted and the page says so.
  - **Security baseline.** `docs/security/EDITION_BASELINE.json` states honestly, per RivetCore control, what RivetIT enforces (3 enforced, 15 partial, 2 gap), checked by `scripts/edition-baseline-check.php` (new CI job `security baseline`). New **Security and trust** page, public at `/trust.php` and an administrator copy with per-control detail; it uses only RivetCore's approved wording and a test fails the build if it ever says "SOC 2 compliant" and the like. The staff password minimum can no longer be set or stored below RivetCore's floor of 12.
  - **RMM.** An asset that moves department (asset edit, inline edit) now takes its RMM device with it through `DeviceService::transfer()`: jobs, open alerts and the stored log/change history follow, and a PostgreSQL store that is down repeats the history move later. The device-type rule of `EndpointAssets::createForDevice` now applies RivetCore's pre-rc.29 OS rule when a caller sends no type (the Core conformance kit pins it).
  - **Tests.** Three stale conformance tests repaired (API keys became integration clients, https-only webhooks, the asset types RivetIT really has); new tests for backup facts (Core kit plus the edition rules), the in-app PostgreSQL backup, frameworks, reporting views/page/PostgreSQL role, the trust page and the baseline check.
  **Deploy notes:** take a database dump first, then run the database update (Administration > Update, or `php scripts/update_cli.php --update_db`). One additive, idempotent step (2.6.209 -> 2.6.210): three nullable columns on `backup_runs` and the six `rpt_` views. The reporting account is NOT created by the update. If the database server's time zone tables are not loaded (`mariadb-tzinfo-to-sql`), the RivetIT reporting views are created without UTC conversion; load them and press "Rebuild the RivetIT views".

## [26.10.79] RivetIT — Hotfix: restore the version file

- **Fixes the Administration > Update page showing only a partial page with no Update buttons after updating to 26.10.77 or 26.10.78.** Those two releases shipped `includes/app_version.php` empty (a release-script mistake), so `APP_VERSION` and `APP_RELEASES_URL` were undefined and the update page stopped rendering. The file is restored; no database change. **If a server is already on 26.10.77/78:** the Update page cannot offer the button, so run the app update from the command line (`php scripts/update_cli.php --update`, as the web user) or `git pull` the release branch, then Update Database as usual.

## [26.10.78] RivetIT — Open Quality for administrators: account-menu link, setting, return after sign-in

- **Administrators: Open Quality in the account menu** (database **2.6.206**). A new **Open Quality** item in the account menu next to Administration, and a switch on Administration > Single sign-on provider, **Let administrators open Quality** (default on; off hides the menu item and the preview tile and refuses administrator sign-ins, including tokens already issued). One additive column (`oidc_provider_settings.ops_allow_admins`, idempotent); new code on an un-updated database keeps working with administrators allowed. **Deploy notes:** dump, then Update Database.
- **Return to Quality after signing in.** A password, passkey or company sign-in that was started by Open Quality now goes straight back to Quality for an administrator (other agents go to their start page as before). Passkey and company sign-ins now record the sign-in time like the password login, so they no longer loop on the "sign in again" prompt.
- **Clearer "Confirm it is you" page:** shows who is signed in, explains what happens next, with a Cancel link.

## [26.10.77] RivetIT — Administrators can open Quality; API Keys page; ticket category SLA/billing switches

- **Administrators can open Quality as themselves.** An administrator signs in to the QMS (Datum) through the SSO provider as their own user, not as a department contact: ID token `sub` = `rivetit-admin:<user id>`, `rivetit_id` = `admin:<user id>`, plus a new `rivetit_role` = `administrator` claim (department people never carry it; `rivetit_role` is listed in discovery `claims_supported`). Allowed only while the provider is on and the login is a live agent on an administrator role (not disabled, archived, or stuck at the two-factor enrollment gate), re-checked at authorize, token exchange and userinfo. **Open Quality** now also shows in the department preview, and Administration > Single sign-on provider has an **Open Quality as administrator** button; admin sign-ins appear in the activity list as "Administrator #id". No DB change (an administrator is stored as the negative user id in the existing contact-id columns). Agent logins now record `agent_auth_time` / `agent_amr`; an administrator session without them is asked to sign in again once. The QMS must accept a sign-in with `rivetit_role=administrator` and no department.

- **BREAKING: the legacy API key header is removed.** `X-Api-Key` (and `?api_key=` / a body `api_key`) no longer authenticates anything. A request that sends it without a valid token gets `401` with a message pointing at `POST /api/v1/oauth/token`. **Anything that still sends `X-Api-Key` stops working at this update: switch it to a Client ID + secret first** (Administration > API Keys, open the key, **Create secret**, then `POST /api/v1/oauth/token` and `Authorization: Bearer <token>`). Keys that were converted at 2.6.204 (for example a client migrated from legacy key #27) keep their scopes, departments, IP list and expiry as ordinary API keys but **have no secret until an administrator creates one**; the page says "No secret yet". User session tokens (`api_tokens`, the mobile app) are unchanged. The `Deprecation` / `Sunset` / `X-Api-Key-Notice` headers, the removal-date switch and its banner, the "Old X-Api-Key header" badge, per-key header usage counters and first-use key conversion are gone; the retired per-file handlers behind `validate_api_key.php` now answer 401; signed KB media URLs naming a legacy key (`k<id>`) fail closed; the "API credentials expire" compliance check reads API keys only. `api_keys` and `integration_legacy_keys` are left in place untouched as rollback data (no migration).
- **Administration > API Keys redesigned** (no DB change). The unified machine-credential page is now called **API Keys** everywhere (side nav, settings search, headings, buttons, messages, `docs/API.md`, OpenAPI) and lives at `/admin/api_keys.php`; `/admin/integration_clients.php` redirects there and the old read-only "API Keys" pointer page is gone. Internal names (tables, classes, scope strings) are unchanged.
  - The list is one compact row per key (Name, Client ID with a Copy button, a short access summary such as "Read & write: 20 areas" or "Custom: Tickets (read, write), Assets (read) +4" with every area in the tooltip, Departments, Status, actions) with an expandable details row (dates, IP allow-list, areas with R / W / D marks, secrets, Create / Rotate secret). Replaces the wall of one badge per scope. A key without a live secret reads "No secret yet: create one so the other system can sign in".
  - Add and Edit are pop-ups with a compact grouped access table (Read only / Read & write presets) and a department checklist. Revoke, Delete and Revoke secret use an in-page confirmation instead of the browser `confirm()`.
  - **Delete a key** (new, admin-only, CSRF, audited without secrets): removes the key with its secrets, tokens, department rows and single sign-on settings. Revoke remains the keep-the-record option.
  - **One-time secret fix.** The new secret (Create key, Create secret, Rotate secret) now opens in a pop-up as soon as the page loads, scrolled to the top, with unmasked, selectable Client ID and secret fields and Copy buttons that work on plain HTTP too (Clipboard API with a select-and-copy fallback, "Copied" confirmation). Before, the secret was in the page but only as a card at the top of a very long (about 700 KB) page, with no Copy button, so it was easy to miss.
- **Ticket categories: "SLA exempt" and "Non-billable"** (database **2.6.205**, same column names as RivetMSP). Two new switches on each Ticket category (Administration > Categories): **SLA exempt** (tickets in it get no SLA policy or due dates, can never breach, and are left out of the Service Desk SLA report, the "SLA at risk" widget and SLA events; time worked is still logged) and **Non-billable** (new tickets in it are billable = 0; a ticket moved into it becomes non-billable unless a person explicitly set billable on that ticket). The list shows "No SLA" / "Non-billable" badges, changes are audit-logged, and one shared helper (`includes/ticket_category_rules.php`) runs on every creation and category-change path (agent UI incl. bulk and quick-categorize, API, catalog requests, email parser, client portal, recurring tickets and cron, RMM alert tickets, RivetPanel, automation rules). Moving into an exempt category clears the policy and records an SLA history event; moving out assigns the normal policy and starts the clock from that moment (no backdating). Nothing is back-filled: an admin-only "Apply to existing open tickets" button on the category form shows the count, asks for confirmation and is audit-logged. No existing category is changed.
  **Deploy notes:** take a database dump first, then run the database update (Administration > Update, or `php scripts/update_cli.php --update_db`). One additive, idempotent step (2.6.200 -> 2.6.205): `categories.category_sla_exempt`/`category_non_billable` and `tickets.ticket_counts_sla` (default 1) / `ticket_sla_started_at` / `ticket_billable_overridden`. All default to the old behaviour; nothing changes until an admin turns a switch on.

## [26.10.76] RivetIT — One machine-credential system: API keys are now integration clients

- **One machine-credential system: API keys are now integration clients** (DB **2.6.204**). Integration clients (Client ID + secret, 10 minute signed tokens, scopes, department limits, secret rotation) are the only machine authentication. Every legacy API key is converted automatically into an integration client with the equivalent permissions, department scope, IP allow-list, expiry and status; the same key string keeps working through the **deprecated `X-Api-Key` header**, which resolves to the migrated client and goes through the same scope, department, IP, expiry, rate-limit (one `int:<client id>` bucket) and audit rules. User-session Bearer tokens (`api_tokens`, the mobile app) are a different thing and are unchanged.
  - **New scopes for the general REST API:** `api:<resource>:read | write | delete` per resource (alerts, appointments, assets, clients, contacts, contracts, dashboard, kb, milestones, outtakes, projects, relationships, reports, search, tasks, ticket_attachments, ticket_categories, ticket_views, tickets, worksheets). Deny by default, no wildcard, no implication between them. A token (or migrated key) reaches a route only if it holds that route's scope; the old "integration tokens only on /lms, /employees, /departments" rule is now "only with the route's scope". Department scope (all / one / several / none) applies to the general API exactly as it did to legacy keys and fails closed. Legacy mapping: read key -> all `:read`; write key -> `:read` + `:write`; write + delete flag -> + `:delete`.
  - **Acting identity.** Machine clients no longer run as "the first administrator". They act as one fixed, disabled, role-less service user ("API integration service") that cannot sign in; role checks inside endpoints are decided by the client's scopes. **Behaviour change for existing keys:** an existing key can no longer do anything an administrator could do that its scopes do not cover; `/notifications` (it returned the first admin's inbox) and `/approvals`, `/endpoint_devices`, `/service_catalog`, `/workflow_tasks` (already refused to keys) and `/credentials`, `/me` answer 403 for every client; an unknown route is 403. `?api_key=` in the query string and `api_key` in the JSON body are no longer read (header only). `/lms`, `/employees`, `/departments` still need an access token.
  - **Deprecation of `X-Api-Key`.** Switch and optional removal date on Administration > Integration clients (default: accepted, no date). Every response carries `Deprecation: true` (+ `Sunset` when a date is set) and a notice; every use is audit-logged with the client id and counted (last used, count, last IP); migrated clients show a "uses the old X-Api-Key header" badge. Switched off or past the date, the header answers 401 with a message to use the Client ID and secret. To move an integration: open the migrated client, **Create secret**, switch it to `POST /api/v1/oauth/token`.
  - **Admin.** Administration > Integration clients is the single page (general-API scope table with Read only / Read & write presets, department multi-select, secrets and rotation, migrated clients). Administration > API Keys is now a read-only pointer to it (creating, revoking and deleting keys there is disabled; the old rows are kept for rollback).
  - `docs/API.md`, `api/v1/openapi.yaml` (OAuth2 client credentials primary, `X-Api-Key` marked deprecated) and `docs/integrations/qms-security.md` updated.
  **Deploy notes:** take a database dump first, then run the database update (Administration > Update > Update Database, or `php scripts/update_cli.php --update_db`) **straight after deploying the code**: until DB 2.6.204 is applied the old API keys cannot authenticate (fail closed). DB 2.6.204 widens `integration_clients.client_scopes` and `integration_tokens.token_scope` to text (additive), adds `integration_legacy_keys` (key <-> client link and X-Api-Key usage) and `integration_settings` (the deprecation switch), creates the service user, and converts every `api_keys` row (idempotent; `api_keys` is not changed or deleted). No secret is created for a migrated client. Afterwards: check Administration > Integration clients, give each integration that uses a key a secret, switch it to the token endpoint, then switch the old header off. Rollback: redeploy the previous code; `api_keys` is untouched.

## [26.10.75] RivetIT — QMS integration: LMS API and integration clients, directory API, RivetIT as a single sign-on provider, API keys limited to several departments

- **Directory API for the QMS** (issue #52, PR 2). New `GET /api/v1/employees`, `/employees/{id}`, `/departments` and `/departments/{id}` for integration clients holding the scope `directory:read` (until now reserved) (no `lms:*` scope grants it, and it grants nothing on `/lms`). Employees are contacts and departments are clients; each carries the Odoo id from the directory link (`odoo_employee_id` is the identity key), the department, employment status and an `active` flag, plus only name, work email and job title (no phone, PIN, address, photo or notes). Terminated and archived people, and archived or inactive departments, stay in the feed with `active: false` so the QMS can deprovision. Same department scope as the LMS routes (out of scope is a 404 or absent from a list; `manager_id`, `parent_id` and `head_employee_id` are null when they point outside it), cursor paging, `updated_since`, 600/min rate limit and rejected-token audit. Integration tokens are now accepted on `/lms`, `/employees` and `/departments` only. `updated_since` now rejects impossible dates (month 13, day 31 of February) on the LMS routes too, instead of rolling them over. No database change. `api/v1/openapi.yaml`, `docs/API.md`, `docs/integrations/qms-api-contract.md` and the new `qms-directory-sync.md` updated.
- **LMS API v1 and integration clients** (issue #52, PR 1). New **Administration > Integration clients** page: create a machine client for another system (the QMS), tick its scopes (`lms:read`, `lms:assign`, `lms:completions:read`, `lms:evidence:read`; deny by default, no wildcard), optional IP allow-list and expiry; the secret is shown once and stored only as a hash; rotate with an overlap window (at most two active secrets); revoke a secret or the whole client. `POST /api/v1/oauth/token` (client credentials) issues a 10 minute signed access token that is checked on every request (signature, issuer, audience, expiry, client, secret, IP, scope) and is accepted **only** on `/api/v1/lms/*` (every other route answers 403; it never acts as a user). New `/api/v1/lms/*`: published course catalog, assignments (create through the existing assignment engine so the training ledger stays valid; 201 new / 200 reused; `Idempotency-Key` replay for 24 hours), completions (never deleted; `completed`, `voided`, `superseded`; recertification date, score, certificate number) and evidence download. Cursor paging, `updated_since`, structured errors and `X-Correlation-Id`. `api/v1/openapi.yaml`, `docs/API.md`, `docs/integrations/qms-lms-sync.md` and `qms-api-contract.md` updated.
  **Department scope (least privilege).** Every integration client now has an explicit department scope, chosen on the create form (multi-select of non-archived departments, or the **All departments** choice; no default, one of the two is required) and editable later; changes are audited with the department ids and apply to tokens already issued at their next request. A restricted client sees only people, assignments, completions and evidence of its departments, and only courses linked to them (a live rule for the department or for everyone, a contact rule naming one of its people, or an assignment or completion of one of its people); a course with no link is visible to all-department clients only. Anything outside the scope answers exactly like an id that does not exist (the same 404, an empty list, or the same 422 `employee_not_found` / `course_not_found` on create), so existence never leaks. `IntegrationScope::allowedDepartmentIds()` is the reusable helper (null = all). The QMS SSO sign-in is per person and is not affected. **A client created before this column existed becomes restricted with no departments (sees nothing) until an administrator chooses its departments.**
  **Key rotation.** `settings.config_integration_signing_key` (sealed under its own context `integration_token_key`) is now in the rewrap registry, so a settings-key rotation re-wraps it and retiring the old key no longer invalidates integration tokens.
  **Deploy notes:** take a database dump, then run the database update (Administration > Update, or `php scripts/update_cli.php --update_db`); DB **2.6.201** adds `integration_clients` (with `client_all_departments`, default 0 = restricted), `integration_client_departments`, `integration_client_secrets`, `integration_tokens`, `api_idempotency`, `settings.config_integration_signing_key` (generated on first use), `training_assignments.tassign_external_system/_ref` (unique together when set) and `training_courses.course_external_code`. All additive and idempotent. Nothing changes until an administrator creates an integration client. (If another branch also takes 2.6.201, renumber one of the two blocks at merge.)

- **Single sign-on to the Quality system (Datum): RivetIT as an OpenID Connect provider** (issue #55, part of #52). New **Administration > Single sign-on provider** page and endpoints `/.well-known/openid-configuration`, `/oidc/jwks`, `/oidc/authorize`, `/oidc/token`, `/oidc/userinfo`. A person signed in to the department portal presses the new **Open Quality** tile and lands in Datum already signed in. Authorization code with PKCE (S256 only), `state` and `nonce` required, exact redirect URI match, confidential client only (an integration client with the new `sso` capability and registered redirect URIs), codes single use for 60 seconds (a replayed code revokes its tokens), ES256 ID tokens (5 minutes) with a `kid`, a key encrypted at rest and an admin rotation with a 15 minute overlap, opaque 5 minute access tokens, no refresh tokens. `sub` is the Odoo employee id when linked (otherwise `rivetit:<contact id>`) with `rivetit_id`; the display name only when asked and allowed; never email, phone or PIN. Refused with an audit row and a plain page when the provider is off, the contact is inactive, archived or terminated, is not a portal user, is on a kiosk or agent session, or signed in to the portal longer ago than the configured age (default 8 hours, then it asks to sign in again). `QualityAccessPolicy::allows()` is the single hook for the Quality module switch and department list (Phase 1). Rate limits on Redis plus database counters, uniform errors, `no-store`, frame and referrer headers, a sign-in audit list and a kill switch on the admin page. The `sso` capability is not an API scope: it is never issued in an API token and SSO tokens are refused under `/api/v1`. Docs: `docs/integrations/qms-sso.md` (flow, claims, key rotation, threat notes, the validation checklist Datum must implement), `qms-security.md`, `qms-api-contract.md`.
  **Deploy notes:** take a database dump, then run the database update (Administration > Update, or `php scripts/update_cli.php --update_db`); DB **2.6.202** adds the `oidc_provider_settings`, `oidc_client_config`, `oidc_signing_keys`, `oidc_pending`, `oidc_codes`, `oidc_tokens` and `oidc_events` tables (all additive and idempotent; nothing is switched on). Then add the two new nginx routes through the managed web-routes apply (`sudo deploy/apply-web-routes.sh --domain <domain>`; Administration > Server status shows them as missing until then).

- **API keys: multi-select department access.** A legacy API key can now be limited to one, several or all departments (new key form: "All departments" is the default, or tick the departments with search). The list page shows "All Departments", the department name or a short list with a count and the full list on hover. Existing keys are unchanged. A key with several departments stores `api_key_client_id = -1` (matches nothing, so any code that has not learned the list denies) plus rows in the new `api_key_clients` table (DB **2.6.203**, apply with **Update Database**). Every API consumer now honours the list: list and by-id endpoints, search, relationships, KB and KB media links, and all report endpoints. Search results and relationship neighbours are now also restricted for single-department keys (previously the key's department was not applied to the platform search or to record links in SQL).

## [26.10.74] RivetIT — Update page redesign with a hard-failure guard, RMM PostgreSQL credential hardening, the Test connection result is recorded

- **Update page** rebuilt as a status-first screen (version tiles, Checks panel, release channel, update history, progress and result banner). **Update App refuses to run** when the Checks report the server cannot update itself (no exec, git, repo, git-write or tree-write access) and says why.
- **RMM PostgreSQL**: peer authentication with no stored password, a "Remove stored password" action, password rotation with a re-test, credential change metadata (DB **2.6.200**), and tests that nothing sensitive reaches config, manifests, logs or pages.
- **Test connection** on an unchanged data store form now tests the saved connection, so the result is recorded; the card and the Update page no longer stay at "never tested".
- RivetCore pin moved through rc.52 (see the rc.49 entry below for the rc.46-rc.49 changes); org chart and My dashboard polish.
  **Deploy notes:** take a database dump, then run the database update (Administration > Update, or `php scripts/update_cli.php --update_db`); DB 2.6.199 and 2.6.200 apply in one run.

- **Org chart**: toggles sit beside the cards (24px, readable +/-), the root card is labelled with the organization, fit never zooms below 85%, text is crisp. **My dashboard**: calmer widget chips, a quiet "N available" toggle, readable group headings, a reset confirmation and a full-dashboard notice. No migration.

- **RivetCore 1.0.0-rc.49** (pin moved from rc.42). Navigation links (admin section jump lists, breadcrumbs, tabs, list groups) are no longer underlined. Also brings the security fixes and hardening of rc.46-rc.48, the security baseline, customizable compliance frameworks and the reporting views.
  **Deploy notes:** database **2.6.199** re-runs the Core migrations (idempotent) for 0046 (compliance framework profiles) and 0047 (reporting views): new tables and read-only views, nothing existing altered, no feature switched on. Run the database update (Administration > Update, or `php scripts/update_cli.php --update_db`). Take a database dump first.

## [26.10.73] RivetIT — RivetCore 1.0.0-rc.41: optional PostgreSQL data store for the RMM hot tables (beta feature)

**Deploy notes:** database 2.6.197 runs Core migrations 0042-0044 (idempotent) - adds `endpoint_agent_settings.data_store`/`data_store_phase`, a nullable `client_id`
on the log/change tables, and five new tables (`rmm_metric_rollup_state`, `rmm_pending_client_moves`, `rmm_hot_store_faults`, `rmm_data_store_connection`,
`rmm_store_migration`). Mirrored in db.sql. **MariaDB stays the default and nothing changes for an install that does not touch the new card** - no PostgreSQL
extension is required, no PostgreSQL connection is ever opened, until an administrator saves a tested connection and switches.

- **Administration > Endpoint agent > RMM data store.** The twelve hot RMM tables (metric history, check/log/change/software/patch/deployment/hypervisor
  history) can optionally live in PostgreSQL instead of MariaDB, for a large fleet with long retention. A new card: a connection form (password sealed, never
  echoed; retype required when host/port/role/database change), Test connection, Switch to PostgreSQL (requires an explicit "does not move data"
  acknowledgement) / Switch back, and a Migrate data / Resume / Abort / Roll back / Purge flow that runs as a detached background process, never inside the
  web request, with a live progress log.
- **Capacity panel.** The "Performance and capacity" panel now shows the active store's table sizes and a "consider PostgreSQL" recommendation once a fleet
  nears MariaDB's comfortable size; advice only, nothing switches by itself.
- **Backup and restore.** `deploy/backup.sh`/`restore.sh` learn the second database: when the data store is PostgreSQL, its dump travels inside the SAME
  encrypted archive as the control database (recorded in the manifest), and `rmm-store-verify.php` reconciles the two after a restore.
- **Known limitation, not yet usable in production:** the RivetCore package currently ships only its PHP classes, not the standalone CLI scripts
  (`rmm-postgres.php`, the migrate/verify/backup/restore scripts) that the "Migrate data" button and the PostgreSQL backup/restore steps call - a
  `rivet-core` packaging gap (`.gitattributes` excludes `scripts/*`), not a RivetIT bug. The connection/test/switch mechanism itself was verified end to end
  against a real PostgreSQL 16 server. Installing `php-pgsql` and PostgreSQL is a deliberate administrator choice (see `docs/rmm/POSTGRES.md` in
  `vendor/rivet/rivet-core`); neither is installed by this release.

## [26.10.72] RivetIT — the signing-page terms link is a setting, accent colors are always readable, a key-rotation gap closed, the leftover test failures fixed

**Deploy notes:** database **2.6.198** (it follows the RivetCore rc.41 step 2.6.197 already on beta) adds `settings.config_terms_url` (text, empty): run the database update (Administration > Update, or `php scripts/update_cli.php --update_db`). **The outtake and worksheet signing pages no longer link a fixed address.**
They show a terms link only once you set Administration > Settings > Tickets > "Terms & Conditions link"; an install that wants its previous link back enters it once. Until then the sentence "For full terms and conditions, please visit ..." is left out
and the checkbox reads "I have read and agree to the terms above". If you rotate encryption keys, run the rewrap again after updating (see "Key rotation" below).

- **Terms link.** The three signing pages (guest outtake, guest worksheet, in-app outtake) linked one company's terms address for every install. It is now an optional setting; only plain http(s) addresses are accepted, and an invalid value keeps the saved one and says so.
  (Saving ticket settings used to lose every field warning, because `flash_alert()` keeps one message; the warnings are now shown, which also fixes the Google review link one.)
- **Accent color.** The company accent was used raw as link color, as the primary-button fill (with white text) and as the focus border, so light accents (pure yellow, the amber and lime presets) and dark ones in the dark theme failed WCAG AA, and even the default
  blue's dark-theme focus outline was 2.6:1. Readable versions are now derived for those jobs only (`itflow_accent_aa()`), emitted from the agent shell and from the helper the portal and login use; the exact accent is still used for everything decorative,
  and an accent that is already fine produces no override. Measured in a browser on the agent shell and the portal, light and dark, for six accents: links 4.5:1, buttons 4.5:1, focus 3:1 on all 24 rows. Admin > Appearance now says what is adjusted.
- **Key rotation.** RivetCore's auto-install parameter values (`rmm_package_params.value_enc`) were not in the rewrap registry, so a rotation left them on the old key and retiring that key would have made them unreadable. The table is keyed by four columns,
  which the registry could not express; it can now (`ColumnSpec::$keyCols`, a multi-column path in `MysqliRewrapSource`). Existing single-key and two-integer paths are untouched. `tests/crypto_registry_scan.php` failed on exactly this column.
- **Shared UI assets.** `js/webhook_wizard.js` is Core 1.0.0-rc.38's (the guide fragment is rebuilt from an allow-list, security review L8); installed with Core's `install-ui-assets.php`, `check-ui-assets.php` passes for all 26 files.
- **Six failures the suite already had:** `agent_build_check.php` was missing from the cron catalog; three inline event handlers the CSP blocks (price quote status, dashboard year, "Clear it instead" on Auto install parameters) use the delegated
  `auto-submit-select` class and a new `data-form-set` hook; Font Awesome 6 names that rendered as empty boxes (`fa-circle-check`, `fa-xmark`, and the accessibility label table) now use the bundled FA 5 names; a dead native `confirm()` fallback is gone;
  two tests (`shared_item_fixes`, `rivet_time`) no longer depend on one exact SQL string or on the machine's php.ini.
- **Tests.** `tests/company_terms_url.php`, `tests/no_operator_branding.php`, `tests/crypto_multikey_source.php`; `tests/theme_accent_contrast.php` now asserts the AA guarantees for twelve accents.
- **Known, not changed.** The page Content-Security-Policy lists one company's domain in `img-src` on every install (four files; allow-listed in `tests/no_operator_branding_allowlist.txt`) - it should become a configurable list. Five `tests/crypto_rewrap.php`
  assertions (CLI subprocesses) and several DB-creating tests fail in a scratch environment without the right privileges; they fail identically before this release.

## [26.10.71] RivetIT — branding pull: one source for the product name, logo and accent fixes, a WCAG warning for the company accent

**Deploy notes:** no database change and no new setting. CSS and the portal header changed (cache-busted by file time); a browser refresh is enough.
**Visible change:** the department portal's menu now collapses to the menu button below 1200 px (it was 992 px), because the nav items and a wide company logo
squeezed the department name into an ellipsis between 992 and 1399 px.

- **Every visible product name comes from `APP_NAME`.** About 100 strings added after the rename were still the literal "RivetIT" (admin help text, mail alerts,
  Slack and chat messages, the OAuth consent page, the MCP tool descriptions, report e-mails). They now follow `APP_NAME` (and `RIVETIT_APP_NAME`); output is
  identical with the default name. Left literal on purpose: User-Agent tokens, the Odoo write-back wording, the standalone unit-tested alert-source label, migrations.
- **Upstream links.** The debug page no longer links to the upstream docs.itflow.org log guide (the GPL attribution to ITFlow stays on that page, the README and NOTICE).
- **Login.** The company logo sat in a box inside a box (the edition CSS added a white chip on top of the login page's own backing), so "no backing" never took effect;
  there is now only the page's own backing. A very long company name is clamped to three lines (full name as a tooltip) instead of pushing the sign-in card off a phone.
- **Department portal navbar.** A very long company name dropped the menu button onto a second row (navbar 56 px -> 88 px at 360 and 768 px). It now stays on the row,
  and from 1200 px the brand no longer shrinks (capped at 22 rem). The company-name text in the portal footer is now WCAG AA contrast (it measured 4.29:1 light, 3.85:1 dark).
- **Company logo.** The worksheet signing page showed a broken image (it printed the bare file name as the image address). The MFA enforcement page forced a 380 px
  width, so a square logo rendered 380 px tall and pushed the form off screen; the guest share page forced 80x40. Both are now size caps. The public certificate
  verification page now uses the uploaded favicon like every other page.
- **Appearance.** A company accent that is hard to read (white button text or links below WCAG AA, for example pure yellow or the amber and lime presets) now shows a
  notice on Admin > Appearance. Warning only; nothing is blocked or rewritten.
- **Tests.** `tests/no_upstream_branding.php`, `tests/no_hardcoded_product_name.php`, `tests/company_logo_paths.php`, `tests/theme_accent_contrast.php`.
- **Docs.** `docs/BRANDING-HANDOVER.md`: the branding inventory with file:line, which rules are shared (Core) or edition, and the hand-over list for RivetMSP.
- **Known, not changed.** `guest/outtake_sign.php`, `guest/worksheet_sign.php` and `agent/modals/ticket/outtake_sign.php` contain legal wording and a fixed
  `https://foleyit.com/ticket-terms` link written for one company. They need a setting for the terms text and URL; see `docs/BRANDING-HANDOVER.md`.

## [26.10.70] RivetIT — RivetCore 1.0.0-rc.35: the RivetPanel device-token ticket/chat API, shared design assets, Mesh node approval

**Deploy notes:** database 2.6.195 re-runs the Core migration runner (idempotent) - adds `kind`/`contact_id` to `endpoint_agent_enrollment_tokens` and `endpoint_agent_devices` (existing rows become `kind='agent'`) and creates `panel_client_settings`/`panel_ticket_owner`. Mirrored in db.sql. Nothing is reachable until an administrator mints a RivetPanel enrollment token.

- **RivetPanel device-token API.** The desktop helper that lets someone at a managed PC open a ticket and chat with a technician, authenticated with a per-device token instead of the legacy shared API key. `src/Core/Adapter/Endpoint/EndpointPanelGateway.php` implements RivetCore's `PanelTicketGatewayInterface` over this app's own tickets/replies/categories/contacts (verified against RivetCore's conformance kit, 6 tests/43 assertions green); five thin `api/v1/panel_*.php` routes (enroll, me, categories, tickets, ticket chat), routed the same way the existing agent device endpoints are, outside the legacy API-key/session auth entirely. A new per-client "RivetPanel" page (Deploy a token with an optional contact, device list with revoke, the "allow tickets from client-level devices" switch, default off).
- **Mesh node mapping now waits for approval** (RivetCore 1.0.0-rc.31 behavior, adopted now): a device's reported Mesh node id no longer maps itself - the device page shows "This device reported a Mesh node that has not been approved yet" with an admin-only Approve button that maps it in one click.
- **Shared design assets.** `css/itflow_custom.css` and `css/itflow_design.css` now come from RivetCore (23 of 26 shared files were already byte-identical - RivetIT was the source material); the edition-specific rules that don't belong in a shared file live in two new override sheets, `css/itflow_custom.edition.css` and `css/itflow_design.edition.css`. Visible effect: muted text is slightly darker (the WCAG AA value), nothing else.

## [26.10.69] RivetIT — invoicing/billing removed from this edition; a new standalone Price Quotes tool

**Deploy notes:** database 2.6.194 drops every billing-only table (invoices, payments, expenses, recurring invoices/expenses, accounts, products, quotes, trips, transfers, revenues, taxes, ticket charges, the QuickBooks Online accounting-sync tables, Stripe payment-provider tables) and creates `price_quotes`/`price_quote_items`. `vendors`, `categories` (shared with non-billing category types) and `tickets.ticket_billable`/`ticket_quote_id`/`ticket_invoice_id` (left as unused dead columns) are untouched. Run Admin > Update Database after this deploy. Take a fresh backup first if you haven't already - this step is destructive and not reversible via the app.

- **Invoicing/billing removed from this edition** (a separate MSP edition keeps it). Gone: invoices, payments, expenses, recurring invoices/expenses, accounts, products, the old invoice-conversion quotes tool, trips/mileage, transfers, revenues, taxes, ticket charges/billable status, Stripe payment processing (including the vendored SDK), the client-portal billing pages, every billing/financial report (budget, profit/loss, MRR, AR aging, income/expense summaries, etc.), and a QuickBooks Online accounting-sync subsystem. 605 files deleted, 55 edited (nav, cron, search, client/ticket pages, settings, permission maps - every dangling reference swept and cleaned), plus the 16 Financial dashboard widgets added earlier this cycle.
- **New: Price Quotes** (Infrastructure > Price Quotes), replacing the old invoice-conversion quoting tool - a deliberately light "give management a price" document: a department, a title/description, free-text line items (description, quantity, unit price - no product catalog, no tax calculation, no convert-to-invoice), Draft/Sent/Accepted/Declined status, and a print/PDF view. Uses the existing `module_client` permission (edit level) rather than a new one, since this is a client-facing document tool, not an accounting one. RivetIT — one dashboard instead of two (55 customisable widgets, chart types), a security hardening pass (MFA step-up, rate limiting, GitHub Actions)

- **Security hardening pass** (a third-party scan review): fixed a GitHub Actions template-injection path in `core-conformance.yml` (a workflow_dispatch input was interpolated straight into a shell script), stopped `login_microsoft.php` from `var_dump()`-ing Microsoft Graph API error details into the unauthenticated login response, and pinned every third-party GitHub Action to an exact commit SHA with `persist-credentials: false` on every checkout, across RivetIT, RivetCore and the Android app. Closed two real MFA step-up gaps: disabling MFA (`agent/user/post/profile.php`) used to need only a CSRF-protected session, no code; the API's password-change endpoint (`PUT /api/v1/me`) checked the current password but never re-verified MFA even when enabled - both now require the current TOTP or a recovery code. Added a per-account throttle to the MFA/recovery-code login step (previously unthrottled once past the password step), and the same Redis-backed throttle to manual backup builds and the admin self-update action. `AuditChain::verify()`'s `late_unsealed` count (what a forged historical audit row would look like) was computed but silently dropped - it now raises a recoverable alert. Brought two attachment-serving paths (`agent/post/ticket.php`, `client/post.php`) in line with the filename-validation convention every sibling handler already uses. Added email-format validation to agent user creation/edit (a malformed address previously locked an account out of ever logging in). Renamed the dashboard's "New Departments" tile to "Departments Added This Year" - it had no way to mean anything else since the page's Select Year control was removed a while back.

- **Training > People: archive and restore a person.** The row menu gets Archive… (with a confirmation) and Restore…, and the state filter gets "Archived". Archiving works like Contacts (hidden from the roster, open assignments cancelled, portal login switched off, history kept) and needs Training level 3 plus write access to Departments for that department. Because the Odoo directory sync un-archives anyone still active in Odoo, an archive made here sets a hold on the person's Odoo link (`contact_odoo_links.odoo_archive_hold`, DB 2.6.189, idempotent) that the sync respects; people archived anywhere else behave as before.
- **Assets list: every column sorts visibly, real filters, one status badge.** Sort arrows now show on every sortable header of every list (and ascending is an up arrow; it was inverted). Assets gets Type/Status/Assigned/Location/Manufacturer/OS/Warranty/Managed filters with removable chips, a result count and Clear all; the status pill is a soft-tinted dot badge with AA contrast. Every name and option is scoped to the user's departments.
- **Ticket page: status changes inline.** The status pill in the ticket header is a dropdown that applies at once (Resolved/Closed ask for a second click first) instead of opening a modal.
- **Training overview, Learning paths, Calendar.** KPI tiles fit the content width and zero counts are neutral; the compliance trend draws labels inside the plot, shows no fake history and has a text alternative; Learning paths gets search/sort, a New tile and a tidier editor; the Calendar gets colour-coded chips, a single toolbar style and a legend whose check boxes show or hide each calendar.
- **Fix: "Add a widget" was an unreadable wall of 55 buttons.** With all the merged-in dashboard content, the flat wrapped row of every addable widget had become unusable. It's now a collapsed-by-default panel grouped into Tickets/Assets/Departments/RMM/Training/Projects/Financial/General (`WidgetRegistry::categories()`), each widget a single icon+label pill instead of a separate plus-button-and-label pair.

- **One dashboard, not two.** `agent/dashboard.php` (the old fixed-layout page: Financial and Technical sections, cash flow/ticket-flow charts, recently resolved tickets, etc.) is now just a redirect to `agent/my_dashboard.php` - every link, bookmark, nav entry and the Start Page setting keeps working, `?year=` is forwarded. Its entire content is now 36 new widgets on the one customisable dashboard, so nothing is lost, it's just opt-in like everything else there: `needs_attention`, `departments_active`, `departments_added_year`, `contacts_added_year`, `invoices_unpaid`, `workflow_runs_in_progress`, `assets_by_status`, `assets_added_year`; `tickets_opened_today`, `tickets_resolved_week`, `tickets_waiting_on_customer`, `tickets_flow_year`, `tickets_by_category`, `tickets_by_technician_open`, `tickets_created_year`, `tickets_resolved_year`, `avg_resolution_year`, `tickets_resolved_by_technician_year`, `tickets_recently_resolved`, `tickets_automation_recent`; and 16 Financial widgets (income/expenses/profit/recurring income & expense/unbilled-or-recurring-added/vendors added/miles traveled, cash flow, income/expense-by-category, expense-by-vendor, account balances, latest income/expenses, trip miles). A couple of deliberate changes along the way: the handful of counts that used to run unscoped (Active departments, departments/contacts/assets added this year, unpaid invoices) are now department-restricted like every other widget in this registry - the old page was the inconsistent one, not a deliberate exception; Financial widgets' old per-user on/off switch and admin/accountant-role restriction are gone, replaced by the same bar every other financial surface in the app already uses (the accounting module switch plus module_sales/module_financial permission) - seeing one at all now just means adding it in Customise. Two new things reused across several widgets: a table cell can render as a small badge (`['text'=>..., 'badge'=>'success'|'danger'|...]`, e.g. a workflow run's Onboarding/Offboarding or a ticket's priority), and a 3+ dataset chart (`type => 'multiseries'`, e.g. Cash Flow's four lines) always renders through Chart.js since there's no sane hand-rolled fallback for an arbitrary number of series. A small year picker (not saved, same as the old page's own, removed-everywhere-else one) appears on My dashboard only when a "for a year" widget is actually on it.
- **My dashboard: change a widget's chart type.** Customise mode gets a chart-type picker next to the size buttons for every widget that has more than one way to show its numbers - a "bars"-shaped widget (tickets by status/priority, assets by type, RMM alerts/patches, achievements this month) switches between its original stacked list, a Chart.js bar chart, or a pie chart; the created-vs-closed widget switches between its original grouped-bar SVG and a Chart.js line chart. Stat and table widgets (nothing to chart) get no picker. Uses the same Chart.js and colour theming already loaded on every page, so it matches dark mode and the company's accent colour like every other chart in the app.
- **My dashboard: 9 new widgets (RMM, Training, Projects).** The customisable dashboard was limited to ticket/asset/client widgets; it can now also add RMM devices offline, open RMM alerts (by severity), patches pending (awaiting approval/install), training expiring in 60 days, overdue required training, achievements earned this month, open projects, and project tasks due/overdue (project-linked tickets). Same permission-gated, department-scoped, add/remove/resize/hide/drag-reorder widget system as everything else on `agent/my_dashboard.php` - no new UI, just more to add.
- **My dashboard: drag-and-drop to reorder widgets.** Customise mode replaces the Move up/Move down buttons with a drag handle (SortableJS, already vendored) - drag a widget's card to where you want it; the new order saves in the background (`DashboardLayout::reorder()`, new), no page reload. Add/remove/resize/hide stay as they were, just the ordering changed.
- **Training: a standalone Cover Library page, with bulk upload.** The cover gallery (30 built-in illustrations plus every cover an author has shared) used to be reachable only from inside the course/path cover picker. Training > Cover Library (`agent/training_cover_library.php`, level 2) browses the whole thing on its own: search, filter by category, drag-and-drop **one or many images at once** (each uploads and shares to the gallery in its own tracked row, labeled from its file name - same flow as the picker's own upload tab, just batched), and - for a cover you shared yourself, or any of them if you're an admin - rename/recategorize/retint or remove it from the gallery (CoverLibrary::removeCustom(), new; never deletes the underlying image or touches a course already using it as its cover). `customCovers()` now also reports who shared a cover and when.
- **RMM: a per-device "another tool already manages this" switch.** For an asset a different RMM or patch agent (e.g. Syncro) already handles, so RivetCore's own automation never fights it. Turns off scheduled scripts and scheduled patch installs for that device - no matter how a schedule targets it (by device, tag, group, client, site, policy or the whole fleet, and a manual "run on target" bulk action all skip it). Deliberately narrow: monitoring, alerting, software inventory, patch scanning/compliance and a technician's own deliberate single-device "run script now" or manual patch install are all unaffected. Admin-only toggle on the device page (`agent/rmm_agent_device.php`, "Automation" card). RivetCore 1.0.0-rc.32, migration 0039 (`endpoint_agent_devices.device_automation_disabled`, default off - nothing changes for an existing device until an admin turns it on). DB 2.6.191.

## [26.10.67] RivetIT — Odoo write-back overhaul (Badge target, manager course certification, hr.skill API field fixes), Email Templates (visual block builder, branding, a trustworthy shell), training cover gallery, in-app notification muting, hypervisor cluster/asset-match UX, RivetCore 1.0.0-rc.30 per-OS agent releases

**Deploy notes:** database 2.6.190 (training_cover_gallery; training_automation/training_odoo_outbox gain the Badge target; mail_templates and two settings columns; in-app notification-muting columns; endpoint_agent_binaries/releases gain `os`). Everything new is opt-in and changes no existing behavior until switched on: Odoo Badge target (Admin > Training > Automation > Odoo write-back), course-level Odoo certification (course editor, Training level 3+), notification muting (Settings > Notifications), the Email Templates block builder (Settings > Email Templates, existing templates auto-upgrade to blocks on first open).

- **Odoo write-back: a fourth target, Badge.** Earning an achievement can now grant a matching badge on Odoo's own "Badges" tab on the employee (gamification.badge.user) - achievements only, never courses, no type/level to configure (every achievement gets its own Odoo badge, created automatically the first time it's earned) and never revoked on a void (a badge is a one-time award, not a certification with an expiry). Turn it on next to Résumé line / Certification skill / HR note under Admin > Training > Automation > Odoo write-back. DB 2.6.190 adds `training_automation.tauto_odoo_send_badge` and `badge` to `training_odoo_outbox.todoo_mode`.
- **Training managers can certify a course for Odoo without a framework Admin account.** The course editor's Settings tab gets a "Certification" card (Training level 3+) with a single "Send this course to Odoo as a certification" toggle - it maps the course to an Odoo skill named after it (creating the skill if needed) under the certification type an admin already configured, the same create-or-reuse logic as the admin panel's "Create skill in Odoo", just reachable without Admin > Training > Automation or a framework Admin account. It can only use a type/level an admin already set up; it never touches write-back settings or creates a new certification type.
- **Odoo write-back "Send to Odoo" table redesign.** The courses/achievements list (Admin > Training > Automation > Odoo write-back) replaces a status badge plus a separate button with one pill-shaped on/off toggle per row, turns the certification-skill picker into a joined select+Save control with a compact "+" button for "Create in Odoo" instead of a wordy button, and gives the Courses/Achievements sections a proper accordion look with count chips instead of plain parenthetical text.
- **Fix: Odoo certification-skill write-back on an Odoo whose JSON-2 API only exposes `id`/`display_name` for `hr.skill(.type/.level)`.** Check Odoo was reporting "no certification type in Odoo yet" even when the Odoo had one, because our discovery and skill-create calls asked for a `name` field that isn't flagged API-exposed on this Odoo. Discovery and the skill-create/find helpers now fall back to `display_name` when `name` is refused. Also adds "Create in Odoo" under Certification skill: when Odoo has no certification type at all, create one (plus a 100%, default level) directly from this page instead of switching to Odoo's own admin UI.
- **Training: course covers you upload can join the shared gallery.** An uploaded cover used to be scoped to the one course it was uploaded for - the gallery (30 built-in illustrations) was fixed and separate. The cover picker's "Upload your own" tab now offers "Add to shared gallery" after a successful upload (a label and category); it becomes a pickable gallery option for every other course too, no file re-upload, no re-ingest - it's already the same stored image. DB 2.6.189 adds `training_cover_gallery` (deduplicated by `media_id`: re-sharing the same upload updates its label/category/tint rather than duplicating it).
- **In-app notification muting.** Settings > Notifications gets an "In-App Notifications" card (mirrors the existing mobile-push categories) to disable a category instance-wide, and each user gets a matching "What shows in your notification bell" picker under their own preferences. Muting a category stops `appNotify()` from creating the notification row at all for that user, not just hiding it - independent of the separate mobile-push on/off switch. DB 2.6.184 adds `settings.config_notify_enabled_types`, `user_settings.user_config_notify_types`.
- **Fix: the cron "Update available" notice fired on every cron run** (every 5 minutes on an install with the full scheduler on), re-notifying every admin of the same already-known update repeatedly. Throttled to once per day per version; a genuinely new version still notifies immediately regardless of the throttle. DB 2.6.184 adds `settings.config_update_notify_last_version` / `config_update_notify_last_at`.
- **Email Templates: a trustworthy-looking email, not plain text.** Every email this app sends is now wrapped in a real transactional-email shell (light outer background, a white card, a brand-colour accent stripe, the company name shown automatically) instead of unstyled, unbranded text - no admin action needed, existing/default templates all get it for free. A Button block (or the default templates' own "View ticket"/"Reset your password" links) now renders as a real styled button, table-wrapped for Outlook compatibility, not a bare text link. A custom header/footer (the logo block from the earlier release) now sits inside this shell instead of replacing it.
- **Email Templates: a "Quote box" block, replacing the old ASCII-dash separator.** The ticket details/reply text in the three ticket-event defaults used to be fenced in literal `--------------------------------` lines. It's now a shaded, rounded box with an accent-coloured left edge (the company's own theme colour, same as a Button) - a real block type in the builder ("+ Quote box"), not a one-off fix, so it's available anywhere.
- **Email Templates: the company's own branding, not a hardcoded blue.** The accent stripe and every button now use the company's real Admin > Appearance theme colour (preset or custom hex) instead of a fixed RivetIT blue, and the header shows the company's uploaded logo (Admin > Company) when there is one, falling back to the company name as plain text, or a custom header if one is set - resolved straight from the database at send time (`mailTemplateBranding()`), not baked in when a template is saved, so changing the theme later reaches every email automatically with no re-save needed.
- **Email Templates builder: much faster.** All seven templates used to render their full block editor, several TinyMCE instances and a live-preview request at once on page load - now each is collapsed by default and only renders (blocks, editors, preview) the first time it's actually opened.
- **Email Templates builder: a visual pass.** Blocks are now color-coded cards (by type) with a proper drag handle and hover state, "Add block" is an icon-tile toolbar instead of plain text buttons, and each template card shows a live-updating preview pane beside the block editor (debounced, same sample data and the same real renderer as "Send test email") instead of only a separate Preview button.
- **Hypervisor host page: a Cluster card.** Proxmox cluster membership and quorum were already detected and shown as a name + quorum pill, but the member node list itself (which hosts belong to it, each one's online state) was already being collected and going entirely unused. The host page now shows it as its own card, highlighting which row is the current host.
- **Hypervisor VMs: asset-match suggestions.** The VM detail page now calls Core's `HypervisorLinker` (name/hostname match only - the collectors never read VM network config, so a MAC match never actually fires from this data source) and shows "This might be an existing asset" with a confidence level and a link to open it, when there's a plausible match. Suggest-only, as designed: nothing is linked or created automatically.
- **Email Templates: drag-and-drop block builder.** The per-event body editor is now a block list (Text, Button, Divider, Spacer, Reply marker, Advanced HTML) you reorder by dragging, not one HTML text box - each block type has its own small fields (a button's label and which placeholder it links to; a text block's own mini rich-text editor with its own placeholder-insert row). The block list compiles to the same HTML the backend has always stored, prefixed with a hidden `<!--RIVETIT_BLOCKS:...-->` comment describing the blocks so reopening the builder shows the real block list again, not one opaque blob; the comment is stripped before anything is ever sent as mail. Every default template's body is now a real block list by default (not a single "Advanced HTML" block) - DB 2.6.187 upgrades any template row nobody has edited yet to the new block form; anything already customized is left alone.
- **Email Templates.** Settings > Email Templates: the ticket created/reply/resolved/closed/assigned and portal password reset/confirmation emails - previously ~11 hardcoded, drifted copies of HTML scattered across `agent/post/ticket.php`, `functions.php` and `client/login_reset.php` - are now one admin-editable row per event (subject, TinyMCE body with an HTML-source view, an enabled switch, "Reset to default"), with a clickable placeholder list ({contact_name}, {ticket_number}, {subject}, {status}, {portal_link}, {company_name}, {company_phone}, {from_email}, {technician_name}, etc.), a sample-data preview, "Send test email to me" through the normal mail queue, and an optional shared header/footer block. Placeholders use the same `{name}` syntax and escaping rules as automation-rule merge fields (`src/Automation/Template.php`): HTML-escaped except a small fixed set (`ticket_details`, `ticket_reply`, `csat_rating_html`) that is already-trusted HTML this app built, inserted verbatim. The default text matches the historical hardcoded wording, consolidated to one canonical version per event where the old call sites had drifted from each other (e.g. "Ticket Created" vs "Ticket Created -"); `ticket_closed` deliberately keeps no reply marker (its "(do not reply)" subject is the point). DB 2.6.186 adds `mail_templates` and two `settings` columns for the header/footer, seeded with the exact default text so nothing changes for an existing install until an administrator edits one.
- **RivetCore 1.0.0-rc.30: per-OS agent binaries and releases.** Fixes a real bug found live on mwa: `endpoint_agent_binaries`/`endpoint_agent_releases` keyed only on version + architecture, so a Linux agent could be offered (and download) a Windows `.exe` as its self-update - which is exactly what happened to `devpve`, correctly rejected by the agent as not a valid ELF executable. Migration 0037 adds an `os` column ('windows'/'linux') to both tables and widens their unique keys; existing rows default to `windows` (the only kind ever stored before this). The build-host Publish flow now also registers the Linux agent binaries through the same Core path as Windows, with `os=linux`, so a Linux device's self-update is served from its own release row - previously only `rivetLxStore()` ran for Linux, which never created a release at all. DB 2.6.185.

## [26.10.66] RivetIT — RivetCore 1.0.0-rc.29: hypervisors, device type, install apps with the agent, Mesh after approval; a real Linux Mesh/device-type bug fixed

**Deploy notes:** pull this tag, run `composer install --no-dev` (RivetCore `^1.0.0-rc.29`), then Administration > Database updates (database 2.6.182: Core migrations 0033 software auto-install, 0034 Mesh after approval, 0035 device type, 0036 hypervisor visibility; `db.sql` mirrors all nine new tables and two new columns). Any database that already reached 2.6.182 under the earlier, narrower definition of that step (0033/0034 only) needs it re-run by hand once (its version string does not advance on its own): migrations are idempotent, so running the Core runner again is harmless and picks up 0035/0036. Hypervisor visibility and software auto-install stay off until an administrator switches them on under Administration > Endpoint agent.

- **Hypervisor visibility (rc.29).** New Endpoints > Hypervisors page: a hosts list (platform, cluster/quorum, VM counts, storage health, staleness), a host page (storage, the VM table with search/state/type filters), and a VM page (facts, tags, snapshots, backups, state history, open alerts, "Ignore this VM"). Administration > Endpoint agent > Hypervisors has the switch and the thresholds (storage/snapshot/backup ages, VM-down auto-resolve, max VMs, retention, six per-class alert switches). Abilities `rmm.hypervisor.view` / `rmm.hypervisor.manage` mapped. Proxmox VE and Hyper-V only; **not verified against a real host** (RivetCore docs/rmm/HYPERVISORS.md section 9) — try one host first.
- **Device type (rc.28).** The installer and the Add device page get a "Device type" dropdown (Detect automatically / Laptop / Desktop / Server / Virtual machine / Hypervisor); the installer's explicit choice wins over what the agent's hardware facts detect, mapped onto this edition's own asset types (Hypervisor and Virtual Machine fall back to Server, Tablet/Desktop/Other to Laptop, when a type has no exact match). The enrollment token list shows each token's device type; the pending-approval screen previews what "Create a new asset" would classify a device as.
- **Install apps with the agent (rc.26).** Installer tick-boxes for catalog software (pre-ticked by policy, blocked when a vendor parameter has no value), a per-device "Apps installed with the agent" tab, and a software catalog page with the auto-install policy, a write-only vendor-parameter panel, hosted-installer upload and starter templates (Huntress/Comet: unverified, said so in the UI). New device route `GET /api/v1/agent_software/{job_id}/{secret}`.
- **Mesh agent installs after you approve the device (rc.27).** The installer tick-box is now "Also install the MeshCentral agent (after the device is approved)"; the server pushes it once the device is linked, instead of baking the Mesh address into the installer or the printed command. The device page shows the state (waiting / queued / installing / installed / skipped, with the reason).
- **Policy starter pack.** A "Starter policies" card on the Policies page: install/update/reset/uninstall with a preview, a "Starter" badge on Policies and Maintenance windows lists, Linux-service-name and maintenance-window-timezone parameters, and the change-monitoring item's instance-wide confirmation.
- **Asset page header.** The per-volume disk chip list is now a fixed 4-chip header (CPU, RAM, the busiest Disk with a "+N more" modal that groups ZFS datasets under their pool, Uptime); Remote access is a split button (Desktop / Terminal / Files, Terminal first on a Linux server); an unmapped device shows a plain hint and an administrator "Map Mesh node" modal instead of a disabled button.
- **ManageEngine MDM mobile assets.** A proper Overview (hero, tiles, hardware/OS/security/network/management sections, masked serial/UDID/IMEI) replaces the old compact card; no Run script, Reboot or Metrics on a mobile asset (it is sync-only, never agent-managed); Unlink is behind a confirmation.
- **RMM Assets list.** Row checkboxes, a Remote split button (Tactical connect plus a Mesh entry when a node id is linked) and a "..." menu (Edit/Copy/Archive/Delete) next to the existing "View asset" button, matching the main Assets list.
- **Schedule builder.** The ssh/sshd, cron/crond and chronyd/systemd-timesyncd alias pairs collapse to one checkbox each (ticking it watches every spelling, `missing: ignore`, pinned to Linux), so a Debian host is not told to fail on the Red Hat name or the other time-sync service. Fixed: an asset's OS label read "Windows Windows 11 ..." when the agent's own product name already started with "Windows"; the sidebar's "&lt;make&gt; &lt;model&gt;" line had the same duplicate for a model string that already named its manufacturer ("HP HP Z4 G5 ...").
- **Bug fix: the Linux installer command, when no Windows agent binary is published, silently dropped the Mesh-after-approval request, the device type choice and any ticked catalog apps** (it issued its own enrollment token instead of going through the same path the Windows and the "binary published" Linux commands use, which is the only place those options are written). Every Linux-only deployment is now consistent with Windows: Mesh installs after approval instead of never, the device type is honoured, and ticked apps install with the agent. Installers issued before this fix do not retry on their own; an already-enrolled device can still get the Mesh agent immediately from its device page ("Install MeshCentral agent", unaffected by this bug).
- **The MSI installer is no longer flagged as unverified.** RivetCore's docs/rmm/MSI_VERIFY.md records a real-PC run (2026-10-20): install, enrollment and the optional Mesh agent install all work from the stamped MSI. The alarming "UNVERIFIED on Windows... has never been run on a real Windows PC" banners (Add device dialog and page, the MSI template card) are replaced with one short neutral note: "The MSI is unsigned: SmartScreen or an application-control policy may warn. Upgrade, repair and uninstall are not yet tested."
- Tests updated: `tests/rmm_ui_rc16_b_msi.php`, `tests/browser/rmm_rc16_smoke.mjs` (the MSI banner text and style).

## [26.10.65] RivetIT — A Windows PC no longer gets Linux service checks; wrong-clock PCs say so; one Add device entry; RivetCore 1.0.0-rc.25

**Deploy notes:** pull this tag, run `composer install --no-dev` (RivetCore `^1.0.0-rc.25`), then Administration > Updates (database 2.6.181; it also upgrades the stored check schedule and cleans up checks that no longer apply). The agent endpoint `agent_changes` needs a web route like `agent_logs` (a new flat file `api/v1/agent_changes.php` is included; the live nginx location is yours to add; change monitoring is off, so nothing calls it yet). Roll out the rc.23 to rc.25 agent when convenient; old agents keep working.

- **Per-OS checks (RivetCore rc.24).** A Windows PC (mwa) was given the Linux service checks (`svc_chronyd`, `svc_cron`, `svc_crond`, `svc_fail2ban`, `svc_rsyslog`, `svc_ssh`, `svc_sshd`, `svc_systemd-timesyncd`) and raised false alerts. Every service check in the schedule now carries its OS from the Windows/Linux choice table; "Add another service" asks Windows or Linux (default Windows; `linux: nginx` on a line also works); the policy editor's check templates have "Applies to: Windows and Linux / Windows only / Linux only" (the editor used to drop it on save). A stored schedule is upgraded on read and save, and once by the update, without losing a check. Administration > Endpoint agent > Checks says "A check ticked for one OS is only sent to devices of that OS."
- **Clean-up.** The update (and a new button, "Clean up checks that no longer apply", on the Checks tab, audited and safe to repeat) removes check rows a device is no longer given and resolves their open alerts as "This check no longer applies to the device" (system, no ticket). Alert details show that reason in words.
- **Clock (rc.23).** A device whose clock is more than 2 minutes off, or whose check-in was refused for its time, now shows a red or amber notice on its page ("This PC's clock is N min ahead of the server: set the time zone and sync the time (Windows: tzutil /s ..., w32tm /resync)"), a Clock badge in the fleet lists and a summary line on the fleet page; "OS and agent not reported yet" is replaced by the server's reason when it refused the check-in. The event `rmm.device.clock_skew` and the two `rmm.change.*` events are in the event catalog (35 `rmm.*` events).
- **Metrics (rc.25).** Memory bytes, disk bytes, per-core load, disk I/O, network errors, uptime, reboot state and battery now reach the Metrics tab (verified key for key). New plain switch under Scale settings: "Send extra health details (memory, disks, per-core, battery)" (limit `metrics_extended`, on by default; about 4.5 times the stored samples of a typical PC; off keeps the old volume).
- **Change monitoring (rc.22), first step.** A read-only Changes tab on the device page (what, old value, new value, time in company time; redacted values as given; texts escaped) and an administration switch `change_monitor` (off by default, Core's storage acknowledgement required) with the preset list. Choosing presets, custom watches and rules are a later task. Abilities `rmm.change.view` and `rmm.change.manage` are mapped; the `agent_changes` endpoint is routed.
- **Menu.** Endpoints / Managed Devices has one entry, "Add device" (the full page). The quick dialog stays reachable as "Quick download" on that page and from the fleet page; `rmm_fleet.php?installer=1` redirects to the Add device page.
- **Linux devices may enroll (a setting, not a test flag).** Core only admits `os=linux` when the edition allows it, and RivetIT derived that from the `EA_ALLOW_NON_WINDOWS` constant in config.php (documented as a test flag), so Linux agents were refused with "device.os is invalid". New switch "Allow Linux devices to enroll" on Administration > Endpoint agent > Overview (stored in `platform_settings` as `rmm_allow_linux`, **on by default**, audited as "Linux Enrollment Allowed/Blocked"; turning it off only stops new Linux enrollments); the constant stays as an override that forces it on. An asset created for a Linux device now carries its own OS text (it was labelled "Windows Ubuntu ..."), and the legacy device page shows a Linux icon for a Linux device.
- **Database 2.6.181.** Core migrations 0030 (four `endpoint_agent_change_*` tables), 0031 (six clock columns on `endpoint_agent_devices`), 0032 (`rmm_device_checkset`); `db.sql` mirrors them.
## [26.10.64] RivetIT — The Linux install command downloads everything from your own server (DB 2.6.180)

**Deploy notes:** pull this tag, then run the database update (Administration > Database updates, or `php scripts/update_cli.php --update_db`). It adds one table (`endpoint_agent_linux_files`, created only if missing). No RivetCore change and no nginx change (the new device route is a flat file under `api/v1/`). **Then host the Linux files once:** either press Publish on a release in Administration > Endpoint agent > Agent updates (the Linux files are now downloaded, verified and hosted), run a local build with a build host script that sends the Linux files (or an old one: Windows only), or upload `install-linux.sh` and `rivetit-agent-linux-<arch>` on the Agent binaries card. Until then the Linux tab says "Build or publish the agent first: Agent updates" instead of printing a command that fails.

- **The bug.** When a server had no Linux release files recorded, the Add device page printed Core's text, which ran `./install-linux.sh` and failed with "No such file or directory" unless the technician had unpacked a tarball first. The command is now always self-contained or it is not offered.
- **Hosted Linux files.** A new store (`endpoint_agent_linux_files`, bytes under `<agent binary directory>/linux/`, random names, outside the web root) for `install-linux.sh`, `rivetit-agent-linux-amd64`, `-arm64` and the optional `.tar.gz`, with version, SHA-256, size, who stored it, source, ring / rollout and which one is current. Checks: ELF magic, 64-bit little-endian, `e_machine` matching the name, executable type, size caps; the script must be a small UTF-8 shell script that starts with a shebang; tarballs must be gzip. Filled by the local build host (additive upload names, published together with the Windows files; old hosts that send only the Windows files keep working; the SHA-256 must match the manifest and `SHA256SUMS`, and the version string must be inside the agent), by **Publish** from GitHub (downloaded and verified against `SHA256SUMS` first, same SSRF rules as the Windows files, instead of only recording links) and by a manual upload on the Agent binaries card (make current, delete).
- **Device download route.** `GET /api/v1/agent_linux_file?name=...&version=...` with an install key in `X-Install-Key` (or Bearer): an HMAC derived from a still-valid enrollment token, file, version and expiry; never the token itself and never in the URL. It does not use up an enrollment, stops working when the token is revoked or expires, is rate limited (per address, per failed attempt, per key), is audited, re-checks the file's SHA-256 before sending, and answers with `Content-Length`, `X-Content-SHA256`, `ETag`, `nosniff`, `no-store`.
- **The one-line command** on Add device and in the Download installer dialog (and the Deployment tab's Linux snippet) downloads both files from this server with curl or wget, verifies them against SHA-256 values printed in the command, then runs `install-linux.sh` with the usual `--server`, `--token-file` and Mesh options. `set -eu`, `umask 077`, the token and the install keys only in root-only temp files (never on a command line), removed on exit, no `curl | sh`.
- Tests: `tests/endpoint_agent_linux_hosting.php`, `tests/linux_command_container.sh` (throwaway ubuntu containers), `tests/browser/linux_hosting_smoke.mjs`; the feed, build host and installer UI suites were updated for hosting. Docs: `docs/ENDPOINT_AGENT.md` section 17b.

## [26.10.63] RivetIT — Asset Performance charts no longer look blank when a device has only a few samples

**Deploy notes:** pull this tag; no database update, no RivetCore change, no nginx change. Hard-reload the asset page once so the browser fetches the new `js/asset_metrics.js` and `css/itflow_metrics.css`.

- **Few samples are now visible.** A chart series with fewer than 8 real samples in the window (disk space, uptime, pending reboot, memory totals on devices that report them rarely) is drawn with point markers joined by a short line, and the chart footer says "N samples so far"; a single sample shows as a dot with "1 sample so far: <value> at <time>". Pending reboot is drawn as a stepped No/Yes strip. In dense charts, an isolated sample between two gaps gets a dot too, so it cannot disappear.
- **Empty states.** Charts for metrics a device has never reported are not drawn (as before) and are now named in one muted line under the charts, "Not reported by this device: GPU, Battery, Disk IOPS, ...". A chart whose samples are all outside the selected range says "No samples in this range; last sample <time in the company time zone>" with a one-click "Show last 7 / 30 / 90 days" link.
- **Time helper hardened.** The company-time-zone formatting used for chart axes and tooltips caches its formatter and cannot throw or print NaN/undefined for an invalid date, a missing or unknown `data-company-tz`, or any bucket size.
- Tests: `tests/metrics_tab_groups_unit.php` (group selection, not-reported list, last-sample hint), `tests/browser/metrics_empty_smoke.mjs` with `tests/browser/metrics_empty_seed.php` (Chromium over CDP: dense charts draw, sparse markers and notes, stepped reboot strip, out-of-range message and link, hidden never-reported groups, every range, time-zone variants).

## [26.10.62] RivetIT — Choose the ticket category for tickets made from RMM alerts (DB 2.6.179)

**Deploy notes:** pull this tag, then run the database update (Administration > Database updates, or `php scripts/update_cli.php --update_db`). It adds one nullable column (`settings.config_rmm_alert_ticket_category_id`) and one small table (`rmm_alert_ticket_routes`); both are created only if missing. Nothing changes until an admin picks a category: with the default left on "No category" and no routes, alert tickets are made exactly as before. No RivetCore change, no nginx change.

- **Administration > Settings > Integrations > RMM > Alert tickets** (new card under Automatic Ticket Creation): a dropdown of all Ticket categories, a **Create a Maintenance category and use it** button (shown only while no Ticket category is called Maintenance), an optional table of routes (when the alert is a kind of check, a source or a severity -> a category and an optional priority; add and remove rows with dropdowns, no free text), and a live sentence such as "New alerts at severity critical and warning create a ticket in the "Maintenance" category."
- **Used everywhere an alert becomes a ticket.** The automatic ticketing in `cron/cron.php`, the "create ticket" button on the RMM alerts pages, automation rules and the endpoint agent escalation all go through `createTicketFromRmmAlert()`, which now resolves the category: kind of check first (disk, service, patch, pending reboot, agent update, log rule, change monitor; from the alert's check key), then the source (endpoint agent, Tactical RMM, Level, Action1, Sophos Central), then the severity, then the default. A route can also set the priority. A category that was deleted, archived or is not a Ticket category is skipped (next most specific match).
- **Server side:** admin only, CSRF, ids are integers, categories must be live Ticket categories, route kinds and values come from fixed lists, at most 50 routes, duplicate "when" choices and any unknown value reject the whole save (nothing half-written), audit log entries and an audit event. Comet backup alerts and automation-rule tickets are not RMM alerts and are unchanged.
- Tests: `tests/rmm_alert_routes_unit.php` (resolver, check families, summary), `tests/rmm_alert_ticket_category.php` (scratch DB and `php -S`: nothing configured, default, routes and precedence, cron run as a real process, manual path, migration shape, CSRF, hostile input, technician and logged-out refused, Maintenance button, escaping), `tests/browser/rmm_alertcat_smoke.mjs` (Chromium over CDP: the card, button, live sentence, add/remove/save/reload, phone width).

## [26.10.61] RivetIT — Every time is shown in the company time zone, not UTC

**Deploy notes:** pull this tag; no database change. Times that used to read "2026-10-18 17:16 UTC" now read "2026-10-18 12:16 CDT" (the company time zone from Settings > Localization, with its short label), and they follow daylight saving time.

- **One helper, `rivetFormatTime()`** (`includes/rivet_time.php`): turns a stored value into company time. It knows how each value was stored (`'utc'`, `'local'` for the app's own `NOW()` columns, `'epoch'`), converts only what is UTC (no double conversion), and gives an empty string for null, zero or invalid input. `docs/TIMESTAMP_DISPLAY.md` lists every page and column with its storage zone.
- **Administration > Endpoint agent:** the Agent updates tables (agent binaries, MSI templates, releases), the build box, build hosts "last seen" and build jobs, enrollment tokens, attempts, the signing key, devices, and the deployment-command note no longer say "(UTC)"; headers are plain ("Uploaded", "Expires", "Last check-in") and each cell carries the zone label. The installer and add-device dialogs show the token expiry in company time too.
- **RMM screens:** device page, fleet, alerts, maintenance windows (the editor shows "Company time" under each box), script schedules, approvals, patching, software, remote tools, mesh, scale cards, and the log search (the custom From/To boxes are now in company time; the "(UTC)" labels are gone). The relative "5 min ago" tooltips show company time.
- **Legacy RMM pages and the asset Metrics tab:** times that were already company-local now carry the zone label; the Metrics chart axis and tooltips use the company zone instead of each browser's zone. Audit trail and the training PIN-sync time are converted the same way.
- **Left as UTC on purpose:** cron expressions in script schedules (the scheduler reads them as UTC and the labels say so), the REST API, the agent protocol, CSV exports.
- Tests: `tests/rivet_time.php` (helper: several zones, America/Chicago DST transitions, null/zero/invalid), `tests/rivet_time_pages.php` (Agent updates tables and build hosts/jobs with the company zone set to America/Chicago, UTC and Asia/Kolkata), `tests/rivet_time_lint.php` (fails on new hard-coded "(UTC)" headers and labels).
## [26.10.60] RivetIT — No native browser dialogs anywhere (no database change)

**Deploy notes:** pull this tag; nothing else (no database update, no RivetCore change, no new setting). Hard-refresh once so browsers drop the cached `app.js`.

- **Every `alert()`, `confirm()` and `prompt()` is now a proper modal.** New `js/rivet_dialog.js` provides `RivetDialog.alert / confirm / prompt` (Promise based, built on the Bootstrap/Tabler modal classes): title, plain-text message (always `textContent`, never HTML), primary / warning / danger buttons, the safe button (Cancel) focused first, Esc or a click outside means Cancel (`false` / `null`), Tab stays inside, focus returns to the opener, `role="alertdialog"` with `aria-labelledby` / `aria-describedby`, several dialogs queue, dark theme and phone width work, and it opens correctly on top of another open modal. It needs no inline handlers (CSP safe) and no Bootstrap JavaScript, so it works on the kiosk, login, setup, portal, guest and module-only pages; every layout loads it.
- **About 25 files changed, about 110 call sites.** Delete / revoke / reboot / run-script / bulk-alert confirms, the unsaved-changes prompt on training settings, the "no labor type" check on a ticket reply, send campaign, publish agent version, device-fleet revoke / rotate / reject, the Odoo link bulk actions, the credential-vault password step-up (now a password field instead of a native prompt), the guest signature pages and every "Failed: ..." / "Network error" message. Forms and links that used `data-confirm-submit`, `js-confirm-native`, `data-ea-confirm` and `data-confirm` keep their markup; cancelling still stops the submit or the navigation, and approving submits exactly once (with the clicked button's name and value).
- **Not replaceable:** the browser's own "Leave site? Changes you made may not be saved" prompt (`beforeunload`) cannot be styled or replaced by any web page; it stays. It is the only native prompt left.
- **Guard:** `tests/no_native_dialogs.php` fails on any `alert(` / `confirm(` / `prompt(` call in first-party JS and PHP (including inline scripts) that is not on `tests/no_native_dialogs_allowlist.txt` (empty), and on any layout that does not load `js/rivet_dialog.js`. Browser smoke `tests/browser/no_native_dialogs_smoke.mjs` makes any native dialog fail the run and exercises the helper (focus, Esc, backdrop, queue, markup in messages shown literally, dark theme, phone width, over another modal) and the replaced flows.
- Docs: `docs/UI_DIALOGS.md`.

## [26.10.58] RivetIT — Build progress and the RMM Agent Builder installer option (DB 2.6.178)

**Deploy notes:** pull this tag, then run the database update (Administration > Updates, or `php scripts/update_cli.php --update_db`): it adds four columns to `endpoint_agent_build_jobs` (`progress_stage`, `progress_pct`, `progress_detail`, `progress_at`) and one to `endpoint_agent_build` (`run_steps`), each only if missing; existing rows get empty defaults. No RivetCore change. Build hosts on the older script keep working (the bar just moves without a percent). To put the Core script that reports progress on a build host, run `sudo deploy/setup-build-host.sh` (below) or copy the new script as usual.

- **Real build progress.** The build host script sends optional `stage`, `pct`, `detail` and `elapsed_s` on its `status` call (RivetCore `docs/rmm/BUILD_HOST_PROTOCOL.md`). The server accepts them strictly: `stage` from a fixed list, `pct` and `elapsed_s` whole numbers in range, `detail` at most 120 printable ASCII characters; anything else answers 422 and changes nothing. The percent and the stage never move backwards for a job (a late older packet is ignored), a failed report ignores them, and every status call still renews the lease. The Local build job list shows a progress bar with the percent, the stage in plain words ("Building the Windows x64 agent", "Building the installer (MSI)", "Checking the files", "Uploading 7 of 23"), the running time and a seven-step checklist (done, working on it, waiting, failed), refreshed every five seconds. Words come from this server's own list; text sent by the host is never shown as a stage.
- **GitHub build box.** While GitHub builds, the box lists the steps of the running job (from the runs/jobs API) as the same checklist with an "about N%" estimate (finished steps out of all steps).
- **Installer option "RMM Agent Builder".** `deploy/install.sh` asks "Would you like to install the RMM Agent Builder (build the agent .exe/.msi on this server from the web UI)? [y/N]"; `--with-build-host` / `--no-build-host` and the environment variable `RIVETIT_WITH_BUILD_HOST=1|0` decide it unattended (default: no). It runs the new `deploy/setup-build-host.sh`, which can also be run on its own at any time: installs Docker if missing, creates the system user `rivetit-build` (no shell, docker group; `www-data` is never added), fetches `build-host.sh` and the two systemd units from RivetCore at a pinned commit and refuses on any sha256 mismatch, creates the build host and its token through the app (`scripts/build_host_setup.php`, as `www-data`), writes the token straight into `/etc/rivetit/build-host.conf` (0600, owned by `rivetit-build`, never printed or logged), enables the timer and runs `build-host.sh --register`. `--check` changes nothing, `--uninstall` removes it (Docker stays unless `--purge-docker`). Docker group membership is root-equivalent for that one account; the script says so before it starts. The Agent updates page shows the one-line command.
- Tests: `tests/endpoint_agent_migration.php` (2.6.178 replays), `tests/endpoint_agent_build_host.php` (progress validation, monotonic, terminal states), `tests/endpoint_agent_build_host_ui.php`, `tests/endpoint_agent_build.php` (job steps), `tests/build_host_setup_cli.php`, `tests/deploy_install_build_host_flags.sh`, `tests/setup_build_host_container.sh` (ubuntu container, fake systemctl, the pinned script's `--register` against a mock server) and the Chromium smoke `tests/browser/rmm_buildhost_smoke.mjs`.

## [26.10.57] RivetIT — Build on my build host (DB 2.6.177)

**Deploy notes:** pull this tag, then run the database update (Administration > Updates, or `php scripts/update_cli.php --update_db`): it adds four small tables (`endpoint_agent_build_hosts`, `_build_jobs`, `_build_files`, `_build_chunks`). No RivetCore change, no nginx change (the new endpoints live under the existing `/api/v1/` catch-all as `/api/v1/build_host/{poll,status,upload,complete}`). Uploads are kept under `backups/rmm-build/` (the denied backups area; make sure the web user can create it). The existing cron `cron/agent_build_check.php` also expires stale build host jobs.

- **A second way to build a new agent version.** Agent updates > Build a new version now asks "Build on GitHub" or "Build on my build host". A build host is a Linux machine you control (Docker + git) running the Core script `endpoint-agent/scripts/build-host.sh` from a timer. It only makes outgoing requests; this server needs no compiler and accepts no inbound connection to the host.
- **Local build section.** Add build host (the token is shown once with a copy button, the exact config file and install command with this server's address), the host list (status dot, last seen, enable / disable / new token / delete), "Build on this host" (version, branch or tag, optional publish when built with the ring and rollout), the job list with live progress, the log tail of a failed build, Cancel, and Publish for a build that stopped at "Built, not published".
- **Server rules.** The token authenticates only the four build endpoints (stored as a salted hash, compared in constant time, revocable), every call is rate limited and audited. Uploads are chunked (1 MiB), land in a random-named per-job quarantine folder under fixed file names, with per-file and per-job caps; the server re-hashes everything, checks the manifest and SHA256SUMS, runs the existing executable / architecture / MSI validators, checks the version string inside both executables, and only then publishes through the same code as the upload form. A job expires after 60 minutes without a status call; a verified build nobody publishes is removed after a day.
- Tests: `tests/endpoint_agent_build_host.php` (a mock build host against the real endpoints), `tests/endpoint_agent_build_host_ui.php`, browser smoke `tests/browser/rmm_buildhost_smoke.mjs`; the real Core script was also run end to end against a scratch install.

## [26.10.56] RivetIT — Administration > Endpoint agent is now tabs (no database change)

**Deploy notes:** pull this tag; nothing else (no database update, no RivetCore change, no new setting).

- **Eight tabs instead of one long scroll.** Overview (status, the main switch and defaults, devices waiting for approval, devices), Agent updates (the GitHub list and Build a new version, agent binaries, MSI template, per-department installer, rings), Checks (the plain-language check schedule), Remote and Mesh (remote tools, file transfer, MeshCentral and a button to the setup page), Inventory and logs (software inventory, log collection, scale, partitioning, external store), Patching, Software deployment, Security and policy (CA certificate, coexistence policy, policies/scripts/alerting, signing key, enrollment tokens). Every card, form, field name and handler is unchanged; only where it is printed moved. The one-time enrollment token and the deployment commands still show above the tabs, whichever tab you are on.
- **Accessible.** A real tab list (`role=tablist/tab/tabpanel`, `aria-selected`, `aria-controls`), Left/Right/Home/End move between tabs, and the bar scrolls sideways on a phone. Without JavaScript every part is shown one after the other, as before.
- **The address remembers the tab.** `#tab-checks` opens Checks, and every old card anchor (`#inventory`, `#mesh`, `#binaries`, `#tokens`, the wizard's return links and the links from other pages) opens the tab that now holds it. A Save returns to the tab it was pressed in (each form posts a hidden `ea_tab`; a plain redirect goes back to `#tab-...`).
- **Amber dots** on a tab when something needs attention: Overview (the service is off, the state file does not match, devices wait for approval), Agent updates (no agent published), Remote and Mesh (MeshCentral not set up), Security and policy (no usable enrollment token). The dot has a tooltip and a screen-reader text.
- **The settings form now spans tabs.** The check schedule and the CA certificate / coexistence fields sit in Checks and Security and policy but still belong to the one "Service and defaults" form (HTML `form=` attribute), so one Save writes the same fields as before; each of the three tabs has its own Save button.
- Tests: `tests/browser/rmm_eatabs_smoke.mjs` (13 checks in Chromium); `tests/rmm_ui.php`, `tests/rmm_ui_meshwizard.php`, `tests/endpoint_agent_feed.php` and `tests/endpoint_agent_build.php` updated or re-run. Files: `includes/rmm_ea_tabs.php`, `js/rmm_ea_tabs.js`, `js/rmm_check_schedule.js` (finds its form by id), `admin/settings_endpoint_agent.php`, `admin/post/settings_endpoint_agent.php`.

## [26.10.55] RivetIT — Build a new agent version from the Agent updates card (DB 2.6.176)

**Deploy notes:** back up the database, pull this tag, then run the updater (`scripts/update_cli.php --update_db` or Administration > Update): **DB 2.6.175 to 2.6.176** creates one small table (`endpoint_agent_build`, `CREATE TABLE IF NOT EXISTS`, nothing existing is touched). No new RivetCore. For "publish when built" to work while nobody has the page open, add the five-minute job (new installs get it from `deploy/install.sh`; existing installs add one line to their cron.d file: `*/5 * * * * www-data /usr/bin/php <app>/cron/agent_build_check.php >> <a log file that exists and www-data can write> 2>&1`). It exits at once when no build is running. Nothing else to configure: without a GitHub token the box still works as a guided link to GitHub.

- **Build a new version (Administration > Endpoint agent > Agent updates).** New box in the card. The version is filled with the latest known version plus one patch (0.9.1 gives 0.9.2); **Build** asks GitHub to run the `endpoint-agent.yml` workflow of the configured repository on `main` (`POST /repos/<repo>/actions/workflows/endpoint-agent.yml/dispatches`, `{ref:"main", inputs:{version}}`), which builds the Windows and Linux agents and the MSI and creates the release `agent-v<version>` (a suffix such as `-rc1` makes it a pre-release). The server refuses a malformed version, one that already exists (the release list is read again first) and one lower than the latest, and allows one build at a time.
- **Live progress.** queued / building / built / failed with a link to the run on GitHub (built here from the repository and run number), updated every ten seconds while the page is open (the server asks GitHub at most every eight seconds). When the release appears it is in the list below with the usual **Publish** (ring and rollout). An optional **Publish automatically when it is built** (ring, rollout, current, offer chosen when the build is started) is carried out by the card's poll or by `cron/agent_build_check.php`, once, as the user who started the build (RmmAdmin still checks the publish permission).
- **GitHub token, kept safe.** A fine-grained token with only Actions read and write on the one repository, saved through the settings vault (`encryptSetting`, v3 envelope bound to its own context) in `endpoint_agent_build`; never displayed again, never in a form value, an answer, a flash message, an audit line or a log; **Test token** and **Remove token** buttons; replaced by saving a new one; removed automatically when the release repository is changed. Sent only to `api.github.com`, only on the first request of a call, and a redirect of such a call is refused. A plain "How to create the token" guide is in the box. Administrator only, CSRF-checked, every action audited (`Agent Build Started / Refused`, `Token Saved / Tested / Removed`, `Auto Publish`).
- **No token: still useful.** The box shows **Start the build on GitHub** (opens `https://github.com/<repo>/actions/workflows/endpoint-agent.yml`) and three plain steps: Run workflow, type the suggested version, come back and press Check for updates.
- **Tests.** `tests/endpoint_agent_build.php` (new, 162 checks: versions and hostile versions, the token vault and its refusals, the exact dispatch request, every GitHub failure, SSRF and token confinement, run follow-up, publish-when-built including every failure path, handler CSRF and roles, escaping, old schema, the cron script); `tests/support/mock_github.php` serves the Actions endpoints (no network); `tests/endpoint_agent_migration.php` covers DB 2.6.176 and replays; `tests/browser/rmm_agentbuild_smoke.mjs` drives the real page in Chromium (token save, build, live progress, automatic publish, failure, remove token, phone width).
## [26.10.54] RivetIT — Create installer is obvious, and a step-by-step Remote access (MeshCentral) setup page (no database change)

**Deploy notes:** no DB change (DB stays 2.6.175), no new RivetCore, no new setting, no wire change. Pull this tag; nothing to run.

- **Create installer.** The RMM dashboard and the Agent fleet page have a primary **Create installer** button in the header (it opens Add device / Build installer). Without the right the button is still there, muted, and a notice under the header names what is missing: the RMM module switched off, or the "RMM token manage" permission (`rmm.token.manage`). When no Windows agent is published the notice says so and links an administrator to Administration > Endpoint agent > Agent updates; with an agent but no MSI template a small hint says only the .exe is available. The Add device dialog has a **Create installer** button to the full page, and the installer page's refusal names the permission.
- **Remote access (MeshCentral) setup** (Administration > Settings, search "mesh", a link in the Endpoint agent header, and **Set up remote access** on a device page when Mesh is not configured). Five numbered steps with a live green tick or amber state: 1 connect the server (address, domain, login-token key and how to create it, Save and test connection, a live "MeshCentral answered" check), 2 create the device group and paste its download address or id, 3 trust (public certificate: nothing to do; private: Read it from the server, Use this pin, Save), 4 tick "Also install the MeshCentral agent" in the installer, 5 test Remote on an enrolled device (counts and links). Every field has a one-sentence explanation. Troubleshooting: Remote lands on the Mesh home page, device not mapped, agent not installed, certificate errors.
- **Nothing new underneath.** Saves are RivetCore `RmmAdmin::saveMesh` (each step sends only its own fields, the login key and the group id are never printed back), the connection test and certificate reading are Core's `MeshService`. Files: `includes/rmm_mesh_wizard.php`, `admin/settings_mesh_wizard.php`, `admin/post/settings_mesh_wizard.php`, `js/rmm_mesh_wizard.js`; `includes/rmm_installer.php` (gate, button, notice).
- **Tests.** `tests/rmm_ui_meshwizard.php` (button and notices per role, module off, nothing published; the wizard per step, role matrix, hostile input, CSRF, secrets), `tests/browser/rmm_meshwizard_smoke.mjs` (Chromium over CDP).

## [26.10.53] RivetIT — Plain-language check schedule: no more typing JSON in the RMM forms (no database change)

**Deploy notes:** no DB change (DB stays 2.6.175), no new RivetCore, no new setting. Pull this tag; nothing to run. Stored check lists, policies and Mesh corrections keep working as they are and open in the new forms.

- **Check schedule (Administration > Endpoint agent).** The "Check schedule delivered to agents (JSON)" box is gone. In its place: three ready-made sets (**Recommended**, **Light**, **Strict**), **Restore defaults**, and plain options, each with a switch and a one-line explanation: **Low disk space** (warn below 5 / 10 / 15 / 20 % free, critical at half), **Waiting for a restart**, **Important services stopped** (tick from a checklist of common Windows and Linux services, or add your own by name) and **How often to check** (5 / 15 / 30 minutes or hourly). A one-line summary ("5 checks every 15 minutes"), plain-language messages that appear as you type, and a collapsed, read-only "what will be delivered" view (including the technical definitions that get signed). **Your own scripts** sit behind a collapsed *Advanced: run your own script* section, off by default, with a warning and the limits (8 KiB, at most 1 minute).
- **The server builds the check list; the browser never sends one.** `includes/rmm_check_schedule.php` turns the options into the same check definitions as before (same fields, same signing per device through RivetCore, nothing in the signed output changed) and RivetCore's own validator checks the result again. Unknown fields, wrong types, injection attempts and oversize values are refused with a plain sentence and **nothing is saved**. A raw `checks_json` field posted by a client is no longer read at all. The live preview (`cs_preview`) is administrator-only and CSRF-checked and saves nothing.
- **Backward compatible.** An install that never edited its checks shows the built-in set (disk, restart, event log service) and keeps its keys and timing ("keep the current timing" when they differ). Checks the options cannot express (a CPU check, thresholds, a service that should be stopped, a second disk) are listed in words as *Other checks set up earlier*, are kept exactly as stored, and can be removed with a tick-box. The agent only reads `expected`, `warn_free_pct` and `fail_free_pct` for these checks; RivetCore's built-in list names `expect`, `warn_pct` and `fail_pct`, which the agent ignores (it applies 20 % / 10 % free). The new form writes the names the agent really uses, with the same effect on the device.
- **Other forms that took JSON, converted the same way.** Tactical RMM check policies (`agent/rmm_checks.php`): the "Extra Parameters (JSON)" box is now plain fields per kind of check (drive, address to ping and failure count, service name and restart, event log options) and the interval is a drop-down in minutes; the handler builds the stored settings and no longer reads a raw `check_params`. RivetCore policies (`includes/rmm_pol_ui.php`): the older check types (service, disk, restart, script) have plain fields instead of "Extra settings (JSON object)". MeshCentral (`includes/rmm_mesh_cards.php`): "Agent id corrections (JSON)" and "Install argument corrections (JSON)" are one box per platform (placeholders show the built-in values).
- **Not converted, on purpose:** the Google/Firebase service account JSON boxes (Administration > Notifications and Integrations) are a credential file pasted from Google, and the Automation test page's synthetic event is a developer test tool; neither is an RMM setting.
- **Installer page is easier to find.** The Agent updates card and the Agent fleet page have an **Add device / Build installer** button (the Endpoints menu entry is unchanged).
- **Tests.** `tests/rmm_check_schedule.php` (new: translation and round trips, every refusal, hostile input, preview endpoint, CSRF and role checks, signed output verifying against the instance key, Restore defaults, kept checks, policy and Tactical parameter builders), `tests/browser/rmm_checks_smoke.mjs` (new, real browser), and the existing `endpoint_agent_authz`, `rmm_ui` (policies) and `rmm_ui_rc13_mesh` suites updated to the new forms.

## [26.10.52] RivetIT — Agent updates from GitHub, Add device / Build installer, "Install now" made explicit, DB 2.6.175

**Deploy notes:** back up the database, pull this tag, then run the updater (`scripts/update_cli.php --update_db` or Administration > Update): **DB 2.6.174 to 2.6.175** creates two small tables (`endpoint_agent_feed`, `endpoint_agent_linux_assets`, both `CREATE TABLE IF NOT EXISTS`, nothing existing altered). No new RivetCore (stays on 1.0.0-rc.21), no nginx change, no config change. Until the updater has run the new card says "run the database update" and the rest of the page works as before. Nothing contacts GitHub until an administrator presses **Check for updates**.

- **Agent updates card** (Administration > Endpoint agent). Lists the `agent-v*` releases of the public GitHub repository `TheTractorHacker/rivet-core` (configurable; another repository needs a confirmation and is audited): version, pre-release flag, date, files, whether it is already published here, and **how many enrolled devices run that version**; a **New version available** badge; **Check for updates** (cached 15 minutes, ETag, rate limit and offline handled in words, the saved list stays). **Publish** (ring dropdown, rollout slider, "use for new installers", "offer to enrolled agents"; the Pilot ring is preselected when a pilot device exists) downloads the Windows x64 and ARM64 agents and the MSI template with a progress list and stores them through the existing `RmmAdmin::uploadBinary()` / `uploadMsiTemplate()` code (same validation, size cap, `rmm.binary.publish` check and audit as the upload forms and `scripts/endpoint_agent_publish.php`), **after checking every file against the release's `SHA256SUMS` / `SHA256SUMS.msi`** (and GitHub's digest): a mismatch, a missing checksum or a different size stores nothing and is audited. The Linux files (`install-linux.sh`, binary, `.tar.gz`, `.deb`, `.rpm`) are recorded with their SHA-256 for the Linux installer. SSRF-safe: only `api.github.com` and `github.com` (the file address is built here, never taken from the API answer), redirects only to GitHub's asset hosts over https, resolved and pinned, no private addresses, size caps, timeouts. Checksums come from the same repository, so they protect against a damaged download, not against an untrusted repository.
- **Add device / Build installer** (new page, Endpoints menu). One place for the department, the platform (Windows x64 / ARM64, Linux x64 / ARM64) and: the stamped **.exe**, the stamped **.msi**, the **silent-install commands** (PowerShell; `msiexec`, the MSI downloader, properties and uninstall) and the **Linux command**, with copy buttons and the recorded `.deb` / `.rpm` / `.tar.gz` links with their SHA-256. The Add device dialog is unchanged and links to the page.
- **The Linux command is one command.** It used to say "unpack the release tarball first". With the Linux files recorded it now downloads `install-linux.sh` and the agent, checks both against the recorded SHA-256 (exit 65, nothing installed, on a mismatch) and installs. **Fixed:** a Linux command could not be made on a server with no Windows agent published (Core's issue step demanded one that Linux never uses).
- **"Install now" on one device never needed the global live-install switch; now it says so.** The Patches tab button is **Install now** and the Software tab's is **Install / remove now**, each with the per-action confirmation box and dialog and the audit entry, and each says that the Administration switch only lets the scheduler install by itself on many devices. The two Administration cards say the same. The code path is unchanged (Core reads `patch_live_install` / `software_live_install` only in its scheduler); the tests now lock it: with the switch off a technician installs on one device, audited once, and the scheduler still queues only dry runs.
- **Tests.** `tests/endpoint_agent_feed.php` (new, mock GitHub `tests/support/mock_github.php`: URL policy, redirects, caps, ETag, rate limit, offline, pagination, hostile release data, every publish refusal, a good publish through Core, the Linux command executed with stand-ins, the handler for roles/CSRF/hostile input/escaping/old schema; with `FEED_REAL_DIR` it publishes the REAL agent-v0.9.1 files served by the mock), `tests/rmm_ui_addevice.php` (the page, `windows_commands`, the Linux action, and the stamped `.exe` and `.msi` whose token really enrolls a device once), the 2.6.175 migration and replays, `tests/browser/rmm_agentfeed_smoke.mjs` (22 checks in Chrome). The existing installer-dialog, patch and software tests pass (their "Install for real" / "Run for real" button texts were renamed).

## [26.10.51] RivetIT — RivetCore 1.0.0-rc.21: software deployment (RMM Phase 5), DB 2.6.174

**Deploy notes:** back up the database, pull this tag, `composer install --no-dev` (RivetCore **1.0.0-rc.21**), then run the updater (`scripts/update_cli.php --update_db` or Administration > Update): **DB 2.6.173 to 2.6.174** runs Core migration `0029_rmm_software_deploy` (eight new tables: `rmm_software_hosts`, `rmm_packages`, `rmm_package_versions`, `rmm_package_assignments`, `rmm_package_installs`, `rmm_package_history`, `rmm_package_jobs`, `rmm_deploy_state`; additive, idempotent, nothing existing altered, no row inserted). No cron change (the minute cron's housekeeping already runs the deployment scheduler while the switch is on). Software deployment is **off by default**: nothing is stored, scheduled or sent until an administrator turns it on under Administration > Settings > Endpoint agent > **Software deployment**, lists an installer host (Windows only), adds a package and a version, and assigns it. **Live installs by schedule are a separate, acknowledged and audited switch that stays off**: until it is on the scheduler only queues dry runs. To use it, publish an agent built from RivetCore rc.21 (it announces `software:detect` / `software:install`; older agents are never offered a software job and keep working). Roll out to a pilot ring first and read a dry run before any real install: **the Windows paths (MSI, EXE, the hash-pinned download, the Uninstall-registry reads) have never been run on a real machine**; Linux apt is proven end to end on a container with real systemd; dnf and yum are fixtures only.

- **Software tab of the asset page.** The device's deployment block sits above the existing software inventory: per assigned package the expected action and version, the state (compliant, scheduled, pending, failed, missing, still present, not detected yet), what is installed, the last attempt, **Detect now**, **Dry run**, **Install...** and **Remove...** (a form with a package, a confirmation box that keeps **Run for real** off until ticked, and a dialog) and the install history. The block explains why nothing happens for an older agent.
- **Software catalog** (Endpoints menu). Packages (on/off, **second person** flag), their **immutable versions** (apt or dnf package name; msi or exe with https address, SHA-256, size, product code or silent arguments and a detection rule), retire/restore, and the **allowed installer hosts** (administrators only, exact host names). Lowering a package's second-person flag needs the administrator grant (a catalog manager can only switch it on). A refused form comes back with what you typed.
- **Software assignments.** Assign a package (optionally one version) to everyone, a department, a site, a group, a tag or one device; the ring explanation (a device's ring is the ring of its patch policy; its delay is added before a package is due, shown as *scheduled*); requests that wait for a second person with Approve / Reject / Cancel. Removing an assignment uninstalls nothing, and says so.
- **Software report.** Deployed against expected by package, department, ring or device, with filters and a **CSV download** (a cell that starts with `= + - @` carries a leading apostrophe). The ordinary Approvals page lists these requests with kind **Software**.
- **Nothing the agent runs is typed in RivetIT.** The forms carry ids and the choice install / remove / dry run; the address, hash, arguments and package name of a job are rebuilt by Core from the catalog row. A test posts a dry run with a hostile address, hash, package name and arguments and checks none of it reaches the job.
- **Abilities.** `rmm.software.view` (like `rmm.device.view`), `rmm.software.manage` (like `rmm.job.run_saved`: module_rmm_scripts level 2; catalog, detection, dry run) and `rmm.software.deploy` (assignments and a real install or removal: level 3, never a module-only login). Administrators and Technician roles keep every capability; a level 2 script technician edits the catalog and dry-runs but cannot deploy, a viewer and a module-only login read only. The host list stays administrators only.
- **Administration.** A Software deployment card with the switch (Core's cost text), five limits and the live-install switch with its acknowledgement; switching live installs on is written to the audit log with the name. The three `rmm.deploy.*` events are in the event picker (32 `rmm.*` events). The REST routes (`endpoint_devices/{id}/deployments...`, `software_packages`, `software_assignments`, `software_hosts`, `software_report`) work with technician tokens with no routing change.
- **Tests.** `tests/rmm_ui_rc21_software.php` (pages, handler, CSV and REST over HTTP with a simulated device: catalog, hostile versions, immutability, hosts, assignments, detection, dry run, real run, removal, failure, two-person approval of assignments and runs, the scheduler's dry-run-first behaviour, report, CSV formula guard, abilities, department scope, escaping, CSRF), the 2.6.174 migration and its replays in `tests/endpoint_agent_migration.php`, the three abilities in `tests/core/EndpointAccessPolicyConformanceTest.php`, `tests/browser/rmm_rc21_software_smoke.mjs` (real browser). Docs: `docs/ENDPOINT_AGENT.md` section 16.

## [26.10.50] RivetIT — RivetCore 1.0.0-rc.20: patch management (RMM Phase 4), DB 2.6.173

**Deploy notes:** back up the database, pull this tag, `composer install --no-dev` (RivetCore **1.0.0-rc.20**), then run the updater (`scripts/update_cli.php --update_db` or Administration > Update): **DB 2.6.172 to 2.6.173** runs Core migration `0028_rmm_patching` (eight new `rmm_patch_*` tables, additive and idempotent, nothing existing altered). No cron change (the minute cron's housekeeping already runs the patch scheduler while the switch is on). Patch management is **off by default**: nothing is scanned or stored until an administrator turns it on under Administration > Settings > Endpoint agent > **Patch management** and a device with the new agent reports. To use it, publish the agent **0.8.0** (it announces `patch:scan` / `patch:install`; older agents are never offered a patch job and keep working). Roll out to a pilot ring first and read a dry run before any real install: **the Windows install path has never been run on a real machine** (the Windows scan has, read only; Linux apt is proven end to end; dnf, yum and zypper never ran on a real host). Live installs by schedule are a separate, audited switch that stays off until you turn it on.

- **Patches tab on the asset page.** Last scan and manager, missing updates with kind, severity, size, restart and status, filters, tick boxes with **Approve / Decline / Dry run / Install**, the effective patch policy of the device (ring, approval, install window, restart), install history. A real install needs its own confirmation box and dialog; a restart afterwards another confirmation and the restart grant.
- **Patch compliance** (Endpoints menu). Devices, compliant percentage, not compliant (a critical or security update missing longer than the overdue limit), never scanned, scan out of date, restart pending, failed installs, by department, site or group, the devices to look at (linked to their Patches tab) and the ring distribution.
- **Patch approvals.** Every update the fleet is missing, one row per update id, approve or decline across a department (nothing is installed by approving); requests that wait for a second person, with Approve / Reject / Cancel. The ordinary Approvals page lists these requests as "Patch updates" too.
- **Patch policies.** Policies (ring, manual or automatic approval with days per kind, installs by schedule, a daily or maintenance-window install window with a time zone, restart policy, longest install, second person for manual approvals), where each applies (everything, department, site, group, tag, device, priority, enforce), rings (a ring is only a delay) and approval rules. A form refused by Core comes back with what you typed.
- **Abilities.** `rmm.patch.view` (like `rmm.device.view`), `rmm.patch.manage` (like `rmm.job.run_saved`: module_rmm_scripts level 2) and `rmm.patch.install` (a real installation: level 3, not a module-only login). Administrators have all three. Nothing existing changes for Administrator and Technician roles; a level 2 script technician approves and dry-runs but cannot install, a viewer reads only. Rings and patch policies need access to every department (Core); a user limited to some departments manages approval rules for their own.
- **Administration.** A Patch management card with the switch (Core's cost text), the six limits and the live-install switch with its acknowledgement. The five `rmm.patch.*` events are in the event picker (29 `rmm.*` events). The REST routes (`endpoint_devices/{id}/patches...`, `endpoint_devices/patches...`, `endpoint_devices/patch_policies...`) work with technician tokens with no routing change.
- **Tests.** `tests/rmm_ui_rc20_patching.php` (pages, handler and REST over HTTP with a simulated device: scan, approve, decline, dry run, install, two-person approval, policies, rings, rules, abilities, department scope, escaping, CSRF), the 2.6.173 migration and its replays in `tests/endpoint_agent_migration.php`, the three abilities in `tests/core/EndpointAccessPolicyConformanceTest.php`. Docs: `docs/ENDPOINT_AGENT.md` section 15.

### Incoming (IMAP) and outgoing (SMTP) mail providers no longer change each other

- The Settings > Mail "Connect Microsoft 365" flow belongs to the incoming (IMAP) card, but its callback set **both** `config_imap_provider` and `config_smtp_provider` to Microsoft 365. On a tenant with SMTP AUTH disabled that silently stopped all outgoing mail (ticket notifications failed with "SmtpClientAuthentication is disabled for the Tenant"). The callback now sets the IMAP provider only and says outgoing settings were not changed. `tests/mail_provider_independence.php` fails if any settings update ever sets both providers together.

### Shared mailboxes: "Connect as a shared mailbox" (Mail.ReadWrite.Shared)

- A Microsoft 365 **shared mailbox** opened through a person's own account can be read with `Mail.Read.Shared` but not changed: the parser connected and then failed with "could not find or create the ITFlow mail folder" because marking read, moving and creating folders in a shared mailbox need `Mail.ReadWrite.Shared`. Admin > Mailboxes > edit now has **Connect / Reconnect as a shared mailbox**, which also requests that scope (ordinary mailboxes keep the narrower consent). Sign in as the person with Full Access to the shared mailbox.

### Cron Manager: "Schedule log: 10 days ago" no longer looks like a dead job

- The Cron Manager showed the modification time of a job's log file as "Schedule log", but quiet jobs (the mail queue) print nothing when idle, so a healthy every-5-minutes job read "10 days ago". The label is now "Last log output" with an explanation, and the mail queue job also shows what matters: how many emails are waiting or failed and when the last one was sent.

### Test email greeted everyone as "Chap"

- Admin > Mail settings > Send test email always set the recipient name to the hardcoded "Chap" (a leftover from the original ITFlow code). It now uses your own name when you send the test to your own address, and the address itself otherwise.

## [26.10.49] RivetIT — RivetCore 1.0.0-rc.19 (first Windows run: eight defects fixed)

**Deploy notes:** back up the database, pull this tag, `composer install --no-dev` (RivetCore **1.0.0-rc.19**). **No database change** (DB stays 2.6.172; rc.19 has no Core migration) and no cron change. After the update: publish the agent **0.7.1** from the Agent page and rebuild the MSI template with it, then install the starter pack's update (pack **1.0.1**) from the Starter pack page.

- **Alerting tab: thresholds for policy checks.** The threshold endpoints (`GET`/`PUT endpoint_devices/{id}/checks/{key}/thresholds`) answered `404` for every check a policy delivers (the whole starter pack), so the asset page Alerting tab showed no editor for them and an override could not be saved. Core now also looks in the device's effective policy; the editor renders and an override saves for a policy-defined check.
- **Starter pack 1.0.1.** `battery-report`, `defender-status`, `defender-update-signatures` and `disk-health` print `unknown` / `n/a` / a note instead of Windows sentinel values (71582788 minutes, 65535 days, a bare `/`).
- **Agent 0.7.1 (Windows), found by running the agent on a real Windows 11 machine:** a junction inside an allowed file-transfer folder could reach files outside it (fixed; update agents 0.6.0 and older if file transfer is on, it is off by default); scripts that call `ping`, `whoami`, `w32tm` and similar failed or reported success with empty sections (the job environment lacked `PATHEXT`, `COMPUTERNAME`, `ComSpec`); PowerShell error output arrived as `#< CLIXML` XML; `proc_kill` reported success before the process ended; service checks failed with "Access is denied" on `Dnscache` and `mpssvc`; the `av` check now accepts a third-party antivirus Windows Security Center lists as on. Full evidence: RivetCore `docs/rmm/WINDOWS_VERIFICATION.md`.
- **Tests:** `tests/rmm_ui_p23_c_alerting.php` (a policy with a thresholds check assigned to a device through the real handler: the thresholds API answers, the Alerting tab renders the editor, an override saves, shows and clears; a check no list or policy defines, and a device the policy does not reach, are still refused). The test fails on rc.18 and passes on rc.19.

## [26.10.48] RivetIT — the Remote button finds the device (MeshCentral node ids)

**Deploy notes:** back up the database, pull this tag, `composer install --no-dev` (RivetCore **1.0.0-rc.18**), then run the database update (Administration > Updates or `php scripts/update_cli.php --update_db`). **DB 2.6.172**: Core migration `0027_rmm_mesh_node_ids` rewrites the stored MeshCentral node ids to one form (data only, no schema change, idempotent). No cron change.

- **Bug fixed: Remote opened the MeshCentral home page instead of the device.** MeshCentral finds a device by its 64-character id (`...?viewmode=11&gotonode=<64 characters>`), but the agent reports the same 48 bytes as 96 hex characters and the link carried `node//<hex>`. The link is now `<mesh>/?login=<token>&gotonode=<64 characters>&viewmode=11&hide=31`; every stored form (hex, 64 characters, `node//` either) is converted when the link is built, so it works even before the database update.
- **Paste whatever you have.** The MeshCentral node field (Remote card, legacy device page) accepts the address bar of the device in MeshCentral, `node//...`, the 64 characters after `gotonode=`, or 96 hex characters, and shows `node//` plus 64 characters. Help text: "In MeshCentral open the device and copy the address bar, or paste the node id."
- **Same node, one mapping.** An agent that reports the node in hex and a hand-typed 64-character id are the same node: conflict detection compares them as such.
- **Not verified on a live MeshCentral** with this exact link; the shape is the one MeshCentral shows in its own address bar. See RivetCore's `docs/rmm/REMOTE_AND_LOGS.md`.
- **Tests:** `tests/rmm_ui_p68_remote.php` (the launch URL carries the 64-character form for a device whose stored id was hex, on every view; a pasted address is saved canonical), `tests/rmm_ui.php` (field help), `tests/endpoint_agent_migration.php` (DB 2.6.172 step), `tests/browser/rmm_rc17_remote_smoke.mjs` extended.

## [26.10.47] RivetIT — the Remote button opens the remote screen in a new tab

**Deploy notes:** back up the database, pull this tag, `composer install --no-dev` (RivetCore **1.0.0-rc.17**), then run the database update (Administration > Updates or `php scripts/update_cli.php --update_db`). **DB 2.6.171**: Core migration `0026_rmm_mesh_hide` adds two columns to `endpoint_agent_mesh_settings` (`mesh_hide` default 31, `mesh_hide_tools` empty); nothing else is touched. No cron change.

- **No MeshCentral screens around the session.** The Remote button used to land on MeshCentral's own interface (header, device list, tabs). The URL now carries MeshCentral's `hide` parameter, as Tactical RMM's "Take control" does: the default `hide=31` hides the masthead, top bar, footer, tab titles and the left bar with the device list, so only the device view is left. From MeshCentral's page source: bit 1 masthead, 2 top bar, 4 footer, 8 titles, 16 left bar, 32 back button.
- **It opens in a NEW tab, reliably.** Browsers block a tab opened after an asynchronous request, so the tab could silently fail to open. The click now opens a blank tab immediately and sends it to the session when the launch call answers. If the launch fails the blank tab is closed and the reason is shown; if the browser refuses the tab an **Open remote session** link appears instead. A tab from an earlier launch is never reused (each launch has its own login token). Same for the Remote tab (Desktop, Terminal, Files), the legacy device page and the Tactical asset page.
- **Settings.** Administration > Endpoint agent > MeshCentral: **Hide MeshCentral interface elements** (0 to 255, default 31; 31 = only the remote screen, 0 = the full MeshCentral and the old URL) and an optional value for Terminal and Files (empty = same; 0 allowed). Only shown once the database update has run.
- **MeshCentral does not connect by itself.** From its source, nothing in the URL starts the connection: the new tab shows the Desktop view with MeshCentral's **Connect** button; click it once. The card says so.
- **Not verified on a live MeshCentral.** The `hide` bits come from MeshCentral's page source (default.handlebars); the smoke runs against a mock Mesh server. See RivetCore's `docs/rmm/REMOTE_AND_LOGS.md`, "The Remote button", for the test to run on yours.
- **Tests:** `tests/rmm_ui_p68_remote.php` (default hide on every view, the form, per-view values, 0 equals the old URL, refusals, a technician cannot change it, the helper is linked before the page scripts and nothing opens a tab after the async answer), new browser smoke `tests/browser/rmm_rc17_remote_smoke.mjs` (10 checks: a tab exists before the launch answers, the final URL has `login`, `gotonode`, `viewmode=11` and `hide=31`, the tab cannot reach its opener, every click opens its own tab, the popup-blocked link, a failed launch closes the tab, hide 0, Terminal and Files, the admin card).

## [26.10.46] RivetIT: ManageEngine MDM on-premises and MSP, phones and tablets in Assets

**DB 2.6.170** (idempotent, additive: `ADD COLUMN IF NOT EXISTS` on the integration's own tables only; the nearly full `settings` table is untouched; every default keeps an existing connection behaving as before: cloud edition, no asset creation, no retirement). Builds on the cloud-only ManageEngine MDM sync of 26.10.45 and earlier; there is still one inventory (Infrastructure > Assets). Setup, field mapping and every docs-only assumption: `docs/MANAGEENGINE_MDM.md`. **The on-premises edition, MSP mode and the asset writes of this release have not been run against a real ManageEngine server** (local mock only); a first live run of the cloud edition happened before (see the `is_removed` fix below) and corrected one response shape.

- **On-premises edition**: server address plus API key in the `Authorization` header only (stored encrypted, never shown or logged), an **expiry date** the administrator enters with a notification 30 days before and when expired, Test connection (shows the device count). The server address is vetted by RivetCore's URL policy like a webhook URL: https only, public addresses, plus the networks listed under Administration > Webhooks > Allowed internal networks for a server on a private LAN; loopback, link-local and metadata addresses never; the connection is pinned to the vetted address. Optional TLS verification off for a trusted self-signed certificate. Plain http is accepted only to loopback behind an explicit test constant.
- **MSP edition** (either edition): customers are listed and each one's devices fetched with the `X-CUSTOMER` header; each customer name goes through the shared **Client mapping** queue (saved mapping, exact department name, ignore, or wait as needs mapping). A default department catches the rest.
- **Client**: `MdmClient` interface + `ManageEngineMdmClient` (cloud OAuth and on-premises key), response size cap (8 MB), pagination with a page cap, 429 / 5xx backoff, 401 handling per edition (no refresh loop for a key), no logging.
- **Assets**: match order existing link, serial, IMEI, UDID, then a unique same-named asset in the device's department; a device matching nothing creates a **Phone** or **Tablet** asset (Laptop / Display / Other by platform) when *Create and maintain assets* is on (new connections; upgraded ones keep it off, and with it off a sync writes nothing on an asset exactly as before). With it on, make, model and OS go through `asset_sync_state` (a human edit is never overwritten) and the user becomes the contact when exactly one contact of the department has the e-mail (the Intune rule).
- **Stale devices** (off by default): archive an asset whose MDM device is gone or removed for N days (never a merely quiet device, never an RMM-managed asset), into the existing review queue; restored automatically when the device returns.
- **Recovery sync watch**: the MDM sync is registered (source `mdm`) with its own expected interval (the connection's sync interval); failed runs, including a refused server address, always write a `mdm_sync_log` row. Mute / interval override / Forget history work.
- **UI**: the Endpoints menu group is now **Managed devices** (label only; ids, URLs and permissions unchanged) with **Mobile devices**: compliance, department, platform, last-contact-older-than-N-days filters, search, review list with the needs-mapping reason; the asset card shows owner type, enrolled date, customer and a console link; a settings form with an edition switch. Permission: `module_client` reused (documented), no new module.
- **Security**: `api_key_enc` added to the rewrap registry; new `tests/crypto_registry_scan.php` fails when any `*_enc` column in `db.sql` or the migrated schema is neither registered nor explicitly excluded.
- **Tests**: new `tests/manageengine_mdm_onprem.php` (93 checks), `tests/crypto_registry_scan.php`, `tests/browser/mdm_smoke.mjs`; `_web.php` +46, mock extended (on-prem key, MSP customers, malformed and oversized bodies). Fixed a baseline bug in a client test (`array_unique` key order).
- **Not verified**: no live on-premises or MSP server; the MSP customer-list path, the on-premises 401 behaviour, key permission names, per-device console URL and an API version field are not documented (see the doc's list).

### Also in this release (previously unreleased, merged from beta)

The mapping options below were built in parallel (DB 2.6.169); the on-premises / MSP step above is therefore **DB 2.6.170**, gated on 2.6.169. The two work together: the always-on writes above (make, model, OS through `asset_sync_state`, contact only when exactly one contact matches) never overwrite a person's edit; the options below are the opt-in extras (user-to-contact table, mapping screen, field mapping that may write or overwrite) and stay off until an administrator turns them on.
### ManageEngine MDM: devices were all skipped as "removed"

- First live sync found ManageEngine sends `is_removed` as the string `"false"`; the sync tested it with `empty()`, so every device counted as removed and was skipped (4 devices seen, 0 linked, 0 needing review). It now reads the flag as a real boolean (`"false"`, `"0"` and missing mean not removed). `tests/manageengine_mdm_is_removed.php` covers it.

### ManageEngine MDM: mapping options (user to contact, device to asset screen, field mapping), DB 2.6.169

Three owner-chosen mapping features for the ManageEngine MDM integration. **Everything is off or non-destructive by default**; a sync with no saved options behaves exactly as before and still never writes an asset field. Details and safety defaults in `docs/MANAGEENGINE_MDM.md` ("Mapping options").

- **MDM user to contact.** Device users (the `user_name` / `user_email` the sync already reads) are listed under Endpoints > MDM Devices > **Users to contacts** and auto-mapped to a contact when exactly one live contact has that e-mail (exact, ignoring case; department narrows duplicates). The rest wait in **Needs mapping**, where a person picks the contact with a search-as-you-type picker (narrowed to the department of the user's device; the server enforces the same rule) or marks the user ignored. New switch **Assign contact from MDM user** (default off) fills an **empty** asset Assigned To, never overwrites unless "overwrite" is also switched on, only with a contact of the asset's department, and records assignment history through `AssetAssignmentService`. Also from **Assign contacts now** (with a preview) and a button on the asset's MDM panel.
- **Mapping screen** (Endpoints > MDM Devices > **Mapping**): every device (linked, unmatched, ignored) with its asset, search and filters, per-row Link / Re-link / Unlink / Ignore / Restore, bulk actions on selected rows, and **Propose matches** (loose serial and name similarity; suggestions only, never applied). One asset can have only one MDM link: a conflict is explained and **Replace an existing link** moves it (the old device returns to the review list). Unlink now keeps the device in the review list. A department-scoped non-admin is refused on every action, single and bulk, and each asset a row touches is access-checked again.
- **Field mapping** (Integrations > Device Sync > Mapping options): a table of MDM fields against "Show in the MDM panel only" (default) or "Write to asset" (name, model, OS, serial where an asset column exists; name and serial only fill an empty value), with "Fill only when empty" (default) or "Always overwrite", a warning, and a **Preview changes (no writes)** button. Nothing writes unless the admin-only master switch **Allow MDM to write asset fields** is on (default off; switched off again when the integration is disabled). Each written field gets an asset history line, an audit event and a `mdm_field_write_log` row (old and new value, never a secret); the sync log line counts the writes.
- Database update 2.6.169 (their step) adds three tables only (`mdm_mapping_settings`, `mdm_user_contact_map`, `mdm_field_write_log`); no existing table or settings column is altered. New tests `tests/manageengine_mdm_mapping.php` and `tests/manageengine_mdm_mapping_web.php`. Not yet run against a live ManageEngine tenant.

### ManageEngine MDM: paste the Zoho code, no curl

- The ManageEngine MDM form has a **One-time code from Zoho** box. Paste the code from the Zoho API console (Self Client > Generate Code) with the client ID and secret and click Save: RivetIT exchanges it for the refresh token itself and stores only the token, encrypted. Pasting that code into the Refresh token box (which gives Zoho `invalid_code`) is now explained in the form and the docs. `tests/manageengine_mdm_code_exchange.php` covers the exchange against a local mock.

### ManageEngine MDM settings on the Integrations page

- **Integrations > Device Sync** now has the full ManageEngine MDM connection form (data center, client ID/secret, refresh token, sync options, Save / Test connection / Sync now) and the recent-syncs list, directly under Intune. It is no longer listed under Settings > Connections & data; the old page address redirects to the Device Sync tab, and the settings search points there. The form is one shared panel (`admin/includes/mdm_settings_panel.php`) used by both this tab and Settings > Connections & data > ManageEngine MDM; saves from the Integrations page are routed by `admin/post/settings_integrations.php`.

### Remote MCP OAuth: security review and hardening

- **Revocation is immediate.** The token validator now re-checks on every `/mcp` request that the app's client is still allowed: enabled, and for a Client ID Metadata Document app the mode is not Off and its host is still trusted. Turning CIMD Off or removing a host used to stop only new approvals and refreshes while live access tokens kept working for up to 15 minutes. Switching self-registration off still only stops new registrations (existing apps keep working; now tested and documented). The admin wording says so.
- **Time zones.** The validator no longer parses a stored UTC time with the PHP zone (the same class of bug as the earlier `NOW()` fix): the database returns the seconds left. The Active connections, Registered apps and Account > Security lists show OAuth times in the company zone and "x minutes ago" is right whatever the zone (`tests/mcp_oauth_utc.php` now also guards the PHP side).
- **Deleting an app is no longer a bare confirmation.** Registered apps shows active connections and people and last use per app and marks duplicates; deleting an app with active connections needs a ticked confirmation that names them (enforced by the server). New **Delete unused duplicates** removes only self-registered copies that never had a connection and were never used, always leaving one copy.
- **Self-registration duplicates.** The same address registering the same name and return addresses within 10 minutes gets its existing client back instead of a new copy (Claude registered five times in one sign-in). Nothing else changes: a different name, return address or address, a disabled client, or an expired window creates a new client.
- Names with zero-width or bidirectional-override characters are refused at registration and replaced by the host name in metadata documents. The per-client token rate limit is now per address and client (anyone could use up Claude's shared bucket and lock its real token requests out). IPv6 rate limits count per /64. Metadata fetches are limited only when they really go out (per address and in all) and are refused without Redis in "Any https website" mode. The audit flood from failing documents is capped. Responses are never decompressed. The authorization endpoint no longer risks showing an exception. The MCP session directory must be a private directory owned by the web user, not a link.
- `docs/REMOTE_MCP.md` has a new **Recommended secure setup** (self-registration off, listed hosts with claude.ai, never "Any https website", add other apps by hand, what the read-only tools expose, the prompt-injection caveat, how to see and revoke connections, what to check in the audit log). New `tests/mcp_oauth_hardening.php`. No database migration.

### Remote MCP: metadata-document fetch prefers IPv4

- Fetching a client metadata document (Claude's published identity) pinned every vetted address of the host, IPv4 and IPv6. On a server whose IPv6 route does not work the fetch failed with "could not connect" and the consent page said the metadata document could not be fetched. The fetch now pins IPv4 addresses when the host has any and uses IPv6 only for an IPv6-only host (`tests/mcp_oauth_cimd_pin.php`).

### Remote MCP OAuth: created_at stamped in UTC too

- Follow-up to the expiry fix: every `mcp_oauth_*` INSERT now sets `created_at` with `UTC_TIMESTAMP()` instead of the column default, so the registration rate limit and the code-lifetime arithmetic compare like with like on a database whose zone is not UTC. The Connected AI tools and Registered apps lists now show these times in UTC. `tests/mcp_oauth_utc.php` guards it.

### Web server routes: one shared routes file, one command (`apply-web-routes.sh`), a route registry and a self-check

Nobody has to hand-edit nginx again. The vhost's locations used to be copied once into `/etc/nginx/sites-available/<domain>.conf` at install time, so every later route was missing on every existing server until somebody added it (Claude's MCP connection failed on production until `/.well-known/oauth-authorization-server` was added by hand; the kiosk `?e=` no-log rule is still missing there). **No database change.** Docker (`docker/nginx.conf`) and Apache (`.htaccess`) are unchanged.

- **Split.** `deploy/templates/nginx-vhost.conf.template` is now only the per-site part (server blocks, domain, TLS, `listen`, `root`, headers) plus one managed block (`set $rivetit_php ...; set $rivetit_hsts ...; include snippets/rivetit-locations.conf;`). Every `location` is in `deploy/templates/rivetit-locations.conf`, installed as `/etc/nginx/snippets/rivetit-locations.conf`. The two per-site values are nginx variables, so several vhosts with different PHP versions and web roots share one file (the beta box's five vhosts).
- **`deploy/apply-web-routes.sh --domain <d>`** (root only; refuses `www-data`): finds the vhost, converts an older inline vhost (or a vhost on the old shared `itflow-locations.conf`) to the include **only when it can prove it is safe** (it parses the nginx config, recognises owned blocks against the registry, refuses when a block it would remove has an access rule or redirect the new one lacks, when the PHP socket is ambiguous, or when a regex location of yours sits in the middle) and otherwise leaves the vhost untouched and prints exact manual steps; backs up every touched file to `/var/backups/rivetit/nginx-<time>/`; runs `nginx -t`; reloads only if it passes; **rolls everything back** if the test or the reload fails or the run is interrupted. Idempotent (no write, no reload when current). `--dry-run` shows a unified diff, `--check` exits 2 when out of date (monitoring), `--rollback DIR` undoes a run, `--all` handles every RivetIT vhost on the box, `--php-sock` / `--php-sock-for` set sockets. `install.sh` and `harden.sh` install the routes file before testing the vhost. **Security design (root never runs web-writable code):** the PHP analysis runs as the app's unprivileged user (`runuser -u`) and can only print to a pipe root holds; root validates everything it returns with a strict allow-list embedded in the script (only the directives the routes use; no `include` of other paths, `load_module`, `lua*`, `perl*`, `js_*`, `proxy_pass`, `alias`/`root`; a vhost may differ from the installed one only by registry-defined locations and the managed block), shows the diff with its SHA-256 and requires confirmation (interactive `y/N`, `--yes-diff-sha <hash>`, or `--yes` after a `--dry-run` of the same diff). `deploy/update.sh` **never applies** routes: it runs only a dry run, and only from a root-owned tool (checked with `stat` on every file and parent directory); otherwise it prints the command. `--install-root-copy` installs the tool to `/usr/local/lib/rivetit/` (root-owned; as fresh as the last install).
- **Route registry** `src/Ops/WebRoutes.php`: one list (id, location, purpose, feature, severity, a probe with expected status / header / condition). The converter, the self-check, the tests and `docs/WEB_ROUTES.md` all read it, so a new feature adds one entry.
- **Self-check.** Administration > Server status has a Web server group: the app asks its own public address (that host only, GET, no redirects, short timeouts, cached 5 minutes, skips with a note when it cannot judge) for the probe paths and shows **"Web server is missing routes (N)"** (red for a missing denial, amber for a feature) with the features affected and the exact one-line command; it also compares the installed routes file with the shipped one. A banner on the Remote MCP settings page when built-in sign-in is on and the authorization-server metadata URL does not answer; a hint on the Update page when the routes file is older than the code. Nothing in the app can change nginx, and nothing here can affect `/health/ready.php`.
- **Behaviour is unchanged, with two deliberate exceptions** (documented in `docs/WEB_ROUTES.md`): `plugins/barcode/barcode.php` (the portal TOTP QR code) and PHPMailer's `get_oauth_token.php` now run through PHP-FPM, never cached, and any other plugin `.php` answers 403 (they were sent as raw source text because `^~ /plugins/` skips the PHP location; the beta box's snippet already ran PHP there); and in proxy mode the four static-asset locations no longer send HSTS (the upstream proxy owns it, as the template always said).
- **Tests** (no network, no live nginx): `tests/web_routes_registry.php` (registry well-formed, drift guard against the template, structural equivalence with the original inline template in both modes), `tests/web_routes_convert.php` (converter on text: mwa-shaped vhost, proxy mode, shared snippet, refusals, idempotence), `tests/web_routes_apply.php` (the script end to end on private copies with the local nginx binary: dry run, apply, no-op, `--check` codes, automatic rollback on a rejected template / failed reload / failed write, manual-steps path, shared-snippet multi-vhost, rate-limit zone), `tests/web_routes_nginx.php` (`nginx -t` on every shape; the original inline vhost, the split vhost and the converted original each served by a private nginx and asked 79 questions with identical status and headers), `tests/web_routes_probe.php` (the self-check against a stub server: present/missing/conditions/unreachable/cache/SSRF rules), `tests/web_routes_security.php` (the permission check and refusals, the privilege drop, 27 poisoned templates and 9 tampered converter results rejected by the root-side validator, the diff-hash confirmation gate including the interactive prompt, update.sh's dry-run-only behaviour, `--install-root-copy`). `tests/nginx_private_paths.php` and `tests/kiosk_fleet_links.php` now read the routes file.

### Remote MCP sign-in: fix "authorization code is invalid" (time zone)

- The built-in OAuth server wrote code, token and consent expiry times with the database's `NOW()`. The consent page runs under the app's company-local time zone and the token endpoint does not, so on a server whose company time zone differs from the database default (UTC) every code looked expired by the time the client redeemed it and Claude's connection failed with a 400 `invalid_grant`. All expiry/usage columns now use `UTC_TIMESTAMP()`. `tests/mcp_oauth_utc.php` guards it.

### Remote MCP: OAuth Client ID Metadata Documents (CIMD), DB 2.6.167

Claude can now connect with its **published identity** instead of registering itself every time. A `client_id` may be the https URL of a client metadata document (draft-ietf-oauth-client-id-metadata-document, adopted by the MCP authorization spec); RivetIT fetches and validates it, and everything downstream (consent, codes, tokens, refresh rotation and reuse detection, revocation, Connected AI tools, audit) is unchanged. **DB 2.6.167**: one idempotent step gated on 2.6.166 that creates one new table, `mcp_oauth_client_documents` (`CREATE TABLE IF NOT EXISTS`, nothing existing altered; `db.sql` carries the same table, no uca1400 collations). The mode and trusted hosts are two keys in `mcp_oauth_config`. **Nothing is switched on by the update: the mode defaults to Off**, so no document is fetched until an administrator enables it.

- **Trust policy** (Settings, Remote MCP, Client ID Metadata Documents): Off (default), Only the hosts listed (default list `claude.ai`, add and remove hosts), or Any https website (with a clear warning; the consent screen shows an "Unverified application" notice for unlisted hosts). **Trust Claude (claude.ai)** is one click. Each change is audited.
- **Hardened fetch**: RivetCore `UrlPolicy` (https only, public addresses only, the webhook "internal networks" list does not apply), pinned to the vetted addresses, no redirects, no proxy, 5 s, 64 KB, `application/json` only. The document's `client_id` must equal the URL it came from; `redirect_uris` must be https or loopback http; `token_endpoint_auth_method` must be `none` (a document with `client_secret`, `jwks`, `jwks_uri` or a secret/JWT auth method is refused); unsupported grant types such as Claude's `jwt-bearer` are ignored. Cached per `Cache-Control` (5 min to 24 h, 1 h default), refetched on expiry, fail closed (a retryable 503 at the token endpoint, so a refresh token is not burned).
- **Loopback redirects ignore the port** for metadata clients only (RFC 8252 7.3: `http://localhost/callback`, `http://127.0.0.1/callback`, the way Claude Code connects), with host, path and query still identical. Registered and manually added clients keep exact matching. Official Claude documentation lists only `https://claude.ai/api/mcp/auth_callback` for the hosted apps; `claude.com` is not trusted unless a client's own document lists it.
- **The document is never trusted for display**: `client_name` is escaped and truncated, the consent screen leads with the host of the `client_id` URL, no logo is fetched or shown. Metadata clients appear in Registered apps (read-only, "Metadata document", source URL, first seen, last fetched, cache expiry, last problem) with Disable and Delete; Disable blocks one even though its document stays valid. Audit: first sight (`mcp.oauth_client_registered`) and every refused document (`mcp.oauth_cimd_fetch_failed`, no secrets, throttled).
- **Docs**: `docs/REMOTE_MCP.md` (Claude web, desktop and mobile through CIMD, Claude Code loopback behaviour, the trust modes, how this differs from DCR, and the known caveat that a local process can impersonate a loopback client).
- **Tests**: new `tests/mcp_oauth_cimd.php` (141 checks, against a private HTTPS mock document host: URL and redirect rules, the SSRF policy, every refused document, cache and fail-closed, trust modes, disabled client, XSS, the full code and PKCE flow, refresh reuse, revocation) plus `tests/mcp_oauth_cimd_mock.php`; `tests/mcp_oauth_admin.php` +12, `tests/endpoint_agent_migration.php` +7 (2.6.167).
- **Not verified**: not run against the real Claude connector (hosted or Claude Code); RivetIT itself has never fetched claude.ai's document (only the document text was read from the official URL). The fetch was tested over TLS against a self-signed local mock, not against a public host. Nothing was deployed.

### ManageEngine Mobile Device Manager Plus (cloud): read-only device sync

New integration, modelled on the Microsoft Intune one, for iPads and Android tablets (training kiosks) managed in **ManageEngine MDM Plus cloud**. **DB 2.6.168**: one idempotent step gated on 2.6.167 that creates four new tables (`CREATE TABLE IF NOT EXISTS`, nothing existing altered, the nearly full `settings` table untouched, no row inserted): `manageengine_mdm_integrations` (the connection), `asset_mdm_links`, `mdm_unmatched_devices` (the review list), `mdm_sync_log`. Off by default. Setup, scopes, data centers, limits and troubleshooting: `docs/MANAGEENGINE_MDM.md`.

- **Settings** (Admin > Settings > Connections & data > ManageEngine MDM; administrators only, CSRF): data center (a fixed allowlist of eight; free text is never accepted, so the host cannot be pointed at an internal address), Zoho self-client client id, client secret and refresh token (encrypted with `encryptSetting()`, registered in `ColumnRegistry` for key rotation, never echoed, logged or audited; blank keeps), sync interval, "not seen" days, per-device extras switch, enable switch, Test connection, Sync now, and the last eight sync runs.
- **Read only, least privilege.** Scopes `MDMOnDemand.MDMInventory.READ` and `MDMOnDemand.MDMDeviceMgmt.READ`. The client has two request sites (the Zoho token POST and a GET); no lock, wipe or change exists. Remote actions are a possible later version.
- **Sync** (cron, honoring the interval, and Sync now; one shared service with a lock, a sync log, a 120 s limit and classified errors): paged device list, optional detail and summary calls per device, token refresh shared and encrypted (Zoho allows 10 access tokens per 10 minutes), 429 / `Retry-After` backoff, one retry on 5xx, `paging.next` never followed, a server that ignores `offset` cannot loop the sync.
- **Matching**: serial number, then IMEI, then UDID against the asset serial; ambiguous (two assets, a serial on two live devices, an asset already claimed by another live device) stays unmatched. A sync never creates an asset or writes an asset field: unmatched devices go to a review list with **Create asset**, **Link to existing asset** and **Ignore**.
- **UI**: a ManageEngine MDM panel on the asset page, a badge on the assets list, Endpoints > MDM Devices (counts by platform, not compliant or lost, not seen in N days, unmatched; filters), and an MDM status chip under a linked device on Training > Devices (battery, last contact; no user data).
- **Audit**: settings, test, sync, link, create, ignore and unlink are written to the action log; settings and test also to the audit trail. No new webhook event was added (Intune emits none either); a stalled MDM sync is not wired into the recovery sync-watch (possible follow-up).
- **Tests**: `tests/manageengine_mdm_client.php`, `tests/manageengine_mdm_sync.php`, `tests/manageengine_mdm_web.php` against a local mock (`tests/mock/manageengine_mdm_mock.php`).
- **Not verified**: it has not been run against a live ManageEngine tenant; the docs left several facts open (device-list paging parameters, `exclude_removed`, storage units, the accounts host of some data centers). They are listed in `docs/MANAGEENGINE_MDM.md`.

## [26.10.45] RivetIT — one Run script dialog, one Scripts area

No database step. Fixes the asset page's **Run script** dialog, which listed only "PowerShell text" (the RivetCore script library was reachable only from a separate card on the Jobs tab, and Linux devices had no Run script at all), and merges the two script menus.

- **One dialog for everything.** *What to run* lists, in this order: **Script library (N)** (only when the scripts switch is on, the viewer may run saved scripts and the library has scripts for this device's platform), **A saved script** (the older `rmm_scripts` list, Windows, only if any, grouped "Saved here" and "Synced from <provider>"), and **PowerShell (type or paste)** on Windows or **Shell (type or paste)** on Linux (Core job types `powershell` and `shell`, ability `rmm.job.run_script`; the option is hidden for a viewer without it). A single choice is shown as text, never as a one-option dropdown. The old wording "PowerShell text" is gone.
- **Library pane.** A search box filters the list live (name, description, tags; the count is announced), the list is grouped Read only / Changes the system / Disruptive / your own scripts, and the chosen script shows its risk badge, tags, description and a typed parameter form (numbers with min/max, bounded text, choices, secrets as password fields, required marks and hints). A script's `dry_run` parameter is the checkbox **Dry run (nothing is changed)**, ticked by default; it always posts an explicit true or false. A script that needs approval says the request goes to the approvals queue (and does); a destructive script has a required confirm box. The form posts to the same handler as the Jobs-tab card (`agent/post/rmm_automation_scr.php`, action `run_script`): CSRF, client scoping and Core's ability checks are unchanged, the person lands on the Jobs tab with "Job queued". Empty library: the dialog says so and links the Starter pack (administrators) and Scripts.
- **Linux devices** have the Run script button and the dialog (Linux library scripts, free-form shell text).
- **One Scripts entry.** The menu had **Script library** and **Scripts**. Now there is one **Scripts** entry (active on both pages). Its page has a **Library** tab (the RivetCore library, starter pack included) and a **Synced from <provider>** tab (the older list; the tab exists only when that list has rows or a vendor RMM integration is configured). `rmm_scripts.php` with nothing of its own to show redirects to the Library tab (query kept); `rmm_script_library.php`, `rmm_script_run.php` and every deep link keep working. With the scripts switch off the menu keeps the single older entry. The older list is also usable on a phone now (table scrolls inside its card).
- **Import into the library.** Administrators with the script-write level get a one-time card on the older list: the scripts written by hand (no vendor script id) become signed library scripts through the technician API (language from the stored type, tags from the category plus `risk:<class>`, class chosen by the administrator, default changes_system; a disruptive class sets approval and destructive like the starter pack; note "imported from legacy Scripts"). Idempotent (same name and text is skipped), audited, CMD scripts are reported, the older rows stay and say *Imported*.
- **Tests.** New `tests/rmm_ui_p23_d_runscript.php` (dialog markup for Windows, Linux, restricted roles, empty states; real runs through the handler with the job decoded for library_script_id, version and params; dry run on and off; approvals; destructive confirm; CSRF, viewer and department refusals; switch and module off with zero queries; menu, tabs, old URLs, import idempotence) and `tests/browser/rmm_runscript_smoke.mjs` (13 checks in Chrome, desktop and 390 px, light and dark). `tests/rmm_ui.php` and `rmm_smoke.mjs` updated for Linux's enabled button.
- **Not verified:** nothing was deployed; browser run is Chrome only.

## [26.10.44] RivetIT — ticket views: multi-select filters (checkboxes) and a default view

Service Desk ticket filters now take more than one value, and a saved view can be made the default. **DB 2.6.166**: one idempotent step gated on 2.6.165 that creates one new table, `ticket_view_defaults` (`CREATE TABLE IF NOT EXISTS`, nothing existing altered; `db.sql` carries the same table, fresh import and migrated schema compared over all 408 tables with 0 differences). Nothing is switched on by the update; until it runs everything works as before and only the default-view stars and boxes are hidden.

- **Multi-select filters.** Assigned to (Me, Unassigned, any agents, in any combination), Priority (Low / Medium / High), Board, Category, Where (On-site / Remote; both is the same as no filter), Due (Overdue and Due today are independent: either) and the specific statuses are checkbox groups, each with *Select all*, *Clear* and a count badge. Inside a group it is OR, across groups AND (High or Medium, and assigned to me or unassigned). The saved-view dialogs (Save Current View, Edit) show them as labelled fieldsets; the filter bar at the top of Tickets shows them as buttons that open the same checkbox list and apply when it closes (Esc closes; keyboard and 390 px checked, light and dark). The Status button keeps *All open / All closed / Open + Closed* and lets you tick specific statuses instead (the two cancel each other). *Assigned to* moved from More Filters into the bar; *Where* and *Due* are new in More Filters.
- **Old links and saved views keep working.** `assigned=me`, `priority=High`, `board=5`, `category=9`, `onsite=1`, `overdue=1` are read as one-item lists; the stored form of a view is now lists (`assigned[]=me&assigned[]=7&priority[]=High&priority[]=Medium`). A comma list in one value is read the same way. Two small fixes ride along: the dashboard's `tickets.php?assigned=0` (Unassigned tickets) used to ignore the filter and now shows unassigned tickets, and `assigned_to=<id>` (the "My tickets" link) is read as `assigned`.
- **One reader, no raw input in SQL.** `includes/ticket_filter_sets.php` turns the request into validated sets (ids are digits only, priorities come from a fixed list, nested arrays, objects and anything else are dropped, 50 values per group at most) and builds the `IN (...)` SQL; the Tickets list, the kanban board, saved views, the active-view highlight and the API all use it. The kanban board now honours board, priority, on-site, due and tag filters too (it only applied status, assigned and category before). Pagination and sort links carry the lists.
- **Readable descriptions.** `Open tickets · Priority: High, Medium · Assigned to: me, Unassigned, Ted Tech · Board: Helpdesk, Infrastructure · Where: On-site · Due: Overdue, Due today`; tags are described too.
- **Default view.** A star next to each view in the list makes it your default (click again to clear); the Save and Edit dialogs have *Make this my default view*. Opening Tickets, or the list or kanban link, with no filter of its own loads it, with a banner ("Showing your default view ... Show all open tickets"). Any filter in the URL (or `?nodefault=1`) wins, *Reset to my default* (the Reset button) comes back to it, and *Show all open tickets* is one click. An administrator with the support module at level 3 can also make a view shared with all agents the **default for everyone who has no personal default** (box in the dialogs, or the view's menu). One personal default per person and one shared default, enforced by a unique key (`default_key` = `u:<user id>` or `shared`) and replaced in one statement. A deleted, archived or no-longer-shared default is ignored: the person falls back to the shared default, then the built-in open list. Setting and clearing are written to the log and the audit trail (`ticket_view.default_set`, `ticket_view.default_cleared`).
- **Permissions.** The Edit dialog used to load any saved view by id; it now only opens views the person may edit (their own, or shared ones for an administrator) and needs the support module at level 2, like the Save dialog. The default stars need the support module (a read-only agent can pick a personal default; only an administrator can touch the shared one).
- **API** (no new routes; `check_openapi_drift.sh` output is identical to the base). `GET /ticket-views` adds `shared`, `is_default`, `default_scope`, and a view with several values gives comma lists in `params` (`priority` `high,medium`, `assigned` `me,unassigned`, `board`, `category_id`; assigned to only the caller keeps `mine` = `1`, so older app versions read it as before). `GET /tickets` accepts the same comma lists for `priority`, `assigned`, `board`, `category_id` and `onsite`; `category_id` (which the app sent but the endpoint ignored) now filters, and an unknown priority still matches nothing.
- **Not changed.** Export still exports every ticket (it never followed the filters); there were no saved-view count badges in the sidebar, so none were added; the per-ticket live stream is not a list and has no filters.
- **Tests:** new `tests/ticket_views.php` (197 checks: parsing and validation of old and new forms, hostile and oversized values, the SQL run against fixture tickets for every combination, form to stored query to description round trips, default storage rules and resolution order, the page, kanban, the post handlers, both dialogs, permissions and the API with real HTTP), new `tests/browser/ticket_views_smoke.mjs` + `ticket_views_seed.php` (15 browser checks), `tests/endpoint_agent_migration.php` +8 (2.6.166).
- **Not verified:** nothing was deployed; the browser run was Chrome only.

## [26.10.43] RivetIT — quieter integration sync alerts: dormant syncs, per-integration mute and expected interval, 24 h repeat

Fixes false-positive and repeated integration-sync alerts from the recovery watcher (`src/Recovery/SyncWatch.php`, run from `cron/cron.php`). **DB 2.6.165**: one idempotent step gated on 2.6.164 that creates one new table, `recovery_watch_overrides` (`CREATE TABLE IF NOT EXISTS`, nothing existing altered; `db.sql` carries the same table). Nothing is switched on or off by the update; until it runs everything works and only the new Mute / Expected interval / Forget history buttons are disabled. Two behaviour changes apply at once, with no setup: a sync whose newest run is over 14 days old is dormant and no longer mailed, and the same problem is mailed at most once per 24 hours.

What went wrong on a live install (about 12 emails a day): (1) "UniFi sync has stopped: no run for 94 days (expected every 17 min)": the watcher inferred the interval from old scheduled runs of the in-app UniFi sync, which now runs from an external script that does not write `unifi_sync_log`. (2) "Sophos Firewalls: the last 3 runs all ended in an error": an external script copied the old "sync every enabled integration" loop, hit the `rivetit_agent` integration (no vendor API) and logged its "Endpoint agent devices are managed from the device page" refusal as a failure.

- **Dormant rule.** If an integration's newest run is older than **Sync dormant after (days)** (new recovery setting, default 14, 0 = off; never sooner than twice its stale limit, so a monthly job is allowed to be quiet) it is *dormant*: no stale or failing mail, shown as "dormant since <date>". An integration that never ran in that long is dormant too. One "no longer running" notice goes out only if it was healthy before and has just become dormant (within 30 days of turning dormant), at most every 30 days; one that never ran, whose last run failed, or that has been dormant for longer is silent.
- **Per-integration controls** (table `recovery_watch_overrides`: source, integration id, muted, expected interval in seconds, forget-before timestamp, note, who and when). On Admin > Backup > Integration sync watch: **Mute / Unmute** (no mail at all; the panel still shows what the state would be), **Expected interval** (1 minute to 90 days, minutes / hours / days, with a note; wins over the per-source setting and over an inferred interval, so an external daily script is declared as every 24 h and goes stale after three missed days), **Forget history** (every run so far is ignored; nothing is deleted; the integration shows as dormant until it runs again). Admin only, CSRF-checked, the integration must be one the watcher watches (never `rivetit_agent`), every change is written to the log (`Settings / Edit`) and the audit trail (`recovery.sync_watch_changed`, with the acting user).
- **Repeat cadence.** The same problem is mailed at most once per **24 h** (new setting *Repeat a problem alert after (hours)*, 1 to 720; it was a fixed 6 h). The first occurrence is still immediate. A **recovered** notice ("sync has recovered") goes out once when an integration that had alerted becomes healthy again, then the state is cleared so the next failure is immediate again. The window applies to every recovery alert (backup failed / stale, restore drill stopped, audit trail chain) as they share the same alert table.
- **Failure rule.** "The last N runs failed" counts only runs of that integration whose status is failed AND whose error text is real: blank text, `[]`, `null` and the `rivetit_agent` sentinel ("... agent devices are managed from the device page") are not errors, and a sentinel or empty-text run in the last N breaks the chain. A run stuck "running" counts only if it carries error text (it had none before, so this rule is now effectively off). The `rivetit_agent` type is excluded everywhere (watcher, panel, handler).
- **State per integration on the panel:** healthy, failing, stale, dormant or muted, with the last run (and its status), the expected interval and where it came from (set by an admin, the setting, inferred), why it alerted (the detail text and when the last alert went out) and the note. The inferred interval now uses scheduled runs only (`triggered_by = 0`) once there are three.
- **Docs.** `docs/RECOVERY_RUNBOOK.md`: new "Integration sync watch and external sync scripts" section: an external sync script should write to `rmm_sync_log` / `unifi_sync_log` (own integration id, a `failed` row only with real error text) or the admin should set its expected interval; any script that copies the old "sync all enabled integrations" loop must skip type `rivetit_agent`. The Sync alerts row and the 24 h repeat are updated.
- **Tests:** new `tests/recovery_syncwatch.php` (100 checks): the exact live cases (UniFi, 94-day-old runs with a 17 min inferred interval, is dormant with no email; Sophos with mixed success / failed / sentinel rows is not failing, even six sentinel failures in a row; a genuinely failing integration with three real errors sends one email and none for 24 h, then one more; the expected-interval override (20 h healthy, 80 h stale); mute; the recovered notice once and a new failure immediate afterwards), the dormant boundaries and notice rules, forget history, the repeat setting, only-own-runs and the endpoint-agent exclusion, panel rendering (all five states, escaping, CSRF, no inline handlers), the handler (mute, interval, forget, refusals, audit and log lines) and a database without the new table. `tests/recovery_drill.php` updated for the 24 h window and the real-error rule; `tests/endpoint_agent_migration.php` +8 (2.6.165: gated, `db.sql` equals the migrated schema, replays keep data, a dropped table is recreated).
- **Not verified:** the mail was exercised through the queue stub and the in-app notification stub, not a real SMTP server. Nothing was deployed.

## [26.10.42] RivetIT — RivetCore 1.0.0-rc.16: push the MeshCentral agent to an enrolled device, and an MSI installer

Adopts RivetCore **1.0.0-rc.16** (lock reference `cb27c541b6459b3be032bd410812328d0bbdb8bc`). **DB 2.6.164**: one idempotent step gated on 2.6.163 that runs Core migration `0025_rmm_msi_templates` through the Core runner (one new table, `endpoint_agent_msi_templates`; `CREATE TABLE IF NOT EXISTS`, nothing existing altered; `db.sql` carries the same table). **Nothing is switched on or off by this update** and no MSI template is published; run the update before or right after the new code is live. Ship the rc.16 Linux and Windows agent to use the new features: a pushed Mesh install needs an agent that announces `job:mesh_install` (older agents get "update the agent first"), and an MSI needs the rc.16 `setup --from-msi`. The exe installer and older agents are unchanged.

- **Install or remove the MeshCentral agent on an enrolled device.** Device page (Remote access card), Remote tab and the legacy device page get **Install MeshCentral agent** and **Remove MeshCentral agent**. Shown from Core's `detail()['mesh_install']` (`available`, `agent_supports`, `installed`) plus the `remote_tools` switch and `rmm.remote.manage`; nothing is drawn, linked or asked of the database otherwise. A confirm dialog first (Remove needs its box ticked; *force* is offered only for a device that already reports the agent). The click sends only `force`: the address, group id and pin come from the saved Mesh settings inside Core, and the group id is in no page, job row or result. Core's answers are shown as they are: queued, `already_installed`, `already_queued`, unsupported, not configured, switched off. The page polls the job and prints its outcome in words (device text escaped); the Jobs list gets a labelled row with **View result**. New handler `agent/post/rmm_mesh_push.php`, `includes/rmm_mesh_push.php`, `js/rmm_mesh_push.js`.
- **Bulk install on Agent Fleet.** A toolbar button and dialog: pick everything / a department / a tag / a group (a group, tag or department filter preselects it; status, ring and search filters cannot narrow a bulk install, and the dialog says so). The first, unconfirmed call returns Core's `device_count`, shown in the confirm box; only the ticked box sends the confirmed call, whose counts (queued, already installed, already queued, agent too old, no grant, other) are listed. Above `approval_bulk_threshold` Core refuses (`approval_required`) and the text is shown; `bulk_run_max` gives `too_many`; repeating the call is safe. The Dept B user never reaches Dept A devices.
- **MSI installer.** *Add device* (Agent Fleet, a department's page, the Endpoints menu) and *Administration > Deployment* get **Format: exe | msi**. `exe` is the default and unchanged; `msi` is disabled with the reason when no template is current for the architecture (ARM64 has none: the build is x64 only) and the dialog says it is unverified and unsigned. The download is the same endpoint with `format=msi` (`RivetIT-Agent-<department>-x64.msi`: a copy of the template with Core's `payload || footer` trailer; the stored template is never changed). *Show deployment commands* with Format MSI shows the msi block: `msiexec` for the stamped file, a PowerShell downloader, the property form, the uninstall script, and the detection data (product name and UpgradeCode) for Intune and Group Policy. An unknown format or a missing template is a refusal with no token left behind.
- **Administration > Endpoint agent > MSI template.** Upload the template (`rivetit-agent-windows-amd64.msi`), list version, size, SHA-256, where the platform was read from and the current flag, make current / deactivate / reactivate; the upload limits are printed (the real template is about 3.8 MB, so PHP's default `upload_max_filesize` of 2M refuses it, with the limit in words). **A prominent UNVERIFIED-on-Windows warning, the unsigned note and a link to `docs/rmm/MSI_VERIFY.md`** are on the card, in the dialog and in the commands panel. New CLI path for large uploads: `scripts/endpoint_agent_publish.php <file.msi> --msi --version X --arch amd64 [--activate]`.
- **Events and abilities are unchanged:** no new event (the existing `rmm.mesh.agent_installed` fires from the check-in as before) and no new ability (`rmm.remote.manage` for the push, `rmm.binary.publish` for templates, `rmm.token.manage` for installers).
- **Tests:** `tests/rmm_ui.php` now 1714 checks (+184: `tests/rmm_ui_rc16_a_push.php` the buttons, the dialogs, the handler with every Core answer, idempotence, force, removal, the signed job offered to a simulated device, the result in the job history, escaping, bulk with its refusals, client scoping and the switch/module-off paths with zero statements; `tests/rmm_ui_rc16_b_msi.php` the card, the upload of the REAL template built by Core's `make msi` through the admin handler, its refusals, activate/deactivate, the CLI, the Format selector, the MSI download decoded with Core's `InstallerStamp` and compared byte for byte with the template, the stored file untouched, the Deployment commands). `tests/endpoint_agent_migration.php` 72 (+9: 2.6.164, the table equals `db.sql`, replays keep data and recreate a missing table). New browser smoke `tests/browser/rmm_rc16_smoke.mjs` (20 checks, desktop and 390 px, light and dark, keyboard, real file input, the MSI blob's first 8 bytes read in the browser) and a real-agent proof `tests/real_agent_proof/run_rc16.sh` (36 checks: the release-built Linux agent under a real systemd, installed WITHOUT Mesh, pushed `mesh_install` / `mesh_uninstall` through this edition's handler against a mock Mesh server, the node id mapped, the RivetIT agent never restarted). `tests/rmm_ui_rc13_starter.php` ends the whole file at its page-gate check (`itflow_render_denied()` exits) and has since rc.13, so the rc.16 fragments run before the rc.12/rc.13 block; the five starter assertions that would fail if it ran on are left for a separate change.
- **Not verified:** the MSI has **never been installed on a Windows machine** (does `msiexec` accept the appended payload, repair and upgrade, the custom actions), and the Windows side of the pushed Mesh install and removal never ran on Windows either; the Mesh uninstall flags and every real-MeshCentral detail stay as Core states them. Proven here: the template is built by `make msi` (byte-identical twice), a stamped copy made by this server reads back with Core's Go trailer reader and strips back to the template byte for byte, and a real Linux agent installs and removes the (mock) Mesh agent by push. Nothing was deployed.

## [26.10.41] RivetIT — RivetCore 1.0.0-rc.15: the Mesh device group id in MeshCentral's own URL form

Adopts RivetCore **1.0.0-rc.15**. **DB 2.6.163**: one idempotent step gated on 2.6.162 that runs Core migration `0024_rmm_mesh_group_url` through the Core runner (one new column, `endpoint_agent_mesh_settings.group_id_url varchar(64) NOT NULL DEFAULT ''`; nothing else altered, existing rows keep working because the URL form is derived from their hex). **Nothing is switched on or off by this update**; run the update before or right after the new code is live. Agents from rc.12 to rc.14 cannot use the new installer payload (they record a Mesh error; the RivetIT install is unaffected), so ship the rc.15 agent with the server and issue the installer again.

- **Why:** a real MeshCentral showed that the `meshid` in its download address (`https://<mesh>/meshagents?id=4&meshid=<64 characters>&installflags=0`) is a 64-character base64 string in MeshCentral's URL spelling (`@` for `+`, `$` for `/`), not hex. The earlier "must be the hex id" refusal made the real id impossible to save.
- **Device group id field:** accepts the whole pasted download address (only the `meshid` is taken; nothing is fetched), the bare 64 characters, `mesh//...` and hex; it is sent to Core unchanged (no hex-only check, no `pattern`, up to 2000 characters). Help: paste the download address from MeshCentral (device group, Add Agent, Windows 64-bit installer) or just its `meshid`, 64 characters, not hex, treat it like an invitation key. It is shown masked (a password-type input with the show toggle) and reads back `mesh_group_id_url`; the canonical hex stays in `mesh_group_id`. A pasted address for another host than the saved MeshCentral address is saved with Core's `warnings` shown with the confirmation. Malformed or hostile values (markup, quotes, credentials in the URL, a wrong length, extra parameters, an agent id outside 1 to 255) are refused with Core's one message and what was typed comes back escaped. The installer payload's `mesh.meshid` and the Linux command's `--mesh-group-id` carry the URL form.
- **Certificate pin field:** help says to leave it empty for a publicly trusted certificate (for example Let's Encrypt, which renews every 60 to 90 days and would break a pin) and to pin only a private CA or a self-signed certificate. "Read it from the server" shows Core's `pin_probe.note`; when `pin_probe.publicly_trusted` is true the page says no pin is needed and offers neither the proposed pin nor the "Use this pin" button. The step-by-step help and `docs/ENDPOINT_AGENT.md` (section 12) are updated.
- **Tests:** `tests/rmm_ui.php` 1530 checks (the Mesh fragment gains the bare meshid, the pasted address on the same and on another host with the warning, `mesh//`, hex with the derived URL form, 18 hostile values, escaped read-back, the masked field and its help, and the probe note for a self-signed certificate). `publicly_trusted = true` is proven against a LOCAL CA, not a public one: a second `php -S` is started with `curl.cainfo` set to that CA and reads a stand-in (`tests/support/tls_stub_server.py`, which answers HEAD; `openssl s_server -www` does not) whose certificate it signed; the same server read by the first web server is not publicly trusted (control), and a self-signed one is not trusted by either. Core has no trust-store injection of its own, and nothing here was run against Let's Encrypt itself. `tests/endpoint_agent_installer_ui.php` 105 checks (the decoded payload's `mesh.meshid` is the URL form for an id saved as hex, as the bare meshid and as a pasted address; a row from before the column derives the same form), browser smoke `tests/browser/rmm_rc13_smoke.mjs` 32 checks (the masked field, the show toggle, the other-host warning, the self-signed note). Fresh `db.sql` import equals a 2.6.162 database after the update (schema identical); the update was also run on a 2.6.162-shaped database with a saved hex id.
- **Not verified:** Core's own caveat stands: against a real MeshCentral only the download address shape and agent id 4 are verified; the Linux agent ids, the install and uninstall arguments and the node-id locations are not, and nothing was installed from a real server. Nothing was deployed.

## [26.10.40] RivetIT — RivetCore 1.0.0-rc.14: asset page thresholds no longer fail on a check with empty params

Adopts RivetCore **1.0.0-rc.14**, a bug-fix release. **No database step** (DB stays 2.6.162; rc.14 adds no migration) and no setting changes. Nothing is switched on or off by this update.

- **Fixed:** opening the Alerting tab of an agent-linked asset logged `Cannot use object of type stdClass as array` (from `AlertingActions::getThresholds`) and the Thresholds part silently showed "This check declares no thresholds" for every check. It hit every install that never edited its check list (the built-in `pending_reboot` check had empty params stored as an object). Inside Core a check's `params` is now always an array and `\stdClass` exists only at the wire edges (`ChecksValidator::toWire()`); the bytes sent to agents, the signed check messages, the stored `checks_json` and the policy `version` hashes are unchanged (golden transcripts replay identically).
- **RivetIT code:** audited the edition (`src/Core/Adapter/Endpoint`, `includes/rmm_*.php`, `agent/rmm_*.php`, `agent/post/rmm_*.php`, `js/`): nothing tests `instanceof \stdClass`, JSON-encodes a check list itself or assumes `params` is an object (the thresholds editor, the policy viewer and the checks table already read params as arrays), so no code change was needed beyond the pin.
- **Tests:** `tests/rmm_ui_p23_c_alerting.php` (part of `tests/rmm_ui.php`, now 1504 checks) gains a regression block: a device on the built-in check list reports the four checks of the real agent (`disk_c`, `pending_reboot`, `svc_eventlog`, `agent_update`) through the real check-in, the thresholds routes answer ok for each, the asset page Alerting tab renders over HTTP, and neither the test process nor the web server logs `stdClass` or any PHP error; a second part stores a list holding both `{}` and `[]` params next to a check with thresholds and asserts the editor renders. The block fails on rc.13 (3 checks) and passes on rc.14. Nothing was deployed.

## [26.10.39] RivetIT — RivetCore 1.0.0-rc.13: optional MeshCentral agent install, RMM starter pack

Adopts RivetCore **1.0.0-rc.13** (= rc.12, the optional MeshCentral agent install with automatic node-id mapping, plus the RMM starter pack). **DB 2.6.162**: one idempotent step gated on 2.6.161 that runs Core migration `0023_rmm_mesh_agent` through the Core runner (three new tables, nothing existing altered). **Nothing is switched on by this update**: the tick-box is off until an administrator saves the Mesh install settings, and the starter pack installs nothing until used.

- **Add device / Download installer:** a tick-box "Also install the MeshCentral agent" (off by default, only while MeshCentral is on and has an address) in the dialog (Agent Fleet, department page) and the Deployment card; Core's refusal text is shown and nothing is created; the Linux command gets the `--install-mesh-agent ...` flags.
- **MeshCentral settings card:** device group id (hex or `mesh//...`), certificate pin with "Read it from the server" (proposal shown, never saved by the button), overwrite switch, collapsed advanced agent-id and install-argument corrections with the "verify against your MeshCentral version" warning, step-by-step help.
- **Device page:** the Mesh agent state (installed, version, node id, error) with visible hints for a node conflict and for a node kept because it was mapped by hand; the manual mapping stays. Events `rmm.mesh.agent_installed`, `rmm.mesh.node_conflict`, `rmm.starter.installed` in the picker.
- **Starter pack page** (Endpoints > Script library > Starter pack, administrators, behind the scripts sub-switch): catalog with filters and counts, Plan, Install selected, Uninstall untouched with preview, policy parameter form, the no-signing-key blocker; "Starter" badge, risk chip and "update waiting for review" marker (with link to the diff) in the script library.
- **Tests:** `tests/rmm_ui.php` 1482 checks (new fragments `rmm_ui_rc13_mesh.php`: settings card, pin probe against a local TLS server, device page states, automatic mapping through real check-ins with conflict and kept-by-hand paths; `rmm_ui_rc13_starter.php`: page, filters, plan, install, edit protection, update marker, uninstall, blocker, scoping); the installer UI suite is 103 checks (the Mesh section decodes the stamped payload with Core's `InstallerStamp`: an unticked installer has exactly the old members, a ticked one adds `install_mesh_agent` and `mesh`); browser smoke `tests/browser/rmm_rc13_smoke.mjs` (31 checks, 1366 and 390 px, light and dark); `tests/real_agent_proof/run_rc13.sh` (23 checks: the real Linux agent built from rc.13 under systemd, installed with the command from the Add device dialog with the Mesh box ticked, pulling a fake meshagent from a mock Mesh server by pinned TLS, the node id mapped automatically, then the starter pack installed through the page handler and one read-only starter script run on the agent). `db.sql` gains the three Mesh tables (fresh import equals the migrated schema; the update runs from a 2.6.161 database). Mock-only: a real MeshCentral server (download address, agent ids, install arguments, node-id location) and every Windows path. Nothing was deployed.

## [26.10.38] RivetIT — RivetCore 1.0.0-rc.11: remote tools, file transfer, log collection, RMM scale

Adopts RivetCore **1.0.0-rc.11** (RMM Phase 6 remote tools, Phase 8 log collection, scale items S3 to S8). **DB 2.6.161** (one idempotent step gated on 2.6.160 that runs Core migrations `0021_rmm_scale_storage` and `0022_rmm_remote_and_logs` through the Core runner: ten new tables, nothing existing altered; plus `settings.config_rmm_remote_manage_lvl3` and the four `config_rmm_extstore_*` columns, all off). **Nothing is switched on by this update**: the `remote_tools`, `filetransfer` and `logs` sub-switches, partitioning, herd control and the external metric store are all off until an administrator turns them on, and older agents are answered exactly as before (golden transcripts replay identically).

- **Device bridges:** `api/v1/agent_transfer.php` (GET/POST raw chunks, `X-Transfer-*` headers) and `api/v1/agent_logs.php` (POST), routed above the bearer parsing; `api/v1/rmm_gate.php` is Core's rc.11 template (answers both while the module is off, and enforces the warm start before any database work). File transfers are stored in `backups/endpoint-transfer` (inside the denied `backups/` area; `EA_TRANSFER_DIR` overrides).
- **Remote tab on the asset page:** services (start, stop, restart, enable, disable), processes (list, end by id and name), files (allowed folders, download with the verified SHA-256, upload for administrators with confirmation and size caps), MeshCentral desktop, terminal and files. Stop, restart, disable, end process and upload ask for a confirmation; Core's refusals (the agent's own service, protected processes, paths outside the allowed folders or on the never-transfer list) are shown as they are.
- **Logs and Log rules** (Endpoints menu, asset Logs tab): search by device, time, level, source, event id and text with pagination, department scoped by Core; phrase rules (never a regular expression) that raise alerts through the alert engine.
- **Administration:** cards for Remote tools, File transfer and Log collection (Core's risk and storage texts and the required acknowledgements, allowed folders, limits, transfer-folder status), Scale settings, Metric storage and partitioning (capability probe in plain words, explicit enable with confirmation), and the External metric store (off; URLs and token sealed with `encryptSetting()`, Test connection through the webhook `UrlPolicy`). The Performance and capacity panel shows the autoscaling hint (how many queue workers to run), cache, herd control and storage. RivetIT keeps device metrics in its own tables, so Core's daily metric rollup is not used and the panel says so.
- **Permissions:** new ability `rmm.remote.manage` (administrators; a level 3 script role with remote access only while the new Administration setting is on); sending a file to a device and the remote-tools settings stay administrator-only. Events `rmm.file.transferred` and `rmm.log.rule_matched` are in the event picker.
- **Operations:** `cron/integration_worker.php --worker=N` runs several queue workers (claiming is safe on any server); when Redis answers the RMM read cache and token buckets use it from every entry point (`EndpointRedisProvider`); housekeeping now also prunes logs, expires transfers and flushes the external buffer (docs/ENDPOINT_AGENT.md sections 4, 9, 10).
- **Fix (rewrap registry gap):** the key rotation and rewrap tool did not know `rmm_job_extra.secret_params_enc` and `rmm_custom_field_values.value_enc` (composite key), so those values stayed on the old key; both are registered (`ColumnSpec` gained a second key column, as in RivetMSP 26.10.14), together with the new external-store settings. A test fails when a secret-looking column is missing from the registry. The old 2.6.15x re-wrap step no longer touches a `v3:` value. Other `v3:` prefix sites were checked and already accepted it.
- **Tests:** `tests/rmm_ui.php` 1372 checks (new fragments for remote tools, logs and admin), browser smokes for the three areas (17, 15 and 18 checks at 1366 and 390 px, light and dark) next to the existing ones, `tests/real_agent_proof/run.sh` (39 checks: the real Linux agent built from rc.11 under systemd against RivetIT's own bridges: service list and restart, process list and kill, file download and upload with hashes, symlink and `/etc/shadow` refusals, journald log shipping and a rule alert), registry guard tests, new ability cases. Not verified: any Windows code path, a real MeshCentral server, the S9 24-hour 10,000-device run (Core's, not run), and live systems (nothing was deployed).

## [26.10.37] RivetIT — RMM secret box opens v3: values

- **Fix:** after the settings stage moved secrets to the Core envelope (`v3:` values, written once the key file exists and the re-encrypt tool has run), the RMM adapter's `EndpointSecretBox::decrypt()` only accepted `ENC2:`/`ENC:` and answered "not available" for the RMM signing key and the Mesh login key. Installs that created the key file and ran `scripts/rewrap_cli.php` on 26.10.35/36 must update; until then job signing and Mesh login fail closed. Found on the beta site's first rewrap.

## [26.10.36] RivetIT — RMM Phase 2 and 3: policies, script library, schedules, approvals, custom fields, alerting

Adopts the rest of RivetCore **1.0.0-rc.10** (RMM Phase 2 and 3, on top of the crypto adoption of 26.10.35). **DB 2.6.159** (one idempotent step gated on 2.6.158 that runs Core migrations `0019_rmm_policies_and_scripts` and `0020_rmm_alerting_maturity` through the Core runner: nineteen new tables, nothing existing altered, and two settings columns, `config_rmm_approve_scripts_lvl3` and `config_rmm_escalation_contact`). The chain is 2.6.158 -> 2.6.159 -> 2.6.160 (crypto); `db.sql` carries the new tables and a fresh import matches a migrated install. **Nothing is switched on by default**: Administration > Endpoint agent > "Policies, scripts and alerting" has the three sub-switches (`policies`, `scripts`, `alerting`), each with a plain-language cost note. Deploy order: database dump, `composer install` (rc.10 is already pinned by 26.10.35), `php scripts/update_cli.php --update_db`; the key-file steps of docs/KEY_MANAGEMENT.md are a separate decision.

- **Policies** (Endpoints > Policies): check-in and collection intervals inside the global limits, feature toggles, update ring and check templates (with warn/crit thresholds, flap detection, "ignore parent"), versions, assignment to everything, a department, a site, a group, a tag or one device with priority and enforce, and an "effective policy" viewer (also on the asset page, tab **Policy and fields**).
- **Script library** (Endpoints > Script library): PowerShell, bash and Python scripts with immutable signed versions, a version diff, parameter definitions (string, int, bool, choice, secret), retire/restore, re-sign, runs on a device, group, tag, department, site or everything with an in-page confirmation, and a "Run a library script" card on the asset page Jobs tab.
- **Schedules** and **Approvals**: interval or cron schedules with result history; a second person approves risky runs (a script marked "requires approval", or more devices than the threshold), sees the script text and hash, and never decides their own request. Who approves: administrators, and RMM scripts level 3 roles only if the new Administration setting is on.
- **Custom fields** (department, site or device, with a secret type); values on the asset page; `{{field.name}}` fills script parameters.
- **Agent alerts** (grouped by device or check, filters, flap state, acknowledge/resolve, create ticket), **Maintenance windows** (one-time or recurring, mute or suppress, scope picker, "open now" banner; a suppress window holds scheduled scripts back), **Escalation policies** (timed steps to people, roles or addresses), and on the asset page the tab **Alerting**: per-check threshold override editor, parent device, why a bad check has no alert.
- **Escalation delivery** (`EndpointEscalation`): in-app notification and email to the step's users, roles and addresses and to the ticket assignee, the configured escalation contact for steps that reach nobody, and a ticket for a critical alert through the existing `createTicketFromRmmAlert()`; acknowledge and severity changes are mirrored onto `rmm_alerts`. The RMM Alerts page's Acknowledge/Resolve now also tell Core. The existing cron housekeeping call runs escalations and scheduled-script batches.
- New abilities in the role matrix: `rmm.job.approve` and `rmm.alert.manage` (Admin/Technician semantics and module-only logins unchanged). All new pages are gated by module, sub-switch and ability; with the module off nothing here queries the database. The ten new `rmm.*` events are in the event picker.
- Tests: `tests/rmm_ui.php` 818 checks (four new fragments), browser smokes (RMM 34, policies/fields 10, scripts/schedules/approvals 15, alerting 11; desktop and 390 px, light and dark), conformance cases for the escalation adapter and the new abilities, and a run of the real Linux agent (rc.10) against a scratch server: policy delivery, a threshold alert and escalation through housekeeping, a library script with a secret parameter through approval, and a maintenance window holding back a scheduled script.

## [26.10.35] RivetIT — Encryption on the RivetCore envelope: key file, rotation, rewrap tool, vault v3 (off)

Adopts RivetCore **1.0.0-rc.10** `RivetCore\Crypto` (ADR-011) for stored secrets. **DB 2.6.160** (one idempotent step gated on 2.6.159: widens the encrypted columns so
the new envelope fits, adds `settings.config_vault_v3_enabled` (0), `config_vault_dek_wrap`, `config_vault_v3_prepared_at` and `api_tokens.token_enc_dek`; no stored value
changes). **Nothing changes on an existing install until an administrator creates the key file**; the credential vault stays on the legacy format until its flag is switched on.
Read [docs/KEY_MANAGEMENT.md](docs/KEY_MANAGEMENT.md) before deploying; take a database dump first.

- **Stage 1, settings.** `encryptSetting()` / `decryptSetting()` (same signatures, an optional context) go through `SettingsVault`. With a key file (`/etc/rivetit/keys.json`, `root:www-data` 0640, or
  `$config_keyfile`) new values are `v3:<kid>:...` (AES-256-GCM, context bound as AAD); `ENC2:`, `ENC:` and cleartext keep reading and move to v3 lazily (settings row) and by the rewrap tool. The legacy
  `$config_settings_enc_key` becomes kid `k1` (`scripts/keys_cli.php generate`), so existing values, the backup fingerprint and every key derived from `config.php` carry over. Failure handling is as before:
  a value that cannot be opened reads as empty (logged once, never the value), a write with no key throws `RuntimeException`; a broken key file is an error, never a silent fallback. Fresh installs
  (`setup`, `setup_cli.php`) create the key file when they can, and say how when they cannot. Flags: `$config_crypto_v3_settings`, `$config_crypto_v3_totp` (default: on when the key file exists; `false` reverses a stage).
- **Stage 2, two-factor seeds.** `users.user_token` seeds are v3 of the `totp` purpose bound to the user (`secUserTotpStore($seed, $userId)`); cleartext and settings-form seeds are wrapped on the next successful sign-in.
- **Stage 3, tooling.** `scripts/keys_cli.php` (status, generate, fingerprint, add-key, set-active, retire), `scripts/rewrap_cli.php` (one `RewrapSource` per encrypted column, Core's `Rewrapper`: dry run, resumable
  state file, compare-and-set, never truncates a too-narrow column, one `crypto.rewrap` audit row per column and run), and **Administration > Security > Encryption keys** (kids, fingerprints, age, values per key, rewrap
  status, 12-month rotation warning, rewrap / add key / make active / retire; admin only, CSRF, audited, no key material shown).
- **Stage 4, credential vault v3 (flag `config_vault_v3_enabled`, default off, `scripts/vault_v3_cli.php`).** Fields sealed with the vault data key (AAD `credential:<id>:<field>`), per-user `vw3:` Argon2id wraps created at the next
  password login, password change rewraps the data key, writes finalised to v3, the mobile token wraps the data key, share links unchanged, `rewrap_cli.php --vault` converts legacy fields (refuses when the canonical key opens none of a sample).
  With the flag off the legacy functions run exactly as before. **Not enabled anywhere by this release.**
- **Stage 5, recovery.** The backup manifest keeps the fingerprint formula and adds the key ring by kid and fingerprint (no key material); `deploy/restore.sh` / `restore_admin_zip.sh` accept `--key-file`; the restore drill opens v3 samples and
  reports "Key file for this backup". The key file is never in an archive: escrow it separately.
- Tests: `tests/crypto_settings.php`, `crypto_rewrap.php`, `crypto_vault.php`, `tests/core/CryptoRewrapSourceConformanceTest.php` (Core's `RewrapSourceConformanceTestCase`), the v3 drill section of `recovery_integration.php`; `security_login_http.php` seeds TOTP seeds through the new API.

## [26.10.34] RivetIT — RMM Phase 1: software inventory, tags, groups, check history

Adopts RivetCore **1.0.0-rc.9** (RMM Phase 1). **DB 2.6.158** (one idempotent step gated on 2.6.157 that runs Core migration `0018_rmm_inventory_foundation` through the Core runner:
eleven new tables, none of the ten `endpoint_agent_*` tables altered; `db.sql` carries them and a fresh import matches a migrated install). **Nothing is switched on by default.**

- **Software tab** on the asset page, behind the new `inventory_software` switch (Administration > Endpoint agent > Software inventory and history): current list with search, publisher, version, install date, "include removed" and a paged list, plus the change log (installed, upgraded, downgraded, removed). A technician can ask a device for a full list. Agents of this Core release announce the capability; nothing is collected until the switch is on, and switching it off stops agents within one check-in. Existing data is kept.
- **Device tags and groups** in the device strip: add (with the browser's autocomplete from the existing tags) and remove for administrators, read-only chips for others; group membership is shown. Tags show in the fleet list.
- **Per-check history:** a 24 hour trend per check (an accessible sparkline whose height also encodes the status, availability in words, a history table behind a disclosure).
- **Network tile** shows receive and send as bars against the real 24 hour peak (EndpointMetricSink now implements the module's metric reader over RivetIT's Metrics tables), replacing the "link speed not reported" empty state.
- **Fleet page:** filters by tag, group and installed software name, and an **Outdated software** card (name plus oldest acceptable version).
- **Events:** the nine `rmm.*` events (device enrolled/offline/online, check failed/recovered, job completed/failed, software installed/removed) now go onto the event bus (`EndpointEvents`), so webhooks and Event rules can use them; they are in the event picker.
- **Administration:** the `inventory_software` switch and the retention limits `check_history_days` and `software_history_days`.
- Everything is gated by the existing RMM abilities and the module switch; with the module off the new code asks the database nothing.
- Tests: `tests/rmm_ui.php` (273 checks), the browser smoke (34 checks, desktop and 390 px, light and dark), new conformance cases for the metric reader and the events adapter.

## [26.10.33] RivetIT — Relationships, search, inventory sync, tamper-evident audit

Wave 2 of the platform plan (items 13, 14, 15, 17 and 18): the relationship layer, search, inventory sync and a tamper-evident audit trail.
**DB 2.6.157** (one idempotent step gated on 2.6.156; `db.sql` carries it, a fresh import and a migrated install have identical schemas).

### Relationships (item 13)

- **Entity links.** A generic `entity_links` table (`link_id`, `client_id`, `src_type`/`src_id`, `dst_type`/`dst_id`, `link_type` depends_on / runs_on / supported_by / documented_by / related, `note`, `created_by`, `created_at`; unique on the five identity columns, indexed on the destination) and a `ITFlow\Links\LinkService` over it. Thirteen record types: asset, software, vendor, document, KB article, service, network, domain, certificate, credential, contact, location, ticket.
- **Rules.** Both ends must belong to the same department unless one is kept in no department (a global vendor or KB article); creating a link needs change access to the source record's module and view access to the target's; unlinking needs change access to either end. Every create and delete writes an audit event (`entity_link.create` / `entity_link.delete`).
- **Relationships card** (`includes/relationships_card.php`) on the asset, document, KB article, domain, certificate and contact pages, and in a pop-up (row action "Relationships") for software, services, networks, credentials, locations and the vendor details pop-up. It shows the record's links, **Referenced by** (reverse lookups) and **Impact: what depends on this** (transitive over depends on / runs on / supported by, up to three levels, cycle safe; records the role cannot see are neither listed nor walked through), with an unlink action, and a shared **Link item** pop-up (type picker, live search, relationship type, note). KB articles can now link to assets (a global article can link to an asset of any department; the link belongs to that department).
- **Nothing is copied.** The older link tables (`asset_documents`, `software_assets`, `service_assets`, `service_*`, `contact_*`, `vendor_*`, `ticket_assets`, asset location / contact / interface network, certificate domain, credential asset / software / vendor / contact) are read at query time and shown on the card as read-only "from ..." rows.
- **Several vendors per asset and software title, each with a role** (support, reseller, manufacturer): `asset_vendors` / `software_vendors`. `asset_vendor_id` / `software_vendor_id` stay the primary and are mirrored as role support; the database step back-fills the mirror from the existing primaries. Add or remove vendors on the card.
- **API:** `GET/POST /api/v1/relationships`, `DELETE /api/v1/relationships/{id}` (documented in `openapi.yaml`).

### Search and document review (item 14)

- Global search (page, live dropdown and `/api/v1/search`) now covers **software, networks and services**, shows **vendor roles** (how many assets and software titles each vendor supports, resells or makes; searching a role word such as "reseller" finds those vendors) and a **Linked records** section ("Runbook documents Asset srv-core"). Every section is limited to the role's modules and departments.
- **Document review date** (`documents.document_review_at`, set when adding or editing a document). On the date the team gets one notification and a `document.review_due` event; changing the date re-arms it. KB articles keep their existing review fields.

### Inventory sync (items 15 and 18)

- **The asset's own fields are filled from the agent and the vendor RMMs:** make, model, OS, CPU and RAM (new `assets.asset_cpu` / `asset_ram`) and the primary network adapter's IP and MAC. A field is written when it is blank or still holds exactly what the last sync wrote (`asset_sync_state`), so a hardware change flows through and **a human edit is never overwritten**. Unchanged reports cost one read. Intune devices fill make, model and OS the same way.
- **Per-integration client mapping** (`integration_client_map`): a saved mapping is used before the exact-name match. A client or group name that matches no department is no longer skipped silently; it waits in a **needs-mapping queue** (Administration > Integrations > RMM) where it is mapped to a department or ignored, and the next sync uses the answer.
- **Auto-retire of stale RMM-linked assets** (off by default; Administration > Integrations > RMM > Stale assets): assets whose RMM links have been silent for N days are archived with status Retired and listed for review (Restore / Confirm); a device that reports in again is restored automatically.
- **Intune primary user -> asset contact** (item 18): when exactly one contact in the asset's department has the UPN as its email, the asset's contact is set (with assignment history). A contact a person chose is never replaced.

### Audit (item 17)

- **Hash chain** on `audit_events` (`prev_hash`, `row_hash`; HMAC keyed from the settings key when the install has one), kept in the edition (`ITFlow\Audit\AuditChain`) around Core's `AuditService`: each event is sealed as it is written, the cron seals anything else, and the **nightly verify** (cron) alerts on an edited, removed or reordered row. Retention of the old end is accepted. Administration > Audit trail shows the last result and has **Verify now**.
- **New events:** role created and **permission changes with before/after** (`role.permissions_changed`), a user's role (`user.role_changed`) and department access (`user.department_access_changed`), API token revoke, backup downloads / saves / deletes / uploads, the master key download, the RMM / firewall / UniFi settings pages and **every export** (all mirrored from the activity log), and entity links. Setting changes on the security, mail, backup and integration pages were already mirrored and still are.
- **Audit copy:** an optional JSON-lines file and/or syslog copy of every sealed event (Administration > Audit trail; off by default; the path must be outside the application folder).
- Tests: `tests/platform_migration.php`, `tests/entity_links.php`, `tests/platform_sync.php`, `tests/platform_search.php`, `tests/audit_chain.php`, browser smoke `tests/browser/relationships_smoke.mjs` (seed: `relationships_seed.php`).

Also in this release (DB 2.6.156, Remote MCP OAuth, shipped on the same line):

- **Remote MCP: built-in OAuth 2.1 authorization server (DB 2.6.156, off by default).** RivetIT can now be its own authorization server for `/mcp`, so an MCP client such as the Claude custom connector or ToolHive connects with no static API key and no external identity provider. **Settings → Remote MCP → Built-in sign-in** switches it on (the module switch must also be on); the external-provider mode is unchanged and still works, and the two are exclusive. Discovery: `/.well-known/oauth-protected-resource` points at the built-in issuer, `/.well-known/oauth-authorization-server` (RFC 8414) is new, and `/mcp` answers 401 with `resource_metadata`. Endpoints under `/oauth/`: dynamic client registration (RFC 7591, public clients only, can be switched off so an administrator adds each app with a client ID), authorize with the normal agent sign-in (password, 2FA, passkey) and a consent screen (app name, redirect host, exactly what is allowed; CSRF-protected, not frameable), token (authorization-code with PKCE S256 required, exact redirect URI match, https or loopback only, RFC 8707 `resource`, RFC 9207 `iss`), refresh with rotation and reuse detection (reuse revokes the whole connection), and revocation (RFC 7009). Access tokens are opaque, 15 minutes, audience = the MCP URL, scope `mcp:read` only; only SHA-256 hashes of codes and tokens are stored (see `docs/REMOTE_MCP.md` for why not JWTs). Effective permissions are the consenting agent's own role and department limits, re-read on every call; a disabled or removed agent's token is dead on the next request. Administrators get Active connections (Revoke) and Registered apps (Disable, Enable, Delete, add by hand) on the Remote MCP page; every person gets **Account → Security → Connected AI tools** with Remove. All registration, consent, token, revoke and reuse events are audited (`mcp.oauth_*`, no secrets). Rate limits on registration and token use the RivetCore Redis limiter plus database caps. New tables only (`mcp_oauth_config`, `mcp_oauth_clients`, `mcp_oauth_codes`, `mcp_oauth_grants`, `mcp_oauth_tokens`; `db.sql` matches). Both nginx templates (and `.htaccess`) route the new well-known path, the token endpoints are `no-store`, and `docker/nginx.conf` now routes `/mcp` too (existing nginx installs add the `/.well-known/oauth-authorization-server` block shown on the page). Tests: `tests/mcp_oauth_flow.php`, `mcp_oauth_service.php`, `mcp_oauth_admin.php` and the client-side conformance walk-through `mcp_oauth_walkthrough.php`. Not yet exercised against a real Claude or ToolHive client.
- **Fixed: the MCP endpoint could never complete a handshake.** Protocol sessions were not persisted between requests, so `initialize` succeeded and the next request failed with "Session not found". Sessions now live in a private directory under the PHP temp directory (1 hour). In external-provider mode an unreachable identity provider now answers `401 invalid_token` instead of an uncaught exception (HTTP 500).
- Passkey sign-in now returns to a pending AI-tool consent screen instead of the start page (`js/webauthn_signin.js`); `login.php` accepts the `/oauth/authorize.php` return path alongside `/agent` and `/admin`.

## [26.10.32] RivetIT — RivetCore 1.0.0-rc.8 (golden fixtures for the enrollment fix)

- **RivetCore 1.0.0-rc.8:** `rivet/rivet-core` is pinned to `^1.0.0-rc.8` (v1.0.0-rc.8, 2269ad0). rc.8 changes no `src/`; it re-records Core's golden RMM transcripts for the CORE-1 cross-client enrollment fix. No database step, no schema change.
- `tests/endpoint_agent_golden.php` now passes again against the rc.8 fixtures ("replay identical (10 files)"), closing the note in 26.10.31 about the CORE-1 difference. No RivetIT code changed.

## [26.10.31] RivetIT — RivetCore 1.0.0-rc.7 (MCP identity collation)

- **RivetCore 1.0.0-rc.7 (DB 2.6.155):** adopts `rivet/rivet-core` rc.7. New database step 2.6.155 runs Core migration 0017, which moves `mcp_unlinked_identities.issuer` and `.subject` to `utf8mb4_bin` (OIDC `iss`/`sub` are case-sensitive); idempotent, skipped until the package is installed. `db.sql` matches.
- Core rc.7 also carries the 2026-10-08 security fixes: RMM re-enrollment is bound to the enrollment token's client (CORE-1; a device that was transferred to another department and re-enrolls with the old department's token now gets 409 conflict instead of being moved back, `tests/endpoint_agent_checkin.php` updated), token revocation is client-scoped (CORE-2) and automation placeholders fill only allowlisted keys (F10). Requires `rivet/rivet-core ^1.0.0-rc.7` (locked to v1.0.0-rc.7).
- Note: the golden RMM replay (`tests/endpoint_agent_golden.php`) still compares against transcripts recorded before CORE-1, so its cross-client enrollment step differs until Core re-records them.

## [26.10.30] RivetIT — Security hardening, mail intake reliability, backup alerts and restore drill

Wave 1 of the platform plan: mail intake reliability, security hardening and recovery. Three database steps run as one chain after 2.6.151
(training kiosk fleet links): **2.6.152** mail intake, **2.6.153** security (gated on 2.6.152), **2.6.154** recovery (gated on 2.6.153).
`db.sql` carries all three; a fresh import and an install migrated from 2.6.150 end with identical schemas.

### Mail intake reliability (DB 2.6.152)

- **Auto-replies, out-of-office mail and loops never create tickets or replies.** The mailbox poller drops anything with `Auto-Submitted` (not `no`), `Precedence: bulk/junk/list/auto_reply`, `X-Auto-Response-Suppress: All/OOF/AutoReply`, `X-Autoreply`/`X-Autorespond`, an empty `Return-Path`, RivetIT's own loop header, or an auto-responder subject (English and common localised forms). They are logged as *Suppressed* in the Email Log. Delivery status notifications are recognised everywhere, not only for unknown senders (and their `message/delivery-status` fields are now actually read: the declared part type was being replaced by a guessed `text/plain`).
- **Per-sender hourly cap** (default 20): the excess is held as mail requests with reason *Rate limited* and one de-duplicated alert.
- **Message-ID dedupe and threading.** Inbound Message-IDs are stored on tickets, replies and mail requests; an already-imported message is skipped; replies thread by `In-Reply-To`/`References` against inbound ids and the ids RivetIT puts on its own outbound mail, before the `[PREFIX-123]` subject token (kept as the fallback) and the fuzzy match. A sender-mismatch reply no longer adds a new mail request on every poll.
- **Poison-message quarantine.** A message that fails 3 times (setting) is moved to the `ITFlow-Quarantine` folder (or flagged and marked read in place) and listed under Admin > Mailboxes > Quarantined mail instead of being re-fetched forever.
- **Mailbox health and alerts.** Admin > Mailboxes shows last polled / last success / consecutive failures / last error and a needs-attention banner (also on the Ticketing tile). Admin notifications plus email, de-duplicated per 6 hours, for OAuth refresh failure (Google now logs the provider's reason like Microsoft), mailbox unreachable, poller silent over 15 minutes, outbound mail out of retries, and rate-limited senders.
- **Outbound mail** gets its own `Message-ID`, `Auto-Submitted: auto-generated`, `X-Auto-Response-Suppress: All` and a loop header; the mail queue reaps rows stuck in *sending* for over 10 minutes, retries with 5/15/60/240 minute back-off (five attempts, then one alert) instead of a fixed 30 minutes, and caps sending at 120 per minute (setting).
- **Quoted history is stripped from email replies** (`On ... wrote:` and localised forms, `-----Original Message-----`, `From:/Sent:` blocks, `>` lines, Gmail/Outlook/Apple Mail HTML quotes), preferring the text part and never emptying a message; the reply-above marker still works.
- **Attachment limits:** 25 MB per file and 50 MB per message (settings), inline images over 1 MB become attachments, the ticket notes what was left out, and an optional ClamAV (`clamdscan`) scan.
- Database 2.6.152 (gated on 2.6.151, idempotent): `ticket_mail_message_id`, `ticket_reply_mail_message_id`, `mail_request_message_id`/`mail_request_reason`, mailbox health columns, `email_queue` message-id/ticket/auto/started/alerted columns, and the tables `mail_intake_state`, `mail_intake_settings`, `mail_alerts`. Runbook: `docs/MAIL_INTAKE.md`.
- Fixed: the webklex/php-imap default config (`plugins/vendor/webklex/php-imap/src/config/imap.php`) was hidden by the `config/` ignore rule, so a fresh checkout could not construct the IMAP client. `createMailRequestFromInbound()` can no longer rename the `uploads/tmp` folder when it is given an empty `.eml` name.

### Security: backups, stored secrets, two-factor, passwords, sessions and the vault list (DB 2.6.153)

Wave 1 of the platform security plan (`docs/program/PLATFORM_GAP_ANALYSIS_2026-10.md` in RivetCore).

- **Backups need a passphrase.** The in-app backup (Admin > Backup: download, save to server, to S3, the update-time backup and the cron job) refuses to build until a **Backup encryption passphrase of at least 16 characters** is saved; the page shows a banner and disables the buttons. The settings key (`$config_settings_enc_key`) is written only inside the passphrase-encrypted `backup-manifest.json.enc`; any manifest that is not encrypted carries a key **fingerprint** only. Restores keep working: the setup wizard and `deploy/restore_admin_zip.sh` read the encrypted manifest with the passphrase, old zips (plaintext manifest with the key, or an encrypted one) restore as before, and for a fingerprint-only manifest the operator supplies the original key (setup field *Original settings key*, or `--settings-key-file`), checked against the fingerprint.
- **`deploy/backup.sh`**: archives use `openssl enc ... -pbkdf2 -iter 600000`; `deploy/restore.sh` tries 600000 iterations first and falls back to the old default, so archives made earlier still restore. The settings key is no longer inside the archive: it is written to a separate `backup-<db>-<timestamp>.settings-key` file (0600, root) next to it, to be moved off the server. `restore.sh` finds that file next to the archive or takes `--settings-key-file`, and refuses a key that does not match the manifest fingerprint. See `deploy/README.md`.
- **Stored secrets**: the Slack bot token, login key secret, whitelabel key, software license keys (`software.software_key`, now TEXT), the SMTP/OAuth columns deferred in 2.6.77 and every TOTP seed (`users.user_token`) are stored with `encryptSetting` (AES-256-GCM). Plaintext rows stay readable and are wrapped on the next read (settings) or login (seeds) and by the database update, which never wraps when `$config_settings_enc_key` is empty and skips, loudly, a value that would not fit its column. The license key can no longer be searched on the Software list (it is encrypted).
- **Two-factor**: ten single-use **recovery codes** per user (shown once when MFA is turned on, regenerated from Account > Security with the password; stored as password hashes; usable at the sign-in code step and by the mobile API in place of the six digit code; each use is logged, audited and emailed). **MFA enforcement policy** (Admin > Settings > Security > Sign-in policy): nobody / administrators / all agents, with grace days; a required user without MFA who is out of grace can open only the enrolment pages. The per-user *Require MFA* flag is now enforced the same way (no grace). Accounts that sign in through an identity provider are exempt. A remember-me cookie no longer replaces the second factor for administrators or users with vault access (new setting *allow remember-me to skip MFA*, off).
- **Staff passwords**: minimum length 12 (setting), not equal to the name, username or email; optional Have I Been Pwned range check (off by default; only the 5 character SHA-1 prefix is sent, through RivetCore's `UrlPolicy`, fails open); new hashes are **Argon2id** (64 MiB, 3 passes) and old bcrypt hashes are upgraded at the next successful sign-in. Applies to user create/edit/restore, Account > Security, the mobile API, the setup wizard and `setup_cli.php`.
- **Sessions**: idle timeout 8 hours (new setting) and absolute length 14 days (the 30-day minimum is gone; floor 60 minutes, cap 90 days kept; installs still on the old 480/43200 defaults move to 20160 minutes); `session.use_strict_mode`; **Account > Security > Active sessions** lists signed-in browsers (hashed session id, IP, user agent) with *Sign out* and *Sign out everywhere*; a password change signs every other session out and removes remember-me cookies; the vault-key cookie is SameSite=Strict and lasts for the browser session. Background polls (`?_bg=1`, EventSource) do not keep a session alive.
- **Vault list**: The credentials list page no longer puts decrypted usernames and passwords in the HTML. They are masks with eye and copy buttons that call the new `agent/credential_reveal.php`; every reveal and copy writes a `vault.credential_revealed` audit event and a Credential log line, counts against a per-user limit (30 per 10 minutes, then blocked, a `vault.reveal_rate_limited` event and a notification to administrators), and asks for the account password again after 15 idle minutes (settings).
- Mail queue: when a send refreshes the mail OAuth tokens, the new access and refresh tokens are stored wrapped with `encryptSetting` like every other writer (they were written in plaintext, which the 2.6.153 step would have wrapped only once). Without a settings key nothing is stored rather than plaintext.
- Database 2.6.153 (gated on 2.6.152): new tables `security_settings`, `user_recovery_codes`, `user_sessions`; `software.software_key` and `software_keys.software_key` become TEXT; `settings.config_login_session_lifetime` default 20160. The step is gated on 2.6.152 (mail intake).
- Not changed here: the vault cipher (AES-128-CBC, Wave 3), department-portal sessions, other pages that still decrypt credentials into the page (global search, asset and contact detail, client overview).

### Recovery: backup status and alerts, nightly restore drill, off-site copy, runbook (DB 2.6.154)

Closes platform gap items 9, 11 and 12 (`PLATFORM_GAP_ANALYSIS_2026-10`): a backup that fails or goes stale is now noticed, a restore is
proven every night, and the encrypted backup can leave the box.

- **Backup status and alerts.** Every in-app backup run (`build_backup`, used by Save/Download, `cron/cron.php` and `cron/backup_cron.php`) and every `deploy/backup.sh` run writes a
  record to `backup_runs` (started, finished, kind, file, size, SHA-256, ok, error, off-site result). A failed or half-finished run raises an in-app notification, an email to the
  alert address (or every administrator) and the event `backup.failed`, at most once per 6 hours per problem. A watcher in `cron/cron.php` (and `cron/backup_cron.php` when the main
  cron is off) raises `backup.stale` when the newest successful backup is older than 26 hours (setting). The same watcher raises `integration.sync_stale` / `integration.sync_failed`
  for RMM, Intune and UniFi syncs: no run in 3x the interval, or the last 3 runs all errored (all settings). The main cron now writes an `rmm_sync_log` row per scheduled RMM sync (like Intune and
  UniFi did), so a stalled RMM sync is visible; scheduled rows older than 30 days are pruned. Admin > Backup shows the newest good backup age, the last run, and the last restore drill with its measured restore time.
- **Nightly restore drill** (`cron/restore_drill.php`, and `deploy/restore_drill.sh` for the root-only encrypted archives). Restores the newest backup into a scratch database `drill_<yyyymmdd>` using a
  dedicated account that only has rights on `drill_%` (the GRANT is shown on Admin > Backup and in the runbook), verifies SHA-256s against `version.txt`, schema version, the table list against live,
  row counts of 24 core tables against the snapshot stored in the backup (5% tolerance), the training-ledger hash chain and its outside anchor, a sample secret decryption and the uploads archive (CRC sample),
  then always drops the scratch database and files. It never boots the application against the scratch database and never runs syncs or cron against it. Results, with the measured restore seconds (RTO evidence),
  go to `restore_drill_log`; a failure alerts (`restore_drill.failed`). Off by default until the drill account exists; without it the drill reports "not configured" and shows the setup steps. Admins get **Run drill now**.
  New backups carry `table-snapshot.json` (names and counts only, no data, outside the key manifest).
- **The drill follows the hardened backups.** It opens the passphrase-encrypted key manifest of an in-app zip with the saved backup passphrase and checks the settings key inside against the current one (*Settings key for this backup*: pass; warn when the key was rotated; fail when the passphrase no longer opens the manifest). For `deploy/backup.sh` archives `deploy/restore_drill.sh` decrypts with `-iter 600000` first (then the old default), uses the `backup-<db>-<ts>.settings-key` file next to the archive (or `--settings-key-file`), and the drill fails when that key does not match the manifest fingerprint. `tests/recovery_integration.php` builds a real backup with the integrated `build_backup()` and with `backup.sh` and drills both.
- **Compliance check** "A restore was proven in the last 35 days" reads the drill log.
- **Off-site copy for `deploy/backup.sh`.** `/etc/itflow/offsite.conf` (template `deploy/etc/offsite.conf.example`) or `--offsite=<file>` copies each archive and a new `.sha256` checksum file to rclone, S3 (aws CLI), SFTP or a
  mounted directory, verifies the size, and applies retention at the destination (by file-name timestamp; never deletes the last archive). A failed copy keeps the local archive, is recorded and exits 3.
  New units `itflow-restore-drill.{service,timer}`; `deploy/install.sh --install-backup-timers` installs the backup and drill timers (opt-in) and adds `restore_drill.php` to the cron file. `deploy/lib/common.sh` gains `register_exit_hook`.
- **`docs/RECOVERY_RUNBOOK.md`:** RTO/RPO statement template, what is in a backup, the full recovery order (keys, database, uploads, schema, endpoint-agent binaries, rmm-state, no Redis, verification, **no Odoo or integration
  syncs until verified**), quarterly drill checklist and key-escrow guidance.
- Database 2.6.154 (gated on 2.6.153): new `backup_runs`, `restore_drill_log`, `recovery_alerts` and `recovery_settings` tables (all `CREATE TABLE IF NOT EXISTS`). Tests: `tests/recovery_drill.php`, `tests/recovery_offsite.php`.

## [26.10.29] RivetIT — Training kiosk fleet links for MDM mass deployment, company-wide Location dropdown, webhook wizard hardening

### Training kiosk: fleet links for MDM mass deployment (DB 2.6.151)

- **Fleet links** (Training › Devices & PINs › Fleet links; Training kiosk level 3) let you deploy the kiosk to many iPads or Android tablets from an MDM with **one shared URL**, `/kiosk/?e=<token>&sn=<serial macro>`, as an option alongside the existing per-device enrollment, start URLs and setup codes. A link is scoped to one department, expires (7 to 90 days), has a most-devices cap, and can be revoked or rotated; only a hash of the token is stored and the link is shown once, like the endpoint agent's enrollment tokens.
- **Approval modes:** *require approval* (default; every tablet waits as "pending" and sees "Waiting for approval", with no training data, until an admin approves or rejects it under Fleet links) or *auto-enroll when the serial already matches an active Asset of the link's department*. A serial is matched to Assets inside that department only; no serial, no match, a match in another department, duplicate serials or an asset that already has a device all wait for approval, with the reason shown. A tablet that is already set up is left alone when the link is opened again; a serial that already has a device is refused so a link can't take over a working tablet.
- The token and serial stay out of access logs like `?d=`: the kiosk (and the nginx rule added to `docker/nginx.conf` and `deploy/templates/nginx-vhost.conf.template`; the live vhost needs the same rule) redirects `/kiosk/?e=...` to the fragment form. Misses are rate-limited (20 a minute), serials are validated (3-64 of letters, digits, `.`, `_`, `-`), and every enrollment, approval, rejection and refusal is audited and written to the training ledger.
- **MDM helpers:** a copyable URL template with serial-macro placeholders (Jamf, Intune, ManageEngine, generic), a downloadable per-link Apple `.mobileconfig` Web Clip (Full Screen, not removable, kiosk icon embedded, stable PayloadUUIDs), and a CSV of per-device URLs for MDMs that can't fill in a macro.
- Database 2.6.151: new `training_fleet_links` table; `training_kiosks` gains `kiosk_fleet_id`, `kiosk_fleet_serial`, `kiosk_fleet_note` and the `fleet` enrollment method. New ledger event `kiosk.fleet_pending`. `docs/training-kiosk-setup.md` has the deployment-options table and the Apple and Android Enterprise steps. Tests: `tests/kiosk_fleet_links.php`.

### Assets: Location dropdown on company-wide Add

- **Add asset** from the company-wide Assets page now shows a **Location** dropdown (active locations, labelled with their department). Before, it only appeared once an asset was opened from inside a department.

## [26.10.28] RivetIT — RMM database step renumbered (2.6.150), reconciled with the security-fixes line

### Database numbering reconciled: RMM step is now 2.6.150

The RMM / RivetCore state-sync step (Core migrations 0014 to 0016 plus the module state file) was 2.6.147 on the RMM adoption line and collided with the
scheduled-reports step (now 2.6.147 to 2.6.148) and the payments provider-reference step (2.6.148 to 2.6.149) of the security-fixes line. It is now **2.6.150**,
gated on 2.6.149, and idempotent: an install that already ran it as 2.6.147 and an install that went 2.6.147 to 2.6.149 without it end up identical. 2.6.146 to
2.6.147 is a plain version bump. `db.sql` carries the columns of both lines. References to "DB 2.6.147" below for the RMM module mean 2.6.150.

### Security fixes integrated from the review rounds

- **Pentest findings:** TOTP codes are single-use with a ±1 window for login, portal MFA and API password login, and wrong codes count toward lockout (F-08, IT-2); failed legacy `X-Api-Key` attempts are throttled and logged (F-07); `getSSL` refuses loopback, link-local and reserved targets, connects to the validated IP and needs an admin-allowed internal network for private addresses (F-06, IT-3); ticket schedule/vendor modals are scoped by department (F-03); generating credential share links requires `module_credential`; share links claim a view atomically and file downloads use quoted names and `basename()` on stored names (F-14); nginx templates deny `tests/`, `vendor/`, `src/`, `includes/`, `mcp_server/` and metadata files and repeat the security headers (F-02, IT-4); CI checks out without persisted credentials and Dependabot watches actions and composer (F-15).
- **Review findings:** Update App checks for a fast-forward before touching files and shares its flow with `update_cli.php` (IT-1); Slack/Teams delivery uses the pinned URL (IT-6); share links keep the TOTP seed selected and compute the code in the browser, never-expiring links work (IT-7); scheduled report recipients are limited to agents or admin-approved addresses and gated by module (IT-8); Entra workflow actions only act on an account in the contact's department (IT-9); writing or importing RMM script bodies needs RMM scripts level 3 and logs the body hash (IT-10).
- **Billing:** RivetMSP's payment guards are ported, with a unique provider reference so a Stripe PaymentIntent is recorded once (database steps 2.6.147 to 2.6.149).
- **Other:** webhooks may reach admin-listed internal networks (RivetCore 0.18.1 `allowedNetworks`); the Odoo SSO addon targets Odoo 19.

## [26.10.27] RivetIT — Add device / Download installer dialog, kiosk Apple icon declaration

### Training kiosk: Apple Web Clip icon

- The kiosk now declares its 180x180 `apple-touch-icon` with an explicit size (plus the precomposed variant) so iPads that add the kiosk as a Web Clip pick up the site icon. For managed Web Clips, still embed the icon in the profile.

### Add device / Download installer (T11)

- **Agent Fleet:** a primary **Add device** button opens a dialog that downloads the stamped Windows installer in one click (department, x64/ARM64, ring, token lifetime and PC count under Advanced), shows the next steps, and has a Linux tab with the install command and a copy button.
- The same action is in a department's actions menu and as **Endpoints > Download installer**. Nothing renders with the module off or without `rmm.token.manage` / `rmm.admin`; the endpoint (`agent/post/rmm_installer.php`) uses the existing Core path and audit entry.
- **Administration > Agent binaries:** drag-and-drop "Publish the agent" for one or both architectures at once; architecture read from the file, version from the file name, made current by default.
- Tests: `tests/endpoint_agent_installer_ui.php`, browser smoke additions. See `docs/ENDPOINT_AGENT.md` section 8.

### RMM asset panel and Agent Fleet page (T10a, Phase 0 scope)

The agent device page is folded into the asset page, and the fleet gets its own dashboard. Both are server-rendered from RivetCore's read models
(`RmmReadModel::deviceView`, `listDevices`, `fleetCounts`, `pendingApprovals`, `currentBinaries`, `CapacityReport`) with markup in `includes/rmm_ui_render.php`; no
new library, CDN or framework (Chart.js and the Metrics partial are the existing ones). Design: rivet-core `docs/rmm/ASSET_PAGE_REDESIGN.md`; user-facing notes in
`docs/ENDPOINT_AGENT.md` section 7.

- **Asset page (`agent/asset_details.php`):** for an asset linked to an endpoint agent the old vendor-style RMM card is replaced by a health strip (status with
  icon and word, last check-in, OS, agent version and ring, uptime, reboot pending, quick health badges), the actions Run script / Reboot / Remote access / More, and
  a three-tab panel. **Overview:** gauge cards for CPU, memory and every volume (display bands 80/95 and 80/90, `role="img"` with an `aria-label`, "no data" and never 0),
  network, uptime and agent-contact tiles, the existing Performance section (range pills, charts, empty states) from the Metrics subsystem, open and recently resolved
  alerts, the Mesh remote card with recent sessions and (administrators) node mapping, and the checks table with "steady for / since". **Inventory:** hardware, OS, disks
  with used bars, adapters, and honest "not collected yet" cards for software (Phase 1) and services (Phase 6). **Jobs:** history, on-demand output (redacted, size-capped,
  shown as text), cancel for queued jobs, and the run, collect and reboot dialogs (in-page, no `window.confirm`). Assets linked to Tactical, Level, Action1 or Sophos keep
  their card unchanged; an asset with both shows both.
- **Agent Fleet (`agent/rmm_fleet.php`, Endpoints menu, only while the module is on):** counts by status, health donut with a text alternative, devices needing approval with the
  reason, offline and stale lists, outdated agents against the hosted version with ring and version counts, recent job failures, the capacity panel (administrators only),
  and a filtered, paginated device list.
- **Authorization:** every control follows the nine `rmm.*` abilities through `RmmAuthorizer`; a disabled button carries its reason as a tooltip and as visible text on narrow
  screens. Job output follows `rmm.job.run_saved` (new `agent/rmm_job_output.php`, 404 for another department's device, 403 without the grant). Actions still go through
  `agent/post/rmm_agent.php` and `TechnicianActions`.
- **Module off:** the asset page is a plain asset, the Fleet page is the module-off notice, the menu entry is absent, `js/rmm_panel.js` is not linked and the job output
  endpoint answers 404; none of it asks the database anything (the module's state file answers).
- `agent/rmm_agent_device.php` redirects to the asset page for a linked device (a device with no asset yet keeps the old page).
- **Not in this change (needs data we do not store, listed for Phase 1):** live polling document, per-check history/trend, network "% of 24 h peak" bar, battery gauge,
  Activity tab, tags, patches. Tests: `tests/rmm_ui.php` (view-models, permission and module-off paths, escaping, real pages over HTTP) and `tests/browser/rmm_smoke.mjs`.

### RMM module: the endpoint agent now runs on RivetCore (DB 2.6.150)

The server side of the built-in endpoint agent (enrollment, devices, check-in, signed jobs, hosted updates, per-department installers, MeshCentral launch,
the technician REST API and the administration operations) is now the **RMM module of RivetCore** (`rivet/rivet-core` 1.0.0-rc.5, `RivetCore\Rmm`). RivetIT
keeps the feature, the ten `endpoint_agent_*` tables, every URL and the wire protocol; what changed is where the code lives. `src/EndpointAgent/` (20 classes)
and the Go agent `endpoint-agent/` with its workflow were removed from this repository (the agent, its CI and the `agent-v*` releases are in rivet-core;
`docs/ENDPOINT_AGENT.md` and `docs/ENDPOINT_AGENT_BUILD.md` are now pointers plus the RivetIT-specific parts).

- **Enrolled agents keep working** with no re-enrollment: same device tokens, same pinned signing key, same ciphertext format for the stored keys, same URLs
  and responses (RivetCore's golden HTTP transcripts, recorded from the previous code, replay identically against the new bridges; the signing and installer
  vectors reproduce byte for byte).
- **RMM module switch** (Administration > Endpoint agent > RMM module): the master switch `endpoint_agent_settings.enabled`. An existing install keeps whatever
  value it has (ON if the agent was enabled, OFF if never enabled or switched off); a fresh install is OFF. While off, the device endpoints answer
  `503 module_disabled` (Retry-After 3600) from `api/v1/rmm_gate.php` with no database work at all (`endpoint_devices` authenticates first, 401 without a token, then answers `404 disabled`: an anonymous caller cannot learn whether the module is on), enrolled
  agents back off and lose nothing, the device page and the asset page link are hidden and the cron housekeeping does nothing. The gate reads
  `backups/rmm-state/rmm_state.json`, a cache of the switch (a missing or damaged file means "unknown", never "off").
- **Database 2.6.150:** runs Core migrations 0014 to 0016. On an existing install 0014 and 0015 change nothing; 0016 adds `features_json`, `limits_json`,
  `shed_level`, `ingest_mode`, `max_devices` to `endpoint_agent_settings` (defaults reproduce today's behaviour). `db.sql` carries the columns; a fresh install
  and an upgraded one have identical schemas (every table compared).
- **Where agent binaries are published now:** build and release the agent from the rivet-core repository (`endpoint-agent/`, tags `agent-v*`), then upload the
  executables under Administration > Endpoint agent > Agent binaries or with `scripts/endpoint_agent_publish.php` (unchanged command line).
- **Small behaviour differences from the Core module:** the check-in interval is clamped to 60-3600 s and the collect interval to 30-3600 s when saved
  (was 30 and 10); mesh token lifetime minimum 60 s; error texts say "client" where the old ones said "department" in a few places; denial reasons are generic
  per ability; resolved alerts stay with their client when a device is transferred (open ones follow). The module switch, sub-switch presets and the
  load-shedding controls are new.
- **Tests:** the seven `tests/endpoint_agent_*.php` suites pass unchanged in substance against the bridges (`tests/support/endpoint_compat.php` keeps the old
  class names as forwards for their in-process helpers), plus `tests/endpoint_agent_golden.php`, `tests/endpoint_agent_module.php` and the Core adapter
  conformance kit for the eight adapters (`tests/core/Endpoint*ConformanceTest.php`).

## [26.10.26] RivetIT — built-in endpoint agent (beta) with a per-department installer, findings round-up, security fixes

Database migrations 2.6.143 to 2.6.146 apply with **Update Database**. Requires rivet-core 1.0.0-rc.3 (`composer install --no-dev`; the in-app Update and `deploy/update.sh` do this). The endpoint agent is **off by default** (Administration > Endpoint agent) and is a **beta**: the Windows agent builds, passes its tests and has been run end to end on Linux against a real server, but it has not yet run on a real Windows machine. Pilot it on one PC first. The agent exes are built by the `Endpoint agent` GitHub workflow and are unsigned.

### Security fixes (nightly review)

- **Payments:** editing or deleting a payment now checks the department of the payment's invoice (the check used an unrelated id), and adding a payment refuses a negative amount.
- **Guest quote links** accept or decline only an open, unexpired quote.
- **Chat webhook delivery** connects through the pinned URL, so the DNS pin always applies (a host written with a trailing dot bypassed it).

### Endpoint agent: self-installing installer exe, CI build

- **Installer:** `rivetit-agent.exe setup [--silent] [--no-service]` (also what a double-click does) installs from a payload the server appends to the exe (`RIVETIT-EMBED-v1` footer, SHA-256 checked, strict validation, expiry). It self-elevates on Windows, keeps the device identity on re-runs, installs only the unstamped bytes, registers an Add/Remove Programs entry and exits 0/2/3/4/5/6. A stamped exe still contains its token until it expires: use short lifetimes and limited uses. Windows parts are unverified on real Windows.
- **CI:** `.github/workflows/endpoint-agent.yml` vets, race-tests, fuzzes and builds the agent (windows amd64/arm64, linux test), uploads `SHA256SUMS`, and releases on `agent-v*` tags; Authenticode signing is a disabled, secret-gated step.

### Findings round-up

Closes out issue #29 (application findings from the user-guide review). Per-item outcome: `docs/FINDINGS-STATUS.md`;
product decisions with how to reverse them: `docs/FINDINGS-DECISIONS.md`.

- **Sorting:** the first click on a different column heading now sorts ascending (it went the opposite way). Every heading link uses one rule (`sortLinkOrder()`).
- **Tickets:** new tickets with an assignee resolve their status by name: "Assigned", then "Open", then the first active status (a stock install has no "Assigned"). Automatic system notes (closed, re-assigned, merged, invoice or quote created, Outlook sync) no longer log a billable minute; notes written before this release are not changed. The ticket page has **Edit schedule** again (Remote/Onsite, start, end, notes).
- **RMM:** acknowledging or resolving an alert for a vendor that cannot do it now shows a toast, and a bulk action shows one summary.
- **Comet:** **Auto-create tickets** is honoured: on = one ticket per failing device, closed when a backup succeeds; off = the alert is recorded without a ticket. Installs that never ticked the box used to get tickets anyway and now need to tick it.
- **Security settings:** new **Allow permanent deletes of archived records** switch (off by default, audit-logged); session length help text shows the values actually in effect.
- **Training:** a role with only the Training kiosk permission can open Devices & PINs.
- **Calendar:** the dead "Repeat" control is removed; existing events are untouched.
- **Preferences:** page sizes 5 to 500 everywhere, and an unrecognised size keeps the current one instead of resetting to 10.
- **Custom fields:** the page says "Stored only: not shown on records yet". `/api/v1/metrics-ingest` is documented as unreleased.
- **Docs:** company-wide vendors need the Financial permission (guide wording).

### Built-in endpoint agent (server side)

- **Agent API:** `POST /api/v1/agent_enroll`, `agent_checkin` and `agent_jobs` for the Windows agent, with per-device 256-bit credentials (only the SHA-256 is stored, rotatable, revocable), short-lived scoped enrollment tokens, idempotent check-ins by sequence number, bounded payloads and a database-backed enrollment rate limit.
- **Identity:** a persistent device id that survives reconnects, re-enrollment and reinstall; assets are matched by serial then MAC, never by hostname alone; ambiguous, out-of-department or already-owned matches wait in an approval queue and are never merged.
- **Existing RMM views:** devices feed `asset_rmm_links`, the device metrics tables and RMM alerts (debounced failures, one alert per episode, auto-resolve) so inventory, charts, last seen and the existing alert-to-ticket path work unchanged. A missing reading is never stored as zero.
- **Jobs:** durable signed (Ed25519) PowerShell, reboot and collect jobs with explicit states, lost-acknowledgement rules (destructive jobs are never retried), output caps and credential redaction, plus per-role permissions built on the existing RMM modules.
- **MeshCentral:** per-click login-token remote sessions for the mapped device, role and department checked server-side, outage and offline handling, node mapping separate from the asset name, audited with a safe session id.
- **Administration:** Administration > Endpoint agent (tokens, approval queue, devices, signed check schedule, releases and rings, MeshCentral) and a device page; staged agent updates by ring and percentage with min-version compatibility.
- Migration 2.6.145 (nine `endpoint_agent_*` tables). Docs: `docs/ENDPOINT_AGENT.md`; OpenAPI updated.

### Endpoint agent deployment: per-department installer

- **Agent binaries:** Administration > Endpoint agent > Agent binaries hosts the agent `.exe` per architecture (amd64, arm64) with a version. Uploads are checked server-side (PE header, machine type, size cap 64 MiB bounded by PHP's upload limits, rejects a file that already carries an installer footer), show size and SHA-256, and are stored under `backups/endpoint-agent/` (denied over HTTP, random file names). One binary per architecture is "current". Delete only deactivates. `php scripts/endpoint_agent_publish.php <exe> --version X --arch amd64|arm64 [--activate] [--release pilot|stable --rollout N]` does the same from CI.
- **Installer download:** a Deployment card creates an audited enrollment token for a department (optional location, ring, lifetime, max uses default 25, label) and downloads `RivetIT-Agent-Setup-<department>-<x64|arm64>.exe`: the current binary with the server address, token, department and optional CA certificate appended in a verified footer (`docs/ENDPOINT_AGENT.md`, vectors in `tests/fixtures/agent_installer_trailer_vectors.json`). Refused with a clear message when the service is off, no binary is current or the service URL is not https. New optional **CA certificate (PEM)** setting.
- **Deployment commands:** ready-to-paste silent PowerShell for RMM, Intune platform scripts and GPO startup scripts, Intune Win32 install/uninstall/detection notes, and how to build and upload versions. The misleading `RivetITAgent.msi` hint is removed (the exe plus `setup` is the supported path; an MSI is a follow-up).
- **API:** `POST /api/v1/agent_installer` (public, token in the body or a Bearer header, never the URL) streams the stamped installer for a still-usable token, generic 404 otherwise, DB-backed per-address and per-token rate limits, audited. `GET /api/v1/agent_update?arch=&version=` (device credential) streams the unstamped hosted release a device is actually offered. Publishing a binary can create the release row; external https release URLs keep working. Both added to OpenAPI.
- Migration 2.6.146: `endpoint_agent_binaries`; `endpoint_agent_releases` gains `arch` and `binary_id` (unique key now version, ring, arch); `endpoint_agent_settings.ca_pem`.

### Built-in endpoint agent (agent source)

- **New `endpoint-agent/` (Go, own `go.mod`)**: the Windows endpoint agent for issue #3. A single static `rivetit-agent` binary that runs as a Windows service and enrolls with a short-lived token (unique per-device credential, persistent `install_id`, DPAPI-protected token), reports inventory and health metrics (a metric that cannot be collected is `null`, never `0`), evaluates server-configured `service` / `disk` / `pending_reboot` / `script` checks, buffers a bounded amount of data during outages and replays it with exponential backoff and full jitter, executes **ed25519-signed** PowerShell / reboot / collect jobs at most once (crash- and lost-acknowledgement-safe), and self-updates from a sha256 + ed25519 verified manifest with automatic rollback. TLS verification is always on; revocation makes the agent dormant.
- Targets Windows 10 21H2+, Windows 11 and Windows Server 2019/2022/2025 on amd64 and arm64. **The Windows-specific layers (service wrapper, registry/WMI/IP Helper collectors, DPAPI and ACLs, PowerShell execution, install/uninstall, `install-windows.ps1`) cross-compile and vet but have not been run on Windows**; the portable core is covered by `go test -race` and an end-to-end run against a contract-shaped fake server on Linux. See `endpoint-agent/README.md` and `docs/ENDPOINT_AGENT_BUILD.md`.
- The agent only reads an existing MeshCentral agent's node id and never installs, manages or removes it unless `uninstall --remove-meshagent` is passed explicitly; other RMM/AV/EDR/backup agents are never touched.
- This change is the agent source and tooling only. The server endpoints (`agent_enroll`, `agent_checkin`, `agent_jobs`) are built separately; no existing RMM integration is changed.

## [26.10.25] RivetIT — Webhooks and Event rules highlights, UI fixes

### Highlights: Webhooks and Event rules

- **Webhooks:** 24 ready-made platforms (n8n, Node-RED, Activepieces, Windmill, Huginn, Zapier, Make, Pipedream, IFTTT, Slack, Teams, Discord, Mattermost, Rocket.Chat, Matrix, Telegram, ntfy, Gotify, Apprise, Home Assistant, generic JSON/form/custom template), 13 payload formats, bearer/basic/custom-header/signed auth, signed timestamps with verification snippets in 5 languages, retries, a guided four-step setup with a live address check, Send test and Preview, and a Guides hub.
- **Events:** 113 events in 14 groups (96 emitted today, 17 planned) in a searchable picker with group wildcards and quick chips; the same catalog drives Event rules.
- **Event rules:** a When, If, Then builder with 9 actions, 7 condition operators, nested ALL/ANY groups, 11 recipes, a no-side-effects test drawer, run history, rate limits and a loop guard.

### Fixes

- Event rules editor: one breadcrumb (All settings / Event rules / New rule) instead of a second back link; recipe cards no longer show the link underline.
- Webhook wizard: the Continue button is now the same size as Back.

## [26.10.24] RivetIT — Event rules builder, webhook guides hub and four-step creation flow, icon fixes

### Webhook guides

- **Guides is now a documentation hub:** a platform sidebar with search and category filters, an index of all 24 platforms, numbered steppers with remembered ticks, callouts, highlighted code blocks with copy buttons, language tabs for verifying our signature, an example payload per platform, a troubleshooting table, and previous/next links.

### Fixes

- Icons that Font Awesome 5.15 does not have (for example the Job queue icon) are replaced; `tests/fa_icons.php` guards it.

### Webhooks: a guided four-step Add, a tabbed Edit, a clearer list

- **Add webhook is a real stepper** (Platform, Connect, Events, Review & test) on its own page, with a progress bar, one focus per step, a sticky Continue / Back footer (Enter continues, Esc goes back), each step checked before you move on (inline messages, no error dump at the end) and a link per step (`webhook_new.php?dest=n8n&step=events`). The platform step is a compact searchable grid with category chips, a Popular row (n8n, Slack, Discord, Teams, ntfy, Home Assistant, Generic JSON) and a "Recently used" row remembered in this browser.
- **Connect shows only what the platform needs**: name (suggested from the address, for example "n8n - n8n.example.com"), the address and the platform's own required inputs or credential. Method, signing secret, other headers and inputs, routing filters and retry notes sit under **Advanced options**, which remembers open or closed for the session. Pasting a curl command or a full address is cleaned up (and split into the topic or token fields where that is unambiguous). Secrets have show/hide, copy and Generate.
- **Live address check** as you type: the same rules as Save (platform pattern, URL policy including your allowed internal networks), answered in plain words ("Looks good", "This is a private address: add its network under Internal network access", "Expected https://discord.com/api/webhooks/..."). It only looks the host name up; it never calls the address.
- **Setup guide in a slide-over** (a full-screen sheet on phones, a slim docked column on wide screens), loaded only when asked for.
- **Events step**: quick picks (All events, Tickets, Critical only, SLA problems, Security & sign-in, Approvals, Workflows & lifecycle, Backups & system, plus a one-click "Recommended for <platform>") above the searchable picker. Nothing is chosen by default.
- **Review & test**: a summary of what will be created (secrets hidden), the exact payload for a sample event, an inline Send test with status, duration, a response excerpt and a plain-English hint for 401, 404, 405, 429, 5xx, timeouts and blocked addresses, then **Create webhook** or **Create and send test** and a success screen (Send test again, Add another, View deliveries, Open guide).
- **Edit is tabbed** (Connection, Events, Payload & advanced, Deliveries) with an enable switch that saves at once, a status badge showing the last delivery, Send test, Duplicate (created disabled), Delete (confirmed) and an unsaved-changes warning. Saved secrets stay hidden ("Saved. Leave blank to keep it.").
- **The list** shows a platform glyph, name, host, an event chip with its count, the last delivery result with its age, an inline enable switch, a per-row menu (Send test, Edit, Deliveries, Duplicate, Delete), a search box and, with no webhooks yet, a welcome with shortcuts to the popular platforms.
- Field names, validation and storage are unchanged (the server still checks everything). The old Add / Edit pop-ups are gone; `settings_webhooks.php?add=<platform>` links continue on the new page.

### Event rules: a When, If, Then rule builder

- **Rule list** with an instant on/off switch, a plain-English summary of every rule, event group and action badges, last run, a 7-day success/failure sparkline, run counts, search, filters (event group, action, on/off/failing), sort, drag-to-reorder among rules for the same event, Duplicate (as a disabled copy) and a summary strip.
- **Editor** with four cards (When, If, Then, Settings) and a live summary panel: an event description and its fields, a condition builder with ALL/ANY groups and value pickers, action cards with `{placeholder}` chips and a rendered preview, inline validation, and kept input after a refused save.
- **Test** and **History** drawers (dry run against a sample or recent event, with a "check against recent events" for conditions; per-rule run history including throttled and loop-blocked rows) and ten **recipes** that prefill the editor.
- No database change. New: `RuleSummary`, `RuleForm`, `RuleAdmin`, `RuleRecipes`, `js/event_rules.js`, `admin/modals/event_rules_api.php`; tests `tests/rule_summary.php` and `tests/e2e/event_rules_ui.py`.

## [26.10.23] RivetIT — webhook platforms and event picker, shared date-range picker, SLA event fix, RivetCore 0.21

### Date ranges

- **One date-range picker on every filtered page** (22 pages): presets (Today, Yesterday, Last 7/14/30/90 days, this and last week, month, quarter, year, last 12 months, upcoming) grouped in a popover, plus a two-month calendar for custom ranges. Existing `canned_date` / `dtf` / `dtt` links keep working; a garbage date now falls back to all-time and a range with only a From or only a To is open-ended.
- **Service Desk:** the date control is in the main filter row of the ticket list and kanban, with a **Date field** choice (Created, Updated, Resolved, Closed, Due, SLA resolution due). Saved ticket views keep rolling presets such as "Last 7 days" instead of freezing the dates; older saved views with fixed dates still work. Ticket queries use index-friendly bounds.

### Fixes

- SLA warning/breach events now fire from cron (the emitter no longer needs a helper from the rule engine file); the server-status page reads the required database version from `includes/database_version.php`.

Database migration 2.6.142 applies with **Update Database**. Requires rivet-core 0.21.0 (`composer install --no-dev`; the in-app Update and `deploy/update.sh` do this).

### Webhooks: platforms, guides and a searchable event picker

- **Add Webhook is now a guided flow.** Step 1 is a searchable list of 24 platforms from RivetCore 0.21 (n8n, Node-RED, Activepieces, Windmill, Huginn, Zapier, Make, Pipedream, IFTTT, Home Assistant, Apprise, ntfy, Gotify, Discord, Mattermost, Rocket.Chat, Slack, Microsoft Teams, Matrix (hookshot and client API), Telegram, Generic JSON, Generic form and Custom template). Step 2 is the form for the chosen platform with a setup guide beside it: URL shape, the authentication the platform allows (bearer, basic or a custom header; secrets are stored encrypted and never shown again), the platform's own fields (ntfy topic, Telegram chat id, Matrix room ...), and for Custom template a body editor with placeholders and live validation.
- **Send test and Preview payload.** Send test posts a sample event through the real delivery path (same body format, auth, signing and URL policy) and shows the HTTP status, duration and response. Preview shows the exact headers and body, with secrets masked. Both work on unsaved forms.
- **Guides.** Administration > Webhooks > Guides lists every platform with setup steps, things to know, a sample curl, "Verify our signature" snippets (Node.js, Python, PHP, Bash, n8n Code) and a Receiving in n8n walk-through.
- **Delivery log.** View payload (secret-looking values masked) and Replay for deliveries that used the standard JSON body, and for test sends.
- **Event picker.** A searchable picker (search box, expandable groups with counts, a description and severity per event, select all per group, chips) replaces the checkbox list, here and for the trigger of Event rules. A whole group is stored as a pattern such as `ticket.*`, and `*` means every event, including events added later.
- Slack and Microsoft Teams webhooks keep the existing formatter (interactive buttons, routing filters). The minimum-priority and client filters are now also available for notification platforms (ntfy, Gotify, Apprise).
- Database: `webhooks` gains `webhook_destination`, `webhook_format`, `webhook_method`, `webhook_template`, `webhook_auth_mode`, `webhook_auth_enc` and `webhook_extra`; `webhook_events` can hold 4000 characters. Existing webhooks keep working unchanged and become the matching platform (generic JSON, Slack or Teams).

## [26.10.22] RivetIT — employee portal, reporting and dashboards, automation engine, mobile API and gap closures

Database migrations 2.6.137 to 2.6.141 apply with **Update Database**. Requires rivet-core 0.19.0 (`composer install --no-dev`; the in-app Update and `deploy/update.sh` do this). Fresh installs: `db.sql` now matches the migrated schema.

### Icon picker

- **Visual icon picker.** Every icon field now opens a searchable catalog of icons (RivetCore 0.19 `IconCatalog`) instead of asking you to type an icon name. No database change.

### Webhooks to internal networks

- **Administration > Webhooks > Internal network access.** Webhooks (and the event-rule webhook action) refuse private, loopback and link-local addresses by default. An administrator can now list the internal networks they may reach; empty keeps public addresses only. Database migration 2.6.141 adds `config_webhook_allowed_networks`. Upgraded to rivet-core 0.18.1 (0.19.0 in this release).

### Database structure (`db.sql`)

- `db.sql` now matches the migrated schema: the columns, enum values and indexes later migrations added to 12 tables, and 6 tables that were missing (the compliance tables and `mcp_unlinked_identities`). Administration > Debug > Database Structure Comparison no longer reports them on a fresh install.

### Employee self-service portal

- **Employee home.** A department portal login that is not a primary or technical contact now lands on a home page with a "What do you need?" search over the service catalog (with Popular and Recent), **My open requests**, **My devices**, **Waiting on me** (for managers), **My onboarding/offboarding checklist** (only when they have a run; read-only, no internal instructions) and **My training due** (when Training is on). Department administrators keep their existing home page and get the same extra sections below it. Administrators can switch each section off under Settings > Employee portal.
- **My devices and Report a problem.** Assets shows an employee only the devices assigned to them; department administrators get a Mine / All in my department toggle. Report a problem opens a new ticket with the device and subject prefilled. Posting an asset id that is not yours to a new ticket no longer attaches it.
- **My requests and profile.** Tickets is Mine for everyone, with a Mine / Department toggle for department administrators. Profile shows manager, department, location, start date and devices read-only, and lets an employee edit only their phone and mobile numbers.
- **Onboarding requests from the portal.** Off by default (Settings > Employee portal). Managers and department administrators can request a new hire: the person is created in their own department as a pre-hire and the chosen onboarding workflow starts once (a manager approval task is honoured), or a ticket with the details is opened when no template is chosen. Repeats never duplicate the contact, run or ticket. **Migration 2.6.137** adds three settings columns (Update Database). See docs/EMPLOYEE_PORTAL.md.

### Reporting and dashboards

- **Saved views.** Every report has a toolbar: save the filters you are looking at as a named view (private, or shared with everyone who has Reporting access), reopen one from the Saved view list, and manage them under Reports > Saved Views. Only a report's own filters are stored and they are re-checked every time a view is opened; only the owner (or an administrator) can rename, share or delete a view.
- **Consistent export.** Export CSV is now on all 24 reports. The nine reports that already had a CSV keep it; the rest export the tables they show. One writer protects every export against spreadsheet formula injection (cells starting with `=`, `+`, `-`, `@`, tab or carriage return are prefixed) and quotes properly. **Print / PDF** opens a print-friendly view and the browser's print dialog (choose "Save as PDF"); no PDF library was added.
- **Scheduled reports with data.** A schedule can now be a saved view or any report, delivered as a **CSV download link** or as the report's **tables in the email**, and records its last run and status. The mail queue cannot carry attachments, so the CSV is stored in the database and the email carries a link with a random token that expires after 7 days. These schedules run as the person who created them, so their role and department restrictions apply. The old headline-summary schedules are unchanged. Fix: adding, pausing or deleting a schedule now needs Reporting modify access (it only needed read access), and a schedule can only be changed by its creator or an administrator.
- **Department restrictions.** Reports now honour a user's department restrictions (they were company-wide before): ticket, SLA, CSAT, technician, time, RMM, credential, AR aging, MRR, recurring income, income by department, unbilled, charges and time-detail reports only count the user's departments. Company-wide financial reports that cannot be split by department (income, expense, vendor, tax, profit and loss, budget) are not available to a department-restricted user.
- **My dashboard.** A new page (Dashboard > My dashboard) where each user adds, removes, hides, resizes and reorders widgets: open tickets by status and priority, SLA at risk, my tickets, tickets created vs closed (30 days), average resolution time (resolved tickets only, per the resolution time rules), CSAT, assets by type, expiring warranties, licenses and domains, and workflow tasks due. Widgets for modules a user cannot read are not offered and are never computed, and every widget respects department restrictions. An administrator can make it the start page (Administration > Defaults). The classic dashboard is unchanged.
- Database migration 2.6.138 adds `saved_reports`, `report_exports` and `dashboard_layouts` and extends `report_schedules`. See `docs/REPORTING.md`.

### Automation engine

- **More actions for event rules.** Besides create a ticket, send a webhook, notify and start a workflow, a rule can now **set ticket fields** (status by name, priority, category, assignee), **add an internal note**, **assign the ticket** (to one technician, or round robin through a list), **send an email** (queued on the normal mail queue) or **add a task** to the ticket. Every action is validated when the rule is saved, audited when it runs, and can be dry-run.
- **More events to trigger on.** `ticket.updated`, `ticket.sla_warning` and `ticket.sla_breached` (new), `asset.created`, `contact.created`, `catalog.request_approved` / `catalog.request_rejected`, `workflow.task_completed`; `ticket.created`, `ticket.status_changed` and `ticket.assigned` already existed. The same events can be subscribed to by webhooks.
- **Condition builder.** Rules take rows of field / operator / value (equals, does not equal, is one of, contains, greater than, less than, is empty) joined by all or any, with up to three OR/AND groups. Existing rules keep working unchanged, and a simple all-equals rule is still stored in the old format.
- **Safety.** A rule can never re-trigger itself inside one chain of events (and a chain is at most 3 rules deep); each rule is throttled to a runs-per-minute limit (default 30) and shows as throttled in the log; rules have an order and an optional "stop on first match".
- **Test rule.** A dry run against a recent ticket, a recent audit event or a synthetic event shows which conditions matched and exactly what each action would do, without writing or sending anything.
- **Administration > Automation.** One page with tabs: Event rules, Ticket rules (read only, linking to the existing editor), Lifecycle workflows and the Run log (every rule run with its result, time taken and chain depth; kept for the log retention period). It also holds the **Enable automation rules** switch (on by default, so nothing changes until someone uses it).
- Fix: on Administration > Ticket Automation the escalate action and ids now read as what they do (status, technician and department names instead of numbers).
- Database migration 2.6.139 (`automation_rules` ordering/limit columns and five new action types, `automation_rule_runs`, `automation_sla_marks`, `settings.config_automation_enabled`). See `docs/AUTOMATION.md`.

### Gap closures: catalog conditional fields, Entra account actions, Slack interactive actions

- **Conditional questions on catalog request forms.** A question can be shown only when an earlier question equals a value, is one of several values, or is answered. Hidden questions are neither required nor stored (enforced by the server, and mirrored in the browser on the portal and in the agent's New Ticket window with a few lines of JavaScript). Saving refuses a condition that points at a missing or later question (no loops), and the editor has a preview that applies the rules. A repeating table field is not included. See docs/SERVICE_CATALOG.md.
- **Entra account actions in lifecycle workflows.** New automated tasks: create the account (random temporary password, change at first sign-in, shown once to the assigned technician only), disable the account and revoke sessions (never deletes), add to groups. They are idempotent, dry-run aware, audited without secrets, retried like other actions and fall back to a manual task. **Off by default** behind a separate setting, "Allow RivetIT to change Entra accounts", which needs the extra `User.ReadWrite.All` and `Group.ReadWrite.All` Graph permissions (docs/ENTRA_INTUNE_SETUP.md explains the risk). Tested against a local Graph mock only, not a real tenant.
- **Slack interactive buttons.** A Slack destination with a Signing Secret gets **Acknowledge** and **Assign to me** buttons on ticket messages, answered by a new signed endpoint `/slack_interactive.php` (HMAC-SHA256, 5 minute window, single use; no nginx rule needed). Slack users are matched to agents only if you opt in, only by an email Slack confirms, with the same role and department rights as the web app; otherwise the clicker is told privately that their account isn't linked. Teams interactive cards, two-way sync and a virtual agent are documented as not included (Teams cards need a Bot Framework registration). Tested against local mocks only. See docs/SLACK_TEAMS_SETUP.md.
- Database migration 2.6.140 (Update Database): `service_catalog_fields.show_if`, `settings.config_entra_allow_writes`, `config_slack_link_by_email`, `config_slack_bot_token`, `config_slack_team_id`, `workflow_run_tasks.secret_*` and the `slack_interactive_seen` table. Everything is off or empty by default.

### Mobile API: approvals, catalog requests, workflow tasks, attachments

- New API v1 endpoints for the Android app, all needing a user token (module-only logins get 403): `GET/POST /api/v1/approvals.php` (approvals the caller may decide now, and approve/reject through the same service methods as the web pages), `GET/POST /api/v1/service_catalog.php` (active items with their request forms; raise a ticket with server-side validation identical to the web form), `GET/POST /api/v1/workflow_tasks.php` (open onboarding/offboarding checklist tasks; complete or skip with the web rules, including the department access check on the task's run) and `GET/POST /api/v1/ticket_attachments.php` (list, download and upload with the web upload allow-list plus content sniffing, a random stored name and `no-store`/`nosniff` download headers).
- Approval requests now carry their id: the in-app notification action is `/agent/service_catalog_approvals.php?request_id=N` or `workflow_run.php?run_id=R&approval_task=N` (the web pages ignore the extra parameter), the push payload carries `type: approval`, `kind` and `id`, and `GET /api/v1/notifications` reports such entries as `type: approval` with `kind` and `ref_id`. Who is notified is unchanged.
- `GET /api/v1/tickets/{id}` includes `attachments_count`. No database change. See docs/MOBILE_API.md and `tests/mobile_api.php`.

## [26.10.21] RivetIT — RivetCore 0.17.1, service catalog approvals, employee workflow depth, Slack/Teams notifications, installer hardening

### Installer

- `deploy/install.sh` stops with a clear message when RivetCore cannot be downloaded (it is installed from github.com) instead of carrying on without it.

### RivetCore 0.17.1

- Updates the shared library to RivetCore 0.17.1 (job heartbeat, webhook signed timestamp, PSR-3 logging, audit reader, retention horizons). **Migration 2.6.136** adds `integration_jobs.heartbeat_at` through Core's own migration runner. The Update page shows the RivetCore version; the library updates with the app (the pin is in `composer.json`/`composer.lock`), no separate button is needed.

### Service catalog approvals and request forms

- **Request forms.** Edit a catalog item (Administration > Service Catalog) to add questions: text, long text, choice list, checkbox, date or number, each optionally required, with a placeholder and an order. The portal's Request service form and the agent's New Ticket window show them, the server validates every answer, and the answers appear on the ticket (agent and portal) as a read-only **Request details** block.
- **Approval chains.** Switch on **Requires approval** and add ordered steps: a person, a role, or the requester's manager (from the contact's Manager field), each set to "any one approves" or "everyone approves". The ticket is created but held (status **Pending Approval** if you have one, otherwise **On Hold**, so the SLA clock is paused) until every step approves; a rejection closes it with the reason. A step nobody can approve (no manager on file) falls back to the administrators. An item can carry a 0-100 risk score and an **auto-approve below** threshold: lower-risk requests skip approval.
- **Approvals inbox.** Agents get Service Desk > Approvals (approve or reject with a comment; administrators can also decide a step for its approvers). Managers get a portal **My approvals** page, shown only to contacts that are approvers and limited to their own department. Approvers are notified in-app and by email.
- **Popular this month and Recently used by you.** Tickets now remember the catalog item they came from; both catalog pages show the five most requested items of the last 30 days, and the portal also shows the contact's own last five.
- Everything is off by default: items without questions or approval behave exactly as before. Database migration 2.6.133 (Update Database). See docs/SERVICE_CATALOG.md.

### Employee lifecycle workflows

- **Task dependencies.** A workflow task can wait for other tasks; until they are completed or skipped it is blocked and cannot be completed or skipped. Completing a task unblocks what was waiting on it. The template editor refuses loops and dependencies outside the template.
- **Assignees, due dates and reminders.** Tasks can have an assignee and a due date counted from the workflow start, the employee's start date or end date. The workflow page shows Due soon and Overdue, and a new cron job (`cron/workflow_cron.php`, every 15 minutes) sends one reminder per task per state as an in-app notification.
- **Approval tasks.** A task can need approval from the employee's manager, a user or a role. Approvals record who, when and a comment; a rejection pauses the workflow and notifies the person who started it.
- **Automated tasks.** A task can create a ticket, queue an email, notify an agent, emit a webhook event or disable the employee's portal login (offboarding only; nothing is deleted). Failures are retried, logged to a new task log and the audit trail, and fall back to a manual task that an agent can finish by hand or run again.
- **Preview.** A dry run on the person's page shows the tasks, their order, resolved due dates and what each action would do, without writing or sending anything.
- **Start from events (off by default).** New setting "Start workflows automatically" raises `employee.hired` and `employee.terminated` from the contact form, the People import and the Odoo sync, and a new event-rule action "Start an employee workflow" starts a template once per person.
- Fix: a workflow task could be completed, skipped or reopened through a different workflow's page; the task must now belong to the workflow whose department access was checked.
- Database migration 2.6.134. Existing templates and runs are unchanged. See `docs/EMPLOYEE-LIFECYCLE-WORKFLOWS.md`.

### Slack and Microsoft Teams notifications

- **A webhook can now post to Slack or Microsoft Teams.** Administration > Webhooks > Add Webhook has a Destination type (Generic, Slack, Teams). Slack gets a Block Kit message; Teams gets a Workflows (Power Automate) webhook message with an Adaptive Card 1.4 (the classic Office 365 connector format is retired). Each message shows title, priority, client, status and an Open ticket button. Generic webhooks are unchanged.
- **Routing per destination:** the events it listens to, a minimum ticket priority and an optional client list. A **Send test message** button on the edit dialog sends a clearly labelled message and shows the HTTP result.
- **Safe by default:** the URL is stored encrypted and never shown or logged; https only, public addresses only (checked on save and again on send, connection pinned, redirects not followed); ticket text is never treated as markup or as @channel / @here / mentions. Delivery goes through the existing job queue and retry schedule, and the Deliveries list shows a Slack or Teams badge.
- Not included: interactive buttons, slash commands and signing-secret endpoints. See docs/SLACK_TEAMS_SETUP.md. Tested against local mock servers only, not a real Slack workspace or Teams tenant.
- Database update 2.6.135 (webhook type, priority and client filter columns).

### Entra and Intune sync hardening

- **Microsoft Graph client hardened** (tested against a local mock, not a real tenant): the access token is cached encrypted and refreshed 5 minutes before expiry, 429/503/504 are retried honouring Retry-After (capped), requests time out, paging is bounded (page cap, loop detection, and a page link to another host is refused so the token is never sent elsewhere).
- **Clear errors:** sign-in failed, admin consent missing (names the permission, for example DeviceManagementManagedDevices.Read.All), throttled, unreachable, not available for this tenant. They show on the Integrations page and in the Intune sync log. Test Connection now lists the permissions granted to the app and probes each enabled feature.
- **Sync Now** and the cron job share one sync service (one run at a time, a 2 minute limit, same log).
- New docs/ENTRA_INTUNE_SETUP.md: exactly what a real tenant needs and a first-live-sync checklist. Live-tenant behaviour is unverified.
- Database update 2.6.135 (token cache and error code columns).

## [26.10.20] RivetIT — one event bus, Redis guards, Audit trail, SSRF hardening

### One event bus: queued webhooks, event rules and the job queue (rivet-core 0.15)

- **Webhooks are now queued, signed and retried through the job queue.** An event creates one background job per subscribed endpoint; the body is signed (HMAC-SHA256) and identical on every retry. A failed delivery is retried after 1, 5, 30 and 120 minutes, then set aside as failed. The Webhooks page shows every attempt, including retries. Deliveries go out right after the page responds (and the main cron processes any left over), so they no longer wait for a schedule.
- **Every audit event can be subscribed to or automated.** Logins, setting changes, workflow, problem and change events and the rest now flow through the same bus as ticket events, and the Webhooks event list includes every event type this server has recorded.
- **New: Administration > Event rules.** When an event happens (optionally only if fields match), create a ticket, notify a user or call a webhook. `{field}` placeholders insert values from the event. Rules run through the job queue and each run is on the audit trail.
- **New: Administration > Job queue.** Counts, the jobs, error details, Retry for failed jobs, Process jobs now.
- **Redis guards.** Sign-in is throttled (10 attempts per account and 30 per address every 5 minutes, on top of the existing lockout), every cron script now runs one copy at a time, and a database update cannot be started twice. All fail open if Redis is down.
- Requires rivet-core 0.15.1 (`composer install`). No database migration.

## [26.10.19] RivetIT — fix: blank Update page before the database update

Fixes a blank **Administration > Update** page on a server that had pulled 26.10.18 but not yet run **Update Database**: the new release-channel setting did not exist yet and its lookup raised an error. The page now renders, shows the channel from the checked-out branch, and saving the channel before the database update says to run Update Database first. No database change.

## [26.10.18] RivetIT — Release channel (Production / Beta)

Database migration 2.6.132 applies with **Update Database**. No other changes since 26.10.17.

### Release channel: Production or Beta

- **Administration > Update has a Release channel switch.** Production follows the `main` branch (tested releases); Beta follows `beta` (early access, changes more often). Each server chooses its own. The update check, **Update App**, the force update and `scripts/update_cli.php` (and so `deploy/update.sh`) all follow the chosen channel and move the server onto its branch.
- **A server never goes backwards.** Switching to a channel whose latest release is older than the code already running is refused with an explanation, because the database may already be newer than that code can read. It becomes possible once the release catches up. A switch that would overwrite hand-edited files is refused and leaves them untouched.
- Existing servers keep following the branch they are on today (a server on `beta` starts as Beta, everything else as Production), so nothing moves by itself. Database migration 2.6.132 adds the setting.

## [26.10.17] RivetIT — SLA pause, resolution time rules, compliance status and saved-view filters

Database migrations 2.6.125 to 2.6.131 apply with **Update Database**. Requires rivet-core 0.14.0 (`composer install`). Consolidates the entries that were listed as Unreleased after 26.10.15. The tag `v26.10.16` was published before these notes and the version number were committed, so it reports 26.10.15; this release supersedes it.

### Customisable ticket view filters

- **Edit the filters a saved view uses.** The view's Edit dialog (and Save Current View) now has a filter form instead of a fixed query: show Open, Closed or All tickets or pick specific statuses (new statuses you create appear automatically), assigned to anyone / me / unassigned / a named agent, priority, on-site or remote, overdue or due today, board, category and tags. The dialog also describes in plain words what the view currently does. Renaming a view without touching the form leaves its filters alone.
- Only validated choices are stored (unknown ids and junk values are dropped), a view with several statuses or tags now highlights correctly when active, and shared views can still only be edited by those allowed to. No database change.

### SLA no longer breaches while waiting on someone

- **Waiting statuses pause the SLA clock.** A ticket set to Waiting on Customer, Employee or Vendor (or On Hold) is no longer shown as breached because of the wait. While paused the clock is frozen: it never drifts into "Breached", the time spent paused is added back to the due date when the ticket moves on, and a ticket that was already past due before it was paused stays breached.
- **You choose which statuses pause it.** Administration > Ticket Statuses has a new **Pauses the SLA clock** option on every status, in the create dialog and the edit dialog, and an SLA clock column in the list. A status created later can opt in the same way, so the setting follows your own statuses. Saving a status updates the open tickets already in it. An SLA policy's own pause list still works and adds to this.
- **Every way of changing status is covered.** Agent status change, kanban drag, the API (including agent replies that move a ticket to Waiting on Customer), automation rules, and a customer reply that ends the wait all start or stop the pause. Anything that slips through is repaired when the ticket is opened and by the scheduled job. Ticket list, dashboard, ticket page and escalation rules all agree.
- Contract-hour SLAs (no policy) now also add paused time back. Database migration 2.6.131 adds the option and turns it on for On Hold and every status starting with "Waiting", then pauses open tickets already waiting.

### Resolution time rules

- **Only resolved tickets count toward average resolution time.** An open ticket, one in an "Unresolved" status, or one that was reopened and not yet resolved again is left out of every average (dashboard tile, ticket reports, per-technician figures and the API).
- **Reopening restarts the clock.** The time to resolve a reopened ticket is measured from the moment it was reopened to when it is resolved again, not from the original creation date. Creation dates are never changed. Every way of reopening is covered: agent status change, kanban, the department portal and guest link, the CSAT low-rating auto-reopen, automation and scheduled reopen, and the API. Moving or re-saving a ticket that is already open does not reset anything.
- Resolution time now ends at the resolved date (older tickets closed without one use the close date), instead of the close date, so a ticket that sits resolved before auto-closing is not penalised. SLA targets and SLA breach tracking are unchanged.
- Database migration 2.6.130 adds `ticket_resolution_started_at`. Existing tickets keep a blank start, so their time still runs from creation.

### Compliance status

- **Administration > Compliance status.** A live view of how this installation measures up against common security controls, tagged to ISO/IEC 27001, SOC 2, PCI DSS and HIPAA, with a score per framework. Automatic checks cover multi-factor authentication (agents and administrators), administrator count, session lifetime, HTTPS-only, vault key, backups, API-key expiry, dormant agents, credential rotation, schema currency, audit recording, retention against the chosen preset and, when the module is on, overdue required training.
- **Manual checklist with sign-off.** Thirteen things software cannot see (policy review, risk assessment, access review, restore test, incident-response test and so on). Record who reviewed, when, the next due date and a note; items show as current, due soon or overdue. Every review is kept (append-only).
- **Snapshots and auditor export.** Save a snapshot at any time (one is also saved automatically each month, and kept). Download a CSV or a printable report for the whole position or a single framework, from the live view or from any snapshot. Saving, recording and exporting are written to the audit trail.
- **Share a report on the portal.** On a saved snapshot, choose Share to publish it, with an optional message, for everyone who can sign in to the department portal. They see it under a Security menu item: framework scores, the title and result of each check, and the status and last-review date of each checklist item. Counts, account names, reviewer names, notes and settings values are never shared. Nothing is shown until an administrator publishes, a newer snapshot does not replace what is shared, and Stop sharing removes it. Publishing and unpublishing are audited. Database migration 2.6.127 adds the table; rivet-core 0.10.0.
- **NIST SP 800-171 Rev 2 / CMMC Level 2** is a fifth framework: every check and checklist item that maps to it carries requirement numbers (indicative; CMMC Level 2 corresponds to the 110 requirements). Database migration 2.6.128 adds `subject_id` to the compliance tables (required by rivet-core 0.12). rivet-core 0.12.0.
- **Who is responsible.** If a managed service provider looks after part of your compliance, choose them (from Vendors) for a whole section, or for a single item that differs. Unassigned items are your own staff. The choice shows beside each item, in CSV and printable exports, in snapshots and on the shared portal page. Changes are audited. Database migration 2.6.129 adds the table.
- **NIST 800-171 / CMMC retention preset** (Compliance settings): a 365-day minimum. 800-171 requires audit logs to be retained but sets no number, so this is the common choice to define in your policy. rivet-core 0.14.0.
- Fixed: the "Application and database are up to date" check showed "Version information is unavailable" because the page does not load the version file; it now reads it itself.
- This is a self-assessment aid, not a certification or an audit opinion; control references are indicative and should be confirmed against the current text of each standard.
- Database migration 2.6.126 adds the two tables (created by rivet-core's own migration runner). Upgraded to rivet-core 0.9.0.

### Compliance settings

- **Administration > Settings > Compliance.** Pick a retention preset (ISO/IEC 27001, SOC 2, PCI DSS or HIPAA) and set how long the audit trail and the activity logs are kept. A preset is a **minimum**: records are never deleted younger than it (365 days, or 6 years for HIPAA), even if a number is set lower, and the hourly cleanup enforces it, not just the form. 0 keeps records forever and is always allowed. A preset helps meet a retention requirement; it does not make an organization compliant on its own.
- The audit trail (sign-ins, setting changes, Remote MCP tool calls) now has its own retention, separate from the activity logs, webhook delivery log and finished background jobs. It defaults to 365 days, which keeps more than before.
- Saving the page is itself recorded in the audit trail with the before and after values. Security > Log retention honours a preset's minimum too.
- Database migration 2.6.125 adds the two settings. Upgraded to rivet-core 0.8.0.

### security follow-ups and log retention

- **Request ids are server-assigned.** The audit trail used to store whatever `X-Request-ID` header a client sent, and the MCP endpoint read the same variable. Both now use a server-generated id (`$_SERVER['RIVET_REQUEST_ID']`, which `mcp_server/index.php` sets); a client header is never stored.
- **Remote MCP: no more preselected agent.** The "link this sign-in to an agent" list no longer preselects the agent whose email matches the token's email claim. The email is only a hint from the sign-in provider, so you now choose the agent yourself.
- **Log retention covers RivetCore's tables.** `cron/cron.php` also prunes the audit trail, the webhook delivery log and finished integration jobs at the existing "log retention" horizon (0 keeps everything).
- Upgraded to rivet-core 0.7.1, which fixes a crash on a job's fifth failed attempt (the default limit) and PDF import on PHP 8.2.

## [26.10.15] RivetIT — RivetCore, company SSO for agents, safer updates and a round of fixes

Pre-release. Database migrations 2.6.122 to 2.6.124 apply with **Update Database**, and one click now applies every pending step.

**Updates and installs**
- One Update Database run applies all pending migrations (each step used to test a version fixed when the page loaded, so only one step ran per click). The browser/Docker installer now stamps the real schema version of `db.sql` and runs the migrations after it; before, a browser install lacked columns such as `training_lessons.lesson_requires_previous`.
- The in-app Update installs the PHP packages after pulling (`composer install --no-dev`, in a private temporary composer home, without plugins or scripts) and restores composer-generated `vendor/composer` files before the pull, so a pull is not blocked by them. A composer failure is shown as a warning. The Update screen now reports git errors instead of "Update successful".

**Agent sign-in with company SSO** (OpenID Connect; off by default, migration 2.6.122): linked agents only, administrators excluded, an agent's own two-factor code is still required, the credential vault stays locked, link changes are audited. Tested end to end with Authentik, Keycloak 26.8 and Ory Hydra 2.3 (`tests/e2e_oidc/`, `docs/OPENID_CONNECT_PORTAL.md`).

**Security and permissions:** the last active administrator cannot be demoted; legacy API keys act as an administrator as documented; the credentials CSV export needs Full access; RMM policy save, delete and remove need level 2; the incident-response password reset touches agents only; the portal ends sessions when switched off, hides system replies from employees and shows the Contacts tile only to primary/technical contacts; log retention of 0 keeps logs instead of deleting them.

**Fixes** across tickets, projects and calendar, departments and people (shared sites in pickers, contact delete removes the portal login), infrastructure (rack model, domain expiry, software seat links, OTP export), RMM, reports, training wording, Docker scheduled jobs and the interface (bulk deletes ask for confirmation, sort direction, "All Time" range, light theme, page sizes, a single breadcrumb on the Redis page). The full list, and the items still waiting on a product decision, are in issue #29.

**Behaviour changes to know about:** portal ticket pages no longer show System notes to employees; contract pages open for Technicians; project delete also removes project-only tasks and milestones; printer and drive hard deletes stay hidden until `config_destructive_deletes_enable` is set; the Email Sent badge only shows with SMTP; problem linking takes ticket numbers only; the CSP allows `data:` fonts; the theme preference gains a "light" value.

### Redis is installed with RivetIT

`deploy/install.sh` now starts a dedicated Redis (`rivetit-redis`, `127.0.0.1:6380`, loopback only, no persistence, 256 MB limit with `volatile-lru`) where
it used to install the `redis-server` package and start the stock instance on 6379, which the app never looks at, so a fresh install quietly ran without live
ticket and chat updates, rate limits or job locks. `deploy/update.sh` adds the same instance to existing installs on their next update. Both are idempotent and
never fatal (Redis stays optional), the config is written once and kept, and a listener already on 6380 is left alone. See `docs/REDIS.md`.

### RivetCore: shared package, Audit first

RivetIT now consumes **RivetCore** (`rivet/rivet-core`, tagged releases from github.com/TheTractorHacker/rivet-core), a
package of edition-neutral services shared with RivetMSP. Audit is the first module: `ITFlow\Audit\AuditService` is now a
thin compatibility shim over `RivetCore\Audit\AuditService`, so every existing caller (login, SSO, MCP, Training) is
unchanged. The shim falls back to the original direct insert if the package is not installed yet (the short window
between `git pull` and `composer install` during an update). Storage goes through a Core-owned `DatabaseInterface`;
RivetIT's implementation is `src/Core/Adapter/Database/MysqliDatabaseAdapter.php` and reuses the existing mysqli
connection. Database migration 2.6.124 runs RivetCore's own migration runner (state in `rivet_core_migrations`,
independent of this database version); it is a no-op for `audit_events`, which already exists. Summaries are now
truncated to the column width before insert. Adapter and shim tests live in `tests/core/` and run against a scratch
database. No behavior changes for users; MySQL/MariaDB is unchanged.

Redis is the second module: `ITFlow\Redis\Lock`, `RateLimit` and `RedisSettings` keep their static API and `rivetit:` key layout
but now delegate to RivetCore (`LockManager`, `RateLimiter`, `RedisAdmin`), and `health/ready.php` runs RivetCore's
`ReadinessChecker`. Connection settings still resolve in RivetIT (environment, then Administration > Redis, then the default);
Redis stays optional and everything still fails open, including during the moment between `git pull` and `composer install`.

Cron and Jobs are the third and fourth modules: `ITFlow\Cron\JobRunner` and `JobCatalog` and `ITFlow\Jobs\JobQueue` keep their API and
delegate to RivetCore (the job list itself stays RivetIT data; the runner keeps its `/tmp/rivetit-jobs` state directory). Two fixes ride along: the
queue's `claim()` is now safe for concurrent workers and returns the claimed state, so a failed job's attempt number and retry backoff are
correct (the old worker used a pre-claim snapshot, so the first failure waited two hours instead of one minute); and a job that exits without a
trailing newline no longer hides its exit status in the Cron Manager.

MCP and ITSM are the fifth and sixth modules. Remote MCP's config resolution, token-claim checks, tool pipeline (rate limit, role check, audit row, standard envelope),
unlinked-identity capture and linking, diagnostics and discovery cache now live in RivetCore; the SDK wiring (`mcp_server/`), every tool's SQL and the `users` queries stay in
RivetIT (`src/Core/Adapter/Mcp/UsersAgentDirectory.php`). Problem and Change management delegate to RivetCore's `ProblemService` / `ChangeService` (status tables are now public
constants there); the ticket link stays in RivetIT. Database migration 2.6.124 also records Core migrations 0003 and 0004, which are no-ops here because the tables already exist.
The composer repository entry now uses `no-api`, so installs clone over HTTPS instead of calling the GitHub API (avoids anonymous rate limits on deploy).

Webhooks, Automation, Workflow, KB converters and Knowledge are the seventh to eleventh modules. `ITFlow\Webhooks\WebhookDispatcher`, `Automation\AutomationRuleEvaluator`,
`Workflow\WorkflowService` and `Knowledge\CredentialReferenceRenderer` keep their API and delegate to RivetCore (webhook subscribers still come from RivetIT's `webhooks` table through
`Core\Adapter\Webhooks\WebhooksTableSubscriptions`; both `X-ITFlow-*` and `X-RivetIT-*` headers are still sent). The DOCX and PDF converters moved to RivetCore unchanged and
`ITFlow\KB\DocxConverter`, `PdfConverter` and their exceptions are class aliases of the Core classes, so Training and the KB import pages need no changes (output was verified
byte-identical to the previous implementation). Starting a workflow run is now atomic. Authorization stays in RivetIT: `Security\AuthorizationService` is only a wrapper over
`lookupUserPermission()` and `enforceClientAccess()`, so there is nothing shareable to extract. KB media tokens, the media URL rewriter, the HTML importer and the Metrics subsystem also
stay in RivetIT for now (they are bound to RivetIT's signing keys, URLs and RMM tables).

### Redis building blocks and a wider read-only MCP

Remote MCP (still off by default) now has eight more read-only tools: ticket search and detail, asset search and
detail, clients, contacts, and knowledge-base search and articles. All go through one pipeline: role and client-scope
checks, a per-agent rate limit, an `audit_events` row per call, and a standard response envelope. Tools now publish
as `rivetit_*` (previously the SDK showed bare method names). Redis gains configurable connection settings
(`RIVETIT_REDIS_*`), a fail-open lock and rate limiter in `src/Redis/`, a guard on the integration worker, and
`health/live.php` / `health/ready.php`. Remote MCP is now set up from **Administration → Settings → Remote MCP** instead of server files: issuer and
audience are saved in settings (the `RIVETIT_MCP_*` variables still override them, and `RIVETIT_MCP_ENABLED=0` remains a
hard off), one-click health checks explain what is wrong in plain language, and people who sign in but are not linked yet
are listed so an administrator can link them to an agent in one click. Database migration 2.6.123 adds the two settings
columns and the `mcp_unlinked_identities` table. The Cron Manager now describes each job in plain language, shows its
last activity and latest output, and has a per-job **Run now** (output and exit code are shown in the table). Jobs that
send real email, write to outside systems, or need arguments are never startable from the page; the reason is shown
instead. UniFi sync can also be started from there. New **Server status & tasks** and **Redis** pages under Maintenance
replace most terminal checks: disk, backups (including the encrypted disaster-recovery archives), jobs and Redis health in
one view with copy-ready commands for the few root-only tasks, and Redis host, port, password, memory limit and cache
clearing are editable in the browser (migration 2.6.123 adds the settings columns; the `RIVETIT_REDIS_*` variables still
override). See `docs/REDIS.md` and `docs/REMOTE_MCP.md`.

## [26.10.14] RivetIT — Odoo tab, easier Odoo and OpenID Connect sign-in

Database migrations 2.6.120 and 2.6.121 add two OpenID Connect settings. Both default to the previous behavior, so
existing sign-ins are unchanged.

- **Integrations > Odoo.** The Odoo connection, a sync summary, Department Portal sign-in, Odoo field mapping, employee
  links with the nightly sync, and recent syncs now share one tab. Directory Sync is Microsoft and Google only. The
  employee-link section left the Training settings page, which keeps a pointer; related notifications open the Odoo tab.
- **OpenID Connect for the Department Portal.** Optional first sign-in linking by email (off by default) stores the
  provider subject on a login set to OpenID Connect with a blank subject; a separate setting controls whether the provider
  must report the email as verified (on by default; Authentik reports it as false unless configured). Failed sign-ins now
  log which check failed (fixed messages, the endpoint path, HTTP status and the standard OAuth error code; never tokens,
  codes, credentials or response bodies).
- **Odoo addon for Odoo 19 and 20.** One source tree builds both zips (`odoo_addons/build_zips.sh`). Setup is native:
  one RivetIT address fills both URLs, the secret is set or generated in the form, an optional "All employees may use it"
  switch, plain explanation pages instead of raw errors, and a Check setup button. Upgrading keeps existing
  integrations. Tested on Odoo 19.0 and 20.0.
- Odoo Department Portal sign-in is labelled Experimental and remains off by default.

## [26.10.13] RivetIT — dedicated MCP access-token audience

The disabled-by-default remote MCP preview now rejects tokens with additional
audiences, even when the configured MCP audience is also present. This enforces
the dedicated-audience setup documented for the external OAuth provider. No
database migration is required.

## [26.10.12] RivetIT — stricter OpenID Connect token checks

The disabled-by-default Department Portal SSO preview now requires numeric ID-token
expiration and issued-at claims, rejects future-issued tokens, and rejects
untrusted extra audiences or a mismatched authorized party. No database
migration is required. Existing local and Microsoft sign-in paths are unchanged.

## [26.10.11] RivetIT — quieter cron notifications

Database migration 2.6.118 removes existing cron-only notices. Successful
cron runs and mail-queue failures remain visible in application logs without
creating notifications. Alerts about tickets, mail delivery, and expiring
assets still work as before.

## [26.10.10] RivetIT — remote MCP preview

No database migration is required. The remote MCP endpoint is disabled by default
and requires a dedicated external OAuth issuer before use.

- Add Streamable HTTP and OAuth protected-resource discovery with signed,
  audience-bound, short-lived access-token checks.
- Map an OAuth subject to one active RivetIT agent and recheck existing role and
  department access in read-only profile and recent-ticket tools.
- Add an Admin agent identity mapping, deployment routing, and setup guide.
  No write tools or RivetIT API keys are exposed through MCP.

## [26.10.9] RivetIT — Odoo Department Portal SSO preview

Database migration 2.6.117 is required. Odoo sign-in is disabled by default
until the `rivetit_sso` Odoo 19 addon is installed and configured.

- Add a browser-bound Odoo authorization-code handoff with PKCE and a dedicated
  server-side exchange credential. Codes expire in 60 seconds and the addon
  consumes each code atomically.
- Use existing Odoo employee links to find one active Department Portal login;
  email changes do not change the mapping and duplicate links fail closed.
- Add masked Admin settings, a connection test that signs in no one, and an
  Odoo sign-in choice for linked Department Logins.
- Include the Odoo 19 addon, setup and rollback guide, and callback-log
  suppression in the Nginx deployment template.

## [26.10.8] RivetIT — API reference production fix

No database migration is required. Load the reference through the API's
extensionless OpenAPI route, which returns the correct YAML content type on
production servers. Keep downloads named `rivetit-openapi.yaml`. Allow the
reference page to be embedded by the same-origin Admin page in the Nginx
deployment template.

## [26.10.7] RivetIT — API reference layout and code examples

No database migration is required.

- Replace the API reference viewer with a locally hosted Scalar build. The
  reference uses the available width on its overview and offers request examples
  in Python, PHP, C/Libcurl, and other clients for every endpoint.
- Add a C++ libcurl example and explain how to use the per-endpoint C examples
  from C++. Remove the unused AI and MCP controls from the reference.
- Give the embedded Admin reference more space and update its instructions.
- Point the OpenAPI drift check at RivetIT-Mobile instead of the former internal
  Android app.

## [26.10.6] RivetIT — Department Portal OpenID Connect preview

Database migration 2.6.116 is required. The provider is disabled by default.

- Add OpenID Connect authorization-code sign-in with PKCE for Department Portal
  accounts, using issuer discovery and signed ID tokens from a compatible
  Authentik, Keycloak, or Ory Hydra provider.
- Bind each portal account explicitly to the provider issuer and immutable
  subject. A matching email alone never creates a login. Disabled, archived,
  unmapped, and ambiguous accounts are rejected.
- Add masked provider settings and account-mapping controls in Administration.
  Existing local and Microsoft Entra sign-in remain available.
- Document setup and recovery in `docs/OPENID_CONNECT_PORTAL.md`. Agent SSO and
  single logout are outside this preview.

## [26.10.5] RivetIT — Vacation-return ticket automation

Database migration 2.6.115 is required.

- Record a requester's vacation start and end dates on their contact profile.
- Vacation-return automation rules reopen tickets closed during that window
  after the end date, with an audit note and run log. Tickets closed before a
  rule existed and tickets already reopened are skipped.
- The rule form selects the Reopen ticket action when the vacation trigger is
  chosen. Conditions are optional for this trigger.

## [26.10.4] RivetIT — API access and automation

Database migrations 2.6.113–2.6.114 are required.

- API documentation uses a locally hosted Redoc reference with endpoint search
  and complete request/response schemas, also embedded in Administration.
- New API keys default to read-only access, an explicitly selected department,
  and 30-day expiration. Delete/archive permission requires separate opt-in.
  Optional IPv4/IPv6 addresses and CIDR networks restrict key usage. Existing
  keys retain their previous scopes and delete permissions.
- Removed Quotes, Invoices, Expenses, Products, invoice line items, and related
  financial reports from the API and OpenAPI specification. Integrations using
  those endpoints must stop calling them.
- Scheduled ticket rules can run once per ticket. Rule forms are wider,
  adapt to mobile screens, and retain category/template/script selectors in
  additional rows. Vacation handling in issue #22 remains open.
- Removed underlines from Administration directory card hover states.

## [26.10.3] RivetIT — Admin settings and upload polish

No database migration is required.

- Removed invoice and quote sections from Notification Settings without clearing
  their saved values when other notification settings are saved.
- Joined icon and dropdown controls across Admin settings, centered the Calendar
  Sync guide numbers, and removed white corners from dark modal headers.
- Gave file uploads a consistent browse and drag-and-drop surface across the app,
  client portal, and installer, with accepted-type and server-limit hints. Company
  logo and favicon controls have clearer spacing and actions.
- Moved AI provider management into AI Settings. The former provider URL now
  redirects there. Improved the Webhooks page's layout, empty states, and delivery
  summary query.

## [26.10.2] RivetIT — Visual cron schedules

No database migration is required.

- Admin > Maintenance > Scheduled jobs now offers a visual editor for minute,
  hourly, daily, weekly, and monthly schedules, with a custom cron expression
  option. Each job shows a plain-language schedule and previews changes before
  saving. The existing per-installation Cron Manager validates and writes them.
- Breadcrumb text is larger throughout the app and on Admin detail pages.

## [26.10.1] RivetIT — Admin navigation and scheduled jobs

No database migration is required.

- Admin navigation is shorter and easier to scan. Settings, Tags & categories,
  Ticketing, Templates, and Maintenance have grouped directory pages with clear
  descriptions and return links. The template quick-add actions remain available.
- App, department, and portal navigation have tighter spacing and clearer labels.
- The installer provisions a RivetIT-named cron file for each installation.
  Admin > Maintenance > Scheduled jobs shows that installation's jobs and lets
  administrators edit its schedule without changing another installation's file.
- Scheduled backup jobs load their saved encryption and S3 settings.

## [26.10] RivetIT — Interactive organizational chart

No database migration is required. The organization chart remains read-only
and uses the existing contact manager links and access rules.

- A compact, searchable employee list opens first and remains available if
  JavaScript or the chart library cannot load.
- The interactive chart uses locally hosted, pinned D3 libraries. Open Chart
  to load it on demand, then pan, zoom, fit, expand or collapse branches.
- Search focuses an employee and highlights their authorized reporting path.
  Department, location, and employment-status filters retain needed ancestors
  as labeled context. Missing managers and reporting cycles remain visible as
  data-quality warnings without exposing inaccessible contacts.
- The chart uses smaller cards and a bounded canvas. The list is available for
  keyboard navigation and smaller screens.
- This release also includes the documentation, portal, setup, and training
  fixes merged since the preceding GitHub release.

## [Unreleased] RivetIT - Telemetry removed, the repository moved, clean defaults for new installs
No database change (still 2.6.99). Finishes the rename below: the last things that actively pointed at
`itflow.org`, or still said the repository "has not moved", are addressed.

### New Features & Updates
- **The repository moved**: `github.com/TheTractorHacker/ITFlow-Internal-IT` → `github.com/TheTractorHacker/RivetIT`
  (still private). `includes/branding.php`'s `APP_REPO_URL` default, `composer.json`, `deploy/install.sh`,
  the systemd unit templates, `README.md`, `SECURITY.md` and `docs/DEPLOYMENT.md` all point at the new URL.
  GitHub redirects the old one indefinitely, but every install should still run
  `git remote set-url origin <new-url>` and, if it has one, `git remote set-url fork <new-url>` (keep `fork`
  fetch-only) rather than rely on that. Done on this box; both remotes fetch cleanly against the new name.
- **New installs get `rivetit`-named database defaults** instead of `itflow`: `.env.example`'s suggested
  `DB_NAME`/`DB_USER`, and `deploy/install.sh`'s empty-domain fallback name. Safe for existing installs —
  `.env.example` is only ever copied once to a real `.env`, and `docker-compose.yml`'s own fallback (used only
  when `.env` sets neither) is unchanged, since a stack that relied on it really does have a database named
  `itflow` inside the `itflow_db_data` volume.
- Confirmed no seeded install data (`db.sql`, the setup wizard, `setup_cli.php`) mentions ITFlow — the company
  name is always entered by the installer, never defaulted, and `installation_id` is an unprefixed random string.

### Fixes
- **The telemetry feature is removed**, not just left disabled: it was the last thing in the app that actively
  contacted `itflow.org`. It used to POST installation and company details to the upstream ITFlow project's
  `telemetry.itflow.org`, opt-in, from Admin > Settings > Telemetry, the setup wizard's last step, and
  `scripts/setup_cli.php`; `cron/cron.php` sent the same payload on a schedule when enabled. RivetIT now sends
  nothing anywhere; `config_telemetry` keeps its column, always read and written as `0`.
- **`admin/post/update.php` always sent telemetry**, regardless of the setting: its condition was
  `$config_telemetry > 0 OR $config_telemetry = 2`, a stray `=` instead of `==`, so it was unconditionally true
  on every "Update App" click. Found while removing the feature above. Harmless on installs that left telemetry
  at its default (Disabled) — nothing was actually sent — but fixed regardless.
- **Both force-update paths had a stale `origin/master`**, an upstream leftover from before this project's
  default branch was `main`: `admin/post/update.php` (fixed alongside the telemetry bug) and
  `scripts/update_cli.php --force_update` (fixed here). Neither path had run on this live install, whose Update
  App / FORCE Update App buttons already used `main`.

## [Unreleased] RivetIT - ITFlow Internal IT is now RivetIT
No database change (still 2.6.99) and no version reset (still 26.09). Nothing to run: pull the code as usual. RivetIT
is a free and open-source internal IT operations platform for managing service requests, users, devices,
documentation, automation, integrations, and employee training from one centralized system. This is a rename and a
product identity, not a rewrite: every feature, route, API endpoint and field, integration and stored record works
exactly as before.

### New Features & Updates
- **The product is called RivetIT** wherever the software names itself: the application chrome, login and setup,
  the About / debug page, e-mails and notifications about the system, PDFs and the training kiosk, the REST API
  docs, the installer and deployment scripts, the Docker files and the documentation. The company name and logo
  from Settings > Company still brand the install itself and keep precedence over the RivetIT mark.
- **One place for the name and links:** `includes/branding.php` defines `APP_NAME`, the descriptions, the project
  links (`APP_REPO_URL`, `APP_DOCS_URL`, `APP_SUPPORT_URL`, ...) and the logo paths. Each can be overridden with a
  constant defined earlier (e.g. in `config.php`) or a `RIVETIT_<NAME>` environment variable; Docker Compose passes
  the common ones through from `.env`. The repository is private, so the links built from it (docs, source, issue
  tracker, changelog, tags) stay hidden until `APP_REPO_PUBLIC` is set to `1`; pages show plain text or nothing
  instead of a link that would be a GitHub 404 for staff, and new installs no longer get a "Docs" custom link.
- New `README.md`, `NOTICE` (GPL-3.0; credits ITFlow by itflow-org and the MSP fork by TractorHacker / Foley IT),
  `REBRANDING.md` (every name that was kept and why), `CONTRIBUTING.md`, and a `SECURITY.md` that points at this
  repository's private security advisories. `composer.json` gains the project metadata (`rivetit/rivetit`,
  `GPL-3.0-only`); its `ITFlow\` autoload namespace is unchanged.
- **RivetIT mark and favicon:** `img/branding/` holds the logo, dark logo, mark and favicon (SVG, plus
  `favicon.ico`), and the root `/favicon.ico` is the RivetIT icon instead of the upstream paper plane. The login
  page shows the mark and "Welcome to RivetIT" when no company logo is set; an uploaded company logo or favicon
  still wins. The footer reads "RivetIT 26.09" (the upstream docs, forum and services links are gone; "Docs ·
  Source" are added once the repository is public), and the About / debug page shows "RivetIT | Version 26.09",
  the source repository, the license and a "Based on ITFlow" credit. The wordmark in `logo.svg` /
  `logo-dark.svg` is drawn as outlines, so it no longer depends on the fonts installed on the viewing system.
- **E-mails from existing installs say RivetIT:** `config.php` still holds `$config_app_name` (setup wrote
  `ITFlow Internal IT`); the old defaults `ITFlow` and `ITFlow Internal IT`, or an empty value, now mean RivetIT at
  runtime. A name an administrator chose is kept, and `config.php` is never rewritten. New installs write an empty
  value, which means the product name, so a later rename or `RIVETIT_APP_NAME` reaches their e-mails too.
- **Webhooks** also send `X-RivetIT-Signature` and `X-RivetIT-Event`, with the same values as `X-ITFlow-Signature`
  and `X-ITFlow-Event`, which stay: existing receivers keep verifying the old names.
- **Display-only identity strings** now say RivetIT: the authenticator-app label and passkey name for new
  enrolments (existing authenticators and passkeys keep working), the calendar feed's PRODID and file name, the
  test push title, the Stripe payment description (the `itflow_*` metadata keys stay), the API token label for
  passkey logins, the outgoing User-Agent for address lookups (`RivetIT/26.09 (+<repository>; ...)`) and training
  video lookups (`RivetIT-Training/1.0`), the training PDF creator and transcript footer, the backup
  `version.txt` and SQL dump header (the backup file names stay), the kiosk web-app name ("RivetIT Training";
  kiosks already added to a home screen keep their name) and the wording around new Odoo write-back lines
  ("Record of truth: RivetIT", "RivetIT ref:"; the `[ITFLOW:…]` marker is unchanged, and lines written before keep
  their wording).

### Fixes
- **Admin > Update: "Latest Release"** linked to the releases of the old MSP fork (`TheTractorHacker/itflow`); it
  now shows the latest tag of this repository (a link to its tag list once the repository is public). The page
  shows the RivetIT version (26.09, as in the footer) with the git release tag below it, and says where updates
  come from: the check compares with the `fork` remote, now named by a constant, `APP_UPDATE_REMOTE` (default
  `fork`, still pointing where it did), while **Update App** runs `git pull` from the branch's upstream (`origin`).
- **Fresh installs start with ticket charges off**, like the other billing modules: the column default turned them
  on, showing Products, the Ticket Charges report and charge fields until Settings > Modules was first saved.
- **Internal-IT wording**: browser tab titles say Departments, Tickets by Department and the other department
  report names instead of the file names (Clients, Ticket By Client, ...), and KB, RMM, SLA, CSAT, API and IT in
  capitals; the dashboard tile is "Waiting on Employee" and counts tickets in a status of that name (or the
  upstream "Waiting on Customer"), where it always showed 0 on installs that had renamed the status; the Training
  switch on Settings > Modules no longer calls the kiosk and records "later phases"; the API docs no longer name
  a product they never explain.
- **Setup wizard:** the sidebar step numbers match the step cards (Welcome is not numbered, and step 5 is "Region
  and Language" in both).

### Upgrade notes
- **Docker Compose:** the containers are now named `rivetit-web` and `rivetit-db` and the built image
  `rivetit-web:local`. Run `git pull` then `docker compose up -d --build`: both containers are recreated under the
  new names on the same `itflow_db_data` volume, so the data is untouched. The service keys (`app`, `db`), the
  `DB_NAME` / `DB_USER` defaults (`itflow`) and the volume name are unchanged on purpose. To run two stacks on one
  host, set `RIVETIT_CONTAINER_PREFIX` in `.env`; it prefixes both containers and the image tag. **A host that
  already runs two or more stacks** must set a different prefix in every stack's `.env` but one **before** its
  `docker compose up`, otherwise the second stack stops with "container name /rivetit-db is already in use".
  Scripts should use `docker compose exec app|db ...`.
- **Installer secrets:** `scripts/setup_cli.php` reads `RIVETIT_DB_PASSWORD` / `RIVETIT_ADMIN_PASSWORD`. The old
  names `ITFLOW_DB_PASSWORD` / `ITFLOW_ADMIN_PASSWORD` still work and are deprecated; `deploy/install.sh` and the
  Docker entrypoint set both.
- **Unchanged on purpose** (see `REBRANDING.md`): the `ITFlow\` PHP namespace, `itflow_*` functions and
  `itflow*.css` files, database, table, column and config names, session / cookie / browser-storage keys, webhook
  signature headers, Odoo write-back markers, key-derivation labels, backup file names, the mail folder the ticket
  parser files messages into, and the server-level names the deploy scripts use (`/var/log/itflow-*.log`,
  `/etc/cron.d/itflow*`, `itflow-backup.service` / `.timer`, `/etc/itflow/backup-passphrase`, the `itflow-auth`
  fail2ban jail, the `itflow_login` nginx zone and the `99-itflow-hardening` drop-ins). Re-running
  `deploy/harden.sh` or `deploy/install.sh` on an existing box finds everything where it was.
- **Updates** still come from `TheTractorHacker/ITFlow-Internal-IT` (branch `main`): the check compares with the
  `fork` remote and **Update App** / `deploy/update.sh` pull from `origin`, both that repository; it has not moved.
  When it does, re-point both remotes (`git remote set-url`). The optional telemetry still reports to the upstream
  ITFlow endpoint. *(Both since changed — see the entry above: the repository moved to `TheTractorHacker/RivetIT`
  and telemetry was removed entirely, not left pointed upstream.)*
- The Android companion app keeps working unchanged (same `/api/v1`, same package id); renaming the app itself is a
  separate follow-up in its own repository.

## [Unreleased] ITFlow Internal IT - Training: continue from the last point
Database 2.6.98 -> 2.6.99: `training_runs` gets `trun_lesson_resume_at` (nullable). Nothing is backfilled: runs from
before the update have no last point and behave exactly as before until the learner next plays or turns a page. Apply
it through **Admin > Update > Update Database**. `training_runs` has no row hash and no ledger event reads the column,
so the ledger verify is unaffected. Owner report 2026-09-27: "There is no continue from last point" - reopening a video
went to the furthest point reached (or, since the honest-progress change, to 0:00 when that was the end), so where the
learner actually stopped was lost.

### Fixes
- **The kiosk remembers where you stopped.** The run keeps the learner's last point in the lesson they are on: the
  video position (YouTube / Vimeo and uploaded videos) or the PDF page on screen. It is saved on pause, every 10 s while
  a video plays, when the screen goes to the background or the page is left, when **Course** is pressed and before
  **Done** signs out - so it is never more than a few seconds old, on this kiosk or any other one.
- **Reopening resumes there.** A video opens with **Resuming at 2:13 · Start over** and plays from 2:13 (YouTube /
  Vimeo jump there on the first play). A PDF opens on the last page viewed: **Picked up at page 4 · Back to page 1**.
  A last point in the last few seconds of a video with too little time counted starts at 0 with the end-of-video
  message and **Watch from the start**, as before. Runs from before the update keep the old rule (the furthest point;
  the first unseen page) until a new point is saved.
- **"Continue at 2:13"** ("Sigue en 2:13") on the Learning Center card's button, on the lesson in the course list and
  on the YouTube / Vimeo lesson card; the course page's main button says **Continue: <lesson>** instead of **Start
  course** once a video is under way.
- Navigation only: the last point never counts as watched time, is never past the furthest point reached, and the
  credit, gate and quick-check rules are unchanged. **Start over** / **Back to page 1** work as before; Preview as
  learner keeps its own last point the same way.
- The kiosk YouTube page no longer loses track of a playing video after YouTube buffers (the jump to the last point
  buffers): watch time keeps counting and the play button shows Pause.
- Reset progress, a restart, a new run in another language and completing the lesson clear the last point with the
  rest of the lesson's progress.

## [Unreleased] ITFlow Internal IT - Training videos: honest watch progress
No database change and no server change: the credit rules (time counts only while the video plays with the kiosk page
showing, 90 % / the lesson's minimum, the furthest point bounded per tick) and the quick-check gating are exactly as they
were. Owner report 2026-09-27: a YouTube lesson's ring said "Watched 100% — the quick check is next" while the bottom
bar said "Keep watching: about 3:41 more" - the ring showed the furthest point reached, and the video had kept playing
with the kiosk page in the background, where no time counts.

### Fixes
- **The ring shows counted time.** On the YouTube / Vimeo page, the kiosk course page (uploaded videos and the
  YouTube / Vimeo card) and Preview as learner, the watch ring and its words show the time that counted against what is
  required ("2:18 of 5:59 watched", "About 3:41 more to watch") and reach 100 % only when the lesson can be finished.
  The progress bar's lighter shading is still how far one may move, now captioned "Furthest point reached".
- **Paused in the background.** The video pauses when the page is hidden (another app, a minimized window, a locked
  screen); back on the page: "Paused while this screen was in the background. Time only counts while you watch here."
  It never resumes by itself.
- **A clear way on at the end.** When the furthest point is at the end but not enough time counted, the bottom bar says
  "You reached the end, but only 2:18 of watching counted. Watch about 3:41 more — any part of the video counts." with a
  big **Watch from the start** button (also on the finished-video box, which no longer shows a green tick then).
  "Resuming at…" is no longer offered in the last few seconds of a video; it starts at 0 with that message instead.
- Preview as learner shows the same, from its own count of seconds played on the showing page (kept with its progress).
- Review fixes: the end-of-video message and **Watch from the start** no longer flash up in the last seconds of an
  ordinary watch (a short or high-percentage video) or on the finished video before the server has counted its last
  seconds; the finished video gets its green tick only once the lesson can be finished. On an iPad, where a YouTube /
  Vimeo player starts only from a tap inside it, **Watch from the start** on a freshly opened page keeps the message
  and highlights "Tap the video to start" instead of silently doing nothing. A pause that did not reach the player
  is sent again while the page stays in the background. Spanish: "solo se contaron".

## [Unreleased] ITFlow Internal IT - Training videos: volume, closed captions (CC), pick up where you left off
Database 2.6.97 -> 2.6.98 (runs **after** the 2.6.96 -> 2.6.97 step of the Odoo skill/note branch): `training_media`
gets the kind `caption`, `training_lesson_variants` gets `lvar_caption_media_id` (+ index). Nothing is backfilled and
existing revisions are untouched. Apply it through **Admin > Update > Update Database**; until then the caption row in
the course builder stays hidden and caption uploads answer "needs the latest database update". Volume and resume need
no schema. No nginx change is needed (PHP sends `text/vtt` and nginx keeps it on the X-Accel redirect); the repo nginx
templates list `vtt` anyway.

### New Features & Updates
- **Volume** on every lesson video (uploaded MP4 and YouTube / Vimeo): Mute plus a volume slider, Up / Down arrow keys
  on a PC (+-10 %). On iPhone and iPad only Mute / Unmute is shown, with "Louder: use the iPad's volume buttons": iOS
  ignores a web page's volume, the side buttons set it. The level is remembered per device (80 % when nothing is
  stored or the browser blocks storage); signing out of the kiosk undoes Mute, so the next person starts with sound.
- **Closed captions (CC).** In the course builder a video lesson's uploaded MP4 takes one caption file per language
  (.vtt or .srt, up to 1 MB). The server rebuilds it as plain-text WebVTT: SRT converted, UTF-8 / UTF-16 / Windows-1252
  read, every tag, script, style block, web link and control character removed, timings checked. Publishing pins the
  file with the version, and the kiosk serves it only for that version, like the video. Learners get a **CC** button;
  captions start in the language of the course they are taking, with **EN | ES** when both languages' captions fit
  the same video (joined to the CC button), in large white-on-black text that also shows in full screen. Someone
  taking a course in Spanish on the English video gets Spanish captions ON until they choose otherwise. YouTube /
  Vimeo lessons use the video's own captions through the player (a short "No captions for this video" note when Vimeo
  reports none; YouTube lists its captions only once they are switched on). On the kiosk the CC choice lasts for the
  signed-in session (stored under an opaque per-session id, never a name) and is cleared at sign-out; in Preview it
  is remembered per device. In the builder, a language without its own video gets **Use the English video** (only
  the video is shared; the translated text stays), then that language's caption file. A caption file is dropped
  when its video is removed or the lesson switches to YouTube / Vimeo, which use their own captions.
- **Pick up where you left off.** Reopening a started video (after going back to the course, a reload, or signing out
  and back in) opens at the furthest point the run recorded, with **Resuming at 3:42 · Start over** on the picture
  (YouTube / Vimeo: in the bar above the player; they jump there on the first play). The video's buttons share one
  row with the time under the progress bar, and the picture is made shorter when needed, so play, CC and Mute stay
  above the bottom bar on an iPad in landscape and on a 768 px tall PC screen. A PDF reopens at its first page not yet seen (**Picked up at page 4 · Back to page 1**).
  Preview as learner does the same from its own saved progress and records nothing. Credit rules are unchanged:
  reopening credits nothing and skipping past the furthest point watched stays blocked.
## [Unreleased] ITFlow Internal IT - Training Odoo write-back: certification skills and HR notes
Database 2.6.96 -> 2.6.97: `training_automation` gains three switches (`tauto_odoo_send_resume` on, `_skill` and `_note`
off) and `tauto_odoo_skill_label` (the name of the chosen certification type and level), and the `training_odoo_outbox`
unique key gains the target (`uq_training_todoo_source_mode`), so one training record has one outbox row per target and action. Apply it through **Admin > Update > Update Database** (one click); write-back
stays off and nothing is queued or sent by the update. Until it runs, write-back keeps working as résumé lines only.

### New Features & Updates
- **Send training records to Odoo as a résumé line, a certification skill, an HR note, or any combination**
  (Admin > Training > Odoo write-back; administrators only; résumé line stays the default). Each one has its own
  retries, its own "Odoo keeps refusing" stop, its own duplicate check and its own undo on a void; the employee-link
  check, the name check, the Odoo pinning, "Send to Odoo" per course and "training courses only" apply to all.
- **Certification skill**: an Odoo employee skill of a certification type ("Certifications > Certified"), valid from the
  completion date to the expiry. Choose the type and level (found by **Check Odoo**), then map each course or achievement
  to an Odoo skill under **Send to Odoo**, or click **Create in Odoo** to add a skill named after the course (the only
  button here that writes to Odoo; a skill with exactly that name is reused). Courses without a skill are not sent as
  certifications, and the outbox card lists them. A void (or "Reset (take again)") ends the certification the day
  before (Odoo's own convention), or on the void date when it started that day. Odoo has no "revoked" mark, so a voided
  certification looks like an expired one (the card says so; turn on HR notes for the explanation). A renewal adds a new
  certification; Odoo keeps the old one. Odoo refuses two identical certifications (same skill, level and dates): that
  is shown once with the reason and a "nothing to fix, Skip it" hint, never retried in a loop. If Odoo has no
  certification type yet, the card says exactly what to create. The values of each certification are saved before it is
  sent, so a retry after a lost Odoo answer finds it even if the course's skill or the level was changed in between.
- If the chosen certification type is archived or deleted in Odoo, only certifications pause (the card names the
  missing type and level and asks to choose again; the list shows "Choose…" instead of another type); résumé lines,
  HR notes and voids keep going.
- **HR note** (Odoo 19 or later): an internal note in the employee's Odoo chatter (course, completion date, certificate
  number, expiry, how it was recorded, "Record of truth: ITFlow"; never a score, link or PDF). It goes to nobody: no
  recipients, the employee's followers are skipped (also those following notes), ITFlow's Odoo user never becomes a
  follower, and no out-of-office auto-reply is triggered. A void adds a short follow-up note naming the course; the
  first note is never edited or deleted.
- Outbox card: counts per target, "Sent as" on the card and in Needs attention and the preview; the last run and
  Training 3's read-only summary say per target what was sent, retried, could not be sent or waits for an employee link.
  Held counts and admin notifications count training records, not one per target.
- A void of a record that already reached Odoo is sent before waiting new records, so a backlog cannot hold it back.

## [Unreleased] ITFlow Internal IT - Training (LMS) Phase 5: public certificate check, certificate and transcript PDFs, reminder digests, video checks, Odoo write-back, item analysis
Database 2.6.95 -> 2.6.96: five new operational tables (`training_automation` with its one settings row,
`training_odoo_outbox`, `training_odoo_map`, `training_reminder_log`, `training_video_watch`); nothing hashed or
ledgered. Apply it through **Admin > Update > Update Database** (one click), then check that the version reads 2.6.96
and `training_automation` has one row. New agent actions `insight_items`, `insight_items_csv`, `insight_revisions`
(Training 2). New cron script `cron/training_worker.php` (see Ops below). Everything that acts is **off** until an
administrator or Training manager switches it on; external video checks are on (they only alert).

### New Features & Updates
- **Public certificate check** at `/verify/?t=...`, the address the QR code on every certificate already points to.
  Anyone who scans it sees Valid, Expiring soon, Expired or Revoked with only the name, course, issued and expiry
  dates, certificate number and "External card recorded" (never the score, department, issuer or void reason), or
  Not found / Try again shortly / Not available. A revoked certificate shows no expiry and says not to accept it; a
  page with no record details says whom to contact. English and Spanish (browser language or a link). No login, cookies
  or scripts; strict security headers; nothing cached. Checks are limited to 240 a minute overall and 20 a minute per
  visitor (an IPv6 visitor counts as its /64), counted before any database lookup; a visitor over its own limit does
  not use up everyone else's, and the counters are a fixed set of small files. Each record's fingerprint is re-checked
  before a status is shown: a record that no longer matches shows "Not available" and administrators get one alert a
  day. An administrator can turn the public check off (Training settings > Certificates); while it or Training is off
  every code shows "Not available: online certificate checks are turned off".
- **Certificate PDF** (Letter landscape, English/Spanish, QR code, signatory, REVOKED / SUPERSEDED watermarks,
  outside cards and paper records as a "Training record" sheet that never says "certifies"; acknowledgments have no
  certificate) and **transcript PDF** (Letter portrait, qualifications, open assignments, history with struck-through
  voids and "Revoked ... by ...: ..." lines, achievements, evidence legend, "Page X of Y" and the records-ledger
  footer). **Download PDF** on the transcript; **PDF (English)** and **PDF en español** on the certificate and record
  pages. The PDF words how the record was proven exactly like the on-screen certificate ("PIN attestation" unless the
  employee drew a signature). Department scope applies as on screen, and any refusal is a plain "not found". Exports are
  logged; PDFs are never stored on the server. The evidence legend's B line now reads "trainer and employee signed, or
  the employee confirmed with a PIN" (it also covers online courses confirmed with a PIN).
- **Training settings** (still one page, Admin > Training and Training > Training settings for Training level 3) gain
  two sections, also found by the settings search:
  - **Certificates**: signatory name, title and signature image (PNG/JPEG, re-encoded and size-capped), a sample
    certificate, and the public check switch (administrators only; read-only for Training 3).
  - **Reminders & automation**: reminder digests, external video checks, Odoo write-back (administrators only; a
    read-only summary for Training 3) and the automation worker's last runs (the schedule lines for administrators).
- **Reminder digests** (off by default; Training 3 or an administrator switches them on and picks the weekdays): one
  in-app notification a day per person with Training access, listing overdue, due-soon and renewal-due training for the
  departments they can see; Training 3 and administrators also get an escalation for people overdue longer than N days
  (default 14). "Preview today's digests" shows what would be sent without sending. No email.
- **External video checks** (on; they only alert): once a day the YouTube and Vimeo videos in published courses are
  checked. A video that is private, removed, not embeddable, live or changed length on two checks at least an hour apart
  alerts the course's responsible person (Training 2 or higher) and Training 3 / administrators once; "Check now" on
  the card. The builder's own video checks are not touched.
- **Odoo write-back** (off by default; administrators only): training records become résumé lines ("Training" type)
  on the linked Odoo employee, with the certificate number, how it was recorded, the expiry and "Record of truth:
  ITFlow"; a voided record's line is closed ("(revoked)" and an end date); achievements can be sent too (each one
  switched on), and courses can be opted out. Nothing is ever deleted in Odoo. It pauses by itself on a changed Odoo
  address, a non-https address, a refused key or configuration errors, and holds a record whose employee link is
  flagged or whose Odoo name no longer matches. Only résumé lines the integration's own Odoo user created are ever
  treated as ITFlow's (a line someone else adds with the same reference is ignored). Check Odoo and write-back need an
  https:// Odoo address. Enabling needs Check Odoo, a staging acknowledgement on staging, and on production a fresh
  employee-link check. The Odoo copy is not evidence: employees with Odoo logins can edit their own résumé lines.
  The card shows the outbox (retry / skip), a dry-run preview and the "Send to Odoo" lists. Administrators are warned
  before the Odoo API key expires (from 14 days out).
- **Item analysis** (Training 2 and up, your departments only, no names): per question % correct, discrimination
  (Good / Fair / Weak / Check key), most-chosen wrong answer, answer spread and version changes, with filters for
  version, language, quiz type (final exams and quizzes, lesson quick checks, or all) and period, CSV export and print.
  Discrimination and flags are hidden below 10 answers. **Compare versions** shows two published versions side by side
  with what changed. Linked from Course analytics ("Full item analysis").
- **Notifications**: a new **Training** push category (Training Digest, Training Escalation, Training Video) so people
  can mute them on their phone. Odoo write-back problems ("Training Odoo") and records-integrity alerts ("Training")
  are always pushed. Training notification types now reach only roles that hold Training (the Training kiosk permission
  still receives "Training"); Administrator and Technician are unchanged.

### Ops (after the database update; nothing is installed by the code)
- Create the log first (a missing log file silently stops the job):
  `sudo install -o www-data -g adm -m 0640 /dev/null /var/log/itflow_mw_training_worker.log`
- Dry runs as www-data: `sudo -u www-data php /var/www/mw-itflow.foleyit.com/cron/training_worker.php --task=daily --dry-run --force`
  and `... --task=odoo --dry-run` (prints nothing while write-back is off).
- `/etc/cron.d/mw-itflow-training-worker` (root, 0644): `--task=odoo` every 10 minutes and `--task=daily` at 05:40,
  both as www-data, appending to the log above (exact lines in the file header of `cron/training_worker.php`).
- `/etc/logrotate.d/itflow-mw` for `/var/log/itflow_mw_*.log` (weekly, rotate 8, compress, delaycompress, missingok,
  notifempty, create 0640 www-data adm, su www-data adm); check with `sudo logrotate -d /etc/logrotate.d/itflow-mw`.
- No nginx change: `/verify/` is served by the existing `location /` and PHP handling.

## [Unreleased] ITFlow Internal IT - Training assignments: Reset and Un-waive
No database change. New agent actions `assignment_reset_preview`, `assignment_reset`,
`assignment_retake`, `assignment_unwaive`; new ledger event types `assignment.progress_reset`, `assignment.retake`,
`assignment.unwaived` and `run.reset`.

### New Features & Updates
- Assignments, the assignment history and the transcript have **Reset progress…** on open assignments (Training 2): it
  clears the person's kiosk progress on that course (the dialog lists what goes: started date, progress, current lesson,
  a passed exam, failed tries, a lock or block, waiting to sign or for a trainer, and warns when they only had to sign
  or are already overdue), optionally with a new due date. Their next kiosk sign-in starts at lesson 1 with fresh tries
  and no lock; the old tries stay in the history. Someone who hasn't started gets "Nothing to reset"; right after a
  reset it says "No kiosk progress to clear right now (last reset ... by ...)". A kiosk that has the course open says
  "Your progress on this course was reset by your supervisor. Start again when you're ready." (or in Spanish) and goes
  back to the course list; someone who was not on the kiosk sees the same on their Learning Center and on the course
  until they start it again.
- **Reset (take again)…** on a completed assignment (Training 3, like voiding a record): voids its record (kept as
  Voided, certificate stamped VOID) and gives the person a new assignment with the due date you pick ("Take again
  (record ... voided)"; its history says who voided which record and why). Sessions, practical evaluations and kiosk
  work from before it no longer count toward the new record. Only offered while that record is the one that counts and
  voiding it would assign the course again; otherwise the dialog says why. The person's Learning Center says "Your
  ... record from ... was voided by your supervisor. Please take it again by ...".
- **Un-waive…** on a waiver that is still running (Training 2): "They'll need to take this course again. The waiver
  stays in the history." The assignment reopens with the due date you pick (default: its due date or two weeks from
  today, whichever is later). When the rules now ask for something else (a renewal, say) that opens instead, and the
  dialog warns when their last record already expired; when nothing is required any more the waiver just ends and says
  why (the history keeps the reason). Expired waivers are not offered.
- History reads "Progress reset by ...: ...", "Waiver ended by ...: ...", "Record voided and reassigned by ...: ...".
  An ended waiver shows as "Waiver ended", a record voided later as "Record voided". The assignments CSV writes close
  reasons in words, and "Cancelled while overdue" leaves out ended waivers. The transcript says "Due date moved" when a
  due date was moved earlier.
- Department scope applies as everywhere (someone outside your departments is "not found"); archived people cannot be
  reset or un-waived; a second click or a stale page gets a friendly message, never a second change. Recalculate now
  and the nightly check leave all of it as it is.

### Fixes (review)
- Take again predicts the reassignment exactly as the nightly check does (a newer voided record of the pair, a rehire
  start date), applies your due date to whichever redo opens, and voids the record and clears leftover kiosk progress
  in one step, so nothing signed from before the void can close the new assignment.
- A record is never issued from kiosk progress an agent reset a moment earlier, and a timed exam left open on a reset
  run earns no achievement.

## [Unreleased] ITFlow Internal IT - Roles: module-only logins contained, checked pop-ups and pages, Assets module, Training settings for Training level 3, clearer role editor
Database 2.6.94 -> 2.6.95 (new module `module_assets`; every existing role is granted it at its current Tickets/assets/docs
level, so nobody's access changes). Apply it through **Admin > Update > Update Database**; until it has run, asset pages
keep working through Tickets/assets/docs. Phase 5's planned migration moves to 2.6.96.

### Security
- A module-only login (a role with none of Departments, Tickets/assets/docs and Assets - e.g. Training only) now gets
  only its own modules' pages, its account and its notifications. Everything else answers 403 with a "Go to Training"
  page (JSON for pop-ups and ajax). Its sidebar shows only its modules (no Dashboard, Work or custom links), the logo,
  sign-in and `/` go to its own home, `dashboard.php?home=1` no longer shows the dashboard, the search box is hidden,
  and notifications (bell, page, phone push, app API) carry only its modules' types. Its app API token may use only
  `me`, `notifications` and `kb`/`reports`/`alerts` for modules it holds.
- Checked for everyone: search (page and live) section by section; contact and asset details, company-wide People,
  contracts and onboarding/offboarding runs; the calendar (Tickets/assets/docs, each built-in feed by its module; the
  Work group only with Tickets/assets/docs); adding/editing/deleting calendar events, adding tags and categories,
  turning off shared links and ticket-viewer tracking; dashboard widgets by module with ticket widgets scoped to the
  user's departments; department overview cards; app API search, dashboard and v2 workflow runs.
- Denials are HTTP 403 with a proper page in the app shell and no leftover "not permitted" message on the next page;
  the admin area's denial too. Opening the Credentials page no longer logs a view before the permission check.
- Sidebar: Trips sits inside the Finance check, Intune Devices needs Departments.
- Every agent pop-up checks its module first (`includes/modal_permissions.php`, a folder/file map); a refused pop-up
  answers 403 and the loader shows the reason. Pages hide the buttons of pop-ups the role can't open (contact and asset
  "New" menus, New Contract, the departments bulk "Open Tickets", the asset list's contact card for a role without
  Departments).
- The Files page and document details need Tickets/assets/docs, like their pop-ups and save handlers (they were the only
  department pages with no module check).
- The asset forms' Login tab (which creates a Credentials record) shows only with Credentials edit access, and the save
  handler ignores it without that access.
- Admin > Roles: the "can't edit / can't archive" protection follows the last administrator role that still has an
  active user (was the literal role id 3), and the server refuses to demote or archive it.

### New Features & Updates
- **Assets** module (levels 1-3): asset pages without tickets. Asset lists, details, edits, imports/exports, inline
  edit, search and the dashboard accept Assets or Tickets/assets/docs. With Assets alone, an asset's linked tickets,
  documents, files, licenses and services are not shown.
- **Training settings for Training level 3** (`agent/training_settings.php`, Training > Training settings in the sidebar
  for non-admin Training level 3; admins keep Admin > Training, which is unchanged). Training level 3 edits course
  defaults, compliance defaults, Recalculate, Snapshot and ledger Verify; kiosk sessions and setup slips also need
  Training kiosk level 3. Media limits, the YouTube key, media purge, Odoo links and sync, PIN lockouts and device caps
  stay admin-only and show read-only with "Ask an administrator". Both pages validate through one shared service
  (`src/Training/Settings/`); admin saves behave exactly as before.
- **Role editor**: permissions in plain words, grouped IT / Business / Training, with per-level help; "Start from..."
  presets (Training Manager, Training Supervisor (department), Learner, Technician, Nothing); a "This role will see"
  sidebar preview; the Assets permission. The user form's Access tab explains how department ticks work in Training.
- App API `GET /api/v1/me` adds `is_admin`, `limited` and `permissions` (every module with its level 0-3).
## [Unreleased] ITFlow Internal IT - Training kiosk: quick checks after lessons
No database change (2.6.94 stays). Quick checks on video, article, document and image lessons now run on the kiosk;
before this, the kiosk skipped them and a lesson went straight to "Done" (and a one-lesson course to "Sign to finish").

### New Features & Updates
- Once a lesson's video, article, document or image is credited, the kiosk shows its **Quick check**: the lesson's
  settings (questions drawn by the server, shuffle, pass mark, unlimited or N tries), one question per screen with big
  answer tiles, the review screen when the author turned it on, then the result - score, pass/fail, missed questions with
  their explanations (correct answers only when the check's feedback setting allows) and **Try again** while tries remain.
  Grading, the answer log and the hashed attempt rows are the same engine as kiosk quizzes and exams (attempt kind
  `check`); the answer key never reaches the kiosk before grading.
- **Not must-pass** (the default): the lesson is done when its content is credited, as before; the check is offered
  right after and can be skipped (**Skip for now** / **Continue**), taken later from the lesson, and its result is recorded.
- **Must pass**: the lesson counts as done only after a pass - progress, lessons in order, the final exam and the
  sign-off wait for it ("Quick check to pass" on the lesson). Out of tries locks the course like an exam (agent **Locked
  courses** says "Out of tries on the quick check of ..."; **Give 1 more try** / **Restart on current version** as usual). A try left mid-way
  resumes with the same questions and the saved answers ("Continue quick check").
- YouTube/Vimeo lessons: **Mark lesson complete** on the video page goes back to the course straight into the check.
- A course run that the old kiosk had already moved to "Sign to finish" while a must-pass quick check was never taken is
  moved back to in progress the next time the person opens the Learning Center, a course or the sign page (ledger
  `run.reopened`), so the check is taken before signing; signing such a run is refused (`check_pending`) until then.
- Quick-check results never change the training record (its score stays the final exam's); the kiosk evidence on the
  record lists every try labelled **Quick check** (and "must pass"), in timeline order.
- Publishing no longer warns "This lesson's quick check is skipped on the kiosk for now" and no longer refuses a
  must-pass quick check. The preview player shows the check after the lesson too (never blocking the author).

### Review fixes
- **Give 1 more try** (agent Locked courses, trainer) now adds the try to the quiz or quick check the course is locked
  on only (ledger `run.unlocked` names it: `lesson_uid`). Before, the extra try counted for every quiz of the run, so
  unlocking a quick check also raised the final exam's limit. Unlocks from before this change still count run-wide.
- An optional quick check can be taken "later" while the course waits for "Sign to finish": the done lesson's row
  opens it (chip **Quick check (optional)**; the row also shows it while the course is in progress).
- Saying the check is coming: lessons with a check finish with **Continue to quick check** (course player and the
  YouTube/Vimeo page), and the status line says "Then a quick check · 4 questions" or "Then pass a 4-question quick
  check" (the watch card: "Watched 100% — the quick check is next").
- A lesson watched/read with its must-pass check still to pass: the Learning Center card says **Continue** with
  "Quick check to pass: <lesson>" (not Start / 0%), the course button says **Take the quick check: <lesson>**, and a
  run reopened from "Sign to finish" says "This course now has a quick check. Pass the quick check for <lesson>, then
  sign to finish."
- Locked course: the notice names it ("Out of tries on the quick check for <lesson>. Your trainer can give you another
  try.") and every lesson row says **Locked · see your trainer** (was "Finish the previous lesson first").
- Must pass with N tries: the check says "If you don't pass in N tries, your trainer has to unlock the course.", with a
  warning on the last try (intro and failed result). The duplicate must-pass footer is gone (Start and **Back to the
  lesson** stay in view at 1024x768).
- The check's result is compact (smaller ring, no stats row, no topic chips, "3 of 4 correct" in the line) so the
  explanations are in view at 1024x768, 768x1024 and 1366x768; a missed check offers **Watch again** / **Read again**;
  an optional miss goes on with **Next lesson**. The footer says "Doesn't go on your training record." or "Quick check
  passed. Sign to finish." (never "Signing adds it to your training record").
- Leaving a check part-way shows **Continue quick check** and the tries note right away (no reload needed).
- Runner: no course name in a check's title, no "Flag for review" on checks of 5 questions or fewer, and the question
  keeps its 20px gap above the answer tiles on the kiosk (all kiosk quizzes).
- Spanish: quick checks are **Prueba rápida** (like the other "Prueba"s), and scores are "puntuación" throughout.

## [Unreleased] ITFlow Internal IT - Training kiosk: temporary and unlisted devices
Database 2.6.93 -> 2.6.94 (`training_kiosks`: `kiosk_asset_id` and `kiosk_asset_type` become NULL-able, new
`kiosk_expires_at_utc` and index `idx_training_kiosk_expires`). Apply it through **Admin > Update > Update Database**;
until it has run the kiosk answers 404 and the cron skips, as before 2.6.93. Phase 5's planned migration moves to 2.6.95.

### New Features & Updates
- Set up this device: **This device isn't in Assets** enrolls a device by name only ("Trainer's laptop", "Borrowed
  iPad"). It is always shared (no personal-device mode), no asset lockout checks apply, and each one is independent of the
  one-device-per-asset rule. The Devices tab and the kiosk evidence on training records show its name and "Not in Assets".
- **Temporary** devices (listed or unlisted): until the end of today, 4 / 8 / 24 hours, or a date and time up to 30 days
  away (app time zone). Past that time the device is revoked on its next request (open kiosk session ended, start URL
  dead, "This device is not set up for training"), and `cron/training_kiosk_cron.php` revokes untouched ones every 10
  minutes with the reason "Temporary device expired" (ledger and audit like a manual revoke, system actor). The Devices tab
  shows a **Temporary** badge and "Temporary · expires ..." (amber in its last hour) / "Expired", with **Change end time**
  (current end, a live preview of the new one, an earlier time flagged as **Shorten it**), **End now**, and **Remove now**
  for an expired device nobody touched yet. A permanent device can get an end time later (**Set end time**). The setup
  success panel shows the end time; every time shows the zone in force at that time. "Until the end of today" needs 5
  minutes left today, and a setup code's device must last at least as long as the code (15 minutes).
- On the kiosk, a temporary device shows "This device: ... · until 3:13 PM" on the sign-in screen and in trainer mode, an
  "Ends 3:13 PM" chip in its last 15 minutes, and afterwards "This device's training time is over" with the time it ended.
- Training records say "temporary device" only when the device was temporary when the person signed (from the ledger),
  and show an unlisted device's number ("Not in Assets (device #12)").
- Same permission as enrollment (Training kiosk level 3). New agent action `kiosk_set_expiry`; new ledger event type
  `kiosk.expiry_changed`. The in-app Setup guide and `docs/training-kiosk-setup.md` have a "Temporary or unlisted devices"
  section.

## [Unreleased] ITFlow Internal IT - Training (LMS) Phases 3+4: kiosk, learner flow, achievement awards, trainer mode
Database 2.6.92 -> 2.6.93 (13 new tables, 21 settings columns). Apply it only through **Admin > Update > Update
Database**; fresh installs get the same schema from `db.sql`. The kiosk answers only while the Training module is on,
and Odoo-PIN sign-in stays off (`config_training_odoo_pin_enabled = 0`) until the owner switches it on.

### New Features & Updates
- Training kiosk at `/kiosk/` for shop iPads and Windows PCs (outside `/agent/`): an admin enrolls the device while
  signed in on it and gets a permanent start URL (`/kiosk/?d=<token>` for the Edge/Chrome kiosk-mode start page; the
  server answers it with a bare redirect to `/kiosk/#d=<token>`, and the nginx rule keeps it out of the access log);
  employees type their name, then their PIN. Local PINs come from printed setup slips; Odoo-PIN sign-in is
  built in behind a switch. Lockouts per person, per device and site-wide, with Clear cooldown / Clear pause.
- Learning Center (required, due soon, documents to sign, my courses, certificates, badges, PIN-change notices), the
  course player with server-credited lesson time, final exams with saved answers, time limits and attempt limits, a
  separate YouTube/Vimeo lesson page, finger signature + PIN sign-off, and a receipt with the certificate number. English
  and Spanish throughout.
- Records: a kiosk sign-off issues the Phase 2 completion (certificate, assignment closed); the record page shows the
  kiosk evidence (lesson time, attempts, signatures). People and departments with kiosk evidence cannot be hard-deleted.
- Achievement awards: automatic badges (course, category, path, course count, perfect score, first-try pass, on-time
  streak), manual badges from the agent page or by a trainer on the kiosk, shown on the result screen, receipt,
  Learning Center and transcript.
- Trainer mode on the kiosk: run a session and pass the iPad around for check-in (signature + PIN), finish with the
  trainer's signature and PIN, practical evaluations with an employee hand-off, check-in from a second device.
- Agent pages: Devices & PINs (enroll, revoke, new start URL, setup slips, unlock), Locked courses (+N attempts or
  restart), Awarded badges. Admin > Training kiosk for idle times, session caps and lockout thresholds.
- Cron: new `cron/training_kiosk_cron.php` (every 10 minutes; see its header for the cron.d line and log file).
- Publishing: a lesson quick check marked "must pass" is refused for now (the kiosk does not run quick checks yet);
  other quick checks publish with a warning.

### Fixes (Phase 3+4 end-to-end QA)
- Kiosk course pages on a portrait iPad (768-834 px wide) now use the player's narrow layout: the video, PDF and article
  side panels move below the lesson, and the lesson and quiz footers wrap instead of cutting off buttons or squeezing
  the "Available after ..." text. The header no longer clips the brand in Spanish.
- A Spanish screen shows Spanish course names and "Pick up at" lesson titles in the Learning Center (cards, completed
  courses, certificates) wherever the course has them.
- Blended courses (a class or hands-on evaluation still to come): the kiosk sign-off statement says the employee
  completed the online part, and the receipt preview no longer promises a certificate and expiry at signing.
- Trainer session header shows the date as "Sep 25, 2026" instead of 2026-09-25.
- Rule editor: "Change on the course" opened a "course no longer exists" page; it now opens the course Settings tab.

### Fixes (Phase 3+4 security and employee-UX review)
- Security: a flood of bogus start-URL adoptions no longer blocks real devices (a valid token is never rate-limited;
  only unknown tokens count). Check-in and hand-off can only be left with the trainer PIN (or a genuine idle timeout):
  `/kiosk/?switch=1` and a direct sign-out are refused there. A trainer needs the evaluate permission, the course and the
  person's department to record a hands-on pass/fail in a session, re-checked when the session is finished. The
  YouTube/Vimeo lesson page runs sandboxed without pop-ups, so the video provider's script cannot open another kiosk
  page. `/kiosk/?d=<token>` is redirected before any page renders; add the nginx rule in the release notes.
- Lessons in an in-order course no longer offer "Next lesson" before the lesson is done (it used to drop people back
  on the course page); acknowledgment lessons have the Sign button in the always-visible footer with a to-do line
  ("Tick the box, sign, then enter your PIN"), and say "Step 1 of 2" when the course sign-off follows.
- Two-language courses ask "English / Español" at the first Start; a course with nothing done yet follows a language
  change; otherwise the course page says why it stays in the language it was started in.
- Course page: a "My training" button back to the Learning Center. PDF lessons fill the width with the page counter
  and thumbnails always visible. Uploaded videos have a big Play button. Exam wording ("Start the exam"), no duplicate
  "Final exam" heading or attempts count, and a failed exam offers "Back to course".
- Sign page: the keypad fits its card, keys stay readable before signing with "Sign first, then enter your PIN here",
  Sign & finish stays on screen, and the signed statement reads "September 25, 2026" / "25 de septiembre de 2026".
- Spanish: the header button is "Salir"; learner messages say "instructor", "examen" and "este dispositivo". Windows
  PCs say "with the mouse" and "Use the arrows to turn pages"; trainer screens say "this device" instead of "iPad".
- Info messages use a neutral blue instead of the theme colour (on a red theme they looked like errors); the company
  logo shows in the kiosk header; courses without a cover get their own colour and initials; chips, labels and the
  signature hint are larger and higher-contrast; the "Still there?" seconds count down.
- Sign-in: on a touch screen the heading shrinks while typing a name so results stay above the on-screen keyboard;
  on a PC, Enter picks a single match and digits typed before the keypad appears are kept. After Done, the sign-in
  screen goes back to the default language. Check-in says "Type your name to check in" when there is no list and no
  longer shows the trainer's name in the header; evaluation results read "Passed" / "Did not pass".

## [Unreleased] ITFlow Internal IT - Training (LMS) Phase 2: assignments, compliance, records and reports
Database 2.6.91 -> 2.6.92. Apply it only through **Admin > Update > Update Database** (the migration block in
`admin/database_updates.php`; fresh installs get the same schema from `db.sql`). Nothing changes for users until the
Training module is on.

### New Features & Updates
- Training: requirement rules (department, Odoo job, Odoo work location, job group, specific people, or everyone on the
  roster; new hires only; due-date policy; live preview) and an assignment engine that opens, renews, reopens, reissues
  and closes assignments from the records (nightly, and after every rule, roster, record or directory change).
- Training: completion records with LMS certificate numbers and verify tokens, office entry of external cards and paper
  records with an evidence scan, practical evaluations, attended sessions with an attested, digest-frozen finalize, void
  with reissue, and hard-delete protection for people and departments with records.
- Training: overview dashboard (KPIs, department x course heatmap, overdue ageing, expiring 30/60/90, trend), reports
  with CSV (matrix, overdue, expiring, course analytics, document acknowledgments), transcript, printable certificate
  with QR, and a Training panel on the contact page.
- Training: Assignments, People (roster, job groups, trainers, hire dates), Records & sessions pages; side-nav overdue
  badge and dashboard chips; training-only roles land on the Training overview.
- Contacts: the Add Contact form has a Start Date (hire date), as the edit form already did; with Training on, a new
  contact is matched against the assignment rules as soon as it is saved.
- Admin > Training compliance: compliance defaults, the opt-in hire-date fill from Odoo, Odoo employee link check and
  resolution (a changed Odoo database blocks the directory sync until the links are checked), Recalculate now,
  Capture today's snapshot, and the nightly Odoo directory sync switch (off by default).
- Cron: `cron/training_cron.php` also reconciles assignments and captures the daily compliance snapshot;
  new `cron/odoo_sync_cron.php` (inert until switched on).
- Training: department job groups. Every active department gets its own job group, created and kept in step for you
  (renamed, archived and restored with the department). Its people are the department's contacts right now, so a new
  hire or a department move takes effect at once. A rule on a department group matches the same people as a
  Department condition, also after the department is archived. People › Job groups now has two sections, "Your
  groups" (with New job group) and "Department groups" (view-only; each lists its people, links to the department,
  lists the rules that use it and offers "New rule for this group"). Users limited to some departments see only
  their departments' groups. The rule editor's group picker groups them under headings with the same people counts
  as the tiles. The Microsoft and Google directory syncs now recalculate assignments right away, as the Odoo sync
  does. No database change: the link is a reserved row in the job-group titles table that no real job title can match.

## [26.05] Stable Release
### Bug Fixes
- Stripe Payment: Fix adding saved cards on client portal.
- Various client and module enforments fixes. 
- Projects: Fix slow load by using an optimized query to count tickets and tasks.
- Show correct currency for the account balance when adding payment to invoice.
- Expire all Password reset tokens nightly with cron.
- Shared Items via secure link: Do not delete shared items that have not been viewed before cron runs.
- Client: Fix Client Abbreviation being converted to an int on edit.

### New Features & Updates 
- Bump TinyMCE from 8.4.0 to 8.5.0.
- Bump TCPDF from 6.11.2 to 6.11.3.
- DeBump stripe-php from 20.0.0 to 19.4.1.

## [26.04] Stable Release
### Bug Fixes
- Racks: Fix Device Removal.
- Table Lists: replace class table-responsive-sm with just table-reponsive was causing ui issues with certain screen sizes.
- Client: Fix Edit erroring on certain characters.
- Category: Fix Add/Edit due to missing CSRF fields.
- Category: Fix Restore function and Icon and text color.
- Invoice: Do not apply late fee on first overdue reminder (1 day).
- Ticket: Fix issue with contact not being added with Add contact modal v1.
- Quote: Fix Copy was missing client.
- API: Don't set client ID from POST - this is properly done via require_post_method instead only if it's an all-clients key.
- API: Prevent error 500s when existing data can't be cleanly re-inserted to database.
- API: Add more helpful errors.
- API: Fix asset read uri_2 field.
- API: Various other field fixes.

### New Features & Updates 
- Categories: Add Description Field.
- Categories: Add DB Field for order.
- Categories: Move Asset Status and Network Interface Type to categories so custom ones can be created and edited.
- Categories: Moved note type, software type, rack type to be creatable/editable Categories with common defaults and descriptions
- Files: Allow .swb file for MikroTik Backup Files.
- Software: Added additonal License Types including Perpetual, Site, etc.
- API: Invoice Items: Add read endpoint.
- Networks: Added Import.
- Bump TinyMCE from 8.3.2 to 8.4.0.
- Bump stripe-php from 19.4.1 to 20.0.0.

## [26.03] Stable Release
### Bug Fixes
- Ticket Templates: Fix Task Sortinhahahg.
- Ticket: Lower autoclose setting minimum value from 48 to 24 Hours.
- Ticket: Fix Task Approval.
- Recurring Ticket: add empty value placeholder for Ticket Frequency.
- Documents/Files: Fix redirect after File Upload to redirect to files instead of the non existent documents.
- Setup: Fix base url tacking on /setup when not installing via script.

### New Features & Updates 
- Clients: Net Terms: Added common 45 and 15 Days, removed 14 Days not as common.
- Clients: Bulk Action Set Net Terms Added.
- Clients: Swapped location and contact column, add PopOver with Details such as created, abbreviation, DB ID instead of taking up space underneath client, rounded tag pills and increased padding, removed info badges and added one info badge that displays a popover with details.
- Clients: Added New Ticket to Client Top Header Menu.
- Clients: Client Overview: UI Sprucing.
- Invoice: Send reminder 1 day after due date.
- Invoices/Quotes/Recurring Invoices: Split Items tables into their own POST logic and Modal UIs and tables (quote_items, invoice_items, recurring_items).
- Tickets: New Ticket Parsing - Anyone CC'ed onto the original email that created the ticket is added as a ticket watcher.
- Ticket/Quotes: Quotes can now be associated with a ticket.
- Networks: Removed Subnet Mask Field, Use CIDR instead.
- Networks: Rearranged fields, Updated placeholders, Add/Edit/list for better flow.
- Networks: Renamed DHCP to IP Range to allow for you use of both DHCP and or Usable IPs.
- Assets: Rearranged fields, Updated placeholders, Add/Edit/list for better flow.
- Assets: Added IPv6 if available under IP, Make and Model are now one line with Serial Underneath. Added OS under Type. use pill for status.
- Calendar: Event thats are cut off can now be viewed as a tooltip on hover.
- Calendar: Renamed System Calendars to built-in calendars and added the names and color dot for reference.
- Calendar: You can now delete a custom calendar.
- Report: Client Ticket Time Detail Audit: Selectable Billing Time Increment, will later be avauilable globally.
- Roles/Permissions: Now complete and is out of beta all permission roles are strictly enforced, except for in Trips and Calendar, new enforce modules will be added for these at a later date.
- Project Templates: Ticket Template order can now be dragged and dropped.
- Global: Introduced new checkbox class to all Checkbox select columns to keep consistency and reduce space and enhance ui.
- Global: CSRF Checks everywhere instead of just deletion calls.
- Global: Renamed the rest of the unarchive post and label calls to restore.
- Files: Allow upload of .unifi extension.
- Bump Libraries:
  - stripe-php from 19.0.0 to 19.4.1.
  - fullcalendar from 6.1.19 to 6.1.20
  - TCPDF from 6.10.1 to 6.11.2

## [26.02.1] Maint Release
### Bug Fixes
- Credentials: Fix Password Generator.
- Calendar: Restrict Events for client restricted agents. 
- Ticket Merge: Fix.
- Asset Transfer: Fix.
- Ticket Listing: Restrict Tickets presented in ticket list view from client restricted agents.
- Ticket Details: Deny access to client restricted agents to view tickets without client_id in uri.
- Tickets: Allow agents with restricted client access to view and edit tickets without a client.
- Ticket Change client: Limit selection for agents with restricted client access.
- Ticket Details: Don't display updated at when null.

### New Features & Updates 
- Report: Added Client Detail Auditing.
- API: Added Endpoint to retrieve time worked by agent.
- ajax-modal: Revert to previous JS implementation before 26.02 release.
- Ticket: Move Subject from Ticket main ticket header to ticket details card header.

## [26.02] Stable Release
### Bug Fixes
- Mail Parser - Do not automatically send new ticket notifications to noreply/donotreply addresses.
- Ticket: removed newline \n on Parsed emails.
- Show Trips for everyone if accounting module is enabled.
- Fix Invoice Exporting.
- Fix Billable Column not sorting correctly in tickets.
- Fix Login flow where user agent and client user exists and agent has MFA but will not let them continue.
- Fix passing missing user_id var in client portal.
- Fix Ticket Templates not auto filling when selected.
- Fix Invoices not being sent to all billings contacts when manaully sent.
- Fix Documents and Files not able to be bulk deleted.
- Fix Role Archiving, can be archived as long as no users are assigned to the role.
- Fix showing Powered By ITFlow visibility on the login screen when Whitelabel is enabled.
- Missing username in audit log on successful login due to missing passed user_id to logging.
- API: Fix updating all documents instead of the intended document.
- Documents: Fix Document created at not showing the correct creation date of the master document.
- Ticket: Fixed Using edit ticket modal agent was not able to be set.
- Always check if a user is archived and or disabled instead of just during login.
- Report: Fix Collected tax report not totalling all tax categories.

### New Features & Updates 
- Task Approval System for ticket tasks: Once an approval is requested, the task cannot be marked as complete until approved. Internal Approvals Any other technician, or Specific technician, Client Approvals Anyone (usually the requestor) Tech contacts Billing contacts.
- Printable Invoice Packing Slips now available.
- Drastic Performance Bump: Up to 50% faster queries accross the board and reduced server memory usage by 40% by switching Database Query method from mysqli_fetch_array to mysqli_fetch_assoc.
- Added Connect to Microsoft 365 Button to mail settings.
- OAUTH2 support for Microsoft 365 and Google Workspaces is now considered stable and working.
- Favorites: Assets and Credentials now can be favorited singly or by Bulk action. Favorited items appear in the client overview now.
- Files/Documents: Collapsable folders feature, collapsed by default with a button to expand all.
- URL Keys and such are now set to a more manageable 32 Characters by default.
- Various UI/UX Updates throughout the app, with focus oin ticket details, contact details modal etc.
- Added Show Archived files and documents to the files section.
- Added Bulk Archive and restore options to files and documents.
- Rewrite of the Kanban Ticket view to match our procedural style of coding.
- All options are available in TinyMCE now in Mobile mode.
- Agent names appear now in Invoice History section.
- Mail Parser: Support flowed text.
- Assets: Keep Purchase reference when copying.
- Assets: Add basic tracking history: Archiving, restoring, name changes, transferimg to new clients.
- Mail Parser: NDR Parsing.
- Allow SVG files in mail attachments.
- Tickets: Use a more friendly time worked instead of 02:41:00 translates to 2h 41m.
- Update wording on ticket to invoice item details.
- Merge Tickets: Now wth a ticket merge dropdown list of tickets instead of a text field.
- Role Permissions can now be set during role creation, update Permission UI to use radio buttons instead of select boxes.
- Bump TinyMCE 8.2.2 to 8.3.2.
- Bump PHPMailer from 7.0.1 to 7.0.2.
- Bump Datatables from 2.3.4 to 2.3.7.

## [25.12.1] Maint Release

### Major Changes
- Unified the Client/Agent Login and process (Note only Client Users can Reset passwords from the login page, does not apply to agent users).

### Bug Fixes
- Fix Payment Provider not adding an account.
- Fix New ticket button in contact details in the related tickets section.

### New Features & Updates
- You can now Set Payment Provider income/expense account, expense vendor and expense category upond creation or editing.
- Moved Saved Payment Provider Methods away from admin side nav to the count link within Payment Providers page.
- Moved AI Models from the admin side nav to the model count link within AI Providers.
- Add Favicon Reset.

## [25.12] Stable Release

### Breaking Changes ###
- For Existing installs: **php-xml** extension needs to be installed for document creation and editing, new install script does this for you as of Dec 6th 2025. To install php-xml: `sudo apt install php-xml`

### Major Changes
- Consolidated "Files" and "Documents" into a single section called **Files**.

### Bug Fixes
- Resolved issue with updating asset notes in asset details.
- Fixed problem with bulk ticket merging.
- Corrected issue where decimal inputs (e.g., price, cost) weren’t displaying on iPhones in certain forms.
- Added CSV escaping to the sample export data in areas where a sample CSV template is provided.
- Fix a race condition where dupe tickets, invoices, recurring invoices, recurring tickets, quotes will be created using the same number if created in parallel espcecially when using the API.

### New Features & Updates
- Introduced automatic subject-based ticket merging/reply detection. Now, if an email comes from a known contact or domain and the subject matches 95% of a ticket opened in the last 7 days, it will be merged automatically.
- Added `cleanInput` function to sanitize data before inserting it into the database when using MySQLi prepared statements.
- Migrated client post functionality to use MySQLi prepared statements.
- Updated payment method post functionality to use MySQLi prepared statements.
- Implemented `saveBase64Images()` to convert base64-encoded `<img>` tags into actual image files stored under `/uploads/<module>/<id>/` with secure filenames. Added wrapper functions, and updated document creation to use processed image paths.
- For new documents and document templates, images are now stored in `/uploads/documents/$document_id` instead of being stored as base64 in the database, using the `saveBase64Images()` function.
- UI/UX improvements made to the document details page.
- Removed sidebar quick-add options.
- Created new folders in the uploads directory: `documents`, `document_templates`, and `recurring_tickets`.
- Reworked the bulk action function to pass the name arrays, instead of a generic `selected_ids` array. This allows multiple bulk name arrays to be passed at once, currently used for the new file-document merge.
- Big task: Converted the remaining modals to use the new `ajax-modal` system, enabling more flexible flow expansion going forward.
- Mail queue: Added a `--no-mx-validation` flag to bypass recipient domain MX validation.
- Bump PHPMailer from 7.0.0 to 7.0.1.
- Bump stripe-php from 18.1.0 to 19.0.0.
- Bump TCPDF from 6.10.0 to 6.10.1.
- Bump TinyMCE from 8.2.0 to 8.2.2.

## [25.11.1] Maint Release

### Fixes
- Fix broken edit Payment Method.
- Fix unable to delete Vendor Template.
- Fix Mail Queue link in flash alert for testing email and sending a quote.
- Add Show Category Type select if not defined.
- Add Show Product Type select if not defined.
- Fix add ticket watcher.
- Fix if Client isn't assigned to a ticket dont show client view.
- Fix missing session client id check when paying an invoice from client portal.
- Update Composer Webklex-IMAP library dependency symfony/http-foundation from 7.3.3 to 7.3.7 to fix security related issues.
- Add back delete Payment provider the database will handle cascade deletes to saved cards, recurring payments and client payment provider reference.
- Don't show Client Tickets Breadcrumb if no client is assigned to a ticket.
- Don't Show Contact or Assignment Tab in edit ticket if no Client is Assigned.
- Don't Show add contact, asset, vendor, watcher if not client is assigned to a ticket.
- Don't Show Public Comment & Email if contact email doesn't exist.
- Fixed IMAP Test whicn now uses RAW TCP Connection instead of the depracated php-imap extension.
- Fix Broken Link in Ticket Updates via Client Portal to agent.

### Added / Changed
- [Feature] Added Asset Tags.
- [Feature] Added Quick Add Links to most side bar navs example quickly add a client from sidebar.
- Migrate ticket template add to ajax modal.
- Add TOTP secret to Client Export PDF in Credential section.
- Add UserID on hover in users listing.
- Merge ticket now redirects to the new ticket details page.
- [Feature] Add Pay via saved card under invoice Listings.
- Ticket Related Side Items UI Cleanup to use btn-tool class. 

## [25.11] Stable

### Deprecation Notice:
- **Outdated CRON Scripts**: The following scripts are removed.
  - `/scripts/cron_mail_queue.php`
  - `/scripts/cron_ticket_email_parser.php`
  - `/scripts/cron.php`
  - `/scripts/cron_domain_refresher.php`
  - `/scripts/cron_certificate_refresher.php`
  
  **Action Required**: Transition to the new versions:
  - `/cron/mail_queue.php`
  - `/cron/ticket_email_parser.php`
  - `/cron/cron.php`
  - `/cron/domain_refresher.php`
  - `/cron/certificate_refresher.php`

- PHP Extensions php-imap and php-mime-mail-parser are no longer required.
---

### Fixes
- **Ticket Listing**: Resolved issue where the “Check All” checkbox was visible even when ticket status wasn’t set. Now hidden for closed tickets only.
- **Timer Auto-Start**: Show H/M/S placeholders when timer auto-start is disabled.
- **Ticket Guest URL**: Fixed email not including the ticket guest URL key.
- **EML Generation**: Resolved issue with EML not being generated in the new ticket parser.
- **New Ticket Mail Notification**: Included message when notifying the tech of a reply in the new ticket mail parser.
- **Advanced Filter Collapse**: Added clause to prevent collapse of advanced filters when the “from” date is set to the default (1970-01-01).
- **Recurring Invoice**: Fixed issue where email was marked as sent but not actually sent when forcing a recurring invoice to an invoice.
- **CSRF Token**: Fixed issue with deleting recurring ticket from asset details page due to missing CSRF check token.
- **Vendor Website Link**: Fixed missing `https://` prefix in the vendor website link on the vendor details modal.
- **Agent Select Box**: Resolved issue where agents sometimes didn’t appear in the agent select boxes.
- **TinyMCE**: Fixed TinyMCE editor issue on Bulk Create Ticket in Assets.
- **Ticket Timer**: Fixed ticket timer initialization after reload and when the tab is put to sleep (background tab).
- **Client Deletion**: Fixed issue with client deletion.
- **Domain Records**: Added flag for missing SOA record when adding a domain (prevents subdomain creation).
- **Domain Fetching**: Quits domain record fetching if no SOA record exists (prevents subdomains).
- **Domain Expiry**: Only show time to expiry when there’s an expiry date set; otherwise, display a dash.
- **Certificates**: Improved handling of empty date in the agent UI.
- **Certificates API**: Fixed bug with missing JS to fetch certificate details.
- **API Updates**:
  - Clients API: Added support for archiving/un-archiving clients, updating client data, and abbreviation support.
  - Contacts API: Added archiving/un-archiving and restriction to only allow one primary contact per client.
  - Mail Queue: Added recipient domain MX validation before sending emails.

---

### Added / Changed
- **Backup / Restore**: Improved backup and restore by streaming data to disk (to prevent memory issues), setting unlimited timeouts, checking for bad backup contents, and using PHP for DB import instead of shell exec. Added `.htaccess` to prevent PHP execution in `/uploads/` directory.
- **Ajax Modals**: Migrated all Add and Bulk modals to the new Ajax Modal for improved performance.
- **Recurring Ticket Sorting**: Default sorting of recurring tickets by `RunDate` instead of subject.
- **Recurring Ticket Enhancements**:
  - Added Billable column.
  - Added bulk actions for setting priority, agent, billable status, and next run dates.
  - Added filters for category, assigned agent, and billable status.
  - Added new frequency options: 3-day and biweekly.
- **Asset Select**: Updated asset select dropdown to separate asset types using opt groups (planned for wider use).
- **Expiring Domains & Certificates**: Added "30 Day" warning for expiring domains and certificates in the dashboard.
- **Ticket Search**: Allowed search using both ticket prefix and number.
- **Recurring Invoice**: Cancel recurring invoices when the associated client is archived.
- **Credentials Import/Export**: Now includes TOTP secrets when importing/exporting credentials.
- **Asset Notes Import**: Allowed importing of asset notes.
- **Ticket View**: Added a "View HTML Code" button in all ticket views for TinyMCE.
- **Date Range Picker**: Updated all date filters to use the improved DateRangePicker JS.
- **Bulk Ticket Creation**: Added bulk ticket creation for clients.
- **Sidebar Updates**: Updated all sidebars to use absolute paths for easier integration with custom code.
- **Document Actions**: Added Archive and Delete buttons to the Document Details view with improved redirect behavior.
- **Ticket Template Sorting**: Allowed sorting by task count in ticket templates.
- **Contact Modal UI**: Updated contact details modal to display contact information at the top.
- **API & Code Updates**: 
  - Separated out post files for recurring tickets, invoices, expenses, and payments.
  - Removed unused budget code.
- **Invoice Product Autocomplete**: Now allows searching for product codes as well as names.
- **Client Duplicate Check**: Flags duplicate clients or leads when using the client add modal.
- **Recurring Invoice Reference**: Added a column to invoices indicating if they were created from a recurring invoice.
- **Global Search Enhancements**: 
  - Allowed ticket details to be searchable in global search.
  - Allowed searching for quotes in global search.
- **UI/UX Improvements**:
  - Spruced up the ticket details page UI.
  - Added contact email validation to flag duplicates or invalid addresses.
- **API Debugging**: Log API endpoint/URL path for authentication failures to aid in debugging.
- **Image Upload Optimization**: Removed image optimization from uploads (this will be handled by a cron job in the future).
- **View Behavior Change**: Updated ticket/invoice/quote views to always be in the Client section, showing client-side navigation and top info bar.

---

### Library Updates:
- **DataTable**: Bumped from 2.3.3 to 2.3.4.
- **TinyMCE**: Bumped from 8.0.2 to 8.2.0.
- **Stripe-PHP**: Bumped from 17.6.0 to 18.1.0.
- **PHPMailer**: Bumped from 6.10.0 to 7.0.0.
- **Chart.js**: Bumped from 4.5.0 to 4.5.1.



## [25.10.1]
- Deprecation Notice: `/scripts/cron_mail_queue.php` , `/scripts/cron_ticket_email_parser.php` , `/scripts/cron.php` `/scripts/cron_domain_refresher.php`, `/scripts/cron_certificate_refresher.php` are being phased out. Please transition to `/cron/mail_queue.php` , `/cron/ticket_email_parser.php`, `/cron/cron.php`, `/cron/domain_refresher.php`, `/cron/certificate_refresher.php` These older scripts will be removed in the November 25.11 release—update accordingly. 25.10.1 installs have the script already configured.

### Fixes
- Fix regression missing custom Favicon.
- Update SMTP and IMAP provider to allow for empty strings, empty means disabled.
- Fix Client portal Microsoft SSO Logins.
- Fix regression in Vendor Templates.
- Fix refression in some broken links from user to agent.
- Fix Project edit.
- Prevent open redirects upon agent login.
- Fix regression on switching to Webklex IMAP to allow for no SSL/TLS in IMAP.
- Fix Setup Redirect not behaving properly when setup hasnt been performed.
- Added Server Document Root Var to several includes, headers, footers files to allow includes from deeper directory strutures such as the new custom directories.
- Fix edit contact in contact details.
- Add .htaccess to /cron/.

### Added / Changed
- Support for HTML Signatures.
- Add Edit Project Functionality in a ticket.
- Added more custom locations: /cron/custom/, /scripts/custom/, /api/v1/custom/, /setup/custom/.
- Copied `/scripts/cron.php` `/scripts/cron_domain_refresher.php`, `/scripts/cron_certificate_refresher.php` to `/cron/cron.php`, `/cron/domain_refresher.php`, `/cron/certificate_refresher.php`. See Above!
- Signatures is now handled in post ticket reply on Public Comments only.

## [25.10]

### Breaking Changes
- Renamed `/user/` directory to `/agent/`.
- Deprecation Notice: `/scripts/cron_mail_queue.php` and `/scripts/cron_ticket_email_parser.php` are being phased out. Please transition to `/cron/mail_queue.php` and `/cron/ticket_email_parser.php`. These older scripts will be removed in the November release—update accordingly. New Installs via the script will have this already configured.
- Custom is working now. Custom code should be placed in /admin/custom/ , /agent/custom/ , /client/custom/ /guest/custom/
We will provide example code with directory structure for each custom directory a week after this release.

### Fixes
- Resolved issue with "Restore from Setup" not functioning correctly.
- Corrected asset name display in logs and flash messages when editing an asset in a ticket.
- Fixed Payment Provider Threshold not being applied.
- Fixed issue where Threshold setting was not saving properly.
- Various minor fixes for Payment Provider issues.
- Removed leads from the client selection list in the "New Ticket" modal.
- Fixed issues with the MFA modal.
- Resolved MFA enforcement bugs.
- Fixed KeepAlive functionality to maintain user sessions longer.
- Fixed multiple broken links caused by the `/user/` to `/agent/` path migration.
- Fixed Custom code directories.

### Added / Changed
- Removed "ACH" as a payment method; added "Bank Transfer" instead.
- Replaced relative paths with absolute paths for web assets.
- Tickets can now be resolved via the API.
- Added a filter for Archived Users and an option to restore them.
- Introduced a modal when archiving users, allowing reassignment of open and recurring tickets to another agent.
- Improved logic for determining the index/root page.
- Added "Assigned Agent" column for recurring tickets.
- Introduced "Additional Assets" option when editing assets in tickets; modal now uses the updated AJAX method.
- Added Gibraltar to the list of supported countries.
- Added Custom Link Option for the Admin Nav.
- Added Custom Link Option for the Reports Nav.

### Other notes
- Major releases will happen on the first week of every Month.

## [25.09.2]

### Fixes
- Fix Payment Method Select box in Revenue.
- Remove Extra Feeback Wording When Invoice Sends.
- Updated all CSV exports to use escape parameters.
- Fix Missing First row on Asset interface export.
- Fix Edit User not working due to incorrect modal footer path.
- Fix Add Certificate breaking due spelling on function.
- Update all CSV Exports to include company name or client name depending on when its being exported from.
- Introduced new function sanitize_filename and implmented it in all exports.
- Spruced up UI/UX Saved Paymented section in Client Portal.
- Fix add Payment Link in client portal recurring invoice section.
- Better Logic handling for default page redirect.

### Features
- Introduced new Beta mail parser cron using webklex imap library instead of php-imap as this is deprecated --Not Enabled on existing installs, only new installs.
- Introduced Beta support for OAUTH2 Authentication for Microsoft 365 and Google Workspaces for both incoming ticket parsing and outgoing email but must use new mail parser and mail queue for this to work, and requires changing the cron jobs: scripts/cron_mail_queue.php to cron/mail_queue.php and scripts/cron_ticket_email_parser.php to cron/ticket_email_parser.php.

---

## [25.09.1]

### Fixes
- **Web Installer**: Resolved issue with broken installer caused by incorrect database schema file name.
- Hide the "Add Credit" button as the feature is not fully implemented yet.
- Corrected long invoice/quote notes that were overlapping with the footer in PDF exports.
- Fixed AI settings not appearing in the Admin Menu when the Billing module was disabled.
- Enabled wrapping of client tags when they are too long.
- Fixed an issue where AI was not functioning correctly.
- Removed extra spacing between the contact name and icon in the Ticket Details contact card.

### Features
- Redesigned **AI Ticket Summary**, now divided into 3 sections: Main Issue, Actions Taken, and Resolution/Next Steps.
- Updated the **AI Ticket Summary** prompt to include ticket status, reply author, source, category, and priority.

---

## [25.09]

***BACK UP*** before updating.

---

### Breaking Changes and Notes
- We strongly recommend updating from the command line, however if performed via the webui and after performed it will return a 404. thats normal as the directory structure has changed, just close your browser then log back in then go back to update to perform the many database updates. 
- This is a major release with significant changes. While the community has done a great job identifying bugs, some may still remain — continued testing is encouraged.
- All AI settings will be **reset** and must be reconfigured using the new AI provider backend.
- The `xcustom` directory has been renamed to `custom`. All custom libraries and post-processing scripts should now be placed here.

---

### Added / Changed
- Numerous UI improvements and refinements across the application.
- Enhanced visual clarity by thickening the left border on ticket comments to help identify comment types.
- Ticket details UI redesigned to use less space at the top of the screen.
- Introduced tracking for the **first response date/time** on tickets.
- New reporting feature: **Average time to first response** on tickets.
- Stripe integration rebuilt using the new **payment provider backend**.
- Clients can now save and manage **multiple payment methods**.
- Support for selecting saved cards for **recurring invoices** in both the client and agent portals.
- Initial database structure and logic added for **credit management** (feature not yet enabled).
- Major **backend directory restructuring**.
- Introduced **stock/inventory management**, including a stock ledger backend.
- Stock quantities now update automatically when invoice items are added or removed.
- Invoice autocomplete now includes: **name, description, price, tax, stock levels**, and links `product_id` to `item_id`.
- Added a **category filter** to invoices.
- Linked stock to related expenses.
- New product fields: **location, code, and type**.
- Products now separated into two types: **Service** and **Product**.
- **Dark mode** introduced.
- Projects: Now support linking **closed tickets**.
- Clients: Added bulk actions for tags, referral source, industry, hourly rate, email, archive, and restore.
- Invoices: Bulk action added to **assign categories**.
- Assets: New `client_uri` field, visible in both the agent and client portals.
- Client Portal: Clients can now **select an asset** during ticket creation.
- Client Portal: Company logo now **displays in the header**.
- Client Portal: Dashboard cards are now **clickable** for more detail.
- Assets: Option added to include **MAC Address** in additional columns.
- Asset Interface: Bulk actions added — set DHCP, network type, and delete.
- API:
  - Added `/location` endpoint.
  - Ticket content now supports **HTML formatting**.
- New option to filter and display **500 records per page** in the footer.
- Payment methods are now treated as a **separate entity** instead of being grouped under categories.
- Updated libraries:
  - **TinyMCE**
  - **Chart.js** (major upgrade)
  - **DataTables**
  - **Bootstrap**
  - **FullCalendar**
  - **php-stripe**

---

### Fixed
- Several security vulnerabilities patched (with thanks to www.helx.io).
- Ticket status is no longer updated when scheduling.
- Client Portal: Tech contacts can no longer edit their own details.
- Fixed overlapping logo issue in Invoice/Quote PDF exports.
- Refactored `check_login.php` into multiple files for modular login functionality.
- Removed redundant logging comments for redirects.
- Renamed `get_settings.php` to `load_global_settings.php`.
- Simplified syntax for `ajax-modal` and updated usage throughout the app.
- Fixed issue where primary contact text wasn’t displaying.
- Corrected client **Net Terms** display.
- Fixed logic for recurring expense **next run date**.
- Resolved broken **IMAP test button**.
- Archived clients can no longer log into the portal.
- Searching closed tickets no longer reverts to open tickets.
- Fixed project search filter not showing completed projects.
- Fixed issue where company logo was not being removed correctly.
- Resolved API bugs:
  - Default rate and net terms.
  - Contact location.
  - Document endpoint.

---

### Developer Updates
- Replaced legacy code with newer functions like `redirect()`, `getFieldById()`, and `flash_alert()`.
- Significantly improved performance of queries used for filter selection boxes.

## [25.06.1]

### Fixed
- Fixed a regression in setup causing it to crash and never complete, due to missing default for currency.

## [25.06]

### Breaking CHANGES
- Old Document Verions will be deleted due to the major backend rewrite how document versions work.

### Added / Changed
- Improved function for retrieving remote IP address for logging purposes.
- Ticket categories are now sorted alphabetically.
- Visiting a deleted invoice or recurring invoice now redirects to the listing page; delete option added to invoice details page.
- Added "Mark as Sent" and "Make Payment" actions directly on the invoice listing page.
- Introduced Ticket Category UI for recurring tickets.
- In Project Details, bulk actions and sorting are now available for tickets.
- Updated ticket details UI to use full card stacks with edit icons for stackable items (e.g., asset, watchers, contact).
- Added a new setting to toggle AutoStart Timer in ticket details (disabled by default).
- Applied gray accent theme in the client section to visually distinguish from the global view.
- Introduced Ticket Due Date functionality (currently supports add/edit only; more updates coming next release).
- Added settings option to display Company Tax ID on invoices.
- Client overview now displays badge counts for all entities.
- Overhauled UI for Invoice, Quote, and Recurring Invoice details; switched PDF generation to TCPDF PHP from PDFMake JS.
- Document versioning has been moved to a separate backend table to resolve permanent link issues -- SEE Breaking CHANGES.
- Migrated Document Templates, Vendor Templates, and Software/License Templates to dedicated tables.
- Added functionality to mark all tasks in a ticket as complete or incomplete.
- Asset CSV import now supports a purchase date field.
- Recurring Payments have been restructured to auto-charge on the invoice due date instead of at generation time.
- Added "Base Template" label for vendor templates when available.
- Backup and restore processes now use a temporary directory; files are cleaned up automatically if operations fail.
- Added confirmation prompt when accepting or declining a quote.
- Other minor code UI/UX cleanups and refactoring throughout the app.

### Fixed
- Resolved issue with enabling MFA.
- Fixed UI regression where ticket listing columns would misalign.
- Non-billable invoices are no longer included in calculations.
- Addressed multiple minor reported security vulnerabilities.
- Tickets with open tasks are no longer resolved in bulk; a warning is shown along with a count of affected tickets.

## [25.05.1]

### Added / Changed
- Added Domain Expiring Card to Client Portal Dashboard for Primary and Technical Users.
- Added Balance and Monthly Recurring Amount to Client Portal Dahboard for Primary and Technical Users.
- Added Archive Searching to network and certificates also added unarchive capabilities to them as well.

### Fixed
- Add Payment not showing in Invoice.
- Updated Client Overview Entities to not show archived client's Entities even though the entity may not be archived.

## [25.05]

### Added / Changed
- Expanded file upload allow-list to include .bat and .stk file types.
- Added full backup/restore functionality. Backup downloads a zip that includes the SQL dump and uploads folder, setup now has option to restore from zip backup.
- Migrated Asset and Contact Links to modals to resolve variable overlap issue.
- Added Pagination to Notification Modal.
- Removed 500 Records Per Page option.
- Removed unused old DB checks in the top nav.
- Clients can now use the portal to setup Stripe automatic payments themselves for recurring invoices
- Automatic payments are now disabled for all recurring invoices if the saved payment method is removed
- Added Card Details and Payment added to Client Stripe.
- UI / UX updates to guest pay Make use of cards.
- Don't show Checkbox columns when ticket is closed, compact ticket list now matches round pills for status and priority.
- Ticket UI/UX update allow the ticket toolbar to be a little more mobile-friendly
- UI / UX Updates to Expenses - Combine Category and Description into 1 column.
- Country information is now displayed in Invoices, Quotes, Recurring Invoices, Clients, Locations, and the client top header.
- Added country-based search filters in Locations and Clients sections.
- Changed the settings name from Integrations to Identity Providers to make room for future iDPs (e.g. Google).
- Bump FullCalendar from 6.1.15 to 6.1.17.
- Bump DataTables from 2.2.2 to 2.3.1.
- Bump TCPDF from 6.8.2 to 6.9.4.
- Bump tinyMCE from 7.7.1 to 7.9.0.
- Bump phpMailer from 6.9.2 to 6.10.0.
- Bump stripe-php from 16.4.0 to 17.2.1.

### Fixed
- "None" option for SMTP encryption now functions correctly.
- Debug table row counts now reflect actual counts instead of relying on SHOW TABLE STATUS.
- Archived Categories now display properly.
- Stripe saved payment methods are now limited to credit/debit cards only.

## [25.03.6]

### Fixed
- Set default to date to 2035-12-31 as 9999-12-31 and 2999-12-31 broke certain browsers.
- Update Client PDF Export, add header added company logo.
- Present Larger clearer Warning about updates on update page.
- Allow to search by project reference.

## [25.03.5]

### Fixed
- Fixed the user listing issue when copying a trip.
- Corrected the display of recurring invoice amounts on the dashboard.
- Fixed the linking of entities with assets and contacts.
- Resolved the issue with displaying the correct mobile country code in the contact listing.
- Set the default date to `9999-12-31` to ensure future items (like invoices) are displayed by default.
- Fixed the display issue where file folders were not showing properly during document creation.
- Migrated from Dragula to SortableJS for a more modern, mobile-friendly solution.
- Added Handlebars icons for drag-and-drop items.
- Changed behavior to open Contact and Asset Details pages directly instead of using a modal.

## [25.03.4]

### Fixed
- Ability to remove additional assets from the ticket details screen.
- Fix the ability to remove assets from edit ticket not working when only 1 asset exists.
- Fix Database Backup corruption.
- Client Portal - show ticket number instead of ticket id in ticket listing.
- Add Purchase Reference to copy asset.
- Add Link to asset details from the global search.
- Fix Bulk assign ticket only showing contacts instead of ITFlow users.

## [25.03.3]

### Fixed
- Fix adding ITFlow user.
- Do not alert on inactive recurring invoices.
- Fix ticket user assignment including bulk assignment.
- Fix adding a location phone extension.
- Do not default to +1 Country code, instead default to null.
- Do not format numbers unless a country code is entered.
- Fix editing network location.
- Fix ticket redaction on client replies.
- Remove more from user activity as it requires admin privledges.
- Fix MFA Enforcement page.

## [25.03.2]

### Fixed
- Revert DB.sql change

## [25.03.1]

### Fixed
- Phone number missing in various sections.
- Match Database.
- Client Export Only display licenses users and assets from the selected client only.

## [25.03]

### Fixed
- Resolved missing attachments in ticket replies processed via the email parser.
- Fixed issue where the top half of portrait image uploads appeared cut off at the bottom.
- Ensured all tables and fields use `CHARACTER SET utf8mb4` and `COLLATE utf8mb4_general_ci` for updates and new installations.
- Converted `service_domains` table to use InnoDB instead of MyISAM.
- Fixed the initials function to properly handle UTF-8 characters, preventing contact-related issues.
- Interfaces can now start with `0`.
- Adjusted AI prompt handling to focus solely on content, avoiding unnecessary additions.

### Added / Changed
- Introduced bulk delete functionality for assets.
- Added the ability to redact ticket replies after a ticket is closed.
- Added support for redacting specific text while a ticket is open.
- Switched file upload hashing from SHA256 to MD5 to significantly improve performance.
- Enabled assigning multiple assets to a single ticket.
- Updated all many-to-many tables to support cascading deletes using foreign key associations, improving efficiency, performance, and data integrity.
- Enabled caching for AJAX modals to reduce repeated reloads and enhance browser performance.
- Upgraded DataTables from 2.2.1 to 2.2.2.
- Upgraded TinyMCE from 7.6.1 to 7.7.1, providing a significant performance boost.
- Added “Copy Credentials to Clipboard” button in AJAX asset and contact views.
- Renamed and reorganized several tables.
- Improved theme color organization by grouping primary colors and their related shades.
- Displayed a user icon next to contacts who have user accounts.
- New image uploads are now converted to optimized `.webp` format by default; original files are no longer saved. Existing images remain unchanged.
- Added international phone number support throughout the system.
- Introduced user signatures in preferences, which are now appended to all ticket replies.
- Optimized search filters to only display defined tags.
- Added “Projects” to the client-side navigation.
- Enabled “Create New Ticket” from within project details.
- Reintroduced batch payment functionality in client invoices.
- Included client abbreviations in both client and global search options.
- Added assigned software license details (User/Asset) to the client PDF export.
- Replaced client-side `pdfMake` with the PHP-based `TCPDF` library for generating client export runbooks.
- Introduced the ability to download documents as PDFs.
- Added a “Reference” field to tickets and invoices generated from recurring templates (not yet in active use).

### Breaking Changes
> **Important:** To update to this version, you **must** run the following commands from the command line from the scripts directory:
>
> ```bash
> php update_cli.php
> php update_cli.php --db_update
> ```
>
> Repeat `--db_update` until no further updates are found.
>
> **Back up your system before upgrading.**  
> This version includes numerous backend changes critical for future development.

## [25.02.4]

### Fixed
- Resolved issue preventing the addition or editing of licenses when no vendor was selected.
- Fixed several undeclared variables in AJAX contact details.
- Corrected the contact ticket count display.
- Addressed an issue where clicking "More Details" in AJAX contact/asset details failed to include the `client_id` in the URL.
- Fixed an issue with recurring invoices in the client URL: clicking "Inactive" or "Active" would unexpectedly navigate away from the client section.
- Added new php function getFieldById() to return a record using just an id and sanitized as well.

## [25.02.3]

### Fixed
- Fixed notifications being reversed as dismissed notifications.

## [25.02.2]

### Fixed
- Corrected some edit modals not showing notes correctly.
- Bugfix: When exporting to CSV, the first asset wasn't being shown.
- Fix broken create / edit credentials.
- Fixed missing Notificatons link.
- Fixed a few dead links.
- Fixed Overdue count also counting Non-Billable Invoices.
- Fix Edit Client Notes.

### Added / Changed
- Implemented SSL certificate history tracking.
- Added Inactive / Active Filter to Recurring Invoices.
- Merged Dismissed notifications and notification in one.
- Added Link Button to addd / edit Document WYSIWYG.
- Added Physical location to the asset export / import.

## [25.02.1]
### Fixed
- Resolved broken links in the client overview, project and client listings, and rack details.
- Corrected asset transfer functionality to clients.
- Fixed the ticket scheduling redirect.
- Corrected the ticket link in the Scheduled Ticket Agent Notification email.
- Addressed issues with credentials and ticket actions in the Contact Detail Modal.
- Fixed text wrapping in notifications.
- Adjusted notifications so that they are sorted with the newest first.
- Fixed drag-and-drop functionality for tickets in the Kanban view on mobile devices.
- Resolved a weird issue with TinyMCE that prevented using links referencing your ITFlow instance url.
- Corrected image orientation issues during upload and the preview optimization process.

### Added / Changed
- Introduced entity link indicator icons and counts in the contacts and credentials section.
- Implemented a fade animation for the new AJAX modal.
- Removed the Client Overview Expire Day Select and replaced it with simplified 1, 7, or 45-day options.
- Added the ability to link and unlink entities within asset details.
- Introduced quick tag/category creation across the app.
- Added a Vendor Quick Details Modal.
- Enabled vendor linking and added a License Purchase Reference in the Software Licenses section.
- Added download original, optimized and thumbnail option for images.
- Added Paid status to the top corner of Invoice PDFs.

## [25.02]
### Fixed
- Migrated several reports to the new permissions/roles system.
- Resolved issue with empty task box showing for closed/resolved tickets.
- Corrected ticket priority sorting.
- Cloned asset interfaces when transferring assets between clients.

### Added / Changed
- Restored max number of records per page option back to 500 since we dont have repeating modals.
- Bulk Categorize Tickets feature.
- Renamed "Interface port" to "Interface Description." "Interface Name" should now refer to port name and/or number.
- Changed "Transfer Asset to Client" from a single action to a bulk action.
- Updated Filter Footer UI to show "Showing x to x of x records" instead of just the total records.
- Added Client Overview section to view client assets, contacts, licenses, credentials, etc.
- Introduced Quick Peek for asset details, contact information, and document viewing throughout the ITFlow App, all made possible by AJAX.
- Enabled Simple Drag-and-Drop Ordering for Invoices, Recurring Invoices, Quotes, Ticket Tasks, and Ticket Template Tasks.
- Added new Ticket View options: Kanban and Simple View.
- Migrated all repeating modals to the new AJAX modal function for faster loading times and quicker development.
- Allowed clients to upload PDF documents to accepted quotes.
- Client Portal now shows ticket category.
- Custom links can now be added to the Client Portal navbar.
- Lots of little tweaks to UI, performance, bugs, etc.

### Breaking Changes
- Cron scripts have officially been moved to the /scripts folder and are no longer in the root directory; they must be updated to function properly.

## [25.01.3]
### Fixed
- Fixed ticket assignment modal showing client contacts.

## [25.01.2]
### Fixed
- Fixed app version.

## [25.01.1]

### Added / Changed
- Redesigned the Multi-Factor Authentication (MFA) Setup and Enforcement Flow UI/UX for a more intuitive user experience.
- Added a "Member" column in the user roles listing for improved visibility.
- General UI/UX improvements, along with minor performance optimizations and cleanups.

### Fixed
- Fixed an issue where Stripe was not appearing as a recurring payment option.
- Corrected inaccurate Quarter 2 Expense results in the Profit & Loss Report.
- Resolved TOTP code not displaying correctly on hover in the Contact or Asset Details sections.
- Archived contacts no longer appear in the Bulk Mail section.
- Fixed an issue where the Ticket Assign Modal was showing both ITFlow and client users.
- Fixed issue with login key redirecting to legacy client portal page.

## [25.01]

### Added / Changed
- Added support for saving cards in Stripe for automatic invoice payments.
- Page titles now display detailed information (e.g., page name, client selection, company name, ticket and invoice info) for easier multi-tab navigation.
- Reintroduced the new admin role-check for admin pages.
- Admin roles can now be archived.
- Debug mode now shows the current Git branch.
- The auto-acknowledgment email for email-parsed tickets now includes a guest link.
- Recurring tickets no longer require a contact.
- Stripe online payment setup now prompts you to set the income/expense account.
- New cron/CLI scripts have been moved to the `/scripts` subfolder — remember to update your cron configurations!
- Moved modal includes to `/modals` to tidy up the root directory.
- Moved most include files to `/includes` to improve directory structure.
- Moved guest pages to `/guest` for better organization.
- Renamed the include file `pagination.php` to `filter_footer.php`, as it is used in conjunction with `filter_header.php` for page filtering.
- Guest ticket feedback now shows the ticket prefix and number, not just the ID.
- Individual POST handler logic pages are no longer directly accessible.
- Added the ability to delete payments on the Payments and Client Payments pages.
- Implemented domain history tracking.
- Added Asset Interface Linking/Connections to show what interface is connected to which interface port of another asset.
- Added Force Recurring Ticket option in more locations, not just for recurring tickets.
- Implemented row spanning and centered devices that occupy multiple units in a rack.
- Added tooltips to main navigation badge counts to clarify what is being counted.
- Reduced max records per page from 500 to 100 to prevent performance issues.
- Updated several plugins:
  - `stripe-php` from 10.5.0 to 16.4.0
  - `Inputmask` from 5.0.8 to 5.0.9
  - `DataTables` from 2.1.8 to 2.2.1
  - `pdfmake` from 0.2.8 to 0.2.18
  - `php-mime-mail-parser` to 9.0.1
  - `TinyMCE` from 7.5.1 to 7.6.1
- Removed unused libraries from the vendor folder and moved Stripe to the plugins folder, eliminating the vendor folder.
- Merged the MFA TOTP functionality files `base32static.php` and `rfc6238.php` into a single file (`totp`) and moved it to the plugins folder.
- No longer need to pass the DB connection (`$mysqli`) to the `addToMailQueue` function.
- Disabled HTML Purifier caching.
- Replaced the `nullable_htmlentities` function with `htmlspecialchars`.
- Updated filter variable naming.
- Implemented other minor UI updates, performance optimizations, and directory cleanups.

### Fixed
- Fixed an issue where the ticket edit modal didn't show multi-client or no-client projects.
- Fixed asset interface losing DHCP settings.
- Fixed a 500 error when creating or editing recurring expenses due to an incorrect variable name.
- Fixed tickets created via the portal/email not being marked as billable.
- Fixed issues with editing recurring expenses.
- Resolved a regression where the TinyMCE editor didn’t display when adding or editing ticket templates.
- Fixed a TinyMCE license issue.

### Removed / Deprecated
- Deprecated the cron scripts in the root directory. Cron jobs should now use the ones in the `/scripts` subfolder, which no longer require a cron key and must be run via CLI.

### BREAKING CHANGES
- The client portal has been moved from `/portal` to `/client`:
  - Links in previous emails will be broken.
  - The Azure Entra ID SSO Redirect URI needs to be updated to `/client`.
  - You may need to update other links (e.g., website, support page).
- Guest links have been moved from `/` to `/guest`. Previous links will be broken.

## [24.12]

### Added / Changed
- Introduced versioned releases for the first time!
