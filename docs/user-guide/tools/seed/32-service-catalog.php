<?php
/*
 * Demo data for the request catalog, risk and approvals part of the Service Desk guide (page 12).
 *
 *   RIVETIT_APP_DIR=<app dir> php docs/user-guide/tools/seed/32-service-catalog.php
 *
 * WHAT IT ADDS (fictional; addresses use the reserved .example domain)
 *   - Three catalog categories (the tile groups on Request Something) and the existing demo items put in them.
 *   - Two catalog items of its own, with a request form, risk rules and approval steps:
 *       "Order a laptop or workstation"  question list with a Table question and a conditional question, base risk 20,
 *                                        three risk rules, a two-stage chain (stage 1 = Priya Nair and Alex Morgan decide in PARALLEL,
 *                                        stage 2 = the Help Desk Lead role, only for requests with a risk score of 34 or more),
 *                                        reminders after 24 h, escalation after 72 h.
 *       "Access to a restricted shared folder"  one stage: the requester's manager.
 *   - Five requests raised through the app's own ServiceCatalogService::createRequest() / decide(), so the held tickets,
 *     approval rows, notifications and the "Held for approval" notes are exactly what the app writes:
 *       pending at stage 1 (Priya and Alex both have it in "Waiting for me"), approved (low risk skipped stage 2),
 *       pending at stage 2, pending with the requester's manager, rejected with a reason.
 *   - One out-of-office delegation (Priya hands approvals to Marcus Lee next week).
 *
 * The approval worker (Administration > Service Catalog > Approval worker) is left OFF, as it is by default.
 * IDEMPOTENT: items/categories are looked up by name; a request is skipped when one with the same "requested for" answer exists.
 */

if (php_sapi_name() !== 'cli') {
    exit("Run this from the command line.\n");
}
$app = getenv('RIVETIT_APP_DIR') ?: '/tmp/rivetit-user-guide-demo';
if (!is_file($app . '/config.php')) {
    fwrite(STDERR, "32-service-catalog: cannot find the app (no config.php in '$app'). Set RIVETIT_APP_DIR.\n");
    exit(1);
}
chdir($app . '/scripts');
require_once '../config.php';
require_once '../functions.php';
require_once '../src/ITSM/ServiceCatalogService.php';

$tz_name = (string) (mysqli_fetch_row(mysqli_query($mysqli, "SELECT config_timezone FROM settings WHERE company_id = 1"))[0] ?? '') ?: 'America/Chicago';
date_default_timezone_set($tz_name);
mysqli_query($mysqli, "SET time_zone = '" . mysqli_real_escape_string($mysqli, (new DateTime('now', new DateTimeZone($tz_name)))->format('P')) . "'");

// The app's ticket helpers read config_* globals that the web request loads from settings.
$srow = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT * FROM settings WHERE company_id = 1"));
foreach ($srow as $k => $v) { if (strpos($k, 'config_') === 0) { $GLOBALS[$k] = $v; } }

function q(string $sql) { global $mysqli; return mysqli_query($mysqli, $sql); }
function one(string $sql) { $r = q($sql); $x = $r ? mysqli_fetch_row($r) : null; return $x ? $x[0] : null; }
function e($v): string { global $mysqli; return mysqli_real_escape_string($mysqli, (string) $v); }

$svc = new \ITFlow\ITSM\ServiceCatalogService($mysqli);

