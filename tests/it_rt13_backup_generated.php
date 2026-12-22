<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/../deploy/lib/sql_restore.php';   // used by the dump functions eval'd below
/*
 * IT-RT13: the in-app dump leaves out REAL generated columns only. BEFORE: RIVETIT_RT13_OLD_BACKUP=<23cd440bc admin/post/backup.php>.
 *  part 1 (pure): the EXTRA classification with MySQL 8 and MariaDB values ('DEFAULT_GENERATED' is NOT generated)
 *  part 2 (needs DSC_SOCK under /tmp, DSC_DB containing 'scratch', DSC_USER, DSC_PASS; run by it_rt13_backup_generated.sh): a real server round trip with
 *         stored / virtual / DEFAULT CURRENT_TIMESTAMP / ON UPDATE / INVISIBLE columns
 */
define('APP_NAME', 'RivetIT');
$src = (string) file_get_contents(getenv('RIVETIT_RT13_OLD_BACKUP') ?: (__DIR__ . '/../admin/post/backup.php'));
$a = strpos($src, 'function fwrite_ln('); $b = strpos($src, 'function zip_uploads(');
eval(substr($src, $a, $b - $a));
$fail = 0; $ok = function (bool $c, string $l) use (&$fail): void { echo ($c ? 'ok    ' : 'FAIL  ') . $l . "\n"; if (!$c) { $fail++; } };
if (function_exists('backup_column_is_generated')) {
    foreach ([['VIRTUAL GENERATED', null, true], ['STORED GENERATED', null, true], ['PERSISTENT', null, true], ['VIRTUAL', null, true], ['STORED', null, true], ['stored generated', null, true],
        ['', 'a*2', true], ['DEFAULT_GENERATED', '', false], ['DEFAULT_GENERATED on update CURRENT_TIMESTAMP', '', false], ['auto_increment', null, false], ['', null, false], ['', '', false],
        ['on update current_timestamp()', null, false], ['INVISIBLE', null, false], ['DEFAULT_GENERATED INVISIBLE', '', false]] as [$e, $g, $want]) {
        $ok(backup_column_is_generated($e, $g) === $want, "EXTRA='$e' GENERATION_EXPRESSION=" . var_export($g, true) . ' => ' . ($want ? 'generated' : 'normal'));
    }
} else {
    $ok(false, 'backup_column_is_generated() does not exist (BEFORE code)');
}
$sock = (string) getenv('DSC_SOCK'); $db = (string) getenv('DSC_DB'); $u = (string) getenv('DSC_USER'); $pw = (string) getenv('DSC_PASS');
if ($sock === '' || !str_starts_with($sock, '/tmp/') || !str_contains($db, 'scratch')) { echo "SKIP  part 2 (no private scratch server: DSC_SOCK under /tmp, DSC_DB containing scratch)\n"; echo $fail === 0 ? "ALL OK\n" : "$fail FAILED\n"; exit($fail === 0 ? 0 : 1); }
mysqli_report(MYSQLI_REPORT_OFF);
$m = new mysqli('localhost', $u, $pw, $db, 0, $sock); $m->set_charset('utf8mb4');
$m->query('DROP TABLE IF EXISTS g_t');
$m->query("CREATE TABLE g_t (id int PRIMARY KEY, a int, b int AS (a*2) STORED, c int AS (a+1) VIRTUAL, made datetime DEFAULT CURRENT_TIMESTAMP, upd timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, ex varchar(40) DEFAULT (concat('x', '-', 'y')), inv int INVISIBLE DEFAULT 5, d varchar(5))");
if ($m->error) { echo 'create: ' . $m->error . "\n"; exit(2); }
$m->query("INSERT INTO g_t (id, a, made, upd, inv, d) VALUES (1, 1, '2019-03-04 05:06:07', '2020-01-02 03:04:05', 42, 'x'), (2, 2, '2018-01-01 01:01:01', '2021-02-03 04:05:06', 43, 'y')");
$out = sys_get_temp_dir() . '/rt13_gen_' . bin2hex(random_bytes(3)) . '.sql'; register_shutdown_function(static function () use ($out): void { @unlink($out); });
dump_database_streaming($m, $out);
$sql = (string) file_get_contents($out);
preg_match_all('/INSERT INTO `g_t` \(([^)]*)\)/', $sql, $mm);
$cols = $mm[1][0] ?? '(none)';
$ok(!str_contains($cols, '`b`') && !str_contains($cols, '`c`'), "generated columns b, c are not written: $cols");
$ok(str_contains($cols, '`made`') && str_contains($cols, '`upd`') && str_contains($cols, '`ex`'), 'DEFAULT CURRENT_TIMESTAMP / ON UPDATE / expression-default columns ARE written');
$ok(str_contains($cols, '`inv`'), 'the INVISIBLE column is written');
$m->query('DROP TABLE g_t');
$loaded = true;
// IT-RT16: the dump now says SET TIME_ZONE = '+00:00' in its header (its TIMESTAMPs are UTC text): apply it for the load like a real restore does, then give the session its zone back
$zOrig = (string) $m->query('SELECT @@session.time_zone')->fetch_row()[0];
if (preg_match("/SET TIME_ZONE = '[^']+';/", $sql, $zm)) { $m->query($zm[0]); }
foreach (preg_split('/;\n/', $sql) as $st) { if (strpos($st, '`g_t`') !== false && (stripos($st, 'CREATE TABLE') !== false || stripos($st, 'INSERT') !== false)) { if ($m->query($st . ';') === false) { $loaded = false; echo '  ' . $m->error . "\n"; } } }
$ok($loaded, 'the CREATE TABLE + INSERTs load');
$m->query("SET SESSION time_zone = '" . $m->real_escape_string($zOrig) . "'");
$r = $m->query('SELECT SUM(b), SUM(c), MIN(made), MAX(upd), SUM(inv), MAX(ex) FROM g_t')->fetch_row();
$ok($r === ['6', '5', '2018-01-01 01:01:01', '2021-02-03 04:05:06', '85', 'x-y'], 'values round-trip: ' . json_encode($r));
$m->query('DROP TABLE IF EXISTS g_t');
echo $fail === 0 ? "ALL OK\n" : "$fail FAILED\n"; exit($fail === 0 ? 0 : 1);
