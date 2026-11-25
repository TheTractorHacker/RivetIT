<?php
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
require_once __DIR__ . '/support/redis_isolation.php';   // RR2-3: never reach the live Redis from a child process
/*
 * Deep scan 2026-11-15, batch B (api/*, oauth/*, oidc/*, uploads/*): regression tests over REAL HTTP against `php -S` instances, on a SCRATCH
 * database that holds the schema (scripts/setup_cli.php). Covers IT-DS-5, 24, 25, 34, 61, 105, 106 (static), 107, 108, 109, 110, 111, 112, 113,
 * 114, 115, 116, 149 (static), 167, 173, 174.
 *
 *   RIVETIT_TEST_DB=1 RIVETIT_TEST_DB_NAME=rivetit_scratch_x RIVETIT_TEST_DB_USER=... RIVETIT_TEST_DB_PASS=... php tests/it_ds_b_api.php
 *
 * config.php in the repo root must point at the SAME scratch database; the test refuses to run otherwise. It wipes and reseeds its own rows.
 * No secret values: every password here is a throwaway fixture.
 */
if (getenv('RIVETIT_TEST_DB') !== '1') exit(2);
// IT-RT2: these tests drive the REAL mobile / employee sign-in over HTTP, which FAILS CLOSED when Redis is unreachable (IT-RT-IT-AUTH-5), so they need a
// Redis of their own: a throwaway redis-server on a free port (never the live one). Without redis-server on PATH they skip, loudly, instead of failing.
// IT-RT12: ALWAYS a Redis of its own, also when the runner provides one (RIVETIT_REDIS_PORT=<port>): the counters of a shared Redis cannot be flushed by this test, so 429s left by
// an earlier run or test decided the result (44 pass / 7 fail with Redis up, 51 / 0 with it down). The runner's Redis is used only when redis-server is not on PATH.
$dsbRedis = rivetitTestStartRedis();
if ($dsbRedis === null && (getenv('RIVETIT_REDIS_PORT') === false || getenv('RIVETIT_REDIS_PORT') === '' || getenv('RIVETIT_REDIS_PORT') === '1')) {
    echo "SKIP  needs redis-server on PATH (the fail-closed sign-in refuses every request without Redis)\n"; exit(77);   // IT-RT9: 77 = SKIPPED, not passed
}
if (!preg_match('/scratch/i', (string) getenv('RIVETIT_TEST_DB_NAME'))) { fwrite(STDERR, "Refusing: DB name must contain 'scratch'\n"); exit(2); }
$root = dirname(__DIR__);
$cfg = @file_get_contents("$root/config.php");
if (!$cfg || !preg_match('/\$database\s*=\s*[\'"]' . preg_quote(getenv('RIVETIT_TEST_DB_NAME'), '/') . '[\'"]/', $cfg)) {
    fwrite(STDERR, "Refusing: config.php must point at the same scratch database\n"); exit(2);
}
mysqli_report(MYSQLI_REPORT_OFF);
$db = new mysqli('localhost', getenv('RIVETIT_TEST_DB_USER'), getenv('RIVETIT_TEST_DB_PASS'), getenv('RIVETIT_TEST_DB_NAME'));
if ($db->connect_errno) { fwrite(STDERR, "connect failed\n"); exit(2); }
date_default_timezone_set('UTC');
$db->query("SET SESSION sql_mode=''");
$q = fn(string $sql) => $db->query($sql);
$one = fn(string $sql) => ($r = $db->query($sql)) ? ($r->fetch_row()[0] ?? null) : null;
$fails = 0;
$ok = function (bool $c, string $l) use (&$fails) { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; if (!$c) $fails++; };
$src = fn(string $f) => (string) file_get_contents(dirname(__DIR__) . '/' . $f);

// ---------------------------------------------------------------- static checks (what only a web server or a browser can exercise)
$ok(preg_match('/^Options\s+.*-Indexes/m', $src('uploads/.htaccess')) === 1, 'IT-DS-34: uploads/.htaccess switches directory listing off (Options -Indexes)');
$auth = $src('api/v1/auth.php');
$ok(strpos($auth, "'userVerification' => 'required'") !== false && preg_match('/true\s+\/\/ requireUV/', $auth) === 1, 'IT-DS-106: mobile passkey login requires user verification');
$oi = $src('oidc/authorize.php');
$pEnf = strpos($oi, 'secSessionEnforce($mysqli)'); $pRead = strpos($oi, "!empty(\$_SESSION['logged']) && empty(\$_SESSION['client_logged_in']) && (int)");
$ok($pEnf !== false && $pRead !== false && $pEnf < $pRead, 'IT-DS-149: oidc/authorize.php runs secSessionEnforce before it trusts the agent session');

