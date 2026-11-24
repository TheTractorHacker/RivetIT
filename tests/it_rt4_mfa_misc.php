<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT4 (reg-agent #63 / r3-auth-misc #3, #9, #12 / reg-api #46): 
 *  A. an MFA-blocked agent on any /agent/user/* page can sign out from the TOP-NAV link (it pointed at /agent/post.php, which the MFA gate bounces;
 *     the session stayed alive and its CSRF token sat in a logged URL);
 *  B. the sign-out confirmation page posts to a real sign-out handler even when SCRIPT_FILENAME is not under DOCUMENT_ROOT (it fell back to /login.php,
 *     which ignores logout);
 *  C. the MFA grace end is computed in the COMPANY zone whatever date.timezone PHP runs with (the bearer entry points did not set it). Scratch DB. */
$root = dirname(__DIR__);
if (!is_file("$root/config.php") || !str_contains((string) file_get_contents("$root/config.php"), 'scratch')) { fwrite(STDERR, "Refusing: config.php must point at a scratch DB\n"); exit(2); }
$m = itrtDb();
$GLOBALS['mysqli'] = $m;
require_once $root . '/vendor/autoload.php';
require_once $root . '/functions.php';
require_once $root . '/includes/security_policy.php';
mysqli_query($m, "INSERT INTO settings (company_id) SELECT 1 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
mysqli_query($m, "UPDATE settings SET config_login_key_required = 0, config_timezone = 'UTC' WHERE company_id = 1");
mysqli_query($m, "DELETE FROM users WHERE user_email IN ('mm1@example.test','mm2@example.test')");
$mkU = function (string $email, int $force, string $created = 'NOW()') use ($m): int {
    mysqli_query($m, "INSERT INTO users SET user_name='" . explode('@', $email)[0] . "', user_email='$email', user_type=1, user_status=1, user_role_id=3, user_auth_method='local', user_token='', user_created_at=$created, user_password='" . password_hash('Agent-Pass-1234!', PASSWORD_DEFAULT) . "'");
    $id = (int) mysqli_insert_id($m);
    mysqli_query($m, "DELETE FROM user_settings WHERE user_id = $id"); mysqli_query($m, "INSERT INTO user_settings SET user_id=$id, user_config_force_mfa=$force");
    return $id;
};
$u1 = $mkU('mm1@example.test', 1);
[$port] = itrtStartServer('', [], $root);
$jar = tempnam(sys_get_temp_dir(), 'jar');
$c = function (string $path, ?array $post = null, array $hdr = []) use ($port, $jar): array {
    $ch = curl_init("http://127.0.0.1:$port$path");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_TIMEOUT => 60, CURLOPT_HTTPHEADER => $hdr]);
    if ($post !== null) { curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post)); }
    $raw = (string) curl_exec($ch); $hl = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $r = ['code' => (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'headers' => substr($raw, 0, $hl), 'body' => substr($raw, $hl)];
    curl_close($ch);
    return $r;
};
$loc = fn(array $r) => preg_match('/^Location: (.*)$/mi', $r['headers'], $x) ? trim($x[1]) : '';
// A. top-nav sign-out of a blocked agent
$c('/login.php');
$c('/login.php', ['login' => 1, 'email' => 'mm1@example.test', 'password' => 'Agent-Pass-1234!']);
$page = $c('/agent/user/user_details.php');
preg_match_all('#href="([^"]*logout[^"]*)"#', $page['body'], $lm);
$links = array_map('html_entity_decode', $lm[1] ?? []);
itrtOk($page['code'] === 200 && $links !== [], 'A: the blocked agent opens an account page (HTTP ' . $page['code'] . ') with ' . count($links) . ' sign-out link(s)');
itrtOk($links !== [] && count(array_filter($links, fn($l) => !str_starts_with($l, '/agent/user/post.php'))) === 0, 'A: every sign-out link there targets /agent/user/post.php (' . implode(' | ', array_map(fn($l) => preg_replace('/csrf_token=\w+/', 'csrf_token=…', $l), $links)) . ')');
$out = $c($links[0] ?? '/agent/user/post.php?logout', null, ["Referer: http://127.0.0.1:$port/agent/user/user_details.php"]);
$after = $c('/agent/user/user_details.php');
itrtOk($after['code'] === 302 && str_contains($loc($after), 'login'), 'A: after clicking the top-nav link the session is gone (' . $after['code'] . ' ' . $loc($after) . ')');
@unlink($jar);

