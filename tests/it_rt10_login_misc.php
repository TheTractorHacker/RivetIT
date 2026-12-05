<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT10 lane A: login.php security e-mails go to the RAW address (the queue binds it as a parameter); the shared login:ip bucket does not lock out a recognised address.
 * Source-level; no DB (the behavioural counterparts are in tests/it_rt9_lane_a.php on a scratch DB, which could not be run in this session). */
$root = dirname(__DIR__);
$login = (string) file_get_contents($root . '/login.php');
$rg = (string) file_get_contents($root . '/includes/redis_guards.php');
$ok = true;
$chk = function (bool $c, string $m) use (&$ok): void { echo ($c ? 'PASS  ' : 'FAIL  ') . $m . "\n"; if (!$c) { $ok = false; } };
$chk(!str_contains($login, "'recipient'      => \$user_email,"), 'G1: no security e-mail is addressed to the SQL-escaped $user_email');
$chk(substr_count($login, "'recipient'      => (string) \$selectedRow['user_email'],") === 3, 'G2: the three security e-mails use the raw address');
$chk((bool) preg_match("~if \(!\\\$byIp\['allowed'\] && !\(\\\$email !== '' && rivetLoginRecognisedIp\(\\\$email, \\\$rawIp\)\)\)~", $rg), 'G3: a recognised address is not refused by login:ip');
echo $ok ? "ALL PASS\n" : "FAILED\n";
exit($ok ? 0 : 1);