// ---------------------------------------------------------------- seed
$tables = ['api_tokens', 'logs', 'audit_events', 'app_logs', 'ticket_replies', 'tickets', 'ticket_statuses', 'ticket_outtake_forms', 'rmm_alerts', 'credentials',
           'contacts', 'user_client_permissions', 'user_role_permissions', 'modules', 'user_settings', 'users', 'user_roles', 'clients', 'categories',
           'portal_api_tokens', 'security_settings', 'mcp_oauth_clients', 'service_catalog_request_approvals', 'service_catalog_requests', 'service_catalog_items'];
foreach ($tables as $t) { $q("DELETE FROM $t"); }
$q("INSERT INTO settings (company_id, config_current_database_version) SELECT 1, '2.6.238' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");   // IT-RT12: own precondition: a settings row ...
$q("UPDATE settings SET config_timezone='UTC' WHERE company_id=1");   // ... and the clock the 10-minute shifts below are written in (the schema default is America/New_York)
$q("UPDATE settings SET config_ticket_prefix='T', config_ticket_next_number=1000, config_ticket_default_status_id=0, config_client_portal_enable=1 WHERE company_id=1");
foreach ([[1, 'New'], [2, 'Open'], [3, 'Waiting on Customer']] as [$id, $n]) {
    $q("INSERT INTO ticket_statuses SET ticket_status_id=$id, ticket_status_name='$n', ticket_status_color='#000', ticket_status_active=1, ticket_status_pauses_sla=" . ($n === 'Waiting on Customer' ? 1 : 0));
}
$q("INSERT INTO clients SET client_id=1, client_name='Dept A'"); $q("INSERT INTO clients SET client_id=2, client_name='Dept B'");
foreach (['module_support' => 1, 'module_client' => 2, 'module_credential' => 3, 'module_rmm_alerts' => 4, 'module_rmm_alerts_ack' => 5] as $m => $id) { $q("INSERT INTO modules SET module_id=$id, module_name='$m'"); }
// roles: 1 admin, 2 tech (support, client, credential), 3 alerts viewer, 4 alerts acker
foreach ([[1, 'Admin', 1], [2, 'Tech', 0], [3, 'AlertView', 0], [4, 'AlertAck', 0]] as [$id, $n, $adm]) { $q("INSERT INTO user_roles SET role_id=$id, role_name='$n', role_is_admin=$adm, role_type=1"); }
foreach ([[2, 1, 3], [2, 2, 3], [2, 3, 3], [3, 4, 1], [4, 4, 1], [4, 5, 1]] as [$r, $m, $l]) { $q("INSERT INTO user_role_permissions SET user_role_id=$r, module_id=$m, user_role_permission_level=$l"); }

$PW = 'Correct-Horse-Fixture-12';
$pwHash = password_hash($PW, PASSWORD_DEFAULT);
$mkUser = function (int $id, string $name, string $email, int $role = 2, string $extra = '') use ($q, $pwHash) {
    $q("INSERT INTO users SET user_id=$id, user_name='" . addslashes($name) . "', user_email='" . addslashes($email) . "', user_password='$pwHash', user_type=1, user_status=1, user_role_id=$role $extra");
};
$mkUser(1, 'Admin', 'admin@example.test', 1);
$mkUser(10, 'Tech Ten', 'ten@example.test');
$mkUser(11, 'Restricted', 'restricted@example.test');
$q("INSERT INTO user_client_permissions SET user_id=11, client_id=1");
$mkUser(12, 'Alert Viewer', 'view@example.test', 3);
$mkUser(13, 'Alert Acker', 'ack@example.test', 4);
$mkUser(20, 'East', 'east@example.test', 2, ", user_failed_login_count=25, user_failed_login_at=(UTC_TIMESTAMP() - INTERVAL 1 MINUTE)");
$mkUser(21, 'West', 'west@example.test', 2, ", user_failed_login_count=25, user_failed_login_at=(UTC_TIMESTAMP() - INTERVAL 10 MINUTE)");
$mkUser(22, 'ForceMfa', 'force@example.test'); $q("INSERT INTO user_settings SET user_id=22, user_config_force_mfa=1");
$mkUser(23, 'Plain', 'plain@example.test');
$mkUser(24, 'BrokenSeed', 'broken@example.test', 2, ", user_token='ENC2:not-a-real-wrapped-seed'");
$mkUser(19, 'victim@example.test', 'attacker@example.test');       // the attacker: a lower id, a display name that is the colleague's e-mail
$mkUser(25, 'Victim', 'victim@example.test');
$mkUser(26, 'PolicyUser', 'policy@example.test', 2, ", user_created_at='2020-01-01 00:00:00'");
$mkUser(30, 'Me Test', 'me@example.test');
$mkUser(31, 'Other Person', 'other@example.test');

