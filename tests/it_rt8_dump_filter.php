<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/*
 * IT-RT8: deploy/lib/sql_dump_filter.php, round-7 review items. Pure PHP, no database.
 * BEFORE/AFTER: RIVETIT_RT8_BASE_FILTER=<path of an older sql_dump_filter.php> runs the same probes against it (the "not refused" lines are the before).
 */
require_once getenv('RIVETIT_RT8_BASE_FILTER') ?: (__DIR__ . '/../deploy/lib/sql_dump_filter.php');
$fail = 0;
function rt8_run(string $sql, string $cu = '', ?array $pr = null): ?string
{
    $fh = fopen('php://memory', 'w+'); fwrite($fh, $sql); rewind($fh);
    $f = new RivetSqlDumpFilter(['victimdb'], '11.8.2-MariaDB', $cu, $pr);
    try { $f->run($fh); } catch (RuntimeException $e) { return $e->getMessage(); }
    return null;
}
function rt8_refuse(string $label, string $sql, ?string $needle = null): void
{
    global $fail; $r = rt8_run($sql);
    if ($r === null) { echo "FAIL  not refused: $label\n"; $fail++; }
    elseif ($needle !== null && stripos($r, $needle) === false) { echo "FAIL  wrong reason: $label => $r\n"; $fail++; }
    else { echo "ok    refused: $label\n"; }
}
function rt8_accept(string $label, string $sql): void
{
    global $fail; $r = rt8_run($sql);
    if ($r !== null) { echo "FAIL  wrongly refused: $label => $r\n"; $fail++; } else { echo "ok    accepted: $label\n"; }
}
$d = "DELIMITER \$\$\n"; $e = "\nDELIMITER ;\n";
$trig = static fn (string $body): string => $d . "CREATE TRIGGER a BEFORE INSERT ON t FOR EACH ROW BEGIN $body END\$\$" . $e;
$one = static fn (string $stmt): string => "CREATE TRIGGER a BEFORE INSERT ON t FOR EACH ROW $stmt;\n";

// --- IT-RT8-quoted-func: a backtick-quoted native function name is still the function ---------------------------------------------------------------------
foreach (['`SLEEP`(5)', '`MASTER_GTID_WAIT`(\'0-1-1\', 1)', '`GET_LOCK`(\'a\', 9)', '`BENCHMARK`(1, 1)', '`LOAD_FILE`(\'/etc/hostname\')', '`CONNECTION_ID`()', '`SLEEP` /* c */ (5)'] as $f) {
    rt8_refuse("body: SET NEW.a = $f", $trig("SET NEW.a = $f;"));
    rt8_refuse("single statement: SET NEW.a = $f", $one("SET NEW.a = $f"));
}
foreach (['`DATABASE`()', '`SCHEMA`()', '`USER`()', '`CURRENT_USER`()'] as $f) {
    rt8_refuse("body: SET NEW.a = $f", $trig("SET NEW.a = $f;"), 'environment function');
    rt8_refuse("single statement: SET NEW.a = $f", $one("SET NEW.a = $f"), 'environment function');
}
rt8_accept('body: a stored function call `f`(1) (SHOW CREATE VIEW writes calls this way)', $trig('SET NEW.a = `f`(1);'));
rt8_accept('body: a qualified `db`.`user`(1) is a stored function', $trig('SET NEW.a = `app`.`user`(1);'));
rt8_accept('tables named `user` / `load` / `sleep` are still fine', "CREATE TABLE `user` (`id` int);\nCREATE TABLE `load` (`id` int);\nCREATE TABLE `sleep` (`id` int);\n");

echo $fail === 0 ? "\nALL OK\n" : "\n$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
