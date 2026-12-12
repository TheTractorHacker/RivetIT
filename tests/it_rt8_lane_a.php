<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT8 lane A. Scratch DB; Redis is deliberately NOT started (the fixes must hold with Redis down: the local counters take over); RIVETIT_REDIS_PORT points at nothing.
 *  A  API sign-in gate: refusals are cheap (no delay), the delay runs after, only for answered requests
 *  B  API sign-in gate: the account ceiling is re-checked under the lock (parallel burst of fresh processes)
 *  C  a silent refusal writes its row: a real account and an invented name give the same answers
 *  D  local rate limiter (Redis down) + crash-report budgets + same-crash dedupe
 *  E  log room: reserved first row, ceiling summary count
 *  F  web typed-name counts: dual-role e-mail (keyless) and archived accounts
 *  G  OIDC audit bucket + OAuthHttp::netKey
 *  H  ticket move-out-of-project guard, approval reachability */
define('FROM_API', 1);
$root = dirname(__DIR__);
if (!is_file("$root/config.php") || !str_contains((string) file_get_contents("$root/config.php"), 'scratch')) { fwrite(STDERR, "Refusing: config.php must point at a scratch DB\n"); exit(2); }
$m = itrtDb();
$GLOBALS['mysqli'] = $m;
$mysqli = $m;
require_once $root . '/vendor/autoload.php';
require_once $root . '/functions.php';
require_once $root . '/includes/redis_guards.php';
require_once $root . '/includes/project_tasks.php';
require_once $root . '/api/v1/includes/api_ratelimit.php';
mysqli_query($m, "INSERT INTO settings (company_id, config_current_database_version) SELECT 1, '2.6.237' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
mysqli_query($m, "UPDATE settings SET config_timezone = 'UTC' WHERE company_id = 1");
$GLOBALS['session_user_agent'] = 'x';
$GLOBALS['session_user_id'] = 0;
$val = fn(string $sql) => mysqli_fetch_row(mysqli_query($m, $sql))[0] ?? null;
$tmpRl = rtrim((string) getenv('RIVETIT_RL_LOCAL_DIR'), '/');
$wipeRl = function () use ($tmpRl): void { foreach ((array) glob($tmpRl . '/rivetit-rl-*/*.rl') as $f) { @unlink($f); } };   // IT-RT9: one slot file per install, in a per-user folder
$wipeRl();
$redisOn = rivetRedisGuardsOn();
echo '  redis guards on: ' . ($redisOn ? 'yes (but the port is unreachable)' : 'no') . "\n";

mysqli_query($m, "DELETE FROM users WHERE user_email LIKE '%r8.test'");
mysqli_query($m, "INSERT INTO users SET user_name='Racer Eight', user_email='racer@r8.test', user_type=1, user_status=1, user_role_id=3, user_password='x'");
$u = (int) mysqli_insert_id($m);
$clean = function () use ($m, $u): void { mysqli_query($m, "DELETE FROM logs WHERE log_ip LIKE '198.19.8%' OR log_user_id = $u"); mysqli_query($m, "DELETE FROM logs WHERE log_description LIKE '%r8.test%' OR log_description LIKE '%Race Eight%'"); };
$clean();
$gate = fn(string $ip, string $ident, int $uid, string $email) => rivetApiSigninGate($m, $ip, $ident, $uid, $email, 'password', 'Racer Eight failed password on mobile API login');
$reset = function (): void { unset($GLOBALS['rivet_addr_recognised'], $GLOBALS['rivet_recog_memo']); };

// ---- A: refuse first, delay after
for ($i = 0; $i < 10; $i++) { $reset(); $gate("198.19.81.$i", 'racer@r8.test', $u, 'racer@r8.test'); }   // 10 failures from 10 addresses: identAll 10 -> a 450 ms delay for the next ANSWERED request
$reset();
$t = microtime(true);
$r = $gate('198.19.82.1', 'racer@r8.test', $u, 'racer@r8.test');
$answered = microtime(true) - $t;
itrtOk($r > 0 && $answered >= 0.35, sprintf('A1: an answered attempt after 10 failures waits (gate %d, %.0f ms; the delay runs after the reservation)', $r, $answered * 1000));
for ($k = 0; $k < 6; $k++) { $reset(); $gate('198.19.82.1', 'racer@r8.test', $u, 'racer@r8.test'); }   // this address has used its per-address cap
$reset();
$t = microtime(true);
$r2 = $gate('198.19.82.1', 'racer@r8.test', $u, 'racer@r8.test');
$refused = microtime(true) - $t;
itrtOk($r2 === 0 && $refused < 0.25, sprintf('A2: a 429 refusal is answered at once (gate %d, %.0f ms): it never sleeps, so refused requests cannot hold PHP workers', $r2, $refused * 1000));
$clean();

// ---- B: parallel burst of fresh processes: the account ceiling holds under the lock
for ($i = 0; $i < RIVET_API_SIGNIN_ACCOUNT_LIMIT - 2; $i++) { mysqli_query($m, "INSERT INTO logs SET log_type='API Login', log_action='Failed', log_description='Racer Eight failed password [k:seed$i]', log_ip='198.19.83.$i', log_user_id=$u, log_created_at = UTC_TIMESTAMP()"); }
$procs = [];
for ($i = 0; $i < 8; $i++) {
    $env = array_merge(getenv(), ['DSC_DB' => itrtDbName(), 'DSC_SOCK' => (string) getenv('DSC_SOCK'), 'DSC_USER' => getenv('DSC_USER') ?: 'root', 'DSC_PASS' => getenv('DSC_PASS') ?: '']);
    $p = proc_open([PHP_BINARY, __DIR__ . '/support/it_rt8_gate_child.php', "198.19.84.$i", $i % 2 ? 'racer@r8.test' : 'Racer Eight', (string) $u, 'racer@r8.test'], [['file', '/dev/null', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']], $pipes, $root, $env);
    $procs[] = [$p, $pipes];
}
$verified = 0;
foreach ($procs as [$p, $pipes]) { $out = trim((string) stream_get_contents($pipes[1])); fclose($pipes[1]); proc_close($p); if ((int) $out > 0) { $verified++; } }
itrtOk($verified <= 2, "B1: 8 parallel attempts with the account 2 below its ceiling: $verified were verified (the ceiling is re-read under the lock; at most the 2 left)");
$clean();

// ---- C: a silent refusal writes a row; real and invented answer alike
$sig = function (string $name, int $uid, string $email, string $base) use ($gate, $reset): array {
    $o = [];
    for ($i = 0; $i < 40; $i++) { $reset(); $r = $gate("$base." . intval($i / 5), $name, $uid, $email); $o[] = $r > 0 ? 'ok' : ($r === -2 ? 'silent' : ($r === 0 ? '429' : 'busy')); }
    return $o;
};
for ($i = 0; $i < RIVET_API_SIGNIN_ACCOUNT_LIMIT; $i++) { mysqli_query($m, "INSERT INTO logs SET log_type='API Login', log_action='Failed', log_description='Racer Eight failed password [k:seedc$i]', log_ip='198.19.85.$i', log_user_id=$u, log_created_at = UTC_TIMESTAMP()"); }
$before = (int) $val("SELECT COUNT(*) FROM logs WHERE log_user_id = $u AND log_type='API Login' AND log_action='Failed'");
$reset();
$rs = $gate('198.19.86.1', 'racer@r8.test', $u, 'racer@r8.test');
$after = (int) $val("SELECT COUNT(*) FROM logs WHERE log_user_id = $u AND log_type='API Login' AND log_action='Failed'");
itrtOk($rs === -2 && $after === $before + 1, "C1: past the ceiling the gate answers silently (-2) AND writes its row ($before -> $after), so the per-address caps count it like any failure");
$clean();
$real = $sig('racer@r8.test', $u, 'racer@r8.test', '198.19.87');
$clean();
$ghost = $sig('ghost@r8.test', 0, '', '198.19.88');
itrtOk(array_unique($real) === array_unique($ghost), 'C2: a real account and an invented name give the same kinds of answers for 40 attempts (' . implode(',', array_unique($real)) . ' / ' . implode(',', array_unique($ghost)) . ')');
$clean();

// ---- D: local limiter, crash budgets
$r = []; for ($i = 0; $i < 6; $i++) { $r[] = rivetRateLimit('r8:t:' . getmypid(), 5, 60, false, true)['allowed']; }
itrtOk($r === [true, true, true, true, true, false], 'D1: with Redis unreachable the local counter allows 5 and refuses the 6th (fail-open without the fallback: ' . (rivetRateLimit('r8:open', 1, 60)['allowed'] && rivetRateLimit('r8:open', 1, 60)['allowed'] ? 'yes' : 'no') . ')');
$wipeRl();
$allowed = 0; for ($i = 0; $i < 30; $i++) { if (api_crash_report_allowed('2001:db8:1:2:' . dechex($i) . '::1')) { $allowed++; } }
itrtOk($allowed === 20, "D2: crash reports from one /64 (30 addresses in it): $allowed accepted per 5 minutes (was unlimited with Redis down)");
$wipeRl();
$allowed = 0; for ($i = 0; $i < 300; $i++) { $GLOBALS['session_ip'] = '203.0.113.' . ($i % 250 + 1); if (api_crash_report_allowed('203.0.113.' . ($i % 250 + 1) . '') && api_crash_report_global_ok(0)) { $allowed++; } }   // IT-RT12: each simulated request has its own resolved source (the Redis-down slot store is per source)   // IT-RT9: the install-wide ceilings are api_crash_report_global_ok()
itrtOk($allowed <= 200 + 5 && $allowed >= 150, "D3: crash reports from many addresses stop at the global ceiling ($allowed; limit 200 per 10 minutes)");
$wipeRl();
itrtOk(api_crash_report_allowed('203.0.113.9', 42) && api_crash_report_allowed('203.0.113.9', 42), 'D4: a signed-in caller has its own budget');
$st = "java.lang.RuntimeException: boom at 0x7f3a2b1c line 420000\n at Foo.bar(Foo.java:77)";   // IT-RT9: only addresses and numbers of 6+ digits are masked
$new = []; for ($i = 0; $i < 7; $i++) { $new[] = api_crash_report_is_new(str_replace('420000', (string) (500000 + $i), $st), '203.0.113.9'); }
itrtOk(array_slice($new, 0, 5) === [true, true, true, true, true] && $new[5] === false, 'D5: the same crash (addresses and long ids aside) is stored 5 times an hour, then dropped');
$src = (string) file_get_contents($root . '/api/v1/crash_reports.php');
itrtOk(str_contains($src, 'substr($stack_trace, 0, 4096)') && str_contains($src, '0, 65536'), 'D6: stack traces are cut at 4 KB and the body read at 64 KB');
$wipeRl();

// ---- E: log room
$clean2 = function () use ($m): void { mysqli_query($m, "DELETE FROM logs WHERE log_type = 'R8 Test'"); };
$clean2();
$wrote = 0;
for ($i = 0; $i < 10; $i++) {
    $ip = '198.19.89.' . $i;
    if (rivetLogRoom($m, 'R8 Test', 'Throttled', $ip, 10, 300, "Too many sign-in attempts for victim$i@r8.test", 3, 'Too many sign-in attempts for %')) {
        $GLOBALS['session_ip'] = $ip; logAction('R8 Test', 'Throttled', "Too many sign-in attempts for victim$i@r8.test"); $wrote++;
    }
}
itrtOk($wrote >= 3 && $wrote <= 8, "E1: ceiling 3: the first rows per distinct description are still reserved, up to a small reserve pool (5) above the ceiling ($wrote rows written for 10 targets), then refused");
$summary = $val("SELECT log_description FROM logs WHERE log_type='R8 Test' AND log_description LIKE 'Further%' ORDER BY log_id DESC LIMIT 1");
itrtOk($summary !== null && str_contains((string) $summary, 'refused rows counted so far'), 'E2: the ceiling summary row carries the number of suppressed attempts (' . var_export($summary, true) . ')');
$clean2();
$wipeRl();

// ---- F: web typed-name counts
mysqli_query($m, "INSERT INTO users SET user_name='Dual Eight', user_email='dual@r8.test', user_type=1, user_status=1, user_role_id=3, user_password='x'");
$ua = (int) mysqli_insert_id($m);
mysqli_query($m, "INSERT INTO users SET user_name='Dual Contact', user_email='dual@r8.test', user_type=2, user_status=1, user_role_id=0, user_password='x'");
$uc = (int) mysqli_insert_id($m);
mysqli_query($m, "INSERT INTO users SET user_name='Old Eight', user_email='old@r8.test', user_type=1, user_status=1, user_role_id=3, user_password='x', user_archived_at = NOW()");
for ($i = 0; $i < 7; $i++) {
    mysqli_query($m, "INSERT INTO logs SET log_type='Login', log_action='Failed', log_description='Failed login attempt using dual@r8.test', log_ip='198.19.90.1', log_user_id=$uc, log_created_at = UTC_TIMESTAMP()");
    mysqli_query($m, "INSERT INTO logs SET log_type='Login', log_action='Failed', log_description='Failed login attempt using old@r8.test', log_ip='198.19.90.2', log_user_id=0, log_created_at = UTC_TIMESTAMP()");
}
itrtOk(rivetLoginTypedFailures('dual@r8.test', 300, false) === 7, 'F1: the keyless count of a dual-role e-mail includes the rows that carry the contact\'s id (was 0: never throttled, an agent-existence oracle)');
itrtOk(rivetLoginTypedFailures('old@r8.test', 300, true) === 7, 'F2: an archived account\'s e-mail is counted like an invented name (was 0: it never reached the web ceiling)');
mysqli_query($m, "DELETE FROM logs WHERE log_ip LIKE '198.19.90.%'");
mysqli_query($m, "DELETE FROM users WHERE user_email LIKE '%r8.test'");
$lsrc = (string) file_get_contents($root . '/login.php');
itrtOk(str_contains($lsrc, "(\$_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST'") && str_contains($lsrc, 'rivetLoginAddressRelief($mysqli'), 'F3 (static): the address lockout never blocks a GET and lets a recognised e-mail\'s POST through');
itrtOk(str_contains($lsrc, "!filter_var(trim((string) (\$_POST['email'] ?? '')), FILTER_VALIDATE_EMAIL)"), 'F4 (static): the e-mail is validated raw (an apostrophe is a valid address)');

// ---- G: OIDC audit bucket
mysqli_query($m, "DELETE FROM oidc_events WHERE oev_ip LIKE '2001:db8:8:%'");
$_SERVER['REMOTE_ADDR'] = '2001:db8:8:1::99';
require_once $root . '/src/Oidc/OidcAudit.php';
for ($i = 0; $i < 21; $i++) {
    mysqli_query($m, "INSERT INTO oidc_events (oev_type, oev_result, oev_reason, oev_client_id, oev_contact_id, oev_ip, oev_detail) VALUES ('token','refused','client_auth_failed',0,0,'2001:db8:8:1::" . dechex($i + 1) . "','')");
}
itrtOk(\ITFlow\Oidc\OidcAudit::allow($m, 'token', 60, null) === false, 'G1: 21 refused token requests from 21 different addresses of one /64 trip the database throttle (it counted the exact address)');
mysqli_query($m, "DELETE FROM oidc_events WHERE oev_ip LIKE '2001:db8:8:%'");
itrtOk(\ITFlow\Mcp\OAuth\OAuthHttp::netKey('::ffff:203.0.113.5') === '203.0.113.5' && \ITFlow\Mcp\OAuth\OAuthHttp::netKey('2001:db8:1:2:3:4:5:6') === '2001:db8:1:2::/64', 'G2: an IPv4-mapped address is its IPv4 address (not one shared "::/64" bucket)');
$wipeRl();
$okRows = 0; for ($i = 0; $i < 80; $i++) { \ITFlow\Oidc\OidcAudit::record($m, 'authorize', 'refused', 'unknown_client', 0, 0, '', '2001:db8:8:2::' . dechex($i + 1)); }
$okRows = (int) $val("SELECT COUNT(*) FROM oidc_events WHERE oev_ip LIKE '2001:db8:8:2:%'");
itrtOk($okRows <= 60 && $okRows >= 1, "G3: 80 refused events from one /64 write $okRows rows (the per-bucket row budget is 60 per 5 minutes; was one per request, two tables)");
mysqli_query($m, "DELETE FROM oidc_events WHERE oev_ip LIKE '2001:db8:8:%'");
mysqli_query($m, "DELETE FROM logs WHERE log_type = 'SSO Provider' AND log_ip LIKE '2001:db8:8:%'");

// ---- H: ticket move guard + approval reachability
mysqli_query($m, "DELETE FROM user_client_permissions WHERE user_id = $u");
mysqli_query($m, "INSERT INTO user_client_permissions SET user_id = $u, client_id = 7");
mysqli_query($m, "INSERT INTO projects SET project_name = 'R8 other dept', project_client_id = 9, project_prefix = 'R', project_number = 1");
$p9 = (int) mysqli_insert_id($m);
mysqli_query($m, "INSERT INTO tickets SET ticket_prefix='R8', ticket_number=88001, ticket_subject='R8 global', ticket_client_id=0, ticket_project_id=$p9, ticket_status=1");
$tg = (int) mysqli_insert_id($m);
$GLOBALS['session_user_id'] = $u; $GLOBALS['session_is_admin'] = false;
itrtOk(ticketMoveOutOfProjectBlocked($m, $tg, 0) === true && ticketMoveOutOfProjectBlocked($m, $tg, $p9) === false, 'H1: an agent limited to department 7 cannot unlink or move a ticket out of department 9\'s project (the same-project save is untouched)');
$GLOBALS['session_is_admin'] = true;
itrtOk(ticketMoveOutOfProjectBlocked($m, $tg, 0) === false, 'H2: an administrator may');
mysqli_query($m, "UPDATE settings SET config_smtp_host = 'smtp.example.test' WHERE company_id = 1");   // IT-RT9: with no mail configured an approval needs a portal login (see it_rt9_agent.php)
mysqli_query($m, "INSERT INTO contacts SET contact_name='Tech R8', contact_email='tech@r8.test', contact_client_id=7, contact_technical=1");
$ct = (int) mysqli_insert_id($m);
mysqli_query($m, "INSERT INTO contacts SET contact_name='Bad R8', contact_email='not-an-address', contact_client_id=8, contact_technical=1, contact_billing=1");
itrtOk(taskClientApprovalReachable($m, 'technical', 7, 0) && !taskClientApprovalReachable($m, 'billing', 7, 0) && !taskClientApprovalReachable($m, 'technical', 8, 0) && !taskClientApprovalReachable($m, 'technical', 0, 0) && taskClientApprovalReachable($m, 'any', 0, $ct), 'H3: a department approval is accepted only when a flagged / primary contact with a valid e-mail exists');
mysqli_query($m, "DELETE FROM contacts WHERE contact_email LIKE '%r8.test' OR contact_email = 'not-an-address'");
mysqli_query($m, "UPDATE settings SET config_smtp_host = '' WHERE company_id = 1");
mysqli_query($m, "DELETE FROM tickets WHERE ticket_id = $tg");
mysqli_query($m, "DELETE FROM projects WHERE project_id = $p9");
mysqli_query($m, "DELETE FROM user_client_permissions WHERE user_id = $u");
$clean();
mysqli_query($m, "DELETE FROM users WHERE user_email LIKE '%r8.test'");
itrtDone();