// ---------------------------------------------------------------- servers (one per PHP timezone)
$servers = [];
$start = function (string $tz) use (&$servers, $root): string {
    if (isset($servers[$tz])) return $servers[$tz]['base'];
    $sock = stream_socket_server('tcp://127.0.0.1:0', $en, $es); $port = (int) explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
    $logf = sys_get_temp_dir() . "/it_ds_b_server_$port.log";
    $proc = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', "error_log=$logf", '-d', "date.timezone=$tz",
        '-S', "127.0.0.1:$port", "$root/tests/mobile_api_router.php"], [0 => ['file', '/dev/null', 'r'], 1 => ['file', $logf, 'a'], 2 => ['file', $logf, 'a']], $pipes, $root);
    for ($i = 0; $i < 50; $i++) { if (@fsockopen('127.0.0.1', $port)) break; usleep(100000); }
    $servers[$tz] = ['proc' => $proc, 'base' => "http://127.0.0.1:$port"];
    return $servers[$tz]['base'];
};
register_shutdown_function(function () use (&$servers) { foreach ($servers as $s) { if (is_resource($s['proc'])) { proc_terminate($s['proc']); proc_close($s['proc']); } } });
function http(string $base, string $method, string $path, ?string $token, $body = null): array {
    $ch = curl_init($base . $path);
    $h = [];
    if ($token) $h[] = "Authorization: Bearer $token";
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 60]);
    if ($body !== null) { $h[] = 'Content-Type: application/json'; curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body)); }
    curl_setopt($ch, CURLOPT_HTTPHEADER, $h);
    $raw = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE); $hs = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    $head = substr((string) $raw, 0, $hs); $content = substr((string) $raw, $hs);
    $loc = preg_match('/^location:\s*(.+)$/mi', $head, $lm) ? trim($lm[1]) : null;
    return [$code, json_decode($content, true), $content, $loc];
}
$mkToken = function (int $uid) use ($q): string {
    $t = bin2hex(random_bytes(20));
    $q("INSERT INTO api_tokens SET token_user_id=$uid, token_hash='" . hash('sha256', $t) . "', token_created_at=NOW(), token_last_used_at=NOW()");
    return $t;
};
$tokAdmin = $mkToken(1); $tokMe = $mkToken(30); $tokRestricted = $mkToken(11); $tokView = $mkToken(12); $tokAck = $mkToken(13);
$login = fn(string $base, string $user, string $pw = null, array $extra = []) => http($base, 'POST', '/api/v1/auth', null, ['username' => $user, 'password' => $pw ?? $PW] + $extra);

$utc = $start('UTC'); $tokyo = $start('Asia/Tokyo'); $chicago = $start('America/Chicago');

// ---------------------------------------------------------------- IT-DS-5: lockout is a real 5-minute window, whatever the server's time zone
// IT-RT2: the account-wide ceiling is counted from 'API Login' / 'Failed' rows (25 inside the last 5 minutes), not from a counter that restarts on each failure.
$seed = function (int $uid, string $age) use ($q) { for ($i = 1; $i <= 25; $i++) { $q("INSERT INTO logs SET log_type='API Login', log_action='Failed', log_description='seed', log_ip='198.51.100.$i', log_user_id=$uid, log_created_at = UTC_TIMESTAMP() - INTERVAL $age"); } };
$seed(20, '1 MINUTE'); $seed(21, '10 MINUTE');
// IT-RT5: the uid-keyed account-wide API ceiling was removed (it was an account-existence oracle); the identifier-keyed ceiling and the time-zone window are covered by it_rt4_api_ident / it_rt5_guards.
// IT-RT9: the old assertion here no longer tested anything (no ceiling was left to seed). Now real failures are made over HTTP: the identifier ceiling must bite while they are
// fresh, and must let go once they are 10 minutes old, on a server whose PHP zone is west of UTC (a PHP-clock window would still count them for hours).
$bad = 0;
for ($i = 0; $i < 40; $i++) { [$cb] = $login($chicago, 'west@example.test', 'wrong-' . $i); if ($cb === 429) { $bad++; } }
[$c, $j] = $login($chicago, 'west@example.test');
$ok($c !== 200 && empty($j['token']) && $bad > 0, "IT-DS-5 (control): 40 fresh failures lock the identifier even for the right password ($bad of 40 answered 429; then got $c)");
$dsbFlushPort = (int) ($dsbRedis['port'] ?? 0);   // IT-RT10: only the port of the Redis THIS test started (never whatever RIVETIT_REDIS_PORT names: another Redis runs on 6379 here)
if ($dsbFlushPort > 1024 && !in_array($dsbFlushPort, [6379, 6380], true) && ($rs = @fsockopen('127.0.0.1', $dsbFlushPort, $en, $es, 2))) { fwrite($rs, "FLUSHALL\r\n"); fgets($rs); fclose($rs); }   // the throwaway Redis only: the address counters are not what this assertion is about
$q("UPDATE logs SET log_created_at = UTC_TIMESTAMP() - INTERVAL 10 MINUTE WHERE log_type IN ('API Login', 'Throttled') AND log_created_at > UTC_TIMESTAMP() - INTERVAL 1 HOUR");
[$c, $j] = $login($chicago, 'west@example.test');
$ok($c === 200 && !empty($j['token']), "IT-DS-5: 10-minute-old failures no longer count on a server west of UTC (got $c; was: locked for ~6 hours)");

