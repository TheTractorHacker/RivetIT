<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT3 (#47): RestoreDrill::import() runs the extracted db.sql through the dump checker and imports with the sandboxed client flags (--sandbox or
 * --commands=OFF, --binary-mode, --local-infile=0). A hostile db.sql fails the drill and nothing in it runs: no schema outside the scratch one is touched,
 * no server-side file is read. Real mariadb client against the PRIVATE scratch server (DSC_SOCK, DSC_DB containing "scratch", DSC_USER root-like). */
require_once dirname(__DIR__) . '/src/Recovery/RestoreDrill.php';
use ITFlow\Recovery\RestoreDrill;
$m = itrtDb();
$root = dirname(__DIR__);
$bin = null;
foreach (['/usr/bin/mariadb', '/usr/bin/mysql'] as $b) { if (is_executable($b)) { $bin = $b; break; } }
if ($bin === null) { echo "SKIP  (loud) no mysql client\n"; exit(77); }
$sock = (string) getenv('DSC_SOCK');
$victim = 'rt3drill_scratch_victim';
$scratch = 'drill_' . date('Ymd');
mysqli_query($m, "DROP DATABASE IF EXISTS `$victim`"); mysqli_query($m, "CREATE DATABASE `$victim`"); mysqli_query($m, "CREATE TABLE `$victim`.users (id int, n text)"); mysqli_query($m, "INSERT INTO `$victim`.users VALUES (1,'real')");
mysqli_query($m, "DROP DATABASE IF EXISTS `$scratch`"); mysqli_query($m, "CREATE DATABASE `$scratch`");
$work = sys_get_temp_dir() . '/rt3drill_' . bin2hex(random_bytes(3)); mkdir($work, 0700);
// the scoped drill account (rights on drill_% only), like production; SHOW DATABASES and the import run as it
mysqli_query($m, "CREATE USER IF NOT EXISTS 'rt3drill'@'localhost' IDENTIFIED BY 'rt3drillpw'");
mysqli_query($m, "GRANT ALL ON `drill\\_%`.* TO 'rt3drill'@'localhost'");
$dm = mysqli_connect('localhost', 'rt3drill', 'rt3drillpw', null, 0, $sock);
$drill = new RestoreDrill($m, $root, ['host' => 'localhost', 'user' => 'rt3drill', 'pass' => 'rt3drillpw', 'socket' => $sock, 'mysql_bin' => $bin, 'import_timeout' => 60]);
$ref = new ReflectionClass($drill);
foreach (['d' => $dm, 'scratch' => $scratch, 'work' => $work] as $k => $v) { $p = $ref->getProperty($k); $p->setAccessible(true); $p->setValue($drill, $v); }
$import = $ref->getMethod('import'); $import->setAccessible(true);
$try = function (string $sql) use ($import, $drill, $work): ?string {
    file_put_contents($work . '/db.sql', $sql);
    try { $import->invoke($drill, $work . '/db.sql'); } catch (\Throwable $e) { return $e->getMessage(); }
    return null;
};
$ok = 0; $bad = 0;
$chk = function (bool $c, string $label) use (&$bad) { echo ($c ? 'PASS' : 'FAIL') . "  $label\n"; if (!$c) { $bad++; } };
$r = $try("CREATE TABLE t (a int);\nINSERT INTO t VALUES (1),(2);\n");
$chk($r === null && (int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(*) FROM `$scratch`.t"))[0] === 2, 'a plain dump imports into the scratch schema' . ($r ? " ($r)" : ''));
$hostile = [
    'hidden statement in a version comment' => "INSERT INTO t VALUES (3) /*!99999 ' */ ; INSERT INTO `$victim`.users VALUES (66,'x'); CREATE DATABASE pwned_drill /* ' */;\n",
    'qualified insert' => "INSERT INTO `$victim`.users VALUES (67,'x');\n",
    'LOAD DATA' => "LOAD DATA INFILE '/etc/hostname' INTO TABLE t;\n",
    'hex sql_mode' => "SET @m = 0x4E4F5F4241434B534C4153485F45534341504553;\nSET SQL_MODE = @m;\n",
    'CREATE TABLE AS SELECT of another schema' => "CREATE TABLE stolen AS SELECT * FROM `$victim`.users;\n",
];
foreach ($hostile as $label => $sql) {
    $r = $try($sql);
    $chk($r !== null && str_contains($r, 'refused by the dump checker'), "refused: $label");
}
$chk((int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(*) FROM `$victim`.users"))[0] === 1, 'the other schema is untouched');
$chk(mysqli_num_rows(mysqli_query($m, "SHOW DATABASES LIKE 'pwned_drill'")) === 0, 'no database was created by a hidden statement');
$chk((int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(*) FROM `$scratch`.t"))[0] === 2, 'the scratch schema keeps only what the first (valid) dump imported');
// the flags
$cf = $ref->getMethod('clientFlags'); $cf->setAccessible(true);
$flags = $cf->invoke($drill, $bin);
$chk(in_array('--local-infile=0', $flags, true) && in_array('--binary-mode', $flags, true) && (in_array('--sandbox', $flags, true) || in_array('--commands=OFF', $flags, true)), 'client flags: ' . implode(' ', $flags));
// a client without the sandbox flag is refused (fail closed)
$fake = $work . '/fakeclient'; file_put_contents($fake, "#!/bin/sh\necho 'usage: fake'\n"); chmod($fake, 0700);
try { $cf->invoke($drill, $fake); $chk(false, 'a client without --sandbox/--commands is refused'); } catch (\RuntimeException $e) { $chk(true, 'a client without --sandbox/--commands is refused'); }
mysqli_query($m, "DROP DATABASE IF EXISTS `$scratch`"); mysqli_query($m, "DROP DATABASE IF EXISTS `$victim`"); mysqli_query($m, "DROP USER IF EXISTS 'rt3drill'@'localhost'");
exec('rm -rf ' . escapeshellarg($work));
echo $bad === 0 ? "ALL PASS\n" : "FAILURES: $bad\n";
exit($bad === 0 ? 0 : 1);
