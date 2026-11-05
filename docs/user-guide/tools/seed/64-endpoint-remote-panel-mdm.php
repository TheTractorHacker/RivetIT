<?php
/*
 * Demo data for "Remote access (MeshCentral and RivetPanel)" and the ManageEngine MDM part of "Intune, MDM, UniFi, backups and
 * third-party RMM". EXAMPLE DATA, NOT A LIVE CONNECTION: no MeshCentral server, RivetPanel helper or MDM server exists here.
 * Needs 61 (devices). Idempotent.
 *   - MeshCentral settings (an https .example address, a made-up login-token key, a made-up device group id), four devices
 *     mapped to Mesh node ids, a few past remote-session rows for the audit list;
 *   - RivetPanel switched on, a pending token and one enrolled panel device for Production;
 *   - ManageEngine MDM (on-premises edition) switched on with made-up credentials, devices linked to the tablets and phones
 *     of the demo (looked up by name; skipped when absent) and two devices that matched no asset.
 */

$app = getenv('RIVETIT_APP_DIR') ?: '/tmp/rivetit-user-guide-demo';
chdir($app . '/scripts');
require_once $app . '/config.php';
require_once $app . '/functions.php';
mysqli_report(MYSQLI_REPORT_OFF);
require_once $app . '/includes/inc_set_timezone.php';
require_once $app . '/includes/rmm_bootstrap.php';
require_once $app . '/includes/panel_bootstrap.php';

function one(string $sql): ?array
{
    global $mysqli;
    $r = mysqli_query($mysqli, $sql);
    $row = $r ? mysqli_fetch_assoc($r) : null;
    return $row ?: null;
}
function q(string $sql)
{
    global $mysqli;
    $r = mysqli_query($mysqli, $sql);
    if ($r === false) {
        fwrite(STDERR, 'SQL error: ' . mysqli_error($mysqli) . "\n" . substr($sql, 0, 300) . "\n");
    }
    return $r;
}
function e($v): string
{
    global $mysqli;
    return mysqli_real_escape_string($mysqli, (string) $v);
}
function s($v): string
{
    return $v === null ? 'NULL' : "'" . e($v) . "'";
}

$uid = (int) (one("SELECT user_id u FROM users WHERE user_email = 'alex.morgan@summitridge.example'")['u'] ?? 0);
$uid2 = (int) (one("SELECT user_id u FROM users WHERE user_email = 'priya.nair@summitridge.example'")['u'] ?? 0);
if ($uid === 0 || !one("SELECT device_id FROM endpoint_agent_devices LIMIT 1")) {
    fwrite(STDERR, "64: run 61 first\n");
    exit(1);
}
$rmm = rivetRmmModule($mysqli);
$who = rivetRmmPrincipal($uid, 'Alex Morgan');
$dev = static fn (string $h): ?array => one("SELECT * FROM endpoint_agent_devices WHERE hostname = '" . e($h) . "'");

// ------------------------------------------------------------------ MeshCentral
$meshKey = hash('sha256', 'summit-ridge-demo-mesh-login-token-key-not-real');                       // 64 hex characters, made up
$meshGroup = substr(strtr(base64_encode(hash('sha384', 'summit-ridge-demo-mesh-group', true)), '+/', '@$'), 0, 64);   // 64 characters of letters, digits, @ and $
$r = $rmm->admin()->saveMesh($who, ['mesh_enabled' => 1, 'mesh_url' => 'https://mesh.summitridge.example', 'mesh_domain' => '', 'mesh_account_template' => 'rivetit-{user_id}',
    'mesh_policy' => 'unattended', 'mesh_token_ttl_s' => 300, 'mesh_login_key' => $meshKey, 'mesh_group_id' => $meshGroup]);