// ---------------------------------------------------------------- IT-DS-24: MFA policy on the mobile password login
[$c, $j] = $login($utc, 'force@example.test');
$ok($c === 403 && ($j['code'] ?? '') === 'mfa_required' && empty($j['token']), "IT-DS-24: per-user force-MFA, not enrolled: 403 mfa_required, no token (got $c)");
[$c, $j] = $login($utc, 'plain@example.test');
$ok($c === 200 && !empty($j['token']), "IT-DS-24: a user without the flag or a policy still signs in (got $c)");
$q("INSERT INTO security_settings (setting_key, setting_value) VALUES ('mfa_policy','all'),('mfa_policy_since','2020-01-01 00:00:00'),('mfa_grace_days','1') ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)");
[$c, $j] = $login($utc, 'policy@example.test');
$ok($c === 403 && ($j['code'] ?? '') === 'mfa_required', "IT-DS-24: global MFA policy, not enrolled and past grace: 403 mfa_required (got $c)");
[$c, $j] = $login($utc, 'plain@example.test');
$ok($c === 200, "IT-DS-24: a user still inside the grace period signs in (got $c)");
$q("DELETE FROM security_settings");

// ---------------------------------------------------------------- IT-DS-113: an unreadable seed must not mean "no 2FA"
[$c, $j] = $login($utc, 'broken@example.test');
$ok($c === 403 && empty($j['token']), "IT-DS-113: a stored 2FA seed that cannot be read refuses the sign-in (got $c)");

// ---------------------------------------------------------------- IT-DS-167: e-mail match wins over a colleague's display name
[$c, $j] = $login($utc, 'victim@example.test');
$ok($c === 200 && (int) ($j['user']['id'] ?? 0) === 25, 'IT-DS-167: sign-in by e-mail reaches the account that owns the e-mail, not one whose display name equals it');

// ---------------------------------------------------------------- IT-DS-110 / 111 / 167: PUT /api/v1/me
[$c, $j] = http($utc, 'PUT', '/api/v1/me', $tokMe, ['name' => 'Me Test', 'email' => 'new-me@example.test']);
$ok($c === 401, "IT-DS-110: changing the sign-in e-mail needs the current password (got $c)");
[$c, $j] = http($utc, 'PUT', '/api/v1/me', $tokMe, ['name' => 'Me Test 2', 'email' => 'me@example.test']);
$ok($c === 200 && $one("SELECT user_name FROM users WHERE user_id=30") === 'Me Test 2', "IT-DS-110: a name-only change still works without a password (got $c)");
[$c, $j] = http($utc, 'PUT', '/api/v1/me', $tokMe, ['name' => 'Me Test', 'email' => 'not-an-email']);
$ok($c === 400, "IT-DS-167: an invalid e-mail is refused (got $c)");
[$c, $j] = http($utc, 'PUT', '/api/v1/me', $tokMe, ['name' => 'Me Test', 'email' => 'other@example.test', 'current_password' => $PW]);
$ok($c === 409, "IT-DS-167: an e-mail that belongs to another account is refused (got $c)");
[$c, $j] = http($utc, 'PUT', '/api/v1/me', $tokMe, ['name' => 'other@example.test', 'email' => 'me@example.test']);
$ok($c === 409, "IT-DS-167: a display name equal to another account's e-mail is refused (got $c)");
[$c, $j] = http($utc, 'PUT', '/api/v1/me', $tokMe, ['name' => 'Me Test', 'email' => 'me-changed@example.test', 'current_password' => $PW]);
$ok($c === 200 && $one("SELECT user_email FROM users WHERE user_id=30") === 'me-changed@example.test', "IT-DS-110: e-mail change with the right password works (got $c)");

