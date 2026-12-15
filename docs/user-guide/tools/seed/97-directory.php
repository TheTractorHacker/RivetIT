<?php
/*
 * Demo data for the "Directory, Entra, Intune and Odoo" guide page (Summit Ridge Manufacturing).
 * Example data, not a live connection: the tenant is the all-zero GUID, the Odoo host is a made-up .example
 * name and every secret is a placeholder written through the app's own encryptSetting().
 *
 *   RIVETIT_APP_DIR=/tmp/rivetit-user-guide-demo php docs/user-guide/tools/seed/97-directory.php
 *
 * Fills the Microsoft connection row (so the Entra / Intune status page and the Directory Sync tab have something
 * to show), sync-log rows for directory, groups, licenses, and one Odoo connection with a run log and employee /
 * department links. Re-running replaces the rows this file writes. Looks the Odoo row up first: if another seed
 * already created one, it is reused.
 */
$app = getenv('RIVETIT_APP_DIR') ?: '/tmp/rivetit-user-guide-demo';
chdir($app . '/scripts');
require_once $app . '/config.php';
require_once $app . '/functions.php';
mysqli_report(MYSQLI_REPORT_OFF);
require_once $app . '/includes/inc_set_timezone.php';

function q(string $sql) { global $mysqli; $r = mysqli_query($mysqli, $sql); if ($r === false) { fwrite(STDERR, mysqli_error($mysqli) . "\n$sql\n"); exit(1); } return $r; }
function one(string $sql) { $r = mysqli_fetch_row(q($sql)); return $r ? $r[0] : null; }
function s(string $v): string { global $mysqli; return "'" . mysqli_real_escape_string($mysqli, $v) . "'"; }

