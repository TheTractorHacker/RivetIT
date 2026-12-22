<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/../deploy/lib/sql_restore.php';   // used by the dump functions eval'd below
/*
 * IT-RT5 helper for tests/it_rt5_dump_import.sh: writes the IN-APP backup dump (admin/post/backup.php dump_database_streaming) of a scratch schema.
 * usage: php it_rt5_inapp_dump.php <socket> <user> <pass> <db> <out.sql>
 * The two functions are taken out of the page's source (the page itself needs a whole logged-in request).
 */
[$_, $sock, $user, $pass, $db, $out] = $argv + array_fill(0, 6, '');
if (!str_contains($sock, '/tmp/') || !str_contains($db, 'scratch')) { fwrite(STDERR, "refusing: socket must be under /tmp and the database name must contain scratch\n"); exit(2); }
define('APP_NAME', 'RivetIT');
$src = (string) file_get_contents(__DIR__ . '/../admin/post/backup.php');
$a = strpos($src, 'function fwrite_ln(');
$b = strpos($src, 'function zip_uploads(');
if ($a === false || $b === false) { fwrite(STDERR, "cannot find the dump functions\n"); exit(2); }
eval(substr($src, $a, $b - $a));
mysqli_report(MYSQLI_REPORT_OFF);
$m = new mysqli('localhost', $user, $pass, $db, 0, $sock);
if ($m->connect_errno) { fwrite(STDERR, "connect: {$m->connect_error}\n"); exit(2); }
$m->set_charset('utf8mb4');
dump_database_streaming($m, $out);
echo "dumped\n";
