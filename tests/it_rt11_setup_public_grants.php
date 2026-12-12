<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/*
 * IT-RT11 / IT-RT12 (header corrected in IT-RT13): the wizard reads SHOW GRANTS FOR PUBLIC strictly. A failure means "no PUBLIC role" only where the server cannot have one
 * (MySQL, MariaDB < 10.11: setupServerHasPublicRole()) or on a syntax error (1064); on MariaDB >= 10.11 every other failure (1141, 1147, 1227, 2006 ...) REFUSES. Real private
 * MariaDB: DSC_SOCK / DSC_DB (contains "scratch") / DSC_USER / DSC_PASS, the user holding ALL on that one schema only. Skips (exit 77) without them.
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
    public ?string $fakeInfo = null;
    public function rt12ServerInfo(): string { return $this->fakeInfo ?? $this->server_info; }
    public function query(string $query, int $result_mode = MYSQLI_STORE_RESULT): mysqli_result|bool
    {
        // IT-RT14: setupCheckRestoreSql() also reads @@version_comment (a handshake string rewritten by a proxy still says what the server is); a faked MySQL must say so too,
        // or the real MariaDB answers "mariadb" and every faked-MySQL row is refused
        if ($this->fakeInfo !== null && stripos($query, 'SELECT @@version_comment') === 0) {
            return parent::query("SELECT '" . (stripos($this->fakeInfo, 'mariadb') !== false ? 'mariadb.org binary distribution' : 'MySQL Community Server - GPL') . "'", $result_mode);
        }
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
// IT-RT12 (narrowed): the failure means "no PUBLIC" only where the server cannot have one (MySQL, MariaDB < 10.11); on MariaDB >= 10.11 it refuses (1064 stays tolerated)
$infos = ['MariaDB 11.8' => ['11.8.6-MariaDB-5ubuntu0.1', true], 'MariaDB 10.11 (5.5.5- prefix)' => ['5.5.5-10.11.2-MariaDB', true], 'MariaDB 10.6' => ['5.5.5-10.6.18-MariaDB', false], 'MySQL 8' => ['8.0.36', false], 'MySQL 8.4' => ['8.4.0-Ubuntu', false]];
foreach ($infos as $label => [$info, $hasPublic]) {
    $ok(setupServerHasPublicRole($info) === $hasPublic, "setupServerHasPublicRole($label) is " . ($hasPublic ? 'true' : 'false'));
    foreach ([1064 => 'syntax error', 1141 => 'no such grant', 1147 => 'no grant on object', 1227 => 'access denied', 2006 => 'gone away'] as $code => $why) {
        foreach ([true, false] as $throw) {
            if (!$throw && $code === 1064) { continue; }   // a wrapper cannot set mysqli::errno; the thrown form covers 1064
            $m = $mk(); $m->fakeInfo = $info; $m->publicErr = $code; $m->publicThrow = $throw; $r = $run($m);
            $refuse = $hasPublic && $code !== 1064;
            $good = $refuse ? (str_starts_with($r, 'REFUSED') && str_contains($r, 'PUBLIC')) : ($r === 'OK');
            $ok($good, "$label, error $code ($why, " . ($throw ? 'thrown' : 'false') . ') -> ' . ($refuse ? 'refused' : 'continues') . ': ' . substr($r, 0, 70));
        }
    }
}
echo $fail === 0 ? "ALL OK\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
