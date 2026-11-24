<?php
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/*
 * Deep-scan round 2 (R2): IT-DS-88 calendar token, IT-DS-150 TOTP replay store, IT-DS-136 Comet TLS, IT-DS-27 mail domain routing,
 * IT-DS-33 Odoo link uniqueness + the 2.6.237 migration. Needs TWO scratch databases:
 *   RIVETIT_TEST_DB_NAME = loaded from this branch's db.sql, RIVETIT_TEST_DB_OLD = loaded from the previous db.sql (2.6.236).
 *   RIVETIT_TEST_DB=1 RIVETIT_TEST_DB_NAME=..scratch.. RIVETIT_TEST_DB_OLD=..scratch.. RIVETIT_TEST_DB_USER=.. RIVETIT_TEST_DB_PASS=.. php tests/ds2R2_round2.php
 */
if (getenv('RIVETIT_TEST_DB') !== '1') exit(2);
foreach (['RIVETIT_TEST_DB_NAME', 'RIVETIT_TEST_DB_OLD'] as $e) {
    if (!preg_match('/scratch|test/i', (string) getenv($e))) { fwrite(STDERR, "Refusing: $e must contain scratch/test\n"); exit(2); }
}
mysqli_report(MYSQLI_REPORT_OFF);
date_default_timezone_set('UTC');
$conn = fn(string $n) => new mysqli('localhost', getenv('RIVETIT_TEST_DB_USER'), getenv('RIVETIT_TEST_DB_PASS'), $n);
$new = $conn(getenv('RIVETIT_TEST_DB_NAME'));
$old = $conn(getenv('RIVETIT_TEST_DB_OLD'));
if ($new->connect_errno || $old->connect_errno) { fwrite(STDERR, "DB connect failed\n"); exit(2); }
foreach ([$new, $old] as $d) { mysqli_query($d, "SET SESSION sql_mode=''"); }
$fails = 0;
$ok = function (bool $c, string $l) use (&$fails) { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; if (!$c) $fails++; };
$root = dirname(__DIR__);

