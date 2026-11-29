<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT18: bare names 12e / 1e are identifiers (digits+E with no exponent digits); 1e5 is a number. BEFORE: RIVETIT_RT17_BASE_FILTER=<532ad2e99 sql_dump_filter.php>. */
$base = getenv('RIVETIT_RT17_BASE_FILTER') ?: '';
require_once $base !== '' ? $base : (__DIR__ . '/../deploy/lib/sql_dump_filter.php');
$fail = 0;
function rt18_run(string $sql): ?string
{
    $fh = fopen('php://memory', 'w+'); fwrite($fh, $sql); rewind($fh);
    $f = new RivetSqlDumpFilter(['victimdb'], '11.8.2-MariaDB');
    try { $f->run($fh); } catch (RuntimeException $e) { return $e->getMessage(); }
    return null;
}
$T = "CREATE TABLE `t` (`d` datetime, `id` int) ENGINE=InnoDB;\n";
$tr = "DELIMITER ;;\nCREATE TRIGGER `tr` BEFORE INSERT ON `t` FOR EACH ROW BEGIN SET @a=(SELECT `x` FROM `zw` LIMIT 1); END;;\nDELIMITER ;\n";
$ctz = "select convert_tz(`d`,'UTC','America/Chicago') AS `x` from `t`";
$pad = implode(',', range(1, 2200));
foreach (['12e', '1e', '12E'] as $n) {
    $r = rt18_run($T . "CREATE VIEW `$n` AS $ctz;\nCREATE VIEW `zw` AS select 1 in ($pad) AS p, x from $n;\n" . $tr);
    if ($r === null) { echo "FAIL  not refused: padded view over bare name $n\n"; $fail++; } else { echo "ok    refused: $n\n"; }
}
$r = rt18_run($T . "CREATE VIEW `ov` AS select 1e5 in ($pad) AS p, `id` from `t`;\n");
if ($r !== null) { echo "FAIL  1e5 control wrongly refused: $r\n"; $fail++; } else { echo "ok    accepted: 1e5 stays a number\n"; }
exit($fail ? 1 : 0);
