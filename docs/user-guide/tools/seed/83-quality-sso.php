<?php
/*
 * Demo data for the "Quality module and single sign-on provider" guide page (Administration > Quality and
 * Administration > Single sign-on provider).
 *
 * EXAMPLE DATA, NOT A LIVE CONNECTION: the QMS address is the reserved example.com, nothing here can reach a real
 * system, the signing secrets are random and discarded, and the sync history is typed in.
 * PHP because secrets are sealed with the app's own encryptSetting() and the signing key is made by the app's KeyStore.
 *
 * Re-runnable: the registered system is found by name; history rows are added only when their tables are empty.
 */
if (php_sapi_name() !== 'cli') { exit("Run this script from the command line.\n"); }
$app = getenv('RIVETIT_APP_DIR') ?: '/tmp/rivetit-user-guide-demo';
if (!is_file($app . '/config.php') || !is_dir($app . '/scripts')) {
    fwrite(STDERR, "83-quality-sso.php: no RivetIT app at '$app'. Set RIVETIT_APP_DIR.\n");
    exit(1);
}
chdir($app . '/scripts');
require_once '../config.php';
require_once '../functions.php';
require_once '../vendor/autoload.php';
$mysqli->set_charset('utf8mb4');
// The app keeps company-local time (America/Chicago in the demo); a CLI session would otherwise write UTC.
date_default_timezone_set('America/Chicago');
$mysqli->query("SET time_zone = '" . date('P') . "'");
use ITFlow\Quality\QualityConfig;
use ITFlow\Oidc\OidcConfig;

if (!QualityConfig::ready($mysqli)) { fwrite(STDERR, "83-quality-sso.php: database not updated for Quality; skipped.\n"); exit(0); }
$alex = (int) ($mysqli->query("SELECT user_id FROM users WHERE user_email = 'alex.morgan@summitridge.example'")->fetch_row()[0] ?? 0);

// ---- The registered quality system (an API key with the sso capability) ---------------------------------------
$name = 'Quality system (Datum, example)';
$row = $mysqli->query("SELECT client_id FROM integration_clients WHERE client_name = '" . $mysqli->real_escape_string($name) . "'")->fetch_row();
if (!$row) {
    $uid = 'ic_' . bin2hex(random_bytes(10));
    $st = $mysqli->prepare("INSERT INTO integration_clients (client_uid, client_name, client_description, client_scopes, client_all_departments, client_status, client_created_by_user_id, client_created_at)
                            VALUES (?, ?, 'Example registration for the guide', 'sso quality:events', 1, 'active', ?, NOW() - INTERVAL 30 DAY)");
    $st->bind_param('ssi', $uid, $name, $alex);
    $st->execute();
    $cid = (int) $st->insert_id;
    $st->close();
    $hash = password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT);   // random, discarded: this key can never be used
    $mysqli->query("INSERT INTO integration_client_secrets (secret_client_id, secret_hash, secret_status, secret_created_at) VALUES ($cid, '" . $mysqli->real_escape_string($hash) . "', 'active', NOW() - INTERVAL 30 DAY)");
} else {
    $cid = (int) $row[0];
}
OidcConfig::saveClient($mysqli, $cid, "https://quality.example.com/auth/oidc/callback", "https://quality.example.com/auth/oidc/login", false);
OidcConfig::saveSettings($mysqli, true, 480, 300, 300, $alex, true);
try { \ITFlow\Oidc\KeyStore::status($mysqli)['active_kid'] ?? \ITFlow\Oidc\KeyStore::rotate($mysqli, $alex); } catch (\Throwable $e) { fwrite(STDERR, "signing key: " . $e->getMessage() . "\n"); }