echo '64: mesh settings: ' . ($r->ok ? 'ok' : 'NOT OK ' . $r->message) . "\n";
foreach (['LT-ENG-31', 'LT-EXEC-35', 'SRV-DC-01', 'WS-PROD-36'] as $h) {
    $d = $dev($h);
    if ($d && !one("SELECT 1 FROM endpoint_agent_mesh_nodes WHERE device_id = " . (int) $d['device_id'])) {
        $node = 'node//' . substr(strtr(base64_encode(hash('sha384', 'node-' . $h, true)), '+/', '@$'), 0, 64);
        $x = $rmm->technician()->setMeshNode($who, (int) $d['device_id'], $node);
        echo "64: mesh node $h: " . ($x->ok ? 'ok' : 'NOT OK ' . $x->message) . "\n";
    }
}
// past remote sessions (what Remote sessions / the audit list shows)
$i = 0;
foreach ([['LT-ENG-31', $uid2, 'desktop', 190], ['SRV-DC-01', $uid, 'desktop', 1500], ['LT-EXEC-35', $uid2, 'desktop', 3100]] as [$h, $by, $view, $min]) {
    $i++;
    $d = $dev($h);
    if ($d && !one("SELECT id FROM rmm_remote_sessions WHERE user_agent LIKE 'demo-agent-session-$i %'")) {
        q("INSERT INTO rmm_remote_sessions SET asset_id = " . (int) $d['asset_id'] . ", client_id = " . (int) $d['client_id'] . ", user_id = $by, connection_type = 'meshcentral',
            connection_url = " . s('meshcentral:session:demo' . $i) . ", source_ip = '10.0.20.5', user_agent = " . s("demo-agent-session-$i Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/130.0") . ",
            created_at = NOW() - INTERVAL $min MINUTE");
    }
}

// ------------------------------------------------------------------ RivetPanel
\ITFlow\Platform\PlatformSettings::set($mysqli, 'panel_enabled', '1');
$cidProd = (int) (one("SELECT client_id c FROM clients WHERE client_name = 'Production'")['c'] ?? 0);
if ($cidProd && !one("SELECT token_id FROM endpoint_agent_enrollment_tokens WHERE kind = 'panel' LIMIT 1")) {
    $panel = rivetPanelModule($mysqli);
    $t = $panel->enrollment()->createToken($cidProd, null, 72, 'Plant 1 reception PCs', $uid, 10);
    $t2 = $panel->enrollment()->createToken($cidProd, null, 24, 'Shift supervisor PC', $uid, 1);
    try {
        $panel->enrollment()->enroll(['enrollment_token' => $t2['token'], 'device' => ['install_id' => '5b0f7a64-2d3e-4c11-9a6e-3f7d2c1b9a01', 'hostname' => 'WS-PROD-36', 'os' => 'windows', 'os_version' => 'Windows 10 Enterprise LTSC 2021',
            'arch' => 'amd64', 'agent_version' => '1.0.3']], '10.20.1.36');
        echo "64: panel device enrolled\n";
    } catch (\Throwable $ex) {
        fwrite(STDERR, '64: panel enroll: ' . $ex->getMessage() . "\n");
    }
}

// ------------------------------------------------------------------ ManageEngine MDM (on-premises edition)
if (!one("SELECT id FROM manageengine_mdm_integrations LIMIT 1")) {
    q("INSERT INTO manageengine_mdm_integrations SET enabled = 1, edition = 'onprem', server_url = 'https://mdm.summitridge.example:8383', api_key_enc = " . s(encryptSetting('demo-mdm-api-key-not-real')) . ",
        tls_verify = 1, msp_mode = 0, default_client_id = 0, auto_create_assets = 0, stale_retire_enabled = 0, stale_retire_days = 30, sync_interval_minutes = 60, enrich_details = 1, stale_days = 7,
        last_test_at = NOW() - INTERVAL 3 HOUR, last_test_success = 1, last_test_devices = 6, last_sync_at = NOW() - INTERVAL 50 MINUTE");
}
$mdm = one("SELECT id FROM manageengine_mdm_integrations ORDER BY id LIMIT 1");
$mid = (int) ($mdm['id'] ?? 0);
if ($mid && !one("SELECT id FROM asset_mdm_links WHERE integration_id = $mid LIMIT 1")) {
    // asset name, platform, OS, model, enrolment, supervised, passcode ok, user, hours since contact
    foreach ([['PH-EXEC-01', 'iOS', 'iOS 17.6.1', 'iPhone 15', 'enrolled', 1, 1, 'Helen Brandt', 'helen.brandt@summitridge.example', 2],
              ['TAB-RCV-01', 'iPadOS', 'iPadOS 17.6.1', 'iPad (10th generation)', 'enrolled', 1, 1, 'Warehouse receiving', 'receiving@summitridge.example', 1],
              ['TAB-WHSE-01', 'iPadOS', 'iPadOS 17.5.1', 'iPad (9th generation)', 'enrolled', 1, 0, 'Warehouse picking', 'picking@summitridge.example', 30],
              ['TAB-PROD-03', 'Android', 'Android 13', 'Zebra ET40', 'enrolled', 0, 1, 'Plant 1 line 3', 'line3@summitridge.example', 5 * 24]] as $n => [$name, $plat, $os, $model, $enr, $sup, $pass, $user, $mail, $hours]) {
        $a = one("SELECT asset_id FROM assets WHERE asset_name = " . s($name) . " AND asset_archived_at IS NULL LIMIT 1");
        if (!$a) {
            continue;
        }
        q("INSERT INTO asset_mdm_links SET asset_id = " . (int) $a['asset_id'] . ", integration_id = $mid, mdm_device_id = " . s('20000000' . ($n + 1) . '0') . ", match_method = 'serial', device_name = " . s($name) . ",
            platform = " . s($plat) . ", os_version = " . s($os) . ", model = " . s($model) . ", serial_number = " . s('SRDEMO-MDM-' . ($n + 1)) . ", enrollment_status = " . s($enr) . ",
            is_supervised = $sup, passcode_compliant = $pass, is_lost_mode = 0, is_rooted = 0, owned_by = 'corporate', user_name = " . s($user) . ", user_email = " . s($mail) . ",
            group_names = 'Summit Ridge devices', battery_level = " . (88 - $n * 17) . ", storage_total = 137438953472, storage_available = " . (60000000000 - $n * 9000000000) . ",
            registered_at = NOW() - INTERVAL 120 DAY, last_contact_at = NOW() - INTERVAL $hours HOUR, last_sync = NOW() - INTERVAL 50 MINUTE");
    }
}
if ($mid && !one("SELECT id FROM mdm_unmatched_devices WHERE integration_id = $mid LIMIT 1")) {
    foreach ([['iPad Air (visitor)', 'iPadOS', 'iPadOS 17.6.1', 'iPad Air (5th generation)', 'no_match', 'SRDEMO-MDM-91'], ['Pixel 8 (shared)', 'Android', 'Android 14', 'Pixel 8', 'no_match', 'SRDEMO-MDM-92']] as $n => [$name, $plat, $os, $model, $why, $serial]) {
        q("INSERT INTO mdm_unmatched_devices SET integration_id = $mid, mdm_device_id = " . s('30000000' . ($n + 1) . '0') . ", reason = " . s($why) . ", device_name = " . s($name) . ", platform = " . s($plat) . ",
            os_version = " . s($os) . ", model = " . s($model) . ", serial_number = " . s($serial) . ", enrollment_status = 'enrolled', owned_by = 'corporate', last_contact_at = NOW() - INTERVAL 3 HOUR, last_seen_at = NOW() - INTERVAL 50 MINUTE");
    }
}
if ($mid && !one("SELECT id FROM mdm_sync_log WHERE integration_id = $mid LIMIT 1")) {
    foreach ([[50, 6, 4, 4, 0, 2], [110, 6, 4, 4, 0, 2]] as [$min, $tot, $upd, $mat, $cr, $un]) {
        q("INSERT INTO mdm_sync_log SET integration_id = $mid, started_at = NOW() - INTERVAL $min MINUTE, finished_at = NOW() - INTERVAL " . ($min - 1) . " MINUTE, status = 'success', devices_total = $tot,
            devices_updated = $upd, devices_matched = $mat, devices_created = $cr, devices_unmatched = $un, devices_skipped = 0, triggered_by = 0");
    }
}

$rmm->cache()->invalidate('fleet', true);
echo "64-endpoint-remote-panel-mdm: done\n";
