<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/../deploy/lib/sql_restore.php';   // used by the dump functions eval'd below
/* IT-RT12: the in-app dump leaves generated columns out, so the dump restores. Needs DSC_SOCK (/tmp) / DSC_DB (scratch) / DSC_USER / DSC_PASS; skips (77) without. BEFORE: RIVETIT_RT12_OLD_BACKUP=<base backup.php>. */
$sock = (string) getenv('DSC_SOCK'); $db = (string) getenv('DSC_DB'); $u = (string) getenv('DSC_USER'); $pw = (string) getenv('DSC_PASS');
if ($sock === '' || !str_starts_with($sock, '/tmp/') || !str_contains($db, 'scratch')) { echo "SKIP: needs a private scratch server\n"; exit(77); }
define('APP_NAME', 'RivetIT');
$src = (string) file_get_contents(getenv('RIVETIT_RT12_OLD_BACKUP') ?: (__DIR__ . '/../admin/post/backup.php'));
$a = strpos($src, 'function fwrite_ln('); $b = strpos($src, 'function zip_uploads(');
eval(substr($src, $a, $b - $a));
mysqli_report(MYSQLI_REPORT_OFF);
$m = new mysqli('localhost', $u, $pw, $db, 0, $sock); $m->set_charset('utf8mb4');
$m->query('DROP TABLE IF EXISTS g_t'); $m->query('CREATE TABLE g_t (a int, b int AS (a*2) STORED, c int AS (a+1) VIRTUAL, d varchar(5))'); $m->query("INSERT INTO g_t (a,d) VALUES (1,'x'),(2,'y')");
$out = sys_get_temp_dir() . '/rt12_gen_' . bin2hex(random_bytes(3)) . '.sql'; register_shutdown_function(static function () use ($out): void { @unlink($out); });
dump_database_streaming($m, $out);
$sql = (string) file_get_contents($out);
$fail = 0; $ok = function (bool $c, string $l) use (&$fail): void { echo ($c ? 'ok    ' : 'FAIL  ') . $l . "\n"; if (!$c) { $fail++; } };
preg_match_all('/INSERT INTO `g_t` \(([^)]*)\)/', $sql, $mm);
$ok(count($mm[1]) === 2 && $mm[1][0] === '`a`, `d`', 'INSERT names only the real columns: ' . ($mm[1][0] ?? '(none)'));
$m->query('DROP TABLE g_t');
// restore into the same server: the dump must load
$m->query('DROP TABLE IF EXISTS g_t');
$loaded = true;
foreach (preg_split('/;\n/', (string) $sql) as $st) { if (strpos($st, '`g_t`') !== false && (stripos($st, 'CREATE TABLE') !== false || stripos($st, 'INSERT') !== false)) { if ($m->query($st . ';') === false) { $loaded = false; echo '  ' . $m->error . "\n"; } } }
$ok($loaded, 'the CREATE TABLE + INSERTs for the generated-column table load');
$r = $m->query('SELECT SUM(b), SUM(c) FROM g_t')->fetch_row(); $ok($r === ['6', '5'], 'generated values were recomputed by the server');
$m->query('DROP TABLE IF EXISTS g_t');
echo $fail === 0 ? "ALL OK\n" : "$fail FAILED\n"; exit($fail === 0 ? 0 : 1);