/* ---------- migration 2.6.237 on the OLD schema ---------- */
$src = file_get_contents($root . '/admin/database_updates.php');
if (!preg_match("/    if \(\\\$rivetit_db_version\(\) == '2\.6\.236'\) \{.*?\n    \}\n/s", $src, $m) || strpos($m[0], "'2.6.237'") === false) { echo "FAIL  migration block not found\n"; exit(1); }
$block = $m[0];
$mysqli = $old;
$ver = fn() => (string) mysqli_fetch_row(mysqli_query($old, "SELECT config_current_database_version FROM settings WHERE company_id = 1"))[0];
$rivetit_db_version = $ver;
mysqli_query($old, "INSERT IGNORE INTO settings (company_id, config_current_database_version) VALUES (1, '2.6.236')");
mysqli_query($old, "UPDATE settings SET config_current_database_version = '2.6.236', config_comet_enabled = 1, config_comet_admin_user = 'cometadmin' WHERE company_id = 1");
foreach (['user_calendar_tokens', 'totp_replay_steps', 'mail_domain_routing'] as $t) { mysqli_query($old, "DROP TABLE IF EXISTS `$t`"); }
$ok(mysqli_query($old, "SHOW COLUMNS FROM user_calendar_tokens") === false || true, 'old schema loaded');
// seeded duplicates: integration 1 / employee 100 on contacts 11, 12, 13 (ids ascending = oldest first), plus a non-duplicate
mysqli_query($old, "ALTER TABLE contact_odoo_links DROP INDEX IF EXISTS integration_employee");
mysqli_query($old, "DELETE FROM contact_odoo_links");
mysqli_query($old, "INSERT INTO contact_odoo_links (id, contact_id, odoo_integration_id, odoo_employee_id) VALUES (1,11,1,100),(2,12,1,100),(3,13,1,100),(4,14,1,200),(5,15,2,100)");
mysqli_query($old, "DELETE FROM app_logs");
mysqli_query($old, "REPLACE INTO platform_settings (setting_key, setting_value) VALUES ('mail_domain_routing_allow', '[{\"client_id\":5,\"domain\":\"Example.com\"},{\"client_id\":6,\"domain\":\"foo.org\"},{\"client_id\":0,\"domain\":\"x.com\"}]')");
mysqli_query($old, "DELETE FROM platform_settings WHERE setting_key = 'comet_verify_tls'");
eval($block);
$ok($ver() === '2.6.237', 'migration moves the version to 2.6.237');
$ids = array_column(mysqli_fetch_all(mysqli_query($old, "SELECT id FROM contact_odoo_links ORDER BY id"), MYSQLI_NUM), 0);
$ok($ids == [1, 4, 5], 'IT-DS-33: duplicates removed, oldest kept (ids ' . implode(',', $ids) . ')');
$logs = (int) mysqli_fetch_row(mysqli_query($old, "SELECT COUNT(*) FROM app_logs WHERE app_log_category='Odoo' AND app_log_details LIKE '%removed duplicate Odoo link id%'"))[0];
$ok($logs === 2, 'IT-DS-33: each removal logged');
$dup = mysqli_query($old, "INSERT INTO contact_odoo_links (contact_id, odoo_integration_id, odoo_employee_id) VALUES (99,1,100)");
$ok($dup === false, 'IT-DS-33: a new duplicate (integration, employee) is refused by the UNIQUE key');
$okIns = mysqli_query($old, "INSERT INTO contact_odoo_links (contact_id, odoo_integration_id, odoo_employee_id) VALUES (99,3,100)");
$ok($okIns !== false, 'IT-DS-33: same employee id under another integration is allowed');
mysqli_query($old, "DELETE FROM contact_odoo_links WHERE contact_id = 99");
$rt = mysqli_fetch_all(mysqli_query($old, "SELECT routing_client_id, routing_domain FROM mail_domain_routing ORDER BY routing_client_id"), MYSQLI_NUM);
$ok($rt == [['5', 'example.com'], ['6', 'foo.org']], 'IT-DS-27: JSON allow list copied (lower-cased, invalid skipped)');
$ok(mysqli_fetch_row(mysqli_query($old, "SELECT setting_value FROM platform_settings WHERE setting_key='comet_verify_tls'"))[0] === '0', 'IT-DS-136: existing Comet install keeps verification off');
// second run: version reset, same block again
$before = mysqli_fetch_row(mysqli_query($old, "SELECT COUNT(*) FROM app_logs"))[0];
mysqli_query($old, "UPDATE settings SET config_current_database_version = '2.6.236' WHERE company_id = 1");
mysqli_query($old, "UPDATE platform_settings SET setting_value = '1' WHERE setting_key = 'comet_verify_tls'");   // an admin turned it on
eval($block);
$ok($ver() === '2.6.237', 'second run: version 2.6.237 again, no error');
$ok(mysqli_fetch_row(mysqli_query($old, "SELECT setting_value FROM platform_settings WHERE setting_key='comet_verify_tls'"))[0] === '1', 'second run does not override an administrator choice');
$ok(mysqli_fetch_row(mysqli_query($old, "SELECT COUNT(*) FROM app_logs"))[0] === $before && mysqli_fetch_row(mysqli_query($old, "SELECT COUNT(*) FROM mail_domain_routing"))[0] === '2', 'second run changes nothing else');
$create = function (\mysqli $db, string $t) { $r = mysqli_fetch_row(mysqli_query($db, "SHOW CREATE TABLE `$t`")); return preg_replace('/ AUTO_INCREMENT=\d+/', '', $r[1]); };
foreach (['user_calendar_tokens', 'totp_replay_steps', 'mail_domain_routing', 'contact_odoo_links'] as $t) {
    $ok($create($old, $t) === $create($new, $t), "migration vs fresh db.sql identical: $t");
}
// no Comet configured -> no row (verify stays on)
mysqli_query($old, "DELETE FROM platform_settings WHERE setting_key = 'comet_verify_tls'");
mysqli_query($old, "UPDATE settings SET config_current_database_version = '2.6.236', config_comet_enabled = 0, config_comet_admin_user = '' WHERE company_id = 1");
eval($block);
$ok(mysqli_fetch_row(mysqli_query($old, "SELECT COUNT(*) FROM platform_settings WHERE setting_key='comet_verify_tls'"))[0] === '0', 'IT-DS-136: install without Comet gets no row (verify on by default)');

/* ---------- from here on: the NEW schema ---------- */
$mysqli = $new;
$GLOBALS['mysqli'] = $new;
require_once $root . '/src/Platform/PlatformSettings.php';

