<?php
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/* Comet Backups reports: scope, filters, summary, formatting, gaps, malformed API data, truncation, rendering escapes. No DB, no network.  php tests/comet_reports.php */
require __DIR__ . '/../includes/comet_reports_ui.php';

$fail = 0;
$ok = function (bool $c, string $m) use (&$fail) { echo ($c ? 'PASS' : 'FAIL') . ": $m\n"; if (!$c) { $fail++; } };
$reset = fn() => comet_rpt_cache('__reset', 0, fn() => []);

$NOW = 1800000000;
$cf = ['alice' => ['id' => 1, 'name' => 'Acme'], 'bob' => ['id' => 2, 'name' => 'Beta <b>']];
$job = fn($g, $u, $d, $st, $start, $x = []) => $x + ['guid' => $g, 'username' => $u, 'device' => $d, 'class' => 4001, 'status' => $st, 'start' => $start, 'end' => $start + 90, 'files' => 5, 'dirs' => 1, 'size' => 10, 'upload' => 2048, 'download' => 0, 'version' => '24', 'error' => ''];

// scope
$ok(comet_rpt_access_ids('1,2', false) === [1, 2], 'restricted ids parsed');
$ok(comet_rpt_access_ids('1,2', true) === null, 'admin unrestricted');
$ok(comet_rpt_access_ids('', false) === null, 'empty access string unrestricted (as the Overview)');
$ok(comet_rpt_visible(null, null) === true, 'unmapped visible to unrestricted');
$ok(comet_rpt_visible(null, [1]) === false, 'unmapped hidden from restricted');
$ok(comet_rpt_visible($cf['bob'], [1]) === false, 'other client hidden from restricted');
$ok(comet_rpt_visible($cf['alice'], [1]) === true, 'permitted client visible');
$ok(comet_rpt_visible($cf['alice'], null, 2) === false, 'client filter excludes');

// range
$r = comet_rpt_range('24h', $NOW);
$ok($r['start'] === $NOW - 86400 && $r['end'] === $NOW, '24h range math');
$ok(comet_rpt_range('bogus', $NOW)['key'] === '7d' && comet_rpt_range('30d', $NOW)['start'] === $NOW - 30 * 86400, 'unknown range falls back to 7d; 30d math');

// filters whitelist
$cl = comet_rpt_clean_filters(['range' => 'x', 'status' => "failed' OR 1", 'type' => 'backup', 'client_id' => '9', 'device' => '../etc'], [1]);
$ok($cl === ['range' => '7d', 'status' => '', 'type' => 'backup', 'client_id' => 0, 'device' => ''], 'hostile filters dropped, non-permitted client dropped');
$ok(comet_rpt_clean_job_id('abc-1234567') === 'abc-1234567' && comet_rpt_clean_job_id("x'; DROP") === '' && comet_rpt_clean_job_id(['a']) === '', 'job id whitelist');
$ok(comet_rpt_clean_sort('zzz') === 'usage' && comet_rpt_clean_sort('pct') === 'pct', 'sort whitelist');

