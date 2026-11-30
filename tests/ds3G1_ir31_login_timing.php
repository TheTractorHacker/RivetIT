<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/* IR31: unknown e-mail costs about one verify, like a known account. Real helper from includes/security_policy.php, real Argon2id timing. */
$root = dirname(__DIR__);
$fails = 0;
$ok = function (bool $c, string $l) use (&$fails): void { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; if (!$c) { $fails++; } };
require_once $root . '/includes/security_policy.php';
$known = secPasswordHash('correct horse battery staple');   // a real account's stored hash (made once, outside the timed part)
$n = 4;
$time = static function (callable $f) use ($n): float { $f(); $t = microtime(true); for ($i = 0; $i < $n; $i++) { $f(); } return (microtime(true) - $t) / $n; };
$tKnown = $time(static fn () => password_verify('wrong password', $known));                 // known account, wrong password: one verify
$tUnknown = $time(static fn () => secDummyPasswordVerify('wrong password'));                // unknown e-mail
$tOld = $time(static fn () => password_verify('wrong password', secPasswordHash('dummy-timing-equaliser')));   // the inverted behaviour
printf("known %.0f ms, unknown (fixed) %.0f ms, unknown (old hash+verify) %.0f ms\n", $tKnown * 1000, $tUnknown * 1000, $tOld * 1000);
$ratio = max($tKnown, $tUnknown) / min($tKnown, $tUnknown);
$ok($ratio < 1.5, sprintf('fixed dummy verify vs known account ratio %.2f < 1.5', $ratio));
$ok($tOld / $tKnown > 1.5, 'control: the old hash-then-verify approach is measurably slower (the oracle)');
$ok(secDummyPasswordHash() === secDummyPasswordHash() && secDummyPasswordVerify('x') === false, 'one fixed hash, verify never succeeds');
$ok(!defined('PASSWORD_ARGON2ID') || password_get_info(secDummyPasswordHash())['algoName'] === 'argon2id' && !secPasswordNeedsRehash(secDummyPasswordHash()), 'dummy hash has the same algorithm and cost as the app hashes');
$login = (string) file_get_contents($root . '/login.php');
$ok(!str_contains($login, 'secPasswordHash(') && substr_count($login, 'secDummyPasswordVerify($password)') === 2, 'login.php never hashes on the request path; both equalisers use the fixed hash');
exit($fails === 0 ? 0 : 1);