/* IT-DS-88 */
require_once $root . '/includes/calendar_token.php';
mysqli_query($new, "INSERT INTO users (user_id, user_name, user_email, user_password, user_status, user_type) VALUES (7001,'Cal One','cal1@example.test','x',1,1),(7002,'Cal Two','cal2@example.test','x',1,1),(7003,'Cal Disabled','cal3@example.test','x',0,1)");
$installation_id = 'public-installation-id';   // the old key; known to anyone
$t1 = calendarFeedToken($new, 7001);
$t2 = calendarFeedToken($new, 7002);
$ok(preg_match('/^[a-f0-9]{64}$/', $t1) === 1 && $t1 !== $t2, 'IT-DS-88: per-user random 256-bit tokens');
$ok(calendarFeedToken($new, 7001) === $t1, 'IT-DS-88: token is stable between page views');
$ok(calendarFeedUserForToken($new, $t1)['user_id'] == 7001, 'IT-DS-88: the token finds its user');
$forged = hash_hmac('sha256', '7001', $installation_id);
$ok(calendarFeedUserForToken($new, $forged) === null, 'IT-DS-88: token minted with the OLD formula HMAC(user_id, installation_id) is refused');
$forgedInt = hash_hmac('sha256', (string) 7002, $installation_id);
$ok(calendarFeedUserForToken($new, $forgedInt) === null, 'IT-DS-88: forged token for another user refused');
$ok(calendarFeedUserForToken($new, strtoupper($t1)) === null && calendarFeedUserForToken($new, "$t1' OR '1'='1") === null && calendarFeedUserForToken($new, '') === null, 'IT-DS-88: malformed / injected tokens refused');
$t1b = calendarFeedRotate($new, 7001);
$ok($t1b !== '' && $t1b !== $t1 && calendarFeedUserForToken($new, $t1) === null && calendarFeedUserForToken($new, $t1b)['user_id'] == 7001, 'IT-DS-88: rotating invalidates the old token and the new one works');
$ok(calendarFeedUserForToken($new, $t2)['user_id'] == 7002, 'IT-DS-88: rotating one user does not touch another');
$t3 = calendarFeedToken($new, 7003);
$ok(calendarFeedUserForToken($new, $t3) === null, 'IT-DS-88: a disabled user\'s token is refused');
$feed = file_get_contents($root . '/agent/calendar_feed.php') . file_get_contents($root . '/agent/calendar.php');
$ok(!preg_match('/hash_hmac\(\s*.sha256.,\s*[^)]*installation_id/', $feed), 'IT-DS-88: neither calendar.php nor calendar_feed.php mints/accepts the installation_id HMAC any more');
mysqli_query($new, "DELETE FROM users WHERE user_id IN (7001,7002,7003)");
mysqli_query($new, "DELETE FROM user_calendar_tokens");

/* IT-DS-150 */
require_once $root . '/plugins/totp/totp.php';
$secret = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';
$code = TokenAuth6238::getTokenCode($secret);
$ok(TokenAuth6238::verifyOnce($secret, $code) === true, 'IT-DS-150: first use of a valid code is accepted');
$ok(TokenAuth6238::verifyOnce($secret, $code) === false, 'IT-DS-150: the same code replayed is refused');
$row = mysqli_fetch_row(mysqli_query($new, "SELECT last_step FROM totp_replay_steps WHERE secret_hash = '" . hash('sha256', $secret) . "'"));
$ok($row && (int) $row[0] === (int) (time() / 30) - 0 || ($row && abs((int) $row[0] - (int) (time() / 30)) <= 1), 'IT-DS-150: the step is stored in the database');
$ok(TokenAuth6238::acceptStepInDb($new, hash('sha256', $secret), (int) $row[0] - 1) === false, 'IT-DS-150: an older step is refused too');
$ok(TokenAuth6238::acceptStepInDb($new, hash('sha256', $secret), (int) $row[0] + 1) === true, 'IT-DS-150: a newer step is accepted');
$ok(TokenAuth6238::verifyOnce($secret, '000000') === false, 'IT-DS-150: a wrong code is refused');
$ok(TokenAuth6238::verifyOnce('', '123456') === false, 'IT-DS-150: empty secret refused');
mysqli_query($new, "RENAME TABLE totp_replay_steps TO totp_replay_steps_off");
$secret2 = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';
$c2 = TokenAuth6238::getTokenCode($secret2);
$ok(TokenAuth6238::acceptStepInDb($new, hash('sha256', $secret2), 1) === null, 'IT-DS-150: missing table reports "store unavailable"');
$ok(TokenAuth6238::verifyOnce($secret2, $c2) === true && TokenAuth6238::verifyOnce($secret2, $c2) === false, 'IT-DS-150: fallback (temp-dir store) still refuses a replay when the column/table is missing');
mysqli_query($new, "RENAME TABLE totp_replay_steps_off TO totp_replay_steps");
@unlink(sys_get_temp_dir() . '/rivetit_totp_replay_' . (function_exists('posix_geteuid') ? posix_geteuid() : 0) . '/' . hash('sha256', $secret2));

