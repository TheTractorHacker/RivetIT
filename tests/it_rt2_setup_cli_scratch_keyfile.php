<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT2: scripts/setup_cli.php refuses to adopt an EXISTING key file for a scratch/test database (it would encrypt throwaway data under the real key
 * ring, /etc/rivetit/keys.json on a live host). Runs a COPY of the installer in a temp dir with RIVETIT_KEYFILE pointing at a dummy file of its own;
 * the real key file is never read. Needs the scratch DB (a throwaway user and database are created and dropped). */
$root = dirname(__DIR__);
$m = itrtDb();
$tmp = sys_get_temp_dir() . '/rt2cli_' . bin2hex(random_bytes(4));
mkdir("$tmp/scripts", 0700, true);
copy("$root/scripts/setup_cli.php", "$tmp/scripts/setup_cli.php");
foreach (['vendor', 'src', 'includes', 'plugins', 'functions.php', 'db.sql'] as $l) { symlink("$root/$l", "$tmp/$l"); }
file_put_contents("$tmp/keys.json", '{}');
$db = 'rtr1_scratch_clitest';
mysqli_query($m, "CREATE DATABASE IF NOT EXISTS $db");
mysqli_query($m, "CREATE USER IF NOT EXISTS 'tcli'@'localhost' IDENTIFIED BY 'xpw'"); mysqli_query($m, "GRANT ALL ON $db.* TO 'tcli'@'localhost'");
$args = "--host=localhost --username=tcli --password=xpw --database=$db --base-url=x.test --locale=en_US --timezone=UTC --currency=USD --company-name=T --country=US --user-name=T --user-email=t@x.test --user-password=Passw0rd-Passw0rd1 --non-interactive";
$env = 'RIVETIT_KEYFILE=' . escapeshellarg("$tmp/keys.json");
$out = (string) shell_exec("cd $tmp/scripts && $env " . escapeshellarg(PHP_BINARY) . " setup_cli.php $args 2>&1");
itrtOk(str_contains($out, 'Refusing') && str_contains($out, 'key file already exists'), 'a scratch database + an existing key file: the installer refuses');
itrtOk(!is_file("$tmp/config.php"), 'the config.php it had written is removed again');
itrtOk(str_contains((string) file_get_contents("$root/scripts/setup_cli.php"), 'use-existing-keyfile'), '--use-existing-keyfile is the explicit opt-in');
mysqli_query($m, "DROP DATABASE IF EXISTS $db"); mysqli_query($m, "DROP USER IF EXISTS 'tcli'@'localhost'");
shell_exec('rm -rf ' . escapeshellarg($tmp));
itrtDone();
