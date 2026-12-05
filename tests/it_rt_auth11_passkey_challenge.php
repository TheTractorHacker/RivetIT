<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT-IT-AUTH-11: GET /api/v1/auth runs no DDL and no purge per request (the table ships in db.sql); an install that predates the table
 * still works (created lazily on the first failed insert). Real api/v1/auth.php behind php -S, scratch DB (config.php -> scratch). */
class ItrtVaultStub11 { public static function enabled($m) { return false; } }
if (getenv('ITRT_CHILD') === '1') {
    define('FROM_API', 1); $DOCUMENT_ROOT = getenv('ITRT_ROOT'); $method = $_SERVER['REQUEST_METHOD'];
    mysqli_report(MYSQLI_REPORT_OFF);
    $mysqli = mysqli_connect(null, getenv('DSC_USER') ?: 'root', getenv('DSC_PASS') ?: '', getenv('DSC_DB'), 0, getenv('DSC_SOCK')); $GLOBALS['mysqli'] = $mysqli;
    require_once $DOCUMENT_ROOT . '/vendor/autoload.php';
    function api_error(int $c, string $m) { http_response_code($c); echo json_encode(['error' => $m]); exit; }
    function api_response(int $c, $d) { http_response_code($c); echo json_encode($d); exit; }
    function getIP() { return '127.0.0.1'; }
    function logAction(...$a) {}
    function sanitizeInput($v) { return addslashes((string) $v); }
    function decryptSetting(string $c, string $ctx = 'generic', ?callable $p = null): string { return $c; }
    function encryptSetting(string $c, string $ctx = 'generic'): string { return $c; }
    class_alias('ItrtVaultStub11', 'ITFlow\\Crypto\\VaultV3');
    require $DOCUMENT_ROOT . '/api/v1/auth.php';
    exit;
}
$root = dirname(__DIR__);
if (!is_file("$root/config.php") || !str_contains((string) file_get_contents("$root/config.php"), 'scratch')) { fwrite(STDERR, "Refusing: config.php must point at a scratch DB\n"); exit(2); }
$m = itrtDb();
mysqli_query($m, "UPDATE settings SET config_login_key_required = 0 WHERE company_id = 1");
$src = (string) file_get_contents($root . '/api/v1/auth.php');
$g = substr($src, (int) strpos($src, "if (\$method === 'GET')"), 2600);
itrtOk(strpos($g, 'INSERT INTO api_passkey_challenges') < strpos($g, 'CREATE TABLE IF NOT EXISTS'), 'the INSERT comes first; CREATE TABLE only on its failure path');
[$port] = itrtStartServer(__FILE__, ['ITRT_CHILD' => '1', 'ITRT_ROOT' => $root]);
$ok = 0; foreach (range(1, 6) as $i) { $r = itrtHttp("http://127.0.0.1:$port/auth.php"); $ok += ($r['code'] === 200 && isset(json_decode($r['body'], true)['challengeToken'])) ? 1 : 0; }
itrtOk($ok === 6, 'challenges are issued (6/6)');
// the table is not re-created on every request: drop it, the NEXT request re-creates it only because the insert failed
mysqli_query($m, "DROP TABLE api_passkey_challenges");
$r = itrtHttp("http://127.0.0.1:$port/auth.php");
$exists = mysqli_num_rows(mysqli_query($m, "SHOW TABLES LIKE 'api_passkey_challenges'")) === 1;
itrtOk($r['code'] === 200 && $exists, 'an install without the table still gets a challenge (lazy create)');
// stale rows: the purge is not run on every request, so a stale row survives most requests but a mass of requests eventually purges it
mysqli_query($m, "INSERT INTO api_passkey_challenges (challenge_token, challenge_b64u, created_at) VALUES ('stale', 'x', NOW() - INTERVAL 1 HOUR)");
// IT-RT2: the purge runs on about 1 request in 20, so a fixed 60 requests missed it 4.6% of the time. Keep asking until it has run (at most 600
// requests: the chance that none of them purges is 0.95^600, about 4e-14), so the assertion no longer depends on luck.
$stale = 1;
for ($i = 0; $i < 600 && $stale !== 0; $i++) {
    itrtHttp("http://127.0.0.1:$port/auth.php");
    $stale = (int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(*) FROM api_passkey_challenges WHERE challenge_token = 'stale'"))[0];
}
itrtOk($stale === 0, 'the 5-minute purge still runs (on a share of requests)');
itrtDone();
