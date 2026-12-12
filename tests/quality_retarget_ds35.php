<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/* IT-DS-35: the stored QMS secret is dropped when the address moves to another origin. No DB. */
$root = dirname(__DIR__);
require_once $root . '/src/Quality/QmsUrl.php';
require_once $root . '/includes/quality_retarget.php';
$f = 0; $ok = function (bool $c, string $m) use (&$f) { echo ($c ? 'PASS  ' : 'FAIL  ') . $m . "\n"; if (!$c) { $f++; } };
$a = 'https://qms.example.com';
$ok(qualityConnectionRetargeted($a, '', 'https://attacker.example', '') === true, 'new origin -> secret must be re-entered');
$ok(qualityConnectionRetargeted($a, '', $a, '') === false, 'same address keeps the secret');
$ok(qualityConnectionRetargeted($a, '', 'https://QMS.example.com/', '') === false, 'same origin (case/path) keeps the secret');
$ok(qualityConnectionRetargeted($a, '', $a, 'https://qms.example.com/api/v1/oauth/token') === false, 'same-origin token address keeps the secret');
$ok(qualityConnectionRetargeted($a, '', $a, 'https://attacker.example/tok') === true, 'token address on another origin -> re-enter');
$ok(qualityConnectionRetargeted('', '', $a, '') === true, 'address set where there was none -> re-enter');
$ok(qualityConnectionRetargeted($a, '', '', '') === false, 'address cleared sends nothing anywhere');
exit($f ? 1 : 0);
