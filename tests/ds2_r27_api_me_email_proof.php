<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/* IT-DS-twin-R27: PUT /api/v1/me needs the current password (and MFA code when on) to change the sign-in e-mail, not only the password (IT-DS-110). Static. */
$me = (string) file_get_contents(dirname(__DIR__) . '/api/v1/me.php');
$fails = 0;
$ok = function (bool $c, string $l) use (&$fails): void { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; if (!$c) { $fails++; } };
$ok(str_contains($me, 'if ($new_pass || $email_changed) {'), 'the proof block runs for a password OR e-mail change');
$blk = substr($me, (int) strpos($me, 'if ($new_pass || $email_changed) {'), 2600);
$ok(str_contains($blk, 'password_verify($cur_pass') && str_contains($blk, 'TokenAuth6238::verifyOnce') && str_contains($blk, 'apiAccountProofLocked'), 'password, MFA code and the attempt lock are all required inside it');
$ok(strpos($me, 'if ($new_pass || $email_changed) {') < strpos($me, 'UPDATE users SET $set'), 'the proof comes before the UPDATE');
exit($fails === 0 ? 0 : 1);
