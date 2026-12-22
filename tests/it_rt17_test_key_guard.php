<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/*
 * IT-RT17 lane C: a database test run must name its OWN scratch key file. KeyStore falls back to the host's live /etc/rivetit/keys.json when RIVETIT_KEYFILE is unset, so a scratch install
 * read or wrote settings under the live key. tests/support/test_bootstrap.php (every PHP test) and test_env.sh (every shell test) now refuse (exit 2) a run that sets RIVETIT_TEST_DB (or DSC_SOCK)
 * without RIVETIT_KEYFILE, or with it pointing at the live location in any spelling. Each case is a child process that requires the bootstrap with a stripped environment.
 * The key file is never opened.
 */
$root = dirname(__DIR__);
$fail = 0;
$ok = function (bool $c, string $m) use (&$fail): void { echo ($c ? 'PASS ' : 'FAIL ') . $m . "\n"; if (!$c) { $fail++; } };
$phpRun = function (array $env) use ($root): array {
    $env += ['PATH' => (string) getenv('PATH'), 'RIVETIT_REDIS_PORT' => '1'];
    $p = proc_open([PHP_BINARY, '-r', 'require ' . var_export($root . '/tests/support/test_bootstrap.php', true) . '; echo "BOOT-OK";'], [['file', '/dev/null', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, sys_get_temp_dir(), $env);
    $o = stream_get_contents($pipes[1]); $e = stream_get_contents($pipes[2]); return [proc_close($p), $o, $e];
};
$shRun = function (array $env) use ($root): array {
    $env += ['PATH' => (string) getenv('PATH')];
    $p = proc_open(['bash', '-c', '. ' . escapeshellarg($root . '/tests/support/test_env.sh') . '; echo SH-OK'], [['file', '/dev/null', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, sys_get_temp_dir(), $env);
    $o = stream_get_contents($pipes[1]); $e = stream_get_contents($pipes[2]); return [proc_close($p), $o, $e];
};
$sock = '/nonexistent/rt17-private.sock';          // a path that does not exist is not "the host's server" (the DB guard lets it through)
$scratch = sys_get_temp_dir() . '/rt17-keyguard-' . bin2hex(random_bytes(4)) . '.json';
$base = ['RIVETIT_TEST_DB' => '1', 'RIVETIT_TEST_DB_SOCK' => $sock];

[$rc, $o, $e] = $phpRun($base);
$ok($rc === 2 && !str_contains($o, 'BOOT-OK') && str_contains($e, 'scratch key'), 'K1 RIVETIT_TEST_DB=1 and no RIVETIT_KEYFILE: the bootstrap refuses (exit 2)');
[$rc, $o, $e] = $phpRun(['DSC_SOCK' => $sock]);
$ok($rc === 2 && !str_contains($o, 'BOOT-OK'), 'K2 DSC_SOCK alone (the gate\'s selector) and no key: refused');
foreach (['/etc/rivetit/keys.json', '/etc/rivetit/../rivetit/keys.json', '/etc//rivetit/./keys.json', '/etc/rivetit/other.json', '/etc/rivetit'] as $i => $live) {
    [$rc, $o] = $phpRun($base + ['RIVETIT_KEYFILE' => $live]);
    $ok($rc === 2 && !str_contains($o, 'BOOT-OK'), 'K3.' . ($i + 1) . " RIVETIT_KEYFILE=$live: refused");
}
// a symlink to the live file and a relative spelling are the same file
$ln = sys_get_temp_dir() . '/rt17-keylink-' . bin2hex(random_bytes(4));
if (!file_exists('/etc/rivetit/keys.json')) {   // no live key file on this box (a link to it would dangle and cannot be resolved): the same rule, with a stand-in as "the live file"
    require_once __DIR__ . '/support/test_db_guard.php';
    $live = sys_get_temp_dir() . '/rt17-live-' . bin2hex(random_bytes(4)); mkdir($live); file_put_contents("$live/keys.json", '{}');
    $ok(@symlink("$live/keys.json", $ln) && rivetitTestKeyfileReason($ln, "$live/keys.json") !== null, 'K4 a symlink to the live key file: refused');
    @unlink($ln); @unlink("$live/keys.json"); @rmdir($live);
} elseif (@symlink('/etc/rivetit/keys.json', $ln)) {
    [$rc, $o] = $phpRun($base + ['RIVETIT_KEYFILE' => $ln]);
    $ok($rc === 2 && !str_contains($o, 'BOOT-OK'), 'K4 a symlink to the live key file: refused');
    @unlink($ln);
} else { $ok(false, 'K4 could not create the symlink'); }
[$rc, $o, $e] = $phpRun($base + ['RIVETIT_KEYFILE' => '']);
$ok($rc === 2, 'K5 an empty RIVETIT_KEYFILE counts as unset: refused');
[$rc, $o, $e] = $phpRun($base + ["RIVETIT_KEYFILE" => $scratch]);
$ok($rc === 0 && str_contains($o, 'BOOT-OK'), 'K6 an explicit scratch key path: the bootstrap starts (the file need not exist, it is never opened)');
$ok(str_contains($e, 'does not exist yet') && str_contains($e, 'keys_cli.php generate'), 'K6b IT-RT18: a scratch key path that does not exist starts the run but prints a NOTE saying how to create it');
file_put_contents($scratch, '{}'); [$rc, $o, $e] = $phpRun($base + ['RIVETIT_KEYFILE' => $scratch]); @unlink($scratch);
$ok($rc === 0 && !str_contains($e, 'does not exist yet'), 'K6c IT-RT18: an existing scratch key file prints no note');
[$rc, $o] = $phpRun(['RIVETIT_REDIS_PORT' => '1']);
$ok($rc === 0 && str_contains($o, 'BOOT-OK'), 'K7 a run that names no database is not affected (pure unit tests keep working)');
// the function itself, for the spellings that need a filesystem
$ok(rivetitTestKeyfileReason('/etc/rivetit/keys.json') !== null && rivetitTestKeyfileReason($scratch) === null && rivetitTestKeyfileReason('relative/keys.json') === null, 'K8 rivetitTestKeyfileReason: live refused, scratch and a relative path allowed');

// shell tests: test_env.sh
[$rc, $o, $e] = $shRun($base);
$ok($rc === 2 && !str_contains($o, 'SH-OK'), 'S1 test_env.sh: a database run without a key is refused');
[$rc, $o] = $shRun($base + ['RIVETIT_KEYFILE' => '/etc/rivetit/keys.json']);
$ok($rc === 2 && !str_contains($o, 'SH-OK'), 'S2 test_env.sh: the live key path is refused');
[$rc, $o] = $shRun($base + ['RIVETIT_KEYFILE' => '/etc/rivetit/../rivetit/keys.json']);
$ok($rc === 2 && !str_contains($o, 'SH-OK'), 'S3 test_env.sh: a ../ spelling of the live path is refused');
[$rc, $o] = $shRun($base + ['RIVETIT_KEYFILE' => $scratch]);
$ok($rc === 0 && str_contains($o, 'SH-OK'), 'S4 test_env.sh: a scratch key is accepted');
[$rc, $o] = $shRun([]);
$ok($rc === 0 && str_contains($o, 'SH-OK'), 'S5 test_env.sh: a run that names no database is not affected');
// this very process passed the guard, so it has a scratch key (or names no database)
$ok(!rivetitTestIsDbRun() || rivetitTestKeyfileReason((string) getenv('RIVETIT_KEYFILE')) === null, 'K9 this test run itself has an explicit scratch key');
// a child started with an explicit environment array (itrtStartServer, proc_open) gets the scratch key too: without it php -S falls back to the live key location
$kenv = rivetitTestRedisEnv();
$ok(!rivetitTestIsDbRun() || (($kenv['RIVETIT_KEYFILE'] ?? '') !== '' && $kenv['RIVETIT_KEYFILE'] === getenv('RIVETIT_KEYFILE')), 'K10 rivetitTestRedisEnv() passes RIVETIT_KEYFILE on to children');
echo $fail === 0 ? "ALL PASS\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