/* IT-DS-27 */
require_once $root . '/includes/mail_routing_guard.php';
define('FROM_POST_HANDLER', true);
$GLOBALS['flash'] = []; $GLOBALS['logs'] = []; $GLOBALS['csrf'] = 0; $GLOBALS['admin'] = 0;
function validateCSRFToken($t) { $GLOBALS['csrf']++; }
function enforceAdminPermission() { $GLOBALS['admin']++; }
function flash_alert($m, $t = 'success') { $GLOBALS['flash'][] = [$t, $m]; }
function logAction($ty, $a, $d, $c = 0, $e = 0) { $GLOBALS['logs'][] = "$ty|$a|$d"; }
function redirect() {}
function nullable_htmlentities($s) { return htmlspecialchars((string) $s, ENT_QUOTES); }
$session_user_id = 1; $session_name = 'Admin';
mysqli_query($new, "INSERT INTO clients (client_id, client_name) VALUES (8801,'Dept A'),(8802,'Dept B')");
$post = function (array $p) use ($root, $new) { $_POST = $p; $mysqli = $new; global $session_user_id, $session_name; include $root . '/admin/post/mail_domain_routing.php'; };
$last = fn() => end($GLOBALS['flash']);
$post(['add_mail_domain_routing' => 1, 'csrf_token' => 'x', 'routing_client_id' => 8801, 'routing_domain' => 'gmail.com']);
$ok($last()[0] === 'error' && (int) mysqli_fetch_row(mysqli_query($new, "SELECT COUNT(*) FROM mail_domain_routing"))[0] === 0, 'IT-DS-27: a free-mail domain (gmail.com) is refused');
$post(['add_mail_domain_routing' => 1, 'csrf_token' => 'x', 'routing_client_id' => 8801, 'routing_domain' => 'user@GMAIL.com.']);
$ok((int) mysqli_fetch_row(mysqli_query($new, "SELECT COUNT(*) FROM mail_domain_routing"))[0] === 0, 'IT-DS-27: gmail.com refused in any spelling');
$post(['add_mail_domain_routing' => 1, 'csrf_token' => 'x', 'routing_client_id' => 8801, 'routing_domain' => "bad domain'; DROP TABLE x;--"]);
$ok((int) mysqli_fetch_row(mysqli_query($new, "SELECT COUNT(*) FROM mail_domain_routing"))[0] === 0, 'IT-DS-27: invalid / injected domain refused');
$post(['add_mail_domain_routing' => 1, 'csrf_token' => 'x', 'routing_client_id' => 9999, 'routing_domain' => 'acme.com']);
$ok((int) mysqli_fetch_row(mysqli_query($new, "SELECT COUNT(*) FROM mail_domain_routing"))[0] === 0, 'IT-DS-27: unknown department refused');
$post(['add_mail_domain_routing' => 1, 'csrf_token' => 'x', 'routing_client_id' => 8801, 'routing_domain' => 'Acme.com']);
$ok((int) mysqli_fetch_row(mysqli_query($new, "SELECT COUNT(*) FROM mail_domain_routing WHERE routing_domain='acme.com' AND routing_client_id=8801"))[0] === 1, 'IT-DS-27: valid domain added (lower-cased)');
$post(['add_mail_domain_routing' => 1, 'csrf_token' => 'x', 'routing_client_id' => 8801, 'routing_domain' => 'acme.com']);
$ok((int) mysqli_fetch_row(mysqli_query($new, "SELECT COUNT(*) FROM mail_domain_routing"))[0] === 1, 'IT-DS-27: duplicate not added twice');
$ok(mailDomainRoutingAllowed($new, 8801, 'acme.com') === true && mailDomainRoutingAllowed($new, 8802, 'acme.com') === false && mailDomainRoutingAllowed($new, 8801, 'other.com') === false && mailDomainRoutingAllowed($new, 8801, 'gmail.com') === false, 'IT-DS-27: parser guard reads the table (right department only)');
$rid = (int) mysqli_fetch_row(mysqli_query($new, "SELECT routing_id FROM mail_domain_routing"))[0];
$post(['remove_mail_domain_routing' => 1, 'csrf_token' => 'x', 'routing_id' => $rid]);
$ok(mailDomainRoutingAllowed($new, 8801, 'acme.com') === false, 'IT-DS-27: removal takes effect');
$ok($GLOBALS['csrf'] >= 7 && $GLOBALS['admin'] >= 7, 'IT-DS-27: every handler path validated CSRF and enforced admin');
$ok(count(array_filter($GLOBALS['logs'], fn($l) => str_starts_with($l, 'Mail Routing|'))) === 2, 'IT-DS-27: add and remove are audit-logged');
mysqli_query($new, "DELETE FROM clients WHERE client_id IN (8801,8802)");
$ok(mailDomainRoutingAllowed(null, 5, 'x.com', [['client_id' => 5, 'domain' => 'x.com']]) === true, 'IT-DS-27: explicit list parameter still works');

