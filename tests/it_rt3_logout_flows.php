<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT3 sign-out flows (real pages over php -S, scratch config):
 *  - a forced-MFA user past grace can sign out from the enrolment page (the link now goes through /agent/user/post.php, which the MFA gate allows);
 *  - the 'Sign out?' confirmation form posts to the script's own path, never to a path taken from the request URI (//evil.example/...%2F..%2F..%2Fagent/post.php);
 *  - logout_authorised is good for 30 seconds only;
 *  - 'Sign out everywhere' / a password change end THIS session at once (no revoked session bounced through the sign-in page carrying post.php?logout). */
$root = dirname(__DIR__);
if (!is_file("$root/config.php") || !str_contains((string) file_get_contents("$root/config.php"), 'scratch')) { fwrite(STDERR, "Refusing: config.php must point at a scratch DB\n"); exit(2); }
$m = itrtDb();
$GLOBALS['mysqli'] = $m;
// logoutRequestAuthorised() expiry (unit)
require_once $root . '/vendor/autoload.php'; require_once $root . '/config.php'; require_once $root . '/functions.php';
$_POST = []; $_GET = []; $_SESSION = ['csrf_token' => 'tok', 'logout_authorised' => time()];
itrtOk(logoutRequestAuthorised() === true && !isset($_SESSION['logout_authorised']), 'logout_authorised: a fresh mark is accepted once and consumed');
$_SESSION = ['csrf_token' => 'tok', 'logout_authorised' => time() - 120];
itrtOk(logoutRequestAuthorised() === false && !isset($_SESSION['logout_authorised']), 'logout_authorised: a 2-minute-old mark is refused (and dropped)');
$_SESSION = ['csrf_token' => 'tok', 'logout_authorised' => 1];
itrtOk(logoutRequestAuthorised() === false, 'logout_authorised: a legacy boolean-style value is refused');
$_SESSION = ['csrf_token' => 'tok']; $_GET['csrf_token'] = 'tok';
itrtOk(logoutRequestAuthorised() === true, 'a request with the CSRF token is still authorised');

mysqli_query($m, "INSERT INTO settings (company_id) SELECT 1 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
mysqli_query($m, "UPDATE settings SET config_login_key_required = 0, config_timezone = 'UTC' WHERE company_id = 1");
foreach (['lo1@example.test', 'lo2@example.test'] as $e) { mysqli_query($m, "DELETE FROM users WHERE user_email = '$e'"); }
$mkU = function (string $email, int $force) use ($m): int {
    mysqli_query($m, "INSERT INTO users SET user_name='" . explode('@', $email)[0] . "', user_email='$email', user_type=1, user_status=1, user_role_id=3, user_auth_method='local', user_token='', user_password='" . password_hash('Agent-Pass-1234!', PASSWORD_DEFAULT) . "'");
    $id = (int) mysqli_insert_id($m);
    mysqli_query($m, "DELETE FROM user_settings WHERE user_id = $id"); mysqli_query($m, "INSERT INTO user_settings SET user_id=$id, user_config_force_mfa=$force");
    return $id;
};
$u1 = $mkU('lo1@example.test', 1); $u2 = $mkU('lo2@example.test', 0);
[$port] = itrtStartServer('', [], $root);
$client = function () use ($port) {
    $jar = tempnam(sys_get_temp_dir(), 'jar');
    return [$jar, function (string $path, ?array $post = null, array $hdr = [], bool $asIs = false) use ($port, $jar): array {
        $ch = curl_init("http://127.0.0.1:$port$path");
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_TIMEOUT => 60, CURLOPT_HTTPHEADER => $hdr, CURLOPT_PATH_AS_IS => $asIs]);
        if ($post !== null) { curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post)); }
        $raw = (string) curl_exec($ch); $hl = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $r = ['code' => (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'headers' => substr($raw, 0, $hl), 'body' => substr($raw, $hl)];
        curl_close($ch);
        return $r;
    }];
};
$loc = fn(array $r) => preg_match('/^Location: (.*)$/mi', $r['headers'], $x) ? trim($x[1]) : '';
$csrf = fn(array $r) => preg_match('/name="csrf_token" value="([^"]+)"/', $r['body'], $x) ? $x[1] : (preg_match('/csrf_token=([0-9A-Za-z]+)/', $r['body'], $y) ? $y[1] : '');

