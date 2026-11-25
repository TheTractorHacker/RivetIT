<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/*
 * IT-RT8: the setup-wizard restore runs the account check and the dump filter BEFORE it drops anything, and importSqlFile no longer drops comment / DELIMITER
 * lines inside a statement. Source checks plus a fake mysqli for setupCheckRestoreSql (no database).
 */
$root = dirname(__DIR__);
$fail = 0;
$ok = function (bool $c, string $l) use (&$fail): void { echo ($c ? 'ok    ' : 'FAIL  ') . $l . "\n"; if (!$c) { $fail++; } };
require_once $root . '/setup/setup_functions.php';
$idx = (string) file_get_contents($root . '/setup/index.php');
$pCheck = strpos($idx, 'setupCheckRestoreSql($mysqli, $sqlPath)');
$pDrop = strpos($idx, 'DROP ', (int) $pCheck);
$pImport = strpos($idx, 'importSqlFile($mysqli, $sqlPath, $restoreCtx)');
$ok($pCheck !== false && $pDrop !== false && $pCheck < $pDrop && $pCheck < $pImport, 'setup/index.php calls setupCheckRestoreSql before the drop-all and the import');

final class RtFakeResult { public function __construct(private array $rows) {} public function fetch_row() { return array_shift($this->rows) ?? null; } }
final class RtFakeDb
{
    public string $server_info = '11.8.2-MariaDB';
    public array $log = [];
    public function __construct(private array $grants, private array $public = [], private array $schemas = ['app', 'information_schema']) {}
    #[\ReturnTypeWillChange]
    public function query(string $q, int $m = MYSQLI_STORE_RESULT)
    {
        $this->log[] = $q;
        return match (true) {
            $q === 'SELECT DATABASE()' => new RtFakeResult([['app']]),
            $q === 'SHOW DATABASES' => new RtFakeResult(array_map(fn ($n) => [$n], $this->schemas)),
            $q === 'SHOW GRANTS' => new RtFakeResult(array_map(fn ($g) => [$g], $this->grants)),
            $q === 'SHOW GRANTS FOR PUBLIC' => new RtFakeResult(array_map(fn ($g) => [$g], $this->public)),
            $q === 'SELECT CURRENT_USER()' => new RtFakeResult([['app@localhost']]),
            default => true,
        };
    }
}
$conf = ["GRANT USAGE ON *.* TO `app`@`localhost`", "GRANT ALL PRIVILEGES ON `app`.* TO `app`@`localhost`"];
$tmp = sys_get_temp_dir() . '/rt8_setup_' . bin2hex(random_bytes(4)); mkdir($tmp);
$good = "$tmp/good.sql"; file_put_contents($good, "DROP TABLE IF EXISTS `t1`;\nCREATE TABLE `t1` (`id` int) ENGINE=InnoDB;\nINSERT INTO `t1` VALUES (1);\n");
$evil = "$tmp/evil.sql"; file_put_contents($evil, "CREATE TABLE `t1` (`id` int);\nINSERT INTO `t1` VALUES (1);\nGRANT ALL ON *.* TO 'x'@'%';\n");
$cross = "$tmp/cross.sql"; file_put_contents($cross, "CREATE TABLE `t1` (`id` int);\nCREATE VIEW `v` AS select * from `mysql`.`user`;\n");
$try = function (RtFakeDb $db, string $f): ?string { try { setupCheckRestoreSql($db, $f); return null; } catch (RuntimeException $e) { return $e->getMessage(); } };
$ok($try(new RtFakeDb($conf), $good) === null, 'a confined account with a plain dump passes');
$r = $try(new RtFakeDb($conf), $evil);
$ok($r !== null && str_contains($r, 'refused by the dump checker'), 'a dump with GRANT is refused: ' . substr((string) $r, 0, 80));
$r = $try(new RtFakeDb($conf), $cross);
$ok($r !== null && str_contains($r, 'refused by the dump checker'), 'a view reading another schema is refused');
$r = $try(new RtFakeDb($conf, [], ['app', 'information_schema', 'other']), $good);
$ok($r !== null && str_contains($r, 'other schemas'), 'IT-RT9: an account that can see another schema is refused (parity with the CLI)');
$r = $try(new RtFakeDb(["GRANT ALL PRIVILEGES ON *.* TO `root`@`localhost` WITH GRANT OPTION"]), $good);
$ok($r !== null && str_contains($r, 'not limited to the application schema'), 'a root / shared account is refused: ' . substr((string) $r, 0, 60));
$r = $try(new RtFakeDb($conf, ["GRANT FILE ON *.* TO PUBLIC"]), $good);
$ok($r !== null && str_contains($r, 'not limited to the application schema'), 'a grant TO PUBLIC with a global privilege is refused');
$db = new RtFakeDb($conf); $try($db, $good);
$ok(in_array("SET NAMES utf8mb4", $db->log, true) && count(array_filter($db->log, fn ($q) => str_contains($q, 'sql_mode'))) === 1 && in_array('SET SESSION max_statement_time = 900', $db->log, true), 'the session is pinned after the checks pass');
$ok($try(new RtFakeDb($conf), "$tmp/nonexistent_filter_not_used.sql") !== null, 'an unreadable dump is refused');
$r = (function () use ($conf, $good): ?string { try { setupCheckRestoreSql(new RtFakeDb($conf), $good, '/nonexistent/filter.php'); return null; } catch (RuntimeException $e) { return $e->getMessage(); } })();
$ok($r !== null && str_contains($r, 'dump checker'), 'a missing filter file fails closed');

// importSqlFile: a "--" / "#" / DELIMITER line inside a statement is part of the statement (what the server reads)
final class RtRecDb
{
    public array $sent = [];
    public function __construct() {}
    #[\ReturnTypeWillChange]
    public function query(string $q) { if (!preg_match('/^(COMMIT|ROLLBACK|SET autocommit)/i', $q)) { $this->sent[] = $q; } return true; }
    #[\ReturnTypeWillChange]
    public function more_results() { return false; }
}
$f = "$tmp/imp.sql"; file_put_contents($f, "-- header\nINSERT INTO t VALUES ('a\n-- not a comment, inside the string\nb');\n-- between statements\nINSERT INTO t VALUES (2);\n");
$rec = new RtRecDb(); importSqlFile($rec, $f);
$ok(count($rec->sent) === 2 && str_contains($rec->sent[0], '-- not a comment, inside the string') && str_contains($rec->sent[1], '(2)'), 'a "--" line inside a string literal stays in the statement; comments between statements stay out of the way');
$f = "$tmp/imp2.sql"; file_put_contents($f, "DELIMITER \$\$\nCREATE TRIGGER a BEFORE INSERT ON t FOR EACH ROW BEGIN SET NEW.a = 1; END\$\$\nDELIMITER ;\nINSERT INTO t VALUES (1);\n");
$rec = new RtRecDb(); importSqlFile($rec, $f);
$ok(count($rec->sent) === 2 && str_contains($rec->sent[0], 'END') && !str_contains($rec->sent[0], '$$'), 'DELIMITER blocks between statements still work');

array_map('unlink', glob("$tmp/*") ?: []); rmdir($tmp);
echo $fail === 0 ? "\nALL OK\n" : "\n$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