// filter + summary
$jobs = [
    $job('g1', 'alice', 'D1', 5000, $NOW - 100), $job('g2', 'alice', 'D1', 7002, $NOW - 200), $job('g3', 'bob', 'D2', 5000, $NOW - 300),
    $job('g4', 'ghost', 'D3', 7001, $NOW - 400), $job('g5', 'alice', 'D1', 6001, $NOW - 50), $job('g6', 'alice', 'D1', 5000, $NOW - 60, ['class' => 4002]),
];
$f0 = ['status' => '', 'type' => '', 'client_id' => 0, 'device' => ''];
$all = comet_rpt_filter_jobs($jobs, $cf, null, $f0);
$ok($all['summary']['total'] === 6 && $all['summary']['success'] === 3 && $all['summary']['failed'] === 1 && $all['summary']['warning'] === 1 && $all['summary']['running'] === 1, 'unrestricted summary counts');
$ok($all['summary']['rate'] === 60.0, 'success rate = 3/(3+1+1)');
$ok($all['rows'][0]['guid'] === 'g5', 'newest first');
$rs = comet_rpt_filter_jobs($jobs, $cf, [1], $f0);
$ok($rs['summary']['total'] === 4 && !in_array('g3', array_column($rs['rows'], 'guid')) && !in_array('g4', array_column($rs['rows'], 'guid')), 'restricted: only permitted client, unmapped hidden');
$ok(comet_rpt_filter_jobs($jobs, $cf, null, ['status' => 'failed'] + $f0)['summary']['total'] === 1, 'status filter');
$ok(comet_rpt_filter_jobs($jobs, $cf, null, ['type' => 'restore'] + $f0)['summary']['total'] === 1, 'type filter');
$ok(comet_rpt_filter_jobs($jobs, $cf, null, ['device' => 'D2'] + $f0)['summary']['total'] === 1, 'device filter');
$ok(comet_rpt_filter_jobs($jobs, $cf, [2], ['client_id' => 1] + $f0)['summary']['total'] === 0, 'restricted tech cannot widen via client filter');
$ok(comet_rpt_filter_jobs([], $cf, null, $f0)['summary']['rate'] === null, 'empty: rate null');
$big = []; for ($i = 0; $i < 650; $i++) { $big[] = $job("g$i", 'alice', 'D1', 5000, $NOW - $i); }
$bt = comet_rpt_filter_jobs($big, $cf, null, $f0);
$ok(count($bt['rows']) === 500 && $bt['truncated'] === true && $bt['matched'] === 650 && $bt['summary']['total'] === 650, 'truncation: 500 rows, summary over all 650');
$ok(comet_rpt_filter_jobs([null, 'x', ['status' => 'bad']], $cf, null, $f0)['summary']['total'] === 1, 'garbage rows do not warn');

// drill-down authorization
$ok(comet_rpt_authorize_job($job('g3', 'bob', 'D2', 5000, 1), $cf, [1]) === null, 'job of other client refused');
$ok(comet_rpt_authorize_job($job('g4', 'ghost', 'D3', 5000, 1), $cf, [1]) === null, 'job of unmapped user refused for restricted');
$ok(comet_rpt_authorize_job($job('g4', 'ghost', 'D3', 5000, 1), $cf, null) !== null, 'unmapped job visible to unrestricted');
$ok(comet_rpt_authorize_job(null, $cf, null) === null, 'missing job -> null');
$ok(comet_rpt_authorize_job($job('g1', 'alice', 'D1', 7002, 1), $cf, [1])['group'] === 'failed', 'permitted job authorized with group');

// formatting
$ok(comet_rpt_duration(100, 190) === '1 min 30 s' && comet_rpt_duration(0, 5) === null && comet_rpt_duration(5, 5) === null && comet_rpt_duration(0, 4000 + 0) === null, 'duration formats / invalid');
$ok(comet_rpt_duration(1000, 1000 + 3 * 3600 + 5 * 60) === '3 h 5 min', 'hour duration');
$ok(comet_rpt_bytes(-5) === '0 B' && comet_rpt_bytes('abc') === '0 B' && comet_rpt_bytes(2048) === '2 KB' && comet_rpt_bytes(null) === '0 B', 'bytes tolerant');

// log
$lp = comet_rpt_log_prepare([['Time' => 3, 'Severity' => 'I', 'Message' => 'fine'], ['Time' => 2, 'Severity' => 'E', 'Message' => str_repeat('x', 900)], 'junk', ['Message' => ''], ['Time' => 1, 'Severity' => 'W', 'Message' => "<script>alert(1)</script>\x00"]]);
$ok($lp['entries'][0]['sev'] === 'W' && $lp['entries'][1]['sev'] === 'E' && $lp['entries'][2]['sev'] === 'I', 'log: warnings/errors first');
$ok(mb_strlen($lp['entries'][1]['msg']) <= COMET_RPT_MAX_LOG_LINE && strpos($lp['entries'][0]['msg'], "\x00") === false, 'log: line capped, control chars stripped');
$many = []; for ($i = 0; $i < 600; $i++) { $many[] = ['Time' => $i, 'Severity' => 'E', 'Message' => "line $i"]; }
$lm = comet_rpt_log_prepare($many);
$ok(count($lm['entries']) === COMET_RPT_MAX_LOG_ROWS && $lm['truncated'] && $lm['total'] === 600, 'log: row cap and truncated flag');
$ok(comet_rpt_log_prepare([])['entries'] === [], 'log: empty');