// ---- Microsoft ---------------------------------------------------------------------------------------
$ms = (int) one("SELECT microsoft_integration_id FROM microsoft_integrations ORDER BY microsoft_integration_id DESC LIMIT 1");
if (!$ms) { q("INSERT INTO microsoft_integrations (enabled) VALUES (0)"); $ms = mysqli_insert_id($mysqli); }
q("UPDATE microsoft_integrations SET tenant_id = '00000000-0000-0000-0000-000000000000', client_id = '11111111-1111-1111-1111-111111111111',
    client_secret_enc = " . s(encryptSetting('demo-entra-secret-not-real')) . ", sync_scope = 'read_only', enabled = 1, intune_sync_enabled = 1,
    directory_sync_enabled = 1, last_test_at = NOW() - INTERVAL 2 DAY, last_test_success = 1, last_test_error = NULL,
    last_sync_at = NOW() - INTERVAL 25 MINUTE, last_directory_sync_at = NOW() - INTERVAL 3 HOUR, directory_cron_enabled = 1, directory_cron_interval_min = 360,
    directory_delta_enabled = 1, secret_expires_at = NOW() + INTERVAL 24 DAY, secret_expiry_source = 'manual', secret_expiry_checked_at = NOW(),
    groups_sync_enabled = 1, licenses_sync_enabled = 1, intune_details_enabled = 0, extras_interval_min = 1440 WHERE microsoft_integration_id = $ms");

q("DELETE FROM microsoft_directory_sync_log WHERE microsoft_integration_id = $ms");
$dir = [
    ['failed', 0, 0, 0, 0, 0, 0, 0, 0, '15 HOUR', 0, 'delta', 0, 0, 'The directory read was throttled by Microsoft. It will retry on the next scheduled run.', 'throttled'],
    ['success', 0, 0, 7, 0, 0, 3, 18, 0, '9 HOUR', 0, 'full', 21, 0, null, null],
    ['success', 0, 0, 7, 0, 1, 2, 18, 0, '3 HOUR', 0, 'delta', 3, 0, null, null],
    ['success', 0, 0, 7, 0, 0, 1, 20, 0, '40 MINUTE', 1, 'delta', 21, 0, null, null],
];
foreach ($dir as [$st, $dc, $du, $dm, $ds, $ec, $eu, $em, $es, $ago, $dry, $mode, $seen, $removed, $err, $code]) {
    q("INSERT INTO microsoft_directory_sync_log (microsoft_integration_id, started_at, finished_at, status, departments_created, departments_updated, departments_matched, departments_skipped,
        employees_created, employees_updated, employees_matched, employees_skipped, errors, error_code, sync_mode, dry_run, users_seen, users_removed)
       VALUES ($ms, NOW() - INTERVAL $ago, NOW() - INTERVAL $ago + INTERVAL 14 SECOND, '$st', $dc, $du, $dm, $ds, $ec, $eu, $em, $es, " . ($err ? s($err) : 'NULL') . ', ' . ($code ? s($code) : 'NULL') . ", '$mode', $dry, $seen, $removed)");
}
q("DELETE FROM entra_sync_log WHERE microsoft_integration_id = $ms");
foreach ([['groups', 14, 14, 0], ['licenses', 6, 6, 0]] as [$kind, $seen, $upd, $rem]) {
    q("INSERT INTO entra_sync_log (microsoft_integration_id, kind, started_at, finished_at, status, items_seen, items_created, items_updated, items_removed, items_skipped)
       VALUES ($ms, '$kind', NOW() - INTERVAL 5 HOUR, NOW() - INTERVAL 5 HOUR + INTERVAL 6 SECOND, 'success', $seen, 0, $upd, $rem, 0)");
}

// ---- Odoo --------------------------------------------------------------------------------------------
$od = (int) one("SELECT odoo_integration_id FROM odoo_integrations ORDER BY odoo_integration_id DESC LIMIT 1");
if (!$od) { q("INSERT INTO odoo_integrations (enabled) VALUES (0)"); $od = mysqli_insert_id($mysqli); }
q("UPDATE odoo_integrations SET base_url = 'https://odoo.summitridge.example', database_name = 'summitridge', username = 'rivetit-sync@summitridge.example',
    api_key_enc = " . s(encryptSetting('demo-odoo-key-not-real')) . ", api_protocol = 'jsonrpc', enabled = 1, last_test_at = NOW() - INTERVAL 1 DAY, last_test_success = 1,
    last_test_error = NULL, last_sync_at = NOW() - INTERVAL 8 HOUR WHERE odoo_integration_id = $od");
q("DELETE FROM odoo_sync_log WHERE odoo_integration_id = $od");
foreach ([['success', 0, 0, 7, 0, 0, 2, 17, 4, '8 HOUR'], ['success', 0, 0, 7, 0, 0, 0, 19, 2, '32 HOUR'], ['failed', 0, 0, 0, 0, 0, 0, 0, 0, '56 HOUR']] as [$st, $dc, $du, $dm, $ds, $ec, $eu, $em, $es, $ago]) {
    $err = $st === 'failed' ? s('Odoo did not answer within 30 seconds (example failure).') : 'NULL';
    q("INSERT INTO odoo_sync_log (odoo_integration_id, started_at, finished_at, status, departments_created, departments_updated, departments_matched, departments_skipped,
        employees_created, employees_updated, employees_matched, employees_skipped, errors) VALUES ($od, NOW() - INTERVAL $ago, NOW() - INTERVAL $ago + INTERVAL 20 SECOND, '$st', $dc, $du, $dm, $ds, $ec, $eu, $em, $es, $err)");
}
$n = 100;
foreach (['Executive Office', 'Finance & Accounting', 'Human Resources', 'Sales & Marketing', 'Production', 'Warehouse & Logistics', 'Engineering', 'Facilities & Maintenance'] as $i => $name) {
    $cid = (int) one("SELECT client_id FROM clients WHERE client_name = " . s($name) . " LIMIT 1");
    if ($cid) { q("INSERT IGNORE INTO client_odoo_links (client_id, odoo_integration_id, odoo_department_id) VALUES ($cid, $od, " . (10 + $i) . ')'); }
}
$res = q("SELECT contact_id FROM contacts WHERE contact_archived_at IS NULL ORDER BY contact_id LIMIT 18");
while ($r = mysqli_fetch_row($res)) { q("INSERT IGNORE INTO contact_odoo_links (contact_id, odoo_integration_id, odoo_employee_id) VALUES ({$r[0]}, $od, " . (200 + $n++) . ')'); }
echo "97-directory: microsoft #$ms, odoo #$od\n";