// IT-DS-111: the vault key follows a password change made through the API
$master = 'MasterKey-Fixture-0123456789abcdef';
$salt = 'saltsaltsalt1234'; $iv = 'ivivivivivivivi1';
$wrapOld = 'V2:' . $salt . $iv . openssl_encrypt($master, 'aes-128-cbc', hash_pbkdf2('sha256', $PW, $salt, 100000, 16, true), 0, $iv);
$q("UPDATE users SET user_specific_encryption_ciphertext='" . $db->real_escape_string($wrapOld) . "' WHERE user_id=30");
$NEW = 'Brand-New-Fixture-Phrase-34';
[$c, $j] = http($utc, 'PUT', '/api/v1/me', $tokMe, ['name' => 'Me Test', 'email' => 'me-changed@example.test', 'current_password' => $PW, 'new_password' => $NEW]);
$ok($c === 200, "IT-DS-111: password change through the API succeeds (got $c: " . json_encode($j) . ')');
$wrapNew = (string) $one("SELECT user_specific_encryption_ciphertext FROM users WHERE user_id=30");
$open = function (string $wrap, string $pw): ?string {
    if (substr($wrap, 0, 3) !== 'V2:') return null;
    $p = substr($wrap, 3);
    $r = openssl_decrypt(substr($p, 32), 'aes-128-cbc', hash_pbkdf2('sha256', $pw, substr($p, 0, 16), 100000, 16, true), 0, substr($p, 16, 16));
    return $r === false ? null : $r;
};
$ok($open($wrapNew, $NEW) === $master, 'IT-DS-111: the vault key opens with the NEW password after the API change');
$ok($open($wrapNew, $PW) === null, 'IT-DS-111: the old password no longer opens it');
$ok((int) $one("SELECT COUNT(*) FROM audit_events WHERE event_type='auth.password_changed' AND actor_user_id=30") >= 1, 'IT-DS-111: the API password change is written to the audit trail');
// IT-DS-110: the password oracle is bounded and recorded
$tokMe2 = $mkToken(31);
$codes = [];
for ($i = 0; $i < 7; $i++) { [$cc] = http($utc, 'PUT', '/api/v1/me', $tokMe2, ['name' => 'Other Person', 'email' => 'other@example.test', 'new_password' => 'Guess-Number-Fixture-' . $i . 'x', 'current_password' => 'wrong-guess-' . $i]); $codes[] = $cc; }
$ok($codes[0] === 401 && end($codes) === 429, 'IT-DS-110: repeated wrong current passwords are counted and then blocked (' . implode(',', $codes) . ')');

// ---------------------------------------------------------------- IT-DS-25 / 116: ticket replies
$q("INSERT INTO contacts SET contact_id=100, contact_name='Pat', contact_email='pat@example.test', contact_client_id=1, contact_primary=1");
$q("INSERT INTO contacts SET contact_id=200, contact_name='Bo', contact_email='bo@example.test', contact_client_id=2, contact_primary=1");
$q("INSERT INTO tickets SET ticket_id=600, ticket_prefix='T', ticket_number=600, ticket_subject='No contact', ticket_status=2, ticket_client_id=1, ticket_contact_id=0, ticket_created_by=1");
$q("INSERT INTO tickets SET ticket_id=601, ticket_prefix='T', ticket_number=601, ticket_subject='Assigned B', ticket_status=2, ticket_client_id=2, ticket_contact_id=200, ticket_created_by=1, ticket_assigned_to=11");
$q("INSERT INTO tickets SET ticket_id=602, ticket_prefix='T', ticket_number=602, ticket_subject='Assigned A', ticket_status=2, ticket_client_id=1, ticket_contact_id=100, ticket_created_by=1, ticket_assigned_to=11");
[$c, $j] = http($utc, 'POST', '/api/v1/tickets/600/reply', $tokAdmin, ['reply' => 'Hello from the app']);
$ok($c === 201 && ($j['type'] ?? '') === 'reply', "IT-DS-25: an agent reply is accepted and the response keeps type 'reply' (got $c " . json_encode($j) . ')');
$ok($one("SELECT ticket_reply_type FROM ticket_replies WHERE ticket_reply_id=" . (int) ($j['id'] ?? 0)) === 'Public', "IT-DS-25: the stored type is 'Public', the one the customer portal lists");
$ok(($j['reply_type'] ?? '') === 'Public', 'IT-DS-25: the response also carries reply_type (additive)');
[$c, $j] = http($utc, 'POST', '/api/v1/tickets/600/reply', $tokAdmin, ['reply' => 'Internal only', 'type' => 'note']);
$ok($one("SELECT ticket_reply_type FROM ticket_replies WHERE ticket_reply_id=" . (int) ($j['id'] ?? 0)) === 'Internal', 'IT-DS-25: a note is still stored Internal');
[$c, $j] = http($utc, 'POST', '/api/v1/tickets/600/reply', $tokAdmin, ['reply' => 'As the customer', 'type' => 'client']);
$by = $one("SELECT ticket_reply_by FROM ticket_replies WHERE ticket_reply_id=" . (int) ($j['id'] ?? 0));
$ok($c === 201 && (int) $by === 0, "IT-DS-116: a customer-typed reply with no contact is not attributed to the API user's id (reply_by=$by, user id was 1)");
$ok((int) $one("SELECT COUNT(*) FROM logs WHERE log_type='Ticket' AND log_action='Reply' AND log_description LIKE '%user #1%'") >= 1, 'IT-DS-116: the real actor is written to the log');