// API wrapper behaviour (fake api)
$reset();
$calls = [];
$api = function (string $ep, array $p = []) use (&$calls, $NOW) {
    $calls[] = [$ep, $p];
    return match ($ep) {
        '/api/v1/admin/get-jobs-for-date-range' => [['GUID' => 'g1', 'Username' => 'alice', 'DeviceID' => 'D1', 'Status' => 5000, 'StartTime' => $NOW, 'Classification' => 4001], 'bad', [], ['Status' => '7002']],
        '/api/v1/admin/storage/list-buckets' => ['b1' => ['OrganizationID' => 'o', 'Size' => ['Size' => 5000], 'ReadWriteKey' => 'SECRET'], 'b2' => 'bad'],
        '/api/v1/admin/storage/free-space' => ['Unlimited' => false, 'UsedPercent' => 97.5, 'AvailableBytes' => 1000],
        '/api/v1/admin/squota/list-all' => ['Status' => 200, 'Message' => 'OK', 'Entries' => ['q1' => ['Description' => 'Gold', 'LimitBytes' => 100], 'q2' => 5]],
        '/api/v1/admin/dispatcher/list-active' => ['c1' => ['Username' => 'alice', 'DeviceID' => 'D1', 'ReportedVersion' => '24.9', 'ConnectionTime' => 10, 'IPAddress' => '1.2.3.4'], 'c2' => 'bad', 'c3' => []],
        '/api/v1/admin/constellation/status' => ['Status' => 400, 'Message' => 'Constellation is not enabled'],
        '/api/v1/admin/list-users-full' => ['alice' => ['PasswordHash' => 'HASH', 'TOTPKey' => 'TOTP', 'Devices' => ['D1' => ['FriendlyName' => 'PC-1', 'ClientVersion' => '24'], 'D2' => ['FriendlyName' => 'PC-2']],
            'Sources' => ['s1' => ['OwnerDevice' => 'D1', 'PolicySourceID' => ''], 's2' => 'bad'], 'Destinations' => ['x' => ['CometBucket' => 'b1', 'CometBucketKey' => 'KEY', 'S3SecretKey' => 'SEC', 'Statistics' => ['ClientProvidedSize' => ['Size' => 9]]]], 'AllProtectedItemsQuotaEnabled' => true, 'AllProtectedItemsQuotaBytes' => 10000],
            'weird' => 'string', 'bob' => ['Devices' => 'notarray']],
        default => null,
    };
};
$jr = comet_rpt_jobs($NOW - 86400, $NOW, $api);
$ok($jr['ok'] && count($jr['data']) === 2 && $jr['data'][1]['status'] === 7002, 'jobs: malformed rows skipped, numeric strings coerced');
$n = count($calls); comet_rpt_jobs($NOW - 86400, $NOW, $api);
$ok(count($calls) === $n, 'jobs: second call served from the per-request memo (no extra API call)');
$ok($calls[0][1] === ['Start' => (string) (int) (floor(($NOW - 86400) / 60) * 60), 'End' => (string) (int) (floor($NOW / 60) * 60)], 'jobs: SDK request params Start/End');
$bk = comet_rpt_buckets($api);
$ok($bk['ok'] && $bk['data']['b1']['size'] === 5000 && count($bk['data']) === 1 && strpos(json_encode($bk), 'SECRET') === false, 'buckets: projected, key dropped, junk skipped');
$ok(comet_rpt_space_flag(comet_rpt_free_space($api)['data']) === 'crit', 'free space 97.5% -> crit');
$ok(comet_rpt_space_flag(['unlimited' => true, 'used_pct' => 99.0]) === 'ok' && comet_rpt_space_flag(['unlimited' => false, 'used_pct' => 86.0]) === 'warn' && comet_rpt_space_flag(['unlimited' => false, 'used_pct' => null]) === 'unknown', 'space flag levels');
$q = comet_rpt_quotas($api);
$ok($q['ok'] && count($q['data']) === 1 && $q['data'][0]['name'] === 'Gold', 'quotas: Entries map, junk skipped');
$lv = comet_rpt_live($api);
$ok($lv['ok'] && count($lv['data']) === 1 && strpos(json_encode($lv), '1.2.3.4') === false, 'live: projected, client IP not kept');
$co = comet_rpt_constellation($api);
$ok($co['ok'] && $co['data']['enabled'] === false && strpos($co['data']['reason'], 'not enabled') !== false, 'constellation error -> not enabled state');
$us = comet_rpt_users($api);
$ok($us['ok'] && !isset($us['data']['weird']) && isset($us['data']['bob']) && strpos(json_encode($us), 'HASH') === false && strpos(json_encode($us), 'TOTP') === false && strpos(json_encode($us), 'SEC') === false && strpos(json_encode($us), 'KEY') === false, 'users slice: no secrets, junk handled');
$ok($us['data']['alice']['owned'] === ['D1' => 1] && $us['data']['alice']['items'] === 1, 'users slice: owned source counts, junk source skipped');
$reset();
foreach (['comet_rpt_jobs' => [1, 2], 'comet_rpt_buckets' => [], 'comet_rpt_free_space' => [], 'comet_rpt_quotas' => [], 'comet_rpt_live' => [], 'comet_rpt_users' => [], 'comet_rpt_constellation' => [], 'comet_rpt_policies' => []] as $fn => $args) {
    $reset();
    $res = $fn(...$args, ...[fn() => null]);
    $ok($fn === 'comet_rpt_constellation' ? ($res['ok'] && !$res['data']['enabled']) : (!$res['ok'] && $res['error'] !== ''), "$fn: null API -> error state, no exception");
    $reset();
    $res = $fn(...$args, ...[fn() => 'garbage']);
    $ok($fn === 'comet_rpt_constellation' ? !$res['data']['enabled'] : !$res['ok'], "$fn: non-array API answer -> error state");
}
$reset();
$ok(!comet_rpt_jobs(1, 2, fn() => ['Status' => 500, 'Message' => 'boom'])['ok'], 'jobs: Status>=300 envelope is an error');
$reset();
$ok(comet_rpt_jobs(1, 2, fn() => [])['ok'] && comet_rpt_jobs(1, 2, fn() => [])['data'] === [], 'jobs: empty list is ok and empty');
$reset();
$ok(!comet_rpt_jobs(1, 2, function () { throw new RuntimeException('x'); })['ok'], 'jobs: exception caught');
$reset();
$rawbig = []; for ($i = 0; $i < COMET_RPT_MAX_RAW_JOBS + 5; $i++) { $rawbig[] = ['GUID' => "g$i", 'Username' => 'a']; }
$rj = comet_rpt_jobs(5, 9, fn() => $rawbig);
$ok($rj['ok'] && count($rj['data']) === COMET_RPT_MAX_RAW_JOBS && $rj['raw_truncated'] === true, 'raw job cap flagged');
$reset();
$jp = comet_rpt_job_properties('abc-1234567', fn($e, $p) => $e === '/api/v1/admin/get-job-properties' && $p === ['JobID' => 'abc-1234567'] ? ['GUID' => 'abc-1234567', 'Username' => 'alice', 'Status' => 7002] : null);
$ok($jp['ok'] && $jp['data']['username'] === 'alice', 'job properties: SDK param JobID');
$ok(!comet_rpt_job_properties('abc-1234567', fn() => [])['ok'], 'job properties: empty object -> not found');
$jl = comet_rpt_job_log('abc-1234567', fn($e, $p) => $e === '/api/v1/admin/get-job-log-entries' ? [['Severity' => 'E', 'Message' => 'bad']] : null);
$ok($jl['ok'] && $jl['data']['entries'][0]['msg'] === 'bad', 'job log: entries endpoint');

