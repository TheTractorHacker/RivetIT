<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/*
 * IT-RT10 (setup/setup_functions.php): no database. A fake connection whose probes can FAIL with an errno (a real server under --skip-show-database fails
 * SHOW DATABASES with 1227). BEFORE: RIVETIT_RT10_BASE_ROOT=<checkout of c417cfc66> runs the same probes against the old setup_functions.php.
 *   - a failed SHOW DATABASES falls back to information_schema.SCHEMATA; with neither, nothing is imported (it used to be an EMPTY schema list)
 *   - a role probe that fails for another reason than "this server has no such feature" is a refusal, a missing feature is not
 *   - the importer sends ONE statement per query() and leaves the connection autocommit again
 */
$root = getenv('RIVETIT_RT10_BASE_ROOT') ?: dirname(__DIR__);
$fail = 0;
$ok = function (bool $c, string $l) use (&$fail): void { echo ($c ? 'ok    ' : 'FAIL  ') . $l . "\n"; if (!$c) { $fail++; } };
require_once $root . '/setup/setup_functions.php';

final class R10Res { public function __construct(private array $rows) {} public function fetch_row() { return array_shift($this->rows) ?? null; } }
final class R10Db
{
    public string $server_info = '11.8.2-MariaDB';
    public int $errno = 0;
    public array $sent = [];
    public array $ctl = [];
    public function __construct(public array $o = []) {}
    #[\ReturnTypeWillChange]
    public function query(string $q, int $m = MYSQLI_STORE_RESULT)
    {
        foreach (($this->o['fail'] ?? []) as $needle => $errno) {
            if (str_contains($q, $needle)) { $this->errno = $errno; throw new mysqli_sql_exception('probe failed', $errno); }
        }
        $this->errno = 0;
        if (preg_match('/^(COMMIT|ROLLBACK|SET autocommit)/i', $q)) { $this->ctl[] = $q; return true; }
        switch (true) {
            case $q === 'SELECT DATABASE()': return new R10Res([['app']]);
            case $q === 'SHOW DATABASES': return new R10Res([['app'], ['information_schema']]);
            case str_contains($q, 'information_schema.SCHEMATA'): return new R10Res(array_map(fn ($n) => [$n], $this->o['schemata'] ?? ['app', 'information_schema']));
            case $q === 'SHOW GRANTS': return new R10Res([["GRANT USAGE ON *.* TO `app`@`localhost`"], ["GRANT ALL PRIVILEGES ON `app`.* TO `app`@`localhost`"]]);
            case $q === 'SHOW GRANTS FOR PUBLIC': throw new mysqli_sql_exception('syntax', 1064);
            case $q === 'SELECT CURRENT_USER()': return new R10Res([['app@localhost']]);
            case str_contains($q, 'CURRENT_ROLE'): return new R10Res([['']]);
            case str_contains($q, 'APPLICABLE_ROLES'): return new R10Res([['0']]);
            case str_contains($q, 'log_bin_trust'): return new R10Res([['0', '1']]);
            case $q === 'SELECT @@max_allowed_packet': return new R10Res([['16777216']]);
        }
        if (!preg_match('/^SET /i', $q)) { $this->sent[] = $q; }
        return true;
    }
    #[\ReturnTypeWillChange] public function multi_query(string $q) { $this->sent[] = 'MULTI:' . $q; return true; }
    #[\ReturnTypeWillChange] public function more_results() { return false; }
    #[\ReturnTypeWillChange] public function next_result() { return true; }
    public string $error = '';
}
$tmp = sys_get_temp_dir() . '/rt10_setup_' . bin2hex(random_bytes(4)); mkdir($tmp);
register_shutdown_function(static function () use ($tmp): void { foreach (glob("$tmp/*") ?: [] as $f) { @unlink($f); } @rmdir($tmp); });
$good = "$tmp/good.sql"; file_put_contents($good, "DROP TABLE IF EXISTS `t1`;\nCREATE TABLE `t1` (`id` int) ENGINE=InnoDB;\nINSERT INTO `t1` VALUES (1);\n");
$try = function (R10Db $db) use ($good): array { try { return [setupCheckRestoreSql($db, $good), null]; } catch (RuntimeException $e) { return [null, $e]; } };

