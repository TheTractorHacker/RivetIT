<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/*
 * IT-RT14: SetupDiskBudget without the posix extension must not use the shared "rivetit-setup-u" lock directory (no owner check possible): it falls back to the
 * free-space floor alone. Run it as: php -d disable_functions=posix_geteuid,posix_kill tests/it_rt14_setup_lock_noposix.php   (the test re-executes itself that way).
 * BEFORE: RIVETIT_RT14_BASE_ROOT=<dir with setup/setup_functions.php of 02be8df52>.
 */
if (function_exists('posix_geteuid')) {
    $cmd = escapeshellarg(PHP_BINARY) . ' -d disable_functions=posix_geteuid,posix_kill ' . escapeshellarg(__FILE__);
    passthru($cmd, $rc); exit($rc);
}
$root = getenv('RIVETIT_RT14_BASE_ROOT') ?: dirname(__DIR__);
require_once $root . '/setup/setup_functions.php';
$fail = 0; $ok = function (bool $c, string $l) use (&$fail): void { echo ($c ? 'ok    ' : 'FAIL  ') . $l . "\n"; if (!$c) { $fail++; } };
$tmp = '/tmp/rt14B_lock_' . bin2hex(random_bytes(4)); mkdir($tmp, 0700);
register_shutdown_function(static function () use ($tmp): void { foreach (glob($tmp . '/*/*') ?: [] as $f) { @unlink($f); } foreach (glob($tmp . '/*') ?: [] as $d) { @rmdir($d); } @rmdir($tmp); });
$b = new SetupDiskBudget($tmp, 1 << 30, 1024);
$r = null; for ($i = 0; $i < 8; $i++) { $r = $b->account(8 * 1024 * 1024) ?? $r; }
$ok($r === null, 'accounting works without posix (no refusal)');
$ok(!is_dir($tmp . '/rivetit-setup-u'), 'no shared "rivetit-setup-u" directory was created without posix');
$ok(glob($tmp . '/rivetit-setup-*') === [], 'no lock directory at all');
echo $fail === 0 ? "ALL OK\n" : "$fail FAILED\n"; exit($fail === 0 ? 0 : 1);
