<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/*
 * IT-RT9 (setup/setup_functions.php, setup/index.php): no database.
 *   - SHOW GRANTS FOR PUBLIC throwing (mysqli exception mode on a server with no PUBLIC) is "no PUBLIC grants", not a refusal
 *   - importSqlFile splits with the dump checker's own scan: the "-- x;" PoC is ONE statement, comments / strings / DELIMITER behave like the client,
 *     and a later result set's error is not lost
 *   - the account gates of the CLI (role, visible schemas), the binary-log gate and max_allowed_packet; the visitor-facing text carries no server detail
 */
$root = dirname(__DIR__);
$fail = 0;
$ok = function (bool $c, string $l) use (&$fail): void { echo ($c ? 'ok    ' : 'FAIL  ') . $l . "\n"; if (!$c) { $fail++; } };
require_once $root . '/setup/setup_functions.php';

final class R9Res { public function __construct(private array $rows) {} public function fetch_row() { return array_shift($this->rows) ?? null; } }
final class R9Db
{
    public string $server_info = '10.6.18-MariaDB';   // no PUBLIC before 10.11
    public array $log = [];
    public array $sent = [];
    public int $next = 0;
    public function __construct(public array $o = []) {}
    #[\ReturnTypeWillChange]
    public function query(string $q, int $m = MYSQLI_STORE_RESULT)
    {
        $this->log[] = $q;
        $g = $this->o['grants'] ?? ["GRANT USAGE ON *.* TO `app`@`localhost`", "GRANT ALL PRIVILEGES ON `app`.* TO `app`@`localhost`"];
        switch (true) {
            case $q === 'SELECT DATABASE()': return new R9Res([['app']]);
            case $q === 'SHOW DATABASES': return new R9Res(array_map(fn ($n) => [$n], $this->o['schemas'] ?? ['app', 'information_schema']));
            case $q === 'SHOW GRANTS': return new R9Res(array_map(fn ($x) => [$x], $g));
            case $q === 'SHOW GRANTS FOR PUBLIC':
                if (empty($this->o['has_public'])) { throw new mysqli_sql_exception("You have an error in your SQL syntax; check the manual ... near 'PUBLIC' at line 1", 1064); }
                return new R9Res(array_map(fn ($x) => [$x], $this->o['public'] ?? []));
            case $q === 'SELECT CURRENT_USER()': return new R9Res([['app@localhost']]);
            case str_contains($q, 'CURRENT_ROLE'): return new R9Res([[$this->o['role'] ?? '']]);
            case str_contains($q, 'APPLICABLE_ROLES'): return new R9Res([[(string) ($this->o['roles'] ?? 0)]]);
            case str_contains($q, 'log_bin_trust'): return new R9Res([[$this->o['logbin'] ?? '0', $this->o['trust'] ?? '1']]);
            case $q === 'SELECT @@max_allowed_packet': return new R9Res([[(string) ($this->o['packet'] ?? 16777216)]]);
        }
        if (preg_match('/^(COMMIT|ROLLBACK|SET autocommit|SET NAMES|SET SESSION)/i', $q)) { return true; }
        $this->sent[] = $q;   // IT-RT10: the importer sends ONE statement per query()
        return !empty($this->o['next_fails']) ? false : true;
    }
    #[\ReturnTypeWillChange] public function multi_query(string $q) { $this->sent[] = $q; $this->next = (int) ($this->o['more'] ?? 0); return true; }
    #[\ReturnTypeWillChange] public function more_results() { return $this->next > 0; }
    #[\ReturnTypeWillChange] public function next_result() { $this->next--; return !empty($this->o['next_fails']) ? false : true; }
    public string $error = 'Table doesn\'t exist';
}
$tmp = sys_get_temp_dir() . '/rt9_setup_' . bin2hex(random_bytes(4)); mkdir($tmp);
$good = "$tmp/good.sql"; file_put_contents($good, "DROP TABLE IF EXISTS `t1`;\nCREATE TABLE `t1` (`id` int) ENGINE=InnoDB;\nINSERT INTO `t1` VALUES (1);\n");
$try = function (R9Db $db, string $f): array { try { return [setupCheckRestoreSql($db, $f), null]; } catch (RuntimeException $e) { return [null, $e]; } };

