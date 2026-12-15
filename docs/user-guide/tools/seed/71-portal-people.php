<?php
/*
 * Demo data for the Employee portal chapter of the user guide (group "portal", pages 70-72). Run AFTER 70-portal.php.
 *
 *   RIVETIT_APP_DIR=<app dir> php docs/user-guide/tools/seed/71-portal-people.php
 *
 * WHAT IT ADDS (everything is fictional; addresses use the reserved .example domain; nothing is sent anywhere)
 *   - Six more employee portal logins (user_type = 2, local password DemoPass#2026), so the portal has eight in all:
 *         sophie.tran@   HR Coordinator, ordinary employee                      (70-portal.php)
 *         grace.okafor@  Finance Director, department primary contact           (70-portal.php)
 *         tom.kessler@   Senior Accountant, ordinary employee, laptop warranty ending soon
 *         aisha.rahman@  Production Supervisor, a MANAGER (has direct reports, is not a department administrator)
 *         jake.sullivan@ Machine Operator, reports to Aisha
 *         riley.quinn@   NEW contact: Machine Operator, started 4 days ago, has an onboarding checklist
 *         carlos.mendoza@ Plant Manager, department primary contact
 *         yuki.tanaka@   Engineering Manager, primary AND technical contact
 *   - Devices for them (with the operating system and last-seen time the portal shows), an RMM link per device.
 *   - One onboarding run for Riley from the existing "Plant Floor Onboarding" template (skipped if the template is missing).
 *   - A catalog item with a manager-approval step ("Request a software license") and two pending requests from Aisha's team,
 *     so Aisha has "Waiting on me" and "My approvals".
 *   - Portal announcements (information, pinned important, urgent for one department, scheduled and expired ones for the admin list).
 *   - HR requests (pending, approved, rejected, withdrawn), and the two portal switches ("Allow onboarding requests" and
 *     "Allow HR requests") turned ON.
 *   - Help-article reads so "Popular this month" has something to show.
 *
 * IDEMPOTENT: every row is guarded by a natural key (email / name / title / subject). Re-running adds nothing.
 * Nothing secret is printed. Mail: no mail is queued (rows are written directly, not through the app's notification code).
 */

if (php_sapi_name() !== 'cli') {
    exit("Run this from the command line.\n");
}

$app = getenv('RIVETIT_APP_DIR') ?: '/tmp/rivetit-user-guide-demo';
if (!is_file($app . '/config.php')) {
    fwrite(STDERR, "71-portal-people: cannot find the app (no config.php in '$app'). Set RIVETIT_APP_DIR.\n");
    exit(1);
}
chdir($app . '/scripts');
require_once '../config.php';
require_once '../functions.php';

// The app keeps company-local times (settings.config_timezone) but this CLI session is UTC: without this, NOW() in the rows
// below would land hours in the future ("in 5 hours"). Same trick as the SQL seeds' --init-command in build-demo.sh.
$tz_name = (string) (mysqli_fetch_row(mysqli_query($mysqli, "SELECT config_timezone FROM settings WHERE company_id = 1"))[0] ?? '') ?: 'America/Chicago';
$tz_off = (new DateTime('now', new DateTimeZone($tz_name)))->format('P');
mysqli_query($mysqli, "SET time_zone = '" . mysqli_real_escape_string($mysqli, $tz_off) . "'");

const PORTAL_PASSWORD = 'DemoPass#2026';

function fail(string $msg): void
{
    fwrite(STDERR, "71-portal-people: $msg\n");
    exit(1);
}

function run(string $sql)
{
    global $mysqli;
    $r = mysqli_query($mysqli, $sql);
    if ($r === false) {
        fail('SQL failed: ' . mysqli_error($mysqli) . ' -- ' . substr(preg_replace('/\s+/', ' ', $sql), 0, 200));
    }
    return $r;
}

function esc($v): string
{
    global $mysqli;
    return mysqli_real_escape_string($mysqli, (string) $v);
}

function val(string $sql)
{
    $row = mysqli_fetch_row(run($sql));
    return $row ? $row[0] : null;
}

function row(string $sql): ?array
{
    return mysqli_fetch_assoc(run($sql)) ?: null;
}