// constellation enabled
$reset();
$co = comet_rpt_constellation(fn($e) => $e === '/api/v1/admin/constellation/status' ? ['DeletionEnabled' => true, 'Targets' => ['a', 'b'], 'TargetNames' => ['A', 'B'], 'Stats' => ['LastCheckStart' => 5, 'TotalChecksStarted' => '3']] : ['Status' => 404, 'Message' => 'none']);
$ok($co['data']['enabled'] && $co['data']['targets'] === 2 && $co['data']['checks_started'] === 3 && $co['data']['report'] === null && $co['data']['report_error'] !== '', 'constellation enabled, report missing degrades');

// usage + devices (via users slice)
$reset();
$users = comet_rpt_users($api)['data'];
$users['bob'] = comet_rpt_user_slice(['Devices' => ['B1' => ['FriendlyName' => 'B-PC']], 'Destinations' => [['CometBucket' => 'none', 'Statistics' => ['ClientProvidedSize' => ['Size' => 500]]]]]);
$bkd = $bk['data'];
$uu = comet_rpt_user_usage($users, $bkd, $cf, null, 'usage');
$ok($uu['rows'][0]['username'] === 'alice' && $uu['rows'][0]['used'] === 5000 && $uu['rows'][0]['pct'] === 50.0, 'usage: bucket size preferred, pct of quota');
$ok($uu['rows'][1]['used'] === 500 && $uu['rows'][1]['pct'] === null, 'usage: client-provided fallback, no limit -> pct null');
$ok(count(comet_rpt_user_usage($users, $bkd, $cf, [2], 'name')['rows']) === 1 && comet_rpt_user_usage($users, $bkd, $cf, [2])['rows'][0]['username'] === 'bob', 'usage: restricted sees own clients only');
$ok(comet_rpt_user_usage($users, $bkd, $cf, null, 'pct')['rows'][0]['username'] === 'alice' && comet_rpt_user_usage($users, $bkd, $cf, null, 'client')['rows'][0]['username'] === 'alice', 'usage: sort by pct and client');
$many = []; for ($i = 0; $i < 700; $i++) { $many["u$i"] = ['dest' => [], 'devices' => []]; }
$mu = comet_rpt_user_usage($many, [], [], null);
$ok(count($mu['rows']) === 500 && $mu['truncated'] && $mu['total'] === 700, 'usage: row cap');

