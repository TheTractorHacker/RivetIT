<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/*
 * IT-RT11: the wizard reads SHOW GRANTS FOR PUBLIC strictly: only "this server has no PUBLIC" (1064, a syntax error) means "no such grants"; a denied or
 * broken read is a refusal (it hid table/routine-level PUBLIC grants). Real private MariaDB: DSC_SOCK / DSC_DB (contains "scratch") / DSC_USER / DSC_PASS,
 * the user holding ALL on that one schema only. Skips (exit 77) without them.
 * BEFORE: RIVETIT_RT11_BASE_ROOT=<checkout of 1f66143e7>.
 */
$root = getenv('RIVETIT_RT11_BASE_ROOT') ?: dirname(__DIR__);
$sock = (string) getenv('DSC_SOCK'); $db = (string) getenv('DSC_DB'); $u = (string) getenv('DSC_USER'); $pw = (string) getenv('DSC_PASS');
if ($sock === '' || !str_contains($db, 'scratch') || $u === '' || !str_starts_with($sock, '/tmp/')) { echo "SKIP: needs a private scratch server (DSC_SOCK under /tmp, DSC_DB, DSC_USER)\n"; exit(77); }
$fail = 0;
$ok = function (bool $c, string $l) use (&$fail): void { echo ($c ? 'ok    ' : 'FAIL  ') . $l . "\n"; if (!$c) { $fail++; } };
require_once $root . '/setup/setup_functions.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
final class Rt11Mysqli extends mysqli
{
    public ?int $publicErr = null;
    public bool $publicThrow = true;
    public function query(string $query, int $result_mode = MYSQLI_STORE_RESULT): mysqli_result|bool
    {
        if ($this->publicErr !== null && stripos($query, 'SHOW GRANTS FOR PUBLIC') === 0) {
            if ($this->publicThrow) { throw new mysqli_sql_exception('simulated', $this->publicErr); }
            return false;
        }
        return parent::query($query, $result_mode);
    }
}
$sqlFile = sys_get_temp_dir() . '/rt11_pub_' . bin2hex(random_bytes(4)) . '.sql';
register_shutdown_function(static function () use ($sqlFile): void { @unlink($sqlFile); });
file_put_contents($sqlFile, "DROP TABLE IF EXISTS `rt11_pub`;\nCREATE TABLE `rt11_pub` (`a` int);\n");
$mk = function () use ($sock, $u, $pw, $db): Rt11Mysqli { $m = new Rt11Mysqli(null, $u, $pw, $db, 0, $sock); return $m; };
$run = function (Rt11Mysqli $m) use ($sqlFile): string {
    try { setupCheckRestoreSql($m, $sqlFile); return 'OK'; } catch (SetupRestoreRefused $e) { return 'REFUSED ' . $e->getMessage(); } catch (Throwable $e) { return 'ERR ' . get_class($e) . ' ' . $e->getMessage(); }
};
$m = $mk(); $r = $run($m);
$ok($r === 'OK', 'control: the real server answers SHOW GRANTS FOR PUBLIC and the check passes (' . $r . ')');
$m = $mk(); $m->publicErr = 1064; $r = $run($m);
$ok($r === 'OK', 'a server that has no PUBLIC (1064, thrown) is "no such grants": the check passes (' . $r . ')');
foreach ([1227 => 'access denied', 1044 => 'no privilege on mysql.*', 2006 => 'server gone away'] as $code => $why) {
    $m = $mk(); $m->publicErr = $code; $r = $run($m);
    $ok(str_starts_with($r, 'REFUSED') && str_contains($r, 'PUBLIC'), "a failed PUBLIC read ($why, error $code) is a refusal: " . substr($r, 0, 90));
}
echo $fail === 0 ? "ALL OK\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