// B. confirmation form action outside DOCUMENT_ROOT
$tmp0 = tempnam(sys_get_temp_dir(), 'lo'); $tmp = $tmp0 . '.php';   // IT-RT9: both files are removed (the base file used to leak)
register_shutdown_function(static function () use ($tmp0, $tmp): void { @unlink($tmp); @unlink($tmp0); });
file_put_contents($tmp, '<?php require ' . var_export($root . '/vendor/autoload.php', true) . '; require ' . var_export($root . '/functions.php', true) . '; $_SESSION = ["csrf_token" => "tok"]; logoutConfirmPage();');
$run = function (array $server) use ($tmp, $root): string {
    $env = ['PHP_INI_SCAN_DIR' => (string) getenv('PHP_INI_SCAN_DIR'), 'PATH' => (string) getenv('PATH')] + [];
    $code = 'foreach (json_decode(' . var_export(json_encode($server), true) . ', true) as $k => $v) { $_SERVER[$k] = $v; } require ' . var_export($tmp, true) . ';';
    $p = proc_open([PHP_BINARY, '-d', 'mysqli.default_socket=' . ini_get('mysqli.default_socket'), '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $env);
    $out = (string) stream_get_contents($pipes[1]); fclose($pipes[1]); fclose($pipes[2]); proc_close($p);
    return $out;
};
$o = $run(['SCRIPT_FILENAME' => '/opt/rivetit/agent/post.php', 'DOCUMENT_ROOT' => '/var/www/other', 'SCRIPT_NAME' => '/rivetit/agent/post.php']);
preg_match('/<form method=post action="([^"]*)"/', $o, $am);
itrtOk(($am[1] ?? '') === '/rivetit/agent/post.php', "B: Apache Alias layout: the form posts to SCRIPT_NAME (action '" . ($am[1] ?? '-') . "'; was /login.php)");
$o = $run(['SCRIPT_FILENAME' => '/opt/x/agent/post.php', 'DOCUMENT_ROOT' => '/var/www/other', 'SCRIPT_NAME' => '//evil.example/x']);
preg_match('/<form method=post action="([^"]*)"/', $o, $am);
itrtOk(($am[1] ?? '') === '/agent/post.php', "B: an unusable SCRIPT_NAME falls back to a fixed handler, never /login.php (action '" . ($am[1] ?? '-') . "')");
@unlink($tmp);

// C. grace end in the company zone, whatever PHP's zone is
mysqli_query($m, "UPDATE settings SET config_timezone = 'UTC' WHERE company_id = 1");
$setPolicy = function (string $policy, int $graceDays) use ($m): void {
    foreach (['mfa_policy' => $policy, 'mfa_grace_days' => (string) $graceDays, 'mfa_policy_since' => '2020-01-01 00:00:00'] as $k => $v) {
        $e = mysqli_real_escape_string($m, $v);
        mysqli_query($m, "UPDATE security_settings SET setting_value = '$e' WHERE setting_key = '$k'");
        if (mysqli_affected_rows($m) < 1) { mysqli_query($m, "INSERT INTO security_settings SET setting_key = '$k', setting_value = '$e' ON DUPLICATE KEY UPDATE setting_value = '$e'"); }
    }
    secSettingsAll($m, true);
};
$u2 = $mkU('mm2@example.test', 0, "UTC_TIMESTAMP() - INTERVAL 1 HOUR");   // a policy-covered account created one hour ago (company zone UTC)
$setPolicy('all', 0);
$states = [];
foreach (['America/Chicago', 'Asia/Tokyo', 'UTC'] as $z) {
    date_default_timezone_set($z);
    $states[$z] = secMfaEnforcementState($m, $u2)['blocked'];
}
itrtOk($states === ['America/Chicago' => true, 'Asia/Tokyo' => true, 'UTC' => true], 'C: policy "all", 0 grace days, account created 1 h ago: blocked under every PHP zone ' . json_encode($states));
$setPolicy('all', 1);
$states = [];
foreach (['America/Chicago', 'Asia/Tokyo', 'UTC'] as $z) { date_default_timezone_set($z); $st = secMfaEnforcementState($m, $u2); $states[$z] = [$st['in_grace'], (int) $st['grace_ends']]; }
itrtOk(count(array_unique(array_map('json_encode', $states))) === 1 && $states['UTC'][0] === true, 'C: with 1 grace day the grace end is the same instant under every PHP zone');
$setPolicy('off', 0);
mysqli_query($m, "DELETE FROM user_settings WHERE user_id IN ($u1,$u2)"); mysqli_query($m, "DELETE FROM users WHERE user_id IN ($u1,$u2)");
itrtDone();
