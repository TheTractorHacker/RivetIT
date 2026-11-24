<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT2 / IT-RT3: scripts/setup_cli.php refuses to adopt an EXISTING key file on a new install (it would encrypt the install under that key ring,
 * /etc/rivetit/keys.json on a live host), whatever the database is called. Runs a COPY of the installer in a temp tree with RIVETIT_KEYFILE pointing at a
 * dummy file of its own (outside the app folder); the real key file is never read. Needs the scratch DB (a throwaway user and database are created and
 * dropped) and a usable vendor/ (this checkout's, or RIVETIT_TEST_VENDOR). */
$root = dirname(__DIR__);
$m = itrtDb();
$tmp = sys_get_temp_dir() . '/rt2cli_' . bin2hex(random_bytes(4));
mkdir("$tmp/scripts", 0700, true);
copy("$root/scripts/setup_cli.php", "$tmp/scripts/setup_cli.php");
$vendor = '';
foreach ([$root . '/vendor', (string) getenv('RIVETIT_TEST_VENDOR')] as $cand) {
    if ($cand === '' || !is_file($cand . '/autoload.php')) { continue; }
    exec(escapeshellcmd(PHP_BINARY) . ' -r ' . escapeshellarg('require ' . var_export($cand . '/autoload.php', true) . ';') . ' >/dev/null 2>&1', $o, $vrc);
    if ($vrc === 0) { $vendor = $cand; break; }
}
if ($vendor === '') { echo "SKIP  (loud) no usable vendor/ and RIVETIT_TEST_VENDOR is unset\n"; shell_exec('rm -rf ' . escapeshellarg($tmp)); exit(0); }
foreach (['plugins', 'db.sql'] as $l) { symlink("$root/$l", "$tmp/$l"); }
symlink($vendor, "$tmp/vendor");
exec('cp -r ' . escapeshellarg("$root/src") . ' ' . escapeshellarg("$root/includes") . ' ' . escapeshellarg("$root/functions.php") . ' ' . escapeshellarg("$tmp/"));
$kdir = sys_get_temp_dir() . '/rt2cliK_' . bin2hex(random_bytes(4));
mkdir($kdir, 0700);
file_put_contents("$kdir/keys.json", '{}');
$db = 'rtr1_scratch_clitest';
mysqli_query($m, "CREATE DATABASE IF NOT EXISTS $db");
mysqli_query($m, "CREATE USER IF NOT EXISTS 'tcli'@'localhost' IDENTIFIED BY 'xpw'"); mysqli_query($m, "GRANT ALL ON $db.* TO 'tcli'@'localhost'");
$args = "--host=localhost --username=tcli --password=xpw --database=$db --base-url=x.test --locale=en_US --timezone=UTC --currency=USD --company-name=T --country=US --user-name=T --user-email=t@x.test --user-password=Passw0rd-Passw0rd1 --non-interactive";
$env = 'RIVETIT_KEYFILE=' . escapeshellarg("$kdir/keys.json");
$out = (string) shell_exec("cd $tmp/scripts && $env " . escapeshellarg(PHP_BINARY) . " setup_cli.php $args 2>&1");
itrtOk(str_contains($out, 'Refusing') && str_contains($out, 'key file already exists'), 'an existing key file: the installer refuses (the database name is irrelevant)');
itrtOk(!is_file("$tmp/config.php"), 'no config.php is written when it refuses');
itrtOk(str_contains((string) file_get_contents("$root/scripts/setup_cli.php"), 'use-existing-keyfile'), '--use-existing-keyfile is the explicit opt-in');
mysqli_query($m, "DROP DATABASE IF EXISTS $db"); mysqli_query($m, "DROP USER IF EXISTS 'tcli'@'localhost'");
shell_exec('rm -rf ' . escapeshellarg($tmp) . ' ' . escapeshellarg($kdir));
itrtDone();
