<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
require_once __DIR__ . '/support/redis_isolation.php';   // RR2-3: never reach the live Redis from a child process
/*
 * IT-DS-16/17/79/80/81/82/83: admin/post/users.php, run as child processes against a SCRATCH database.
 *   DSC_DB=... DSC_USER=... DSC_PASS=... php tests/admin_users_ds16_83.php        (needs a full vendor/: run it from a copy that has one)
 * Writes a temporary config.php in the worktree root and removes it at the end.
 */
$root = dirname(__DIR__);
if (($argv[1] ?? '') === 'child') {
    $sc = json_decode((string) base64_decode($argv[2]), true);
    chdir($root . '/admin');
    require_once $root . '/config.php';
    require_once $root . '/functions.php';
    define('FROM_POST_HANDLER', true);
    $_SESSION = ['csrf_token' => 'tok'];
    $session_user_id = $sc['actor']; $session_name = 'Actor'; $session_ip = '127.0.0.1'; $session_user_agent = 'cli'; $session_is_admin = true;
    $_POST = $sc['post'] ?? []; $_GET = $sc['get'] ?? [];
    if ($_POST) { $_POST['csrf_token'] = 'tok'; } if ($_GET) { $_GET['csrf_token'] = 'tok'; }
    $_SERVER['HTTP_REFERER'] = '/admin/users.php';
    require $root . '/admin/post/users.php';
    exit(0);
}
$db = getenv('DSC_DB') ?: ''; $user = getenv('DSC_USER') ?: ''; $pass = getenv('DSC_PASS') ?: '';
if (!str_contains($db, 'scratch') || $user === '') { fwrite(STDERR, "Refusing: need a scratch database.\n"); exit(1); }
if (file_exists("$root/config.php")) { fwrite(STDERR, "Refusing: config.php exists in the worktree.\n"); exit(1); }
file_put_contents("$root/config.php", "<?php\n\$dbhost='localhost';\n\$dbusername=" . var_export($user, true) . ";\n\$dbpassword=" . var_export($pass, true) . ";\n\$database=" . var_export($db, true) . ";\n\$mysqli=mysqli_connect(\$dbhost,\$dbusername,\$dbpassword,\$database);\n\$config_https_only=FALSE;\n\$config_base_url='localhost';\n");
register_shutdown_function(fn() => @unlink("$root/config.php"));
$m = mysqli_connect('localhost', $user, $pass, $db);
$q = fn(string $s) => mysqli_query($m, $s);
$val = fn(string $s) => (mysqli_fetch_row($q($s))[0] ?? null);
$run = function (array $sc) use ($root): string {
    $cmd = sprintf('php %s child %s 2>&1', escapeshellarg(__FILE__), escapeshellarg(base64_encode(json_encode($sc))));
    return (string) shell_exec($cmd);
};
$fails = 0; $ok = function (bool $c, string $msg) use (&$fails) { echo ($c ? 'PASS  ' : 'FAIL  ') . $msg . "\n"; if (!$c) { $fails++; } };

$sfx = bin2hex(random_bytes(3));   // unique e-mails so a re-run on the same scratch DB works
$q("INSERT INTO user_roles SET role_name = 'T', role_type = 1, role_is_admin = 0");
$role = (int) mysqli_insert_id($m);
$q("INSERT INTO clients SET client_currency_code = 'USD', client_net_terms = 30, client_name = 'ActiveCo'");           $cActive = (int) mysqli_insert_id($m);
$q("INSERT INTO clients SET client_currency_code = 'USD', client_net_terms = 30, client_name = 'ArchivedCo', client_archived_at = NOW()"); $cArch = (int) mysqli_insert_id($m);
$mkUser = function (string $name, string $email) use ($q, $m, $role): int {
    $q("INSERT INTO users SET user_name = '$name', user_email = '$email', user_password = 'x', user_role_id = $role, user_type = 1, user_status = 1");
    return (int) mysqli_insert_id($m);
};
$actor = $mkUser('Actor', "actor-$sfx@example.test");
$bob = $mkUser('Bob', "bob-$sfx@example.test");
$other = $mkUser('Other', "other-$sfx@example.test");
$edit = fn(int $uid, array $extra = []) => ['actor' => $actor, 'post' => array_merge(['edit_user' => '1', 'user_id' => $uid, 'name' => 'Bob', 'email' => "bob-$sfx@example.test", 'role' => $role, 'new_password' => ''], $extra)];

