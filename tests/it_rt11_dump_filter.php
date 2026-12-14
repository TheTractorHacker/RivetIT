<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/*
 * IT-RT11: deploy/lib/sql_dump_filter.php, round-10 review items. Pure PHP, no database.
 *   - quoted `CONNECTION_ID`()/`VERSION`()/`UUID_SHORT`() in CREATE TABLE expressions: STALE claim, proven refused (still refused at this head)
 *   - an expression hidden after the 4096th token of a wide CREATE TABLE is seen (cap raised for CREATE TABLE only; beyond 200000 tokens refused)
 *   - the random/uuid family is consistent: RANDOM_BYTES()/UUID_V4()/UUID_V7() refused like RAND()/UUID(); a bare "DEFAULT uuid()" column stays legitimate
 * BEFORE/AFTER: RIVETIT_RT11_BASE_FILTER=<older sql_dump_filter.php> runs the same probes against it.
 */
$base = getenv('RIVETIT_RT11_BASE_FILTER') ?: '';
require_once $base !== '' ? $base : (__DIR__ . '/../deploy/lib/sql_dump_filter.php');
$fail = 0;
function rt11_run(string $sql): ?string
{
    $fh = fopen('php://memory', 'w+'); fwrite($fh, $sql); rewind($fh);
    $f = new RivetSqlDumpFilter(['victimdb'], '11.8.2-MariaDB');
    try { $f->run($fh); } catch (RuntimeException $e) { return $e->getMessage(); }
    return null;
}
function rt11_refuse(string $l, string $sql): void { global $fail; $r = rt11_run($sql); if ($r === null) { echo "FAIL  not refused: $l\n"; $fail++; } else { echo "ok    refused: $l\n"; } }
function rt11_accept(string $l, string $sql): void { global $fail; $r = rt11_run($sql); if ($r !== null) { echo "FAIL  wrongly refused: $l => $r\n"; $fail++; } else { echo "ok    accepted: $l\n"; } }
$tab = static fn (string $col): string => "CREATE TABLE `t` (\n  `a` int(11) DEFAULT NULL,\n  $col\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;\n";

// --- the "quoted names are re-allowed" claim (stale) ---------------------------------------------------------------------------------------------------
foreach (['`CONNECTION_ID`()', '`VERSION`()', '`UUID_SHORT`()', '`USER`()', '`DATABASE`()'] as $c) {
    rt11_refuse("DEFAULT ($c)", $tab("`b` bigint DEFAULT ($c),"));
    rt11_refuse("generated AS ($c)", $tab("`b` bigint GENERATED ALWAYS AS ($c + 1) VIRTUAL,"));
    rt11_refuse("CHECK ($c)", $tab("`b` int DEFAULT NULL, CONSTRAINT `ck` CHECK (`b` < $c)"));
}

// --- hidden behind the 4096th token --------------------------------------------------------------------------------------------------------------------
$cols = ''; for ($i = 0; $i < 700; $i++) { $cols .= "  `c$i` int(11) DEFAULT NULL,\n"; }   // ~ 6 tokens each = 4200 tokens
$wide = static fn (string $tail): string => "CREATE TABLE `w` (\n$cols  $tail\n) ENGINE=InnoDB;\n";
rt11_accept('a wide table (700 columns, past 4096 tokens) is still accepted', $wide('`z` int DEFAULT NULL'));
rt11_refuse('`CONNECTION_ID`() after the 4096th token', $wide('`z` bigint DEFAULT (`CONNECTION_ID`())'));
rt11_refuse('quoted VERSION in a CHECK after the 4096th token', $wide('`z` int, CONSTRAINT `ck` CHECK (`z` < `VERSION`())'));
rt11_refuse('UUID_SHORT in a generated column after the 4096th token', $wide('`z` bigint GENERATED ALWAYS AS (`UUID_SHORT`()) VIRTUAL'));
$huge = ''; for ($i = 0; $i < 40000; $i++) { $huge .= "  `c$i` int(11) DEFAULT NULL,\n"; }   // ~240000 tokens
rt11_refuse('a CREATE TABLE past 200000 tokens is refused, not silently half-checked', "CREATE TABLE `h` (\n$huge  `z` int\n) ENGINE=InnoDB;\n");

// --- random / uuid family ------------------------------------------------------------------------------------------------------------------------------
foreach (['RAND()', 'UUID()', 'RANDOM_BYTES(8)', 'UUID_V4()', 'UUID_V7()', '`RANDOM_BYTES`(8)', 'SYS_GUID()'] as $f) {
    rt11_refuse("generated column AS ($f)", $tab("`b` varbinary(64) GENERATED ALWAYS AS ($f) VIRTUAL,"));
    rt11_refuse("CHECK with $f", $tab("`b` int DEFAULT NULL, CONSTRAINT `ck` CHECK ($f IS NOT NULL)"));
}
rt11_refuse('DEFAULT around a branch: IF(uuid() ...)', $tab("`b` varchar(36) DEFAULT (IF(USER() LIKE 'x%', uuid(), '')),"));
rt11_refuse('DEFAULT uuid() + something', $tab("`b` varchar(40) DEFAULT (concat(uuid(), 'x')),"));
rt11_refuse('DEFAULT (RANDOM_BYTES(8)) is refused (not a bare uuid generator)', $tab("`b` varbinary(8) DEFAULT (RANDOM_BYTES(8)),"));
rt11_refuse("IT-RT12: a bare DEFAULT uuid() (the host MAC is in a v1 UUID)", $tab("`b` uuid NOT NULL DEFAULT uuid(),"));
rt11_accept("IT-RT12: a bare DEFAULT uuid_v4() column (random class)", $tab("`b` uuid NOT NULL DEFAULT uuid_v4(),"));
rt11_accept('a bare DEFAULT (uuid_v7()) column followed by an attribute', $tab("`b` uuid DEFAULT (uuid_v7()) COMMENT 'id',"));
rt11_refuse("IT-RT12: DEFAULT uuid() in the last column", "CREATE TABLE `t` (\n  `a` int,\n  `b` uuid DEFAULT uuid()\n) ENGINE=InnoDB;\n");

// --- multi-table DROP --------------------------------------------------------------------------------------------------------------------------------
rt11_accept('DROP TABLE IF EXISTS a, b', "DROP TABLE IF EXISTS `a`, `b`;\n");
rt11_accept('DROP VIEW IF EXISTS a, b, c', "DROP VIEW IF EXISTS `a`, `b`, `c`;\n");
rt11_refuse('DROP TABLE a, b without IF EXISTS (the second name may not exist)', "DROP TABLE `a`, `b`;\n");
rt11_refuse('DROP TABLE a, b.c (qualified)', "DROP TABLE IF EXISTS `a`, `other`.`c`;\n");
rt11_refuse('DROP TABLE a, (trailing comma)', "DROP TABLE IF EXISTS `a`,;\n");
rt11_refuse('DROP TABLE a b', "DROP TABLE IF EXISTS `a` `b`;\n");
rt11_refuse('DROP TRIGGER a, b (lists are for tables and views only)', "DROP TRIGGER IF EXISTS `a`, `b`;\n");
rt11_refuse('DROP TABLE a, b CASCADE-ish tail', "DROP TABLE IF EXISTS `a`, `b` WAIT 5;\n");
echo $fail === 0 ? "ALL OK\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