function newId(): int
{
    global $mysqli;
    return (int) mysqli_insert_id($mysqli);
}

function need(string $sql, string $what): int
{
    $v = val($sql);
    if ($v === null) {
        fail("$what not found - have 00-core.sql and 70-portal.php been applied?");
    }
    return (int) $v;
}

function say(string $line): void
{
    echo "  $line\n";
}

function contactId(string $email): int
{
    return need("SELECT contact_id FROM contacts WHERE contact_email = '" . esc($email) . "' AND contact_archived_at IS NULL LIMIT 1", "Person $email");
}

echo "71-portal-people: seeding employee portal people, devices, approvals, announcements and HR requests\n";

$admin  = need("SELECT user_id FROM users WHERE user_email = 'alex.morgan@summitridge.example'", 'Administrator Alex Morgan');
$priya  = need("SELECT user_id FROM users WHERE user_email = 'priya.nair@summitridge.example'", 'Agent Priya Nair');
$marcus = need("SELECT user_id FROM users WHERE user_email = 'marcus.lee@summitridge.example'", 'Agent Marcus Lee');
$production = need("SELECT client_id FROM clients WHERE client_name = 'Production'", 'Department Production');
$finance    = need("SELECT client_id FROM clients WHERE client_name = 'Finance & Accounting'", 'Department Finance & Accounting');
$hr         = need("SELECT client_id FROM clients WHERE client_name = 'Human Resources'", 'Department Human Resources');
$engineering = need("SELECT client_id FROM clients WHERE client_name = 'Engineering'", 'Department Engineering');

// ---- 1. a new hire who is already on the books (Production) ---------------------------------------------------------------

