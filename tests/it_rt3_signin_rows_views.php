<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT3: failed sign-in rows carry the targeted account's user id (the per-account counters need it), so the views that read 'Login' rows by user must
 * read only successful sign-ins: admin/users.php "Last login" and the "never logged in" filter/count (one wrong guess made a never-used account look
 * used and showed the attacker's address), and agent/user/user_activity.php, which also lists mobile sign-ins ('Success (API)') and no longer shows
 * strangers' 'API Login / Failed' rows as the user's own activity. Real pages over php -S on the scratch config, signed in as an administrator. */
$root = dirname(__DIR__);
if (!is_file("$root/config.php") || !str_contains((string) file_get_contents("$root/config.php"), 'scratch')) { fwrite(STDERR, "Refusing: config.php must point at a scratch DB\n"); exit(2); }
$m = itrtDb();
mysqli_query($m, "INSERT IGNORE INTO user_roles SET role_id = 9001, role_name = 'ItrtAdmin', role_is_admin = 1");
mysqli_query($m, "INSERT INTO settings (company_id) SELECT 1 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
mysqli_query($m, "UPDATE settings SET config_login_key_required = 0, config_timezone = 'UTC' WHERE company_id = 1");
foreach (['adm@example.test', 'nv@example.test'] as $e) { mysqli_query($m, "DELETE FROM users WHERE user_email = '$e'"); }
mysqli_query($m, "INSERT INTO users SET user_name='adm', user_email='adm@example.test', user_type=1, user_status=1, user_role_id=9001, user_password='" . password_hash('Agent-Pass-1234!', PASSWORD_DEFAULT) . "'"); $adm = (int) mysqli_insert_id($m);
mysqli_query($m, "INSERT INTO user_settings SET user_id=$adm");
mysqli_query($m, "INSERT INTO users SET user_name='nv', user_email='nv@example.test', user_type=1, user_status=1, user_role_id=9001, user_password='x'"); $nv = (int) mysqli_insert_id($m);
mysqli_query($m, "DELETE FROM logs WHERE log_user_id IN ($adm,$nv)");
[$port] = itrtStartServer('', [], $root);
$jar = tempnam(sys_get_temp_dir(), 'jar');
$req = function (string $path, ?array $post = null, array $hdr = []) use ($port, $jar): array {
    $ch = curl_init("http://127.0.0.1:$port$path");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_TIMEOUT => 60, CURLOPT_HTTPHEADER => $hdr]);
    if ($post !== null) { curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post)); }
    $raw = (string) curl_exec($ch); $hl = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $r = ['code' => (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'headers' => substr($raw, 0, $hl), 'body' => substr($raw, $hl)];
    curl_close($ch);
    return $r;
};
$req('/login.php');
$r = $req('/login.php', ['login' => 1, 'email' => 'adm@example.test', 'password' => 'Agent-Pass-1234!']);
itrtOk($r['code'] === 302, 'administrator signs in (302): HTTP ' . $r['code']);
// an attacker's wrong guess against the never-used account, and a mobile sign-in + a stranger's failed mobile guess against the administrator
mysqli_query($m, "INSERT INTO logs SET log_type='Login', log_action='Failed', log_description='Failed login attempt', log_ip='203.0.113.99', log_user_agent='EvilBot/1.0', log_user_id=$nv");
mysqli_query($m, "INSERT INTO logs SET log_type='Login', log_action='Success (API)', log_description='x', log_ip='192.0.2.124', log_user_agent='RivetApp/1', log_user_id=$adm");
mysqli_query($m, "INSERT INTO logs SET log_type='API Login', log_action='Failed', log_description='stranger guess', log_ip='203.0.113.77', log_user_id=$adm");
$u = $req('/admin/users.php');
itrtOk($u['code'] === 200 && str_contains($u['body'], 'Never logged in'), 'users.php: the never-used account still shows "Never logged in" after a wrong guess (HTTP ' . $u['code'] . ')');
itrtOk(!str_contains($u['body'], 'EvilBot') && !str_contains($u['body'], '203.0.113.99'), "users.php: the attacker's address / agent are not shown as the last login");
$n = $req('/admin/users.php?ufilter=never');
itrtOk(str_contains($n['body'], 'nv@example.test'), 'users.php?ufilter=never still lists the account');
$a = $req('/agent/user/user_activity.php');
itrtOk($a['code'] === 200 && str_contains($a['body'], '192.0.2.124') && str_contains($a['body'], 'Mobile app'), 'user_activity: the mobile sign-in is listed, marked Mobile app (HTTP ' . $a['code'] . ')');
itrtOk(!str_contains($a['body'], '203.0.113.77') && !str_contains($a['body'], 'stranger guess'), "user_activity: a stranger's failed mobile guess is not shown as the user's own activity");
mysqli_query($m, "DELETE FROM user_settings WHERE user_id=$adm"); mysqli_query($m, "DELETE FROM users WHERE user_id IN ($adm,$nv)"); mysqli_query($m, "DELETE FROM logs WHERE log_user_id IN ($adm,$nv)"); mysqli_query($m, "DELETE FROM user_roles WHERE role_id = 9001"); @unlink($jar);
itrtDone();
