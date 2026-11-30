<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT16 lane A: oidc/authorize.php pending-request table. (1) the trim above the 5000 mark is serialised and takes the rows of the HEAVIEST address buckets first, so a flood evicts its
 * own rows and not the in-flight sign-in of somebody else (it deleted oldest-first install-wide); (2) one address bucket can hold at most 600 live requests (database count, Redis down);
 * (3) expired requests are pruned after 15 minutes (a day before); (4) the eviction leaves one audit row. Real HTTP, scratch DB, Redis unreachable. */
putenv('RIVETIT_REDIS_PORT=1'); $_ENV['RIVETIT_REDIS_PORT'] = '1';
$root = dirname(__DIR__);
if (!is_file("$root/config.php") || !str_contains((string) file_get_contents("$root/config.php"), 'scratch')) { fwrite(STDERR, "Refusing: config.php must point at a scratch DB\n"); exit(2); }
$m = itrtDb();
$GLOBALS['mysqli'] = $m; $mysqli = $m;
require_once $root . '/vendor/autoload.php';
require_once $root . '/functions.php';
mysqli_query($m, "INSERT INTO settings (company_id) SELECT 1 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
mysqli_query($m, "UPDATE settings SET config_timezone = 'UTC' WHERE company_id = 1");
foreach (['oidc_codes', 'oidc_tokens', 'oidc_pending', 'oidc_events', 'oidc_client_config'] as $t) { mysqli_query($m, "DELETE FROM $t"); }
mysqli_query($m, "DELETE FROM integration_clients WHERE client_name LIKE 'RT16 SSO%'");
\ITFlow\Oidc\OidcConfig::saveSettings($m, true, 480, 300, 300, 1);
$made = \ITFlow\Integration\IntegrationAuth::createClient($m, 'RT16 SSO', null, ['sso'], '', null, 1, true, []);
\ITFlow\Oidc\OidcConfig::saveClient($m, $made['client_id'], 'https://rt16.example/cb', null, true);
$cid = (int) $made['client_id'];
$router = sys_get_temp_dir() . '/rt16_oidc_router_' . bin2hex(random_bytes(4)) . '.php';
file_put_contents($router, "<?php if (isset(\$_SERVER['HTTP_X_TEST_IP'])) { \$_SERVER['REMOTE_ADDR'] = \$_SERVER['HTTP_X_TEST_IP']; } return require " . var_export($root . '/tests/support/oidc_router.php', true) . ";");
register_shutdown_function(static function () use ($router): void { @unlink($router); });
[$port, $proc] = itrtStartServer($router, [], $root);
$tagOf = fn(string $ip) => \ITFlow\Oidc\OidcProvider::bucketTag(rivetAddressBucket($ip));
require_once $root . '/includes/redis_guards.php';
$q = http_build_query(['client_id' => $made['client_uid'], 'redirect_uri' => 'https://rt16.example/cb', 'response_type' => 'code', 'scope' => 'openid', 'state' => 'st_rt16_state', 'nonce' => 'no_rt16_nonce', 'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', 'verifier', true)), '+/', '-_'), '='), 'code_challenge_method' => 'S256']);
$hit = fn(string $ip): array => itrtHttp("http://127.0.0.1:$port/oidc/authorize?$q", 'GET', null, ['X-Test-Ip: ' . $ip]);
$fill = function (string $ip, int $n) use ($m, $cid): void {
    $tag = \ITFlow\Oidc\OidcProvider::bucketTag(rivetAddressBucket($ip));
    mysqli_query($m, "INSERT INTO oidc_pending (opend_hash, opend_client_id, opend_redirect_uri, opend_scope, opend_state, opend_nonce, opend_challenge, opend_expires_at, opend_created_at)
        SELECT CONCAT('$tag', SUBSTRING(SHA2(CONCAT('$ip', seq), 256), 1, 56)), $cid, 'https://rt16.example/cb', 'openid', 's', 'n', 'c', NOW() + INTERVAL 5 MINUTE, NOW() - INTERVAL (seq % 500) SECOND FROM seq_1_to_$n");
};
// a victim sign-in that was started a while ago (the OLDEST row of the table) and a flood from one address
$victimIp = '198.18.16.50'; $floodIp = '198.18.16.77';
mysqli_query($m, "DELETE FROM oidc_pending");
$vTag = $tagOf($victimIp);
mysqli_query($m, "INSERT INTO oidc_pending (opend_hash, opend_client_id, opend_redirect_uri, opend_scope, opend_state, opend_nonce, opend_challenge, opend_expires_at, opend_created_at)
    VALUES (CONCAT('$vTag', SUBSTRING(SHA2('victim', 256), 1, 56)), $cid, 'https://rt16.example/cb', 'openid', 's', 'n', 'c', NOW() + INTERVAL 9 MINUTE, NOW() - INTERVAL 9 MINUTE)");
$fill($floodIp, 5200);
$r = $hit('198.18.16.99'); if ($r['code'] === 302 && getenv('RT16_DEBUG')) { echo substr((string) $r['headers'], 0, 600), "\n", substr((string) $r['body'], 0, 300), "\n"; }
$left = (int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(*) FROM oidc_pending WHERE opend_consumed_at IS NULL AND opend_expires_at > NOW()"))[0];
$victimLeft = (int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(*) FROM oidc_pending WHERE opend_hash = CONCAT('$vTag', SUBSTRING(SHA2('victim', 256), 1, 56))"))[0];
itrtOk($r['code'] === 302, 'P1: a sign-in still works with 5200 live rows waiting (302, got ' . $r['code'] . ')');
itrtOk($left <= 4501 && $left >= 4450, "P2: trimmed to the margin under the mark (live rows $left)");
itrtOk($victimLeft === 1, 'P3: the OLDEST row, which belongs to another (light) address bucket, survives: the flood evicts its own rows first');
$ev = (int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(*) FROM oidc_events WHERE oev_reason = 'pending_evicted'"))[0];
itrtOk($ev === 1, "P4: one audit row says rows were dropped ($ev)");
// IT-RT17: 110 buckets of 50 rows each (every bucket "light" by the old 50-row rule) plus ONE in-flight victim row (the oldest row of the table, a bucket of its own) and a young one:
// the trim evicts from the buckets, never the victim, and never any row younger than 2 minutes
mysqli_query($m, "DELETE FROM oidc_pending");
$fillAge = function (string $ip, int $n, int $ageSeconds) use ($m, $cid): void {
    $tag = \ITFlow\Oidc\OidcProvider::bucketTag(rivetAddressBucket($ip));
    mysqli_query($m, "INSERT INTO oidc_pending (opend_hash, opend_client_id, opend_redirect_uri, opend_scope, opend_state, opend_nonce, opend_challenge, opend_expires_at, opend_created_at)
        SELECT CONCAT('$tag', SUBSTRING(SHA2(CONCAT('$ip', seq, '$ageSeconds'), 256), 1, 56)), $cid, 'https://rt16.example/cb', 'openid', 's', 'n', 'c', NOW() + INTERVAL 8 MINUTE, NOW() - INTERVAL $ageSeconds SECOND FROM seq_1_to_$n");
};
for ($b = 0; $b < 110; $b++) { $fillAge('198.19.' . intdiv($b, 200) . '.' . ($b % 200 + 1), 50, 200 + ($b % 100)); }
$vIp = '198.18.16.50'; $vTag = $tagOf($vIp);
mysqli_query($m, "INSERT INTO oidc_pending (opend_hash, opend_client_id, opend_redirect_uri, opend_scope, opend_state, opend_nonce, opend_challenge, opend_expires_at, opend_created_at)
    VALUES (CONCAT('$vTag', SUBSTRING(SHA2('victim', 256), 1, 56)), $cid, 'https://rt16.example/cb', 'openid', 's', 'n', 'c', NOW() + INTERVAL 8 MINUTE, NOW() - INTERVAL 9 MINUTE)");
$fillAge('198.18.16.51', 2, 30);   // a young in-flight sign-in
$r = $hit('198.18.16.99');
$victimLeft = (int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(*) FROM oidc_pending WHERE opend_hash = CONCAT('$vTag', SUBSTRING(SHA2('victim', 256), 1, 56))"))[0];
$young = (int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(*) FROM oidc_pending WHERE opend_created_at > NOW() - INTERVAL 100 SECOND AND opend_hash LIKE '" . $tagOf('198.18.16.51') . "%'"))[0];
$left = (int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(*) FROM oidc_pending WHERE opend_consumed_at IS NULL AND opend_expires_at > NOW()"))[0];
itrtOk($r['code'] === 302 && $left <= 4501, "P11: 110 buckets x 50 rows: still 302, trimmed to the margin (live rows $left)");
itrtOk($victimLeft === 1, 'P11b: the oldest row of a light bucket (an in-flight sign-in) survives 110 buckets of 50 (before: evicted oldest-first)');
itrtOk($young === 2, "P11c: rows younger than 2 minutes were not evicted ($young of 2)");
// every row young: nothing may be evicted (the table stays over the mark for a few minutes), the sign-in still works
mysqli_query($m, "DELETE FROM oidc_pending");
for ($b = 0; $b < 60; $b++) { $fillAge('198.20.0.' . ($b + 1), 100, 20); }
$r = $hit('198.18.16.98');
$left = (int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(*) FROM oidc_pending WHERE opend_consumed_at IS NULL AND opend_expires_at > NOW()"))[0];
itrtOk($r['code'] === 302 && $left >= 6000, "P12: 6000 young rows are all kept and the sign-in still works (302, live rows $left)");
// per bucket cap
mysqli_query($m, "DELETE FROM oidc_pending");
$fill('198.18.16.88', 600);
$r = $hit('198.18.16.88');
itrtOk($r['code'] === 429, 'P5: a bucket that already holds 600 live requests is refused (429, got ' . $r['code'] . ')');
$r = $hit('198.18.16.89');
itrtOk($r['code'] === 302, 'P6: another bucket is not affected (302, got ' . $r['code'] . ')');
// parallel trim over a full table: serialised, lands near the margin (not far below)
mysqli_query($m, "DELETE FROM oidc_pending");
$fill('198.18.16.77', 5200);
$reqs = [];
for ($i = 0; $i < 16; $i++) { $reqs[] = ['url' => "http://127.0.0.1:$port/oidc/authorize?$q", 'method' => 'GET', 'headers' => ['X-Test-Ip: 198.18.17.' . (100 + $i)]]; }
$res = itrtParallel($reqs);
$left = (int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(*) FROM oidc_pending WHERE opend_consumed_at IS NULL AND opend_expires_at > NOW()"))[0];
itrtOk($left >= 4400, "P7: 16 parallel requests over a full table do not over-trim (live rows $left, target 4500)");
// prune of expired
mysqli_query($m, "DELETE FROM oidc_pending");
$fill('198.18.16.60', 40);
mysqli_query($m, "UPDATE oidc_pending SET opend_expires_at = NOW() - INTERVAL 30 MINUTE");
$hit('198.18.16.61');
$old = (int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(*) FROM oidc_pending WHERE opend_expires_at < NOW()"))[0];
itrtOk($old === 0, "P8: requests expired for 30 minutes are pruned by the next request ($old left)");
// legacy rows (hash of the whole id) still resume
$prov = new \ITFlow\Oidc\OidcProvider($m, []);
$legacy = \ITFlow\Oidc\OidcProvider::randomId();
mysqli_query($m, "INSERT INTO oidc_pending (opend_hash, opend_client_id, opend_redirect_uri, opend_scope, opend_state, opend_nonce, opend_challenge, opend_expires_at) VALUES ('" . \ITFlow\Oidc\OidcProvider::hash($legacy) . "', $cid, 'https://rt16.example/cb', 'openid', 's', 'n', 'c', NOW() + INTERVAL 5 MINUTE)");
itrtOk($prov->loadPending($legacy) !== null && $prov->consumePending($legacy) && $prov->loadPending($legacy) === null, 'P9: a request stored before this change (whole-id hash) still loads and is consumed once');
// the 'info' rows are budgeted per bucket (60 per 5 minutes): the suppression leaves ONE summary row
mysqli_query($m, "DELETE FROM oidc_events"); mysqli_query($m, "DELETE FROM oidc_pending");
foreach ((array) glob(rtrim((string) getenv('RIVETIT_RL_LOCAL_DIR'), '/') . '/*/*') as $f) { @unlink($f); }
for ($i = 0; $i < 75; $i++) { $hit('198.18.16.120'); }
$sum = (int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(*) FROM oidc_events WHERE oev_reason = 'info_rows_suppressed'"))[0];
itrtOk($sum === 1, "P10: past the info-row budget ONE 'info_rows_suppressed' summary row is written ($sum)");
foreach (['oidc_pending', 'oidc_events', 'oidc_client_config'] as $t) { mysqli_query($m, "DELETE FROM $t"); }
mysqli_query($m, "DELETE FROM integration_clients WHERE client_name LIKE 'RT16 SSO%'");
@proc_terminate($proc);
itrtDone();
