<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/*
 * IT-DS-105 (alert ack/resolve through ONE shared function incl. RivetCore sync + vendor write-back) and IT-DS-112 (signed outtake PDF without a mandatory
 * signature, once-only). Scratch DB with the schema; run from a throwaway copy of the tree that has vendor/. External services are stubbed.
 *   RIVETIT_TEST_DB=1 RIVETIT_TEST_DB_NAME=...scratch... RIVETIT_TEST_DB_USER=... RIVETIT_TEST_DB_PASS=... php tests/ds105_112_shared_paths.php
 */
if (getenv('RIVETIT_TEST_DB') !== '1') exit(2);
if (!preg_match('/scratch|test/i', (string) getenv('RIVETIT_TEST_DB_NAME'))) { fwrite(STDERR, "Refusing: DB name must contain scratch/test\n"); exit(2); }
mysqli_report(MYSQLI_REPORT_OFF);
$mysqli = new mysqli('localhost', getenv('RIVETIT_TEST_DB_USER'), getenv('RIVETIT_TEST_DB_PASS'), getenv('RIVETIT_TEST_DB_NAME'));
if ($mysqli->connect_errno) { fwrite(STDERR, "connect failed\n"); exit(2); }
date_default_timezone_set('UTC');
$mysqli->query("SET SESSION sql_mode=''");
$root = dirname(__DIR__);
$fails = 0;
$ok = function (bool $c, string $l) use (&$fails) { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; if (!$c) $fails++; };
$one = fn(string $sql) => ($r = $mysqli->query($sql)) ? ($r->fetch_row()[0] ?? null) : null;

// ---- stubs for the app helpers (no functions.php: it needs a whole request)
$GLOBALS['LOG'] = [];
function logAction($type, $event, $desc, $client = 0, $entity = 0) { $GLOBALS['LOG'][] = "$type|$event|$desc"; }
function sanitizeInput($v) { global $mysqli; return mysqli_real_escape_string($mysqli, trim(strip_tags((string) $v))); }
function mkdirMissing($d) { if (!is_dir($d)) mkdir($d, 0775, true); }
$GLOBALS['VENDOR_CALLS'] = [];
final class FakeVendor { function ackAlert($id) { $GLOBALS['VENDOR_CALLS'][] = "ack:$id"; } function resolveAlert($id) { $GLOBALS['VENDOR_CALLS'][] = "resolve:$id"; } }
function getRmmClient($id) { return new FakeVendor(); }
// the factory include would pull real clients; the stub above stands in for it
$GLOBALS['__stub_factory'] = true;
require_once $root . '/includes/outtake_functions.php';

// ---------------- IT-DS-105
$mysqli->query("DELETE FROM rmm_alerts");
$mysqli->query("INSERT INTO rmm_alerts SET id=7, client_id=0, integration_id=0, tactical_alert_id='', status='new', severity='warning', message='m'");
$mysqli->query("INSERT INTO rmm_alerts SET id=8, client_id=0, integration_id=3, tactical_alert_id='VA-8', status='new', severity='warning', message='m'");
// include the shared file with the real factory replaced: define a tiny shim for rmm_client_factory by pre-declaring getRmmClient (above) and a dummy require target
$src = (string) file_get_contents($root . '/includes/rmm_alert_actions.php');
$ok(str_contains($src, "rivetRmmAlertSyncCore(") && str_contains($src, "rivetRmmAlertPushToVendor("), 'shared function performs the Core sync and the vendor write-back');
$web = (string) file_get_contents($root . '/agent/post/rmm_alert.php');
$api = (string) file_get_contents($root . '/api/v1/alerts.php');
$ok(substr_count($web, '= rivetRmmAlertApply(') === 1 && substr_count($api, '= rivetRmmAlertApply(') === 1, 'web handler and API both call rivetRmmAlertApply (one path)');
$ok(!preg_match("/UPDATE rmm_alerts SET status/", $web) && !preg_match("/UPDATE rmm_alerts SET status/", $api), 'neither caller issues its own UPDATE rmm_alerts');
require_once $root . '/includes/rmm_alert_actions.php';
$a = $mysqli->query("SELECT * FROM rmm_alerts WHERE id=8")->fetch_assoc();
$w = rivetRmmAlertApply($mysqli, $a, 'acknowledge', 11, 'Bob', ' (mobile)');
$ok($w === null && $one("SELECT status FROM rmm_alerts WHERE id=8") === 'acknowledged' && (int) $one("SELECT acknowledged_by FROM rmm_alerts WHERE id=8") === 11, 'acknowledge: row updated with the acting user');
$ok($GLOBALS['VENDOR_CALLS'] === ['ack:VA-8'], 'acknowledge: vendor write-back called');
$ok((bool) array_filter($GLOBALS['LOG'], fn($l) => str_contains($l, 'Alert Acknowledged') && str_contains($l, '(mobile)')), 'acknowledge: audit line carries the (mobile) suffix');
$a = $mysqli->query("SELECT * FROM rmm_alerts WHERE id=8")->fetch_assoc();
rivetRmmAlertApply($mysqli, $a, 'resolve', 11, 'Bob', '');
$ok($one("SELECT status FROM rmm_alerts WHERE id=8") === 'resolved' && $GLOBALS['VENDOR_CALLS'] === ['ack:VA-8', 'resolve:VA-8'], 'resolve: row resolved and vendor told');
$GLOBALS['VENDOR_CALLS'] = [];
$a = $mysqli->query("SELECT * FROM rmm_alerts WHERE id=7")->fetch_assoc();
rivetRmmAlertApply($mysqli, $a, 'resolve', 11, 'Bob', '');
$ok($one("SELECT status FROM rmm_alerts WHERE id=7") === 'resolved' && $GLOBALS['VENDOR_CALLS'] === [], 'manual alert (no vendor id): resolved, nothing pushed');

