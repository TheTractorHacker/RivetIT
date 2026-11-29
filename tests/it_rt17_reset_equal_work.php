<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT17 lane A: client/login_reset.php answers an unknown address with the same database work as an address that matches a portal account by collation but not by spelling (no mail is sent for it):
 * the per-account 15-minute count used to run only when the SELECT found a user (a mail-free timing oracle for account existence). Counted as statements the server executed during one request. */
putenv('RIVETIT_REDIS_PORT=1'); $_ENV['RIVETIT_REDIS_PORT'] = '1';
$root = dirname(__DIR__);
if (!is_file("$root/config.php") || !str_contains((string) file_get_contents("$root/config.php"), 'scratch')) { fwrite(STDERR, "Refusing: config.php must point at a scratch DB\n"); exit(2); }
$base = getenv('RIVETIT_RL_LOCAL_DIR') ?: '';
if ($base === '' || !is_dir($base)) { fwrite(STDERR, "SKIP: RIVETIT_RL_LOCAL_DIR not set\n"); exit(77); }
$m = itrtDb();
mysqli_query($m, "INSERT INTO settings (company_id) SELECT 1 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
mysqli_query($m, "UPDATE settings SET config_timezone = 'UTC', config_proxy_hops = 1, config_smtp_host = 'smtp.r17.test', config_client_portal_enable = 1 WHERE company_id = 1");
mysqli_query($m, "DELETE FROM users WHERE user_email = 'victim@r17reset.test'");
mysqli_query($m, "INSERT INTO users SET user_name='R17 Victim', user_email='victim@r17reset.test', user_type=2, user_status=1, user_auth_method='local', user_password='x'");
$uid = (int) mysqli_fetch_row(mysqli_query($m, "SELECT LAST_INSERT_ID()"))[0];
mysqli_query($m, "INSERT INTO contacts SET contact_name='R17 Victim', contact_email='victim@r17reset.test', contact_user_id=$uid, contact_client_id=0");
$cid = (int) mysqli_fetch_row(mysqli_query($m, "SELECT LAST_INSERT_ID()"))[0];
[$web] = itrtStartServer('', ['RIVETIT_REDIS_PORT' => '1', 'RIVETIT_RL_LOCAL_DIR' => $base], $root);
$work = function (string $typed, int $n) use ($m, $web): int {
    $sum = fn(): int => array_sum(array_map(fn($r) => (int) $r[1], array_filter(mysqli_fetch_all(mysqli_query($m, "SHOW GLOBAL STATUS WHERE Variable_name IN ('Com_select','Com_stmt_execute','Com_update','Com_insert','Com_delete')")), fn($r) => true)));
    $before = $sum();
    itrtHttp("http://127.0.0.1:$web/client/login_reset.php", 'POST', http_build_query(['password_reset_email_request' => 1, 'email' => $typed]), ['X-Forwarded-For: 198.18.17.' . $n, 'Content-Type: application/x-www-form-urlencoded']);
    usleep(600000);
    return $sum() - $before;
};
$work('warmup@r17reset.test', 1);
$unknown = $work('nobody@r17reset.test', 2);
$variant = $work("v\xc3\xafctim@r17reset.test", 3);   // utf8mb4_general_ci equals victim@..., but is not the stored spelling: no mail
$known = $work('victim@r17reset.test', 4);
itrtOk($unknown === $variant, "E1: an unknown address costs the same statements as a collation-equal variant of a real account (unknown $unknown, variant $variant; before: the count was skipped for unknown)");
itrtOk($known >= $variant, "E2: (a real send does the extra mail work later, never less) known $known >= variant $variant");
$queued = (int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(*) FROM email_queue WHERE email_recipient LIKE '%r17reset.test'"))[0];
itrtOk($queued <= 1, "E3: the variant sent no mail ($queued queued in total, only the real address)");
mysqli_query($m, "DELETE FROM contacts WHERE contact_id = $cid"); mysqli_query($m, "DELETE FROM users WHERE user_id = $uid"); mysqli_query($m, "DELETE FROM logs WHERE log_description LIKE '%r17reset.test%'"); mysqli_query($m, "DELETE FROM email_queue WHERE email_recipient LIKE '%r17reset.test'");
itrtDone();
