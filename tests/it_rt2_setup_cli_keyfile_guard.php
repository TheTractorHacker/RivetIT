<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT2: scripts/setup_cli.php never lets a scratch/test install adopt the host's LIVE key file. The CLI is only run up to the refusal
 * (it exits before it writes config.php or opens a database connection); the key-file path used is never read. No DB. */
require __DIR__ . '/dsF_lib.php';
$root = dirname(__DIR__);
require_once $root . '/includes/setup_keyfile_guard.php';
$live = '/etc/rivetit/keys.json';
dsF_ok(rivetSetupKeyfileGuard('rivetit_scratch_x', null) !== null, 'scratch DB, no key file chosen: refused');
dsF_ok(rivetSetupKeyfileGuard('rivetit_scratch_x', '') !== null, 'scratch DB, empty key file: refused');
dsF_ok(rivetSetupKeyfileGuard('rt_test', null) !== null, 'test DB, no key file chosen: refused');
dsF_ok(rivetSetupKeyfileGuard('rivetit_scratch_x', $live) !== null, 'scratch DB with the live key file named explicitly: refused');
dsF_ok(rivetSetupKeyfileGuard('rivetit_scratch_x', '/etc/rivetit/../rivetit/keys.json') !== null, '... also through ..');
dsF_ok(rivetSetupKeyfileGuard('rivetit_scratch_x', '/etc/rivetit/other.json') !== null, '... or another file in the live folder');
dsF_ok(rivetSetupKeyfileGuard('rivetit_scratch_x', '/tmp/rt_scratch_keys.json') === null, 'scratch DB with its own key file: allowed');
dsF_ok(rivetSetupKeyfileGuard('rivetit', null) === null, 'a production-looking database name keeps today\'s behaviour');
// the CLI itself
$run = function (array $args, array $env = []) use ($root): array {
    $cmd = 'cd ' . escapeshellarg($root . '/scripts') . ' && ' . ($env ? implode(' ', array_map(fn ($k, $v) => $k . '=' . escapeshellarg($v), array_keys($env), $env)) . ' ' : '')
        . escapeshellcmd(PHP_BINARY) . ' setup_cli.php --non-interactive ' . implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1';
    exec($cmd, $out, $rc);
    return [$rc, implode("\n", $out)];
};
exec(escapeshellcmd(PHP_BINARY) . ' -r ' . escapeshellarg('require ' . var_export($root . '/vendor/autoload.php', true) . ';') . ' >/dev/null 2>&1', $o, $vrc);
if ($vrc !== 0) {
    echo "SKIP  CLI checks: this checkout has no usable vendor/ (setup_cli.php loads functions.php, which needs it); the guard function is covered above\n";
} elseif (is_file($root . '/config.php')) {
    echo "SKIP  CLI check: $root/config.php exists (setup_cli.php would stop earlier)\n";
} else {
    $base = ['--host=127.0.0.1', '--username=x', '--password=x', '--database=rivetit_scratch_x', '--base-url=t.example', '--locale=en_US'];
    [$rc, $out] = $run($base);
    dsF_ok($rc === 2 && str_contains($out, 'Refusing to install') && !is_file($root . '/config.php'), 'CLI: scratch DB without --keyfile exits 2 and writes no config.php');
    [$rc, $out] = $run(array_merge($base, ['--keyfile=' . $live]));
    dsF_ok($rc === 2 && str_contains($out, 'live key'), 'CLI: --keyfile pointing at the live file exits 2');
    [$rc, $out] = $run($base, ['RIVETIT_KEYFILE' => $live]);
    dsF_ok($rc === 2 && !is_file($root . '/config.php'), 'CLI: RIVETIT_KEYFILE=live exits 2');
    [$rc, $out] = $run(['--help']);
    dsF_ok(str_contains($out, '--keyfile'), 'CLI: --help documents --keyfile');
    @unlink($root . '/config.php');
}
dsF_done();