$users['alice']['devices']['D3'] = ['name' => '', 'version' => '', 'registered' => 0];
$last = ['alice' . "\0" . 'D1' => ['start' => $NOW - 3600, 'status' => 5000]];
$live = comet_rpt_live($api)['data'];
$dv = comet_rpt_devices($users, $live, $last, $cf, null, ['p1' => 'Std'], $NOW);
$byid = []; foreach ($dv['rows'] as $r) { $byid[$r['device_id']] = $r; }
$ok($byid['D1']['state'] === 'ok' && $byid['D1']['online'] === true && $byid['D1']['version'] === '24.9', 'devices: D1 ok + online + live version');
$ok($byid['D2']['state'] === 'gap' && $byid['D3']['state'] === 'gap' && $byid['D3']['name'] === 'D3', 'devices: no protected items = gap; empty name falls back to id');
$ok($dv['rows'][0]['state'] === 'gap' && $dv['counts']['gap'] === 3 && $dv['counts']['online'] === 1, 'devices: gaps sorted first, counts');
$st = comet_rpt_devices($users, null, ['x' => ['start' => 1]], $cf, null, [], $NOW);
$ok($st['rows'][array_search('D1', array_column($st['rows'], 'device_id'))]['state'] === 'stale' && $st['rows'][0]['online'] === null, 'devices: old job -> stale; live unavailable -> online null');
$un = comet_rpt_devices($users, null, null, $cf, null, [], $NOW);
$ok(!in_array('stale', array_column($un['rows'], 'state'), true), 'devices: job history unavailable never claims stale');
$rd = comet_rpt_devices($users, $live, $last, $cf, [1], [], $NOW);
$ok(!in_array('B1', array_column($rd['rows'], 'device_id'), true) && count($rd['rows']) === 3, 'devices: restricted scope');
$ok($byid['D1']['no_policy'] === true, 'devices: no policy flagged');

