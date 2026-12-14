<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT14 lane A (Low): the portal reset's 2-minute per-account database ceiling was check-then-act (the stamp it reads was written later by the shutdown job): a burst of PARALLEL
 * requests from many sources each passed it and sent a mail. The stamp is now claimed atomically before the answer. Real client/login_reset.php, scratch DB, Redis off. */
putenv('RIVETIT_REDIS_PORT=1'); $_ENV['RIVETIT_REDIS_PORT'] = '1';
$root = dirname(__DIR__);
if (!is_file("$root/config.php") || !str_contains((string) file_get_contents("$root/config.php"), 'scratch')) { fwrite(STDERR, "Refusing: config.php must point at a scratch DB\n"); exit(2); }
$base = getenv('RIVETIT_RL_LOCAL_DIR') ?: '';
if ($base === '' || !is_dir($base)) { fwrite(STDERR, "SKIP: RIVETIT_RL_LOCAL_DIR not set\n"); exit(77); }
$m = itrtDb();
mysqli_query($m, "INSERT INTO settings (company_id) SELECT 1 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
mysqli_query($m, "UPDATE settings SET config_timezone = 'UTC', config_proxy_hops = 1, config_smtp_host = 'smtp.r14.test', config_client_portal_enable = 1 WHERE company_id = 1");
mysqli_query($m, "DELETE FROM users WHERE user_email = 'owner@r14reset.test'");
mysqli_query($m, "DELETE FROM logs WHERE log_description LIKE '%owner@r14reset.test%'");
mysqli_query($m, "INSERT INTO users SET user_name='R14 Owner', user_email='owner@r14reset.test', user_type=2, user_status=1, user_auth_method='local', user_password='x'");
$uid = (int) mysqli_insert_id($m);
mysqli_query($m, "INSERT INTO contacts SET contact_name='R14 Owner', contact_email='owner@r14reset.test', contact_user_id=$uid, contact_client_id=0");
$cid = (int) mysqli_insert_id($m);
[$web] = itrtStartServer('', ['RIVETIT_REDIS_PORT' => '1', 'RIVETIT_RL_LOCAL_DIR' => $base], $root);
$reqs = [];
for ($i = 1; $i <= 40; $i++) {
    $reqs[] = ['url' => "http://127.0.0.1:$web/client/login_reset.php", 'method' => 'POST', 'body' => http_build_query(['password_reset_email_request' => 1, 'email' => 'owner@r14reset.test']), 'headers' => ["X-Forwarded-For: 198.51.100.$i"]];
}
$res = itrtParallel($reqs);
usleep(1500000);
$sent = (int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(*) FROM logs WHERE log_description LIKE 'Sent a portal password reset e-mail for owner@r14reset.test%'"))[0];
itrtOk($sent === 1, "R1: 40 parallel requests from 40 sources send exactly ONE reset mail ($sent)");
$same = count(array_unique(array_map(fn($r) => md5(preg_replace('/csrf_token[^>]*/', '', $r['body'])), $res)));
itrtOk($same === 1, "R2: every request is answered with the same page (a refusal is no oracle) ($same distinct)");
// R3: the claim itself (the handler's own statement, read from the source) is atomic: of two connections that both passed the SELECT, exactly one owns the send
$src = (string) file_get_contents($root . '/client/login_reset.php');
preg_match('/mysqli_query\(\$mysqli, "(UPDATE users SET user_password_reset_token_expire = \(NOW\(\) \+ INTERVAL 1 HOUR\) WHERE user_id = \$claim_id AND[^"]*)"\);/', $src, $cm);
itrtOk(isset($cm[1]), 'R3a (static): the handler claims the stamp with one conditional UPDATE before it answers');
mysqli_query($m, "UPDATE users SET user_password_reset_token_expire = NULL WHERE user_id = $uid");
$claim_id = $uid; $sql = str_replace('$claim_id', (string) $uid, $cm[1] ?? 'SELECT 1');
$c2 = itrtDb(); mysqli_query($m, $sql); $a1 = mysqli_affected_rows($m); mysqli_query($c2, $sql); $a2 = mysqli_affected_rows($c2);
itrtOk($a1 === 1 && $a2 === 0, "R3b: of two claimants exactly one wins ($a1, $a2)");
mysqli_query($m, "DELETE FROM contacts WHERE contact_id = $cid"); mysqli_query($m, "DELETE FROM users WHERE user_id = $uid"); mysqli_query($m, "DELETE FROM logs WHERE log_description LIKE '%owner@r14reset.test%'");
itrtDone();
