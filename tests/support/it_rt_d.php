<?php
declare(strict_types=1);
/*
 * Red-team round fixes (lane D) test helpers: scratch DB handle, a php -S server (with workers, so requests really run in parallel),
 * parallel curl, PASS/FAIL accounting. Scratch DB only: DSC_SOCK, DSC_DB (must contain 'scratch'), DSC_USER (default root), DSC_PASS.
 */
require_once __DIR__ . '/test_bootstrap.php';
require_once __DIR__ . '/redis_isolation.php';

function itrtDbName(): string
{
    $db = getenv('DSC_DB') ?: '';
    if (!str_contains($db, 'scratch')) {
        fwrite(STDERR, "Refusing: scratch database required (DSC_DB must contain 'scratch')\n");
        exit(1);
    }
    return $db;
}

function itrtDb(): mysqli
{
    mysqli_report(MYSQLI_REPORT_OFF);
    rivetitTestRequirePrivateDb('', (string) (getenv('DSC_SOCK') ?: ''));   // IT-RT3: never the host's own server
    $m = mysqli_connect(null, getenv('DSC_USER') ?: 'root', getenv('DSC_PASS') ?: '', itrtDbName(), 0, getenv('DSC_SOCK') ?: null);
    if (!$m) {
        fwrite(STDERR, "scratch DB connect failed\n");
        exit(1);
    }
    mysqli_query($m, "SET SESSION sql_mode=''");
    mysqli_query($m, "SET time_zone = '+00:00'");   // the app pins its session to the configured zone (UTC here)
    return $m;
}

/** @return array{0:int,1:resource} port, process. $env is merged over the DSC_* / PATH / Redis-isolation environment. */
function itrtStartServer(string $router, array $env = [], string $docroot = ''): array
{
    $base = ['DSC_DB' => itrtDbName(), 'DSC_SOCK' => getenv('DSC_SOCK') ?: '', 'DSC_USER' => getenv('DSC_USER') ?: 'root', 'DSC_PASS' => getenv('DSC_PASS') ?: '',
        'PATH' => (string) getenv('PATH'), 'PHP_INI_SCAN_DIR' => (string) getenv('PHP_INI_SCAN_DIR'), 'PHP_CLI_SERVER_WORKERS' => '12'] + rivetitTestRedisEnv();
    // IT-RT2: a port that is free now (rivetitTestFreePort), and a check after the start that OUR php -S is the one running: if it lost a
    // bind race the readiness loop would otherwise connect to somebody else's listener and the test would report bogus results.
    for ($attempt = 0; $attempt < 5; $attempt++) {
        $port = rivetitTestFreePort(20000, 40000);
        $proc = proc_open(array_values(array_filter([PHP_BINARY, '-S', "127.0.0.1:$port", $router === '' ? null : $router])), [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes, $docroot ?: dirname(__DIR__, 2), $env + $base);
        register_shutdown_function(static function () use ($proc): void { @proc_terminate($proc); });
        for ($i = 0; $i < 60 && !@fsockopen('127.0.0.1', $port); $i++) {
            usleep(100000);
        }
        usleep(100000);
        if (is_resource($proc) && (proc_get_status($proc)['running'] ?? false)) {
            return [$port, $proc];
        }
        @proc_terminate($proc);   // it did not stay up (port taken in the meantime): try another port
    }
    fwrite(STDERR, "Could not start the test web server on a free port.\n");
    exit(2);
}

/** Fire all requests at once. $reqs: list of ['url'=>, 'method'=>, 'body'=>string|array|null, 'headers'=>[...]] -> list of ['code'=>int,'body'=>string,'headers'=>string] */
function itrtParallel(array $reqs): array
{
    $mh = curl_multi_init();
    $hs = [];
    foreach ($reqs as $i => $r) {
        $ch = curl_init($r['url']);
        $opts = [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 60, CURLOPT_CUSTOMREQUEST => $r['method'] ?? 'GET', CURLOPT_HTTPHEADER => $r['headers'] ?? []];
        if (isset($r['body'])) {
            $opts[CURLOPT_POSTFIELDS] = $r['body'];
        }
        curl_setopt_array($ch, $opts);
        curl_multi_add_handle($mh, $ch);
        $hs[$i] = $ch;
    }
    do {
        curl_multi_exec($mh, $running);
        curl_multi_select($mh, 0.05);
    } while ($running > 0);
    $out = [];
    foreach ($hs as $i => $ch) {
        $raw = (string) curl_multi_getcontent($ch);
        $hl = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $out[$i] = ['code' => (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'headers' => substr($raw, 0, $hl), 'body' => substr($raw, $hl)];
        curl_multi_remove_handle($mh, $ch);
    }
    curl_multi_close($mh);
    return $out;
}

function itrtHttp(string $url, string $method = 'GET', $body = null, array $headers = []): array
{
    return itrtParallel([['url' => $url, 'method' => $method, 'body' => $body, 'headers' => $headers]])[0];
}

$GLOBALS['itrt_fails'] = 0;
function itrtOk(bool $cond, string $msg): void
{
    echo ($cond ? 'PASS  ' : 'FAIL  ') . $msg . "\n";
    if (!$cond) {
        $GLOBALS['itrt_fails']++;
    }
}
function itrtDone(): void
{
    echo $GLOBALS['itrt_fails'] === 0 ? "ALL PASS\n" : "{$GLOBALS['itrt_fails']} FAILED\n";
    exit($GLOBALS['itrt_fails'] === 0 ? 0 : 1);
}

/**
 * IT-RT11: the recognition table (DB 2.6.238) is what the recognised-address lookups read. A test that PLANTS Login / Department Login Success rows straight into `logs` (instead of
 * signing in through logAction(), which writes the table) calls this afterwards: it fills the table from the last 30 days of those rows with the migration's own back-fill statement.
 */
function itrtSeedRecognition(mysqli $m): void
{
    mysqli_query($m, 'DELETE FROM `login_recognition`');   // only what the planted rows say: another test's leftovers must not decide this one
    mysqli_query($m, "INSERT INTO `login_recognition` (`user_id`, `bucket`, `last_seen`)
        SELECT x.log_user_id, x.b, x.seen FROM (
          SELECT log_user_id, MAX(log_created_at) AS seen,
            CASE WHEN LENGTH(INET6_ATON(log_ip)) = 4 THEN INET6_NTOA(INET6_ATON(log_ip))
                 WHEN LEFT(HEX(INET6_ATON(log_ip)), 24) = '00000000000000000000FFFF' THEN INET6_NTOA(UNHEX(RIGHT(HEX(INET6_ATON(log_ip)), 8)))
                 ELSE CONCAT(LOWER(LEFT(HEX(INET6_ATON(log_ip)), 16)), '/64') END AS b
          FROM `logs`
          WHERE log_type IN ('Login','Department Login') AND log_action IN ('Success','Success (API)') AND log_user_id > 0
            AND log_created_at > (NOW() - INTERVAL 30 DAY) AND INET6_ATON(log_ip) IS NOT NULL
          GROUP BY log_user_id, b
        ) x ON DUPLICATE KEY UPDATE last_seen = GREATEST(`login_recognition`.last_seen, x.seen)");
    unset($GLOBALS['rivet_addr_recognised'], $GLOBALS['rivet_recog_memo']);
}
