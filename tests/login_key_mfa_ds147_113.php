<?php
declare(strict_types=1);
/* IT-DS-147 (login key on API/passkey) and IT-DS-113 (unreadable seed fails closed on the web login). No DB. */
$root = dirname(__DIR__);
require_once $root . '/includes/security_policy.php';
$f = 0; $ok = function (bool $c, string $m) use (&$f) { echo ($c ? 'PASS  ' : 'FAIL  ') . $m . "\n"; if (!$c) { $f++; } };
$GLOBALS['config_login_key_required'] = 0; $GLOBALS['config_login_key_secret'] = '';
$ok(secLoginKeyAllows(null) === true, 'key not required: everyone passes');
$GLOBALS['config_login_key_required'] = 1; $GLOBALS['config_login_key_secret'] = 'S3cret';
$ok(secLoginKeyAllows(null) === false && secLoginKeyAllows('') === false && secLoginKeyAllows('wrong') === false, 'key required: none/empty/wrong refused');
$ok(secLoginKeyAllows('S3cret') === true, 'key required: the right key passes');
$GLOBALS['config_login_key_secret'] = '';
$ok(secLoginKeyAllows('') === false && secLoginKeyAllows('x') === false, 'required key with an empty stored secret fails closed');
unset($_SERVER['HTTP_X_LOGIN_KEY'], $_GET['key']);
$ok(secLoginKeyFromRequest([]) === null, 'no key sent -> null');
$_GET['key'] = 'q'; $ok(secLoginKeyFromRequest([]) === 'q', '?key= read');
$ok(secLoginKeyFromRequest(['login_key' => 'b']) === 'b', 'body login_key beats ?key=');
$_SERVER['HTTP_X_LOGIN_KEY'] = 'h'; $ok(secLoginKeyFromRequest(['login_key' => 'b']) === 'h', 'header beats body');
// wiring (static): every sign-in entry point calls the check before it looks at a password / assertion
$api = (string) file_get_contents($root . '/api/v1/auth.php');
$ok(substr_count($api, 'secLoginKeyAllows(') === 3, 'api/v1/auth.php: passkey begin, passkey complete and password login all check the key');
$pwPos = strpos($api, "// ── Password login"); $ok($pwPos !== false && strpos($api, 'secLoginKeyAllows', $pwPos) < strpos($api, "\$esc_user = mysqli_real_escape_string", $pwPos), 'password login: key checked before the user lookup');
foreach (['passkey_auth_begin.php', 'passkey_auth_complete.php'] as $w) { $ok(str_contains((string) file_get_contents("$root/$w"), 'secLoginKeyAllows('), "$w checks the login key"); }
$ok(str_contains((string) file_get_contents($root . '/js/webauthn_signin.js'), 'keyQuery()'), 'passkey JS forwards ?key=');
$lg = (string) file_get_contents($root . '/login.php');
$ok(preg_match('/empty\(\$token\) && \(string\) \(\$selectedRow\[\'user_token\'\] \?\? \'\'\) !== \'\'\) \{[^}]*redirect\(\)/s', $lg) === 1, 'login.php: stored seed that decrypts to nothing -> sign-in refused (not "no MFA")');
exit($f ? 1 : 0);
