<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT2-AUTH-7: on a SAPI without fastcgi_finish_request() (php -S here, like Apache mod_php) a known and an unknown address take about the same time to
 * answer the portal password-reset request: the unknown one runs a decoy of the same statements. Scratch DB; needs config.php pointing at it. */
$root = dirname(__DIR__);
if (!is_file("$root/config.php") || !str_contains((string) file_get_contents("$root/config.php"), 'scratch')) { fwrite(STDERR, "Refusing: config.php must point at a scratch DB\n"); exit(2); }
$m = itrtDb();
mysqli_query($m, "UPDATE settings SET config_smtp_host = 'smtp.invalid.test', config_client_portal_enable = 1 WHERE company_id = 1");
mysqli_query($m, "DELETE FROM users WHERE user_email = 'pr7@example.test'");
mysqli_query($m, "INSERT INTO clients SET client_name = 'T7'"); $cid = (int) mysqli_insert_id($m);
mysqli_query($m, "INSERT INTO users SET user_name='pr7', user_email='pr7@example.test', user_type=2, user_status=1, user_auth_method='local', user_password='x'"); $uid = (int) mysqli_insert_id($m);
mysqli_query($m, "INSERT INTO contacts SET contact_name='PR', contact_email='pr7@example.test', contact_client_id=$cid, contact_user_id=$uid");
[$port] = itrtStartServer('', [], $root);
$url = "http://127.0.0.1:$port/client/login_reset.php";
$t = ['known' => [], 'unknown' => []];
for ($i = 0; $i < 40; $i++) {
    foreach (['known' => 'pr7@example.test', 'unknown' => "zz$i@example.test"] as $k => $e) {
        $s = microtime(true); itrtHttp($url, 'POST', http_build_query(['password_reset_email_request' => 1, 'email' => $e])); $t[$k][] = (microtime(true) - $s) * 1000;
    }
}
foreach ($t as $k => $a) { sort($a); $t[$k] = $a[20]; }
$d = abs($t['known'] - $t['unknown']) / max($t['known'], $t['unknown']);
itrtOk(!function_exists('fastcgi_finish_request'), 'this SAPI has no fastcgi_finish_request (the case under test)');
itrtOk($d < 0.25, sprintf('median known %.1f ms vs unknown %.1f ms differ by %.0f%% (< 25%%; was ~35%% before the decoy)', $t['known'], $t['unknown'], $d * 100));
$mail = (int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(*) FROM logs WHERE log_description = 'decoy'"))[0];
itrtOk($mail === 0, 'the decoy writes no log row');
mysqli_query($m, "DELETE FROM contacts WHERE contact_user_id=$uid"); mysqli_query($m, "DELETE FROM users WHERE user_id=$uid"); mysqli_query($m, "DELETE FROM clients WHERE client_id=$cid");
itrtDone();
