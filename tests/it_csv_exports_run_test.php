<?php
require_once __DIR__ . '/support/test_bootstrap.php';

/*
 * Every CSV export handler is run for real against a scratch database that has a row of each kind: once for one department and once without
 * one, and each again with a department limit on the session. A handler whose SQL does not parse fails here. Each run is its own process,
 * because a handler ends the request. New export_*_csv handlers are picked up by themselves and fail here until rows below give them something.
 * Scratch database only (RIVETIT_TEST_DB=1, name containing scratch/test).
 */
if (PHP_SAPI !== 'cli') { exit(2); }
if (getenv('RIVETIT_TEST_DB') !== '1' || !preg_match('/scratch|test/i', (string) getenv('RIVETIT_TEST_DB_NAME'))) { fwrite(STDERR, "scratch database only\n"); exit(2); }
$root = dirname(__DIR__);
$connect = static function (): mysqli {
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);   // a bad query throws
    $sock = (string) getenv('RIVETIT_TEST_DB_SOCK');
    $db = new mysqli('localhost', (string) getenv('RIVETIT_TEST_DB_USER'), (string) getenv('RIVETIT_TEST_DB_PASS'), (string) getenv('RIVETIT_TEST_DB_NAME'), 0, $sock !== '' ? $sock : null);
    $db->query("SET SESSION sql_mode=''");

    return $db;
};

/** @return array<string,string> handler key => its file, for every export_*_csv under agent/post and admin/post */
$handlers = static function () use ($root): array {
    $out = [];
    foreach (array_merge(glob("$root/agent/post/*.php"), glob("$root/admin/post/*.php")) as $file) {
        preg_match_all('/isset\(\$_POST\[[\'"](export_[a-z_0-9]*csv)[\'"]\]/', (string) file_get_contents($file), $m);
        foreach ($m[1] as $key) {
            $out[$key] = substr($file, strlen($root) + 1);
        }
    }

    return $out;
};

/* ---- child: run one handler block and say on STDERR how it ended ---- */
if (($argv[1] ?? '') === 'run') {
    [, , $key, $client, $limited] = $argv;
    define('FROM_POST_HANDLER', true);
    ini_set('display_errors', 'stderr');   // stdout is the CSV alone
    $config_keyfile = '';   // no key file is read: nothing here needs one
    require "$root/vendor/autoload.php";
    require "$root/functions.php";
    $mysqli = $connect();
    $session_user_id = 990001;
    $session_is_admin = true;   // every permission passes; the department SQL is what is under test
    $session_name = 'Exporter';
    $session_company_name = 'Test Co';
    $session_ip = '127.0.0.1';
    $session_user_agent = 'test';
    $client_access_string = $limited === '1' ? '990001' : '';
    $access_permission_query = $limited === '1' ? 'AND clients.client_id IN (990001)' : '';
    $config_ticket_prefix = 'TCK-';
    $config_base_url = 'localhost';
    $_SESSION = ['csrf_token' => 't', 'user_id' => 990001];
    $_POST = [$key => '1', 'csrf_token' => 't', 'client_id' => $client, 'asset_id' => '990001'];
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    register_shutdown_function(static function (): void {
        $e = error_get_last();   // only what ends a request counts; a notice about an empty cell does not
        fwrite(STDERR, $e !== null && ($e['type'] & (E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR)) ? 'END error: ' . $e['message'] : 'END ok');
    });
    // the handler's own if-block, cut out of its file
    $source = (string) file_get_contents($root . '/' . $handlers()[$key]);
    preg_match('/^if ?\(isset\(\$_POST\[[\'"]' . $key . '[\'"]\]\)\) ?\{.*?^\}/ms', $source, $block) || exit(3);
    eval($block[0]);
    exit(0);
}

/* ---- parent: rows, then every handler four ways ---- */
$db = $connect();
$seed = [
    "clients SET client_id=990001, client_name='Export Dept', client_currency_code='USD', client_net_terms=0",
    "users SET user_id=990001, user_name='Exporter', user_email='exporter@example.test', user_password='', user_type=1, user_status=1",
    "locations SET location_id=990001, location_name='Loc', location_client_id=990001",
    "contacts SET contact_id=990001, contact_name='Con', contact_client_id=990001",
    "contacts SET contact_id=990002, contact_name='Company contact', contact_client_id=0",
    "assets SET asset_id=990001, asset_type='Laptop', asset_name='As', asset_make='M', asset_client_id=990001",
    "asset_interfaces SET interface_id=990001, interface_name='eth0', interface_asset_id=990001",
    "vendors SET vendor_id=990001, vendor_name='Ven', vendor_client_id=990001",
    "vendors SET vendor_id=990002, vendor_name='Company vendor', vendor_client_id=0",
    "software SET software_id=990001, software_name='Sw', software_type='App', software_client_id=990001",
    "networks SET network_id=990001, network_name='Net', network='10.0.0.0/24', network_gateway='10.0.0.1', network_client_id=990001",
    "domains SET domain_id=990001, domain_name='example.test', domain_client_id=990001",
    "certificates SET certificate_id=990001, certificate_name='Cert', certificate_issued_by='CA', certificate_client_id=990001",
    "credentials SET credential_id=990001, credential_name='Cred', credential_client_id=990001",
    "tickets SET ticket_id=990001, ticket_number=990001, ticket_subject='T', ticket_details='d', ticket_status=1, ticket_created_by=990001, ticket_client_id=990001",
];
foreach (array_reverse($seed) as $row) {
    preg_match('/^(\w+) SET (\w+)=(\d+)/', $row, $k);
    $db->query("DELETE FROM {$k[1]} WHERE {$k[2]}={$k[3]}");
}
foreach ($seed as $row) {
    $db->query("INSERT INTO $row");
}

// The password export is refused here (no step-up), after its query has run: it has to end cleanly, not produce a file.
$no_file = ['export_credentials_csv'];
$fail = 0;
$all = $handlers();
$check = static function (bool $ok, string $what) use (&$fail): void {
    echo ($ok ? 'PASS  ' : 'FAIL  ') . $what . "\n";
    $fail += $ok ? 0 : 1;
};
$check(count($all) >= 14, 'found the export handlers (' . count($all) . ')');
foreach ($all as $key => $file) {
    foreach (['990001', '0'] as $client) {
        foreach (['0', '1'] as $limited) {
            $p = proc_open([PHP_BINARY, __FILE__, 'run', $key, $client, $limited], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
            $out = (string) stream_get_contents($pipes[1]);
            $err = (string) stream_get_contents($pipes[2]);
            $code = proc_close($p);
            // a CSV with its header and at least one row: the queries inside the row loop ran too
            $ok = $code === 0 && str_ends_with(trim($err), 'END ok') && (in_array($key, $no_file, true) || substr_count(trim($out), "\n") >= 1) && !preg_match('/Fatal error|Uncaught|mysqli_sql_exception/', $out . $err);
            $check($ok, "$key " . ($client === '0' ? 'without a department' : 'for one department') . ($limited === '1' ? ', limited session' : '')
                . ($ok ? '' : ' [' . substr(trim(preg_replace('/\s+/', ' ', $err . ' ' . $out)), -260) . ']'));
        }
    }
}
echo $fail === 0 ? "ALL PASS\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
