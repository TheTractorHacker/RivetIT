<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
require_once __DIR__ . '/support/redis_isolation.php';   // RR2-3: never reach the live Redis from this process or its children
/* IT-DS-150: TOTP single-use store: replay refused, fails closed on a symlinked file or a foreign/permissive directory. No DB. */
require_once dirname(__DIR__) . '/plugins/totp/totp.php';
$f = 0; $ok = function (bool $c, string $m) use (&$f) { echo ($c ? 'PASS  ' : 'FAIL  ') . $m . "\n"; if (!$c) { $f++; } };
if (getenv('DS150_TMP') === false) {   // PHP caches sys_get_temp_dir(): re-run self with a private TMPDIR
    $t = '/tmp/dsc150_' . bin2hex(random_bytes(4)); mkdir($t, 0700);
    passthru(sprintf('DS150_TMP=%s TMPDIR=%s php %s', escapeshellarg($t), escapeshellarg($t), escapeshellarg(__FILE__)), $rc);
    shell_exec('rm -rf ' . escapeshellarg($t)); exit($rc);
}
$tmp = (string) getenv('DS150_TMP');
$secret = 'JBSWY3DPEHPK3PXP';
$code = TokenAuth6238::getTokenCode($secret);
$ok(TokenAuth6238::verifyOnce($secret, $code) === true, 'a fresh valid code is accepted once');
$ok(TokenAuth6238::verifyOnce($secret, $code) === false, 'the same code is refused the second time (replay)');
// symlinked state file: refused, and the link target is not touched
$uid = posix_geteuid(); $dir = "$tmp/rivetit_totp_replay_$uid"; $victim = "$tmp/victim.txt"; file_put_contents($victim, 'keep');
$secret2 = 'GEZDGNBVGY3TQOJQ'; 
@symlink($victim, "$dir/" . hash('sha256', $secret2));
$ok(TokenAuth6238::verifyOnce($secret2, TokenAuth6238::getTokenCode($secret2)) === false && file_get_contents($victim) === 'keep', 'symlinked state file refused, target untouched');
// permissive directory: refused
chmod($dir, 0777);
$ok(TokenAuth6238::verifyOnce('MFRGGZDFMZTWQ2LK', TokenAuth6238::getTokenCode('MFRGGZDFMZTWQ2LK')) === false, 'a group/world-writable state directory fails closed');
exit($f ? 1 : 0);