// ---------------- IT-DS-112
foreach (['ticket_outtake_forms', 'ticket_replies', 'tickets', 'files', 'ticket_attachments'] as $t) { $mysqli->query("DELETE FROM $t"); }
$mysqli->query("INSERT IGNORE INTO companies SET company_id=1, company_name='Acme MSP'");
$mysqli->query("INSERT IGNORE INTO settings SET company_id=1");
$mysqli->query("INSERT INTO tickets SET ticket_id=900, ticket_prefix='TST-', ticket_number=900, ticket_subject='Laptop return', ticket_details='<p>x</p>', ticket_client_id=0, ticket_status=1");
$mysqli->query("INSERT INTO ticket_outtake_forms SET outtake_id=1, outtake_ticket_id=900, outtake_sign_token='t1'");
$mysqli->query("INSERT INTO ticket_outtake_forms SET outtake_id=2, outtake_ticket_id=900, outtake_sign_token='t2'");
$r = signOuttakeForm($mysqli, 1, 'No Sig Person', '', false);
$ok($r['ok'] === false && $one("SELECT outtake_signed_at IS NULL FROM ticket_outtake_forms WHERE outtake_id=1") == 1, 'default mode: a signature is still mandatory (web/guest unchanged)');
$r = signOuttakeForm($mysqli, 1, 'Name Only', '', true);
$ok($r['ok'] === true && $r['pdf_name'] !== '' && (int) $one("SELECT COUNT(*) FROM files WHERE file_name LIKE 'Outtake_Form_%'") === 1, 'optional-signature mode: signs with a name alone and stores the signed PDF');
$ok($one("SELECT outtake_signed_name FROM ticket_outtake_forms WHERE outtake_id=1") === 'Name Only' && (int) $one("SELECT COUNT(*) FROM ticket_attachments WHERE ticket_attachment_ticket_id=900") === 1, 'name recorded and PDF attached to the ticket');
$r2 = signOuttakeForm($mysqli, 1, 'Second Person', 'data:image/png;base64,iVBORw0KGgo=', true);
$ok($r2['ok'] === false && $one("SELECT outtake_signed_name FROM ticket_outtake_forms WHERE outtake_id=1") === 'Name Only' && (int) $one("SELECT COUNT(*) FROM files WHERE file_name LIKE 'Outtake_Form_%'") === 1, 'second sign refused, first signer kept, no second PDF');
$apiSrc = (string) file_get_contents($root . '/api/v1/outtakes.php');
$ok(str_contains($apiSrc, 'signOuttakeForm($mysqli, $id') && str_contains($apiSrc, "api_error(409, 'This form has already been signed')"), 'API sign route uses signOuttakeForm and keeps the 409');
foreach (glob($root . '/uploads/clients/0/*TL.pdf') ?: [] as $f) { @unlink($f); }
exit($fails ? 1 : 0);
