<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
require_once __DIR__ . '/support/redis_isolation.php';   // RR2-3: never reach the live Redis from this process or its children
/* IT-DS-150: TOTP single-use store WITH the totp_replay_steps table (DB, atomic) and WITHOUT it (private temp-dir file fallback).
 * Scratch DB only: DSC_SOCK DSC_DB (contains 'scratch') [DSC_USER=root] */
$db = getenv('DSC_DB') ?: ''; if (!str_contains($db, 'scratch')) { fwrite(STDERR, "Refusing: scratch database required\n"); exit(1); }
if (getenv('DS150B_TMP') === false) {
    $t = '/tmp/dsc150b_' . bin2hex(random_bytes(4)); mkdir($t, 0700);
    passthru(sprintf('DS150B_TMP=%s TMPDIR=%s php %s', escapeshellarg($t), escapeshellarg($t), escapeshellarg(__FILE__)), $rc);
    shell_exec('rm -rf ' . escapeshellarg($t)); exit($rc);
}
mysqli_report(MYSQLI_REPORT_OFF);
require_once dirname(__DIR__) . '/plugins/totp/totp.php';
$mysqli = mysqli_connect(null, getenv('DSC_USER') ?: 'root', getenv('DSC_PASS') ?: '', $db, 0, getenv('DSC_SOCK') ?: null);
$GLOBALS['mysqli'] = $mysqli;
$sql = (string) file_get_contents(dirname(__DIR__) . '/db.sql');
preg_match('/CREATE TABLE IF NOT EXISTS `totp_replay_steps` \(.*?\n\)[^;]*;/s', $sql, $m);
$f = 0; $ok = function (bool $c, string $msg) use (&$f) { echo ($c ? 'PASS  ' : 'FAIL  ') . $msg . "\n"; if (!$c) { $f++; } };
$tmp = (string) getenv('DS150B_TMP'); $uid = posix_geteuid();
// with the table
mysqli_query($mysqli, 'DROP TABLE IF EXISTS totp_replay_steps'); mysqli_query($mysqli, $m[0]);
$s1 = 'JBSWY3DPEHPK3PXP'; $c1 = TokenAuth6238::getTokenCode($s1);
$ok(TokenAuth6238::verifyOnce($s1, $c1) === true, 'with table: fresh code accepted');
$ok(TokenAuth6238::verifyOnce($s1, $c1) === false, 'with table: the same code refused (replay)');
$ok((int) mysqli_fetch_row(mysqli_query($mysqli, 'SELECT COUNT(*) FROM totp_replay_steps'))[0] === 1 && !is_dir("$tmp/rivetit_totp_replay_$uid"), 'with table: recorded in the DB, no temp file used');
$ok(TokenAuth6238::verifyOnce('GEZDGNBVGY3TQOJQ', TokenAuth6238::getTokenCode('GEZDGNBVGY3TQOJQ')) === true, 'with table: another secret is independent');
$ok(TokenAuth6238::verifyOnce($s1, '000000') === false, 'with table: wrong code refused');
// without the table (code deployed before the database update)
mysqli_query($mysqli, 'DROP TABLE totp_replay_steps');
$s2 = 'MFRGGZDFMZTWQ2LK'; $c2 = TokenAuth6238::getTokenCode($s2);
$ok(TokenAuth6238::verifyOnce($s2, $c2) === true, 'without table: fresh code accepted via the file fallback');
$ok(TokenAuth6238::verifyOnce($s2, $c2) === false, 'without table: replay refused via the file fallback');
$ok(is_dir("$tmp/rivetit_totp_replay_$uid") && (fileperms("$tmp/rivetit_totp_replay_$uid") & 0077) === 0, 'without table: private 0700 directory');
// no DB connection at all
$GLOBALS['mysqli'] = null; $s3 = 'ONSWG4TFOQYTEMZU'; $c3 = TokenAuth6238::getTokenCode($s3);
$ok(TokenAuth6238::verifyOnce($s3, $c3) === true && TokenAuth6238::verifyOnce($s3, $c3) === false, 'no DB handle: file fallback, still single use');
exit($f ? 1 : 0);
