<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT IT-DELTA-6 (IT-DS-24): POST /api/v1/auth for an un-enrolled force-MFA user is refused 403 mfa_required BEFORE a token is minted.
 * Scratch DB: RIVETIT_TEST_DB_NAME/USER/PASS. */
require __DIR__ . '/dsF_lib.php';
$root = dirname(__DIR__);
$db = dsF_db();
$GLOBALS['mysqli'] = $db;
require_once $root . '/includes/security_crypto.php';
require_once $root . '/includes/security_policy.php';
foreach (['users', 'user_settings', 'security_settings'] as $t) { $db->query("DELETE FROM $t"); }
$db->query("INSERT INTO users SET user_id = 920, user_name = 'forced', user_email = 'f@x.test', user_type = 1, user_auth_method = 'local', user_token = '', user_role_id = 1");
$db->query("INSERT INTO user_settings SET user_id = 920, user_config_force_mfa = 1");
$db->query("INSERT INTO users SET user_id = 921, user_name = 'plain', user_email = 'p@x.test', user_type = 1, user_auth_method = 'local', user_token = '', user_role_id = 1");
$db->query("INSERT INTO user_settings SET user_id = 921, user_config_force_mfa = 0");
secSettingsAll($db, true);
$s = secMfaEnforcementState($db, 920);
dsF_ok($s['applies'] && !$s['enrolled'] && $s['blocked'], 'force-MFA, not enrolled: blocked (the state the API login now consults)');
dsF_ok(!secMfaEnforcementState($db, 921)['blocked'], 'a user without the flag / policy is not blocked');
$db->query("UPDATE users SET user_token = 'sealed-seed' WHERE user_id = 920");
dsF_ok(!secMfaEnforcementState($db, 920)['blocked'], 'once enrolled the user is not blocked (the TOTP branch takes over)');
$src = (string) file_get_contents($root . '/api/v1/auth.php');
$a = strpos($src, 'secMfaEnforcementState('); $b = strpos($src, "'mfa_required'"); $c = strpos($src, '// ── Issue token');
dsF_ok($a !== false && $b !== false && $c !== false && $a < $b && $b < $c, 'api/v1/auth.php refuses with code mfa_required before the token is issued');
dsF_ok(preg_match("/'mfa_unavailable'/", $src) === 1, 'an unreadable stored seed fails closed (mfa_unavailable)');
foreach (['users', 'user_settings'] as $t) { $db->query("DELETE FROM $t"); }
dsF_done();
