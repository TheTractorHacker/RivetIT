<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT2 / IT-RT3: scripts/setup_cli.php never lets a NEW install silently adopt an existing key file (by default the host's LIVE /etc/rivetit/keys.json).
 * IT-RT3: the guard looks at the key file, not at the database name (a production domain whose database is called demo_x or test_y must install), relative
 * --keyfile paths are made absolute and refused inside the app folder, and --non-interactive failures go to stderr with exit 2. The CLI is run from a COPY of
 * the installer in a temp tree (config.php absent, vendor/ etc. symlinked) up to the refusal or up to the (deliberately failing) database connection;
 * no real key file is read, no live path is touched, no DB. */
require __DIR__ . '/dsF_lib.php';
$root = dirname(__DIR__);
require_once $root . '/includes/setup_keyfile_guard.php';
$tmp = sys_get_temp_dir() . '/rt3kfg_' . bin2hex(random_bytes(4));
mkdir($tmp . '/keys', 0700, true);
$own = $tmp . '/keys/own.json';
$live = $tmp . '/keys/live.json';          // stands in for /etc/rivetit/keys.json: the real one is never looked at
file_put_contents($live, '{}');
// the pure guard
foreach (['rivetit', 'rivetit_scratch_x', 'rt_test', 'demo_corp', 'itflow_beta2', 'qa_copy'] as $name) {
    dsF_ok(rivetSetupKeyfileGuard($name, null, false, $live) !== null, "'$name', no key file chosen and the live one exists: refused (the name does not matter)");
}
dsF_ok(str_contains((string) rivetSetupKeyfileGuard('x', null, false, $live), '--use-existing-keyfile') && str_contains((string) rivetSetupKeyfileGuard('x', null, false, $live), '--keyfile='), 'the message names both ways out');
dsF_ok(rivetSetupKeyfileGuard('test_prod', null, false, $tmp . '/keys/none.json') === null, 'a production domain whose database name contains "test" installs when no key file exists yet');
dsF_ok(rivetSetupKeyfileGuard('demo_prod', null, true, $live) === null, '--use-existing-keyfile allows adopting the existing file');
dsF_ok(rivetSetupKeyfileGuard('x', $own, false, $live) === null, 'its own key file that does not exist yet: allowed');
file_put_contents($own, '{}');
dsF_ok(rivetSetupKeyfileGuard('x', $own, false, $live) !== null, 'an explicit key file that already exists: refused without --use-existing-keyfile');
dsF_ok(rivetSetupKeyfileGuard('x', $own, true, $live) === null, '... and allowed with it');
unlink($own);
// path resolution
[$abs, $err] = rivetSetupKeyfileResolve('../k/own.json', $tmp . '/work', $tmp . '/app');
dsF_ok($err === null && $abs === $tmp . '/k/own.json', 'a relative --keyfile is taken against the invoking directory (' . $abs . ')');
[$abs, $err] = rivetSetupKeyfileResolve('keys.json', $tmp . '/app/scripts', $tmp . '/app');
dsF_ok($err !== null && str_contains($err, 'inside the application folder'), 'a key file inside the app folder (here via the relative default of scripts/) is refused');
[$abs, $err] = rivetSetupKeyfileResolve($tmp . '/app/uploads/../keys.json', '/', $tmp . '/app');
dsF_ok($err !== null, 'a ".." path that lands inside the app folder is refused');
// IT-RT4: a symlinked route into the app folder through a folder that does not exist yet is resolved by its longest existing prefix
mkdir($tmp . '/app', 0755, true); symlink($tmp . '/app', $tmp . '/applink');
[$abs, $err] = rivetSetupKeyfileResolve($tmp . '/applink/newdir/k.json', '/', $tmp . '/app');
dsF_ok($err !== null && str_contains($err, 'inside the application folder'), 'symlink to the app folder + a folder that does not exist yet is refused (was accepted: ' . $abs . ')');
[$abs, $err] = rivetSetupKeyfileResolve($tmp . '/keys/a/b/c/k.json', '/', $tmp . '/app');
dsF_ok($err === null && $abs === $tmp . '/keys/a/b/c/k.json', 'a deep not-yet-existing path outside the app folder is accepted as written');
[$abs, $err] = rivetSetupKeyfileResolve('', '/', $tmp . '/app');
dsF_ok($abs === '' && $err === null, 'no value: nothing to resolve');
// the CLI, from a temp tree
// vendor/: this checkout's, or one named by RIVETIT_TEST_VENDOR (a worktree may carry an incomplete vendor/)
$vendor = rivetitTestUsableVendor($root);   // this checkout's vendor/, or RIVETIT_TEST_VENDOR (a worktree can carry an incomplete one)
if ($vendor === '') {
    echo "SKIP  CLI checks (loud): no usable vendor/ (this checkout's is incomplete and RIVETIT_TEST_VENDOR is unset) - setup_cli.php loads functions.php, which needs it. The pure-function checks above ran.\n";
} else {
    $app = $tmp . '/app';
    mkdir($app . '/scripts', 0700, true);
    copy($root . '/scripts/setup_cli.php', $app . '/scripts/setup_cli.php');
    foreach (['plugins', 'db.sql'] as $l) { if (file_exists("$root/$l")) { symlink("$root/$l", "$app/$l"); } }
    // copies, not symlinks: code finds vendor/ next to itself (a symlinked tree would load this checkout's own, possibly incomplete, vendor/)
    exec('cp -r ' . escapeshellarg($root . '/src') . ' ' . escapeshellarg($root . '/includes') . ' ' . escapeshellarg($root . '/functions.php') . ' ' . escapeshellarg($app . '/'));
    symlink($vendor, $app . '/vendor');
    $run = function (array $args, array $env = [], string $cwd = '') use ($app): array {
        $cmd = 'cd ' . escapeshellarg($cwd !== '' ? $cwd : $app . '/scripts') . ' && env -i PATH=' . escapeshellarg((string) getenv('PATH')) . ' HOME=/nonexistent ' . ($env ? implode(' ', array_map(fn ($k, $v) => $k . '=' . escapeshellarg($v), array_keys($env), $env)) . ' ' : '')
            . escapeshellcmd(PHP_BINARY) . ' ' . escapeshellarg($app . '/scripts/setup_cli.php') . ' --non-interactive ' . implode(' ', array_map('escapeshellarg', $args)) . ' </dev/null 2>&1';
        exec($cmd, $out, $rc);
        return [$rc, implode("\n", $out)];
    };
    // everything the installer requires, so "Missing required argument" can only mean a real regression
    $base = ['--host=127.0.0.1', '--username=x', '--password=x', '--database=demo_prod_db', '--base-url=t.example', '--locale=en_US', '--timezone=UTC', '--currency=USD',
        '--company-name=T', '--country=US', '--user-name=T Tester', '--user-email=t@example.com', '--user-password=Fixture-Passw0rd-12'];
    // the "live" key file is the one the installer would pick: point it with RIVETIT_KEYFILE (an explicit path), since the real default is never touched
    [$rc, $out] = $run($base, ['RIVETIT_KEYFILE' => $live]);
    dsF_ok($rc === 2 && str_contains($out, 'Refusing to install') && !str_contains($out, 'Missing required argument') && !is_file($app . '/config.php'), 'CLI: an existing key file is refused (exit 2, no config.php): ' . substr($out, 0, 80));
    [$rc, $out] = $run(array_merge($base, ['--use-existing-keyfile']), ['RIVETIT_KEYFILE' => $live]);
    dsF_ok(!str_contains($out, 'Refusing to install') && !str_contains($out, 'Missing required argument') && str_contains($out, 'mysqli_connect'), 'CLI: --use-existing-keyfile passes the guard (then stops at the deliberately unreachable database)');
    [$rc, $out] = $run($base, ['RIVETIT_KEYFILE' => $own]);
    dsF_ok(!str_contains($out, 'Refusing') && !str_contains($out, 'Missing required argument') && str_contains($out, 'mysqli_connect'), 'CLI: a "demo"-named database with a key file of its own is NOT blocked');
    [$rc, $out] = $run(array_merge($base, ['--keyfile=' . $app . '/keys.json']));
    dsF_ok($rc === 2 && str_contains($out, 'inside the application folder'), 'CLI: --keyfile inside the app folder exits 2');
    [$rc, $out] = $run(array_merge($base, ['--keyfile=../keys.json']));
    dsF_ok($rc === 2 && str_contains($out, 'inside the application folder'), 'CLI: a relative --keyfile run from scripts/ lands in the app folder: refused');
    mkdir($tmp . '/work', 0700);
    [$rc, $out] = $run(array_merge($base, ['--keyfile=rel-keys.json']), [], $tmp . '/work');
    dsF_ok(!str_contains($out, 'Refusing') && str_contains($out, 'mysqli_connect'), 'CLI: a relative --keyfile run from another directory is accepted (taken against that directory)');
    // --non-interactive: missing arguments
    [$rc, $out] = $run(['--host=h']);
    dsF_ok($rc === 2 && str_contains($out, 'Missing required argument: --username'), 'CLI: a missing required argument exits 2 with the message (' . $rc . ')');
    $errOnly = (string) shell_exec('cd ' . escapeshellarg($app . '/scripts') . ' && ' . escapeshellcmd(PHP_BINARY) . ' setup_cli.php --non-interactive --host=h </dev/null 2>/dev/null');
    dsF_ok(!str_contains($errOnly, 'Missing required argument'), 'CLI: ... and the message is on stderr, not stdout');
    [$rc, $out] = $run(['--help']);
    dsF_ok(str_contains($out, '--keyfile') && str_contains($out, '--use-existing-keyfile') && !str_contains($out, "contains 'scratch'"), 'CLI: --help documents the key file options');
}
exec('rm -rf ' . escapeshellarg($tmp));
dsF_done();