$u_alex = (int) one("SELECT user_id FROM users WHERE user_email = 'alex.morgan@summitridge.example'");
$u_priya = (int) one("SELECT user_id FROM users WHERE user_email = 'priya.nair@summitridge.example'");
$u_marcus = (int) one("SELECT user_id FROM users WHERE user_email = 'marcus.lee@summitridge.example'");
// The role is defined in full by 80-admin-accounts.sql (which runs later); create it here, with the same
// name and description, if this seed runs first, so approval steps can name it.
q("INSERT INTO user_roles (role_name, role_description, role_is_admin)
   SELECT 'Help Desk Lead', 'Runs the service desk day to day: full ticket access, knowledge base and reports', 0
   WHERE NOT EXISTS (SELECT 1 FROM user_roles WHERE role_name = 'Help Desk Lead')");
$r_lead = (int) one("SELECT role_id FROM user_roles WHERE role_name = 'Help Desk Lead'");
$u_jordan = (int) one("SELECT user_id FROM users WHERE user_email = 'jordan.ellis@summitridge.example'");
if (!$u_alex || !$u_priya || !$r_lead) { fwrite(STDERR, "32-service-catalog: demo users/roles missing (run 00-core first)\n"); exit(1); }

// ---- 1. Tile groups ---------------------------------------------------------------------------------------------
$cats = [
    ['Devices and equipment', 'Computers, phones, scanners and anything that plugs in.', 'fa-laptop', 1],
    ['Software and access', 'Accounts, passwords, applications and shared folders.', 'fa-key', 2],
    ['Network and rooms', 'Wi-Fi, guest access and meeting-room equipment.', 'fa-wifi', 3],
];
foreach ($cats as [$name, $desc, $icon, $order]) {
    if (!one("SELECT category_id FROM service_catalog_categories WHERE name = '" . e($name) . "'")) {
        q("INSERT INTO service_catalog_categories (name, description, icon, sort_order, is_active) VALUES ('" . e($name) . "', '" . e($desc) . "', '" . e($icon) . "', $order, 1)");
    }
}
$cat_id = fn(string $n) => (int) one("SELECT category_id FROM service_catalog_categories WHERE name = '" . e($n) . "'");

// Existing demo items go into a group (only when they have none, so another chapter's choice is kept)
$existing = [
    'New laptop or desktop' => 'Devices and equipment', 'Report a lost or stolen device' => 'Devices and equipment', 'Report a Broken Scanner' => 'Devices and equipment',
    'Install or update software' => 'Software and access', 'Password reset or locked account' => 'Software and access',
    'New starter IT setup' => 'Software and access', 'Shared folder or mailbox access' => 'Software and access', 'Request a software license' => 'Software and access',
    'Guest Wi-Fi Voucher' => 'Network and rooms', 'Conference Room AV Help' => 'Network and rooms',
];
foreach ($existing as $item => $group) {
    q("UPDATE service_catalog_items SET catalog_category_id = " . $cat_id($group) . " WHERE name = '" . e($item) . "' AND catalog_category_id IS NULL");
}

// ---- 2. Two items with forms, risk and approval -------------------------------------------------------------------
function ensureItem(string $name, array $row): int
{
    $id = (int) one("SELECT catalog_item_id FROM service_catalog_items WHERE name = '" . e($name) . "'");
    if ($id) { return $id; }
    $cols = ['name' => $name] + $row;
    $set = [];
    foreach ($cols as $k => $v) { $set[] = "`$k` = " . (is_int($v) ? $v : "'" . e($v) . "'"); }
    q("INSERT INTO service_catalog_items SET " . implode(', ', $set));
    return (int) one("SELECT catalog_item_id FROM service_catalog_items WHERE name = '" . e($name) . "'");
}

$cat_laptops = (int) one("SELECT category_id FROM categories WHERE category_type = 'Ticket' AND category_name = 'Laptops and Desktops' LIMIT 1");
$cat_access = (int) one("SELECT category_id FROM categories WHERE category_type = 'Ticket' AND category_name = 'Access Requests' LIMIT 1");

$item_order = ensureItem('Order a laptop or workstation', [
    'description' => 'Standard laptops, CAD workstations and rugged tablets. Needs approval.', 'icon' => 'fa-laptop-code',
    'ticket_subject_template' => 'Equipment order', 'ticket_category_id' => $cat_laptops, 'default_priority' => 'Medium', 'is_active' => 1, 'sort_order' => 20,
    'requires_approval' => 1, 'risk_score' => 20, 'auto_approve_below' => 0, 'catalog_category_id' => $cat_id('Devices and equipment'),
    'reminder_after_hours' => 24, 'escalate_after_hours' => 72, 'expire_after_hours' => 0,
]);
$item_folder = ensureItem('Access to a restricted shared folder', [
    'description' => 'Finance, HR and engineering folders that need the owner\'s sign-off.', 'icon' => 'fa-folder-open',
    'ticket_subject_template' => 'Restricted folder access', 'ticket_category_id' => $cat_access, 'default_priority' => 'Low', 'is_active' => 1, 'sort_order' => 21,
    'requires_approval' => 1, 'risk_score' => 15, 'auto_approve_below' => 0, 'catalog_category_id' => $cat_id('Software and access'),
]);

if (!one("SELECT COUNT(*) FROM service_catalog_fields WHERE catalog_item_id = $item_order") || (int) one("SELECT COUNT(*) FROM service_catalog_fields WHERE catalog_item_id = $item_order") === 0) {
    $fields = [
        ['requested_for', 'Who is it for?', 'text', null, 1, 'Name of the employee or contractor', null],
        ['device_type', 'Device type', 'select', "Standard laptop\nCAD workstation\nRugged tablet", 1, null, null],
        ['cad_reason', 'Why does this need a CAD workstation?', 'textarea', null, 1, 'Software, model size, render times', json_encode(['field' => 'device_type', 'op' => 'equals', 'value' => 'CAD workstation'])],
        ['equipment', 'Equipment to order', 'table', "Item|text\nQuantity|number\nNeeded by|date", 1, null, null],
        ['needs_vpn', 'Needs remote access (VPN)', 'checkbox', null, 0, null, null],
        ['start_date', 'Start date', 'date', null, 0, null, null],
    ];
    foreach ($fields as $i => [$key, $label, $type, $opts, $req, $ph, $show]) {
        q("INSERT INTO service_catalog_fields (catalog_item_id, field_key, label, field_type, options, is_required, placeholder, sort_order, show_if) VALUES ($item_order, '" . e($key) . "', '" . e($label) . "', '$type', " . ($opts === null ? 'NULL' : "'" . e($opts) . "'") . ", $req, " . ($ph === null ? 'NULL' : "'" . e($ph) . "'") . ", " . ($i + 1) . ", " . ($show === null ? 'NULL' : "'" . e($show) . "'") . ")");
    }
}
if ((int) one("SELECT COUNT(*) FROM service_catalog_risk_rules WHERE catalog_item_id = $item_order") === 0) {
    $rules = [['device_type', 'equals', 'CAD workstation', 25], ['equipment', 'gte', '3', 15], ['needs_vpn', 'equals', 'Yes', 10]];
    foreach ($rules as $i => [$k, $op, $v, $pts]) {
        q("INSERT INTO service_catalog_risk_rules (catalog_item_id, field_key, op, value, points, sort_order) VALUES ($item_order, '$k', '$op', '" . e($v) . "', $pts, " . ($i + 1) . ")");
    }
}
if ((int) one("SELECT COUNT(*) FROM service_catalog_approval_steps WHERE catalog_item_id = $item_order") === 0) {
    // Stage 1: two people decide in parallel (same step_order). Stage 2: a role, only when the risk score is 34 or more.
    q("INSERT INTO service_catalog_approval_steps (catalog_item_id, step_order, approver_type, approver_id, mode, risk_min, risk_max) VALUES
        ($item_order, 1, 'user', $u_priya, 'any', 0, 100),
        ($item_order, 1, 'user', $u_alex, 'any', 0, 100),
        ($item_order, 2, 'role', $r_lead, 'any', 34, 100)");
}
if ((int) one("SELECT COUNT(*) FROM service_catalog_fields WHERE catalog_item_id = $item_folder") === 0) {
    $ff = [
        ['folder', 'Folder or share', 'text', null, 1, 'For example the Production quality share'],
        ['access_level', 'Access needed', 'select', "Read only\nRead and write", 1, null],
        ['reason', 'Business reason', 'textarea', null, 1, null],
    ];
    foreach ($ff as $i => [$key, $label, $type, $opts, $req, $ph]) {
        q("INSERT INTO service_catalog_fields (catalog_item_id, field_key, label, field_type, options, is_required, placeholder, sort_order) VALUES ($item_folder, '$key', '" . e($label) . "', '$type', " . ($opts === null ? 'NULL' : "'" . e($opts) . "'") . ", $req, " . ($ph === null ? 'NULL' : "'" . e($ph) . "'") . ", " . ($i + 1) . ")");
    }
}
if ((int) one("SELECT COUNT(*) FROM service_catalog_risk_rules WHERE catalog_item_id = $item_folder") === 0) {
    q("INSERT INTO service_catalog_risk_rules (catalog_item_id, field_key, op, value, points, sort_order) VALUES ($item_folder, 'access_level', 'equals', 'Read and write', 20, 1)");
}
if ((int) one("SELECT COUNT(*) FROM service_catalog_approval_steps WHERE catalog_item_id = $item_folder") === 0) {
    q("INSERT INTO service_catalog_approval_steps (catalog_item_id, step_order, approver_type, approver_id, mode, risk_min, risk_max) VALUES ($item_folder, 1, 'requester_manager', NULL, 'any', 0, 100)");
}

// ---- 3. Requests -----------------------------------------------------------------------------------------------
function contactId(string $email): int { return (int) one("SELECT contact_id FROM contacts WHERE contact_email = '" . e($email) . "'"); }
function clientOf(int $contact): int { return (int) one("SELECT contact_client_id FROM contacts WHERE contact_id = $contact"); }

/** Raise a request once (looked up by item + the "requested for"/"folder" answer); returns request id or 0 when it already existed. */
function raise($svc, int $item, string $marker, array $answers, string $email, string $subject, string $note, int $hoursAgo): int
{
    if (one("SELECT request_id FROM service_catalog_requests WHERE catalog_item_id = $item AND field_values LIKE '%" . e($marker) . "%' LIMIT 1")) {
        return 0;
    }
    $c = contactId($email);
    $res = $svc->createRequest($item, $answers, clientOf($c), $c, 0, 'Portal', $note);
    if (!$res['ok']) { fwrite(STDERR, "32-service-catalog: request for $marker failed: " . ($res['error'] ?? '?') . "\n"); return 0; }
    $t = (int) $res['ticket_id'];
    q("UPDATE tickets SET ticket_subject = '" . e($subject) . "', ticket_created_at = NOW() - INTERVAL $hoursAgo HOUR, ticket_updated_at = NOW() - INTERVAL $hoursAgo HOUR WHERE ticket_id = $t");
    q("UPDATE service_catalog_requests SET created_at = NOW() - INTERVAL $hoursAgo HOUR WHERE request_id = " . (int) $res['request_id']);
    q("UPDATE service_catalog_request_approvals SET created_at = NOW() - INTERVAL $hoursAgo HOUR WHERE request_id = " . (int) $res['request_id']);
    return (int) $res['request_id'];
}
function rows(array $list): array { return ['rows' => $list]; }

// a) pending at stage 1 (CAD workstation, VPN: risk 20 + 25 + 10 = 55, Medium)
$ra = raise($svc, $item_order, 'Maya Singh (CAD)', [
    'requested_for' => 'Maya Singh (CAD)', 'device_type' => 'CAD workstation', 'cad_reason' => 'Assemblies over 4,000 parts take more than 20 minutes to rebuild on her current machine.',
    'equipment' => [['Dell Precision 5680 workstation', 1, date('Y-m-d', strtotime('+14 days'))], ['27-inch monitor', 2, date('Y-m-d', strtotime('+14 days'))]],
    'needs_vpn' => '1', 'start_date' => date('Y-m-d', strtotime('+14 days')),
], 'yuki.tanaka@summitridge.example', 'Equipment order: CAD workstation for Maya Singh', 'Asked by Yuki Tanaka for Maya Singh.', 20);

// b) low risk (20): stage 2 does not apply, so Priya and Alex approving ends it
$rb = raise($svc, $item_order, 'Riley Quinn (laptop)', [
    'requested_for' => 'Riley Quinn (laptop)', 'device_type' => 'Standard laptop',
    'equipment' => [['14-inch business laptop', 1, date('Y-m-d', strtotime('+5 days'))]], 'start_date' => date('Y-m-d', strtotime('+5 days')),
], 'carlos.mendoza@summitridge.example', 'Equipment order: laptop for Riley Quinn', 'Asked by Carlos Mendoza for Riley Quinn.', 76);
if ($rb) { $svc->decide($rb, $u_priya, null, true, 'Standard model, within budget.'); $svc->decide($rb, $u_alex, null, true, ''); }

// c) three rugged tablets: risk 20 + 15 = 35, stage 1 approved, now waiting for the Help Desk Lead (stage 2)
$rc = raise($svc, $item_order, 'Plant 2 inspection line', [
    'requested_for' => 'Plant 2 inspection line', 'device_type' => 'Rugged tablet',
    'equipment' => [['Rugged 10-inch tablet', 1, date('Y-m-d', strtotime('+21 days'))], ['Tablet charging dock', 1, date('Y-m-d', strtotime('+21 days'))], ['Protective case', 1, date('Y-m-d', strtotime('+21 days'))]],
], 'carlos.mendoza@summitridge.example', 'Equipment order: tablets for the Plant 2 inspection line', 'Asked by Carlos Mendoza for the Plant 2 inspection line.', 52);
if ($rc) { $svc->decide($rc, $u_priya, null, true, 'Matches the quality team\'s plan.'); $svc->decide($rc, $u_alex, null, true, ''); }

// d) restricted folder: waiting for the requester's manager (a portal approver)
raise($svc, $item_folder, 'Production quality share', [
    'folder' => 'Production quality share', 'access_level' => 'Read and write', 'reason' => 'Covering the quality records while the quality lead is on leave in December.',
], 'aisha.rahman@summitridge.example', 'Restricted folder access: Production quality share', 'Asked by Aisha Rahman.', 9);

// e) rejected with a reason
$re = raise($svc, $item_order, 'Owen Baker (gaming laptop)', [
    'requested_for' => 'Owen Baker (gaming laptop)', 'device_type' => 'Standard laptop',
    'equipment' => [['17-inch gaming laptop', 1, date('Y-m-d', strtotime('+7 days'))]],
], 'nina.rossi@summitridge.example', 'Equipment order: laptop for Owen Baker', 'Asked by Nina Rossi for Owen Baker.', 100);
if ($re) { $svc->decide($re, $u_priya, null, false, 'This model is outside the standard list. Please order the 14-inch business laptop.'); }

// ---- 4. Out of office: Priya hands approvals to Marcus next week -----------------------------------------------
if ($u_marcus && (int) one("SELECT COUNT(*) FROM service_catalog_delegations WHERE user_id = $u_priya") === 0) {
    $res = $svc->addDelegation($u_priya, $u_marcus, date('Y-m-d', strtotime('+7 days')), date('Y-m-d', strtotime('+14 days')), 'Annual leave');
    if (!$res['ok']) { fwrite(STDERR, '32-service-catalog: delegation: ' . $res['error'] . "\n"); }
}

echo "32-service-catalog: done (items $item_order, $item_folder)\n";
