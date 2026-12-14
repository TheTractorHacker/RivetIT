<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT17: the wizard configures the dump filter from SELECT VERSION() (+ @@version_comment), not from the handshake string a proxy or "mariadbd --version=" rewrites.
 * BEFORE: RIVETIT_RT17_OLD_ROOT=<dir with setup/setup_functions.php of 4ec67ecea> (the new function does not exist there: FAIL). */
$root = getenv('RIVETIT_RT17_OLD_ROOT') ?: dirname(__DIR__);
$fail = 0; $ok = function (bool $c, string $l) use (&$fail): void { echo ($c ? 'ok    ' : 'FAIL  ') . $l . "\n"; if (!$c) { $fail++; } };
$src = (string) file_get_contents($root . '/setup/setup_functions.php');
preg_match('/if \(!function_exists\(\'setupServerHasPublicRole\'\)\) \{.*?\n}\n/s', $src, $m) || exit("FAIL block not found\n");
eval($m[0]);
$ok(function_exists('setupServerVersionString'), 'setupServerVersionString() exists');
if (!function_exists('setupServerVersionString')) { echo "$fail FAILED\n"; exit(1); }
$ok(setupServerVersionString('11.8.6-MariaDB-ubu2404', '8.0.30', 'mariadb.org binary distribution') === '11.8.6-MariaDB-ubu2404', 'VERSION() wins over a rewritten handshake');
$ok(setupServerVersionString('11.8.6', '8.0.30', 'mariadb.org binary distribution') === '11.8.6-MariaDB', 'a MariaDB whose VERSION() lost the word keeps it via @@version_comment');
$ok(setupServerVersionString('8.4.2', '11.8.6-MariaDB', 'MySQL Community Server - GPL') === '8.4.2', 'a MySQL server behind a MariaDB-looking handshake stays MySQL');
$ok(setupServerVersionString('', '10.11.6-MariaDB', '') === '10.11.6-MariaDB', 'unreadable VERSION(): the handshake is the fallback');
echo $fail === 0 ? "ALL OK\n" : "$fail FAILED\n"; exit($fail === 0 ? 0 : 1);