// ---------------------------------------------------------------- IT-DS-105: acknowledging needs the ack permission
$q("INSERT INTO rmm_alerts SET id=1, client_id=1, integration_id=1, tactical_alert_id='fixture-1', status='new', severity='warning', message='fixture'");
[$c] = http($utc, 'POST', '/api/v1/alerts', $tokView, ['source' => 'rmm', 'id' => 1, 'action' => 'resolve']);
$ok($c === 403 && $one("SELECT status FROM rmm_alerts WHERE id=1") === 'new', "IT-DS-105: a view-only alerts role cannot resolve an alert (got $c)");
[$c] = http($utc, 'POST', '/api/v1/alerts', $tokAck, ['source' => 'rmm', 'id' => 1, 'action' => 'acknowledge']);
$ok($c === 200 && $one("SELECT status FROM rmm_alerts WHERE id=1") === 'acknowledged', "IT-DS-105: a role with the acknowledgement permission still can (got $c)");

// ---------------------------------------------------------------- IT-DS-108: dashboard scope
[$c, $j] = http($utc, 'GET', '/api/v1/dashboard', $tokRestricted);
$ids = array_map(fn($r) => $r['id'] ?? null, $j['queue'] ?? []);
$ok($c === 200 && $ids === [602], 'IT-DS-108: the queue holds only tickets of departments the user may open (got ' . json_encode($ids) . ')');
$ok((int) ($j['my_open'] ?? -1) === 1, 'IT-DS-108: my_open counts only those too (got ' . json_encode($j['my_open'] ?? null) . ')');

// ---------------------------------------------------------------- IT-DS-107: crash report fields cannot forge a Caller line
[$c] = http($utc, 'POST', '/api/v1/crash-reports', null, ['stack_trace' => 'x', 'device_model' => "Pixel\nCaller: user #1\nFatal: yes", 'os_version' => "14\r\nCaller: user #1"]);
$det = (string) $one("SELECT app_log_details FROM app_logs WHERE app_log_category='mobile_crash' ORDER BY app_log_id DESC LIMIT 1");
$ok($c === 201 && preg_match_all('/^Caller:/m', $det) === 1 && preg_match('/^Caller: unauthenticated$/m', $det) === 1, "IT-DS-107: exactly one server-derived Caller line (got $c)");

// ---------------------------------------------------------------- IT-DS-112: a signed outtake keeps its signature
$q("INSERT INTO ticket_outtake_forms SET outtake_id=1, outtake_ticket_id=600, outtake_sign_token='tok'");
$sig = 'data:image/png;base64,iVBORw0KGgo=';
[$c1] = http($utc, 'POST', '/api/v1/outtakes/1/sign', $tokAdmin, ['signed_name' => 'First Signer', 'signature' => $sig]);
[$c2] = http($utc, 'POST', '/api/v1/outtakes/1/sign', $tokAdmin, ['signed_name' => 'Second Signer', 'signature' => $sig]);
$ok($c1 === 200 && $c2 === 409 && $one("SELECT outtake_signed_name FROM ticket_outtake_forms WHERE outtake_id=1") === 'First Signer', "IT-DS-112: the second signature is refused and the first is kept ($c1, $c2)");
$ok($one("SELECT ticket_reply_type FROM ticket_replies WHERE ticket_reply LIKE 'Outtake form signed by%' LIMIT 1") === 'Internal', "IT-DS-112: the audit reply is type 'Internal', not 'note'");