// --- SHOW GRANTS FOR PUBLIC under exception mode ---------------------------------------------------------------------------------------------------------
[$ctx, $e] = $try(new R9Db(), $good);
$ok($e === null && is_array($ctx), 'a server with no PUBLIC (statement throws) does not refuse a legitimate restore: ' . ($e ? $e->getMessage() : 'passed'));
[$ctx, $e] = $try(new R9Db(['has_public' => true, 'public' => ['GRANT FILE ON *.* TO PUBLIC']]), $good);
$ok($e !== null && str_contains($e->getMessage(), 'not limited'), 'a PUBLIC grant on a server that has PUBLIC is still seen');
// --- CLI parity ----------------------------------------------------------------------------------------------------------------------------------------
[, $e] = $try(new R9Db(['role' => 'r_admin']), $good);
$ok($e instanceof SetupRestoreRefused && str_contains($e->getMessage(), 'active role'), 'an active role is refused');
[, $e] = $try(new R9Db(['roles' => 2]), $good);
$ok($e instanceof SetupRestoreRefused && str_contains($e->getMessage(), 'role(s)'), 'an account that can use roles is refused');
[, $e] = $try(new R9Db(['schemas' => ['app', 'information_schema', 'billing']]), $good);
$ok($e instanceof SetupRestoreRefused && str_contains($e->getMessage(), 'other schemas'), 'an account that sees another schema is refused');
$ok($e !== null && !str_contains($e->publicMessage(), 'billing') && !str_contains($e->publicMessage(), 'GRANT'), 'the text for the visitor names no schema and no grant');
// binary log gate
$trg = "$tmp/trg.sql"; file_put_contents($trg, "DELIMITER \$\$\nCREATE TRIGGER `tr` BEFORE INSERT ON `t1` FOR EACH ROW BEGIN SET NEW.id = 1; END\$\$\nDELIMITER ;\n");
[, $e] = $try(new R9Db(['logbin' => '1', 'trust' => '0']), $trg);
$ok($e instanceof SetupRestoreRefused && str_contains($e->getMessage(), 'binary log'), 'log_bin=1 + trust=0: a trigger dump is refused before anything is dropped');
[$c, $e] = $try(new R9Db(['logbin' => '1', 'trust' => '1']), $trg);
$ok($e === null, 'with trust_function_creators=1 the same dump passes');
[, $e] = $try(new R9Db(['logbin' => '1', 'trust' => '0']), $good);
$ok($e === null, 'a dump with no trigger / function passes on a binlogged server');
// packet size
[, $e] = $try(new R9Db(['packet' => 1024]), $good); $ok($e === null, 'small statements fit a small packet');
$bigf = "$tmp/big.sql"; file_put_contents($bigf, "INSERT INTO `t1` VALUES ('" . str_repeat('a', 5000) . "');\n");
[, $e] = $try(new R9Db(['packet' => 1024]), $bigf);
$ok($e instanceof SetupRestoreRefused && str_contains($e->getMessage(), 'max_allowed_packet'), 'a statement bigger than max_allowed_packet is refused up front');
// the refusal shown to the visitor
$evil = "$tmp/evil.sql"; file_put_contents($evil, "CREATE TABLE `t1` (`id` int);\nCREATE VIEW `v` AS select * from `mysql`.`user`;\n");
[, $e] = $try(new R9Db(), $evil);
$ok($e instanceof SetupRestoreRefused && str_contains($e->getMessage(), 'mysql') && !str_contains($e->publicMessage(), 'mysql') && str_contains($e->publicMessage(), 'line 2'), 'checker refusal: detail in the log text, only the line number for the visitor');
$idx = (string) file_get_contents($root . '/setup/index.php');
$ok(str_contains($idx, 'publicMessage()') && !str_contains($idx, 'function importSqlFile'), 'setup/index.php shows the public text and carries no second importSqlFile copy');

// --- importSqlFile: the checker's scan decides --------------------------------------------------------------------------------------------------------------
$poc = "$tmp/poc.sql"; file_put_contents($poc, "CREATE TABLE `zz1` (`a` int) -- x;\nENGINE=InnoDB;\nCREATE TABLE `zz2` (`a` int);\n");
$db = new R9Db(); importSqlFile($db, $poc);
$ok(count($db->sent) === 2 && str_contains($db->sent[0], 'ENGINE=InnoDB') && str_starts_with($db->sent[0], 'CREATE TABLE'), 'PoC "-- x;" line: the SET is part of the DROP statement (a syntax error for the server), not a statement of its own (' . count($db->sent) . ' sent)');
// the old importer split exactly where the comment's ";" is
$f = "$tmp/imp.sql"; file_put_contents($f, "-- header\nINSERT INTO t VALUES ('a\n-- inside the string\nb');\n-- between statements\nINSERT INTO t VALUES (2);\n");
$db = new R9Db(); importSqlFile($db, $f);
$ok(count($db->sent) === 2 && str_contains($db->sent[0], '-- inside the string') && str_contains($db->sent[1], '(2)'), 'a "--" line inside a string literal stays in the statement');
$f = "$tmp/imp2.sql"; file_put_contents($f, "DELIMITER \$\$\nCREATE TRIGGER a BEFORE INSERT ON t FOR EACH ROW BEGIN SET NEW.a = 1; END\$\$\nDELIMITER ;\nINSERT INTO t VALUES (1)");
$db = new R9Db(); importSqlFile($db, $f);
$ok(count($db->sent) === 2 && str_ends_with($db->sent[0], 'END') && str_contains($db->sent[1], 'VALUES (1)'), 'DELIMITER blocks and a last statement without a delimiter');
$db = new R9Db(['next_fails' => true]);
try { importSqlFile($db, $good); $ok(false, 'a failing statement is raised'); } catch (RuntimeException $e) { $ok(str_contains($e->getMessage(), 'SQL error'), 'a failing statement is raised, not dropped'); }
$f = "$tmp/refused.sql"; file_put_contents($f, "INSERT INTO t VALUES (1);\nGRANT ALL ON *.* TO 'x'@'%';\nINSERT INTO t VALUES (3);\n");
$db = new R9Db();
try { importSqlFile($db, $f); $ok(false, 'a statement the checker refuses stops the importer'); } catch (RuntimeException $e) { $ok(count($db->sent) === 1, 'a statement the checker refuses stops the importer before it is sent (1 statement ran)'); }

array_map('unlink', glob("$tmp/*") ?: []); rmdir($tmp);
echo $fail === 0 ? "\nALL OK\n" : "\n$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