$aisha_id = contactId('aisha.rahman@summitridge.example');
if (val("SELECT contact_id FROM contacts WHERE contact_email = 'riley.quinn@summitridge.example'") === null) {
    run("INSERT INTO contacts SET contact_name = 'Riley Quinn', contact_email = 'riley.quinn@summitridge.example', contact_title = 'Machine Operator',
            contact_manager_id = $aisha_id, contact_employment_status = 'active', contact_employee_type = 'employee',
            contact_start_date = CURDATE() - INTERVAL 4 DAY, contact_client_id = $production");
    say('person Riley Quinn');
}

// ---- 2. portal logins (same recipe as agent/post/contact.php: users row, user_type 2, linked through contact_user_id) -------

function portalLogin(string $email): int
{
    $c = row("SELECT contact_id, contact_name, contact_user_id FROM contacts WHERE contact_email = '" . esc($email) . "' AND contact_archived_at IS NULL LIMIT 1");
    if (!$c) {
        fail("person $email not found");
    }
    if ((int) $c['contact_user_id'] > 0) {
        return (int) $c['contact_user_id'];
    }
    $existing = val("SELECT user_id FROM users WHERE user_email = '" . esc($email) . "' AND user_type = 2 LIMIT 1");
    if ($existing !== null) {
        $user_id = (int) $existing;
    } else {
        $hash = password_hash(PORTAL_PASSWORD, PASSWORD_DEFAULT);
        run("INSERT INTO users SET user_name = '" . esc($c['contact_name']) . "', user_email = '" . esc($email) . "', user_password = '" . esc($hash) . "', user_auth_method = 'local', user_type = 2");
        $user_id = (int) mysqli_insert_id($GLOBALS['mysqli']);
        say("portal login created for $email");
    }
    run("UPDATE contacts SET contact_user_id = $user_id WHERE contact_id = " . (int) $c['contact_id']);
    return $user_id;
}

$users = [];
foreach (['tom.kessler', 'aisha.rahman', 'jake.sullivan', 'riley.quinn', 'carlos.mendoza', 'yuki.tanaka'] as $local) {
    $users[$local] = portalLogin($local . '@summitridge.example');
}

// ---- 3. devices -------------------------------------------------------------------------------------------------------------

/** $seen_minutes_ago: how long ago the RMM last saw the device (null = never). */
function seedDevice(int $client_id, string $name, string $type, string $make, string $model, string $serial, string $desc, string $assignee_email, ?int $warranty_days, int $purchased_days_ago, string $os, ?int $seen_minutes_ago): void
{
    $id = val("SELECT asset_id FROM assets WHERE asset_name = '" . esc($name) . "' AND asset_client_id = $client_id LIMIT 1");
    if ($id === null) {
        $contact = contactId($assignee_email);
        $warranty = $warranty_days === null ? 'NULL' : "CURDATE() + INTERVAL $warranty_days DAY";
        run("INSERT INTO assets SET asset_type = '" . esc($type) . "', asset_name = '" . esc($name) . "', asset_description = '" . esc($desc) . "',
                asset_make = '" . esc($make) . "', asset_model = '" . esc($model) . "', asset_serial = '" . esc($serial) . "', asset_os = '" . esc($os) . "',
                asset_status = 'Deployed', asset_purchase_date = CURDATE() - INTERVAL $purchased_days_ago DAY, asset_warranty_expire = $warranty,
                asset_install_date = CURDATE() - INTERVAL " . max(1, $purchased_days_ago - 10) . " DAY, asset_contact_id = $contact, asset_client_id = $client_id");
        $id = newId();
        say("asset $name");
    }
    $id = (int) $id;
    // The portal shows "last seen" from the endpoint agent or the RMM link, whichever is newer. One RMM link row per demo device.
    if ($seen_minutes_ago !== null && val("SELECT id FROM asset_rmm_links WHERE asset_id = $id LIMIT 1") === null) {
        $integration = (int) (val("SELECT integration_id FROM asset_rmm_links ORDER BY id ASC LIMIT 1") ?? 1);
        run("INSERT INTO asset_rmm_links SET asset_id = $id, integration_id = $integration, hostname = '" . esc($name) . "', rmm_status = 'online',
                last_seen = NOW() - INTERVAL $seen_minutes_ago MINUTE, last_sync = NOW() - INTERVAL $seen_minutes_ago MINUTE, os_name = '" . esc($os) . "',
                created_at = NOW(), updated_at = NOW()");
    }
}

// Existing demo devices keep their records; LT-HR-06 and LT-FIN-08 (70-portal.php) get an operating system and a last-seen time here.
foreach ([['LT-HR-06', $hr, 'Windows 11 Pro', 6], ['LT-FIN-08', $finance, 'Windows 11 Pro', 2 * 1440 + 90]] as [$n, $c, $os, $min]) {
    $aid = val("SELECT asset_id FROM assets WHERE asset_name = '$n' AND asset_client_id = $c LIMIT 1");
    if ($aid !== null) {
        run("UPDATE assets SET asset_os = '" . esc($os) . "' WHERE asset_id = " . (int) $aid . " AND (asset_os IS NULL OR asset_os = '')");
        if (val("SELECT id FROM asset_rmm_links WHERE asset_id = " . (int) $aid . " LIMIT 1") === null) {
            $integration = (int) (val("SELECT integration_id FROM asset_rmm_links ORDER BY id ASC LIMIT 1") ?? 1);
            run("INSERT INTO asset_rmm_links SET asset_id = " . (int) $aid . ", integration_id = $integration, hostname = '$n', rmm_status = 'online',
                    last_seen = NOW() - INTERVAL $min MINUTE, last_sync = NOW() - INTERVAL $min MINUTE, os_name = '" . esc($os) . "', created_at = NOW(), updated_at = NOW()");
        }
    }
}

seedDevice($production, 'LT-PROD-12', 'Laptop', 'Lenovo', 'ThinkPad E14', 'PROD12-8K3M1V', 'Production supervisor laptop', 'aisha.rahman@summitridge.example', 18, 1100, 'Windows 11 Pro', 3);
seedDevice($production, 'TAB-PROD-03', 'Tablet', 'Samsung', 'Galaxy Tab Active4 Pro', 'PROD03-5T9R2Q', 'Machine operator tablet', 'jake.sullivan@summitridge.example', 380, 300, 'Android 14', 55);
seedDevice($production, 'SCN-PROD-11', 'Scanner', 'Zebra', 'TC21 handheld', 'PROD11-2D7H4S', 'Handheld barcode scanner', 'riley.quinn@summitridge.example', 700, 12, 'Android 13', 14 * 60);
seedDevice($production, 'LT-PROD-01', 'Laptop', 'Dell', 'Latitude 5540', 'PROD01-6F1W8L', 'Plant manager laptop', 'carlos.mendoza@summitridge.example', 210, 520, 'Windows 11 Pro', 25);
seedDevice($engineering, 'LT-ENG-09', 'Laptop', 'Dell', 'Precision 5680', 'ENG09-3C5Z7N', 'Engineering manager laptop', 'yuki.tanaka@summitridge.example', 540, 200, 'Windows 11 Pro', 8);
// Tom's laptop (LT-FIN-02) comes from the core data. Give it a known state: seen 5 days ago, warranty ending in 40 days.
$tom_asset = val("SELECT asset_id FROM assets WHERE asset_contact_id = " . contactId('tom.kessler@summitridge.example') . " AND asset_archived_at IS NULL ORDER BY asset_id LIMIT 1");
if ($tom_asset !== null) {
    run("UPDATE assets SET asset_warranty_expire = CURDATE() + INTERVAL 40 DAY WHERE asset_id = " . (int) $tom_asset);
    run("UPDATE asset_rmm_links SET last_seen = NOW() - INTERVAL 5 DAY WHERE asset_id = " . (int) $tom_asset);
}

// ---- 4. Riley's onboarding checklist (Plant Floor Onboarding) -----------------------------------------------------------------

$riley = contactId('riley.quinn@summitridge.example');
$tpl = val("SELECT workflow_template_id FROM workflow_templates WHERE name = 'Plant Floor Onboarding' AND type = 'onboarding' LIMIT 1");
if ($tpl !== null && val("SELECT run_id FROM workflow_runs WHERE contact_id = $riley LIMIT 1") === null) {
    $tpl = (int) $tpl;
    run("INSERT INTO workflow_runs SET workflow_template_id = $tpl, contact_id = $riley, type = 'onboarding', status = 'in_progress', started_by = $admin, started_at = NOW() - INTERVAL 4 DAY");
    $run = newId();
    run("INSERT INTO workflow_run_tasks (run_id, title, instructions, category, default_owner, required, sort_order, status, completed_by, completed_at, due_at)
         SELECT $run, t.title, t.instructions, t.category, t.default_owner, t.required, t.sort_order,
                CASE t.sort_order WHEN 0 THEN 'completed' ELSE 'pending' END,
                CASE t.sort_order WHEN 0 THEN $priya ELSE NULL END,
                CASE t.sort_order WHEN 0 THEN NOW() - INTERVAL 3 DAY ELSE NULL END,
                CASE t.sort_order WHEN 0 THEN NOW() - INTERVAL 3 DAY WHEN 1 THEN CURDATE() + INTERVAL 1 DAY ELSE CURDATE() + INTERVAL 2 DAY END
         FROM workflow_template_tasks t WHERE t.workflow_template_id = $tpl ORDER BY t.sort_order ASC");
    say("onboarding checklist for Riley Quinn");
}

// ---- 5. a catalog item with a manager-approval step, and two pending requests -------------------------------------------------

$software = val("SELECT category_id FROM categories WHERE category_name = 'Software' AND category_type = 'Ticket' LIMIT 1");
if ($software === null) {
    fail("ticket category 'Software' not found - has 70-portal.php been applied?");
}
$item = val("SELECT catalog_item_id FROM service_catalog_items WHERE name = 'Request a software license' LIMIT 1");
if ($item === null) {
    run("INSERT INTO service_catalog_items SET name = 'Request a software license', description = 'Ask for a paid program such as a CAD or label-design tool. Your manager approves it first.',
            icon = 'fa-id-card', ticket_subject_template = 'Software license request', ticket_category_id = " . (int) $software . ", default_priority = 'Medium',
            is_active = 1, sort_order = 25, requires_approval = 1, risk_score = 40, auto_approve_below = 0");
    $item = newId();
    run("INSERT INTO service_catalog_fields SET catalog_item_id = $item, field_key = 'program', label = 'Program name', field_type = 'text', is_required = 1, placeholder = 'e.g. label design tool', sort_order = 1");
    run("INSERT INTO service_catalog_fields SET catalog_item_id = $item, field_key = 'reason', label = 'Why do you need it?', field_type = 'textarea', is_required = 1, sort_order = 2");
    run("INSERT INTO service_catalog_approval_steps SET catalog_item_id = $item, step_order = 1, approver_type = 'requester_manager', approver_id = NULL, mode = 'any', risk_min = 0, risk_max = 100");
    say('catalog item Request a software license');
}
$item = (int) $item;
$step = (int) val("SELECT step_id FROM service_catalog_approval_steps WHERE catalog_item_id = $item ORDER BY step_id LIMIT 1");

$prefix = (string) val("SELECT config_ticket_prefix FROM settings WHERE company_id = 1");
$on_hold = need("SELECT ticket_status_id FROM ticket_statuses WHERE ticket_status_name = 'On Hold' LIMIT 1", 'Ticket status On Hold');

function approvalRequest(int $item, int $step, int $client, string $requester_email, int $requester_user, string $program, string $reason, int $minutes_ago): void
{
    global $prefix, $on_hold, $software, $priya;
    $subject = 'Software license request: ' . $program;
    if (val("SELECT ticket_id FROM tickets WHERE ticket_subject = '" . esc($subject) . "' AND ticket_client_id = $client LIMIT 1") !== null) {
        return;
    }
    $contact = contactId($requester_email);
    $manager = (int) val("SELECT contact_manager_id FROM contacts WHERE contact_id = $contact");
    run("UPDATE settings SET config_ticket_next_number = LAST_INSERT_ID(config_ticket_next_number), config_ticket_next_number = config_ticket_next_number + 1 WHERE company_id = 1");
    $number = newId();
    $details = '<p><strong>Program name:</strong> ' . htmlspecialchars($program) . '</p><p><strong>Why do you need it?</strong> ' . htmlspecialchars($reason) . '</p>';
    run("INSERT INTO tickets SET ticket_prefix = '" . esc($prefix) . "', ticket_number = $number, ticket_source = 'Portal', ticket_category = " . (int) $software . ",
            ticket_subject = '" . esc($subject) . "', ticket_details = '" . esc($details) . "', ticket_priority = 'Medium', ticket_status = $on_hold,
            ticket_billable = 0, ticket_url_key = '" . esc(randomString(32)) . "', ticket_created_at = NOW() - INTERVAL $minutes_ago MINUTE,
            ticket_updated_at = NOW() - INTERVAL $minutes_ago MINUTE, ticket_created_by = $requester_user, ticket_assigned_to = $priya,
            ticket_client_id = $client, ticket_contact_id = $contact, ticket_catalog_item_id = $item");
    $ticket = newId();
    run("INSERT INTO ticket_replies SET ticket_reply = '<p>Held for approval. The ticket is released when every approval step has approved it.</p>', ticket_reply_type = 'System',
            ticket_reply_by = 0, ticket_reply_ticket_id = $ticket, ticket_reply_emailed = 1, ticket_reply_created_at = NOW() - INTERVAL $minutes_ago MINUTE");
    $values = json_encode([
        ['key' => 'program', 'label' => 'Program name', 'type' => 'text', 'value' => $program],
        ['key' => 'reason', 'label' => 'Why do you need it?', 'type' => 'textarea', 'value' => $reason],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    run("INSERT INTO service_catalog_requests SET catalog_item_id = $item, ticket_id = $ticket, client_id = $client, contact_id = $contact, requested_by_user_id = 0,
            field_values = '" . esc($values) . "', status = 'pending_approval', current_step = 1, risk_score = 40, created_at = NOW() - INTERVAL $minutes_ago MINUTE");
    $request = newId();
    run("INSERT INTO service_catalog_request_approvals SET request_id = $request, step_order = 1, step_mode = 'any', step_id = $step, approver_contact_id = $manager,
            status = 'pending', created_at = NOW() - INTERVAL $minutes_ago MINUTE");
    say("approval request $program");
}

approvalRequest($item, $step, $production, 'jake.sullivan@summitridge.example', $users['jake.sullivan'], 'Label design tool',
    'I print the shipping labels for line 2 by hand every shift. The tool would let me print them from the tablet.', 3 * 60);
approvalRequest($item, $step, $production, 'emma.novak@summitridge.example', 0, 'Inspection report viewer',
    'I need to open the supplier inspection reports, which arrive as a special file type.', 26 * 60);

// ---- 6. portal switches and announcements -----------------------------------------------------------------------------------

run("UPDATE settings SET config_portal_onboarding_requests = 1, config_portal_hr_requests = 1 WHERE company_id = 1");
$onb_tpl = val("SELECT workflow_template_id FROM workflow_templates WHERE name = 'New Employee Onboarding' AND type = 'onboarding' AND is_active = 1 LIMIT 1");
if ($onb_tpl !== null) {
    run("UPDATE settings SET config_portal_onboarding_template_id = " . (int) $onb_tpl . " WHERE company_id = 1 AND config_portal_onboarding_template_id = 0");
}

/** $client 0 = all departments. publish/expire are minutes from now (negative = in the past, null = none). */
function announce(string $title, string $body, string $severity, int $client, int $pinned, int $publish_min, ?int $expire_min): void
{
    global $admin;
    if (val("SELECT announcement_id FROM portal_announcements WHERE announcement_title = '" . esc($title) . "' LIMIT 1") !== null) {
        return;
    }
    $expires = $expire_min === null ? 'NULL' : "NOW() + INTERVAL $expire_min MINUTE";
    run("INSERT INTO portal_announcements SET announcement_title = '" . esc($title) . "', announcement_body = '" . esc($body) . "', announcement_severity = '" . esc($severity) . "',
            announcement_client_id = $client, announcement_pinned = $pinned, announcement_publish_at = NOW() + INTERVAL $publish_min MINUTE,
            announcement_expires_at = $expires, announcement_created_by = $admin");
    say("announcement $title");
}

$day = 1440;
announce('Planned maintenance: email and Wi-Fi', "On Saturday night between 10 pm and 2 am IT will update the mail servers and the office Wi-Fi.\nYou may be signed out of email once. Nothing is needed from you.", 'info', 0, 0, -2 * $day, 4 * $day);
announce('Welcome to the new employee portal', "You can now see your devices, follow your requests and read help articles in one place.\nUse the box at the top of this page to ask for help.", 'important', 0, 1, -5 * $day, null);
announce('Production floor: scanners need a restart', "The new firmware is installed. Please restart your handheld scanner at the start of your next shift.", 'urgent', $production, 0, -90, 2 * $day);
announce('Quarterly security awareness training opens', 'Your assignment will appear under Training next Monday.', 'info', 0, 0, 3 * $day, 30 * $day);
announce('Legacy VPN client retired', 'The old VPN client stopped working on 1 October. Use the new client described in the Knowledge Base.', 'important', 0, 0, -40 * $day, -10 * $day);

// ---- 7. HR requests -----------------------------------------------------------------------------------------------------------------

function hrRequest(string $type, int $client, string $by_email, ?string $subject_email, string $subject_name, ?string $effective_days, array $payload, string $status, ?string $comment, int $minutes_ago): void
{
    global $admin, $mysqli;
    $by = contactId($by_email);
    $subject_id = $subject_email ? contactId($subject_email) : null;
    if (val("SELECT hr_request_id FROM hr_workflow_requests WHERE hr_type = '$type' AND hr_client_id = $client AND hr_subject_name = '" . esc($subject_name) . "' LIMIT 1") !== null) {
        return;
    }
    $effective = $effective_days === null ? 'NULL' : "CURDATE() + INTERVAL $effective_days DAY";
    $decided = $status === 'pending' ? 'NULL' : 'NOW() - INTERVAL ' . max(1, $minutes_ago - 120) . ' MINUTE';
    $decider = in_array($status, ['approved', 'rejected'], true) ? $admin : 'NULL';
    $tpl = 'NULL';
    if ($status === 'approved') {
        $t = val("SELECT workflow_template_id FROM workflow_templates WHERE type = '" . esc($type) . "' AND is_active = 1 ORDER BY workflow_template_id LIMIT 1");
        $tpl = $t === null ? 'NULL' : (int) $t;
    }
    run("INSERT INTO hr_workflow_requests SET hr_type = '$type', hr_client_id = $client, hr_requested_by_contact_id = $by, hr_subject_contact_id = " . ($subject_id ?? 'NULL') . ",
            hr_subject_name = '" . esc($subject_name) . "', hr_effective_date = $effective, hr_payload = '" . esc(json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . "',
            hr_status = '$status', hr_template_id = $tpl, hr_decided_by_user_id = $decider, hr_decided_at = $decided,
            hr_decision_comment = " . ($comment === null ? 'NULL' : "'" . esc($comment) . "'") . ", hr_created_at = NOW() - INTERVAL $minutes_ago MINUTE");
    say("HR request $type $subject_name ($status)");
}

$jake = contactId('jake.sullivan@summitridge.example');
$aisha_manager_of_production = $production;
hrRequest('onboarding', $production, 'aisha.rahman@summitridge.example', null, 'Dana Whitcomb', '21',
    ['name' => 'Dana Whitcomb', 'email' => 'dana.whitcomb.personal@example.org', 'start_date' => date('Y-m-d', strtotime('+21 days')), 'manager_id' => $aisha_id, 'title' => 'Machine Operator', 'notes' => 'Needs a handheld scanner and a floor login.'],
    'pending', null, 5 * 60);
hrRequest('role_change', $production, 'aisha.rahman@summitridge.example', 'jake.sullivan@summitridge.example', 'Jake Sullivan', '30',
    ['subject_contact_id' => $jake, 'effective_date' => date('Y-m-d', strtotime('+30 days')), 'notes' => 'Promotion to lead operator after the line 2 training.', 'new_title' => 'Lead Machine Operator'],
    'pending', null, 2 * $day);
hrRequest('offboarding', $production, 'carlos.mendoza@summitridge.example', 'emma.novak@summitridge.example', 'Emma Novak', '-3',
    ['subject_contact_id' => contactId('emma.novak@summitridge.example'), 'effective_date' => date('Y-m-d', strtotime('-3 days')), 'notes' => 'Moved to the Quality department at the supplier site.'],
    'rejected', 'This is a transfer, not a leaver. Please use the department transfer from the People list instead.', 6 * $day);
hrRequest('onboarding', $production, 'carlos.mendoza@summitridge.example', null, 'Marlon Reyes', '-10',
    ['name' => 'Marlon Reyes', 'email' => 'marlon.reyes.personal@example.org', 'start_date' => date('Y-m-d', strtotime('-10 days')), 'manager_id' => contactId('carlos.mendoza@summitridge.example'), 'title' => 'Maintenance Technician', 'notes' => ''],
    'approved', 'Started the Plant Floor onboarding.', 12 * $day);
hrRequest('role_change', $finance, 'grace.okafor@summitridge.example', 'tom.kessler@summitridge.example', 'Tom Kessler', '45',
    ['subject_contact_id' => contactId('tom.kessler@summitridge.example'), 'effective_date' => date('Y-m-d', strtotime('+45 days')), 'notes' => '', 'new_title' => 'Finance Manager'],
    'cancelled', null, 9 * $day);

// ---- 8. help-article reads, so "Popular this month" has data --------------------------------------------------------------------

$reads = [['Connect to the staff Wi-Fi', 9], ['How to spot a phishing email', 7], ['Use the VPN from home', 5], ['Set up work email on your phone', 3], ['Change your Department Portal password', 2]];
$readers = ['sophie.tran', 'grace.okafor', 'tom.kessler', 'aisha.rahman', 'jake.sullivan', 'riley.quinn', 'carlos.mendoza', 'yuki.tanaka', 'lena.fischer'];
if ((int) val("SELECT COUNT(*) FROM kb_article_views") === 0) {
    foreach ($reads as [$title, $n]) {
        $a = val("SELECT kb_article_id FROM kb_articles WHERE kb_article_title = '" . esc($title) . "' AND kb_article_client_visible = 1 LIMIT 1");
        if ($a === null) {
            continue;
        }
        for ($i = 0; $i < $n; $i++) {
            $reader = $readers[$i % count($readers)] . '@summitridge.example';
            $cid = (int) val("SELECT contact_id FROM contacts WHERE contact_email = '" . esc($reader) . "' LIMIT 1");
            $clid = (int) val("SELECT contact_client_id FROM contacts WHERE contact_id = $cid");
            run("INSERT INTO kb_article_views SET view_article_id = " . (int) $a . ", view_contact_id = $cid, view_client_id = $clid, view_at = NOW() - INTERVAL " . (1 + $i * 2) . " DAY");
        }
    }
    say('help-article reads');
}

echo "71-portal-people: done\n";