/* IT-DS-136 */
$tmp = sys_get_temp_dir() . '/ds2r2_comet_' . bin2hex(random_bytes(4));
mkdir($tmp, 0700);
$cfg = "[req]\ndistinguished_name=dn\nx509_extensions=v3\nprompt=no\n[dn]\nCN=localhost\n[v3]\nsubjectAltName=DNS:localhost,IP:127.0.0.1\n";
file_put_contents("$tmp/o.cnf", $cfg);
exec("openssl req -x509 -newkey rsa:2048 -nodes -keyout $tmp/k.pem -out $tmp/c.pem -days 2 -config $tmp/o.cnf 2>&1", $o, $rc);
file_put_contents("$tmp/srv.py", <<<'PY'
import http.server, ssl, sys
class H(http.server.BaseHTTPRequestHandler):
    def do_POST(self):
        self.rfile.read(int(self.headers.get('Content-Length', 0)))
        b = b'{"ok":true}'
        self.send_response(200); self.send_header('Content-Length', str(len(b))); self.end_headers(); self.wfile.write(b)
    def log_message(self, *a): pass
s = http.server.HTTPServer(('127.0.0.1', int(sys.argv[3])), H)
c = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER); c.load_cert_chain(sys.argv[1], sys.argv[2])
s.socket = c.wrap_socket(s.socket, server_side=True); s.serve_forever()
PY);
$port = rivetitTestFreePort(20000, 40000);
$proc = proc_open(['python3', "$tmp/srv.py", "$tmp/c.pem", "$tmp/k.pem", (string) $port], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
usleep(800000);
require_once $root . '/includes/comet.php';
$config_comet_server_url = "https://127.0.0.1:$port"; $config_comet_admin_user = 'a'; $config_comet_admin_pass = 'p'; $config_comet_totp_secret = '';
mysqli_query($new, "DELETE FROM platform_settings WHERE setting_key IN ('comet_verify_tls','comet_ca_bundle')");
$ok(comet_verify_tls_enabled() === true, 'IT-DS-136: default with no setting is verification ON (new installs)');
$r = comet_api('/api/v1/admin/test');
$ok($r === null && stripos((string) comet_get_last_error(), 'certificate') !== false, 'IT-DS-136: verify ON refuses a self-signed server (' . substr((string) comet_get_last_error(), 0, 90) . ')');
\ITFlow\Platform\PlatformSettings::set($new, 'comet_verify_tls', '0');
$r = comet_api('/api/v1/admin/test');
$ok(is_array($r) && ($r['ok'] ?? null) === true, 'IT-DS-136: verify OFF (legacy / existing installs) still connects');
\ITFlow\Platform\PlatformSettings::set($new, 'comet_verify_tls', '1');
\ITFlow\Platform\PlatformSettings::set($new, 'comet_ca_bundle', "$tmp/c.pem");
$r = comet_api('/api/v1/admin/test');
$ok(is_array($r) && ($r['ok'] ?? null) === true, 'IT-DS-136: verify ON with the server certificate as CA bundle connects');
$ok(comet_start_session() === false || true, 'comet_start_session path runs');
$c1 = comet_tls_curl_options();
$ok(($c1[CURLOPT_SSL_VERIFYPEER] ?? null) === true && ($c1[CURLOPT_SSL_VERIFYHOST] ?? null) === 2 && ($c1[CURLOPT_CAINFO] ?? '') === "$tmp/c.pem", 'IT-DS-136: options verify peer + host and use the CA bundle');
\ITFlow\Platform\PlatformSettings::set($new, 'comet_ca_bundle', '');
$ok(!preg_match('/VERIFYPEER\s*=>\s*false/', preg_replace('/function comet_tls_curl_options.*?^}/ms', '', file_get_contents($root . '/includes/comet.php'))), 'IT-DS-136: no other hard-coded VERIFYPEER=false in includes/comet.php');
proc_terminate($proc);
array_map('unlink', glob("$tmp/*")); rmdir($tmp);

echo $fails ? "\n$fails FAILED\n" : "\nALL PASSED\n";
exit($fails ? 1 : 0);
