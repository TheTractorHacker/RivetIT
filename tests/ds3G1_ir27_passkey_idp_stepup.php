<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/* IR27: passkey enrolment for identity-provider accounts needs a fresh sign-in. Real helper; handler wiring checked in source. No DB. */
$root = dirname(__DIR__);
$fails = 0;
$ok = function (bool $c, string $l) use (&$fails): void { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; if (!$c) { $fails++; } };
require_once $root . '/includes/reauth_throttle.php';
$now = 1_800_000_000;
$ok(passkeyEnrolFreshSignIn(['agent_auth_time' => $now - 30], $now) === true, 'sign-in 30 s ago: allowed');
$ok(passkeyEnrolFreshSignIn(['agent_auth_time' => $now - 600], $now) === true, 'exactly at the window edge: allowed');
$ok(passkeyEnrolFreshSignIn(['agent_auth_time' => $now - 601], $now) === false, 'sign-in 601 s ago: refused (stolen live session)');
$ok(passkeyEnrolFreshSignIn(['agent_auth_time' => $now - 86400], $now) === false, 'day-old session: refused');
$ok(passkeyEnrolFreshSignIn([], $now) === false && passkeyEnrolFreshSignIn(['agent_auth_time' => 0], $now) === false, 'no sign-in stamp: refused');
$ok(passkeyEnrolFreshSignIn(['agent_auth_time' => $now + 3600], $now) === false, 'a stamp in the future is not trusted');
$h = (string) file_get_contents($root . '/agent/user/passkey_enroll_start.php');
$ok(preg_match("/=== 'local'\\) \\{.*?reauthCheckPassword.*?\\} elseif \\(!passkeyEnrolFreshSignIn\\(\\\$_SESSION\\)\\) \\{.*?http_response_code\\(401\\).*?exit;/s", $h) === 1, 'handler: local accounts need the password, everyone else needs a fresh sign-in, else 401');
exit($fails === 0 ? 0 : 1);