// rendering: untrusted strings are escaped
$evil = '<img src=x onerror=alert(1)>';
$jobsV = comet_rpt_filter_jobs([$job('g1', 'alice', 'D1', 7002, $NOW, ['error' => $evil])], ['alice' => ['id' => 1, 'name' => $evil]], null, $f0);
$html = comet_ui_jobs(['filters' => ['range' => '7d', 'status' => '', 'type' => '', 'client_id' => 0, 'device' => ''], 'opts' => ['clients' => [1 => $evil], 'devices' => ['D1' => $evil]], 'data' => $jobsV, 'users' => ['alice' => ['devices' => ['D1' => ['name' => $evil]]]], 'range' => ['label' => $evil], 'error' => '']);
$ok(strpos($html, '<img') === false && strpos($html, '&lt;img') !== false, 'jobs html: names/labels escaped');
$detail = comet_ui_jobs(['filters' => $cl, 'opts' => [], 'data' => null, 'error' => $evil, 'users' => [], 'range' => ['label' => 'x'], 'job_requested' => true, 'job' => comet_rpt_authorize_job($job('g1', 'alice', 'D1', 7002, $NOW, ['error' => $evil]), ['alice' => ['id' => 1, 'name' => $evil]], null),
    'log' => comet_rpt_log_prepare([['Severity' => 'E', 'Message' => '<script>alert(1)</script>', 'Time' => 1]])]);
$ok(strpos($detail, '<script>') === false && strpos($detail, '&lt;script&gt;') !== false && strpos($detail, '<img') === false, 'job detail: log text, error and names escaped; error state escaped');
$ok(strpos(comet_ui_jobs(['filters' => $cl, 'opts' => [], 'data' => null, 'error' => 'conn refused', 'users' => [], 'range' => ['label' => 'x'], 'job_requested' => true, 'job' => null]), 'not found, or it is not in one of your departments') !== false, 'job detail: refused job shows neutral message');
$sh = comet_ui_storage(['restricted' => false, 'sort' => 'usage', 'fs' => ['ok' => true, 'data' => ['unlimited' => false, 'used_pct' => 96.0, 'available' => 5]], 'buckets' => ['ok' => false, 'data' => [], 'error' => $evil], 'quotas' => ['ok' => true, 'data' => [['id' => 'q', 'name' => $evil, 'org' => $evil, 'limit' => 5]]], 'usage' => null, 'usage_error' => $evil]);
$ok(strpos($sh, 'Low free space') !== false && strpos($sh, '<img') === false, 'storage html: low space flagged, escaped, usage failure inline');
$sr = comet_ui_storage(['restricted' => true, 'sort' => 'usage', 'fs' => null, 'buckets' => null, 'quotas' => null, 'usage' => $uu, 'usage_error' => '']);
$ok(strpos($sr, 'Shared storage quotas') === false && strpos($sr, 'Server storage used') === false, 'storage html: restricted viewer gets no server-wide figures');
$ok(strpos(comet_ui_verification(['restricted' => true, 'res' => null]), 'only to technicians with access to every department') !== false, 'verification: restricted notice');
$ok(strpos(comet_ui_verification(['restricted' => false, 'res' => comet_rpt_constellation(fn() => ['Status' => 400, 'Message' => 'x<b>'])]), 'Constellation is not enabled') !== false, 'verification: not-enabled state');
$ok(strpos(comet_ui_verification(['restricted' => false, 'res' => ['ok' => false, 'data' => [], 'error' => 'e']]), 'could not be loaded') !== false, 'verification: error state');
$dh = comet_ui_devices(['data' => comet_rpt_devices($users, $live, $last, ['alice' => ['id' => 1, 'name' => $evil]], null, [], $NOW), 'live_ok' => false, 'live_error' => $evil]);
$ok(strpos($dh, '<img') === false && strpos($dh, 'Live connection status is unavailable') !== false, 'devices html: escaped; live failure inline');
$ok(strpos(comet_ui_devices(['data' => null, 'error' => 'x', 'live_ok' => false]), 'could not be loaded') !== false, 'devices html: error state');
$ok(substr_count(comet_ui_tabs('jobs'), 'nav-link') === 5 && strpos(comet_ui_tabs('jobs'), 'aria-current="page"') !== false, 'tabs render');

echo $fail ? "\n$fail FAILED\n" : "\nALL PASS\n";
exit($fail ? 1 : 0);