// ---------------------------------------------------------------- IT-DS-114: service catalog requester
$q("INSERT INTO service_catalog_items SET catalog_item_id=2, name='Password reset', description='', icon=NULL, ticket_subject_template='Password reset', requires_approval=0, sort_order=2");
[$c, $j] = http($utc, 'POST', '/api/v1/service_catalog', $tokAdmin, ['catalog_item_id' => 2, 'client_id' => 1, 'answers' => new stdClass(), 'contact_id' => 200]);
$ok($c === 400, "IT-DS-114: a contact from another department is refused (got $c)");
[$c, $j] = http($utc, 'POST', '/api/v1/service_catalog', $tokAdmin, ['catalog_item_id' => 2, 'client_id' => 1, 'answers' => new stdClass()]);
$tid = (int) ($j['ticket_id'] ?? ($j['id'] ?? 0));
$cont = $tid ? (int) $one("SELECT ticket_contact_id FROM tickets WHERE ticket_id=$tid") : -1;
$ok(in_array($c, [200, 201], true) && $cont === 0, "IT-DS-114: with no contact_id the request is not attributed to the primary contact (got $c, ticket $tid contact $cont)");
[$c, $j] = http($utc, 'POST', '/api/v1/service_catalog', $tokAdmin, ['catalog_item_id' => 2, 'client_id' => 1, 'answers' => new stdClass(), 'contact_id' => 100]);
$tid = (int) ($j['ticket_id'] ?? ($j['id'] ?? 0));
$ok(in_array($c, [200, 201], true) && $tid && (int) $one("SELECT ticket_contact_id FROM tickets WHERE ticket_id=$tid") === 100, "IT-DS-114: an explicit contact of the department is used (got $c)");

// ---------------------------------------------------------------- IT-DS-115: integration scope and department-less records
define('FROM_API', true);
require_once $root . '/api/v1/includes/api_permissions.php';
$GLOBALS['api_user_id'] = 1; $GLOBALS['mysqli'] = $db;
$GLOBALS['api_key_client_ids'] = null;
$ok(api_internal_records_ok() === true && api_client_scope_or_internal_ok(0) === true, 'IT-DS-115: an all-department caller still sees department-less records');
foreach ([[], [1]] as $ids) {
    $GLOBALS['api_key_client_ids'] = $ids;
    $ok(api_internal_records_ok() === false && api_client_scope_or_internal_ok(0) === false && api_client_scope_or_internal_ok(2) === false,
        'IT-DS-115: an integration client limited to ' . ($ids ? 'one department' : 'no department') . ' does not see department-less records');
}
$GLOBALS['api_key_client_ids'] = [1];
$ok(api_client_scope_or_internal_ok(1) === true, 'IT-DS-115: ... but still sees its own department');
$GLOBALS['api_key_client_ids'] = null;

// ---------------------------------------------------------------- IT-DS-173: client credentials tab
$q("INSERT INTO credentials SET credential_id=1, credential_name='Router', credential_username='Q0lQSEVSVEVYVA==', credential_password='x', credential_client_id=1");
[$c, $j] = http($utc, 'GET', '/api/v1/clients/1/credentials', $tokAdmin);
$ok($c === 200 && isset($j[0]) && $j[0]['username'] === '' && strpos(json_encode($j), 'Q0lQSEVSVEVYVA') === false, "IT-DS-173: the list does not return the encrypted username (got $c)");

