<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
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
// IT-RT4: assert on the CALL, not a substring a comment also satisfies (passkey_auth_complete.php mentions secLoginKeyAllows() in a comment further down)
foreach (['passkey_auth_begin.php', 'passkey_auth_complete.php'] as $w) { $ok(preg_match('/^\s*if \(!secLoginKeyAllowsWeb\(secLoginKeyFromRequest\(\)\)\)/m', (string) file_get_contents("$root/$w")) === 1, "$w checks the login key (the call, not a comment)"); }
$ok(str_contains((string) file_get_contents($root . '/js/webauthn_signin.js'), 'keyQuery()'), 'passkey JS forwards ?key=');
$lg = (string) file_get_contents($root . '/login.php');
$ok(preg_match('/empty\(\$token\) && \(string\) \(\$selectedRow\[\'user_token\'\] \?\? \'\'\) !== \'\'\) \{[^}]*redirect\(\)/s', $lg) === 1, 'login.php: stored seed that decrypts to nothing -> sign-in refused (not "no MFA")');
// settings NOT loaded (no config_login_key_required global): must read the DB, never treat the gap as "not required"
unset($GLOBALS['config_login_key_required'], $GLOBALS['config_login_key_secret']);
$ok(secLoginKeyAllows('anything') === false, 'settings never loaded and no DB: fail closed');
if (getenv('RIVETIT_TEST_DB') === '1' && preg_match('/scratch|test/i', (string) getenv('RIVETIT_TEST_DB_NAME'))) {
    mysqli_report(MYSQLI_REPORT_OFF);
    $m = new mysqli('localhost', getenv('RIVETIT_TEST_DB_USER'), getenv('RIVETIT_TEST_DB_PASS'), getenv('RIVETIT_TEST_DB_NAME'));
    $m->query("SET SESSION sql_mode=''");
    $GLOBALS['mysqli'] = $m;
    $m->query("INSERT INTO settings SET company_id = 1 ON DUPLICATE KEY UPDATE company_id = 1");
    $m->query("UPDATE settings SET config_login_key_required = 1, config_login_key_secret = '' WHERE company_id = 1");
    $ok(secLoginKeyAllows('x') === false && secLoginKeyAllows(null) === false, 'settings not loaded + key required in the DB: denied');
    $m->query("UPDATE settings SET config_login_key_required = 0 WHERE company_id = 1");
    $ok(secLoginKeyAllows(null) === true, 'settings not loaded + key NOT required in the DB: allowed');
    $GLOBALS['config_login_key_required'] = 0;
    $ok(secLoginKeyAllows(null) === true, 'settings loaded + key not required: allowed');
    $GLOBALS['config_login_key_required'] = 1; $GLOBALS['config_login_key_secret'] = 'S3cret';
    $ok(secLoginKeyAllows('wrong') === false && secLoginKeyAllows('S3cret') === true, 'settings loaded + required: wrong key denied, right key allowed');
} else { echo "SKIP  DB cases (set RIVETIT_TEST_DB=1 and a scratch DB)\n"; }
exit($f ? 1 : 0);