// 16: a grant for an archived department survives an edit that posts no departments
$q("INSERT INTO user_client_permissions SET user_id = $bob, client_id = $cArch");
$run($edit($bob));
$ok((int) $val("SELECT COUNT(*) FROM user_client_permissions WHERE user_id = $bob AND client_id = $cArch") === 1, 'IT-DS-16: grant on an archived department kept after an edit');
$q("INSERT INTO user_client_permissions SET user_id = $bob, client_id = $cActive");
$run($edit($bob));
$ok((int) $val("SELECT COUNT(*) FROM user_client_permissions WHERE user_id = $bob AND client_id = $cActive") === 0, 'a visible (active) department that is unticked is still removed');

// 79: a colliding e-mail changes nothing
$q("DELETE FROM user_client_permissions WHERE user_id = $bob"); $q("INSERT INTO user_client_permissions SET user_id = $bob, client_id = $cActive");
$run($edit($bob, ['email' => "other-$sfx@example.test", 'clients' => []]));
$ok((int) $val("SELECT COUNT(*) FROM user_client_permissions WHERE user_id = $bob AND client_id = $cActive") === 1, 'IT-DS-79: duplicate e-mail aborts before department access is rewritten');

// 80: an admin cannot set their own password / disable own 2FA from this form
$before = (string) $val("SELECT user_password FROM users WHERE user_id = $actor");
$run(['actor' => $actor, 'post' => ['edit_user' => '1', 'user_id' => $actor, 'name' => 'Actor', 'email' => "actor-$sfx@example.test", 'role' => $role, 'new_password' => 'Zx-9-LongEnoughPassphrase!']]);
$ok((string) $val("SELECT user_password FROM users WHERE user_id = $actor") === $before, 'IT-DS-80: own password not changed through the admin form');
$q("UPDATE users SET user_token = 'SECRETTOKEN' WHERE user_id = $actor");
$run(['actor' => $actor, 'get' => ['disable_2fa' => $actor]]);
$ok((string) $val("SELECT user_token FROM users WHERE user_id = $actor") === 'SECRETTOKEN', 'own 2FA not disabled through the admin GET link');
$run(['actor' => $actor, 'get' => ['disable_2fa' => $other]]);
$ok($val("SELECT user_token FROM users WHERE user_id = $other") === null || $val("SELECT user_token FROM users WHERE user_id = $other") === '', "another user's 2FA can still be disabled");

// 17: an admin password reset ends bearer tokens
$q("INSERT INTO api_tokens SET token_user_id = $bob, token_hash = 'h1-$sfx', token_name = 't'");
$run($edit($bob, ['new_password' => 'Zx-9-LongEnoughPassphrase!']));
$ok((int) $val("SELECT COUNT(*) FROM api_tokens WHERE token_user_id = $bob") === 0, 'IT-DS-17: api_tokens deleted on an admin password reset');

// 81 + 82: archive / restore
$ob = $mkUser("O\\'Brien", "ob-$sfx@example.test");
$q("INSERT INTO remember_tokens SET remember_token_user_id = $ob, remember_token_token = 'a'");
$q("INSERT INTO user_passkeys SET passkey_user_id = $ob, passkey_credential_id = 'c', passkey_public_key = 'k'");
$q("UPDATE users SET user_sso_issuer = 'https://i', user_sso_subject = 's' WHERE user_id = $ob");
$run(['actor' => $actor, 'post' => ['archive_user' => '1', 'user_id' => $ob, 'ticket_assign' => 0]]);
$ok((string) $val("SELECT user_name FROM users WHERE user_id = $ob") === "O'Brien (archived)", "IT-DS-81: archive stores O'Brien once-escaped (got " . $val("SELECT user_name FROM users WHERE user_id = $ob") . ')');
$ok((int) $val("SELECT COUNT(*) FROM user_passkeys WHERE passkey_user_id = $ob") === 0 && (int) $val("SELECT COUNT(*) FROM remember_tokens WHERE remember_token_user_id = $ob") === 0 && $val("SELECT user_sso_issuer FROM users WHERE user_id = $ob") === null, 'IT-DS-82: archive removes passkeys, remember-me tokens and the SSO link');
$run(['actor' => $actor, 'post' => ['restore_user' => '1', 'user_id' => $ob, 'new_password' => '', 'role' => $role]]);
$ok((string) $val("SELECT user_name FROM users WHERE user_id = $ob") === "O'Brien", 'IT-DS-81: restore gives the original name back');

// 83: CSV formula guard
$q("UPDATE users SET user_name = '=HYPERLINK(\"x\")' WHERE user_id = $other");
$csv = $run(['actor' => $actor, 'post' => ['export_users_csv' => '1']]);
$ok(str_contains($csv, "'=HYPERLINK") && !preg_match('/(^|\n)"?=HYPERLINK/', $csv), 'IT-DS-83: formula in a name is neutralised in the CSV');
exit($fails ? 1 : 0);
