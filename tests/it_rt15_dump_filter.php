<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/*
 * IT-RT15 (lane B): deploy/lib/sql_dump_filter.php. Pure PHP. BEFORE: RIVETIT_RT15_BASE_FILTER=<7a4c2fd03 sql_dump_filter.php> (the new assertions then FAIL, which is the point).
 *  - CREATE VIEW IF NOT EXISTS recorded the view as "if"; views / triggers longer than 4096 tokens lost the names after the cap; a later CREATE OR REPLACE VIEW forgot
 *    what the first definition read (INSERT through it in between)
 *  - SET time_zone = -5; bare DROP / LOCK names (reserved words); TRIM/EXTRACT ... FROM inside CONVERT_TZ; an all-caps own schema vs a lower-case bare word;
 *    a column named begin no longer switches the "-- " comment check off
 */
$base = getenv('RIVETIT_RT15_BASE_FILTER') ?: '';
require_once $base !== '' ? $base : (__DIR__ . '/../deploy/lib/sql_dump_filter.php');
$fail = 0;
function rt15_run(string $sql, ?string $own = null, bool $ci = false): ?string
{
    $fh = fopen('php://memory', 'w+'); fwrite($fh, $sql); rewind($fh);
    $f = new RivetSqlDumpFilter($own !== null ? ['victimdb', $own] : ['victimdb'], '11.8.2-MariaDB');
    if ($own !== null && method_exists($f, 'setOwnSchema')) { $f->setOwnSchema($own, $ci); }
    try { $f->run($fh); } catch (RuntimeException $e) { return $e->getMessage(); }
    return null;
}
function rt15_refuse(string $l, string $sql, ?string $own = null, bool $ci = false): void { global $fail; $r = rt15_run($sql, $own, $ci); if ($r === null) { echo "FAIL  not refused: $l\n"; $fail++; } else { echo "ok    refused: $l (" . substr($r, 0, 60) . ")\n"; } }
function rt15_accept(string $l, string $sql, ?string $own = null, bool $ci = false): void { global $fail; $r = rt15_run($sql, $own, $ci); if ($r !== null) { echo "FAIL  wrongly refused: $l => $r\n"; $fail++; } else { echo "ok    accepted: $l\n"; } }
$T = "CREATE TABLE `t` (`d` datetime, `id` int) ENGINE=InnoDB;\n";
$tr = "DELIMITER ;;\nCREATE TRIGGER `tr` BEFORE INSERT ON `t` FOR EACH ROW BEGIN SET @a=(SELECT `x` FROM `%s` LIMIT 1); END;;\nDELIMITER ;\n";
$ctz = "select convert_tz(`d`,'UTC','America/Chicago') AS `x` from `t`";
$pad = implode(' + ', array_fill(0, 2200, '1'));
rt15_refuse('control: a trigger reading a plain CONVERT_TZ view', $T . "CREATE VIEW `zv` AS $ctz;\n" . sprintf($tr, 'zv'));
rt15_refuse('a1 CREATE VIEW IF NOT EXISTS + trigger', $T . "CREATE VIEW IF NOT EXISTS `zv` AS $ctz;\n" . sprintf($tr, 'zv'));
rt15_refuse('a2 IF NOT EXISTS + INSERT through a WITH CHECK OPTION view', $T . "CREATE VIEW IF NOT EXISTS `zv` AS $ctz WITH CHECK OPTION;\nINSERT INTO `zv` VALUES (1);\n");
rt15_refuse('a1b IF NOT EXISTS view over a CONVERT_TZ view, read by a trigger', $T . "CREATE VIEW `zv` AS $ctz;\nCREATE VIEW IF NOT EXISTS `ov` AS select `x` from `zv`;\n" . sprintf($tr, 'ov'));
rt15_refuse('a3 a view over a CONVERT_TZ view whose reference sits after token 4096', $T . "CREATE VIEW `zv` AS $ctz;\nCREATE VIEW `ov` AS select $pad AS `p`, `x` from `zv`;\n" . sprintf($tr, 'ov'));
rt15_refuse('a3b a trigger that names the view only after token 4096', $T . "CREATE VIEW `zv` AS $ctz;\nDELIMITER ;;\nCREATE TRIGGER `tr` BEFORE INSERT ON `t` FOR EACH ROW BEGIN SET @a = $pad; SET @b=(SELECT `x` FROM `zv` LIMIT 1); END;;\nDELIMITER ;\n");
// IT-RT17: a3 / a3b must be refused for THE REASON under test (the CONVERT_TZ view named in a trigger / routine body), not for an unrelated one
foreach (['a3' => $T . "CREATE VIEW `zv` AS $ctz;\nCREATE VIEW `ov` AS select $pad AS `p`, `x` from `zv`;\n" . sprintf($tr, 'ov'),
          'a3b' => $T . "CREATE VIEW `zv` AS $ctz;\nDELIMITER ;;\nCREATE TRIGGER `tr` BEFORE INSERT ON `t` FOR EACH ROW BEGIN SET @a = $pad; SET @b=(SELECT `x` FROM `zv` LIMIT 1); END;;\nDELIMITER ;\n"] as $n => $q) {
    $m = (string) rt15_run($q);
    // a3b: a trigger body longer than 4096 tokens is refused as a block it cannot verify (fail closed) before the view name is even looked at: that is the asserted reason
    $need = $n === 'a3b' ? 'only accepted in one BEGIN' : 'mentions the view';
    if (!str_contains($m, $need)) { echo "FAIL  $n refused for another reason: " . substr($m, 0, 120) . "\n"; $fail++; } else { echo "ok    $n refusal message is the expected one ($need)\n"; }
}
rt15_refuse('ND15 view redefined after the INSERT through it', $T . "CREATE VIEW `zv` AS $ctz;\nCREATE VIEW `w` AS select `x` from `zv` WITH CHECK OPTION;\nINSERT INTO `w` VALUES (1);\nCREATE OR REPLACE VIEW `w` AS select 1 AS `x`;\n");
rt15_accept('a CONVERT_TZ view nobody reads is still fine (the shipped rpt_ views)', $T . "CREATE VIEW `zv` AS $ctz;\n");
rt15_accept('a long view with no CONVERT_TZ in the chain is fine', $T . "CREATE VIEW `ov` AS select $pad AS `p`, `id` from `t`;\n" . sprintf($tr, 'ov'));
rt15_refuse('SET time_zone = -5', "SET time_zone = -5;\n");
rt15_refuse('SET time_zone = 5', "SET time_zone = 5;\n");
rt15_accept("SET time_zone = '+00:00'", "SET time_zone = '+00:00';\n");
foreach (['ORDER', 'GROUP', 'LIMIT', 'UNION', 'JOIN', 'DELETE', 'CREATE'] as $w) {
    rt15_refuse("DROP TABLE IF EXISTS $w (bare reserved word)", "DROP TABLE IF EXISTS $w;\n");
}
rt15_refuse('LOCK TABLES LIMIT WRITE', "LOCK TABLES LIMIT WRITE;\n");
rt15_accept('DROP TABLE IF EXISTS `order`', "DROP TABLE IF EXISTS `order`;\n");
rt15_accept('LOCK TABLES `t` WRITE', "LOCK TABLES `t` WRITE;\n");
rt15_accept("CONVERT_TZ(TRIM(BOTH ' ' FROM a),...) in a view", $T . "CREATE VIEW `v` AS select convert_tz(TRIM(BOTH ' ' FROM `d`),'UTC','Europe/Paris') AS `x` from `t`;\n");
rt15_accept('CONVERT_TZ(CAST(EXTRACT(YEAR FROM d) AS CHAR),...)', $T . "CREATE VIEW `v` AS select convert_tz(CAST(EXTRACT(YEAR FROM `d`) AS CHAR),'UTC','Europe/Paris') AS `x` from `t`;\n");
rt15_refuse('CONVERT_TZ((SELECT ...),...) still refused', $T . "CREATE VIEW `v` AS select convert_tz((select max(`d`) from `t`),'UTC','Europe/Paris') AS `x` from `t`;\n");
rt15_refuse('CONVERT_TZ(TRIM(BOTH x FROM (SELECT ...)),...) still refused', $T . "CREATE VIEW `v` AS select convert_tz(TRIM(BOTH ' ' FROM (select `d` from `t`)),'UTC','Europe/Paris') AS `x` from `t`;\n");
rt15_refuse('CONVERT_TZ(a FROM t, ...) still refused', $T . "CREATE VIEW `v` AS select convert_tz(`d` FROM `t`,'UTC','Europe/Paris') AS `x` from `t`;\n");
// own schema: bare words reach the filter upper-cased, so only a `quoted` name can match the exact case
$vw = "CREATE VIEW `v` AS select 1 AS `a` from %s.`t`;\n";
rt15_refuse('all-caps own schema: bare lower-case rivetit.t in a view is not an exact match', sprintf($vw, 'rivetit'), 'RIVETIT');
rt15_accept('own schema `RIVETIT` quoted exact in a view', sprintf($vw, '`RIVETIT`'), 'RIVETIT');
// "-- " comment holding the delimiter in a BEGIN-less routine: a column / alias named begin does not switch the check off
$tb = "CREATE TABLE `t` (`begin` int) ENGINE=InnoDB;\n";
rt15_refuse('column named begin in the routine', $tb . "CREATE PROCEDURE `p1`() INSERT INTO `t` (begin) VALUES (1)\n-- c;\n;\n");
rt15_refuse('alias named begin in the routine', $tb . "CREATE PROCEDURE `p1`() INSERT INTO `t` SELECT 1 AS begin\n-- c;\n;\n");
rt15_accept('a real BEGIN block with a comment is fine', $tb . "DELIMITER ;;\nCREATE PROCEDURE `p1`() BEGIN INSERT INTO `t` VALUES (1);\n-- fine\nEND;;\nDELIMITER ;\n");
// 20000 comment lines in one routine: not quadratic
$t0 = microtime(true);
$big = $tb . "DELIMITER ;;\nCREATE PROCEDURE `p1`() BEGIN\n" . str_repeat("-- c\nINSERT INTO `t` VALUES (1);\n", 20000) . "END;;\nDELIMITER ;\n";
rt15_run($big);
$el = microtime(true) - $t0;
if ($el > 5.0) { echo "FAIL  comment lines took {$el}s\n"; $fail++; } else { echo "ok    20000 comment lines: " . round($el, 2) . "s\n"; }
// DEFAULT uuid_v4()/uuid_v7() stays fine alone, but no CHECK / generated column may share the table (they could read the random value)
rt15_accept('DEFAULT uuid_v7() alone', "CREATE TABLE `u` (`id` uuid NOT NULL DEFAULT uuid_v7(), `n` int) ENGINE=InnoDB;\n");
rt15_refuse('DEFAULT uuid_v4() + column CHECK', "CREATE TABLE `u` (`id` uuid DEFAULT uuid_v4() CHECK (`id` > '8'), `n` int) ENGINE=InnoDB;\n");
rt15_refuse('DEFAULT uuid_v4() + generated column', "CREATE TABLE `u` (`id` uuid DEFAULT uuid_v4(), `g` int AS (`id` > '8') VIRTUAL) ENGINE=InnoDB;\n");
rt15_refuse('DEFAULT uuid_v4() + table CHECK', "CREATE TABLE `u` (`id` uuid DEFAULT uuid_v4(), CONSTRAINT `c` CHECK (`id` > '8')) ENGINE=InnoDB;\n");
rt15_accept('a CHECK without any uuid default', "CREATE TABLE `u` (`n` int CHECK (`n` > 0)) ENGINE=InnoDB;\n");
echo $fail === 0 ? "ALL OK\n" : "FAILED: $fail\n";
exit($fail === 0 ? 0 : 1);