// ---- forced-MFA user signs out from the enrolment page ----
[$jar1, $c1] = $client();
$c1('/login.php');
$r = $c1('/login.php', ['login' => 1, 'email' => 'lo1@example.test', 'password' => 'Agent-Pass-1234!']);
$page = $c1('/agent/user/mfa_enforcement.php');
preg_match('#href="([^"]*logout[^"]*)"#', $page['body'], $lm);
$href = html_entity_decode($lm[1] ?? '');
itrtOk($page['code'] === 200 && str_contains($href, '/agent/user/post.php?logout'), "the enrolment page's sign-out link goes through /agent/user/post.php ($href)");
$out = $c1($href, null, ["Referer: http://127.0.0.1:$port/agent/user/mfa_enforcement.php"]);
itrtOk($out['code'] === 302 && str_contains($loc($out), 'login.php'), 'clicking it signs out (302 ' . $loc($out) . ')');
$after = $c1('/agent/user/mfa_enforcement.php');
itrtOk($after['code'] === 302 && str_contains($loc($after), 'login'), 'the session is gone afterwards (' . $after['code'] . ' ' . $loc($after) . ')');

// ---- confirmation form action ----
[$jar2, $c2] = $client();
$c2('/login.php');
$r = $c2('/login.php', ['login' => 1, 'email' => 'lo2@example.test', 'password' => 'Agent-Pass-1234!']);
itrtOk($r['code'] === 302, 'second agent signs in');
$bare = $c2('/agent/post.php?logout');
preg_match('/<form method=post action="([^"]*)"/', $bare['body'], $am);
itrtOk(($am[1] ?? '') === '/agent/post.php', "confirmation form action is the script's own path (" . ($am[1] ?? '-') . ')');
$evil = $c2('//evil.example/x%2F..%2F..%2Fagent/post.php?logout', null, [], true);
preg_match('/<form method=post action="([^"]*)"/', $evil['body'], $em);
itrtOk(!str_contains((string) ($em[1] ?? ''), 'evil') && !str_starts_with((string) ($em[1] ?? ''), '//'), "the //evil.example request no longer yields a form that posts there (action: '" . ($em[1] ?? '-') . "', HTTP " . $evil['code'] . ')');

// ---- sign out everywhere ends this session immediately ----
$tokPage = $c2('/agent/user/user_security.php');
$tok = $csrf($tokPage);
itrtOk($tok !== '', 'security page carries a CSRF token (HTTP ' . $tokPage['code'] . ')');
$ref = ["Referer: http://127.0.0.1:$port/agent/user/user_security.php"];
$so = $c2('/agent/user/post.php', ['sign_out_everywhere' => 1, 'csrf_token' => $tok], $ref);
itrtOk($so['code'] === 302 && str_contains($loc($so), 'login.php') && !str_contains($loc($so), 'logout'), 'sign out everywhere: 302 straight to the sign-in page (' . $loc($so) . ')');
$next = $c2('/agent/user/user_security.php');
$nl = $loc($next);
$lv = [];
parse_str((string) parse_url($nl, PHP_URL_QUERY), $lv);
$decoded = isset($lv['last_visited']) ? (string) base64_decode((string) $lv['last_visited']) : '';
itrtOk($next['code'] === 302 && !str_contains($decoded, 'logout'), "the next request does not carry a sign-out URL as last_visited ('$decoded')");
foreach ([$jar1, $jar2] as $j) { @unlink($j); }
mysqli_query($m, "DELETE FROM user_settings WHERE user_id IN ($u1,$u2)"); mysqli_query($m, "DELETE FROM users WHERE user_id IN ($u1,$u2)");
itrtDone();
