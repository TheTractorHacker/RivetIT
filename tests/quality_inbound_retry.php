<?php
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/* IT-DS-68: a failed (or abandoned) inbound QMS event is processed again on retry, not acknowledged as a duplicate. Scratch DB only; no QMS call. */
if (getenv('RIVETIT_TEST_DB') !== '1') exit(2);
if (!preg_match('/scratch|test/i', (string) getenv('RIVETIT_TEST_DB_NAME'))) exit(2);
require __DIR__ . '/../vendor/autoload.php';
function encryptSetting(string $p): string { return $p === '' ? '' : 'ENC2:' . strrev($p); }
function decryptSetting(string $c): string { return str_starts_with($c, 'ENC2:') ? strrev(substr($c, 5)) : $c; }
mysqli_report(MYSQLI_REPORT_OFF);
$db = new mysqli('localhost', getenv('RIVETIT_TEST_DB_USER'), getenv('RIVETIT_TEST_DB_PASS'), getenv('RIVETIT_TEST_DB_NAME'));
if ($db->connect_errno) exit(2);
$db->query("SET SESSION sql_mode=''");
use ITFlow\Quality\{InboundEvents, QualityConfig};
$fails = 0;
$ok = function (bool $c, string $l) use (&$fails) { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; if (!$c) $fails++; };
$db->query("DELETE FROM settings WHERE company_id=1"); $db->query("INSERT INTO settings SET company_id=1, config_module_enable_quality=1");
$secret = QualityConfig::newSigningSecret();
$db->query("DELETE FROM quality_settings"); $db->query("INSERT INTO quality_settings SET qs_id=1");
QualityConfig::set($db, ['qs_inbound_secret_enc' => QualityConfig::sealSecret($secret), 'qs_inbound_enabled' => 1]);
$db->query("DELETE FROM quality_inbound_events"); $db->query("DELETE FROM quality_id_map"); $db->query("DELETE FROM contacts"); $db->query("DELETE FROM contact_odoo_links");
$send = function (string $body) use ($db, $secret) { $t = time(); return InboundEvents::handle($db, $body, "t=$t,v1=" . hash_hmac('sha256', "$t.$body", $secret)); };
$body = json_encode(['id' => 'evt-retry-0001', 'type' => 'qms.employee.mapped', 'schema_version' => 1, 'occurred_at' => gmdate('Y-m-d\TH:i:s\Z'), 'data' => ['qms_id' => 'q-1', 'odoo_employee_id' => '1842']]);
$r = $send($body);
$ok($r['http'] === 422, 'first delivery fails (no employee linked yet): 422');
$db->query("INSERT INTO contacts SET contact_id=900, contact_name='N', contact_email='n@x.test', contact_created_at=NOW()");
$db->query("INSERT INTO contact_odoo_links SET contact_id=900, odoo_integration_id=1, odoo_employee_id=1842");
$r = $send($body);
$ok($r['http'] === 200 && ($r['body']['status'] ?? '') === 'processed', 'retry of the failed event is applied once the person is linked');
$ok((int) $db->query("SELECT COUNT(*) FROM quality_id_map WHERE qm_qms_id='q-1'")->fetch_row()[0] === 1, 'the mapping was written');
$r = $send($body);
$ok($r['http'] === 200 && ($r['body']['status'] ?? '') === 'duplicate', 'a retry of an applied event is still a duplicate');
$db->query("UPDATE quality_inbound_events SET qi_status='received', qi_received_at = NOW() - INTERVAL 5 MINUTE");
$db->query("DELETE FROM quality_id_map");
$r = $send($body);
$ok($r['http'] === 200 && ($r['body']['status'] ?? '') === 'processed' && (int) $db->query("SELECT COUNT(*) FROM quality_id_map")->fetch_row()[0] === 1, 'a stale half-processed row is processed again');
$db->query("UPDATE quality_inbound_events SET qi_status='received', qi_received_at = NOW()");
$r = $send($body);
$ok($r['http'] === 503, 'a fresh in-flight row is not claimed twice: 503 retry');
exit($fails ? 1 : 0);