if ((int) $mysqli->query("SELECT COUNT(*) FROM oidc_events")->fetch_row()[0] === 0) {
    $ev = [
        ['code_issued', 'ok', 'issued', 1, 'Frank Delgado', 25, 55], ['token_issued', 'ok', 'issued', 1, 'Frank Delgado', 25, 55],
        ['code_issued', 'ok', 'issued', 1, 'Raj Patel', 30, 61], ['token_issued', 'ok', 'issued', 1, 'Raj Patel', 30, 61],
        ['authorize', 'refused', 'department_not_enabled', 1, 'Grace Okafor', 20, 190], ['admin', 'ok', 'enabled', 0, '', 0, 2000],
    ];
    foreach ($ev as [$type, $res, $reason, $useClient, $who, $contactIdx, $agoMin]) {
        $contact = $who === '' ? 0 : (int) ($mysqli->query("SELECT contact_id FROM contacts WHERE contact_name = '" . $mysqli->real_escape_string($who) . "' LIMIT 1")->fetch_row()[0] ?? 0);
        $c = $useClient ? $cid : 0;
        $mysqli->query("INSERT INTO oidc_events (oev_at, oev_type, oev_result, oev_reason, oev_client_id, oev_contact_id, oev_ip, oev_detail)
                        VALUES (NOW() - INTERVAL $agoMin MINUTE, '$type', '$res', '$reason', $c, $contact, '192.168.10.64', '')");
    }
}

// ---- Quality settings ------------------------------------------------------------------------------------------
$vals = ['qs_qms_url' => 'https://quality.example.com', 'qs_client_id' => 'rivetit-example-client',
    'qs_all_departments' => 0, 'qs_events_enabled' => 1, 'qs_inbound_enabled' => 1,
    'qs_last_test_at' => date('Y-m-d H:i:s', time() - 7200), 'qs_last_test_ok' => 1, 'qs_last_test_ms' => 184,
    'qs_last_test_message' => 'Example data, not a live connection', 'qs_last_ok_at' => date('Y-m-d H:i:s', time() - 300)];
$cur = QualityConfig::load($mysqli);
if ((string) $cur['qs_client_secret_enc'] === '') { $vals['qs_client_secret_enc'] = QualityConfig::sealSecret(bin2hex(random_bytes(16))); }
if ((string) $cur['qs_outbound_secret_enc'] === '') { $vals['qs_outbound_secret_enc'] = QualityConfig::sealSecret(QualityConfig::newSigningSecret()); }
if ((string) $cur['qs_inbound_secret_enc'] === '') { $vals['qs_inbound_secret_enc'] = QualityConfig::sealSecret(QualityConfig::newSigningSecret()); }
QualityConfig::set($mysqli, $vals, $alex);
QualityConfig::setModule($mysqli, true);
QualityConfig::setFeatures($mysqli, array_keys(QualityConfig::FEATURES));
$depts = [];
$r = $mysqli->query("SELECT client_id FROM clients WHERE client_name IN ('Production','Warehouse & Logistics','Human Resources','Finance & Accounting')");
while ($r && ($d = $r->fetch_row())) { $depts[] = (int) $d[0]; }
QualityConfig::setDepartments($mysqli, $depts, $alex);

// ---- Sync history (typed in) ----------------------------------------------------------------------------------
$mysqli->query("DELETE FROM quality_sync_state");
foreach (['health' => 0, 'assignments' => 142, 'completions' => 96, 'employees' => 21, 'departments' => 7] as $stream => $total) {
    $mysqli->query("INSERT INTO quality_sync_state (qss_stream, qss_cursor, qss_last_run_at, qss_last_ok_at, qss_events_total) VALUES ('$stream', " . ($stream === 'health' ? 'NULL' : "'c-" . $total . "'") . ", NOW() - INTERVAL 4 MINUTE, NOW() - INTERVAL 4 MINUTE, $total)");
}
if ((int) $mysqli->query("SELECT COUNT(*) FROM quality_outbox")->fetch_row()[0] === 0) {
    $rows = [['assignment.created', 'assignment', '1041', 'delivered', 1, NULL, 90], ['completion.recorded', 'completion', '24', 'delivered', 1, NULL, 60],
        ['employee.updated', 'employee', '12', 'delivered', 1, NULL, 45], ['completion.recorded', 'completion', '25', 'dead', 8, 'QMS answered 503 (example)', 30]];
    foreach ($rows as [$type, $rt, $rid, $status, $tries, $err, $ago]) {
        $uuid = sprintf('%08x-%04x-4%03x-8%03x-%012x', random_int(0, 0xffffffff), random_int(0, 0xffff), random_int(0, 0xfff), random_int(0, 0xfff), random_int(0, 0xffffffffffff));
        $e = $err === NULL ? 'NULL' : "'" . $mysqli->real_escape_string($err) . "'";
        $mysqli->query("INSERT INTO quality_outbox (qo_event_id, qo_type, qo_resource_type, qo_resource_id, qo_revision, qo_payload, qo_status, qo_attempts, qo_next_attempt_at, qo_last_error, qo_created_at, qo_delivered_at)
                        VALUES ('$uuid', '$type', '$rt', '$rid', 1, '{}', '$status', $tries, NOW(), $e, NOW() - INTERVAL $ago MINUTE, " . ($status === 'delivered' ? "NOW() - INTERVAL $ago MINUTE" : 'NULL') . ")");
    }
}
if ((int) $mysqli->query("SELECT COUNT(*) FROM quality_inbound_events")->fetch_row()[0] === 0) {
    $mysqli->query("INSERT INTO quality_inbound_events (qi_source, qi_event_id, qi_type, qi_payload_hash, qi_status, qi_received_at, qi_processed_at) VALUES
        ('qms', 'evt-example-0001', 'training.requested', '" . str_repeat('a', 64) . "', 'processed', NOW() - INTERVAL 3 HOUR, NOW() - INTERVAL 3 HOUR),
        ('qms', 'evt-example-0002', 'document.published', '" . str_repeat('b', 64) . "', 'ignored', NOW() - INTERVAL 2 HOUR, NOW() - INTERVAL 2 HOUR)");
}
if ((int) $mysqli->query("SELECT COUNT(*) FROM quality_error_log")->fetch_row()[0] === 0) {
    $mysqli->query("INSERT INTO quality_error_log (qel_at, qel_area, qel_code, qel_message, qel_correlation_id, qel_http_status) VALUES
        (NOW() - INTERVAL 30 MINUTE, 'outbox', 'qms_unavailable', 'The QMS answered 503; the event will be retried (example).', 'corr-example-0001', 503)");
}
echo "83-quality-sso.php: done\n";
