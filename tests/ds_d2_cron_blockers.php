<?php
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
require_once __DIR__ . '/support/redis_isolation.php';   // RR2-3: never reach the live Redis from a child process
/*
 * IT-DS-11 / 12 / 13 / 31: the includes/ defects that stop cron.php. Needs a THROWAWAY schema-only database (db.sql imported):
 *   source env with RIVETIT_TEST_DB=1 RIVETIT_TEST_DB_NAME=...scratch... RIVETIT_TEST_DB_USER=... RIVETIT_TEST_DB_PASS=... php tests/ds_d2_cron_blockers.php
 * The session keeps the server's default STRICT sql_mode on purpose: the bugs only show under strict mode.
 */
if (getenv('RIVETIT_TEST_DB') !== '1') exit(2);
if (!preg_match('/scratch|test/i', (string) getenv('RIVETIT_TEST_DB_NAME'))) { fwrite(STDERR, "Refusing: DB name must contain scratch/test\n"); exit(2); }
// Default mysqli error mode (exceptions on PHP 8.1+) is what production runs with.
$mysqli = new mysqli('localhost', getenv('RIVETIT_TEST_DB_USER'), getenv('RIVETIT_TEST_DB_PASS'), getenv('RIVETIT_TEST_DB_NAME'));
$mysqli->set_charset('utf8mb4');
date_default_timezone_set('UTC');
$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

$fails = 0;
$ok = function (bool $c, string $l) use (&$fails) { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; if (!$c) $fails++; };

// ---- stubs for functions.php helpers the included files call ----
function randomString($n = 32) { return bin2hex(random_bytes((int) ($n / 2))); }
function logAction(...$a) {}
function logApp(...$a) {}
function appNotify(...$a) {}
function resolveTicketAssignee($x) { return 0; }
function resolveTicketStatusId($x) { return (int) $x; }
function sanitizeInput($v) { global $mysqli; return mysqli_real_escape_string($mysqli, trim((string) $v)); }

// ---- IT-DS-11: add_note must insert (ticket_reply_by is NOT NULL, no default) ----
require $root . '/includes/automation_functions.php';
$mysqli->query("INSERT INTO tickets SET ticket_prefix='T', ticket_number=1, ticket_subject='s', ticket_details='d', ticket_status=1, ticket_priority='Low', ticket_source='Email', ticket_client_id=0, ticket_created_by=0, ticket_url_key='k', ticket_created_at=NOW()");
$tid = (int) $mysqli->insert_id;
$ctx = ['tid' => $tid, 'client_id' => 0];
try {
    $r = automationExecuteAction($mysqli, ['action' => 'add_note', 'value' => 'hello'], $ctx, ['rule_name' => 'r']);
    $ok($r === "added note to ticket #$tid", 'IT-DS-11 add_note returns success');
} catch (\Throwable $e) {
    $ok(false, 'IT-DS-11 add_note threw: ' . $e->getMessage());
}
$n = (int) $mysqli->query("SELECT COUNT(*) FROM ticket_replies WHERE ticket_reply_ticket_id=$tid AND ticket_reply_type='Automation'")->fetch_row()[0];
$ok($n === 1, 'IT-DS-11 the Automation note row exists');

// ---- IT-DS-13: byte-cut subject must not break the INSERT ----
require $root . '/includes/rmm_functions.php';
$mysqli->query("INSERT INTO settings (company_id, config_current_database_version, config_ticket_prefix, config_ticket_next_number) VALUES (1,'0','TCK-',100) ON DUPLICATE KEY UPDATE config_ticket_prefix='TCK-', config_ticket_next_number=100");
$prefix = "Endpoint agent check 'log.rule_3' failed on PC-0042: ";
$msg = $prefix . str_repeat('a', 199 - strlen($prefix)) . 'ö' . ' überschritten';
$ok(strlen(substr($msg, 0, 200)) === 200 && !mb_check_encoding(substr($msg, 0, 200), 'UTF-8'), 'IT-DS-13 fixture: byte 200 splits a multibyte character');
$mysqli->query("INSERT INTO rmm_alerts SET integration_id=1, severity='critical', message='x', status='new'");
$aid = (int) $mysqli->insert_id;
$alert = ['id' => $aid, 'client_id' => 0, 'asset_id' => 0, 'severity' => 'critical', 'message' => $msg, 'ticket_id' => null];
try {
    $res = createTicketFromRmmAlert($mysqli, $alert, 0, 'RMM Automation');
    $ok($res['ticket_id'] > 0, 'IT-DS-13 ticket created from a non-ASCII alert');
    $subj = (string) $mysqli->query("SELECT ticket_subject FROM tickets WHERE ticket_id=" . (int) $res['ticket_id'])->fetch_row()[0];
    $ok(mb_check_encoding($subj, 'UTF-8') && str_starts_with($subj, 'RMM Alert: Endpoint agent'), 'IT-DS-13 stored subject is valid UTF-8');
} catch (\Throwable $e) {
    $ok(false, 'IT-DS-13 threw: ' . $e->getMessage());
}

// ---- IT-DS-12: comet_start_session under CLI (empty DOCUMENT_ROOT) must not fatal on the TOTP require ----
$code = <<<'PHP'
$_SERVER['DOCUMENT_ROOT'] = '';
$config_comet_server_url = 'http://127.0.0.1:1'; $config_comet_admin_user = 'u'; $config_comet_admin_pass = 'p';
$config_comet_totp_secret = 'JBSWY3DPEHPK3PXP';
require %s;
var_dump(comet_start_session());
echo "SURVIVED\n";
PHP;
$stubdir = sys_get_temp_dir() . '/ds_d2_' . bin2hex(random_bytes(4));
mkdir($stubdir);
file_put_contents($stubdir . '/run.php', "<?php\n" . sprintf($code, var_export($root . '/includes/comet.php', true)));
$out = shell_exec('php ' . escapeshellarg($stubdir . '/run.php') . ' 2>&1');
$ok(str_contains((string) $out, 'SURVIVED'), 'IT-DS-12 comet_start_session with a TOTP secret does not die under CLI');
$ok(!str_contains((string) $out, 'Failed opening required'), 'IT-DS-12 no failed require');
@unlink($stubdir . '/run.php'); @rmdir($stubdir);

// ---- IT-DS-31: only the newest job per device is processed by the polling fallback ----
require_once $root . '/includes/comet.php';
$jobs = [
    ['Username' => 'a', 'DeviceID' => 'd1', 'Status' => 7002, 'StartTime' => 100],
    ['Username' => 'a', 'DeviceID' => 'd1', 'Status' => 5000, 'StartTime' => 200],
    ['Username' => 'a', 'DeviceID' => 'd2', 'Status' => 7002, 'StartTime' => 150],
    ['Username' => 'b', 'DeviceID' => 'd1', 'Status' => 5000, 'StartTime' => 50],
];
$new = comet_newest_job_per_device($jobs);
$byKey = [];
foreach ($new as $j) { $byKey[$j['Username'] . '/' . $j['DeviceID']] = $j['Status']; }
$ok(count($new) === 3, 'IT-DS-31 one job per (user, device)');
$ok($byKey['a/d1'] === 5000, 'IT-DS-31 failed-then-success keeps only the success (no ticket churn)');
$ok($byKey['a/d2'] === 7002 && $byKey['b/d1'] === 5000, 'IT-DS-31 other devices untouched');
$ok(comet_newest_job_per_device([]) === [], 'IT-DS-31 empty input');

echo $fails === 0 ? "ALL PASS\n" : "$fails FAILED\n";
exit($fails === 0 ? 0 : 1);
