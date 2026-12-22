<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/../deploy/lib/sql_restore.php';   // used by the dump functions eval'd below
/*
 * IT-RT16 (admin/post/backup.php): the in-app dump reads TIMESTAMP columns in UTC whatever the web session's zone is, says so in its header, and hands the session its
 * zone back. BEFORE: RIVETIT_RT16_OLD_BACKUP=<0b52d29a0 backup.php>. Needs DSC_SOCK under /tmp, DSC_DB containing 'scratch', DSC_USER, DSC_PASS (a private server); else SKIP.
 */
define('APP_NAME', 'RivetIT');
$src = (string) file_get_contents(getenv('RIVETIT_RT16_OLD_BACKUP') ?: (__DIR__ . '/../admin/post/backup.php'));
$fail = 0; $ok = function (bool $c, string $l) use (&$fail): void { echo ($c ? 'ok    ' : 'FAIL  ') . $l . "\n"; if (!$c) { $fail++; } };
$sock = (string) getenv('DSC_SOCK'); $db = (string) getenv('DSC_DB'); $u = (string) getenv('DSC_USER'); $pw = (string) getenv('DSC_PASS');
if ($sock === '' || !str_starts_with($sock, '/tmp/') || !str_contains($db, 'scratch')) { echo "SKIP: needs a private scratch server (DSC_SOCK, DSC_DB)\n"; exit(77); }
$a = strpos($src, 'function fwrite_ln('); $b = strpos($src, 'function zip_uploads(');
eval(substr($src, $a, $b - $a));
mysqli_report(MYSQLI_REPORT_OFF);
$m = new mysqli('localhost', $u, $pw, $db, 0, $sock); $m->set_charset('utf8mb4');
$m->query('DROP TABLE IF EXISTS `tz_t`');
$m->query("SET SESSION time_zone='+00:00'");
$m->query("CREATE TABLE `tz_t` (`id` int PRIMARY KEY, `ts` timestamp NOT NULL DEFAULT '2000-01-01 00:00:01')");
$m->query("INSERT INTO `tz_t` VALUES (1, '2026-07-01 12:00:00')");
$m->query("SET SESSION time_zone='-05:00'");   // the web session runs in the company's zone
$out = sys_get_temp_dir() . '/rt16_tz_' . bin2hex(random_bytes(3)) . '.sql'; register_shutdown_function(static function () use ($out): void { @unlink($out); });
dump_database_streaming($m, $out);
$sql = (string) file_get_contents($out);
$ok(str_contains($sql, "'2026-07-01 12:00:00'"), 'the TIMESTAMP is dumped as its UTC text although the session ran at -05:00');
$ok(str_contains($sql, "SET TIME_ZONE = '+00:00';"), "the dump header pins SET TIME_ZONE = '+00:00'");
$ok(($m->query('SELECT @@session.time_zone')->fetch_row()[0] ?? '') === '-05:00', "the session's own zone is restored after the dump");
$m->query('DROP TABLE IF EXISTS `tz_t`');
echo $fail === 0 ? "ALL OK\n" : "$fail FAILED\n"; exit($fail === 0 ? 0 : 1);
