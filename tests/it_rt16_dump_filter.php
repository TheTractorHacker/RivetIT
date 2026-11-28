<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/*
 * IT-RT16 (lane B): deploy/lib/sql_dump_filter.php ovNames cap. BEFORE: RIVETIT_RT16_BASE_FILTER=<0b52d29a0 sql_dump_filter.php> (new assertions then FAIL).
 */
$base = getenv('RIVETIT_RT16_BASE_FILTER') ?: '';
require_once $base !== '' ? $base : (__DIR__ . '/../deploy/lib/sql_dump_filter.php');
$fail = 0;
function rt16_run(string $sql): ?string
{
    $fh = fopen('php://memory', 'w+'); fwrite($fh, $sql); rewind($fh);
    $f = new RivetSqlDumpFilter(['victimdb'], '11.8.2-MariaDB');
    try { $f->run($fh); } catch (RuntimeException $e) { return $e->getMessage(); }
    return null;
}
function rt16_refuse(string $l, string $sql): void { global $fail; $r = rt16_run($sql); if ($r === null) { echo "FAIL  not refused: $l\n"; $fail++; } else { echo "ok    refused: $l (" . substr($r, 0, 70) . ")\n"; } }
function rt16_accept(string $l, string $sql): void { global $fail; $r = rt16_run($sql); if ($r !== null) { echo "FAIL  wrongly refused: $l => $r\n"; $fail++; } else { echo "ok    accepted: $l\n"; } }
$T = "CREATE TABLE `t` (`d` datetime, `id` int) ENGINE=InnoDB;\n";
$tr = "DELIMITER ;;\nCREATE TRIGGER `tr` BEFORE INSERT ON `t` FOR EACH ROW BEGIN SET @a=(SELECT `x` FROM `%s` LIMIT 1); END;;\nDELIMITER ;\n";
$ctz = "select convert_tz(`d`,'UTC','America/Chicago') AS `x` from `t`";
$nums = implode(',', range(1, 210000));
$ids = implode(',', array_map(fn($i) => "c$i", range(1, 210000)));
rt16_refuse('e1 numbers pad: trigger reads a view over a CONVERT_TZ view', $T . "CREATE VIEW `zv` AS $ctz;\nCREATE VIEW `zw` AS select 1 in ($nums) AS pad, `x` from `zv`;\n" . sprintf($tr, 'zw'));
rt16_refuse('e1b 210000 distinct identifiers pad (cap reached): view refused, never silently dropped', $T . "CREATE VIEW `zv` AS $ctz;\nCREATE VIEW `zw` AS select 1 in ($ids) AS pad, `x` from `zv`;\n" . sprintf($tr, 'zw'));
rt16_refuse('e2 CHECK OPTION chain written through', $T . "CREATE VIEW `zv` AS $ctz;\nCREATE VIEW `zw` AS select 1 in ($ids) AS pad, `x` from `zv` WITH CHECK OPTION;\nINSERT INTO `zw` VALUES (1);\n");
rt16_accept('a long number-only view that reads no CONVERT_TZ view is fine', $T . "CREATE VIEW `ov` AS select 1 in ($nums) AS p, `id` from `t`;\n");
exit($fail > 0 ? 1 : 0);
