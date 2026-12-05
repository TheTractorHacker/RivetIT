<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT IT-DELTA-3 (IT-DS-4): enable_mfa with the TOTP of an EMPTY secret is refused; enrolment needs a server-made seed, the password, and the current factor when already enrolled. No DB. */
require __DIR__ . '/dsF_lib.php';
$root = dirname(__DIR__);
require $root . '/includes/mfa_enrol_guard.php';
require_once $root . '/plugins/totp/totp.php';
$seed = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';   // 32 base32 chars
// the PoC: no pending seed in the session (empty string), attacker supplies the code computable for an empty secret
dsF_ok(mfaEnrolRefusal('', true, false, true, true) === 'no_pending_seed', 'empty pending seed refused (the empty-secret TOTP PoC)');
dsF_ok(mfaEnrolRefusal('abc', false, false, false, false) === 'no_pending_seed', 'a short / non-base32 seed refused');
dsF_ok(mfaEnrolRefusal($seed, true, false, true, true) === 'current_factor_required', 're-enrolling needs the current factor');
dsF_ok(mfaEnrolRefusal($seed, false, false, true, false) === 'password_required', 'a local-password account must confirm the password');
dsF_ok(mfaEnrolRefusal($seed, true, true, true, true) === null && mfaEnrolRefusal($seed, false, false, false, false) === null, 'legitimate enrolment / re-enrolment passes');
$src = (string) file_get_contents($root . '/agent/user/post/profile.php');
$pos = strpos($src, 'mfaEnrolRefusal(');
dsF_ok($pos !== false && $pos < strpos($src, 'TokenAuth6238::verify($token, $verify_code)', $pos) && str_contains($src, "unset(\$_SESSION['mfa_token'])"), 'profile.php runs the refusal before the TOTP verify and drops a bad pending seed');
dsF_done();