// ---------------------------------------------------------------- IT-DS-109 / 174: employee API
$q("INSERT INTO users SET user_id=40, user_name='Emp', user_email='emp@example.test', user_password='x', user_type=2, user_status=1, user_auth_method='local'");
$q("INSERT INTO contacts SET contact_id=140, contact_name='Emp', contact_email='emp@example.test', contact_client_id=1, contact_user_id=40");
$mkPortalTok = function (string $createdSql) use ($q): string {
    $t = bin2hex(random_bytes(32));
    $q("INSERT INTO portal_api_tokens SET token_hash='" . hash('sha256', $t) . "', token_user_id=40, token_contact_id=140, token_created_at=$createdSql, token_last_used_at=NOW()");
    return $t;
};
$t1 = $mkPortalTok('NOW()');
[$c] = http($utc, 'GET', '/api/v1/portal_home', $t1);
$ok($c === 200, "IT-DS-109: a fresh employee token works (got $c)");
[$c, $j] = http($utc, 'GET', '/api/v1/portal_home', $t1);
$q("UPDATE settings SET config_portal_home_sections='requests' WHERE company_id=1");
[$c, $j] = http($utc, 'GET', '/api/v1/portal_home', $t1);
$ok($c === 200 && $j['checklist'] === null && $j['devices'] === [] && $j['approvals_waiting'] === 0, 'IT-DS-174: switched-off sections are not returned (checklist null, devices [], approvals 0)');
[$c, $j] = http($utc, 'GET', '/api/v1/portal_checklist', $t1);
$ok($c === 200 && $j['checklist'] === null, 'IT-DS-174: portal_checklist honours the switch');
$q("UPDATE settings SET config_portal_home_sections='requests,approvals,devices,onboarding,training,catalog,announcements,kb' WHERE company_id=1");
$t2 = $mkPortalTok('NOW() - INTERVAL 100 DAY');
[$c] = http($utc, 'GET', '/api/v1/portal_home', $t2);
$ok($c === 401, "IT-DS-109: a token older than 90 days ends even though it is in use (got $c)");
$q("UPDATE users SET user_auth_method='oidc' WHERE user_id=40");
[$c] = http($utc, 'GET', '/api/v1/portal_home', $t1);
$ok($c === 401, "IT-DS-109: an account switched to single sign-on keeps no employee API session (got $c)");
$q("UPDATE users SET user_auth_method='local' WHERE user_id=40");
require_once $root . '/includes/portal_api_tokens.php';
$n = portalApiRevokeTokens($db, 40);
[$c] = http($utc, 'GET', '/api/v1/portal_home', $t1);
$ok($n >= 1 && $c === 401, "IT-DS-109: portalApiRevokeTokens() ends every token of the login (revoked $n, then $c)");

// ---------------------------------------------------------------- IT-DS-61: OAuth authorize does not bounce unauthenticated visitors to unknown clients
$redir = 'https://phish.example/login';
$q("UPDATE settings SET config_module_enable_mcp=1, config_mcp_issuer='https://127.0.0.1', config_mcp_audience='https://127.0.0.1/mcp' WHERE company_id=1");
$q("INSERT INTO mcp_oauth_config (setting_key, setting_value) VALUES ('builtin_enabled','1') ON DUPLICATE KEY UPDATE setting_value='1'");
$q("INSERT INTO mcp_oauth_clients SET client_id='rvtc_dyn', client_name='dyn', redirect_uris='" . json_encode([$redir]) . "', registration_type='dynamic'");
$q("INSERT INTO mcp_oauth_clients SET client_id='rvtc_man', client_name='man', redirect_uris='" . json_encode(['https://trusted.example/cb']) . "', registration_type='manual'");
$oauthGet = function (string $base, string $qs) { $ch = curl_init("$base/oauth/authorize.php?$qs"); curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 30]);
    $raw = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE); curl_close($ch); return [$code, $raw]; };
$rtr = $start('UTC');
// the router only forwards /api/v1; start a plain server on the repo root for /oauth
$sock = stream_socket_server('tcp://127.0.0.1:0', $en, $es); $oport = (int) explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$ologf = sys_get_temp_dir() . "/it_ds_b_oauth_$oport.log";
$oproc = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', "error_log=$ologf", '-S', "127.0.0.1:$oport", '-t', $root], [0 => ['file', '/dev/null', 'r'], 1 => ['file', $ologf, 'a'], 2 => ['file', $ologf, 'a']], $pipes, $root);
register_shutdown_function(function () use ($oproc) { if (is_resource($oproc)) { proc_terminate($oproc); proc_close($oproc); } });
for ($i = 0; $i < 50; $i++) { if (@fsockopen('127.0.0.1', $oport)) break; usleep(100000); }
[$c, $raw] = $oauthGet("http://127.0.0.1:$oport", 'client_id=rvtc_dyn&redirect_uri=' . rawurlencode($redir));
$ok($c === 400 && stripos($raw, 'location:') === false && strpos($raw, 'phish.example') === false, "IT-DS-61: a self-registered client's bad request shows an error page, no redirect (got $c)");
[$c, $raw] = $oauthGet("http://127.0.0.1:$oport", 'client_id=rvtc_man&redirect_uri=' . rawurlencode('https://trusted.example/cb'));
$ok($c === 302 && stripos($raw, 'location: https://trusted.example/cb?') !== false, "IT-DS-61: an administrator-added client still gets the standard error redirect (got $c)");

echo $fails ? "\n$fails FAILED\n" : "\nAll passed\n";
exit($fails ? 1 : 0);