// --- SHOW DATABASES failing (--skip-show-database) -----------------------------------------------------------------------------------------------------
[$ctx, $e] = $try(new R10Db(['fail' => ['SHOW DATABASES' => 1227]]));
$ok($e === null && ($ctx['schemas'] ?? []) === ['app', 'information_schema'], 'SHOW DATABASES fails: the schema list comes from information_schema.SCHEMATA (' . json_encode($ctx['schemas'] ?? $e?->getMessage()) . ')');
[$ctx, $e] = $try(new R10Db(['fail' => ['SHOW DATABASES' => 1227], 'schemata' => ['app', 'information_schema', 'other2']]));
$ok($e instanceof SetupRestoreRefused && str_contains($e->getMessage(), 'other schemas'), 'SHOW DATABASES fails and SCHEMATA shows another schema: refused (' . ($e ? $e->getMessage() : 'passed') . ')');
[$ctx, $e] = $try(new R10Db(['fail' => ['SHOW DATABASES' => 1227, 'information_schema.SCHEMATA' => 1227]]));
$ok($e instanceof SetupRestoreRefused && str_contains($e->getMessage(), 'schema list'), 'neither source can list the schemas: refused, not an empty list');
// --- the role probes ------------------------------------------------------------------------------------------------------------------------------------
[$ctx, $e] = $try(new R10Db(['fail' => ['CURRENT_ROLE' => 1305]]));
$ok($e === null, 'a server without CURRENT_ROLE (1305) is not a refusal');
[$ctx, $e] = $try(new R10Db(['fail' => ['CURRENT_ROLE' => 1064]]));
$ok($e === null, 'a server that does not parse CURRENT_ROLE (1064) is not a refusal');
[$ctx, $e] = $try(new R10Db(['fail' => ['CURRENT_ROLE' => 1227]]));
$ok($e instanceof SetupRestoreRefused && str_contains($e->getMessage(), 'role'), 'a denied CURRENT_ROLE probe (1227) is a refusal, not "no role"');
[$ctx, $e] = $try(new R10Db(['fail' => ['APPLICABLE_ROLES' => 1109]]));
$ok($e === null, 'a server with no APPLICABLE_ROLES table (1109) is not a refusal');
[$ctx, $e] = $try(new R10Db(['fail' => ['APPLICABLE_ROLES' => 1227]]));
$ok($e instanceof SetupRestoreRefused && str_contains($e->getMessage(), 'roles'), 'a failing APPLICABLE_ROLES probe (1227) is a refusal');
// --- importer: one statement per query(), autocommit restored --------------------------------------------------------------------------------------------
$db = new R10Db();
importSqlFile($db, $good);
$ok(count($db->sent) === 3, 'importer: one query() per statement (' . count($db->sent) . ')');
$ok($db->ctl === ['COMMIT', 'SET autocommit = 1'], 'importer: commits and sets autocommit back to 1 (' . json_encode($db->ctl) . ')');
$db = new R10Db(); $bad = "$tmp/bad.sql"; file_put_contents($bad, "INSERT INTO t VALUES (1);\nGRANT ALL ON *.* TO 'x'@'%';\n");
try { importSqlFile($db, $bad); } catch (RuntimeException $e) { }
$ok($db->ctl === ['ROLLBACK', 'SET autocommit = 1'], 'a refused file: the open transaction is rolled back, not committed (' . json_encode($db->ctl) . ')');
$ok(!array_filter($db->sent, fn ($s) => str_starts_with($s, 'MULTI:')), 'importer sends no multi_query packet');
$src = file_get_contents($root . '/setup/setup_functions.php');
$ok(!str_contains($src, '->multi_query('), 'setup_functions.php no longer calls multi_query');
echo $fail === 0 ? "ALL OK\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
